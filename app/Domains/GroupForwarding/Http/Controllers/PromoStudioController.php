<?php

namespace App\Domains\GroupForwarding\Http\Controllers;

use App\Domains\GroupForwarding\Services\PromoStudioService;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Http\Controllers\Controller;
use App\Models\GroupForwardJob;
use App\Models\PromoTemplate;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PromoStudioController extends Controller
{
    public function __construct(
        private readonly PromoStudioService $studioService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $accounts = WhatsappAccount::query()
            ->orderBy('id')
            ->get([
                'id',
                'label',
                'waha_session_name',
                'connection_status',
                'requires_manual_verification',
                'default_staging_phone',
                'connected_phone_e164',
            ])
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'connection_status' => $a->connection_status,
                'can_send' => $a->canSendOutbound(),
                'default_staging_phone' => $a->default_staging_phone ?: ltrim((string) ($a->connected_phone_e164 ?? ''), '+'),
            ])
            ->values();

        $templates = PromoTemplate::query()
            ->with(['bannerMedia:id,original_filename,mime_type'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(static function (PromoTemplate $t): array {
                $products = is_array($t->products) && $t->products !== []
                    ? $t->products
                    : (
                        ($t->product_title || $t->product_subtitle || (is_array($t->price_tiers) && $t->price_tiers !== []))
                            ? [[
                                'title' => $t->product_title ?? '',
                                'subtitle' => $t->product_subtitle ?? '',
                                'price_tiers' => is_array($t->price_tiers) ? $t->price_tiers : [],
                            ]]
                            : []
                    );

                return [
                    'id' => $t->id,
                    'whatsapp_account_id' => $t->whatsapp_account_id,
                    'name' => $t->name,
                    'title' => $t->title,
                    'auto_timestamp' => $t->auto_timestamp,
                    'product_title' => $t->product_title ?? '',
                    'product_subtitle' => $t->product_subtitle ?? '',
                    'price_tiers' => is_array($t->price_tiers) ? $t->price_tiers : [],
                    'products' => $products,
                    'usdt_rate_idr' => (int) ($t->usdt_rate_idr ?: PromoStudioService::DEFAULT_USDT_RATE_IDR),
                    'auto_convert_usdt' => (bool) ($t->auto_convert_usdt ?? true),
                    'highlights' => $t->highlights ?? '',
                    'cta_heading' => $t->cta_heading ?? '',
                    'cta_links' => is_array($t->cta_links) ? $t->cta_links : [],
                    'custom_caption' => $t->custom_caption ?? '',
                    'banner_media_asset_id' => $t->banner_media_asset_id,
                    'banner_filename' => $t->bannerMedia?->original_filename,
                    'banner_url' => $t->banner_media_asset_id !== null ? "/media/{$t->banner_media_asset_id}" : null,
                    'last_staged_phone' => $t->last_staged_phone,
                    'last_staged_chat_id' => $t->last_staged_chat_id,
                    'last_staged_provider_message_id' => $t->last_staged_provider_message_id,
                    'last_staged_at' => $t->last_staged_at?->toIso8601String(),
                    'updated_at' => $t->updated_at?->toIso8601String(),
                ];
            })
            ->values();

        $flashedActiveId = $request->session()->get('promo_studio.active_template_id');
        $activeTemplateId = is_numeric($flashedActiveId) && $templates->contains('id', (int) $flashedActiveId)
            ? (int) $flashedActiveId
            : ($templates->first()['id'] ?? null);

        return Inertia::render('GroupForwards/PromoStudio', [
            'accounts' => $accounts,
            'templates' => $templates,
            'activeTemplateId' => $activeTemplateId,
        ]);
    }

    public function saveTemplate(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $this->validatePromoInput($request, requireStagingPhone: false);

        $existing = null;
        if (isset($data['template_id']) && is_numeric($data['template_id'])) {
            $existing = PromoTemplate::query()->find((int) $data['template_id']);
        }

        $saved = $this->studioService->saveTemplate(
            actor: $request->user(),
            input: $data,
            bannerFile: $request->file('banner_image'),
            existing: $existing,
        );

        return back()
            ->with('promo_studio.active_template_id', $saved->id)
            ->with('success', "Template promo \"{$saved->name}\" berhasil disimpan.");
    }

    public function destroyTemplate(PromoTemplate $template): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $name = $template->name;
        $template->delete();

        return back()->with('success', "Template promo \"{$name}\" dihapus.");
    }

    public function stage(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $this->validatePromoInput($request, requireStagingPhone: true);
        $account = WhatsappAccount::query()->findOrFail((int) $data['whatsapp_account_id']);

        try {
            $staged = $this->studioService->stageToPersonalContact(
                actor: $request->user(),
                account: $account,
                input: $data,
                bannerFile: $request->file('banner_image'),
                ipAddress: $request->ip(),
            );
        } catch (WahaClientException|WahaAmbiguousTimeoutException $e) {
            Log::warning('Promo Studio staging send failed', [
                'whatsapp_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal mengirim pesan master ke nomor pribadi melalui WAHA: '.$e->getMessage(),
            ], 502);
        }

        $jobName = trim((string) ($data['template_name'] ?? ''))
            ?: mb_substr(trim((string) ($data['title'] ?? 'Forward Promo')), 0, 120);

        $request->session()->put('promo_studio.staged_source', [
            'whatsapp_account_id' => $account->id,
            'name' => $jobName,
            'source_type' => GroupForwardJob::SOURCE_PROMO_STUDIO,
            'source_chat_id' => $staged['chat_id'],
            'source_provider_message_id' => $staged['provider_message_id'],
            'source_preview' => $staged['preview'],
            'source_has_media' => $staged['has_media'],
            'source_sender_label' => $staged['sender_label'],
            'banner_url' => $staged['banner_url'],
            'staging_phone' => $staged['staging_phone'],
        ]);

        return response()->json([
            'staged' => $staged,
            'forward_create_url' => route('group-forwards.create', ['from_promo_studio' => 1]),
            'contact_forward_create_url' => route('contact-forwards.index', ['from_promo_studio' => 1]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePromoInput(Request $request, bool $requireStagingPhone): array
    {
        $products = $request->input('products');
        if (is_string($products)) {
            $decoded = json_decode($products, true);
            $request->merge(['products' => is_array($decoded) ? $decoded : []]);
        }

        $priceTiers = $request->input('price_tiers');
        if (is_string($priceTiers)) {
            $decoded = json_decode($priceTiers, true);
            $request->merge(['price_tiers' => is_array($decoded) ? $decoded : []]);
        }

        $ctaLinks = $request->input('cta_links');
        if (is_string($ctaLinks)) {
            $decoded = json_decode($ctaLinks, true);
            $request->merge(['cta_links' => is_array($decoded) ? $decoded : []]);
        }

        return $request->validate([
            'whatsapp_account_id' => [$requireStagingPhone ? 'required' : 'nullable', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'template_id' => ['nullable', 'integer', Rule::exists('promo_templates', 'id')],
            'template_name' => ['nullable', 'string', 'max:160'],
            'title' => ['nullable', 'string', 'max:255'],
            'auto_timestamp' => ['sometimes', 'boolean'],
            'product_title' => ['nullable', 'string', 'max:255'],
            'product_subtitle' => ['nullable', 'string', 'max:255'],
            'price_tiers' => ['sometimes', 'array', 'max:20'],
            'price_tiers.*.qty' => ['nullable', 'string', 'max:40'],
            'price_tiers.*.price_idr' => ['nullable', 'string', 'max:40'],
            'price_tiers.*.price_usdt' => ['nullable', 'string', 'max:40'],
            'products' => ['sometimes', 'array', 'max:15'],
            'products.*.title' => ['nullable', 'string', 'max:255'],
            'products.*.subtitle' => ['nullable', 'string', 'max:255'],
            'products.*.price_tiers' => ['sometimes', 'array', 'max:20'],
            'products.*.price_tiers.*.qty' => ['nullable', 'string', 'max:40'],
            'products.*.price_tiers.*.price_idr' => ['nullable', 'string', 'max:40'],
            'products.*.price_tiers.*.price_usdt' => ['nullable', 'string', 'max:40'],
            'usdt_rate_idr' => ['sometimes', 'integer', 'min:100', 'max:10000000'],
            'auto_convert_usdt' => ['sometimes', 'boolean'],
            'highlights' => ['nullable', 'string', 'max:2000'],
            'cta_heading' => ['nullable', 'string', 'max:255'],
            'cta_links' => ['sometimes', 'array', 'max:6'],
            'cta_links.*.label' => ['nullable', 'string', 'max:80'],
            'cta_links.*.url' => ['nullable', 'string', 'max:300'],
            'custom_caption' => ['nullable', 'string', 'max:4000'],
            'banner_image' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
            'banner_media_asset_id' => ['nullable', 'integer', Rule::exists('media_assets', 'id')],
            'remove_banner' => ['sometimes', 'boolean'],
            'staging_phone' => [$requireStagingPhone ? 'required' : 'nullable', 'string', 'max:40'],
            'save_default_staging_phone' => ['sometimes', 'boolean'],
            'save_as_template' => ['sometimes', 'boolean'],
        ]);
    }
}

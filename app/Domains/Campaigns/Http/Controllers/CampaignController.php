<?php

namespace App\Domains\Campaigns\Http\Controllers;

use App\Domains\Campaigns\Services\CampaignLifecycleService;
use App\Domains\Campaigns\Services\CampaignOrchestratorService;
use App\Domains\Campaigns\Services\CampaignReconciliationService;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignLifecycleService $lifecycle,
        private readonly CampaignOrchestratorService $orchestrator,
        private readonly CampaignReconciliationService $reconciliation,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Campaign::class);

        $campaigns = Campaign::query()
            ->with('whatsappAccount:id,label')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(static fn (Campaign $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                'account_label' => $c->whatsappAccount?->label ?? '-',
                'status' => $c->status,
                'content_type' => $c->content_type,
                'total_recipients' => $c->total_recipients,
                'scheduled_at' => $c->scheduled_at?->toIso8601String(),
                'expires_at' => $c->expires_at?->toIso8601String(),
                'confirmed_at' => $c->confirmed_at?->toIso8601String(),
                'finished_at' => $c->finished_at?->toIso8601String(),
                'paused_reason' => $c->paused_reason,
                'created_at' => $c->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Campaigns/Index', [
            'campaigns' => $campaigns,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('manage', Campaign::class);

        $accounts = WhatsappAccount::query()
            ->orderBy('id')
            ->get(['id', 'label', 'waha_session_name', 'connection_status', 'requires_manual_verification'])
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'can_send' => $a->canSendOutbound(),
                'connection_status' => $a->connection_status,
            ]);

        $optedInContacts = collect();
        $normalizedTagsByAccount = [];

        foreach ($accounts as $acc) {
            $accContacts = Contact::query()
                ->where('whatsapp_account_id', $acc['id'])
                ->whereHas('consent', static fn ($q) => $q
                    ->where('whatsapp_account_id', $acc['id'])
                    ->where('status', ContactConsent::STATUS_OPTED_IN))
                ->orderBy('display_name')
                ->orderBy('id')
                ->limit(200)
                ->get(['id', 'whatsapp_account_id', 'display_name', 'phone_e164', 'external_chat_id', 'tags']);

            $optedInContacts = $optedInContacts->merge($accContacts);

            $tagSet = [];
            Contact::query()
                ->where('whatsapp_account_id', $acc['id'])
                ->whereHas('consent', static fn ($q) => $q
                    ->where('whatsapp_account_id', $acc['id'])
                    ->where('status', ContactConsent::STATUS_OPTED_IN))
                ->whereNotNull('tags')
                ->select(['tags'])
                ->chunk(500, static function ($chunk) use (&$tagSet): void {
                    foreach ($chunk as $row) {
                        foreach ($row->tags ?? [] as $t) {
                            $tagSet[$t] = true;
                        }
                    }
                });

            $keys = array_keys($tagSet);
            sort($keys);
            if ($keys !== []) {
                $normalizedTagsByAccount[$acc['id']] = $keys;
            }
        }

        return Inertia::render('Campaigns/Create', [
            'accounts' => $accounts,
            'optedInContacts' => $optedInContacts->values(),
            'tagsByAccount' => $normalizedTagsByAccount,
        ]);
    }

    public function audiencePreview(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Campaign::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'tags' => ['sometimes', 'array'],
            'tags.*' => ['string'],
            'contact_ids' => ['sometimes', 'array'],
            'contact_ids.*' => ['integer'],
            'all_opted_in' => ['sometimes', 'boolean'],
            'warm_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'frequency_cap_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $audience = $this->lifecycle->resolveEligibleAudience($account, [
            'tags' => $data['tags'] ?? [],
            'contact_ids' => $data['contact_ids'] ?? [],
            'all_opted_in' => (bool) ($data['all_opted_in'] ?? false),
            'warm_days' => isset($data['warm_days']) ? (int) $data['warm_days'] : null,
            'frequency_cap_days' => isset($data['frequency_cap_days']) ? (int) $data['frequency_cap_days'] : null,
        ]);

        return response()->json([
            'count' => $audience->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Campaign::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'name' => ['required', 'string', 'max:160'],
            'content_type' => ['required', Rule::in(Campaign::CONTENT_TYPES)],
            'body_snapshot' => ['nullable', 'string', 'max:4000'],
            'image' => ['nullable', 'file', 'max:5120'],
            'tags' => ['sometimes', 'array'],
            'tags.*' => ['string'],
            'contact_ids' => ['sometimes', 'array'],
            'contact_ids.*' => ['integer'],
            'all_opted_in' => ['sometimes', 'boolean'],
            'warm_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'frequency_cap_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'append_opt_out_footer' => ['sometimes', 'boolean'],
            'confirm_now' => ['sometimes', 'boolean'],
            'send_mode' => ['sometimes', Rule::in(['now', 'scheduled'])],
            'scheduled_at_wib' => ['nullable', 'string'],
            'expires_at_wib' => ['nullable', 'string'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $filter = [
            'tags' => $data['tags'] ?? [],
            'contact_ids' => array_map('intval', $data['contact_ids'] ?? []),
            'all_opted_in' => (bool) ($data['all_opted_in'] ?? false),
            'warm_days' => isset($data['warm_days']) ? (int) $data['warm_days'] : null,
            'frequency_cap_days' => isset($data['frequency_cap_days']) ? (int) $data['frequency_cap_days'] : null,
        ];

        $confirmNow = (bool) ($data['confirm_now'] ?? false);
        $scheduledUtc = null;
        $expiresUtc = null;

        if ($confirmNow) {
            $sendMode = $data['send_mode'] ?? 'now';
            $scheduledUtc = $sendMode === 'scheduled' ? $this->parseWibToUtc($data['scheduled_at_wib'] ?? null, 'scheduled_at_wib') : null;
            if ($sendMode === 'scheduled' && $scheduledUtc === null) {
                throw ValidationException::withMessages(['scheduled_at_wib' => 'Tanggal & jam jadwal WIB wajib diisi.']);
            }
            $expiresUtc = $this->parseWibToUtc($data['expires_at_wib'] ?? null, 'expires_at_wib');
        }

        $storedMediaDisk = null;
        $storedMediaPath = null;

        try {
            $campaign = DB::transaction(function () use (
                $request,
                $account,
                $data,
                $filter,
                $confirmNow,
                $scheduledUtc,
                $expiresUtc,
                &$storedMediaDisk,
                &$storedMediaPath,
            ): Campaign {
                $draft = $this->lifecycle->createDraft(
                    actor: $request->user(),
                    account: $account,
                    input: [
                        'name' => $data['name'],
                        'content_type' => $data['content_type'],
                        'body_snapshot' => $data['body_snapshot'] ?? null,
                        'append_opt_out_footer' => (bool) ($data['append_opt_out_footer'] ?? true),
                        'audience_filter_snapshot' => $filter,
                    ],
                    image: $request->file('image'),
                );

                if ($draft->mediaAsset !== null) {
                    $storedMediaDisk = $draft->mediaAsset->disk;
                    $storedMediaPath = $draft->mediaAsset->storage_path;
                }

                if (! $confirmNow) {
                    return $draft;
                }

                return $this->lifecycle->confirm(
                    actor: $request->user(),
                    campaign: $draft,
                    scheduledAtUtc: $scheduledUtc,
                    expiresAtUtc: $expiresUtc,
                    ipAddress: $request->ip(),
                );
            });
        } catch (Throwable $e) {
            if ($storedMediaDisk !== null && $storedMediaPath !== null) {
                Storage::disk($storedMediaDisk)->delete($storedMediaPath);
            }

            throw $e;
        }

        if ($confirmNow) {
            if ($campaign->status === Campaign::STATUS_QUEUED) {
                $this->orchestrator->promoteNextQueuedForAccount($account);
            }

            return redirect()
                ->route('campaigns.show', $campaign)
                ->with('success', 'Kampanye dikonfirmasi dengan snapshot audiens imutabel.');
        }

        return redirect()
            ->route('campaigns.show', $campaign)
            ->with('success', 'Draf kampanye disimpan. Konfirmasi untuk membekukan daftar penerima.');
    }

    public function show(Request $request, Campaign $campaign): Response
    {
        Gate::authorize('manage', $campaign);

        $campaign->load(['whatsappAccount:id,label,connection_status,requires_manual_verification', 'mediaAsset:id,mime_type,original_filename']);

        $statusFilter = $request->string('status')->trim()->toString();

        $rawCounts = $campaign->recipients()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusCounts = [];
        foreach (CampaignRecipient::STATUSES as $st) {
            $statusCounts[$st] = (int) ($rawCounts[$st] ?? 0);
        }

        $recipientsQuery = $campaign->recipients()
            ->with('contact:id,display_name,phone_e164,external_chat_id')
            ->orderByRaw("CASE WHEN status = 'needs_review' THEN 0 WHEN status = 'failed' THEN 1 WHEN status = 'processing' THEN 2 ELSE 3 END")
            ->orderBy('id');

        if (in_array($statusFilter, CampaignRecipient::STATUSES, true)) {
            $recipientsQuery->where('status', $statusFilter);
        }

        $recipients = $recipientsQuery->limit(250)->get()->map(static fn (CampaignRecipient $r): array => [
            'id' => $r->id,
            'contact_id' => $r->contact_id,
            'contact_name' => $r->contact?->display_name ?: ($r->contact?->phone_e164 ?: $r->target_chat_id_snapshot),
            'phone_e164' => $r->contact?->phone_e164,
            'target_chat_id_snapshot' => $r->target_chat_id_snapshot,
            'status' => $r->status,
            'skip_or_fail_reason' => $r->skip_or_fail_reason,
            'provider_message_id' => $r->provider_message_id,
            'ack_level' => $r->ack_level,
            'attempt_count' => $r->attempt_count,
            'claimed_at' => $r->claimed_at?->toIso8601String(),
            'submitted_at' => $r->submitted_at?->toIso8601String(),
            'confirmed_at' => $r->confirmed_at?->toIso8601String(),
            'last_error' => $r->last_error,
        ]);

        return Inertia::render('Campaigns/Show', [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'status' => $campaign->status,
                'content_type' => $campaign->content_type,
                'body_snapshot' => $campaign->body_snapshot,
                'media_url' => $campaign->mediaAsset ? route('media.show', $campaign->mediaAsset->id) : null,
                'account_label' => $campaign->whatsappAccount?->label ?? '-',
                'account_can_send' => $campaign->whatsappAccount?->canSendOutbound() ?? false,
                'total_recipients' => $campaign->total_recipients,
                'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
                'expires_at' => $campaign->expires_at?->toIso8601String(),
                'confirmed_at' => $campaign->confirmed_at?->toIso8601String(),
                'started_at' => $campaign->started_at?->toIso8601String(),
                'next_dispatch_at' => $campaign->next_dispatch_at?->toIso8601String(),
                'finished_at' => $campaign->finished_at?->toIso8601String(),
                'paused_reason' => $campaign->paused_reason,
                'pacing_status_note' => $campaign->pacing_status_note,
            ],
            'statusCounts' => $statusCounts,
            'recipients' => $recipients,
            'statusFilter' => $statusFilter,
        ]);
    }

    public function confirm(Request $request, Campaign $campaign): RedirectResponse
    {
        Gate::authorize('manage', $campaign);

        $data = $request->validate([
            'send_mode' => ['sometimes', Rule::in(['now', 'scheduled'])],
            'scheduled_at_wib' => ['nullable', 'string'],
            'expires_at_wib' => ['nullable', 'string'],
        ]);

        $sendMode = $data['send_mode'] ?? 'now';
        $scheduledUtc = $sendMode === 'scheduled' ? $this->parseWibToUtc($data['scheduled_at_wib'] ?? null, 'scheduled_at_wib') : null;
        if ($sendMode === 'scheduled' && $scheduledUtc === null) {
            throw ValidationException::withMessages(['scheduled_at_wib' => 'Tanggal & jam jadwal WIB wajib diisi.']);
        }
        $expiresUtc = $this->parseWibToUtc($data['expires_at_wib'] ?? null, 'expires_at_wib');

        $confirmed = $this->lifecycle->confirm(
            actor: $request->user(),
            campaign: $campaign,
            scheduledAtUtc: $scheduledUtc,
            expiresAtUtc: $expiresUtc,
            ipAddress: $request->ip(),
        );

        if ($confirmed->status === Campaign::STATUS_QUEUED) {
            $account = WhatsappAccount::query()->find($confirmed->whatsapp_account_id);
            if ($account !== null) {
                $this->orchestrator->promoteNextQueuedForAccount($account);
            }
        }

        return back()->with('success', 'Kampanye dikonfirmasi dan masuk antrean.');
    }

    public function pause(Request $request, Campaign $campaign): RedirectResponse
    {
        Gate::authorize('manage', $campaign);

        $this->lifecycle->pause($request->user(), $campaign, 'manual_pause', $request->ip());

        return back()->with('success', 'Kampanye dijeda.');
    }

    public function resume(Request $request, Campaign $campaign): RedirectResponse
    {
        Gate::authorize('manage', $campaign);

        $resumed = $this->lifecycle->resume($request->user(), $campaign, $request->ip());
        $account = WhatsappAccount::query()->find($resumed->whatsapp_account_id);
        if ($account !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($account);
        }

        return back()->with('success', 'Kampanye dilanjutkan.');
    }

    public function cancel(Request $request, Campaign $campaign): RedirectResponse
    {
        Gate::authorize('manage', $campaign);

        $this->lifecycle->cancel($request->user(), $campaign, $request->ip());

        return back()->with('success', 'Kampanye dibatalkan.');
    }

    public function retryFailed(Request $request, Campaign $campaign): RedirectResponse
    {
        Gate::authorize('manage', $campaign);

        $data = $request->validate([
            'expires_at_wib' => ['nullable', 'string'],
        ]);

        $newExpires = $this->parseWibToUtc($data['expires_at_wib'] ?? null, 'expires_at_wib');
        $retried = $this->lifecycle->retryFailed($request->user(), $campaign, $newExpires, $request->ip());

        $account = WhatsappAccount::query()->find($retried->whatsapp_account_id);
        if ($account !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($account);
        }

        return back()->with('success', 'Penerima gagal dimasukkan kembali ke antrean.');
    }

    public function checkWahaRecipient(Request $request, Campaign $campaign, CampaignRecipient $recipient): RedirectResponse
    {
        Gate::authorize('manage', $campaign);
        abort_unless($recipient->campaign_id === $campaign->id, 404);

        $result = $this->reconciliation->checkWahaStatus($request->user(), $recipient, $request->ip());

        return back()->with($result['resolved'] ? 'success' : 'error', $result['message']);
    }

    public function resolveRecipient(Request $request, Campaign $campaign, CampaignRecipient $recipient): RedirectResponse
    {
        Gate::authorize('manage', $campaign);
        abort_unless($recipient->campaign_id === $campaign->id, 404);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['mark_sent', 'retry'])],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $this->reconciliation->resolveManually(
            actor: $request->user(),
            recipient: $recipient,
            decision: $data['decision'],
            auditNote: $data['note'],
            ipAddress: $request->ip(),
        );

        return back()->with('success', 'Status penerima Perlu Tinjauan berhasil diselesaikan dan dicatat di audit log.');
    }

    private function parseWibToUtc(?string $raw, string $field): ?CarbonImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($raw), 'Asia/Jakarta')->utc();
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'Format tanggal & waktu WIB tidak valid.']);
        }
    }
}

<?php

namespace App\Domains\GroupForwarding\Services;

use App\Domains\Media\Services\PrivateMediaService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Models\AuditLog;
use App\Models\MediaAsset;
use App\Models\PromoTemplate;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PromoStudioService
{
    public const DEFAULT_USDT_RATE_IDR = 18300;

    public function __construct(
        private readonly WahaGatewayInterface $waha,
        private readonly PrivateMediaService $mediaService,
    ) {}

    /**
     * Normalize Indonesian or international phone input into WAHA personal chatId (<digits>@c.us).
     *
     * @return array{phone: string, chat_id: string}
     */
    public function normalizeStagingTarget(string $rawInput): array
    {
        $trimmed = trim($rawInput);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'staging_phone' => 'Nomor WhatsApp pribadi tujuan pesan master wajib diisi.',
            ]);
        }

        if (str_contains($trimmed, '@')) {
            $beforeAt = explode('@', $trimmed, 2)[0];
            $digits = preg_replace('/\D+/', '', $beforeAt) ?? '';
        } else {
            $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            throw ValidationException::withMessages([
                'staging_phone' => 'Format nomor WhatsApp pribadi tidak valid. Gunakan format seperti 6282112488834 atau 082112488834.',
            ]);
        }

        return [
            'phone' => $digits,
            'chat_id' => "{$digits}@c.us",
        ];
    }

    /**
     * Convert an IDR price string (e.g. "Rp30.000" or "30000") into a formatted USDT string using exact 2-decimal ceiling.
     */
    public function calculateUsdtFromIdr(string $priceIdr, int $rateIdr = self::DEFAULT_USDT_RATE_IDR): string
    {
        if ($rateIdr <= 0) {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $priceIdr) ?? '';
        if ($digits === '' || (int) $digits <= 0) {
            return '';
        }

        $idr = (int) $digits;
        $cents = intdiv(($idr * 100) + $rateIdr - 1, $rateIdr);

        return '≈ '.number_format($cents / 100, 2, '.', '').' USDT';
    }

    /**
     * Sanitize price tier entries.
     *
     * @param  array<int, mixed>  $rawTiers
     * @return list<array{qty: string, price_idr: string, price_usdt: string}>
     */
    public function sanitizePriceTiers(
        array $rawTiers,
        bool $autoFillUsdt = false,
        int $usdtRateIdr = self::DEFAULT_USDT_RATE_IDR,
    ): array {
        $clean = [];
        foreach ($rawTiers as $tier) {
            if (! is_array($tier)) {
                continue;
            }
            $qty = mb_substr(trim((string) ($tier['qty'] ?? '')), 0, 40);
            $idr = mb_substr(trim((string) ($tier['price_idr'] ?? '')), 0, 40);
            $usdt = mb_substr(trim((string) ($tier['price_usdt'] ?? '')), 0, 40);

            if ($autoFillUsdt && $usdt === '' && $idr !== '' && $usdtRateIdr > 0) {
                $usdt = $this->calculateUsdtFromIdr($idr, $usdtRateIdr);
            }

            if ($qty === '' && $idr === '' && $usdt === '') {
                continue;
            }

            $clean[] = [
                'qty' => $qty,
                'price_idr' => $idr,
                'price_usdt' => $usdt,
            ];

            if (count($clean) >= 20) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Sanitize multi-product blocks.
     *
     * @param  array<int, mixed>  $rawProducts
     * @return list<array{title: string, subtitle: string, price_tiers: list<array{qty: string, price_idr: string, price_usdt: string}>}>
     */
    public function sanitizeProducts(
        array $rawProducts,
        bool $autoFillUsdt = false,
        int $usdtRateIdr = self::DEFAULT_USDT_RATE_IDR,
    ): array {
        $clean = [];
        foreach ($rawProducts as $product) {
            if (! is_array($product)) {
                continue;
            }

            $title = mb_substr(trim((string) ($product['title'] ?? '')), 0, 255);
            $subtitle = mb_substr(trim((string) ($product['subtitle'] ?? '')), 0, 255);
            $tiers = $this->sanitizePriceTiers(
                (array) ($product['price_tiers'] ?? []),
                $autoFillUsdt,
                $usdtRateIdr,
            );

            if ($title === '' && $subtitle === '' && $tiers === []) {
                continue;
            }

            $clean[] = [
                'title' => $title,
                'subtitle' => $subtitle,
                'price_tiers' => $tiers,
            ];

            if (count($clean) >= 15) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Resolve product blocks from either the new multi-product `products` array or legacy single-product fields.
     *
     * @param  array<string, mixed>  $input
     * @return list<array{title: string, subtitle: string, price_tiers: list<array{qty: string, price_idr: string, price_usdt: string}>}>
     */
    public function resolveProducts(array $input): array
    {
        $autoConvertUsdt = filter_var($input['auto_convert_usdt'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $usdtRateIdr = isset($input['usdt_rate_idr']) && is_numeric($input['usdt_rate_idr'])
            ? max(100, (int) $input['usdt_rate_idr'])
            : self::DEFAULT_USDT_RATE_IDR;

        if (isset($input['products']) && is_array($input['products']) && $input['products'] !== []) {
            return $this->sanitizeProducts($input['products'], $autoConvertUsdt, $usdtRateIdr);
        }

        $legacyTitle = trim((string) ($input['product_title'] ?? ''));
        $legacySub = trim((string) ($input['product_subtitle'] ?? ''));
        $legacyTiers = $this->sanitizePriceTiers(
            (array) ($input['price_tiers'] ?? []),
            $autoConvertUsdt,
            $usdtRateIdr,
        );

        if ($legacyTitle === '' && $legacySub === '' && $legacyTiers === []) {
            return [];
        }

        return [[
            'title' => mb_substr($legacyTitle, 0, 255),
            'subtitle' => mb_substr($legacySub, 0, 255),
            'price_tiers' => $legacyTiers,
        ]];
    }

    /**
     * Sanitize CTA link entries.
     *
     * @param  array<int, mixed>  $rawLinks
     * @return list<array{label: string, url: string}>
     */
    public function sanitizeCtaLinks(array $rawLinks): array
    {
        $clean = [];
        foreach ($rawLinks as $link) {
            if (! is_array($link)) {
                continue;
            }
            $label = mb_substr(trim((string) ($link['label'] ?? '')), 0, 80);
            $url = mb_substr(trim((string) ($link['url'] ?? '')), 0, 300);

            if ($url === '') {
                continue;
            }

            $clean[] = [
                'label' => $label !== '' ? $label : 'Order Sekarang',
                'url' => $url,
            ];

            if (count($clean) >= 6) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Render structured promo inputs into clean WhatsApp-native formatted caption text.
     *
     * @param  array<string, mixed>  $input
     */
    public function composeCaption(array $input, string $timezone = 'Asia/Jakarta', ?CarbonImmutable $nowUtc = null): string
    {
        $customCaption = trim((string) ($input['custom_caption'] ?? ''));
        if ($customCaption !== '') {
            return $customCaption;
        }

        $tz = $timezone ?: 'Asia/Jakarta';
        $nowLocal = ($nowUtc ?? CarbonImmutable::now('UTC'))->setTimezone($tz);
        $blocks = [];

        $headerLines = [];
        $title = trim((string) ($input['title'] ?? ''));
        if ($title !== '') {
            $headerLines[] = "*{$title}*";
        }

        $autoTimestamp = filter_var($input['auto_timestamp'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if ($autoTimestamp) {
            $tzAbbr = $tz === 'Asia/Jakarta' ? 'WIB' : $tz;
            $headerLines[] = '_Diperbarui: '.$nowLocal->format('d M Y, H:i')." {$tzAbbr}_";
        }
        if ($headerLines !== []) {
            $blocks[] = implode("\n", $headerLines);
        }

        // Product & price tiers blocks (supports 1 to 15 products in WhatsApp native quote + monospace alignment)
        foreach ($this->resolveProducts($input) as $product) {
            $productLines = [];
            if ($product['title'] !== '') {
                $productLines[] = "> *{$product['title']}*";
            }
            if ($product['subtitle'] !== '') {
                $productLines[] = "> {$product['subtitle']}";
            }
            if ($product['price_tiers'] !== []) {
                $tiers = $product['price_tiers'];
                $maxQtyLen = max(array_map(static fn (array $t): int => mb_strlen($t['qty']), $tiers));
                $padWidth = max($maxQtyLen, 6);
                $monoLines = [];
                foreach ($tiers as $t) {
                    $qtyPadded = $t['qty'].str_repeat(' ', max(1, ($padWidth - mb_strlen($t['qty'])) + 1));
                    $line = "{$qtyPadded}: {$t['price_idr']}";
                    if ($t['price_usdt'] !== '') {
                        $line .= " ({$t['price_usdt']})";
                    }
                    $monoLines[] = trim($line);
                }
                $productLines[] = "```\n".implode("\n", $monoLines)."\n```";
            }

            if ($productLines !== []) {
                $blocks[] = implode("\n", $productLines);
            }
        }

        $highlights = trim((string) ($input['highlights'] ?? ''));
        if ($highlights !== '') {
            $blocks[] = $highlights;
        }

        $ctaHeading = trim((string) ($input['cta_heading'] ?? ''));
        $ctaLinks = $this->sanitizeCtaLinks((array) ($input['cta_links'] ?? []));
        if ($ctaLinks !== []) {
            $ctaLines = [];
            if ($ctaHeading !== '') {
                $ctaLines[] = "*{$ctaHeading}*";
            }
            foreach ($ctaLinks as $link) {
                $ctaLines[] = "*{$link['label']}:*\n{$link['url']}";
            }
            $blocks[] = implode("\n\n", $ctaLines);
        }

        $caption = trim(implode("\n\n", $blocks));
        if ($caption === '') {
            throw ValidationException::withMessages([
                'title' => 'Isi minimal judul, isi promo, atau unggah gambar banner sebelum mengirim pesan master.',
            ]);
        }

        return $caption;
    }

    /**
     * Save or update a reusable promo template.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveTemplate(
        User $actor,
        array $input,
        ?UploadedFile $bannerFile = null,
        ?PromoTemplate $existing = null,
    ): PromoTemplate {
        $bannerAssetId = $existing?->banner_media_asset_id;
        $removeBanner = filter_var($input['remove_banner'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($removeBanner) {
            $bannerAssetId = null;
        }
        if ($bannerFile !== null) {
            $asset = $this->mediaService->storeUploadedImage($bannerFile, $actor);
            $bannerAssetId = $asset->id;
        } elseif (! $removeBanner && isset($input['banner_media_asset_id']) && is_numeric($input['banner_media_asset_id'])) {
            $candidateId = (int) $input['banner_media_asset_id'];
            if (MediaAsset::query()->whereKey($candidateId)->exists()) {
                $bannerAssetId = $candidateId;
            }
        }

        $title = mb_substr(trim((string) ($input['title'] ?? 'Promo Rajahemat')), 0, 255);
        $name = mb_substr(trim((string) ($input['template_name'] ?? '')) ?: $title, 0, 160);
        $usdtRateIdr = isset($input['usdt_rate_idr']) && is_numeric($input['usdt_rate_idr'])
            ? max(100, min(10000000, (int) $input['usdt_rate_idr']))
            : self::DEFAULT_USDT_RATE_IDR;
        $autoConvertUsdt = filter_var($input['auto_convert_usdt'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $products = $this->resolveProducts($input);
        $firstProduct = $products[0] ?? null;

        $attributes = [
            'whatsapp_account_id' => isset($input['whatsapp_account_id']) && is_numeric($input['whatsapp_account_id'])
                ? (int) $input['whatsapp_account_id']
                : null,
            'name' => $name,
            'title' => $title,
            'auto_timestamp' => filter_var($input['auto_timestamp'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'product_title' => $firstProduct !== null && $firstProduct['title'] !== '' ? $firstProduct['title'] : null,
            'product_subtitle' => $firstProduct !== null && $firstProduct['subtitle'] !== '' ? $firstProduct['subtitle'] : null,
            'price_tiers' => $firstProduct['price_tiers'] ?? [],
            'products' => $products,
            'usdt_rate_idr' => $usdtRateIdr,
            'auto_convert_usdt' => $autoConvertUsdt,
            'highlights' => $this->nullableTrim($input['highlights'] ?? null, 2000),
            'cta_heading' => $this->nullableTrim($input['cta_heading'] ?? null, 255),
            'cta_links' => $this->sanitizeCtaLinks((array) ($input['cta_links'] ?? [])),
            'custom_caption' => $this->nullableTrim($input['custom_caption'] ?? null, 4000),
            'banner_media_asset_id' => $bannerAssetId,
        ];

        if ($existing !== null) {
            $existing->fill($attributes);
            $existing->updated_at = CarbonImmutable::now('UTC');
            $existing->save();

            return $existing->fresh(['bannerMedia']);
        }

        $attributes['created_by_user_id'] = $actor->id;

        return PromoTemplate::create($attributes)->fresh(['bannerMedia']);
    }

    /**
     * Send the composed promo message to 1 personal staging WhatsApp contact and return the WAHA provider_message_id.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     provider_message_id: string,
     *     chat_id: string,
     *     staging_phone: string,
     *     has_media: boolean,
     *     caption: string,
     *     preview: string,
     *     sender_label: string,
     *     banner_media_asset_id: ?int,
     *     banner_url: ?string,
     *     template_id: ?int
     * }
     */
    public function stageToPersonalContact(
        User $actor,
        WhatsappAccount $account,
        array $input,
        ?UploadedFile $bannerFile = null,
        ?string $ipAddress = null,
    ): array {
        if (! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'whatsapp_account_id' => 'Nomor WhatsApp harus berstatus Working dan terverifikasi sebelum mengirim pesan master.',
            ]);
        }

        $target = $this->normalizeStagingTarget((string) ($input['staging_phone'] ?? ''));

        $existingTemplate = null;
        if (isset($input['template_id']) && is_numeric($input['template_id'])) {
            $existingTemplate = PromoTemplate::query()->find((int) $input['template_id']);
        }

        $removeBanner = filter_var($input['remove_banner'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $bannerAsset = null;

        if ($bannerFile !== null) {
            $bannerAsset = $this->mediaService->storeUploadedImage($bannerFile, $actor);
        } elseif (! $removeBanner) {
            $assetId = isset($input['banner_media_asset_id']) && is_numeric($input['banner_media_asset_id'])
                ? (int) $input['banner_media_asset_id']
                : $existingTemplate?->banner_media_asset_id;
            if ($assetId !== null) {
                $bannerAsset = MediaAsset::query()->find($assetId);
            }
        }

        $caption = '';
        $hasTextFields = trim((string) ($input['title'] ?? '')) !== ''
            || trim((string) ($input['product_title'] ?? '')) !== ''
            || $this->resolveProducts($input) !== []
            || trim((string) ($input['highlights'] ?? '')) !== ''
            || trim((string) ($input['custom_caption'] ?? '')) !== '';

        if ($hasTextFields || $bannerAsset === null) {
            $caption = $this->composeCaption($input, $account->timezone ?: 'Asia/Jakarta');
        }

        if ($bannerAsset !== null) {
            $disk = Storage::disk($bannerAsset->disk);
            if (! $disk->exists($bannerAsset->storage_path)) {
                throw ValidationException::withMessages([
                    'banner_image' => 'File banner template sudah tidak tersedia di storage. Silakan unggah ulang gambar banner.',
                ]);
            }

            $bytes = $disk->get($bannerAsset->storage_path);
            $sendResult = $this->waha->sendImage(
                sessionName: $account->waha_session_name,
                chatId: $target['chat_id'],
                mimeType: $bannerAsset->mime_type,
                base64Data: base64_encode($bytes),
                caption: $caption !== '' ? $caption : null,
                filename: $bannerAsset->original_filename ?: 'promo-banner.jpg',
            );
        } else {
            $sendResult = $this->waha->sendText(
                sessionName: $account->waha_session_name,
                chatId: $target['chat_id'],
                text: $caption,
            );
        }

        $nowUtc = CarbonImmutable::now('UTC');

        if (filter_var($input['save_default_staging_phone'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $account->update(['default_staging_phone' => $target['phone']]);
        }

        $savedTemplate = $existingTemplate;
        if (filter_var($input['save_as_template'] ?? false, FILTER_VALIDATE_BOOLEAN) || $existingTemplate !== null) {
            $inputForTpl = array_merge($input, [
                'banner_media_asset_id' => $bannerAsset?->id,
                'remove_banner' => $bannerAsset === null,
            ]);
            $savedTemplate = $this->saveTemplate($actor, $inputForTpl, null, $existingTemplate);
            $savedTemplate->update([
                'last_staged_phone' => $target['phone'],
                'last_staged_chat_id' => $target['chat_id'],
                'last_staged_provider_message_id' => $sendResult->providerMessageId,
                'last_staged_at' => $nowUtc,
            ]);
        }

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'group_forward.promo_staged',
            'subject_type' => $savedTemplate !== null ? PromoTemplate::class : WhatsappAccount::class,
            'subject_id' => $savedTemplate?->id ?? $account->id,
            'metadata' => [
                'staging_phone' => $target['phone'],
                'provider_message_id' => $sendResult->providerMessageId,
                'has_media' => $bannerAsset !== null,
            ],
            'ip_address' => $ipAddress,
            'created_at' => $nowUtc,
        ]);

        return [
            'provider_message_id' => $sendResult->providerMessageId,
            'chat_id' => $target['chat_id'],
            'staging_phone' => $target['phone'],
            'has_media' => $bannerAsset !== null,
            'caption' => $caption,
            'preview' => mb_substr($caption !== '' ? $caption : '[Banner Promo]', 0, 500),
            'sender_label' => 'Promo Studio (+'.$target['phone'].')',
            'banner_media_asset_id' => $bannerAsset?->id,
            'banner_url' => $bannerAsset !== null ? "/media/{$bannerAsset->id}" : null,
            'template_id' => $savedTemplate?->id,
        ];
    }

    private function nullableTrim(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $maxLength);
    }
}

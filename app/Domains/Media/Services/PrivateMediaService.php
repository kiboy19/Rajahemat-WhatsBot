<?php

namespace App\Domains\Media\Services;

use App\Models\MediaAsset;
use App\Models\User;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PrivateMediaService
{
    public const MAX_BYTES = 5_242_880; // 5 MB

    public const ALLOWED_UPLOAD_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public const ALLOWED_INBOUND_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public function storeUploadedImage(UploadedFile $file, User $uploader): MediaAsset
    {
        $bytes = $file->get();
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['image' => 'File gambar kosong atau tidak dapat dibaca.']);
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['image' => 'Ukuran gambar maksimal 5 MB.']);
        }

        $detectedMime = $this->detectRealMime($bytes);
        if (! isset(self::ALLOWED_UPLOAD_IMAGE_MIMES[$detectedMime])) {
            throw ValidationException::withMessages(['image' => 'Format gambar wajib JPEG, PNG, atau WebP yang valid.']);
        }

        return $this->persistBytes(
            bytes: $bytes,
            mimeType: $detectedMime,
            extension: self::ALLOWED_UPLOAD_IMAGE_MIMES[$detectedMime],
            originalFilename: $file->getClientOriginalName(),
            uploaderId: $uploader->id,
            directory: 'outbound',
        );
    }

    /**
     * @return array{asset: ?MediaAsset, placeholder: ?string}
     */
    public function downloadWahaInboundMedia(string $wahaMediaUrl, ?string $hintMimeType = null): array
    {
        $cleanHint = $hintMimeType !== null ? trim(explode(';', strtolower(trim($hintMimeType)))[0]) : null;
        if ($cleanHint === '') {
            $cleanHint = null;
        }
        if ($cleanHint !== null && ! isset(self::ALLOWED_INBOUND_MIMES[$cleanHint])) {
            return [
                'asset' => null,
                'placeholder' => "[Media: {$cleanHint} tidak diunduh]",
            ];
        }

        if (! $this->matchesAllowedWahaOrigin($wahaMediaUrl)) {
            return [
                'asset' => null,
                'placeholder' => '[Media: sumber tidak valid tidak diunduh]',
            ];
        }

        try {
            $response = Http::withHeaders(['X-Api-Key' => (string) config('waha.api_key')])
                ->withOptions(['stream' => true])
                ->withoutRedirecting()
                ->connectTimeout((int) config('waha.connect_timeout', 5))
                ->timeout((int) config('waha.timeout', 25))
                ->get($wahaMediaUrl);
        } catch (Throwable) {
            return [
                'asset' => null,
                'placeholder' => '[Media: gagal diunduh dari WAHA]',
            ];
        }

        if (! $response->successful()) {
            return [
                'asset' => null,
                'placeholder' => '[Media: tidak tersedia di WAHA]',
            ];
        }

        $contentLength = $response->header('Content-Length');
        if (is_numeric($contentLength) && (int) $contentLength > self::MAX_BYTES) {
            return [
                'asset' => null,
                'placeholder' => '[Media: melebihi batas 5 MB tidak diunduh]',
            ];
        }

        $stream = $response->toPsrResponse()->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $bytes = '';
        while (! $stream->eof()) {
            $chunk = $stream->read(65536);
            if ($chunk === '') {
                break;
            }
            $bytes .= $chunk;
            if (strlen($bytes) > self::MAX_BYTES) {
                $stream->close();

                return [
                    'asset' => null,
                    'placeholder' => '[Media: melebihi batas 5 MB tidak diunduh]',
                ];
            }
        }

        if ($bytes === '') {
            return [
                'asset' => null,
                'placeholder' => '[Media: tidak tersedia di WAHA]',
            ];
        }

        $detectedMime = $this->detectRealMime($bytes);
        if (! isset(self::ALLOWED_INBOUND_MIMES[$detectedMime])) {
            $label = $cleanHint ?? $detectedMime;

            return [
                'asset' => null,
                'placeholder' => "[Media: {$label} tidak diunduh]",
            ];
        }

        $pathName = basename((string) parse_url($wahaMediaUrl, PHP_URL_PATH));
        $asset = $this->persistBytes(
            bytes: $bytes,
            mimeType: $detectedMime,
            extension: self::ALLOWED_INBOUND_MIMES[$detectedMime],
            originalFilename: $pathName !== '' ? $pathName : null,
            uploaderId: null,
            directory: 'inbound',
        );

        return [
            'asset' => $asset,
            'placeholder' => null,
        ];
    }

    public function readAsBase64(MediaAsset $asset): string
    {
        $bytes = Storage::disk($asset->disk)->get($asset->storage_path);

        return base64_encode((string) $bytes);
    }

    private function persistBytes(
        string $bytes,
        string $mimeType,
        string $extension,
        ?string $originalFilename,
        ?int $uploaderId,
        string $directory,
    ): MediaAsset {
        $storagePath = sprintf(
            '%s/%s/%s.%s',
            $directory,
            now('UTC')->format('Y/m'),
            Str::uuid()->toString(),
            $extension,
        );

        Storage::disk('private_media')->put($storagePath, $bytes);

        return MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => $storagePath,
            'original_filename' => $originalFilename !== null ? mb_substr($originalFilename, 0, 255) : null,
            'mime_type' => $mimeType,
            'size_bytes' => strlen($bytes),
            'sha256_hash' => hash('sha256', $bytes),
            'uploaded_by_user_id' => $uploaderId,
            'expires_at' => now('UTC')->addDays(max(1, (int) config('retention.media_assets_days', 90))),
            'created_at' => now('UTC'),
        ]);
    }

    private function detectRealMime(string $bytes): string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->buffer($bytes);

        return is_string($detected) ? strtolower(trim($detected)) : 'application/octet-stream';
    }

    private function matchesAllowedWahaOrigin(string $url): bool
    {
        $target = parse_url($url);
        $base = parse_url((string) config('waha.base_url', ''));

        if (! is_array($target) || ! is_array($base)) {
            return false;
        }

        if (isset($target['user']) || isset($target['pass'])) {
            return false;
        }

        $targetScheme = strtolower((string) ($target['scheme'] ?? ''));
        $baseScheme = strtolower((string) ($base['scheme'] ?? ''));
        if (! in_array($targetScheme, ['http', 'https'], true) || $targetScheme !== $baseScheme) {
            return false;
        }

        $targetHost = strtolower((string) ($target['host'] ?? ''));
        $baseHost = strtolower((string) ($base['host'] ?? ''));
        if ($targetHost === '' || $targetHost !== $baseHost) {
            return false;
        }

        $targetPort = (int) ($target['port'] ?? ($targetScheme === 'https' ? 443 : 80));
        $basePort = (int) ($base['port'] ?? ($baseScheme === 'https' ? 443 : 80));

        return $targetPort === $basePort;
    }
}

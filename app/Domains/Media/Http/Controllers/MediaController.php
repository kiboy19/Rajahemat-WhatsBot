<?php

namespace App\Domains\Media\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaController extends Controller
{
    public function show(MediaAsset $mediaAsset): StreamedResponse
    {
        Gate::authorize('view', $mediaAsset);

        $disk = Storage::disk($mediaAsset->disk);
        abort_unless($disk->exists($mediaAsset->storage_path), 404);

        $disposition = str_starts_with($mediaAsset->mime_type, 'image/') ? 'inline' : 'attachment';
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($mediaAsset->original_filename ?: 'media'));

        return $disk->response($mediaAsset->storage_path, $safeName, [
            'Content-Type' => $mediaAsset->mime_type,
            'Content-Disposition' => "{$disposition}; filename=\"{$safeName}\"",
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

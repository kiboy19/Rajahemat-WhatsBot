<?php

namespace App\Domains\Waha\Data;

readonly class WahaQrCode
{
    public function __construct(
        public string $mimeType,
        public string $base64Data,
    ) {}
}

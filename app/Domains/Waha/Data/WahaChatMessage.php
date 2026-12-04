<?php

namespace App\Domains\Waha\Data;

use Carbon\CarbonImmutable;

readonly class WahaChatMessage
{
    public function __construct(
        public string $providerMessageId,
        public bool $fromMe,
        public ?string $body,
        public CarbonImmutable $timestampUtc,
        public bool $hasMedia = false,
        public ?string $mediaType = null,
        public ?string $senderName = null,
    ) {}
}

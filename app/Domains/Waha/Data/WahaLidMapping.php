<?php

namespace App\Domains\Waha\Data;

readonly class WahaLidMapping
{
    public function __construct(
        public string $lid,
        public ?string $phoneE164,
        public ?string $chatId,
    ) {}
}

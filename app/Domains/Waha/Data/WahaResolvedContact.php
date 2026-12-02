<?php

namespace App\Domains\Waha\Data;

readonly class WahaResolvedContact
{
    public function __construct(
        public string $lid,
        public ?string $phoneE164,
        public ?string $chatId,
    ) {}
}

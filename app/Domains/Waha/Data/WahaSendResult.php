<?php

namespace App\Domains\Waha\Data;

readonly class WahaSendResult
{
    public function __construct(
        public string $providerMessageId,
    ) {}
}

<?php

namespace App\Domains\Waha\Data;

readonly class WahaSessionInfo
{
    public function __construct(
        public string $sessionName,
        public string $status,
        public ?string $connectedWaId = null,
        public ?string $connectedPhoneE164 = null,
        public ?string $pushName = null,
    ) {}
}

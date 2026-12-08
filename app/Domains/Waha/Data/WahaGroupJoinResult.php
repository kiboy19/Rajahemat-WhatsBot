<?php

namespace App\Domains\Waha\Data;

readonly class WahaGroupJoinResult
{
    public function __construct(
        public ?string $groupJid,
        public bool $pendingApproval = false,
        public ?string $rawMessage = null,
    ) {}
}

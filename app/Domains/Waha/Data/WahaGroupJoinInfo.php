<?php

namespace App\Domains\Waha\Data;

readonly class WahaGroupJoinInfo
{
    public function __construct(
        public ?string $groupJid,
        public ?string $subject,
        public bool $isAnnounce = false,
        public ?int $participantCount = null,
    ) {}
}

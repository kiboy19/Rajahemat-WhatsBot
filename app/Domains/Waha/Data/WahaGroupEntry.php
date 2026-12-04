<?php

namespace App\Domains\Waha\Data;

readonly class WahaGroupEntry
{
    public function __construct(
        public string $groupJid,
        public string $subject,
        public bool $isAnnounce,
        public ?int $participantCount = null,
    ) {}
}

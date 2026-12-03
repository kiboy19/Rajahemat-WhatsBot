<?php

namespace App\Domains\Automation\Data;

readonly class ScheduleDecision
{
    public function __construct(
        public bool $isOpen,
        public string $reason,
        public ?string $windowKey = null,
        public ?string $replyText = null,
    ) {}
}

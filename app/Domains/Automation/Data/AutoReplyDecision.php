<?php

namespace App\Domains\Automation\Data;

readonly class AutoReplyDecision
{
    public function __construct(
        public string $stage,
        public ?int $outboundMessageId = null,
    ) {}
}

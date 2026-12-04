<?php

namespace App\Domains\Outbound\Data;

use Carbon\CarbonImmutable;

readonly class PostSendPacingPlan
{
    public function __construct(
        public int $delaySeconds,
        public CarbonImmutable $nextDispatchAtUtc,
        public int $nextBatchSentCount,
        public bool $isBatchCooldown,
        public ?string $statusNote,
    ) {}
}

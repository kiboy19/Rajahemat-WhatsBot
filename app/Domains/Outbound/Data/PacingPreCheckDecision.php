<?php

namespace App\Domains\Outbound\Data;

use Carbon\CarbonImmutable;

readonly class PacingPreCheckDecision
{
    public const ACTION_ALLOW = 'allow';
    public const ACTION_DEFER = 'defer';
    public const ACTION_PAUSE = 'pause';

    public function __construct(
        public string $action,
        public ?string $reason = null,
        public ?CarbonImmutable $nextDispatchAtUtc = null,
        public ?string $statusNote = null,
    ) {}

    public static function allow(): self
    {
        return new self(action: self::ACTION_ALLOW);
    }

    public static function defer(string $reason, CarbonImmutable $nextDispatchAtUtc, string $statusNote): self
    {
        return new self(
            action: self::ACTION_DEFER,
            reason: $reason,
            nextDispatchAtUtc: $nextDispatchAtUtc,
            statusNote: $statusNote,
        );
    }

    public static function pause(string $reason, string $statusNote): self
    {
        return new self(
            action: self::ACTION_PAUSE,
            reason: $reason,
            nextDispatchAtUtc: null,
            statusNote: $statusNote,
        );
    }
}

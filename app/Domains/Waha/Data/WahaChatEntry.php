<?php

namespace App\Domains\Waha\Data;

readonly class WahaChatEntry
{
    public function __construct(
        public string $id,
        public ?string $name,
        public ?int $lastMessageTimestampUtc,
    ) {}
}

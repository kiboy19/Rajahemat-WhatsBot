<?php

namespace App\Domains\Waha\Data;

readonly class WahaContactEntry
{
    public function __construct(
        public string $id,
        public ?string $phoneE164,
        public ?string $name,
        public ?string $pushName,
        public bool $isMe,
        public bool $isGroup,
        public ?bool $isMyContact,
    ) {}
}

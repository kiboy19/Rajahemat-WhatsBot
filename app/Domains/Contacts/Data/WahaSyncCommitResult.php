<?php

namespace App\Domains\Contacts\Data;

readonly class WahaSyncCommitResult
{
    public function __construct(
        public int $created,
        public int $updated,
        public int $optedInApplied,
        public int $skippedOptedOut,
    ) {}
}

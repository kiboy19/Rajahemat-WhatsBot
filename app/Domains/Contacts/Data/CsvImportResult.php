<?php

namespace App\Domains\Contacts\Data;

readonly class CsvImportResult
{
    /**
     * @param  list<string>  $rowErrors
     */
    public function __construct(
        public int $created,
        public int $updated,
        public int $optedInApplied,
        public int $skippedOptedOut,
        public int $invalidRows,
        public array $rowErrors = [],
    ) {}
}

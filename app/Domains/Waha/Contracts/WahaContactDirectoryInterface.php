<?php

namespace App\Domains\Waha\Contracts;

use App\Domains\Waha\Data\WahaChatEntry;
use App\Domains\Waha\Data\WahaContactEntry;
use App\Domains\Waha\Data\WahaLidMapping;

interface WahaContactDirectoryInterface
{
    /**
     * @return list<WahaContactEntry>
     */
    public function listContacts(string $sessionName, int $limit = 500, int $offset = 0): array;

    /**
     * @return list<WahaChatEntry>
     */
    public function listChats(string $sessionName, int $limit = 500, int $offset = 0): array;

    /**
     * @return list<WahaLidMapping>
     */
    public function listLids(string $sessionName, int $limit = 1000, int $offset = 0): array;
}

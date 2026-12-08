<?php

namespace App\Domains\Waha\Contracts;

use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaGroupEntry;
use App\Domains\Waha\Data\WahaGroupJoinInfo;
use App\Domains\Waha\Data\WahaGroupJoinResult;
use App\Domains\Waha\Data\WahaSendResult;

interface WahaGroupGatewayInterface
{
    /**
     * @return list<WahaGroupEntry>
     */
    public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array;

    public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult;

    /**
     * @return list<WahaChatMessage>
     */
    public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 20): array;

    public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo;

    public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult;
}

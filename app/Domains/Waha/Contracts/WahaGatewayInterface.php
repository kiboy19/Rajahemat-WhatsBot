<?php

namespace App\Domains\Waha\Contracts;

use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;

interface WahaGatewayInterface
{
    public function createAndStartSession(string $sessionName): WahaSessionInfo;

    public function getSession(string $sessionName): WahaSessionInfo;

    public function stopSession(string $sessionName): void;

    public function logoutSession(string $sessionName): void;

    public function getQrCode(string $sessionName): WahaQrCode;

    public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult;

    public function sendImage(
        string $sessionName,
        string $chatId,
        string $mimeType,
        string $base64Data,
        ?string $caption = null,
        ?string $filename = null,
    ): WahaSendResult;

    public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact;

    /**
     * @return list<WahaChatMessage>
     */
    public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array;
}

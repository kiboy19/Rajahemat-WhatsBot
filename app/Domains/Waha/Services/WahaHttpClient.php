<?php

namespace App\Domains\Waha\Services;

use App\Domains\Waha\Contracts\WahaContactDirectoryInterface;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Data\WahaChatEntry;
use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaContactEntry;
use App\Domains\Waha\Data\WahaGroupEntry;
use App\Domains\Waha\Data\WahaGroupJoinInfo;
use App\Domains\Waha\Data\WahaGroupJoinResult;
use App\Domains\Waha\Data\WahaLidMapping;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class WahaHttpClient implements WahaGatewayInterface, WahaContactDirectoryInterface, WahaGroupGatewayInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 25,
    ) {}

    public function createAndStartSession(string $sessionName): WahaSessionInfo
    {
        $response = $this->request(fn (PendingRequest $http) => $http->post('/api/sessions', [
            'name' => $sessionName,
            'start' => true,
        ]));

        // WAHA returns 422/409 when a session with this name already exists (e.g. STOPPED/FAILED).
        // Fall back to starting the existing session so reconnect never gets trapped.
        if (in_array($response->status(), [409, 422], true)) {
            $encoded = rawurlencode($sessionName);
            $startResponse = $this->request(fn (PendingRequest $http) => $http->post("/api/sessions/{$encoded}/start"));

            if (in_array($startResponse->status(), [409, 422], true)) {
                return $this->getSession($sessionName);
            }

            $this->throwIfFailed($startResponse, ambiguousOnServerError: false);
            $startJson = $this->jsonArray($startResponse);

            return isset($startJson['status'])
                ? $this->parseSessionInfo($sessionName, $startJson)
                : $this->getSession($sessionName);
        }

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        return $this->parseSessionInfo($sessionName, $this->jsonArray($response));
    }

    public function getSession(string $sessionName): WahaSessionInfo
    {
        $encoded = rawurlencode($sessionName);
        $response = $this->request(fn (PendingRequest $http) => $http->get("/api/sessions/{$encoded}"));

        if ($response->status() === 404) {
            return new WahaSessionInfo($sessionName, 'disconnected');
        }

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        return $this->parseSessionInfo($sessionName, $this->jsonArray($response));
    }

    public function stopSession(string $sessionName): void
    {
        $encoded = rawurlencode($sessionName);
        $response = $this->request(fn (PendingRequest $http) => $http->post("/api/sessions/{$encoded}/stop"));

        if ($response->status() === 404) {
            return;
        }

        $this->throwIfFailed($response, ambiguousOnServerError: false);
    }

    public function logoutSession(string $sessionName): void
    {
        $encoded = rawurlencode($sessionName);

        // 1. Best-effort logout (may return 404/422/500 if device was already unlinked from phone or stopped).
        try {
            $this->request(fn (PendingRequest $http) => $http->post("/api/sessions/{$encoded}/logout"));
        } catch (\Throwable) {
            // Continue to stop & delete stale session store.
        }

        // 2. Best-effort stop before deleting GOWS session files.
        try {
            $this->request(fn (PendingRequest $http) => $http->post("/api/sessions/{$encoded}/stop"));
        } catch (\Throwable) {
            // Continue to delete session.
        }

        // 3. Delete session completely in WAHA so wrong-phone / revoked auth state is wiped clean.
        $deleteResponse = $this->request(fn (PendingRequest $http) => $http->delete("/api/sessions/{$encoded}"));

        if ($deleteResponse->status() === 404) {
            return;
        }

        $this->throwIfFailed($deleteResponse, ambiguousOnServerError: false);
    }

    public function getQrCode(string $sessionName): WahaQrCode
    {
        $encoded = rawurlencode($sessionName);
        $response = $this->request(fn (PendingRequest $http) => $http
            ->withHeaders(['Accept' => 'image/png'])
            ->get("/api/{$encoded}/auth/qr", ['format' => 'image']));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $mimeType = $response->header('Content-Type') ?: 'image/png';

        return new WahaQrCode(
            mimeType: explode(';', $mimeType)[0],
            base64Data: base64_encode($response->body()),
        );
    }

    public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
    {
        $response = $this->request(fn (PendingRequest $http) => $http->post('/api/sendText', [
            'session' => $sessionName,
            'chatId' => $chatId,
            'text' => $text,
        ]));

        $this->throwIfFailed($response, ambiguousOnServerError: true);

        return $this->buildSendResult($response);
    }

    public function sendImage(
        string $sessionName,
        string $chatId,
        string $mimeType,
        string $base64Data,
        ?string $caption = null,
        ?string $filename = null,
    ): WahaSendResult {
        $payload = [
            'session' => $sessionName,
            'chatId' => $chatId,
            'file' => [
                'mimetype' => $mimeType,
                'filename' => $filename ?? 'image',
                'data' => $base64Data,
            ],
        ];

        if ($caption !== null && $caption !== '') {
            $payload['caption'] = $caption;
        }

        $response = $this->request(fn (PendingRequest $http) => $http->post('/api/sendImage', $payload));

        $this->throwIfFailed($response, ambiguousOnServerError: true);

        return $this->buildSendResult($response);
    }

    public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
    {
        $encodedSession = rawurlencode($sessionName);
        $encodedLid = rawurlencode($lid);

        $response = $this->request(fn (PendingRequest $http) => $http->get("/api/{$encodedSession}/lids/{$encodedLid}"));

        if ($response->status() === 404) {
            return null;
        }

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $data = $this->jsonArray($response);
        $pn = is_string($data['pn'] ?? null) ? $data['pn'] : null;

        return new WahaResolvedContact(
            lid: is_string($data['lid'] ?? null) ? $data['lid'] : $lid,
            phoneE164: $this->extractPhoneE164($pn),
            chatId: $pn,
        );
    }

    public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
    {
        $encodedSession = rawurlencode($sessionName);
        $encodedChat = rawurlencode($chatId);

        $response = $this->request(fn (PendingRequest $http) => $http->get(
            "/api/{$encodedSession}/chats/{$encodedChat}/messages",
            [
                'limit' => $limit,
                'downloadMedia' => 'false',
            ],
        ));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $items = $this->jsonArray($response);

        $messages = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $this->extractMessageId($item);
            if ($id === '') {
                continue;
            }

            $media = is_array($item['media'] ?? null) ? $item['media'] : null;
            $hasMedia = (bool) ($item['hasMedia'] ?? ($media !== null && $media !== []));
            $mediaType = $this->firstNonEmptyString(
                $media['mimetype'] ?? null,
                $item['type'] ?? null,
            );
            $dataObj = is_array($item['_data'] ?? null) ? $item['_data'] : [];
            $senderName = $this->firstNonEmptyString(
                $item['notifyName'] ?? null,
                $dataObj['notifyName'] ?? null,
                $item['pushName'] ?? null,
                $item['author'] ?? null,
            );

            $messages[] = new WahaChatMessage(
                providerMessageId: $id,
                fromMe: (bool) ($item['fromMe'] ?? false),
                body: is_string($item['body'] ?? null) ? $item['body'] : null,
                timestampUtc: $this->parseTimestamp($item['timestamp'] ?? null),
                hasMedia: $hasMedia,
                mediaType: $hasMedia ? $mediaType : null,
                senderName: $senderName,
            );
        }

        return $messages;
    }

    public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array
    {
        $encodedSession = rawurlencode($sessionName);

        $response = $this->request(fn (PendingRequest $http) => $http->get("/api/{$encodedSession}/groups", [
            'exclude' => 'participants',
            'limit' => $limit,
            'offset' => $offset,
        ]));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $items = $this->jsonArray($response);
        $groups = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $jid = $this->extractMessageId($item);
            if ($jid === '' && is_string($item['JID'] ?? null)) {
                $jid = trim($item['JID']);
            }
            if ($jid === '' || ! str_ends_with(strtolower($jid), '@g.us')) {
                continue;
            }

            $subject = $this->firstNonEmptyString(
                $item['subject'] ?? null,
                $item['name'] ?? null,
                $item['Name'] ?? null,
            ) ?? $jid;

            $isAnnounce = (bool) ($item['announce'] ?? $item['IsAnnounce'] ?? $item['isAnnounce'] ?? false);
            $participantCount = null;
            if (is_numeric($item['size'] ?? null)) {
                $participantCount = (int) $item['size'];
            } elseif (is_array($item['participants'] ?? null)) {
                $participantCount = count($item['participants']);
            }

            $groups[] = new WahaGroupEntry(
                groupJid: $jid,
                subject: mb_substr($subject, 0, 255),
                isAnnounce: $isAnnounce,
                participantCount: $participantCount,
            );
        }

        return $groups;
    }

    public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult
    {
        $response = $this->request(fn (PendingRequest $http) => $http->post('/api/forwardMessage', [
            'session' => $sessionName,
            'chatId' => $chatId,
            'messageId' => $messageId,
        ]));

        $this->throwIfFailed($response, ambiguousOnServerError: true);

        return $this->buildSendResult($response);
    }

    public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo
    {
        $response = $this->request(fn (PendingRequest $http) => $http->get(
            "/api/{$sessionName}/groups/join-info",
            ['code' => $inviteCodeOrUrl],
        ));

        if ($response->failed()) {
            return null;
        }

        $data = $this->jsonArray($response);
        if ($data === []) {
            return null;
        }

        $jid = $this->firstNonEmptyString(
            is_string($data['id'] ?? null) ? $data['id'] : null,
            is_string($data['jid'] ?? null) ? $data['jid'] : null,
            is_string($data['JID'] ?? null) ? $data['JID'] : null,
            is_array($data['id'] ?? null) && is_string($data['id']['_serialized'] ?? null) ? $data['id']['_serialized'] : null,
        );

        $subject = $this->firstNonEmptyString(
            $data['subject'] ?? null,
            $data['name'] ?? null,
            $data['Name'] ?? null,
        );

        $isAnnounce = (bool) ($data['announce'] ?? $data['IsAnnounce'] ?? $data['isAnnounce'] ?? false);
        $participantCount = null;
        if (is_numeric($data['size'] ?? null)) {
            $participantCount = (int) $data['size'];
        } elseif (is_numeric($data['ParticipantCount'] ?? null)) {
            $participantCount = (int) $data['ParticipantCount'];
        } elseif (is_array($data['participants'] ?? null)) {
            $participantCount = count($data['participants']);
        }

        return new WahaGroupJoinInfo(
            groupJid: $jid !== null && str_ends_with(strtolower($jid), '@g.us') ? $jid : null,
            subject: $subject !== null ? mb_substr($subject, 0, 255) : null,
            isAnnounce: $isAnnounce,
            participantCount: $participantCount,
        );
    }

    public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult
    {
        $response = $this->request(fn (PendingRequest $http) => $http->post(
            "/api/{$sessionName}/groups/join",
            ['code' => $inviteCodeOrUrl],
        ));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $data = $this->jsonArray($response);
        $rawBody = trim((string) $response->body());

        $jid = $this->firstNonEmptyString(
            is_string($data['id'] ?? null) ? $data['id'] : null,
            is_string($data['jid'] ?? null) ? $data['jid'] : null,
            is_string($data['JID'] ?? null) ? $data['JID'] : null,
            is_array($data['id'] ?? null) && is_string($data['id']['_serialized'] ?? null) ? $data['id']['_serialized'] : null,
        );

        if ($jid === null && preg_match('/([0-9\-]+@g\.us)/i', $rawBody, $m) === 1) {
            $jid = $m[1];
        }

        $rawMessage = $this->firstNonEmptyString(
            $data['message'] ?? null,
            $data['status'] ?? null,
            $rawBody !== '' ? mb_substr($rawBody, 0, 300) : null,
        );

        $lowerMsg = strtolower((string) $rawMessage);
        $pendingApproval = $response->status() === 202
            || str_contains($lowerMsg, 'approval')
            || str_contains($lowerMsg, 'join request')
            || str_contains($lowerMsg, 'pending_approval')
            || str_contains($lowerMsg, 'awaiting');

        return new WahaGroupJoinResult(
            groupJid: $jid !== null && str_ends_with(strtolower($jid), '@g.us') ? $jid : null,
            pendingApproval: $pendingApproval,
            rawMessage: $rawMessage,
        );
    }

    public function listContacts(string $sessionName, int $limit = 500, int $offset = 0): array
    {
        $response = $this->request(fn (PendingRequest $http) => $http->get('/api/contacts/all', [
            'session' => $sessionName,
            'limit' => $limit,
            'offset' => $offset,
        ]));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $items = $this->jsonArray($response);
        $entries = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $this->extractMessageId($item);
            if ($id === '') {
                continue;
            }

            $lowerId = strtolower($id);
            $isGroup = (bool) ($item['isGroup'] ?? false) || str_ends_with($lowerId, '@g.us');
            $isNonPhoneId = $isGroup
                || str_ends_with($lowerId, '@lid')
                || str_ends_with($lowerId, '@broadcast')
                || str_ends_with($lowerId, '@newsletter');

            $phoneE164 = $isNonPhoneId ? null : $this->extractPhoneE164($id);

            if (! $isNonPhoneId && $phoneE164 === null && is_string($item['number'] ?? null)) {
                $phoneE164 = $this->extractDigitsPhoneE164($item['number']);
            }

            $name = $this->firstNonEmptyString($item['name'] ?? null, $item['shortName'] ?? null);
            $pushName = $this->firstNonEmptyString($item['pushname'] ?? null, $item['pushName'] ?? null);

            $entries[] = new WahaContactEntry(
                id: $id,
                phoneE164: $phoneE164,
                name: $name,
                pushName: $pushName,
                isMe: (bool) ($item['isMe'] ?? false),
                isGroup: $isGroup,
                isMyContact: array_key_exists('isMyContact', $item) && is_bool($item['isMyContact'])
                    ? $item['isMyContact']
                    : null,
            );
        }

        return $entries;
    }

    public function listChats(string $sessionName, int $limit = 500, int $offset = 0): array
    {
        $encodedSession = rawurlencode($sessionName);

        $response = $this->request(fn (PendingRequest $http) => $http->get("/api/{$encodedSession}/chats", [
            'limit' => $limit,
            'offset' => $offset,
        ]));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $items = $this->jsonArray($response);
        $entries = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $this->extractMessageId($item);
            if ($id === '') {
                continue;
            }

            $name = $this->firstNonEmptyString(
                $item['name'] ?? null,
                $item['pushName'] ?? null,
                $item['pushname'] ?? null,
            );
            $lastMessage = is_array($item['lastMessage'] ?? null) ? $item['lastMessage'] : null;
            $rawTs = $item['timestamp'] ?? ($lastMessage['timestamp'] ?? null);

            $entries[] = new WahaChatEntry(
                id: $id,
                name: $name,
                lastMessageTimestampUtc: $this->parseOptionalTimestampSeconds($rawTs),
            );
        }

        return $entries;
    }

    public function listLids(string $sessionName, int $limit = 1000, int $offset = 0): array
    {
        $encodedSession = rawurlencode($sessionName);

        $response = $this->request(fn (PendingRequest $http) => $http->get("/api/{$encodedSession}/lids", [
            'limit' => $limit,
            'offset' => $offset,
        ]));

        if (in_array($response->status(), [404, 405, 501], true)) {
            return [];
        }

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $items = $this->jsonArray($response);
        $mappings = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $lid = is_string($item['lid'] ?? null) ? trim($item['lid']) : '';
            if ($lid === '') {
                continue;
            }

            $pn = is_string($item['pn'] ?? null) ? trim($item['pn']) : null;
            $phoneE164 = $this->extractPhoneE164($pn);
            if ($phoneE164 === null && $pn !== null && ! str_contains($pn, '@')) {
                $phoneE164 = $this->extractDigitsPhoneE164($pn);
            }

            $mappings[] = new WahaLidMapping(
                lid: $lid,
                phoneE164: $phoneE164,
                chatId: $pn !== '' ? $pn : null,
            );
        }

        return $mappings;
    }

    private function parseOptionalTimestampSeconds(mixed $raw): ?int
    {
        if (! is_numeric($raw)) {
            return null;
        }

        $int = (int) $raw;
        if ($int > 1_000_000_000_000) {
            $int = intdiv($int, 1000);
        }

        return $int > 0 ? $int : null;
    }

    private function buildSendResult(Response $response): WahaSendResult
    {
        $messageId = $this->extractMessageId($this->jsonArray($response));
        if ($messageId === '') {
            throw new WahaAmbiguousTimeoutException('WAHA returned 2xx without provider message id.');
        }

        return new WahaSendResult(providerMessageId: $messageId);
    }

    private function jsonArray(Response $response): array
    {
        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    private function request(callable $callback): Response
    {
        $http = Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withHeaders(['X-Api-Key' => $this->apiKey])
            ->acceptJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);

        try {
            return $callback($http);
        } catch (ConnectionException $e) {
            throw new WahaAmbiguousTimeoutException(
                $this->sanitizeMessage('WAHA request timed out or connection reset: '.$e->getMessage()),
                previous: $e,
            );
        }
    }

    private function throwIfFailed(Response $response, bool $ambiguousOnServerError): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $json = $this->jsonArray($response);
        $rawMessage = $json['message'] ?? null;

        if (is_array($rawMessage)) {
            $rawError = implode('; ', array_map(
                static fn (mixed $item): string => is_scalar($item) ? (string) $item : '',
                $rawMessage,
            ));
        } elseif (is_string($rawMessage) && $rawMessage !== '') {
            $rawError = $rawMessage;
        } else {
            $rawError = "HTTP {$status}";
        }

        $sanitized = $this->sanitizeMessage("WAHA API error ({$status}): {$rawError}");

        if ($ambiguousOnServerError && $status >= 500) {
            throw new WahaAmbiguousTimeoutException($sanitized, $status);
        }

        throw new WahaClientException($sanitized, $status);
    }

    private function parseSessionInfo(string $fallbackName, array $data): WahaSessionInfo
    {
        $rawStatus = strtoupper((string) ($data['status'] ?? 'STOPPED'));
        $status = match ($rawStatus) {
            'WORKING' => 'working',
            'SCAN_QR_CODE' => 'scan_qr',
            'STARTING' => 'starting',
            'FAILED' => 'failed',
            default => 'disconnected',
        };

        $connectedWaId = is_string($data['me']['id'] ?? null) ? $data['me']['id'] : null;

        return new WahaSessionInfo(
            sessionName: is_string($data['name'] ?? null) ? $data['name'] : $fallbackName,
            status: $status,
            connectedWaId: $connectedWaId,
            connectedPhoneE164: $this->extractPhoneE164($connectedWaId),
            pushName: is_string($data['me']['pushName'] ?? null) ? $data['me']['pushName'] : null,
        );
    }

    private function extractMessageId(array $data): string
    {
        $id = $data['id'] ?? '';
        if (is_string($id)) {
            return $id;
        }
        if (is_array($id) && is_string($id['_serialized'] ?? null)) {
            return $id['_serialized'];
        }

        return '';
    }

    private function extractPhoneE164(?string $waId): ?string
    {
        if ($waId === null || ! str_contains($waId, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $waId, 2);
        if (! in_array(strtolower($domain), ['c.us', 's.whatsapp.net'], true)) {
            return null;
        }

        $userPart = explode(':', $local)[0];

        return ($userPart !== '' && preg_match('/^[1-9]\d{7,14}$/', $userPart) === 1) ? '+'.$userPart : null;
    }

    private function extractDigitsPhoneE164(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return ($digits !== '' && preg_match('/^[1-9]\d{7,14}$/', $digits) === 1) ? '+'.$digits : null;
    }

    private function firstNonEmptyString(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function parseTimestamp(mixed $raw): CarbonImmutable
    {
        if (is_numeric($raw)) {
            $int = (int) $raw;
            if ($int > 1_000_000_000_000) {
                $int = intdiv($int, 1000);
            }
            if ($int > 0) {
                return CarbonImmutable::createFromTimestampUTC($int);
            }
        }

        return CarbonImmutable::now('UTC');
    }

    private function sanitizeMessage(string $message): string
    {
        if ($this->apiKey !== '') {
            $message = str_replace($this->apiKey, '[REDACTED]', $message);
        }

        return $message;
    }
}

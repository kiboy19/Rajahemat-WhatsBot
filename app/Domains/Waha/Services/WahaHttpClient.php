<?php

namespace App\Domains\Waha\Services;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaChatMessage;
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

class WahaHttpClient implements WahaGatewayInterface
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

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        return $this->parseSessionInfo($sessionName, $response->json() ?? []);
    }

    public function getSession(string $sessionName): WahaSessionInfo
    {
        $encoded = rawurlencode($sessionName);
        $response = $this->request(fn (PendingRequest $http) => $http->get("/api/sessions/{$encoded}"));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        return $this->parseSessionInfo($sessionName, $response->json() ?? []);
    }

    public function stopSession(string $sessionName): void
    {
        $encoded = rawurlencode($sessionName);
        $response = $this->request(fn (PendingRequest $http) => $http->post("/api/sessions/{$encoded}/stop"));

        $this->throwIfFailed($response, ambiguousOnServerError: false);
    }

    public function logoutSession(string $sessionName): void
    {
        $encoded = rawurlencode($sessionName);
        $response = $this->request(fn (PendingRequest $http) => $http->post("/api/sessions/{$encoded}/logout"));

        $this->throwIfFailed($response, ambiguousOnServerError: false);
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

        return new WahaSendResult(
            providerMessageId: $this->extractMessageId($response->json() ?? []),
        );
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

        return new WahaSendResult(
            providerMessageId: $this->extractMessageId($response->json() ?? []),
        );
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

        $data = $response->json() ?? [];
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
            ['limit' => $limit],
        ));

        $this->throwIfFailed($response, ambiguousOnServerError: false);

        $items = $response->json();
        if (! is_array($items)) {
            return [];
        }

        $messages = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $this->extractMessageId($item);
            if ($id === '') {
                continue;
            }

            $timestamp = isset($item['timestamp']) && is_numeric($item['timestamp'])
                ? CarbonImmutable::createFromTimestampUTC((int) $item['timestamp'])
                : CarbonImmutable::now('UTC');

            $messages[] = new WahaChatMessage(
                providerMessageId: $id,
                fromMe: (bool) ($item['fromMe'] ?? false),
                body: is_string($item['body'] ?? null) ? $item['body'] : null,
                timestampUtc: $timestamp,
            );
        }

        return $messages;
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
        $rawError = is_string($response->json('message'))
            ? $response->json('message')
            : "HTTP {$status}";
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
        if (! in_array($domain, ['c.us', 's.whatsapp.net'], true)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', explode(':', $local)[0]);

        return ($digits !== null && $digits !== '') ? '+'.$digits : null;
    }

    private function sanitizeMessage(string $message): string
    {
        if ($this->apiKey !== '') {
            $message = str_replace($this->apiKey, '[REDACTED]', $message);
        }

        return $message;
    }
}

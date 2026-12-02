<?php

namespace App\Domains\Waha\Services;

use App\Domains\Waha\Data\NormalizedWahaEvent;
use Carbon\CarbonImmutable;

class WahaPayloadNormalizer
{
    public function normalize(array $rawPayload): NormalizedWahaEvent
    {
        $rawEvent = is_string($rawPayload['event'] ?? null) ? trim($rawPayload['event']) : '';
        $eventType = $rawEvent !== '' ? mb_substr($rawEvent, 0, 64) : 'unknown';
        $rawSession = is_string($rawPayload['session'] ?? null) ? trim($rawPayload['session']) : '';
        $sessionName = mb_substr($rawSession, 0, 255);
        $payload = is_array($rawPayload['payload'] ?? null) ? $rawPayload['payload'] : [];

        $timestampUtc = $this->parseTimestamp($payload['timestamp'] ?? $rawPayload['timestamp'] ?? null);

        if ($eventType === 'session.status') {
            return $this->normalizeSessionStatus($eventType, $sessionName, $rawPayload, $payload, $timestampUtc);
        }

        if ($eventType === 'message.ack') {
            return $this->normalizeMessageAck($eventType, $sessionName, $payload, $timestampUtc);
        }

        if (in_array($eventType, ['message', 'message.any'], true)) {
            return $this->normalizeMessage($eventType, $sessionName, $payload, $timestampUtc);
        }

        return $this->ignored(
            eventType: $eventType,
            sessionName: $sessionName,
            dedupSource: 'unsupported|'.$sessionName.'|'.$eventType.'|'.json_encode($rawPayload),
            timestampUtc: $timestampUtc,
            reason: 'unsupported_event',
        );
    }

    private function normalizeSessionStatus(
        string $eventType,
        string $sessionName,
        array $rawPayload,
        array $payload,
        CarbonImmutable $timestampUtc,
    ): NormalizedWahaEvent {
        $rawStatus = strtoupper((string) ($payload['status'] ?? ''));
        if ($sessionName === '' || $rawStatus === '') {
            return $this->ignored($eventType, $sessionName, 'malformed_status|'.json_encode($rawPayload), $timestampUtc, 'malformed_payload');
        }

        $mappedStatus = match ($rawStatus) {
            'WORKING' => 'working',
            'SCAN_QR_CODE' => 'scan_qr',
            'STARTING' => 'starting',
            'FAILED' => 'failed',
            default => 'disconnected',
        };

        $eventId = is_string($rawPayload['id'] ?? null) && $rawPayload['id'] !== ''
            ? $rawPayload['id']
            : (string) $timestampUtc->getTimestamp();

        return new NormalizedWahaEvent(
            eventType: $eventType,
            sessionName: $sessionName,
            dedupKey: hash('sha256', "status|{$sessionName}|{$mappedStatus}|{$eventId}"),
            providerMessageId: null,
            externalChatId: null,
            externalLid: null,
            phoneE164: null,
            fromMe: false,
            body: null,
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: $mappedStatus,
            providerTimestampUtc: $timestampUtc,
            isIgnored: false,
            ignoreReason: null,
        );
    }

    private function normalizeMessageAck(
        string $eventType,
        string $sessionName,
        array $payload,
        CarbonImmutable $timestampUtc,
    ): NormalizedWahaEvent {
        $messageId = $this->extractMessageId($payload);
        $ackLevel = isset($payload['ack']) && is_numeric($payload['ack']) ? (int) $payload['ack'] : null;

        if ($sessionName === '' || $messageId === null || $ackLevel === null) {
            return $this->ignored($eventType, $sessionName, 'malformed_ack|'.json_encode($payload), $timestampUtc, 'malformed_payload');
        }

        $chatId = is_string($payload['from'] ?? null) ? $payload['from'] : null;

        return new NormalizedWahaEvent(
            eventType: $eventType,
            sessionName: $sessionName,
            dedupKey: hash('sha256', "ack|{$sessionName}|{$messageId}|{$ackLevel}"),
            providerMessageId: $messageId,
            externalChatId: $chatId,
            externalLid: $this->extractLid($chatId),
            phoneE164: $this->extractPhoneE164($chatId),
            fromMe: (bool) ($payload['fromMe'] ?? true),
            body: null,
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: $ackLevel,
            sessionStatus: null,
            providerTimestampUtc: $timestampUtc,
            isIgnored: false,
            ignoreReason: null,
        );
    }

    private function normalizeMessage(
        string $eventType,
        string $sessionName,
        array $payload,
        CarbonImmutable $timestampUtc,
    ): NormalizedWahaEvent {
        $fromMe = (bool) ($payload['fromMe'] ?? false);
        $messageId = $this->extractMessageId($payload);
        $to = is_string($payload['to'] ?? null) ? trim($payload['to']) : '';
        $from = is_string($payload['from'] ?? null) ? trim($payload['from']) : '';
        $chatId = $fromMe ? ($to !== '' ? $to : $from) : $from;

        if ($sessionName === '' || $messageId === null || $chatId === '' || ! str_contains($chatId, '@')) {
            return $this->ignored($eventType, $sessionName, 'malformed_msg|'.json_encode($payload), $timestampUtc, 'malformed_payload');
        }

        $dedupKey = hash('sha256', "msg|{$sessionName}|{$messageId}");

        $nonPersonalReason = $this->detectNonPersonalChatReason($chatId, $payload);
        if ($nonPersonalReason !== null) {
            return new NormalizedWahaEvent(
                eventType: $eventType,
                sessionName: $sessionName,
                dedupKey: $dedupKey,
                providerMessageId: $messageId,
                externalChatId: $chatId,
                externalLid: null,
                phoneE164: null,
                fromMe: $fromMe,
                body: null,
                hasMedia: false,
                mediaUrl: null,
                mediaMimeType: null,
                ackLevel: null,
                sessionStatus: null,
                providerTimestampUtc: $timestampUtc,
                isIgnored: true,
                ignoreReason: $nonPersonalReason,
            );
        }

        $media = is_array($payload['media'] ?? null) ? $payload['media'] : [];
        $hasMedia = (bool) ($payload['hasMedia'] ?? ! empty($media));
        $body = is_string($payload['body'] ?? null) ? $payload['body'] : null;

        return new NormalizedWahaEvent(
            eventType: $eventType,
            sessionName: $sessionName,
            dedupKey: $dedupKey,
            providerMessageId: $messageId,
            externalChatId: $chatId,
            externalLid: $this->extractLid($chatId),
            phoneE164: $this->extractPhoneE164($chatId),
            fromMe: $fromMe,
            body: $body,
            hasMedia: $hasMedia,
            mediaUrl: is_string($media['url'] ?? null) ? $media['url'] : null,
            mediaMimeType: is_string($media['mimetype'] ?? null) ? $media['mimetype'] : null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $timestampUtc,
            isIgnored: false,
            ignoreReason: null,
        );
    }

    private function detectNonPersonalChatReason(string $chatId, array $payload): ?string
    {
        if (str_ends_with($chatId, '@g.us')) {
            return 'group_chat';
        }

        if ($chatId === 'status@broadcast' || str_ends_with($chatId, '@broadcast')) {
            return 'status_broadcast';
        }

        if (str_ends_with($chatId, '@newsletter')) {
            return 'newsletter_channel';
        }

        $type = strtolower((string) ($payload['_data']['type'] ?? $payload['_data']['Info']['Type'] ?? $payload['type'] ?? ''));
        if (in_array($type, ['protocol', 'revoked', 'reaction', 'e2e_notification', 'notification_template'], true)) {
            return 'system_event';
        }

        // GOWS (_data.Message) and NOWEB (_data.message / _data.messageStubType) protocol & reaction shapes
        $gowsMessage = is_array($payload['_data']['Message'] ?? null) ? $payload['_data']['Message'] : [];
        $nowebMessage = is_array($payload['_data']['message'] ?? null) ? $payload['_data']['message'] : [];

        if (
            isset($gowsMessage['protocolMessage'])
            || isset($gowsMessage['reactionMessage'])
            || isset($nowebMessage['protocolMessage'])
            || isset($nowebMessage['reactionMessage'])
            || isset($payload['_data']['messageStubType'])
        ) {
            return 'system_event';
        }

        return null;
    }

    private function extractMessageId(array $payload): ?string
    {
        $id = $payload['id'] ?? null;
        if (is_string($id) && $id !== '') {
            return $id;
        }
        if (is_array($id) && is_string($id['_serialized'] ?? null) && $id['_serialized'] !== '') {
            return $id['_serialized'];
        }

        return null;
    }

    private function extractLid(?string $chatId): ?string
    {
        return ($chatId !== null && str_ends_with($chatId, '@lid')) ? $chatId : null;
    }

    private function extractPhoneE164(?string $chatId): ?string
    {
        if ($chatId === null || ! str_contains($chatId, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $chatId, 2);
        if (! in_array($domain, ['c.us', 's.whatsapp.net'], true)) {
            return null;
        }

        $userPart = explode(':', $local)[0];

        return ($userPart !== '' && ctype_digit($userPart)) ? '+'.$userPart : null;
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

    private function ignored(
        string $eventType,
        string $sessionName,
        string $dedupSource,
        CarbonImmutable $timestampUtc,
        string $reason,
    ): NormalizedWahaEvent {
        return new NormalizedWahaEvent(
            eventType: $eventType,
            sessionName: $sessionName,
            dedupKey: hash('sha256', $dedupSource),
            providerMessageId: null,
            externalChatId: null,
            externalLid: null,
            phoneE164: null,
            fromMe: false,
            body: null,
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $timestampUtc,
            isIgnored: true,
            ignoreReason: $reason,
        );
    }
}

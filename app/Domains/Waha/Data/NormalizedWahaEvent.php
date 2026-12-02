<?php

namespace App\Domains\Waha\Data;

use Carbon\CarbonImmutable;

readonly class NormalizedWahaEvent
{
    public function __construct(
        public string $eventType,
        public string $sessionName,
        public string $dedupKey,
        public ?string $providerMessageId,
        public ?string $externalChatId,
        public ?string $externalLid,
        public ?string $phoneE164,
        public bool $fromMe,
        public ?string $body,
        public bool $hasMedia,
        public ?string $mediaUrl,
        public ?string $mediaMimeType,
        public ?int $ackLevel,
        public ?string $sessionStatus,
        public CarbonImmutable $providerTimestampUtc,
        public bool $isIgnored,
        public ?string $ignoreReason,
    ) {}

    /**
     * Non-sensitive metadata safe to persist in webhook_events.payload_meta (never stores chat body).
     */
    public function toSafeMetadata(): array
    {
        return [
            'event_type' => $this->eventType,
            'provider_message_id' => $this->providerMessageId,
            'external_chat_id' => $this->externalChatId,
            'external_lid' => $this->externalLid,
            'from_me' => $this->fromMe,
            'has_media' => $this->hasMedia,
            'media_mime_type' => $this->mediaMimeType,
            'ack_level' => $this->ackLevel,
            'session_status' => $this->sessionStatus,
            'provider_timestamp_utc' => $this->providerTimestampUtc->toIso8601String(),
            'is_ignored' => $this->isIgnored,
            'ignore_reason' => $this->ignoreReason,
        ];
    }
}

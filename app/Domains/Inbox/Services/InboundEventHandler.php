<?php

namespace App\Domains\Inbox\Services;

use App\Domains\Automation\Jobs\SendBotReplyJob;
use App\Domains\Automation\Services\AutoReplyEngine;
use App\Domains\Media\Services\PrivateMediaService;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\ContactForwardDelivery;
use App\Models\ContactForwardRun;
use App\Models\Conversation;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardRun;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InboundEventHandler
{
    private const ACK_RANK = [
        Message::STATUS_PENDING => 0,
        Message::STATUS_SUBMITTED => 1,
        Message::STATUS_SERVER_ACK => 2,
        Message::STATUS_DELIVERED => 3,
        Message::STATUS_READ => 4,
    ];

    public function __construct(
        private readonly ContactResolverService $contactResolver,
        private readonly PrivateMediaService $mediaService,
        private readonly WhatsappAccountSessionService $sessionService,
        private readonly AutoReplyEngine $autoReplyEngine,
    ) {}

    public function handle(int $webhookEventId, NormalizedWahaEvent $event): string
    {
        $account = WhatsappAccount::query()
            ->where('waha_session_name', $event->sessionName)
            ->first();

        if ($account === null) {
            return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_IGNORED);
        }

        if ($account->connection_status === WhatsappAccount::STATUS_IDENTITY_MISMATCH) {
            return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_IGNORED_IDENTITY_MISMATCH);
        }

        if ($event->eventType === 'session.status') {
            return $this->handleSessionStatus($webhookEventId, $account, $event);
        }

        if ($event->eventType === 'message.ack') {
            return $this->handleMessageAck($webhookEventId, $account, $event);
        }

        if (in_array($event->eventType, ['message', 'message.any'], true) && $event->externalChatId !== null) {
            return $this->handleMessage($webhookEventId, $account, $event);
        }

        return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_IGNORED);
    }

    private function handleSessionStatus(
        int $webhookEventId,
        WhatsappAccount $account,
        NormalizedWahaEvent $event,
    ): string {
        if ($event->sessionStatus === WhatsappAccount::STATUS_WORKING) {
            // Always verify connected phone identity live; never blindly trust webhook WORKING on error.
            $this->sessionService->syncSessionStatus($account);
        } elseif ($event->sessionStatus !== null) {
            // Never clear requires_manual_verification via webhook status updates.
            $account->update([
                'connection_status' => $event->sessionStatus,
                'last_seen_at' => now('UTC'),
            ]);
        }

        return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_PROCESSED);
    }

    private function handleMessageAck(
        int $webhookEventId,
        WhatsappAccount $account,
        NormalizedWahaEvent $event,
    ): string {
        if ($event->providerMessageId === null || $event->ackLevel === null) {
            return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_IGNORED);
        }

        $matched = DB::transaction(function () use ($account, $event): bool {
            $message = Message::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('provider_message_id', $event->providerMessageId)
                ->lockForUpdate()
                ->first();

            $recipient = CampaignRecipient::query()
                ->where('provider_message_id', $event->providerMessageId)
                ->whereHas('campaign', static fn ($q) => $q->where('whatsapp_account_id', $account->id))
                ->lockForUpdate()
                ->first();

            $groupDelivery = GroupForwardDelivery::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('provider_message_id', $event->providerMessageId)
                ->lockForUpdate()
                ->first();

            $contactDelivery = ContactForwardDelivery::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('provider_message_id', $event->providerMessageId)
                ->lockForUpdate()
                ->first();

            if ($message === null && $recipient === null && $groupDelivery === null && $contactDelivery === null) {
                return false;
            }

            $newStatus = $this->mapAckToStatus($event->ackLevel);

            if ($message !== null) {
                if ($newStatus === Message::STATUS_FAILED) {
                    if (! in_array($message->delivery_status, [Message::STATUS_DELIVERED, Message::STATUS_READ], true)) {
                        $message->update([
                            'delivery_status' => Message::STATUS_FAILED,
                            'ack_level' => $event->ackLevel,
                        ]);
                    }
                } elseif ($newStatus !== null) {
                    $currentRank = self::ACK_RANK[$message->delivery_status] ?? -1;
                    $incomingRank = self::ACK_RANK[$newStatus] ?? -1;

                    if ($incomingRank > $currentRank) {
                        $message->update([
                            'delivery_status' => $newStatus,
                            'ack_level' => $event->ackLevel,
                        ]);
                    }
                }
            }

            if ($recipient !== null) {
                if ($event->ackLevel < 0) {
                    if ($recipient->status !== CampaignRecipient::STATUS_CONFIRMED) {
                        $recipient->update([
                            'status' => CampaignRecipient::STATUS_FAILED,
                            'ack_level' => $event->ackLevel,
                            'skip_or_fail_reason' => 'ack_error',
                            'last_error' => "WAHA ACK error ({$event->ackLevel})",
                        ]);

                        // Late error ACK flips already-completed campaign to completed_with_errors
                        Campaign::query()
                            ->whereKey($recipient->campaign_id)
                            ->where('status', Campaign::STATUS_COMPLETED)
                            ->update([
                                'status' => Campaign::STATUS_COMPLETED_WITH_ERRORS,
                                'updated_at' => now('UTC'),
                            ]);
                    }
                } elseif ($event->ackLevel >= 2) {
                    if (in_array($recipient->status, [CampaignRecipient::STATUS_SUBMITTED, CampaignRecipient::STATUS_NEEDS_REVIEW], true)) {
                        $recipient->update([
                            'status' => CampaignRecipient::STATUS_CONFIRMED,
                            'ack_level' => max((int) ($recipient->ack_level ?? 0), $event->ackLevel),
                            'confirmed_at' => $recipient->confirmed_at ?? now('UTC'),
                        ]);
                    } elseif ($recipient->status === CampaignRecipient::STATUS_CONFIRMED && ($recipient->ack_level === null || $event->ackLevel > $recipient->ack_level)) {
                        $recipient->update(['ack_level' => $event->ackLevel]);
                    }
                } elseif ($event->ackLevel === 1 && $recipient->ack_level === null) {
                    $recipient->update(['ack_level' => 1]);
                }
            }

            if ($groupDelivery !== null) {
                if ($event->ackLevel < 0) {
                    if ($groupDelivery->status !== GroupForwardDelivery::STATUS_CONFIRMED) {
                        $groupDelivery->update([
                            'status' => GroupForwardDelivery::STATUS_FAILED,
                            'ack_level' => $event->ackLevel,
                            'skip_or_fail_reason' => 'ack_error',
                            'last_error' => "WAHA ACK error ({$event->ackLevel})",
                        ]);

                        GroupForwardRun::query()
                            ->whereKey($groupDelivery->group_forward_run_id)
                            ->where('status', GroupForwardRun::STATUS_COMPLETED)
                            ->update([
                                'status' => GroupForwardRun::STATUS_COMPLETED_WITH_ERRORS,
                                'updated_at' => now('UTC'),
                            ]);
                    }
                } elseif ($event->ackLevel >= 2) {
                    if (in_array($groupDelivery->status, [GroupForwardDelivery::STATUS_SUBMITTED, GroupForwardDelivery::STATUS_NEEDS_REVIEW], true)) {
                        $groupDelivery->update([
                            'status' => GroupForwardDelivery::STATUS_CONFIRMED,
                            'ack_level' => max((int) ($groupDelivery->ack_level ?? 0), $event->ackLevel),
                            'confirmed_at' => $groupDelivery->confirmed_at ?? now('UTC'),
                        ]);
                    } elseif ($groupDelivery->status === GroupForwardDelivery::STATUS_CONFIRMED && ($groupDelivery->ack_level === null || $event->ackLevel > $groupDelivery->ack_level)) {
                        $groupDelivery->update(['ack_level' => $event->ackLevel]);
                    }
                } elseif ($event->ackLevel === 1 && $groupDelivery->ack_level === null) {
                    $groupDelivery->update(['ack_level' => 1]);
                }
            }

            if ($contactDelivery !== null) {
                if ($event->ackLevel < 0) {
                    if ($contactDelivery->status !== ContactForwardDelivery::STATUS_CONFIRMED) {
                        $contactDelivery->update([
                            'status' => ContactForwardDelivery::STATUS_FAILED,
                            'ack_level' => $event->ackLevel,
                            'skip_or_fail_reason' => 'ack_error',
                            'last_error' => "WAHA ACK error ({$event->ackLevel})",
                        ]);

                        ContactForwardRun::query()
                            ->whereKey($contactDelivery->contact_forward_run_id)
                            ->where('status', ContactForwardRun::STATUS_COMPLETED)
                            ->update([
                                'status' => ContactForwardRun::STATUS_COMPLETED_WITH_ERRORS,
                                'updated_at' => now('UTC'),
                            ]);
                    }
                } elseif ($event->ackLevel >= 2) {
                    if (in_array($contactDelivery->status, [ContactForwardDelivery::STATUS_SUBMITTED, ContactForwardDelivery::STATUS_NEEDS_REVIEW], true)) {
                        $contactDelivery->update([
                            'status' => ContactForwardDelivery::STATUS_CONFIRMED,
                            'ack_level' => max((int) ($contactDelivery->ack_level ?? 0), $event->ackLevel),
                            'confirmed_at' => $contactDelivery->confirmed_at ?? now('UTC'),
                        ]);
                    } elseif ($contactDelivery->status === ContactForwardDelivery::STATUS_CONFIRMED && ($contactDelivery->ack_level === null || $event->ackLevel > $contactDelivery->ack_level)) {
                        $contactDelivery->update(['ack_level' => $event->ackLevel]);
                    }
                } elseif ($event->ackLevel === 1 && $contactDelivery->ack_level === null) {
                    $contactDelivery->update(['ack_level' => 1]);
                }
            }

            return true;
        });

        if (! $matched) {
            return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_DEFERRED_ACK);
        }

        return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_PROCESSED);
    }

    private function handleMessage(
        int $webhookEventId,
        WhatsappAccount $account,
        NormalizedWahaEvent $event,
    ): string {
        $contact = $this->contactResolver->resolveForEvent($account, $event);

        $decision = null;
        Cache::lock("lock:conv:{$account->id}:{$contact->id}", 30)->block(10, function () use ($account, $contact, $event, &$decision): void {
            if ($event->providerMessageId !== null) {
                $existingMessage = Message::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->where('provider_message_id', $event->providerMessageId)
                    ->first();

                if ($existingMessage !== null) {
                    return;
                }
            }

            $conversation = Conversation::firstOrCreate(
                [
                    'whatsapp_account_id' => $account->id,
                    'contact_id' => $contact->id,
                ],
                [
                    'mode' => Conversation::MODE_BOT,
                    'mode_version' => 1,
                    'unread_count' => 0,
                ],
            );

            $mediaAssetId = null;
            $mediaPlaceholder = null;
            if ($event->hasMedia) {
                if ($event->fromMe) {
                    $mediaPlaceholder = '[Media terkirim dari HP tertaut]';
                } elseif ($event->mediaUrl !== null) {
                    $downloaded = $this->mediaService->downloadWahaInboundMedia($event->mediaUrl, $event->mediaMimeType);
                    $mediaAssetId = $downloaded['asset']?->id;
                    $mediaPlaceholder = $downloaded['placeholder'];
                } else {
                    $mimeLabel = $event->mediaMimeType ?? 'media';
                    $mediaPlaceholder = "[Media: {$mimeLabel} tidak tersedia]";
                }
            }

            $createdMessage = Message::create([
                'conversation_id' => $conversation->id,
                'whatsapp_account_id' => $account->id,
                'direction' => $event->fromMe ? Message::DIRECTION_OUTBOUND : Message::DIRECTION_INBOUND,
                'sender_type' => $event->fromMe ? Message::SENDER_SYSTEM_EXTERNAL : Message::SENDER_CUSTOMER,
                'body' => $event->body,
                'media_asset_id' => $mediaAssetId,
                'media_placeholder' => $mediaPlaceholder,
                'provider_message_id' => $event->providerMessageId,
                'delivery_status' => $event->fromMe ? Message::STATUS_SUBMITTED : Message::STATUS_DELIVERED,
                'provider_timestamp' => $event->providerTimestampUtc,
                'created_at' => now('UTC'),
            ]);

            $previewSource = $event->body ?: ($mediaAssetId !== null ? '[Gambar/Lampiran]' : ($mediaPlaceholder ?? '[Pesan]'));
            $conversationUpdate = [
                'last_message_at' => $event->providerTimestampUtc,
                'last_message_preview' => Str::limit(trim($previewSource), 240),
            ];

            if (! $event->fromMe) {
                $conversationUpdate['unread_count'] = $conversation->unread_count + 1;
            }

            $conversation->update($conversationUpdate);

            // Only inbound customer messages trigger 7-stage Auto-Reply (never fromMe echoes!).
            // Defer job dispatch until after lock release to avoid sync-queue lock re-entrancy deadlocks.
            if (! $event->fromMe) {
                $decision = $this->autoReplyEngine->evaluateAndQueue(
                    $account,
                    $contact,
                    $conversation->fresh(),
                    $createdMessage,
                    deferDispatch: true,
                );
            }
        });

        if ($decision?->outboundMessageId !== null && $decision->dispatchModeVersion !== null) {
            SendBotReplyJob::dispatch(
                $decision->outboundMessageId,
                $decision->dispatchModeVersion,
                $decision->dispatchAllowInAdminMode,
            )->onQueue('inbound');
        }

        return $this->markWebhook($webhookEventId, WebhookEvent::STATUS_PROCESSED);
    }

    private function mapAckToStatus(int $ackLevel): ?string
    {
        return match (true) {
            $ackLevel < 0 => Message::STATUS_FAILED,
            $ackLevel === 0 => Message::STATUS_PENDING,
            $ackLevel === 1 => Message::STATUS_SERVER_ACK,
            $ackLevel === 2 => Message::STATUS_DELIVERED,
            $ackLevel >= 3 => Message::STATUS_READ,
            default => null,
        };
    }

    private function markWebhook(int $webhookEventId, string $status): string
    {
        WebhookEvent::query()
            ->whereKey($webhookEventId)
            ->update([
                'processing_status' => $status,
                'processed_at' => $status === WebhookEvent::STATUS_DEFERRED_ACK ? null : now('UTC'),
            ]);

        return $status;
    }
}

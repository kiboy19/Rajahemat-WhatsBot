<?php

namespace App\Domains\Campaigns\Jobs;

use App\Domains\Campaigns\Services\CampaignLifecycleService;
use App\Domains\Media\Services\PrivateMediaService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ProcessCampaignNextRecipientJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // STRICT INVARIANT: Never auto-retry ambiguous WAHA campaign sends.
    public int $tries = 1;

    public ?int $claimedRecipientId = null;

    public function __construct(
        public readonly int $campaignId,
    ) {}

    public function handle(
        WahaGatewayInterface $gateway,
        PrivateMediaService $mediaService,
        CampaignLifecycleService $lifecycle,
    ): void {
        $campaign = Campaign::query()->with(['whatsappAccount', 'mediaAsset'])->find($this->campaignId);
        if ($campaign === null || $campaign->status !== Campaign::STATUS_RUNNING) {
            return;
        }

        $account = $campaign->whatsappAccount;
        if ($account === null) {
            return;
        }

        $lock = Cache::lock("lock:broadcast_session:{$account->id}", 90);
        if (! $lock->get()) {
            // Another worker currently owns this WhatsApp session — exit quietly (R-07).
            return;
        }

        $shouldChainNext = false;
        $nextDelaySec = 0;

        try {
            [$shouldChainNext, $nextDelaySec] = $this->processOneRecipient($campaign, $gateway, $mediaService, $lifecycle);
        } finally {
            $lock->release();
        }

        if ($shouldChainNext) {
            $pendingDispatch = self::dispatch($this->campaignId)->onQueue('broadcast');
            if ($nextDelaySec > 0) {
                $pendingDispatch->delay(now()->addSeconds($nextDelaySec));
            }
        }
    }

    /**
     * @return array{0: bool, 1: int} [shouldChainNext, delaySeconds]
     */
    private function processOneRecipient(
        Campaign $campaign,
        WahaGatewayInterface $gateway,
        PrivateMediaService $mediaService,
        CampaignLifecycleService $lifecycle,
    ): array {
        $freshCampaign = $campaign->fresh(['whatsappAccount', 'mediaAsset']);
        if ($freshCampaign === null || $freshCampaign->status !== Campaign::STATUS_RUNNING) {
            return [false, 0];
        }

        // Atomic claim of 1 pending recipient (FOR UPDATE SKIP LOCKED on PostgreSQL)
        $recipient = DB::transaction(function () use ($freshCampaign): ?CampaignRecipient {
            $query = CampaignRecipient::query()
                ->where('campaign_id', $freshCampaign->id)
                ->where('status', CampaignRecipient::STATUS_PENDING)
                ->orderBy('id')
                ->limit(1);

            if (DB::getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            } else {
                $query->lockForUpdate();
            }

            $claimed = $query->first();
            if ($claimed === null) {
                return null;
            }

            $claimed->update([
                'status' => CampaignRecipient::STATUS_PROCESSING,
                'claimed_at' => now('UTC'),
            ]);

            return $claimed->fresh();
        });

        if ($recipient === null) {
            $lifecycle->recalculateStatus($freshCampaign);

            return [false, 0];
        }

        $this->claimedRecipientId = $recipient->id;

        // Pre-Send Guards (fresh DB reads)
        $nowUtc = CarbonImmutable::now('UTC');
        $guardCampaign = $freshCampaign->fresh(['whatsappAccount', 'mediaAsset']);
        $guardAccount = $guardCampaign?->whatsappAccount;

        if ($guardCampaign === null || $guardCampaign->status === Campaign::STATUS_CANCELLED) {
            $recipient->update([
                'status' => CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED,
                'skip_or_fail_reason' => 'campaign_cancelled',
            ]);

            return [false, 0];
        }

        if ($guardCampaign->expires_at !== null && ! $guardCampaign->expires_at->greaterThan($nowUtc)) {
            DB::transaction(function () use ($guardCampaign, $recipient, $nowUtc, $lifecycle): void {
                $recipient->update([
                    'status' => CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED,
                    'skip_or_fail_reason' => 'campaign_expired',
                ]);
                $lockedCamp = Campaign::query()->whereKey($guardCampaign->id)->lockForUpdate()->first();
                if ($lockedCamp !== null) {
                    $lifecycle->expireLockedCampaign($lockedCamp, $nowUtc);
                }
            });

            return [false, 0];
        }

        // R-04: Paused or disconnected/unverified session -> return claimed recipient to paused
        if ($guardCampaign->status === Campaign::STATUS_PAUSED || $guardAccount === null || ! $guardAccount->canSendOutbound()) {
            DB::transaction(function () use ($guardCampaign, $guardAccount, $recipient, $nowUtc): void {
                $recipient->update([
                    'status' => CampaignRecipient::STATUS_PAUSED,
                    'claimed_at' => null,
                ]);

                if ($guardAccount === null || ! $guardAccount->canSendOutbound()) {
                    $guardCampaign->update([
                        'status' => Campaign::STATUS_PAUSED,
                        'paused_reason' => 'session_disconnected',
                    ]);
                    $guardCampaign->recipients()
                        ->where('status', CampaignRecipient::STATUS_PENDING)
                        ->update([
                            'status' => CampaignRecipient::STATUS_PAUSED,
                            'updated_at' => $nowUtc,
                        ]);
                }
            });

            return [false, 0];
        }

        // R-05: Pre-send consent re-check
        $consentStatus = ContactConsent::query()
            ->where('whatsapp_account_id', $guardAccount->id)
            ->where('contact_id', $recipient->contact_id)
            ->value('status');

            if ($consentStatus !== ContactConsent::STATUS_OPTED_IN) {
                $recipient->update([
                    'status' => CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED,
                    'skip_or_fail_reason' => 'opted_out_before_send',
                ]);

                return $this->nextStepOrFinalize($guardCampaign, $lifecycle, delaySec: 0);
            }

            // Increment attempt_count only when actually attempting WAHA send
            $recipient->increment('attempt_count');

            // Call WAHA (single attempt, $tries = 1)
            try {
                if ($guardCampaign->content_type === Campaign::CONTENT_IMAGE && $guardCampaign->mediaAsset !== null) {
                    $base64 = $mediaService->readAsBase64($guardCampaign->mediaAsset);
                    $result = $gateway->sendImage(
                        sessionName: $guardAccount->waha_session_name,
                        chatId: $recipient->target_chat_id_snapshot,
                        mimeType: $guardCampaign->mediaAsset->mime_type,
                        base64Data: $base64,
                        caption: $guardCampaign->body_snapshot,
                        filename: $guardCampaign->mediaAsset->original_filename,
                    );
                } else {
                    $result = $gateway->sendText(
                        sessionName: $guardAccount->waha_session_name,
                        chatId: $recipient->target_chat_id_snapshot,
                        text: (string) $guardCampaign->body_snapshot,
                    );
                }
            } catch (WahaClientException $e) {
                $recipient->update([
                    'status' => CampaignRecipient::STATUS_FAILED,
                    'skip_or_fail_reason' => 'waha_http_'.$e->statusCode,
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                ]);

                return $this->nextStepOrFinalize(
                    $guardCampaign,
                    $lifecycle,
                    $this->randomPacingDelay($guardAccount->broadcast_delay_min_sec, $guardAccount->broadcast_delay_max_sec),
                );
            } catch (WahaAmbiguousTimeoutException $e) {
                // R-02: Ambiguous timeout -> needs_review, NEVER auto-retry!
                $recipient->update([
                    'status' => CampaignRecipient::STATUS_NEEDS_REVIEW,
                    'skip_or_fail_reason' => 'ambiguous_timeout',
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                ]);

                return $this->nextStepOrFinalize(
                    $guardCampaign,
                    $lifecycle,
                    $this->randomPacingDelay($guardAccount->broadcast_delay_min_sec, $guardAccount->broadcast_delay_max_sec),
                );
            }

            // Persist submitted recipient + campaign message inside conversation lock (R-11 safe, WITHOUT bumping inbox!)
            Cache::lock("lock:conv:{$guardAccount->id}:{$recipient->contact_id}", 30)->block(10, function () use ($guardCampaign, $guardAccount, $recipient, $result): void {
                DB::transaction(function () use ($guardCampaign, $guardAccount, $recipient, $result): void {
                    $now = now('UTC');

                    $conversation = Conversation::firstOrCreate(
                        [
                            'whatsapp_account_id' => $guardAccount->id,
                            'contact_id' => $recipient->contact_id,
                        ],
                        [
                            'mode' => Conversation::MODE_BOT,
                            'mode_version' => 1,
                            'unread_count' => 0,
                        ],
                    );

                    $earlyEcho = Message::query()
                        ->where('whatsapp_account_id', $guardAccount->id)
                        ->where('provider_message_id', $result->providerMessageId)
                        ->lockForUpdate()
                        ->first();

                    $recipientStatus = CampaignRecipient::STATUS_SUBMITTED;
                    $ackLevel = null;
                    $confirmedAt = null;
                    $failReason = null;
                    $lastError = null;

                    if ($earlyEcho !== null) {
                        $wasSystemExternal = $earlyEcho->sender_type === Message::SENDER_SYSTEM_EXTERNAL;
                        $earlyEcho->update([
                            'sender_type' => Message::SENDER_CAMPAIGN,
                            'campaign_recipient_id' => $recipient->id,
                            'body' => $guardCampaign->body_snapshot ?? $earlyEcho->body,
                            'media_asset_id' => $guardCampaign->media_asset_id ?? $earlyEcho->media_asset_id,
                            'media_placeholder' => null,
                        ]);

                        if ($earlyEcho->delivery_status === Message::STATUS_FAILED || ($earlyEcho->ack_level !== null && $earlyEcho->ack_level < 0)) {
                            $recipientStatus = CampaignRecipient::STATUS_FAILED;
                            $ackLevel = $earlyEcho->ack_level ?? -1;
                            $failReason = 'ack_error';
                            $lastError = "WAHA ACK error ({$ackLevel})";
                        } elseif ($earlyEcho->ack_level !== null && $earlyEcho->ack_level >= 2) {
                            $recipientStatus = CampaignRecipient::STATUS_CONFIRMED;
                            $ackLevel = $earlyEcho->ack_level;
                            $confirmedAt = $now;
                        } elseif (in_array($earlyEcho->delivery_status, [Message::STATUS_DELIVERED, Message::STATUS_READ], true)) {
                            $recipientStatus = CampaignRecipient::STATUS_CONFIRMED;
                            $ackLevel = $earlyEcho->ack_level ?? 2;
                            $confirmedAt = $now;
                        }

                        // Undo any Inbox bump caused when early fromMe webhook arrived before WAHA HTTP 200
                        $echoBumpedInbox = $conversation->last_message_at !== null
                            && $earlyEcho->provider_timestamp !== null
                            && $conversation->last_message_at->equalTo($earlyEcho->provider_timestamp);

                        if ($wasSystemExternal && $echoBumpedInbox) {
                            $latestVisible = Message::query()
                                ->where('conversation_id', $conversation->id)
                                ->where('delivery_status', '!=', Message::STATUS_CANCELLED)
                                ->where('sender_type', '!=', Message::SENDER_CAMPAIGN)
                                ->orderByDesc('provider_timestamp')
                                ->orderByDesc('id')
                                ->first();

                            $preview = null;
                            if ($latestVisible !== null) {
                                $previewSource = $latestVisible->body
                                    ?: ($latestVisible->media_asset_id !== null ? '[Gambar/Lampiran]' : ($latestVisible->media_placeholder ?? '[Pesan]'));
                                $preview = Str::limit(trim($previewSource), 240);
                            }

                            $conversation->update([
                                'last_message_at' => $latestVisible?->provider_timestamp,
                                'last_message_preview' => $preview,
                            ]);
                        }
                    } else {
                        Message::create([
                            'conversation_id' => $conversation->id,
                            'whatsapp_account_id' => $guardAccount->id,
                            'direction' => Message::DIRECTION_OUTBOUND,
                            'sender_type' => Message::SENDER_CAMPAIGN,
                            'campaign_recipient_id' => $recipient->id,
                            'body' => $guardCampaign->body_snapshot,
                            'media_asset_id' => $guardCampaign->media_asset_id,
                            'provider_message_id' => $result->providerMessageId,
                            'delivery_status' => Message::STATUS_SUBMITTED,
                            'provider_timestamp' => $now,
                            'created_at' => $now,
                        ]);
                    }

                    $recipient->update([
                        'status' => $recipientStatus,
                        'provider_message_id' => $result->providerMessageId,
                        'ack_level' => $ackLevel,
                        'submitted_at' => $now,
                        'confirmed_at' => $confirmedAt,
                        'last_error' => $lastError,
                        'skip_or_fail_reason' => $failReason,
                    ]);
                });
            });

            return $this->nextStepOrFinalize(
                $guardCampaign,
                $lifecycle,
                $this->randomPacingDelay($guardAccount->broadcast_delay_min_sec, $guardAccount->broadcast_delay_max_sec),
            );
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function nextStepOrFinalize(Campaign $campaign, CampaignLifecycleService $lifecycle, int $delaySec): array
    {
        $fresh = $campaign->fresh();
        if ($fresh === null || $fresh->status !== Campaign::STATUS_RUNNING) {
            return [false, 0];
        }

        $hasMorePending = $fresh->recipients()
            ->where('status', CampaignRecipient::STATUS_PENDING)
            ->exists();

        if (! $hasMorePending) {
            $lifecycle->recalculateStatus($fresh);

            return [false, 0];
        }

        return [true, $delaySec];
    }

    public function failed(Throwable $exception): void
    {
        if ($this->claimedRecipientId === null) {
            return;
        }

        CampaignRecipient::query()
            ->whereKey($this->claimedRecipientId)
            ->where('status', CampaignRecipient::STATUS_PROCESSING)
            ->update([
                'status' => CampaignRecipient::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'worker_exception_unknown_outcome',
                'last_error' => mb_substr($exception->getMessage(), 0, 500),
                'updated_at' => now('UTC'),
            ]);
    }

    private function randomPacingDelay(?int $minSec, ?int $maxSec): int
    {
        $min = max(1, (int) ($minSec ?? 4));
        $max = max($min, (int) ($maxSec ?? 12));

        return random_int($min, $max);
    }
}

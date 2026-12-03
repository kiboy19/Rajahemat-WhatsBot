<?php

namespace App\Domains\Automation\Jobs;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SendBotReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Never auto-retry ambiguous WAHA sends.
    public int $tries = 1;

    private const ACK_RANK = [
        Message::STATUS_SUBMITTED => 1,
        Message::STATUS_SERVER_ACK => 2,
        Message::STATUS_DELIVERED => 3,
        Message::STATUS_READ => 4,
    ];

    public function __construct(
        public readonly int $messageId,
        public readonly int $expectedModeVersion,
        public readonly bool $allowInAdminMode = false,
    ) {}

    public function handle(WahaGatewayInterface $gateway): void
    {
        $message = Message::query()
            ->with(['conversation.contact', 'whatsappAccount'])
            ->find($this->messageId);

        if ($message === null || $message->delivery_status !== Message::STATUS_PENDING) {
            return;
        }

        $account = $message->whatsappAccount;
        $conversation = $message->conversation;
        $contact = $conversation?->contact;

        if ($account === null || $conversation === null || $contact === null) {
            $message->update(['delivery_status' => Message::STATUS_CANCELLED]);

            return;
        }

        Cache::lock("lock:conv:{$account->id}:{$contact->id}", 30)->block(10, function () use ($gateway, $message, $account, $conversation, $contact): void {
            $freshMessage = $message->fresh();
            if ($freshMessage === null || $freshMessage->delivery_status !== Message::STATUS_PENDING) {
                return;
            }

            $freshAccount = $account->fresh();
            $freshConv = $conversation->fresh();

            if ($freshAccount === null || ! $freshAccount->canSendOutbound()) {
                $this->cancelAndRefreshPreview($freshMessage, $freshConv, 'SESSION_NOT_READY');

                return;
            }

            // R-06: Re-check conversation mode right before calling WAHA
            if (! $this->allowInAdminMode && ($freshConv === null || $freshConv->mode !== Conversation::MODE_BOT || $freshConv->mode_version !== $this->expectedModeVersion)) {
                $this->cancelAndRefreshPreview($freshMessage, $freshConv, 'CANCELLED_BY_TAKEOVER');

                return;
            }

            try {
                $result = $gateway->sendText(
                    sessionName: $freshAccount->waha_session_name,
                    chatId: $contact->external_chat_id,
                    text: (string) $freshMessage->body,
                );
            } catch (WahaClientException $e) {
                $freshMessage->update([
                    'delivery_status' => Message::STATUS_FAILED,
                    'error_code' => 'WAHA_HTTP_'.$e->statusCode,
                    'error_message' => $e->getMessage(),
                ]);

                return;
            } catch (WahaAmbiguousTimeoutException $e) {
                $freshMessage->update([
                    'delivery_status' => Message::STATUS_NEEDS_REVIEW,
                    'error_code' => 'AMBIGUOUS_TIMEOUT',
                    'error_message' => $e->getMessage(),
                ]);

                return;
            }

            // R-11: Merge early-arriving fromMe webhook echo inside transaction
            DB::transaction(function () use ($freshMessage, $freshAccount, $result): void {
                $earlyEcho = Message::query()
                    ->where('whatsapp_account_id', $freshAccount->id)
                    ->where('provider_message_id', $result->providerMessageId)
                    ->where('id', '!=', $freshMessage->id)
                    ->lockForUpdate()
                    ->first();

                $deliveryStatus = Message::STATUS_SUBMITTED;
                $ackLevel = $freshMessage->ack_level;

                if ($earlyEcho !== null && $earlyEcho->sender_type === Message::SENDER_SYSTEM_EXTERNAL) {
                    $echoRank = self::ACK_RANK[$earlyEcho->delivery_status] ?? 0;
                    if ($echoRank > self::ACK_RANK[Message::STATUS_SUBMITTED]) {
                        $deliveryStatus = $earlyEcho->delivery_status;
                    }
                    if ($earlyEcho->ack_level !== null && ($ackLevel === null || $earlyEcho->ack_level > $ackLevel)) {
                        $ackLevel = $earlyEcho->ack_level;
                    }
                    $earlyEcho->delete();
                }

                $freshMessage->update([
                    'provider_message_id' => $result->providerMessageId,
                    'delivery_status' => $deliveryStatus,
                    'ack_level' => $ackLevel,
                ]);
            });
        });
    }

    public function failed(Throwable $exception): void
    {
        Message::query()
            ->whereKey($this->messageId)
            ->where('delivery_status', Message::STATUS_PENDING)
            ->update([
                'delivery_status' => Message::STATUS_FAILED,
                'error_code' => 'WORKER_EXCEPTION',
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
            ]);
    }

    private function cancelAndRefreshPreview(Message $message, ?Conversation $conversation, string $errorCode): void
    {
        DB::transaction(function () use ($message, $conversation, $errorCode): void {
            $message->update([
                'delivery_status' => Message::STATUS_CANCELLED,
                'error_code' => $errorCode,
            ]);

            if ($conversation === null) {
                return;
            }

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
        });
    }
}

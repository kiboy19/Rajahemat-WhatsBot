<?php

namespace App\Domains\Inbox\Jobs;

use App\Domains\Media\Services\PrivateMediaService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendAdminReplyJob implements ShouldQueue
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
    ) {}

    public function handle(WahaGatewayInterface $gateway, PrivateMediaService $mediaService): void
    {
        $message = Message::query()
            ->with(['conversation.contact', 'whatsappAccount', 'mediaAsset'])
            ->find($this->messageId);

        if ($message === null || $message->delivery_status !== Message::STATUS_PENDING) {
            return;
        }

        $account = $message->whatsappAccount;
        $contact = $message->conversation?->contact;

        if ($account === null || $contact === null || ! $account->canSendOutbound()) {
            $message->update([
                'delivery_status' => Message::STATUS_FAILED,
                'error_code' => 'SESSION_NOT_READY',
                'error_message' => 'Sesi WhatsApp belum aktif atau belum terverifikasi.',
            ]);

            return;
        }

        Cache::lock("lock:conv:{$account->id}:{$contact->id}", 30)->block(10, function () use ($gateway, $mediaService, $message, $account, $contact): void {
            try {
                if ($message->mediaAsset !== null) {
                    $base64 = $mediaService->readAsBase64($message->mediaAsset);
                    $result = $gateway->sendImage(
                        sessionName: $account->waha_session_name,
                        chatId: $contact->external_chat_id,
                        mimeType: $message->mediaAsset->mime_type,
                        base64Data: $base64,
                        caption: $message->body,
                        filename: $message->mediaAsset->original_filename ?? 'image',
                    );
                } else {
                    $result = $gateway->sendText(
                        sessionName: $account->waha_session_name,
                        chatId: $contact->external_chat_id,
                        text: (string) $message->body,
                    );
                }
            } catch (WahaClientException $e) {
                $message->update([
                    'delivery_status' => Message::STATUS_FAILED,
                    'error_code' => 'WAHA_HTTP_'.$e->statusCode,
                    'error_message' => $e->getMessage(),
                ]);

                return;
            } catch (WahaAmbiguousTimeoutException $e) {
                $message->update([
                    'delivery_status' => Message::STATUS_NEEDS_REVIEW,
                    'error_code' => 'AMBIGUOUS_TIMEOUT',
                    'error_message' => $e->getMessage(),
                ]);

                return;
            }

            // Reconcile early-arriving fromMe webhook (R-11) cleanly inside a DB transaction.
            DB::transaction(function () use ($message, $account, $result): void {
                $earlyEcho = Message::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->where('provider_message_id', $result->providerMessageId)
                    ->where('id', '!=', $message->id)
                    ->lockForUpdate()
                    ->first();

                $deliveryStatus = Message::STATUS_SUBMITTED;
                $ackLevel = $message->ack_level;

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

                $message->update([
                    'provider_message_id' => $result->providerMessageId,
                    'delivery_status' => $deliveryStatus,
                    'ack_level' => $ackLevel,
                ]);
            });
        });
    }

    public function failed(Throwable $exception): void
    {
        // Only mark pending messages as failed; never overwrite needs_review or submitted.
        Message::query()
            ->whereKey($this->messageId)
            ->where('delivery_status', Message::STATUS_PENDING)
            ->update([
                'delivery_status' => Message::STATUS_FAILED,
                'error_code' => 'WORKER_EXCEPTION',
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
            ]);
    }
}

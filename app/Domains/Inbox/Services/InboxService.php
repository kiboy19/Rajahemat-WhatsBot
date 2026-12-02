<?php

namespace App\Domains\Inbox\Services;

use App\Domains\Inbox\Jobs\SendAdminReplyJob;
use App\Domains\Media\Services\PrivateMediaService;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InboxService
{
    public function __construct(
        private readonly PrivateMediaService $mediaService,
    ) {}

    public function takeover(User $actor, Conversation $conversation, ?string $ipAddress = null): Conversation
    {
        return Cache::lock("lock:conv:{$conversation->whatsapp_account_id}:{$conversation->contact_id}", 30)
            ->block(10, fn (): Conversation => $this->applyTakeover($actor, $conversation, $ipAddress));
    }

    public function releaseToBot(User $actor, Conversation $conversation, ?string $ipAddress = null): Conversation
    {
        return Cache::lock("lock:conv:{$conversation->whatsapp_account_id}:{$conversation->contact_id}", 30)
            ->block(10, function () use ($actor, $conversation, $ipAddress): Conversation {
                return DB::transaction(function () use ($actor, $conversation, $ipAddress): Conversation {
                    $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                    $locked->update([
                        'mode' => Conversation::MODE_BOT,
                        'assigned_admin_id' => null,
                        'current_menu_node_id' => null,
                        'consecutive_fallback_count' => 0,
                        'mode_version' => $locked->mode_version + 1,
                    ]);

                    AuditLog::create([
                        'actor_user_id' => $actor->id,
                        'whatsapp_account_id' => $locked->whatsapp_account_id,
                        'action' => 'conversation.released_to_bot',
                        'subject_type' => Conversation::class,
                        'subject_id' => $locked->id,
                        'metadata' => ['mode_version' => $locked->mode_version],
                        'ip_address' => $ipAddress,
                        'created_at' => now('UTC'),
                    ]);

                    return $locked->refresh();
                });
            });
    }

    public function queueAdminReply(
        User $actor,
        Conversation $conversation,
        ?string $body,
        ?UploadedFile $image = null,
        ?string $ipAddress = null,
    ): Message {
        $trimmedBody = $body !== null ? trim($body) : '';
        if ($trimmedBody === '' && $image === null) {
            throw ValidationException::withMessages([
                'body' => 'Isi pesan teks atau pilih gambar terlebih dahulu.',
            ]);
        }

        $account = $conversation->whatsappAccount;
        if ($account === null || ! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'session' => 'Nomor WhatsApp ini sedang tidak tersambung atau belum diverifikasi pemilik.',
            ]);
        }

        $mediaAsset = $image !== null ? $this->mediaService->storeUploadedImage($image, $actor) : null;

        return Cache::lock("lock:conv:{$conversation->whatsapp_account_id}:{$conversation->contact_id}", 30)
            ->block(10, function () use ($actor, $conversation, $trimmedBody, $mediaAsset, $ipAddress): Message {
                return DB::transaction(function () use ($actor, $conversation, $trimmedBody, $mediaAsset, $ipAddress): Message {
                    $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                    if ($locked->mode !== Conversation::MODE_ADMIN) {
                        $locked = $this->applyTakeover($actor, $locked, $ipAddress);
                    }

                    $now = now('UTC');
                    $created = Message::create([
                        'conversation_id' => $locked->id,
                        'whatsapp_account_id' => $locked->whatsapp_account_id,
                        'direction' => Message::DIRECTION_OUTBOUND,
                        'sender_type' => Message::SENDER_ADMIN,
                        'sender_user_id' => $actor->id,
                        'body' => $trimmedBody !== '' ? $trimmedBody : null,
                        'media_asset_id' => $mediaAsset?->id,
                        'delivery_status' => Message::STATUS_PENDING,
                        'provider_timestamp' => $now,
                        'created_at' => $now,
                    ]);

                    $preview = $trimmedBody !== '' ? $trimmedBody : '[Gambar]';
                    $locked->update([
                        'last_message_at' => $now,
                        'last_message_preview' => Str::limit($preview, 240),
                        'unread_count' => 0,
                    ]);

                    SendAdminReplyJob::dispatch($created->id)->onQueue('admin')->afterCommit();

                    return $created;
                });
            });
    }

    private function applyTakeover(User $actor, Conversation $conversation, ?string $ipAddress): Conversation
    {
        return DB::transaction(function () use ($actor, $conversation, $ipAddress): Conversation {
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'mode' => Conversation::MODE_ADMIN,
                'assigned_admin_id' => $actor->id,
                'mode_version' => $locked->mode_version + 1,
                'unread_count' => 0,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'conversation.taken_over',
                'subject_type' => Conversation::class,
                'subject_id' => $locked->id,
                'metadata' => ['mode_version' => $locked->mode_version],
                'ip_address' => $ipAddress,
                'created_at' => now('UTC'),
            ]);

            return $locked->refresh();
        });
    }
}

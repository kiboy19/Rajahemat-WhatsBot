<?php

namespace App\Domains\Campaigns\Services;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Message;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class CampaignReconciliationService
{
    public function __construct(
        private readonly WahaGatewayInterface $gateway,
        private readonly CampaignLifecycleService $lifecycle,
        private readonly CampaignOrchestratorService $orchestrator,
    ) {}

    /**
     * @return array{resolved: bool, status: string, source: ?string, message: string}
     */
    public function checkWahaStatus(
        User $actor,
        CampaignRecipient $recipient,
        ?string $ipAddress = null,
    ): array {
        $recipient->loadMissing(['campaign.whatsappAccount', 'contact']);
        $campaign = $recipient->campaign;
        $account = $campaign?->whatsappAccount;

        if ($recipient->status !== CampaignRecipient::STATUS_NEEDS_REVIEW || $campaign === null || $account === null) {
            throw ValidationException::withMessages([
                'recipient' => 'Hanya penerima berstatus Perlu Tinjauan (needs_review) yang dapat direkonsiliasi.',
            ]);
        }

        $expectedBody = $this->normalizeBody($campaign->body_snapshot);
        if ($expectedBody === '') {
            return [
                'resolved' => false,
                'status' => $recipient->status,
                'source' => null,
                'message' => 'Kampanye gambar tanpa caption tidak dapat dicocokkan otomatis. Silakan verifikasi di HP CS lalu selesaikan secara manual.',
            ];
        }

        $anchor = $recipient->claimed_at ?? $recipient->updated_at ?? CarbonImmutable::now('UTC');
        $windowStart = $anchor->subSeconds(10);
        $windowEnd = $anchor->addSeconds(120);

        // Step (a): Check local messages table (e.g., fromMe webhook echo that arrived after worker timeout)
        $localMessages = Message::query()
            ->where('whatsapp_account_id', $account->id)
            ->where('direction', Message::DIRECTION_OUTBOUND)
            ->whereNotNull('provider_message_id')
            ->whereBetween('provider_timestamp', [$windowStart, $windowEnd])
            ->whereHas('conversation', static fn ($q) => $q->where('contact_id', $recipient->contact_id))
            ->orderByDesc('provider_timestamp')
            ->get();

        foreach ($localMessages as $msg) {
            if ($this->normalizeBody($msg->body) === $expectedBody) {
                $isConfirmed = in_array($msg->delivery_status, [Message::STATUS_DELIVERED, Message::STATUS_READ], true)
                    || ($msg->ack_level !== null && $msg->ack_level >= 2);

                return $this->applyAutoMatch(
                    actor: $actor,
                    campaign: $campaign,
                    recipient: $recipient,
                    providerMessageId: (string) $msg->provider_message_id,
                    confirmed: $isConfirmed,
                    ackLevel: $msg->ack_level,
                    source: 'local_messages',
                    ipAddress: $ipAddress,
                );
            }
        }

        // Step (b): Query WAHA recent chat history (gracefully degrades on failure/unsupported engine)
        try {
            $recent = $this->gateway->getRecentChatMessages(
                sessionName: $account->waha_session_name,
                chatId: $recipient->target_chat_id_snapshot,
                limit: 15,
            );
        } catch (Throwable) {
            return [
                'resolved' => false,
                'status' => $recipient->status,
                'source' => null,
                'message' => 'Tidak dapat mengambil riwayat chat dari WAHA saat ini. Silakan verifikasi manual di HP CS.',
            ];
        }

        foreach ($recent as $chatMsg) {
            if (! $chatMsg->fromMe) {
                continue;
            }
            if ($chatMsg->timestampUtc->lessThan($windowStart) || $chatMsg->timestampUtc->greaterThan($windowEnd)) {
                continue;
            }
            if ($this->normalizeBody($chatMsg->body) === $expectedBody) {
                return $this->applyAutoMatch(
                    actor: $actor,
                    campaign: $campaign,
                    recipient: $recipient,
                    providerMessageId: $chatMsg->providerMessageId,
                    confirmed: false,
                    ackLevel: null,
                    source: 'waha_history',
                    ipAddress: $ipAddress,
                );
            }
        }

        return [
            'resolved' => false,
            'status' => $recipient->status,
            'source' => null,
            'message' => 'Tidak ditemukan bukti kirim cocok pada jendela waktu klaim. Silakan pilih resolusi manual dengan catatan audit.',
        ];
    }

    public function resolveManually(
        User $actor,
        CampaignRecipient $recipient,
        string $decision,
        string $auditNote,
        ?string $ipAddress = null,
    ): CampaignRecipient {
        if (! in_array($decision, ['mark_sent', 'retry'], true)) {
            throw ValidationException::withMessages(['decision' => 'Keputusan rekonsiliasi harus mark_sent atau retry.']);
        }

        $trimmedNote = trim($auditNote);
        if ($trimmedNote === '') {
            throw ValidationException::withMessages(['note' => 'Catatan audit wajib diisi untuk resolusi manual.']);
        }

        $recipient->loadMissing(['campaign.whatsappAccount']);
        $campaign = $recipient->campaign;
        $account = $campaign?->whatsappAccount;

        if ($campaign === null || $account === null) {
            throw ValidationException::withMessages(['recipient' => 'Kampanye penerima tidak ditemukan.']);
        }

        $shouldPromote = false;
        $updated = DB::transaction(function () use ($actor, $campaign, $recipient, $decision, $trimmedNote, $ipAddress, &$shouldPromote): CampaignRecipient {
            $locked = CampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CampaignRecipient::STATUS_NEEDS_REVIEW) {
                throw ValidationException::withMessages([
                    'recipient' => 'Hanya penerima berstatus Perlu Tinjauan (needs_review) yang dapat diselesaikan secara manual.',
                ]);
            }

            $now = CarbonImmutable::now('UTC');

            if ($decision === 'mark_sent') {
                $locked->update([
                    'status' => CampaignRecipient::STATUS_CONFIRMED,
                    'confirmed_at' => $now,
                    'last_error' => null,
                    'skip_or_fail_reason' => 'manual_marked_sent',
                ]);
            } else {
                $lockedCampaign = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                if (in_array($lockedCampaign->status, [Campaign::STATUS_CANCELLED, Campaign::STATUS_EXPIRED], true)) {
                    throw ValidationException::withMessages([
                        'campaign' => 'Tidak dapat mengulangi pengiriman pada kampanye yang sudah dibatalkan atau kedaluwarsa.',
                    ]);
                }

                if ($lockedCampaign->expires_at !== null && ! $lockedCampaign->expires_at->greaterThan($now)) {
                    throw ValidationException::withMessages([
                        'campaign' => 'Kampanye sudah melewati waktu kedaluwarsa sehingga tidak dapat diulangi.',
                    ]);
                }

                $nextRecipientStatus = $lockedCampaign->status === Campaign::STATUS_PAUSED
                    ? CampaignRecipient::STATUS_PAUSED
                    : CampaignRecipient::STATUS_PENDING;

                $locked->update([
                    'status' => $nextRecipientStatus,
                    'provider_message_id' => null,
                    'ack_level' => null,
                    'claimed_at' => null,
                    'submitted_at' => null,
                    'confirmed_at' => null,
                    'last_error' => null,
                    'skip_or_fail_reason' => null,
                ]);

                if (in_array($lockedCampaign->status, [Campaign::STATUS_COMPLETED_WITH_ERRORS, Campaign::STATUS_COMPLETED], true)) {
                    $lockedCampaign->update([
                        'status' => Campaign::STATUS_QUEUED,
                        'finished_at' => null,
                    ]);
                    $shouldPromote = true;
                }
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $campaign->whatsapp_account_id,
                'action' => 'campaign.recipient_reconciled_manual',
                'subject_type' => CampaignRecipient::class,
                'subject_id' => $locked->id,
                'metadata' => [
                    'campaign_id' => $campaign->id,
                    'decision' => $decision,
                    'note' => mb_substr($trimmedNote, 0, 500),
                ],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);

            return $locked->fresh();
        });

        if ($decision === 'mark_sent') {
            $this->lifecycle->recalculateStatus($campaign);
        } elseif ($shouldPromote) {
            $this->orchestrator->promoteNextQueuedForAccount($account);
        }

        return $updated;
    }

    /**
     * @return array{resolved: bool, status: string, source: string, message: string}
     */
    private function applyAutoMatch(
        User $actor,
        Campaign $campaign,
        CampaignRecipient $recipient,
        string $providerMessageId,
        bool $confirmed,
        ?int $ackLevel,
        string $source,
        ?string $ipAddress,
    ): array {
        $newStatus = $confirmed ? CampaignRecipient::STATUS_CONFIRMED : CampaignRecipient::STATUS_SUBMITTED;
        $now = CarbonImmutable::now('UTC');

        $updated = DB::transaction(function () use ($actor, $campaign, $recipient, $providerMessageId, $newStatus, $confirmed, $ackLevel, $source, $ipAddress, $now): bool {
            $locked = CampaignRecipient::query()->whereKey($recipient->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CampaignRecipient::STATUS_NEEDS_REVIEW) {
                return false;
            }

            $locked->update([
                'status' => $newStatus,
                'provider_message_id' => $providerMessageId,
                'ack_level' => $ackLevel ?? $locked->ack_level,
                'submitted_at' => $locked->submitted_at ?? $now,
                'confirmed_at' => $confirmed ? ($locked->confirmed_at ?? $now) : $locked->confirmed_at,
                'last_error' => null,
                'skip_or_fail_reason' => null,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $campaign->whatsapp_account_id,
                'action' => 'campaign.recipient_reconciled_auto',
                'subject_type' => CampaignRecipient::class,
                'subject_id' => $locked->id,
                'metadata' => [
                    'campaign_id' => $campaign->id,
                    'source' => $source,
                    'new_status' => $newStatus,
                ],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);

            return true;
        });

        if (! $updated) {
            return [
                'resolved' => true,
                'status' => $recipient->fresh()->status,
                'source' => $source,
                'message' => 'Status penerima sudah direkonsiliasi sebelumnya.',
            ];
        }

        $this->lifecycle->recalculateStatus($campaign);

        return [
            'resolved' => true,
            'status' => $newStatus,
            'source' => $source,
            'message' => "Bukti pengiriman ditemukan ({$source}); status penerima diperbarui menjadi {$newStatus}.",
        ];
    }

    private function normalizeBody(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}

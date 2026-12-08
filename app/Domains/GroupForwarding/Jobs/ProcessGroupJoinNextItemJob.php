<?php

namespace App\Domains\GroupForwarding\Jobs;

use App\Domains\GroupForwarding\Services\GroupJoinOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupJoinService;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Data\WahaGroupJoinInfo;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessGroupJoinNextItemJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    private ?int $claimedItemId = null;

    public function __construct(
        public readonly int $batchId,
    ) {
        $this->onQueue('broadcast');
    }

    public function handle(
        WahaGroupGatewayInterface $groupGateway,
        GroupJoinService $joinService,
        GroupJoinOrchestratorService $orchestrator,
    ): void {
        $batch = GroupJoinBatch::query()->with('whatsappAccount')->find($this->batchId);
        if ($batch === null || $batch->status !== GroupJoinBatch::STATUS_RUNNING) {
            return;
        }

        $accountId = $batch->whatsapp_account_id;
        // Share the exact per-account outbound session lock with Campaigns & GroupForwarding
        $lock = Cache::lock("lock:broadcast_session:{$accountId}", 90);
        if (! $lock->get()) {
            self::dispatch($this->batchId)->onQueue('broadcast')->delay(now()->addSeconds(5));

            return;
        }

        $shouldDispatchNext = false;
        $nextDelaySec = 0;

        try {
            [$shouldDispatchNext, $nextDelaySec] = $this->processOneLocked($groupGateway, $joinService);
        } finally {
            $lock->release();
        }

        if ($shouldDispatchNext && $nextDelaySec <= OutboundPacingService::INLINE_DELAY_THRESHOLD_SEC) {
            $job = self::dispatch($this->batchId)->onQueue('broadcast');
            if ($nextDelaySec > 0) {
                $job->delay(now()->addSeconds($nextDelaySec));
            }
        }

        $fresh = GroupJoinBatch::query()->find($this->batchId);
        if ($fresh !== null && in_array($fresh->status, [
            GroupJoinBatch::STATUS_COMPLETED,
            GroupJoinBatch::STATUS_COMPLETED_WITH_ERRORS,
            GroupJoinBatch::STATUS_CANCELLED,
            GroupJoinBatch::STATUS_PAUSED,
        ], true)) {
            $account = WhatsappAccount::query()->find($accountId);
            if ($account !== null) {
                $orchestrator->promoteNextQueuedForAccount($account);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->claimedItemId === null) {
            return;
        }

        $item = GroupJoinItem::query()->find($this->claimedItemId);
        if ($item !== null && $item->status === GroupJoinItem::STATUS_PROCESSING) {
            $item->update([
                'status' => GroupJoinItem::STATUS_FAILED,
                'processed_at' => CarbonImmutable::now('UTC'),
                'error_message' => mb_substr($exception?->getMessage() ?? 'Worker gagal tidak terduga.', 0, 500),
            ]);
        }

        Log::error('ProcessGroupJoinNextItemJob failed unexpectedly', [
            'batch_id' => $this->batchId,
            'item_id' => $this->claimedItemId,
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function processOneLocked(
        WahaGroupGatewayInterface $groupGateway,
        GroupJoinService $joinService,
    ): array {
        $freshBatch = GroupJoinBatch::query()->with('whatsappAccount')->find($this->batchId);
        if ($freshBatch === null || $freshBatch->status !== GroupJoinBatch::STATUS_RUNNING) {
            return [false, 0];
        }

        $nowUtc = CarbonImmutable::now('UTC');

        if ($freshBatch->next_dispatch_at !== null && $freshBatch->next_dispatch_at->greaterThan($nowUtc)) {
            return [false, 0];
        }

        $account = $freshBatch->whatsappAccount;
        if ($account === null || ! $account->canSendOutbound()) {
            $this->autoPauseBatch($freshBatch, 'session_disconnected', 'Nomor WhatsApp terputus atau belum terverifikasi.', $nowUtc);

            return [false, 0];
        }

        if ((int) $freshBatch->consecutive_failures >= GroupJoinService::CIRCUIT_BREAKER_THRESHOLD) {
            $this->autoPauseBatch(
                $freshBatch,
                'circuit_breaker_consecutive_errors',
                "Otomatis dijeda: terjadi {$freshBatch->consecutive_failures} error berturut-turut. Periksa koneksi WAHA sebelum melanjutkan.",
                $nowUtc,
            );

            return [false, 0];
        }

        if ($freshBatch->next_dispatch_at !== null || $freshBatch->status_note !== null) {
            $freshBatch->update([
                'next_dispatch_at' => null,
                'status_note' => null,
            ]);
        }

        $item = DB::transaction(function () use ($freshBatch): ?GroupJoinItem {
            $query = GroupJoinItem::query()
                ->where('group_join_batch_id', $freshBatch->id)
                ->where('status', GroupJoinItem::STATUS_PENDING)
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
                'status' => GroupJoinItem::STATUS_PROCESSING,
                'claimed_at' => now('UTC'),
            ]);

            return $claimed->fresh();
        });

        if ($item === null) {
            $joinService->recalculateBatchStatus($freshBatch);

            return [false, 0];
        }

        $this->claimedItemId = $item->id;
        $item->increment('attempt_count');

        // Optional non-blocking metadata lookup before joining
        $joinInfo = null;
        try {
            $joinInfo = $groupGateway->getGroupJoinInfo($account->waha_session_name, $item->invite_url);
        } catch (Throwable) {
            $joinInfo = null;
        }

        try {
            $result = $groupGateway->joinGroup($account->waha_session_name, $item->invite_url);
        } catch (WahaClientException $e) {
            return $this->handleClientError($freshBatch, $account, $item, $joinInfo, $e, $joinService);
        } catch (WahaAmbiguousTimeoutException $e) {
            $item->update([
                'status' => GroupJoinItem::STATUS_FAILED,
                'processed_at' => CarbonImmutable::now('UTC'),
                'group_subject' => $joinInfo?->subject,
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return $this->handleTransientFailure($freshBatch, $joinService);
        }

        $processedNow = CarbonImmutable::now('UTC');
        $resolvedJid = $result->groupJid ?? $joinInfo?->groupJid;
        $resolvedSubject = $joinInfo?->subject;

        if ($result->pendingApproval) {
            $item->update([
                'status' => GroupJoinItem::STATUS_PENDING_APPROVAL,
                'joined_group_jid' => $resolvedJid,
                'group_subject' => $resolvedSubject,
                'processed_at' => $processedNow,
                'error_message' => $result->rawMessage,
            ]);
        } else {
            $item->update([
                'status' => GroupJoinItem::STATUS_JOINED,
                'joined_group_jid' => $resolvedJid,
                'group_subject' => $resolvedSubject,
                'processed_at' => $processedNow,
                'error_message' => null,
            ]);

            if ($resolvedJid !== null) {
                $this->upsertJoinedWhatsappGroup($account, $freshBatch, $resolvedJid, $joinInfo, $processedNow);
            }
        }

        return $this->scheduleAfterProcessed($freshBatch, $account, $joinService, countTowardBatch: true, nowUtc: $processedNow);
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function handleClientError(
        GroupJoinBatch $batch,
        WhatsappAccount $account,
        GroupJoinItem $item,
        ?WahaGroupJoinInfo $joinInfo,
        WahaClientException $e,
        GroupJoinService $joinService,
    ): array {
        $nowUtc = CarbonImmutable::now('UTC');
        $msg = mb_substr($e->getMessage(), 0, 500);
        $lower = strtolower($msg);

        if ($e->statusCode === 409
            || str_contains($lower, 'already')
            || str_contains($lower, 'participant')
            || str_contains($lower, 'in group')
        ) {
            $item->update([
                'status' => GroupJoinItem::STATUS_ALREADY_MEMBER,
                'joined_group_jid' => $joinInfo?->groupJid,
                'group_subject' => $joinInfo?->subject,
                'processed_at' => $nowUtc,
                'error_message' => $msg,
            ]);

            if ($joinInfo?->groupJid !== null) {
                $this->upsertJoinedWhatsappGroup($account, $batch, $joinInfo->groupJid, $joinInfo, $nowUtc);
            }

            $batch->update(['consecutive_failures' => 0]);

            return $this->scheduleAfterSkipped($batch, $joinService);
        }

        if ($e->statusCode !== 429
            && $e->statusCode < 500
            && (str_contains($lower, 'approval')
                || str_contains($lower, 'join request')
                || str_contains($lower, 'pending_approval')
                || str_contains($lower, 'awaiting'))
        ) {
            $item->update([
                'status' => GroupJoinItem::STATUS_PENDING_APPROVAL,
                'joined_group_jid' => $joinInfo?->groupJid,
                'group_subject' => $joinInfo?->subject,
                'processed_at' => $nowUtc,
                'error_message' => $msg,
            ]);

            $batch->update(['consecutive_failures' => 0]);

            return $this->scheduleAfterProcessed($batch, $account, $joinService, countTowardBatch: true, nowUtc: $nowUtc);
        }

        $isPermanentInviteError = in_array($e->statusCode, [400, 403, 404, 410], true)
            || str_contains($lower, 'revoked')
            || str_contains($lower, 'expired')
            || str_contains($lower, 'invalid')
            || str_contains($lower, 'not-found')
            || str_contains($lower, 'not found')
            || str_contains($lower, 'gone')
            || str_contains($lower, 'full')
            || str_contains($lower, 'not-authorized');

        if ($isPermanentInviteError) {
            $item->update([
                'status' => GroupJoinItem::STATUS_INVALID_OR_EXPIRED,
                'group_subject' => $joinInfo?->subject,
                'processed_at' => $nowUtc,
                'error_message' => $msg,
            ]);

            // Permanent bad link should NOT trip the circuit breaker
            return $this->scheduleAfterSkipped($batch, $joinService);
        }

        $item->update([
            'status' => GroupJoinItem::STATUS_FAILED,
            'group_subject' => $joinInfo?->subject,
            'processed_at' => $nowUtc,
            'error_message' => $msg,
        ]);

        return $this->handleTransientFailure($batch, $joinService);
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function handleTransientFailure(GroupJoinBatch $batch, GroupJoinService $joinService): array
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $newConsecutive = ((int) $batch->consecutive_failures) + 1;
        $batch->update(['consecutive_failures' => $newConsecutive]);

        if ($newConsecutive >= GroupJoinService::CIRCUIT_BREAKER_THRESHOLD) {
            $this->autoPauseBatch(
                $batch->fresh(),
                'circuit_breaker_consecutive_errors',
                "Otomatis dijeda: terjadi {$newConsecutive} error berturut-turut saat join grup. Periksa akun WA sebelum melanjutkan.",
                $nowUtc,
            );

            return [false, 0];
        }

        return $this->scheduleAfterProcessed($batch->fresh(), $batch->whatsappAccount, $joinService, countTowardBatch: false, nowUtc: $nowUtc);
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function scheduleAfterProcessed(
        GroupJoinBatch $batch,
        WhatsappAccount $account,
        GroupJoinService $joinService,
        bool $countTowardBatch,
        CarbonImmutable $nowUtc,
    ): array {
        $hasMore = $batch->items()->where('status', GroupJoinItem::STATUS_PENDING)->exists();
        if (! $hasMore) {
            $batch->update([
                'consecutive_failures' => $countTowardBatch ? 0 : $batch->consecutive_failures,
                'next_dispatch_at' => null,
                'status_note' => null,
            ]);
            $joinService->recalculateBatchStatus($batch);

            return [false, 0];
        }

        $tz = $account->timezone ?: 'Asia/Jakarta';
        $batchSize = max(1, (int) $batch->batch_size);
        $newBatchCount = $countTowardBatch ? ((int) $batch->batch_processed_count) + 1 : (int) $batch->batch_processed_count;

        if ($countTowardBatch && $newBatchCount >= $batchSize) {
            $coolMin = max(60, (int) $batch->batch_cooldown_min_sec);
            $coolMax = max($coolMin, (int) $batch->batch_cooldown_max_sec);
            $delaySec = random_int($coolMin, $coolMax);
            $nextAt = $nowUtc->addSeconds($delaySec);
            $nextWib = $nextAt->setTimezone($tz)->format('H:i');

            $batch->update([
                'consecutive_failures' => 0,
                'batch_processed_count' => 0,
                'next_dispatch_at' => $nextAt,
                'status_note' => "Istirahat batch ({$batchSize} grup) — lanjut otomatis pukul {$nextWib} WIB.",
            ]);

            return [false, $delaySec];
        }

        $min = max(1, (int) $batch->delay_min_sec);
        $max = max($min, (int) $batch->delay_max_sec);
        $delaySec = intdiv(random_int($min, $max) + random_int($min, $max), 2);
        $isLongDefer = $delaySec > OutboundPacingService::INLINE_DELAY_THRESHOLD_SEC;

        $batch->update([
            'consecutive_failures' => $countTowardBatch ? 0 : $batch->consecutive_failures,
            'batch_processed_count' => $newBatchCount,
            'next_dispatch_at' => $isLongDefer ? $nowUtc->addSeconds($delaySec) : null,
            'status_note' => $isLongDefer
                ? 'Menunggu jeda aman — lanjut otomatis pukul '.$nowUtc->addSeconds($delaySec)->setTimezone($tz)->format('H:i').' WIB.'
                : null,
        ]);

        return [! $isLongDefer, $delaySec];
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function scheduleAfterSkipped(GroupJoinBatch $batch, GroupJoinService $joinService): array
    {
        $hasMore = $batch->items()->where('status', GroupJoinItem::STATUS_PENDING)->exists();
        if (! $hasMore) {
            $joinService->recalculateBatchStatus($batch);

            return [false, 0];
        }

        return [true, random_int(8, 15)];
    }

    private function upsertJoinedWhatsappGroup(
        WhatsappAccount $account,
        GroupJoinBatch $batch,
        string $groupJid,
        ?WahaGroupJoinInfo $joinInfo,
        CarbonImmutable $nowUtc,
    ): void {
        $autoTags = is_array($batch->auto_tags) ? $batch->auto_tags : [];

        $existing = WhatsappGroup::query()
            ->where('whatsapp_account_id', $account->id)
            ->where('group_jid', $groupJid)
            ->first();

        if ($existing === null) {
            WhatsappGroup::create([
                'whatsapp_account_id' => $account->id,
                'group_jid' => $groupJid,
                'subject' => $joinInfo?->subject ?: $groupJid,
                'is_announce' => $joinInfo?->isAnnounce ?? false,
                'is_member' => true,
                'tags' => $autoTags,
                'last_synced_at' => $nowUtc,
            ]);

            return;
        }

        $mergedTags = array_values(array_unique(array_merge(
            is_array($existing->tags) ? $existing->tags : [],
            $autoTags,
        )));

        $existing->update([
            'subject' => $joinInfo?->subject ?: $existing->subject,
            'is_announce' => $joinInfo !== null ? $joinInfo->isAnnounce : $existing->is_announce,
            'is_member' => true,
            'tags' => $mergedTags,
            'last_synced_at' => $nowUtc,
        ]);
    }

    private function autoPauseBatch(GroupJoinBatch $batch, string $reason, ?string $note, CarbonImmutable $nowUtc): void
    {
        DB::transaction(function () use ($batch, $reason, $note, $nowUtc): void {
            $locked = GroupJoinBatch::query()->whereKey($batch->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== GroupJoinBatch::STATUS_RUNNING) {
                return;
            }

            $locked->update([
                'status' => GroupJoinBatch::STATUS_PAUSED,
                'paused_reason' => $reason,
                'status_note' => $note,
                'next_dispatch_at' => null,
            ]);

            $locked->items()
                ->where('status', GroupJoinItem::STATUS_PENDING)
                ->update(['status' => GroupJoinItem::STATUS_PAUSED, 'updated_at' => $nowUtc]);
        });
    }
}

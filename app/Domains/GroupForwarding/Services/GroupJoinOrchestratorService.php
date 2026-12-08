<?php

namespace App\Domains\GroupForwarding\Services;

use App\Domains\GroupForwarding\Jobs\ProcessGroupJoinNextItemJob;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class GroupJoinOrchestratorService
{
    public function __construct(
        private readonly GroupJoinService $joinService,
        private readonly OutboundPacingService $pacing,
    ) {}

    /**
     * @return array{stuck_failed: int, promoted_running: int, rekicked_running: int}
     */
    public function tick(?CarbonImmutable $nowUtc = null): array
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');

        return [
            'stuck_failed' => $this->sweepStuckProcessing($now),
            'promoted_running' => $this->promoteQueuedBatchesPerAccount($now),
            'rekicked_running' => $this->rekickStalledOrDueRunningBatches($now),
        ];
    }

    public function promoteNextQueuedForAccount(WhatsappAccount $account, ?CarbonImmutable $nowUtc = null): ?GroupJoinBatch
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        if (! $account->canSendOutbound()) {
            return null;
        }

        $promoted = DB::transaction(function () use ($account, $now): ?GroupJoinBatch {
            $lockedAccount = WhatsappAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($lockedAccount === null || ! $lockedAccount->canSendOutbound()) {
                return null;
            }

            // 3-way mutual exclusion: never run Campaign, GroupForwardRun, and GroupJoinBatch concurrently
            if ($this->pacing->hasActiveRunningJobOnAccount($lockedAccount->id)) {
                return null;
            }

            $next = GroupJoinBatch::query()
                ->where('whatsapp_account_id', $lockedAccount->id)
                ->where('status', GroupJoinBatch::STATUS_QUEUED)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($next === null) {
                return null;
            }

            $next->update([
                'status' => GroupJoinBatch::STATUS_RUNNING,
                'started_at' => $next->started_at ?? $now,
                'paused_reason' => null,
            ]);

            return $next->fresh();
        });

        if ($promoted !== null) {
            ProcessGroupJoinNextItemJob::dispatch($promoted->id)->onQueue('broadcast');
        }

        return $promoted;
    }

    private function sweepStuckProcessing(CarbonImmutable $now): int
    {
        $cutoff = $now->subSeconds(90);

        $affectedBatchIds = GroupJoinItem::query()
            ->where('status', GroupJoinItem::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->pluck('group_join_batch_id')
            ->unique()
            ->all();

        $moved = GroupJoinItem::query()
            ->where('status', GroupJoinItem::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->update([
                'status' => GroupJoinItem::STATUS_FAILED,
                'processed_at' => $now,
                'error_message' => 'Worker tidak merespons lebih dari 90 detik; silakan ulangi link gagal.',
                'updated_at' => $now,
            ]);

        foreach ($affectedBatchIds as $batchId) {
            $batch = GroupJoinBatch::query()->find($batchId);
            if ($batch !== null && $batch->status === GroupJoinBatch::STATUS_RUNNING) {
                $this->joinService->recalculateBatchStatus($batch);
            }
        }

        return $moved;
    }

    private function promoteQueuedBatchesPerAccount(CarbonImmutable $now): int
    {
        $accountIds = GroupJoinBatch::query()
            ->where('status', GroupJoinBatch::STATUS_QUEUED)
            ->distinct()
            ->pluck('whatsapp_account_id');

        $promoted = 0;
        foreach ($accountIds as $accountId) {
            $account = WhatsappAccount::query()->find($accountId);
            if ($account !== null && $this->promoteNextQueuedForAccount($account, $now) !== null) {
                $promoted++;
            }
        }

        return $promoted;
    }

    private function rekickStalledOrDueRunningBatches(CarbonImmutable $now): int
    {
        $stallCutoff = $now->subSeconds(120);
        $runningBatches = GroupJoinBatch::query()
            ->where('status', GroupJoinBatch::STATUS_RUNNING)
            ->get();

        $rekicked = 0;
        foreach ($runningBatches as $batch) {
            if ($batch->next_dispatch_at !== null && $batch->next_dispatch_at->greaterThan($now)) {
                continue;
            }

            $hasPending = $batch->items()->where('status', GroupJoinItem::STATUS_PENDING)->exists();
            if (! $hasPending) {
                $this->joinService->recalculateBatchStatus($batch);
                continue;
            }

            $isDueFromDefer = $batch->next_dispatch_at !== null && $batch->next_dispatch_at->lessThanOrEqualTo($now);
            $lastClaimed = $batch->items()->max('claimed_at');
            $lastActivity = $lastClaimed !== null
                ? CarbonImmutable::parse((string) $lastClaimed, 'UTC')
                : ($batch->started_at ?? $batch->updated_at);

            if (! $isDueFromDefer && $lastActivity !== null && $lastActivity->greaterThan($stallCutoff)) {
                continue;
            }

            $probeLock = Cache::lock("lock:broadcast_session:{$batch->whatsapp_account_id}", 5);
            if (! $probeLock->get()) {
                continue;
            }
            $probeLock->release();

            ProcessGroupJoinNextItemJob::dispatch($batch->id)->onQueue('broadcast');
            $rekicked++;
        }

        return $rekicked;
    }
}

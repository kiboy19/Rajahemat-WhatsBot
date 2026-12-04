<?php

namespace App\Domains\GroupForwarding\Services;

use App\Domains\GroupForwarding\Jobs\ProcessGroupForwardNextDeliveryJob;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardRun;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class GroupForwardOrchestratorService
{
    public function __construct(
        private readonly GroupForwardScheduleService $scheduleService,
        private readonly OutboundPacingService $pacing,
    ) {}

    /**
     * @return array{stuck_moved_to_review: int, expired_runs: int, promoted_scheduled: int, promoted_running: int, rekicked_running: int}
     */
    public function tick(?CarbonImmutable $nowUtc = null): array
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');

        return [
            'stuck_moved_to_review' => $this->sweepStuckProcessing($now),
            'expired_runs' => $this->sweepExpiredRuns($now),
            'promoted_scheduled' => $this->promoteDueScheduledRuns($now),
            'promoted_running' => $this->promoteQueuedRunsPerAccount($now),
            'rekicked_running' => $this->rekickStalledOrDueRunningRuns($now),
        ];
    }

    public function promoteNextQueuedForAccount(WhatsappAccount $account, ?CarbonImmutable $nowUtc = null): ?GroupForwardRun
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        if (! $account->canSendOutbound()) {
            return null;
        }

        $promoted = DB::transaction(function () use ($account, $now): ?GroupForwardRun {
            $lockedAccount = WhatsappAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($lockedAccount === null || ! $lockedAccount->canSendOutbound()) {
                return null;
            }

            // Enforce cross-feature exclusivity: only 1 Campaign OR 1 GroupForwardRun running per account
            if ($this->pacing->hasActiveRunningJobOnAccount($lockedAccount->id)) {
                return null;
            }

            $next = GroupForwardRun::query()
                ->where('whatsapp_account_id', $lockedAccount->id)
                ->where('status', GroupForwardRun::STATUS_QUEUED)
                ->where('expires_at', '>', $now)
                ->orderByRaw('COALESCE(scheduled_at, created_at) ASC')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($next === null) {
                return null;
            }

            $this->scheduleService->materializeDeliveriesForRun($next);

            $next->update([
                'status' => GroupForwardRun::STATUS_RUNNING,
                'started_at' => $next->started_at ?? $now,
                'paused_reason' => null,
            ]);

            return $next->fresh();
        });

        if ($promoted !== null) {
            ProcessGroupForwardNextDeliveryJob::dispatch($promoted->id)->onQueue('broadcast');
        }

        return $promoted;
    }

    private function sweepStuckProcessing(CarbonImmutable $now): int
    {
        $cutoff = $now->subSeconds(90);

        $affectedRunIds = GroupForwardDelivery::query()
            ->where('status', GroupForwardDelivery::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->pluck('group_forward_run_id')
            ->unique()
            ->all();

        $moved = GroupForwardDelivery::query()
            ->where('status', GroupForwardDelivery::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->update([
                'status' => GroupForwardDelivery::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'worker_crash_unknown_outcome',
                'last_error' => 'Worker tidak merespons lebih dari 90 detik; status forward belum pasti.',
                'updated_at' => $now,
            ]);

        foreach ($affectedRunIds as $runId) {
            $run = GroupForwardRun::query()->find($runId);
            if ($run !== null && $run->status === GroupForwardRun::STATUS_RUNNING) {
                $this->scheduleService->recalculateRunAndJobStatus($run);
            }
        }

        return $moved;
    }

    private function sweepExpiredRuns(CarbonImmutable $now): int
    {
        $expiredIds = GroupForwardRun::query()
            ->whereIn('status', [
                GroupForwardRun::STATUS_SCHEDULED,
                GroupForwardRun::STATUS_QUEUED,
                GroupForwardRun::STATUS_RUNNING,
                GroupForwardRun::STATUS_PAUSED,
            ])
            ->where('expires_at', '<=', $now)
            ->pluck('id')
            ->all();

        $count = 0;
        foreach ($expiredIds as $id) {
            $didExpire = DB::transaction(function () use ($id, $now): bool {
                $locked = GroupForwardRun::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || ! in_array($locked->status, [
                    GroupForwardRun::STATUS_SCHEDULED,
                    GroupForwardRun::STATUS_QUEUED,
                    GroupForwardRun::STATUS_RUNNING,
                    GroupForwardRun::STATUS_PAUSED,
                ], true)) {
                    return false;
                }

                $this->scheduleService->expireLockedRun($locked, $now);

                return true;
            });

            if ($didExpire) {
                $count++;
            }
        }

        return $count;
    }

    private function promoteDueScheduledRuns(CarbonImmutable $now): int
    {
        $dueIds = GroupForwardRun::query()
            ->where('status', GroupForwardRun::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->pluck('id')
            ->all();

        $promoted = 0;
        foreach ($dueIds as $id) {
            $ok = DB::transaction(function () use ($id, $now): bool {
                $locked = GroupForwardRun::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== GroupForwardRun::STATUS_SCHEDULED) {
                    return false;
                }

                $this->scheduleService->materializeDeliveriesForRun($locked);
                $locked->update([
                    'status' => GroupForwardRun::STATUS_QUEUED,
                    'updated_at' => $now,
                ]);

                return true;
            });

            if ($ok) {
                $promoted++;
            }
        }

        return $promoted;
    }

    private function promoteQueuedRunsPerAccount(CarbonImmutable $now): int
    {
        $accountIds = GroupForwardRun::query()
            ->where('status', GroupForwardRun::STATUS_QUEUED)
            ->distinct()
            ->pluck('whatsapp_account_id')
            ->all();

        $promotedCount = 0;
        foreach ($accountIds as $accountId) {
            $account = WhatsappAccount::query()->find($accountId);
            if ($account !== null && $this->promoteNextQueuedForAccount($account, $now) !== null) {
                $promotedCount++;
            }
        }

        return $promotedCount;
    }

    private function rekickStalledOrDueRunningRuns(CarbonImmutable $now): int
    {
        $stallCutoff = $now->subSeconds(120);

        $runningRuns = GroupForwardRun::query()
            ->with('whatsappAccount')
            ->where('status', GroupForwardRun::STATUS_RUNNING)
            ->get();

        $rekicked = 0;
        foreach ($runningRuns as $run) {
            $account = $run->whatsappAccount;
            if ($account === null || ! $account->canSendOutbound()) {
                continue;
            }

            if ($run->next_dispatch_at !== null && $run->next_dispatch_at->greaterThan($now)) {
                continue;
            }

            $pendingExists = $run->deliveries()
                ->where('status', GroupForwardDelivery::STATUS_PENDING)
                ->exists();

            if (! $pendingExists) {
                $run->update(['next_dispatch_at' => null, 'pacing_status_note' => null]);
                $this->scheduleService->recalculateRunAndJobStatus($run);
                continue;
            }

            $isDueFromDefer = $run->next_dispatch_at !== null && $run->next_dispatch_at->lessThanOrEqualTo($now);

            if (! $isDueFromDefer) {
                if ($run->started_at !== null && $run->started_at->greaterThan($stallCutoff)) {
                    continue;
                }
                $recentActivity = $run->deliveries()
                    ->whereNotNull('claimed_at')
                    ->where('claimed_at', '>', $stallCutoff)
                    ->exists();
                if ($recentActivity) {
                    continue;
                }
            }

            $probeLock = Cache::lock("lock:broadcast_session:{$account->id}", 5);
            if (! $probeLock->get()) {
                continue;
            }
            $probeLock->release();

            ProcessGroupForwardNextDeliveryJob::dispatch($run->id)->onQueue('broadcast');
            $rekicked++;
        }

        return $rekicked;
    }
}

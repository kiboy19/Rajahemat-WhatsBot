<?php

namespace App\Domains\ContactForwarding\Services;

use App\Domains\ContactForwarding\Jobs\ProcessContactForwardDeliveryJob;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Models\ContactForwardDelivery;
use App\Models\ContactForwardRun;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ContactForwardOrchestratorService
{
    public function __construct(
        private readonly ContactForwardService $forwardService,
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

    public function promoteNextQueuedForAccount(WhatsappAccount $account, ?CarbonImmutable $nowUtc = null): ?ContactForwardRun
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        if (! $account->canSendOutbound()) {
            return null;
        }

        $promoted = DB::transaction(function () use ($account, $now): ?ContactForwardRun {
            $lockedAccount = WhatsappAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($lockedAccount === null || ! $lockedAccount->canSendOutbound()) {
                return null;
            }

            // 4-way mutual exclusion per WA account
            if ($this->pacing->hasActiveRunningJobOnAccount($lockedAccount->id)) {
                return null;
            }

            $next = ContactForwardRun::query()
                ->where('whatsapp_account_id', $lockedAccount->id)
                ->where('status', ContactForwardRun::STATUS_QUEUED)
                ->where('expires_at', '>', $now)
                ->orderByRaw('COALESCE(scheduled_at, created_at) ASC')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($next === null) {
                return null;
            }

            $next->update([
                'status' => ContactForwardRun::STATUS_RUNNING,
                'started_at' => $next->started_at ?? $now,
                'paused_reason' => null,
            ]);

            return $next->fresh();
        });

        if ($promoted !== null) {
            ProcessContactForwardDeliveryJob::dispatch($promoted->id)->onQueue('broadcast');
        }

        return $promoted;
    }

    private function sweepStuckProcessing(CarbonImmutable $now): int
    {
        $cutoff = $now->subSeconds(90);

        $affectedRunIds = ContactForwardDelivery::query()
            ->where('status', ContactForwardDelivery::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->pluck('contact_forward_run_id')
            ->unique()
            ->all();

        $moved = ContactForwardDelivery::query()
            ->where('status', ContactForwardDelivery::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->update([
                'status' => ContactForwardDelivery::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'worker_crash_unknown_outcome',
                'last_error' => 'Worker tidak merespons lebih dari 90 detik; status forward belum pasti.',
                'updated_at' => $now,
            ]);

        foreach ($affectedRunIds as $runId) {
            $run = ContactForwardRun::query()->find($runId);
            if ($run !== null && $run->status === ContactForwardRun::STATUS_RUNNING) {
                $this->forwardService->recalculateRunAndJobStatus($run);
            }
        }

        return $moved;
    }

    private function sweepExpiredRuns(CarbonImmutable $now): int
    {
        $expiredIds = ContactForwardRun::query()
            ->whereIn('status', [
                ContactForwardRun::STATUS_SCHEDULED,
                ContactForwardRun::STATUS_QUEUED,
                ContactForwardRun::STATUS_RUNNING,
                ContactForwardRun::STATUS_PAUSED,
            ])
            ->where('expires_at', '<=', $now)
            ->pluck('id')
            ->all();

        $count = 0;
        foreach ($expiredIds as $id) {
            $didExpire = DB::transaction(function () use ($id, $now): bool {
                $locked = ContactForwardRun::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || ! in_array($locked->status, [
                    ContactForwardRun::STATUS_SCHEDULED,
                    ContactForwardRun::STATUS_QUEUED,
                    ContactForwardRun::STATUS_RUNNING,
                    ContactForwardRun::STATUS_PAUSED,
                ], true)) {
                    return false;
                }

                $this->forwardService->expireLockedRun($locked, $now);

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
        $dueIds = ContactForwardRun::query()
            ->where('status', ContactForwardRun::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->pluck('id')
            ->all();

        $promoted = 0;
        foreach ($dueIds as $id) {
            $ok = DB::transaction(function () use ($id, $now): bool {
                $locked = ContactForwardRun::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== ContactForwardRun::STATUS_SCHEDULED) {
                    return false;
                }

                $locked->update([
                    'status' => ContactForwardRun::STATUS_QUEUED,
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
        $accountIds = ContactForwardRun::query()
            ->where('status', ContactForwardRun::STATUS_QUEUED)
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

        $runningRuns = ContactForwardRun::query()
            ->with('whatsappAccount')
            ->where('status', ContactForwardRun::STATUS_RUNNING)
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

            $nextPending = $run->deliveries()
                ->where('status', ContactForwardDelivery::STATUS_PENDING)
                ->orderBy('scheduled_at')
                ->orderBy('id')
                ->first();

            if ($nextPending === null) {
                $run->update(['next_dispatch_at' => null, 'pacing_status_note' => null]);
                $this->forwardService->recalculateRunAndJobStatus($run);
                continue;
            }

            if ($nextPending->scheduled_at->greaterThan($now)) {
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

            ProcessContactForwardDeliveryJob::dispatch($run->id)->onQueue('broadcast');
            $rekicked++;
        }

        return $rekicked;
    }
}

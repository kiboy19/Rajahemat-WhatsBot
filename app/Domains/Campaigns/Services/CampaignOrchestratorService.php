<?php

namespace App\Domains\Campaigns\Services;

use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CampaignOrchestratorService
{
    public function __construct(
        private readonly CampaignLifecycleService $lifecycle,
        private readonly OutboundPacingService $pacing,
    ) {}

    /**
     * @return array{stuck_moved_to_review: int, expired_campaigns: int, promoted_scheduled: int, promoted_running: int, rekicked_running: int}
     */
    public function tick(?CarbonImmutable $nowUtc = null): array
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');

        $stuckMoved = $this->sweepStuckProcessing($now);
        $expiredCount = $this->sweepExpiredCampaigns($now);
        $promotedScheduled = $this->promoteDueScheduledCampaigns($now);
        $promotedRunning = $this->promoteQueuedCampaignsPerAccount($now);
        $rekickedRunning = $this->rekickStalledRunningCampaigns($now);

        return [
            'stuck_moved_to_review' => $stuckMoved,
            'expired_campaigns' => $expiredCount,
            'promoted_scheduled' => $promotedScheduled,
            'promoted_running' => $promotedRunning,
            'rekicked_running' => $rekickedRunning,
        ];
    }

    public function promoteNextQueuedForAccount(WhatsappAccount $account, ?CarbonImmutable $nowUtc = null): ?Campaign
    {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        if (! $account->canSendOutbound()) {
            return null;
        }

        $promoted = DB::transaction(function () use ($account, $now): ?Campaign {
            $lockedAccount = WhatsappAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($lockedAccount === null || ! $lockedAccount->canSendOutbound()) {
                return null;
            }

            if ($this->pacing->hasActiveRunningJobOnAccount($lockedAccount->id)) {
                return null;
            }

            $next = Campaign::query()
                ->where('whatsapp_account_id', $lockedAccount->id)
                ->where('status', Campaign::STATUS_QUEUED)
                ->where(function ($q) use ($now): void {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                })
                ->orderBy('confirmed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($next === null) {
                return null;
            }

            $next->update([
                'status' => Campaign::STATUS_RUNNING,
                'started_at' => $next->started_at ?? $now,
                'paused_reason' => null,
            ]);

            return $next->fresh();
        });

        if ($promoted !== null) {
            ProcessCampaignNextRecipientJob::dispatch($promoted->id)->onQueue('broadcast');
        }

        return $promoted;
    }

    private function sweepStuckProcessing(CarbonImmutable $now): int
    {
        $cutoff = $now->subSeconds(90);

        $affectedCampaignIds = CampaignRecipient::query()
            ->where('status', CampaignRecipient::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->pluck('campaign_id')
            ->unique()
            ->all();

        $moved = CampaignRecipient::query()
            ->where('status', CampaignRecipient::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->update([
                'status' => CampaignRecipient::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'worker_crash_unknown_outcome',
                'last_error' => 'Worker tidak merespons lebih dari 90 detik; status kirim belum pasti.',
                'updated_at' => $now,
            ]);

        foreach ($affectedCampaignIds as $campId) {
            $camp = Campaign::query()->find($campId);
            if ($camp !== null && $camp->status === Campaign::STATUS_RUNNING) {
                $this->lifecycle->recalculateStatus($camp);
            }
        }

        return $moved;
    }

    private function sweepExpiredCampaigns(CarbonImmutable $now): int
    {
        $expiredIds = Campaign::query()
            ->whereIn('status', [
                Campaign::STATUS_SCHEDULED,
                Campaign::STATUS_QUEUED,
                Campaign::STATUS_RUNNING,
                Campaign::STATUS_PAUSED,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->pluck('id')
            ->all();

        $count = 0;
        foreach ($expiredIds as $id) {
            $didExpire = DB::transaction(function () use ($id, $now): bool {
                $locked = Campaign::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked === null || ! in_array($locked->status, [
                    Campaign::STATUS_SCHEDULED,
                    Campaign::STATUS_QUEUED,
                    Campaign::STATUS_RUNNING,
                    Campaign::STATUS_PAUSED,
                ], true)) {
                    return false;
                }

                $this->lifecycle->expireLockedCampaign($locked, $now);

                return true;
            });

            if ($didExpire) {
                $count++;
            }
        }

        return $count;
    }

    private function promoteDueScheduledCampaigns(CarbonImmutable $now): int
    {
        return Campaign::query()
            ->where('status', Campaign::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $now)
            ->where(function ($q) use ($now): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->update([
                'status' => Campaign::STATUS_QUEUED,
                'updated_at' => $now,
            ]);
    }

    private function promoteQueuedCampaignsPerAccount(CarbonImmutable $now): int
    {
        $accountIds = Campaign::query()
            ->where('status', Campaign::STATUS_QUEUED)
            ->distinct()
            ->pluck('whatsapp_account_id')
            ->all();

        $promotedCount = 0;
        foreach ($accountIds as $accountId) {
            $account = WhatsappAccount::query()->find($accountId);
            if ($account === null) {
                continue;
            }
            if ($this->promoteNextQueuedForAccount($account, $now) !== null) {
                $promotedCount++;
            }
        }

        return $promotedCount;
    }

    private function rekickStalledRunningCampaigns(CarbonImmutable $now): int
    {
        $stallCutoff = $now->subSeconds(120);

        $runningCampaigns = Campaign::query()
            ->with('whatsappAccount')
            ->where('status', Campaign::STATUS_RUNNING)
            ->get();

        $rekicked = 0;
        foreach ($runningCampaigns as $campaign) {
            $account = $campaign->whatsappAccount;
            if ($account === null || ! $account->canSendOutbound()) {
                continue;
            }

            // Strictly respect deferred cooldown / quiet-hours / hourly-quota timestamp
            if ($campaign->next_dispatch_at !== null && $campaign->next_dispatch_at->greaterThan($now)) {
                continue;
            }

            $pendingExists = $campaign->recipients()
                ->where('status', CampaignRecipient::STATUS_PENDING)
                ->exists();

            if (! $pendingExists) {
                $campaign->update(['next_dispatch_at' => null, 'pacing_status_note' => null]);
                $this->lifecycle->recalculateStatus($campaign);
                continue;
            }

            $isDueFromDefer = $campaign->next_dispatch_at !== null && $campaign->next_dispatch_at->lessThanOrEqualTo($now);

            if (! $isDueFromDefer) {
                if ($campaign->started_at !== null && $campaign->started_at->greaterThan($stallCutoff)) {
                    continue;
                }

                $recentActivity = $campaign->recipients()
                    ->whereNotNull('claimed_at')
                    ->where('claimed_at', '>', $stallCutoff)
                    ->exists();

                if ($recentActivity) {
                    continue;
                }
            }

            // Probe whether broadcast session lock is currently held
            $probeLock = Cache::lock("lock:broadcast_session:{$account->id}", 5);
            if (! $probeLock->get()) {
                continue;
            }
            $probeLock->release();

            ProcessCampaignNextRecipientJob::dispatch($campaign->id)->onQueue('broadcast');
            $rekicked++;
        }

        return $rekicked;
    }
}

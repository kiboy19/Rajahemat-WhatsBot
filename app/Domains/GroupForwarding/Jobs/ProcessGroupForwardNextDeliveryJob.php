<?php

namespace App\Domains\GroupForwarding\Jobs;

use App\Domains\GroupForwarding\Services\GroupForwardScheduleService;
use App\Domains\Outbound\Data\PacingPreCheckDecision;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardRun;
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
use Throwable;

class ProcessGroupForwardNextDeliveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // STRICT INVARIANT: Never auto-retry ambiguous WAHA forwards.
    public int $tries = 1;

    public ?int $claimedDeliveryId = null;

    public function __construct(
        public readonly int $runId,
    ) {}

    public function handle(
        WahaGroupGatewayInterface $groupGateway,
        GroupForwardScheduleService $scheduleService,
        ?OutboundPacingService $pacing = null,
    ): void {
        $pacing ??= app(OutboundPacingService::class);

        $run = GroupForwardRun::query()->with(['job', 'whatsappAccount'])->find($this->runId);
        if ($run === null || $run->status !== GroupForwardRun::STATUS_RUNNING) {
            return;
        }

        $account = $run->whatsappAccount;
        if ($account === null) {
            return;
        }

        if ($run->next_dispatch_at !== null && $run->next_dispatch_at->greaterThan(CarbonImmutable::now('UTC'))) {
            return;
        }

        // Shared session lock with ProcessCampaignNextRecipientJob — never run concurrently on same WA number!
        $lock = Cache::lock("lock:broadcast_session:{$account->id}", 90);
        if (! $lock->get()) {
            return;
        }

        $shouldChainNext = false;
        $nextDelaySec = 0;

        try {
            [$shouldChainNext, $nextDelaySec] = $this->processOneDelivery($run, $groupGateway, $scheduleService, $pacing);
        } finally {
            $lock->release();
        }

        if ($shouldChainNext && $nextDelaySec <= OutboundPacingService::INLINE_DELAY_THRESHOLD_SEC) {
            $pendingDispatch = self::dispatch($this->runId)->onQueue('broadcast');
            if ($nextDelaySec > 0) {
                $pendingDispatch->delay(now()->addSeconds($nextDelaySec));
            }
        }
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function processOneDelivery(
        GroupForwardRun $run,
        WahaGroupGatewayInterface $groupGateway,
        GroupForwardScheduleService $scheduleService,
        OutboundPacingService $pacing,
    ): array {
        $freshRun = $run->fresh(['job', 'whatsappAccount']);
        if ($freshRun === null || $freshRun->status !== GroupForwardRun::STATUS_RUNNING || $freshRun->job === null) {
            return [false, 0];
        }

        $nowUtc = CarbonImmutable::now('UTC');
        if ($freshRun->next_dispatch_at !== null && $freshRun->next_dispatch_at->greaterThan($nowUtc)) {
            return [false, 0];
        }

        if ($freshRun->expires_at->lessThanOrEqualTo($nowUtc)) {
            DB::transaction(function () use ($freshRun, $nowUtc, $scheduleService): void {
                $locked = GroupForwardRun::query()->whereKey($freshRun->id)->lockForUpdate()->first();
                if ($locked !== null) {
                    $scheduleService->expireLockedRun($locked, $nowUtc);
                }
            });

            return [false, 0];
        }

        $account = $freshRun->whatsappAccount;
        if ($account === null || ! $account->canSendOutbound()) {
            $this->autoPauseRun($freshRun, 'session_disconnected', 'Nomor WhatsApp terputus atau belum terverifikasi.', $nowUtc);

            return [false, 0];
        }

        // Pre-send pacing & combined quota check (24/7: no working-hours / quiet-hours restriction for Group Forwarding)
        [$processedSinceReset, $failedSinceReset] = $this->circuitBreakerCounts($freshRun);
        $decision = $pacing->evaluateBeforeSend(
            account: $account,
            consecutiveFailures: (int) $freshRun->consecutive_failures,
            totalProcessedSinceReset: $processedSinceReset,
            totalFailedSinceReset: $failedSinceReset,
            nowUtc: $nowUtc,
            enforceSendingWindow: false,
        );

        if ($decision->action === PacingPreCheckDecision::ACTION_PAUSE) {
            $this->autoPauseRun($freshRun, (string) $decision->reason, $decision->statusNote, $nowUtc);

            return [false, 0];
        }

        if ($decision->action === PacingPreCheckDecision::ACTION_DEFER) {
            $freshRun->update([
                'next_dispatch_at' => $decision->nextDispatchAtUtc,
                'pacing_status_note' => $decision->statusNote,
            ]);

            return [false, 0];
        }

        // Clear any prior defer timestamp/note now that pacing allows sending so skips never stay due
        if ($freshRun->next_dispatch_at !== null || $freshRun->pacing_status_note !== null) {
            $freshRun->update([
                'next_dispatch_at' => null,
                'pacing_status_note' => null,
            ]);
        }

        // Atomically claim 1 pending group delivery
        $delivery = DB::transaction(function () use ($freshRun): ?GroupForwardDelivery {
            $query = GroupForwardDelivery::query()
                ->where('group_forward_run_id', $freshRun->id)
                ->where('status', GroupForwardDelivery::STATUS_PENDING)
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
                'status' => GroupForwardDelivery::STATUS_PROCESSING,
                'claimed_at' => now('UTC'),
            ]);

            return $claimed->fresh();
        });

        if ($delivery === null) {
            $scheduleService->recalculateRunAndJobStatus($freshRun);

            return [false, 0];
        }

        $this->claimedDeliveryId = $delivery->id;

        // Re-check live group announce/membership status before calling WAHA
        $groupRow = WhatsappGroup::query()
            ->where('whatsapp_account_id', $account->id)
            ->where('group_jid', $delivery->group_jid)
            ->first();

        if ($groupRow !== null && (! $groupRow->is_member || $groupRow->is_announce)) {
            $delivery->update([
                'status' => GroupForwardDelivery::STATUS_SKIPPED,
                'skip_or_fail_reason' => ! $groupRow->is_member ? 'left_group' : 'group_admin_only',
            ]);

            return $this->nextStepOrFinalize($freshRun, $scheduleService, delaySec: 0);
        }

        $delivery->increment('attempt_count');

        try {
            $result = $groupGateway->forwardMessage(
                sessionName: $account->waha_session_name,
                chatId: $delivery->group_jid,
                messageId: $freshRun->job->source_provider_message_id,
            );
        } catch (WahaClientException $e) {
            // HTTP 403 / forbidden read-only group -> mark skipped, DO NOT trip circuit breaker!
            if ($e->statusCode === 403) {
                $delivery->update([
                    'status' => GroupForwardDelivery::STATUS_SKIPPED,
                    'skip_or_fail_reason' => 'group_admin_only',
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                ]);

                return $this->nextStepOrFinalize($freshRun, $scheduleService, delaySec: 2);
            }

            $delivery->update([
                'status' => GroupForwardDelivery::STATUS_FAILED,
                'skip_or_fail_reason' => 'waha_http_'.$e->statusCode,
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return $this->handleFailureAndScheduleNext($freshRun, $account, $scheduleService, $pacing);
        } catch (WahaAmbiguousTimeoutException $e) {
            $delivery->update([
                'status' => GroupForwardDelivery::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'ambiguous_timeout',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return $this->handleFailureAndScheduleNext($freshRun, $account, $scheduleService, $pacing);
        }

        $submittedNow = CarbonImmutable::now('UTC');
        $delivery->update([
            'status' => GroupForwardDelivery::STATUS_SUBMITTED,
            'provider_message_id' => $result->providerMessageId,
            'submitted_at' => $submittedNow,
            'skip_or_fail_reason' => null,
            'last_error' => null,
        ]);

        $plan = $pacing->computePostSendDelay(
            account: $account,
            newBatchSentCount: ((int) $freshRun->batch_sent_count) + 1,
            isMedia: (bool) $freshRun->job->source_has_media,
            nowUtc: $submittedNow,
        );
        $isLongDefer = $plan->delaySeconds > OutboundPacingService::INLINE_DELAY_THRESHOLD_SEC;

        $freshRun->update([
            'consecutive_failures' => 0,
            'batch_sent_count' => $plan->nextBatchSentCount,
            'next_dispatch_at' => $isLongDefer ? $plan->nextDispatchAtUtc : null,
            'pacing_status_note' => $plan->statusNote,
        ]);

        return $this->nextStepOrFinalize($freshRun, $scheduleService, $plan->delaySeconds);
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function handleFailureAndScheduleNext(
        GroupForwardRun $run,
        WhatsappAccount $account,
        GroupForwardScheduleService $scheduleService,
        OutboundPacingService $pacing,
    ): array {
        $nowUtc = CarbonImmutable::now('UTC');
        $newConsecutive = ((int) $run->consecutive_failures) + 1;
        $run->update(['consecutive_failures' => $newConsecutive]);

        [$processedSinceReset, $failedSinceReset] = $this->circuitBreakerCounts($run->fresh());
        $decision = $pacing->evaluateBeforeSend(
            account: $account,
            consecutiveFailures: $newConsecutive,
            totalProcessedSinceReset: $processedSinceReset,
            totalFailedSinceReset: $failedSinceReset,
            nowUtc: $nowUtc,
            enforceSendingWindow: false,
        );

        if ($decision->action === PacingPreCheckDecision::ACTION_PAUSE) {
            $this->autoPauseRun($run->fresh(), (string) $decision->reason, $decision->statusNote, $nowUtc);

            return [false, 0];
        }

        $plan = $pacing->computePostSendDelay($account, (int) $run->batch_sent_count, false, $nowUtc);
        $isLongDefer = $plan->delaySeconds > OutboundPacingService::INLINE_DELAY_THRESHOLD_SEC;

        $run->update([
            'next_dispatch_at' => $isLongDefer ? $plan->nextDispatchAtUtc : null,
            'pacing_status_note' => $plan->statusNote,
        ]);

        return $this->nextStepOrFinalize($run, $scheduleService, $plan->delaySeconds);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function circuitBreakerCounts(GroupForwardRun $run): array
    {
        $query = $run->deliveries()
            ->whereIn('status', [
                GroupForwardDelivery::STATUS_SUBMITTED,
                GroupForwardDelivery::STATUS_CONFIRMED,
                GroupForwardDelivery::STATUS_FAILED,
                GroupForwardDelivery::STATUS_NEEDS_REVIEW,
            ]);

        if ($run->circuit_breaker_reset_at !== null) {
            $query->where('updated_at', '>=', $run->circuit_breaker_reset_at);
        }

        $processed = (clone $query)->count();
        $failed = (clone $query)
            ->whereIn('status', [GroupForwardDelivery::STATUS_FAILED, GroupForwardDelivery::STATUS_NEEDS_REVIEW])
            ->count();

        return [$processed, $failed];
    }

    private function autoPauseRun(GroupForwardRun $run, string $reason, ?string $statusNote, CarbonImmutable $nowUtc): void
    {
        DB::transaction(function () use ($run, $reason, $statusNote, $nowUtc): void {
            $run->update([
                'status' => GroupForwardRun::STATUS_PAUSED,
                'paused_reason' => $reason,
                'pacing_status_note' => $statusNote,
                'next_dispatch_at' => null,
            ]);
            $run->deliveries()
                ->where('status', GroupForwardDelivery::STATUS_PENDING)
                ->update(['status' => GroupForwardDelivery::STATUS_PAUSED, 'updated_at' => $nowUtc]);
        });
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function nextStepOrFinalize(GroupForwardRun $run, GroupForwardScheduleService $scheduleService, int $delaySec): array
    {
        $fresh = $run->fresh();
        if ($fresh === null || $fresh->status !== GroupForwardRun::STATUS_RUNNING) {
            return [false, 0];
        }

        $hasMorePending = $fresh->deliveries()
            ->where('status', GroupForwardDelivery::STATUS_PENDING)
            ->exists();

        if (! $hasMorePending) {
            $fresh->update(['next_dispatch_at' => null, 'pacing_status_note' => null]);
            $scheduleService->recalculateRunAndJobStatus($fresh);

            return [false, 0];
        }

        return [true, $delaySec];
    }

    public function failed(Throwable $exception): void
    {
        if ($this->claimedDeliveryId === null) {
            return;
        }

        GroupForwardDelivery::query()
            ->whereKey($this->claimedDeliveryId)
            ->where('status', GroupForwardDelivery::STATUS_PROCESSING)
            ->update([
                'status' => GroupForwardDelivery::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'worker_exception_unknown_outcome',
                'last_error' => mb_substr($exception->getMessage(), 0, 500),
                'updated_at' => now('UTC'),
            ]);
    }
}

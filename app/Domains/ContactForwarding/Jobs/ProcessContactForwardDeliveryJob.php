<?php

namespace App\Domains\ContactForwarding\Jobs;

use App\Domains\ContactForwarding\Services\ContactForwardService;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\ContactConsent;
use App\Models\ContactForwardDelivery;
use App\Models\ContactForwardRun;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessContactForwardDeliveryJob implements ShouldQueue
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
        ContactForwardService $forwardService,
        ?OutboundPacingService $pacing = null,
    ): void {
        $pacing ??= app(OutboundPacingService::class);

        $run = ContactForwardRun::query()->with(['job', 'whatsappAccount'])->find($this->runId);
        if ($run === null || $run->status !== ContactForwardRun::STATUS_RUNNING) {
            return;
        }

        $account = $run->whatsappAccount;
        if ($account === null) {
            return;
        }

        if ($run->next_dispatch_at !== null && $run->next_dispatch_at->greaterThan(CarbonImmutable::now('UTC'))) {
            return;
        }

        $lock = Cache::lock("lock:broadcast_session:{$account->id}", 90);
        if (! $lock->get()) {
            return;
        }

        $shouldChainNext = false;
        $nextDelaySec = 0;

        try {
            [$shouldChainNext, $nextDelaySec] = $this->processOneDelivery($run, $groupGateway, $forwardService);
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
        ContactForwardRun $run,
        WahaGroupGatewayInterface $groupGateway,
        ContactForwardService $forwardService,
    ): array {
        $freshRun = $run->fresh(['job', 'whatsappAccount']);
        if ($freshRun === null || $freshRun->status !== ContactForwardRun::STATUS_RUNNING || $freshRun->job === null) {
            return [false, 0];
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $tz = $freshRun->whatsappAccount?->timezone ?: 'Asia/Jakarta';

        if ($freshRun->next_dispatch_at !== null && $freshRun->next_dispatch_at->greaterThan($nowUtc)) {
            return [false, 0];
        }

        if ($freshRun->expires_at->lessThanOrEqualTo($nowUtc)) {
            DB::transaction(function () use ($freshRun, $nowUtc, $forwardService): void {
                $locked = ContactForwardRun::query()->whereKey($freshRun->id)->lockForUpdate()->first();
                if ($locked !== null) {
                    $forwardService->expireLockedRun($locked, $nowUtc);
                }
            });

            return [false, 0];
        }

        $account = $freshRun->whatsappAccount;
        if ($account === null || ! $account->canSendOutbound()) {
            $this->autoPauseRun($freshRun, 'session_disconnected', 'Nomor WhatsApp terputus atau belum terverifikasi.', $nowUtc);

            return [false, 0];
        }

        // Circuit breaker check
        $threshold = max(2, (int) ($account->broadcast_circuit_breaker_threshold ?: 3));
        if ($freshRun->consecutive_failures >= $threshold) {
            $this->autoPauseRun(
                $freshRun,
                'circuit_breaker_consecutive_errors',
                "Otomatis dijeda: terjadi {$freshRun->consecutive_failures} error forward berturut-turut. Periksa kondisi nomor WhatsApp.",
                $nowUtc,
            );

            return [false, 0];
        }

        // Peek next pending delivery ordered by exact scheduled_at
        $nextPending = $freshRun->deliveries()
            ->where('status', ContactForwardDelivery::STATUS_PENDING)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->first();

        if ($nextPending === null) {
            $freshRun->update(['next_dispatch_at' => null, 'pacing_status_note' => null]);
            $forwardService->recalculateRunAndJobStatus($freshRun);

            return [false, 0];
        }

        // Respect exact planned second! If not due yet, defer cleanly to exact scheduled_at.
        if ($nextPending->scheduled_at->greaterThan($nowUtc)) {
            $waitSec = max(1, (int) $nowUtc->diffInSeconds($nextPending->scheduled_at));
            $nextWib = $nextPending->scheduled_at->setTimezone($tz)->format('H:i:s');
            $freshRun->update([
                'next_dispatch_at' => $nextPending->scheduled_at,
                'pacing_status_note' => "Menunggu jadwal acak berikutnya ({$nextPending->contact_name_snapshot}) pukul {$nextWib} WIB.",
            ]);

            return [true, $waitSec];
        }

        // Atomically claim the due pending delivery
        $claimed = DB::transaction(function () use ($freshRun, $nextPending, $nowUtc): ?ContactForwardDelivery {
            $lockedRun = ContactForwardRun::query()->whereKey($freshRun->id)->lockForUpdate()->first();
            if ($lockedRun === null || $lockedRun->status !== ContactForwardRun::STATUS_RUNNING) {
                return null;
            }

            $delivery = ContactForwardDelivery::query()
                ->whereKey($nextPending->id)
                ->where('status', ContactForwardDelivery::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if ($delivery === null) {
                return null;
            }

            $delivery->update([
                'status' => ContactForwardDelivery::STATUS_PROCESSING,
                'claimed_at' => $nowUtc,
                'attempt_count' => $delivery->attempt_count + 1,
            ]);

            return $delivery->fresh(['contact.consent']);
        });

        if ($claimed === null) {
            return $this->scheduleNextPending($freshRun, $forwardService, $nowUtc, $tz, enforceCatchUpDelay: false);
        }

        $this->claimedDeliveryId = $claimed->id;

        // Real-time Opt-Out safety guard right before sending (catches customer who replied STOP after scheduling!)
        if ($claimed->contact?->consent?->status === ContactConsent::STATUS_OPTED_OUT) {
            $claimed->update([
                'status' => ContactForwardDelivery::STATUS_SKIPPED,
                'skip_or_fail_reason' => 'opted_out',
                'last_error' => 'Kontak berstatus Opted-Out (STOP) — otomatis dilewati.',
            ]);

            return $this->scheduleNextPending($freshRun, $forwardService, CarbonImmutable::now('UTC'), $tz, enforceCatchUpDelay: false);
        }

        try {
            $result = $groupGateway->forwardMessage(
                sessionName: $account->waha_session_name,
                chatId: $claimed->chat_id,
                messageId: $freshRun->job->source_provider_message_id,
            );

            $sentUtc = CarbonImmutable::now('UTC');
            $claimed->update([
                'status' => ContactForwardDelivery::STATUS_SUBMITTED,
                'provider_message_id' => $result->providerMessageId,
                'submitted_at' => $sentUtc,
                'skip_or_fail_reason' => null,
                'last_error' => null,
            ]);

            $freshRun->update([
                'consecutive_failures' => 0,
            ]);
        } catch (WahaAmbiguousTimeoutException $e) {
            $claimed->update([
                'status' => ContactForwardDelivery::STATUS_NEEDS_REVIEW,
                'skip_or_fail_reason' => 'ambiguous_timeout',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);
            $freshRun->increment('consecutive_failures');
        } catch (WahaClientException $e) {
            $claimed->update([
                'status' => ContactForwardDelivery::STATUS_FAILED,
                'skip_or_fail_reason' => 'waha_client_error',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);
            $freshRun->increment('consecutive_failures');
        }

        $freshRun->refresh();
        if ($freshRun->consecutive_failures >= $threshold) {
            $this->autoPauseRun(
                $freshRun,
                'circuit_breaker_consecutive_errors',
                "Otomatis dijeda: terjadi {$freshRun->consecutive_failures} error forward berturut-turut.",
                CarbonImmutable::now('UTC'),
            );

            return [false, 0];
        }

        return $this->scheduleNextPending($freshRun, $forwardService, CarbonImmutable::now('UTC'), $tz);
    }

    /**
     * @return array{0: bool, 1: int}
     */
    private function scheduleNextPending(
        ContactForwardRun $run,
        ContactForwardService $forwardService,
        CarbonImmutable $nowUtc,
        string $tz,
        bool $enforceCatchUpDelay = true,
    ): array {
        $next = $run->deliveries()
            ->where('status', ContactForwardDelivery::STATUS_PENDING)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->first();

        if ($next === null) {
            $run->update(['next_dispatch_at' => null, 'pacing_status_note' => null]);
            $forwardService->recalculateRunAndJobStatus($run);

            return [false, 0];
        }

        if ($enforceCatchUpDelay) {
            $cfg = is_array($run->job?->schedule_config) ? $run->job->schedule_config : [];
            $minDelay = max(5, (int) ($cfg['delay_min_sec'] ?? 30));
            $maxDelay = max($minDelay, (int) ($cfg['delay_max_sec'] ?? 100));
            $minNextAt = $nowUtc->addSeconds($minDelay);

            if ($next->scheduled_at->greaterThanOrEqualTo($minNextAt)) {
                $targetAt = $next->scheduled_at;
                $waitSec = max(1, (int) $nowUtc->diffInSeconds($targetAt));
            } else {
                // Anti-burst catch-up protection: never fire overdue contacts back-to-back after reboot/downtime!
                $waitSec = random_int($minDelay, $maxDelay);
                $targetAt = $nowUtc->addSeconds($waitSec);
                $next->update(['scheduled_at' => $targetAt]);
            }

            $nextWib = $targetAt->setTimezone($tz)->format('H:i:s');
            $run->update([
                'next_dispatch_at' => $targetAt,
                'pacing_status_note' => "Berikutnya: {$next->contact_name_snapshot} pukul {$nextWib} WIB (jeda aman {$waitSec} dtk).",
            ]);

            return [true, $waitSec];
        }

        if ($next->scheduled_at->greaterThan($nowUtc)) {
            $waitSec = max(1, (int) $nowUtc->diffInSeconds($next->scheduled_at));
            $nextWib = $next->scheduled_at->setTimezone($tz)->format('H:i:s');
            $run->update([
                'next_dispatch_at' => $next->scheduled_at,
                'pacing_status_note' => "Berikutnya: {$next->contact_name_snapshot} pukul {$nextWib} WIB.",
            ]);

            return [true, $waitSec];
        }

        $run->update([
            'next_dispatch_at' => $nowUtc->addSeconds(2),
            'pacing_status_note' => "Melanjutkan ke {$next->contact_name_snapshot}...",
        ]);

        return [true, 2];
    }

    private function autoPauseRun(ContactForwardRun $run, string $reason, string $note, CarbonImmutable $nowUtc): void
    {
        DB::transaction(function () use ($run, $reason, $note, $nowUtc): void {
            $locked = ContactForwardRun::query()->whereKey($run->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== ContactForwardRun::STATUS_RUNNING) {
                return;
            }
            $locked->update([
                'status' => ContactForwardRun::STATUS_PAUSED,
                'paused_reason' => $reason,
                'pacing_status_note' => mb_substr($note, 0, 255),
                'next_dispatch_at' => null,
            ]);
            $locked->deliveries()
                ->where('status', ContactForwardDelivery::STATUS_PENDING)
                ->update(['status' => ContactForwardDelivery::STATUS_PAUSED, 'updated_at' => $nowUtc]);
        });
    }

    public function failed(Throwable $exception): void
    {
        if ($this->claimedDeliveryId !== null) {
            ContactForwardDelivery::query()
                ->whereKey($this->claimedDeliveryId)
                ->where('status', ContactForwardDelivery::STATUS_PROCESSING)
                ->update([
                    'status' => ContactForwardDelivery::STATUS_NEEDS_REVIEW,
                    'skip_or_fail_reason' => 'worker_exception',
                    'last_error' => mb_substr($exception->getMessage(), 0, 500),
                ]);
        }
    }
}

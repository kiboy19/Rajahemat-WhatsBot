<?php

namespace App\Domains\Outbound\Services;

use App\Domains\Outbound\Data\PacingPreCheckDecision;
use App\Domains\Outbound\Data\PostSendPacingPlan;
use App\Models\CampaignRecipient;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OutboundPacingService
{
    public const FAILURE_RATE_MIN_SAMPLE = 20;
    public const FAILURE_RATE_MAX_RATIO = 0.15;
    public const INLINE_DELAY_THRESHOLD_SEC = 90;

    public function evaluateBeforeSend(
        WhatsappAccount $account,
        int $consecutiveFailures,
        int $totalProcessedSinceReset,
        int $totalFailedSinceReset,
        ?CarbonImmutable $nowUtc = null,
        bool $enforceSendingWindow = true,
    ): PacingPreCheckDecision {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        $tz = $account->timezone ?: 'Asia/Jakarta';

        // 1. Circuit breaker checks (manual PAUSE)
        $threshold = max(2, (int) ($account->broadcast_circuit_breaker_threshold ?: 3));
        if ($consecutiveFailures >= $threshold) {
            return PacingPreCheckDecision::pause(
                reason: 'circuit_breaker_consecutive_errors',
                statusNote: "Otomatis dijeda: terjadi {$consecutiveFailures} error pengiriman berturut-turut. Periksa kondisi nomor WhatsApp sebelum melanjutkan.",
            );
        }

        if ($totalProcessedSinceReset >= self::FAILURE_RATE_MIN_SAMPLE && $totalProcessedSinceReset > 0) {
            $ratio = $totalFailedSinceReset / $totalProcessedSinceReset;
            if ($ratio > self::FAILURE_RATE_MAX_RATIO) {
                $pct = (int) round($ratio * 100);

                return PacingPreCheckDecision::pause(
                    reason: 'circuit_breaker_high_failure_rate',
                    statusNote: "Otomatis dijeda: tingkat kegagalan mencapai {$pct}% ({$totalFailedSinceReset}/{$totalProcessedSinceReset}).",
                );
            }
        }

        // 2. Quiet hours / broadcast window check in account timezone (WIB)
        // Skipped when enforceSendingWindow = false (e.g. Group Forwarding runs 24/7 per schedule)
        $windowStart = (string) ($account->broadcast_window_start ?: '08:00:00');
        $windowEnd = (string) ($account->broadcast_window_end ?: '20:30:00');

        if ($enforceSendingWindow && ! $this->isFullDayWindow($windowStart, $windowEnd)) {
            $localNow = $now->setTimezone($tz);
            [$startH, $startM, $startS] = $this->parseTimeParts($windowStart);
            [$endH, $endM, $endS] = $this->parseTimeParts($windowEnd);

            $todayStart = $localNow->setTime($startH, $startM, $startS);
            $todayEnd = ($endH === 24 && $endM === 0 && $endS === 0)
                ? $localNow->addDay()->startOfDay()
                : $localNow->setTime($endH, $endM, $endS);

            if ($localNow->lessThan($todayStart)) {
                $nextOpenUtc = $todayStart->setTimezone('UTC');
                $label = $todayStart->format('H:i');

                return PacingPreCheckDecision::defer(
                    reason: 'quiet_hours',
                    nextDispatchAtUtc: $nextOpenUtc,
                    statusNote: "Menunggu jam kirim wajar — mulai pukul {$label} WIB.",
                );
            }

            if ($localNow->greaterThanOrEqualTo($todayEnd)) {
                $tomorrowStart = $localNow->addDay()->setTime($startH, $startM, $startS);
                $nextOpenUtc = $tomorrowStart->setTimezone('UTC');
                $label = $tomorrowStart->format('H:i');

                return PacingPreCheckDecision::defer(
                    reason: 'quiet_hours',
                    nextDispatchAtUtc: $nextOpenUtc,
                    statusNote: "Di luar jam kirim — lanjut otomatis besok pukul {$label} WIB.",
                );
            }
        }

        // 3. Combined hourly quota check (rolling 60-minute window; no daily quota cap)
        $hourlyLimit = max(1, (int) ($account->broadcast_hourly_limit ?: 30));
        $hourAgoUtc = $now->subHour();
        [$sentLastHour, $oldestInHourUtc] = $this->countAndOldestSentSince($account->id, $hourAgoUtc);

        if ($sentLastHour >= $hourlyLimit) {
            $unlockUtc = ($oldestInHourUtc ?? $now)->addHour()->addSeconds(10);
            if (! $unlockUtc->greaterThan($now)) {
                $unlockUtc = $now->addSeconds(30);
            }
            $unlockWib = $unlockUtc->setTimezone($tz)->format('H:i');

            return PacingPreCheckDecision::defer(
                reason: 'hourly_quota_reached',
                nextDispatchAtUtc: $unlockUtc,
                statusNote: "Kuota per jam tercapai ({$sentLastHour}/{$hourlyLimit}) — lanjut otomatis pukul {$unlockWib} WIB.",
            );
        }

        return PacingPreCheckDecision::allow();
    }

    public function computePostSendDelay(
        WhatsappAccount $account,
        int $newBatchSentCount,
        bool $isMedia = false,
        ?CarbonImmutable $nowUtc = null,
    ): PostSendPacingPlan {
        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        $tz = $account->timezone ?: 'Asia/Jakarta';
        $batchSize = max(1, (int) ($account->broadcast_batch_size ?: 15));

        if ($newBatchSentCount >= $batchSize) {
            $coolMin = max(1, (int) ($account->broadcast_batch_cooldown_min_sec ?: 600));
            $coolMax = max($coolMin, (int) ($account->broadcast_batch_cooldown_max_sec ?: 900));
            $delaySec = random_int($coolMin, $coolMax);
            $nextAt = $now->addSeconds($delaySec);
            $nextWib = $nextAt->setTimezone($tz)->format('H:i');

            return new PostSendPacingPlan(
                delaySeconds: $delaySec,
                nextDispatchAtUtc: $nextAt,
                nextBatchSentCount: 0,
                isBatchCooldown: true,
                statusNote: "Istirahat batch ({$batchSize} pesan) — lanjut otomatis pukul {$nextWib} WIB.",
            );
        }

        $min = max(1, (int) ($account->broadcast_delay_min_sec ?: 30));
        $max = max($min, (int) ($account->broadcast_delay_max_sec ?: 60));

        // Triangular jitter (average of two uniform samples -> organic bell-like spread)
        $delaySec = intdiv(random_int($min, $max) + random_int($min, $max), 2);
        if ($isMedia) {
            $delaySec += random_int(5, 10);
        }

        return new PostSendPacingPlan(
            delaySeconds: $delaySec,
            nextDispatchAtUtc: $now->addSeconds($delaySec),
            nextBatchSentCount: $newBatchSentCount,
            isBatchCooldown: false,
            statusNote: null,
        );
    }

    public function countSentSince(int $accountId, CarbonImmutable $sinceUtc): int
    {
        [$count] = $this->countAndOldestSentSince($accountId, $sinceUtc);

        return $count;
    }

    /**
     * @return array{0: int, 1: ?CarbonImmutable}
     */
    public function countAndOldestSentSince(int $accountId, CarbonImmutable $sinceUtc): array
    {
        $campaignStats = CampaignRecipient::query()
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '>=', $sinceUtc)
            ->whereHas('campaign', static fn ($q) => $q->where('whatsapp_account_id', $accountId))
            ->selectRaw('COUNT(*) as cnt, MIN(submitted_at) as oldest')
            ->first();

        $total = (int) ($campaignStats?->cnt ?? 0);
        $oldest = $campaignStats?->oldest !== null
            ? CarbonImmutable::parse((string) $campaignStats->oldest, 'UTC')
            : null;

        // Also include Tahap 2 group_forward_deliveries automatically once table exists
        if (Schema::hasTable('group_forward_deliveries')) {
            $groupStats = DB::table('group_forward_deliveries')
                ->where('whatsapp_account_id', $accountId)
                ->whereNotNull('submitted_at')
                ->where('submitted_at', '>=', $sinceUtc)
                ->selectRaw('COUNT(*) as cnt, MIN(submitted_at) as oldest')
                ->first();

            $total += (int) ($groupStats?->cnt ?? 0);
            if ($groupStats?->oldest !== null) {
                $groupOldest = CarbonImmutable::parse((string) $groupStats->oldest, 'UTC');
                if ($oldest === null || $groupOldest->lessThan($oldest)) {
                    $oldest = $groupOldest;
                }
            }
        }

        if (Schema::hasTable('contact_forward_deliveries')) {
            $contactStats = DB::table('contact_forward_deliveries')
                ->where('whatsapp_account_id', $accountId)
                ->whereNotNull('submitted_at')
                ->where('submitted_at', '>=', $sinceUtc)
                ->selectRaw('COUNT(*) as cnt, MIN(submitted_at) as oldest')
                ->first();

            $total += (int) ($contactStats?->cnt ?? 0);
            if ($contactStats?->oldest !== null) {
                $contactOldest = CarbonImmutable::parse((string) $contactStats->oldest, 'UTC');
                if ($oldest === null || $contactOldest->lessThan($oldest)) {
                    $oldest = $contactOldest;
                }
            }
        }

        return [$total, $oldest];
    }

    public function hasActiveRunningJobOnAccount(
        int $accountId,
        ?int $ignoreCampaignId = null,
        ?int $ignoreGroupRunId = null,
        ?int $ignoreGroupJoinBatchId = null,
        ?int $ignoreContactRunId = null,
    ): bool {
        $hasCampaign = DB::table('campaigns')
            ->where('whatsapp_account_id', $accountId)
            ->where('status', 'running')
            ->when($ignoreCampaignId !== null, static fn ($q) => $q->where('id', '!=', $ignoreCampaignId))
            ->exists();

        if ($hasCampaign) {
            return true;
        }

        if (Schema::hasTable('group_forward_runs')) {
            $hasGroupRun = DB::table('group_forward_runs')
                ->where('whatsapp_account_id', $accountId)
                ->where('status', 'running')
                ->when($ignoreGroupRunId !== null, static fn ($q) => $q->where('id', '!=', $ignoreGroupRunId))
                ->exists();

            if ($hasGroupRun) {
                return true;
            }
        }

        if (Schema::hasTable('contact_forward_runs')) {
            $hasContactRun = DB::table('contact_forward_runs')
                ->where('whatsapp_account_id', $accountId)
                ->where('status', 'running')
                ->when($ignoreContactRunId !== null, static fn ($q) => $q->where('id', '!=', $ignoreContactRunId))
                ->exists();

            if ($hasContactRun) {
                return true;
            }
        }

        if (Schema::hasTable('group_join_batches')) {
            return DB::table('group_join_batches')
                ->where('whatsapp_account_id', $accountId)
                ->where('status', 'running')
                ->when($ignoreGroupJoinBatchId !== null, static fn ($q) => $q->where('id', '!=', $ignoreGroupJoinBatchId))
                ->exists();
        }

        return false;
    }

    private function isFullDayWindow(string $start, string $end): bool
    {
        return in_array($start, ['00:00', '00:00:00'], true)
            && in_array($end, ['24:00', '24:00:00'], true);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function parseTimeParts(string $time): array
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', trim($time), $m) === 1) {
            return [(int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : 0];
        }

        return [8, 0, 0];
    }
}

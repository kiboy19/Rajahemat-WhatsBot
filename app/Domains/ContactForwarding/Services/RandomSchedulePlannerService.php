<?php

namespace App\Domains\ContactForwarding\Services;

use App\Models\CampaignRecipient;
use App\Models\ContactForwardDelivery;
use App\Models\GroupForwardRun;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RandomSchedulePlannerService
{
    public const MODE_SINGLE_RANDOM = 'single_random';
    public const MODE_MULTI_SESSION_RANDOM = 'multi_session_random';

    public const MAX_SESSIONS = 30;
    public const MAX_TOTAL_DELIVERIES = 5000;
    public const RECOMMENDED_DAILY_SOFT_LIMIT = 100;

    /**
     * Generate an exact-second randomized delivery schedule across 1 or N sessions.
     *
     * @param  list<array{id: int|string, chat_id: string, name: string, phone?: ?string}>  $targets
     * @param  array<string, mixed>  $config
     * @return array{
     *     mode: string,
     *     timezone: string,
     *     sessions: list<array{
     *         session_number: int,
     *         scheduled_at_utc: string,
     *         start_wib_label: string,
     *         items: list<array{
     *             id: int|string,
     *             chat_id: string,
     *             name: string,
     *             phone: ?string,
     *             scheduled_at_utc: string,
     *             time_wib_hms: string,
     *             date_wib: string,
     *             delay_from_prev_sec: int
     *         }>
     *     }>,
     *     summary: array{
     *         sessions_count: int,
     *         total_deliveries: int,
     *         unique_targets: int,
     *         first_at_wib: ?string,
     *         last_at_wib: ?string,
     *         delay_min_sec: int,
     *         delay_max_sec: int
     *     },
     *     warnings: list<string>
     * }
     */
    public function plan(
        WhatsappAccount $account,
        array $targets,
        array $config,
        ?CarbonImmutable $nowUtc = null,
    ): array {
        if ($targets === []) {
            throw ValidationException::withMessages([
                'target_contact_ids' => 'Pilih minimal 1 target aktif untuk membuat preview jadwal acak.',
            ]);
        }

        $now = $nowUtc ?? CarbonImmutable::now('UTC');
        $tz = $account->timezone ?: 'Asia/Jakarta';
        $mode = (string) ($config['schedule_mode'] ?? self::MODE_SINGLE_RANDOM);

        if (! in_array($mode, [self::MODE_SINGLE_RANDOM, self::MODE_MULTI_SESSION_RANDOM], true)) {
            throw ValidationException::withMessages(['schedule_mode' => 'Mode penjadwalan acak tidak valid.']);
        }

        $delayMin = max(5, min(600, (int) ($config['delay_min_sec'] ?? 30)));
        $delayMax = max($delayMin, min(900, (int) ($config['delay_max_sec'] ?? 100)));
        $shuffle = filter_var($config['shuffle'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $batchRestEnabled = filter_var($config['batch_rest_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $batchRestEvery = max(5, min(100, (int) ($config['batch_rest_every'] ?? 15)));
        $batchRestMinSec = max(30, min(1800, (int) ($config['batch_rest_min_sec'] ?? 180)));
        $batchRestMaxSec = max($batchRestMinSec, min(3600, (int) ($config['batch_rest_max_sec'] ?? 300)));

        $startRaw = trim((string) ($config['start_at_wib'] ?? ''));
        if ($startRaw === '') {
            $baseStartUtc = $now->addMinute();
        } else {
            try {
                $baseStartUtc = CarbonImmutable::parse(str_replace('T', ' ', $startRaw), $tz)->setTimezone('UTC');
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'start_at_wib' => 'Format waktu mulai (WIB) tidak valid.',
                ]);
            }

            // Allow slight past tolerance (up to 2 min) and snap to now+10s if user left default form open
            if ($baseStartUtc->lessThan($now->subMinutes(2))) {
                throw ValidationException::withMessages([
                    'start_at_wib' => 'Waktu mulai kirim (WIB) harus berada di waktu sekarang atau masa depan.',
                ]);
            }
            if ($baseStartUtc->lessThan($now)) {
                $baseStartUtc = $now->addSeconds(15);
            }
        }

        $sessionCount = $mode === self::MODE_MULTI_SESSION_RANDOM
            ? max(2, min(self::MAX_SESSIONS, (int) ($config['session_count'] ?? 3)))
            : 1;
        $sessionGapMinH = max(1, min(48, (int) ($config['session_gap_min_hours'] ?? 2)));
        $sessionGapMaxH = max($sessionGapMinH, min(72, (int) ($config['session_gap_max_hours'] ?? 4)));
        $maxPerSession = isset($config['max_per_session']) && is_numeric($config['max_per_session']) && (int) $config['max_per_session'] > 0
            ? min(count($targets), (int) $config['max_per_session'])
            : 0;

        $sessions = [];
        $sessionCursorUtc = $baseStartUtc;
        $totalDeliveries = 0;
        $firstUtc = null;
        $lastUtc = null;
        $plannedPerDateWib = [];
        $rotationPool = array_values($targets);
        $rotationOffset = 0;

        for ($s = 1; $s <= $sessionCount; $s++) {
            if ($maxPerSession > 0 && $maxPerSession < count($targets)) {
                // Rotate across sessions so contacts are fairly distributed before repeating
                $pool = [];
                for ($i = 0; $i < $maxPerSession; $i++) {
                    $pool[] = $rotationPool[($rotationOffset + $i) % count($rotationPool)];
                }
                $rotationOffset = ($rotationOffset + $maxPerSession) % count($rotationPool);
            } else {
                $pool = $targets;
            }

            if ($shuffle && count($pool) > 1) {
                shuffle($pool);
            }

            $itemCursorUtc = $sessionCursorUtc->addSeconds(random_int(3, 18));
            $items = [];

            foreach ($pool as $idx => $target) {
                $delayFromPrev = 0;
                if ($idx > 0) {
                    $delayFromPrev = random_int($delayMin, $delayMax);
                    if ($batchRestEnabled && $idx % $batchRestEvery === 0) {
                        $delayFromPrev += random_int($batchRestMinSec, $batchRestMaxSec);
                    }
                    $itemCursorUtc = $itemCursorUtc->addSeconds($delayFromPrev);
                }

                $localTime = $itemCursorUtc->setTimezone($tz);
                $dateKey = $localTime->format('Y-m-d');
                $plannedPerDateWib[$dateKey] = ($plannedPerDateWib[$dateKey] ?? 0) + 1;

                if ($firstUtc === null) {
                    $firstUtc = $itemCursorUtc;
                }
                $lastUtc = $itemCursorUtc;
                $totalDeliveries++;

                if ($totalDeliveries > self::MAX_TOTAL_DELIVERIES) {
                    throw ValidationException::withMessages([
                        'session_count' => 'Total pengiriman melebihi batas aman '.self::MAX_TOTAL_DELIVERIES.' per tugas. Kurangi jumlah sesi atau target.',
                    ]);
                }

                $items[] = [
                    'id' => $target['id'],
                    'chat_id' => $target['chat_id'],
                    'name' => $target['name'],
                    'phone' => $target['phone'] ?? null,
                    'scheduled_at_utc' => $itemCursorUtc->toIso8601String(),
                    'time_wib_hms' => $localTime->format('H:i:s'),
                    'date_wib' => $localTime->format('d M Y'),
                    'delay_from_prev_sec' => $delayFromPrev,
                ];
            }

            $sessionStartUtc = $items !== []
                ? CarbonImmutable::parse($items[0]['scheduled_at_utc'], 'UTC')
                : $sessionCursorUtc;

            $sessions[] = [
                'session_number' => $s,
                'scheduled_at_utc' => $sessionStartUtc->toIso8601String(),
                'start_wib_label' => $sessionStartUtc->setTimezone($tz)->format('d M Y, H:i:s').' WIB',
                'items' => $items,
            ];

            if ($s < $sessionCount) {
                // Randomize session gap in minutes so sessions never land on robotic round hours
                $gapMinutes = random_int($sessionGapMinH * 60, $sessionGapMaxH * 60);
                // Ensure next session starts strictly after the previous session finishes (+ at least 5 min)
                $afterLastFinish = $itemCursorUtc->addMinutes(5);
                $candidateNext = $sessionCursorUtc->addMinutes($gapMinutes);
                $sessionCursorUtc = $candidateNext->greaterThan($afterLastFinish) ? $candidateNext : $afterLastFinish;
            }
        }

        $warnings = $this->buildSoftWarnings(
            account: $account,
            tz: $tz,
            mode: $mode,
            delayMin: $delayMin,
            sessionGapMinH: $sessionGapMinH,
            plannedPerDateWib: $plannedPerDateWib,
        );

        return [
            'mode' => $mode,
            'timezone' => $tz,
            'sessions' => $sessions,
            'summary' => [
                'sessions_count' => count($sessions),
                'total_deliveries' => $totalDeliveries,
                'unique_targets' => count($targets),
                'first_at_wib' => $firstUtc?->setTimezone($tz)->format('d M Y, H:i:s').($firstUtc ? ' WIB' : ''),
                'last_at_wib' => $lastUtc?->setTimezone($tz)->format('d M Y, H:i:s').($lastUtc ? ' WIB' : ''),
                'delay_min_sec' => $delayMin,
                'delay_max_sec' => $delayMax,
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * Soft anti-spam warnings (never blocks the user; purely transparent safety guidance).
     *
     * @param  array<string, int>  $plannedPerDateWib
     * @return list<string>
     */
    private function buildSoftWarnings(
        WhatsappAccount $account,
        string $tz,
        string $mode,
        int $delayMin,
        int $sessionGapMinH,
        array $plannedPerDateWib,
    ): array {
        $warnings = [];

        if ($delayMin < 20) {
            $warnings[] = "Jeda antar-kontak minimal {$delayMin} detik cukup cepat untuk chat pribadi (disarankan minimal 30 detik agar lebih natural).";
        }

        if ($mode === self::MODE_MULTI_SESSION_RANDOM && $sessionGapMinH < 2) {
            $warnings[] = "Jarak antar-sesi minimal {$sessionGapMinH} jam cukup rapat (disarankan 2–4 jam agar aman dari deteksi anti-spam).";
        }

        foreach ($plannedPerDateWib as $dateYmd => $plannedCount) {
            $dayStartUtc = CarbonImmutable::createFromFormat('!Y-m-d', $dateYmd, $tz)->setTimezone('UTC');
            $dayEndUtc = $dayStartUtc->addDay();
            $existingCount = $this->countExistingScheduledOrSentForDay($account->id, $dayStartUtc, $dayEndUtc);
            $combined = $existingCount + $plannedCount;

            if ($combined > self::RECOMMENDED_DAILY_SOFT_LIMIT) {
                $dateLabel = CarbonImmutable::createFromFormat('!Y-m-d', $dateYmd, $tz)->format('d M Y');
                $extraNote = $existingCount > 0 ? " (termasuk {$existingCount} pengiriman aktif/terjadwal sebelumnya)" : '';
                $warnings[] = "Akun {$account->label} terjadwal {$combined} pengiriman pada {$dateLabel} WIB{$extraNote}. Disarankan maks. ".self::RECOMMENDED_DAILY_SOFT_LIMIT.'/hari/akun.';
            }
        }

        return $warnings;
    }

    private function countExistingScheduledOrSentForDay(int $accountId, CarbonImmutable $dayStartUtc, CarbonImmutable $dayEndUtc): int
    {
        $count = 0;

        if (Schema::hasTable('contact_forward_deliveries')) {
            $count += ContactForwardDelivery::query()
                ->where('whatsapp_account_id', $accountId)
                ->whereIn('status', [
                    ContactForwardDelivery::STATUS_PENDING,
                    ContactForwardDelivery::STATUS_PROCESSING,
                    ContactForwardDelivery::STATUS_SUBMITTED,
                    ContactForwardDelivery::STATUS_CONFIRMED,
                ])
                ->where('scheduled_at', '>=', $dayStartUtc)
                ->where('scheduled_at', '<', $dayEndUtc)
                ->count();
        }

        if (Schema::hasTable('group_forward_runs')) {
            $count += (int) GroupForwardRun::query()
                ->where('whatsapp_account_id', $accountId)
                ->whereIn('status', [
                    GroupForwardRun::STATUS_SCHEDULED,
                    GroupForwardRun::STATUS_QUEUED,
                    GroupForwardRun::STATUS_RUNNING,
                    GroupForwardRun::STATUS_COMPLETED,
                ])
                ->where(static function ($q) use ($dayStartUtc, $dayEndUtc): void {
                    $q->whereBetween('scheduled_at', [$dayStartUtc, $dayEndUtc])
                        ->orWhere(static function ($sq) use ($dayStartUtc, $dayEndUtc): void {
                            $sq->whereNull('scheduled_at')->whereBetween('created_at', [$dayStartUtc, $dayEndUtc]);
                        });
                })
                ->sum('total_groups');
        }

        if (Schema::hasTable('campaign_recipients')) {
            $count += CampaignRecipient::query()
                ->whereNotNull('submitted_at')
                ->where('submitted_at', '>=', $dayStartUtc)
                ->where('submitted_at', '<', $dayEndUtc)
                ->whereHas('campaign', static fn ($q) => $q->where('whatsapp_account_id', $accountId))
                ->count();
        }

        return $count;
    }
}

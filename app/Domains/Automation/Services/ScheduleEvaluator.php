<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Data\ScheduleDecision;
use Carbon\CarbonImmutable;

class ScheduleEvaluator
{
    public function evaluate(array $snapshotPayload, CarbonImmutable $nowUtc, ?string $timezone = null): ScheduleDecision
    {
        $tz = $timezone ?: (string) ($snapshotPayload['timezone'] ?? 'Asia/Jakarta');
        $nowLocal = $nowUtc->setTimezone($tz);
        $todayDate = $nowLocal->format('Y-m-d');

        // 1. Holidays always override weekly business hours
        $holidays = is_array($snapshotPayload['holidays'] ?? null) ? $snapshotPayload['holidays'] : [];
        foreach ($holidays as $holiday) {
            if (($holiday['holiday_date'] ?? null) === $todayDate) {
                $parts = [trim((string) ($holiday['custom_message'] ?? 'Kami sedang libur hari ini.'))];
                if (! empty($holiday['reopen_date'])) {
                    $parts[] = "Buka kembali: {$holiday['reopen_date']}.";
                }
                if (! empty($holiday['reopen_note'])) {
                    $parts[] = trim((string) $holiday['reopen_note']);
                }

                return new ScheduleDecision(
                    isOpen: false,
                    reason: 'holiday',
                    windowKey: "holiday:{$todayDate}",
                    replyText: implode("\n", array_filter($parts)),
                );
            }
        }

        // 2. Weekly business hours (start inclusive, end exclusive)
        $shifts = is_array($snapshotPayload['business_hours'] ?? null) ? $snapshotPayload['business_hours'] : [];
        $currentDay = (int) $nowLocal->dayOfWeek; // 0 = Sunday .. 6 = Saturday
        $currentSec = ($nowLocal->hour * 3600) + ($nowLocal->minute * 60) + $nowLocal->second;

        foreach ($shifts as $shift) {
            if ((int) ($shift['day_of_week'] ?? -1) !== $currentDay) {
                continue;
            }

            $startSec = $this->parseTimeSeconds((string) ($shift['start_time'] ?? ''));
            $endSec = $this->parseTimeSeconds((string) ($shift['end_time'] ?? ''));

            if ($startSec !== null && $endSec !== null && $currentSec >= $startSec && $currentSec < $endSec) {
                return new ScheduleDecision(isOpen: true, reason: 'open');
            }
        }

        // 3. Closed: anchor window_key to the end timestamp of the most recent open shift (up to 7 days lookback)
        $closedAnchor = $this->findMostRecentShiftEnd($shifts, $nowLocal);
        $windowKey = $closedAnchor !== null
            ? 'closed:'.$closedAnchor->format('Y-m-d\TH:iP')
            : "closed:{$todayDate}";

        $closedMessage = (string) ($snapshotPayload['templates']['closed_message']
            ?? 'Halo, saat ini kami sedang di luar jam operasional. Pesan Anda tetap kami terima.');

        return new ScheduleDecision(
            isOpen: false,
            reason: 'closed',
            windowKey: $windowKey,
            replyText: $closedMessage,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $shifts
     */
    private function findMostRecentShiftEnd(array $shifts, CarbonImmutable $nowLocal): ?CarbonImmutable
    {
        $latestEnd = null;

        for ($offsetDays = 0; $offsetDays <= 7; $offsetDays++) {
            $dayStart = $nowLocal->subDays($offsetDays)->startOfDay();
            $dow = (int) $dayStart->dayOfWeek;

            foreach ($shifts as $shift) {
                if ((int) ($shift['day_of_week'] ?? -1) !== $dow) {
                    continue;
                }

                $endSec = $this->parseTimeSeconds((string) ($shift['end_time'] ?? ''));
                if ($endSec === null) {
                    continue;
                }

                $endTime = $dayStart->addSeconds($endSec);
                if ($endTime->lessThanOrEqualTo($nowLocal)) {
                    if ($latestEnd === null || $endTime->greaterThan($latestEnd)) {
                        $latestEnd = $endTime;
                    }
                }
            }

            if ($latestEnd !== null) {
                break;
            }
        }

        return $latestEnd;
    }

    private function parseTimeSeconds(string $time): ?int
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', trim($time), $m) !== 1) {
            return null;
        }

        $h = (int) $m[1];
        $min = (int) $m[2];
        $sec = isset($m[3]) ? (int) $m[3] : 0;

        if ($h === 24 && $min === 0 && $sec === 0) {
            return 86400;
        }

        if ($h > 23 || $min > 59 || $sec > 59) {
            return null;
        }

        return ($h * 3600) + ($min * 60) + $sec;
    }
}

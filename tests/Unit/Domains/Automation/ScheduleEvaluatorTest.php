<?php

namespace Tests\Unit\Domains\Automation;

use App\Domains\Automation\Services\ScheduleEvaluator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ScheduleEvaluatorTest extends TestCase
{
    public function test_enforces_inclusive_start_and_exclusive_end_boundaries_in_wib(): void
    {
        $evaluator = new ScheduleEvaluator;
        $snapshot = [
            'timezone' => 'Asia/Jakarta',
            'templates' => ['closed_message' => 'Kami sedang tutup.'],
            'holidays' => [],
            'business_hours' => [
                ['day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00'], // Senin
            ],
        ];

        // Monday 2026-12-07 WIB boundaries
        $beforeOpen = CarbonImmutable::parse('2026-12-07 08:59:59', 'Asia/Jakarta')->utc();
        $exactOpen = CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta')->utc();
        $beforeClose = CarbonImmutable::parse('2026-12-07 16:59:59', 'Asia/Jakarta')->utc();
        $exactClose = CarbonImmutable::parse('2026-12-07 17:00:00', 'Asia/Jakarta')->utc();

        $this->assertFalse($evaluator->evaluate($snapshot, $beforeOpen)->isOpen);
        $this->assertTrue($evaluator->evaluate($snapshot, $exactOpen)->isOpen);
        $this->assertTrue($evaluator->evaluate($snapshot, $beforeClose)->isOpen);
        $this->assertFalse($evaluator->evaluate($snapshot, $exactClose)->isOpen);
        $this->assertSame('closed', $evaluator->evaluate($snapshot, $exactClose)->reason);
    }

    public function test_holiday_overrides_weekly_business_hours_and_includes_reopen_info(): void
    {
        $evaluator = new ScheduleEvaluator;
        $snapshot = [
            'timezone' => 'Asia/Jakarta',
            'templates' => ['closed_message' => 'Kami sedang tutup.'],
            'business_hours' => [
                ['day_of_week' => 5, 'start_time' => '09:00:00', 'end_time' => '17:00:00'], // Jumat
            ],
            'holidays' => [
                [
                    'holiday_date' => '2026-12-25',
                    'name' => 'Libur Natal',
                    'custom_message' => 'Selamat Natal, toko tutup hari ini.',
                    'reopen_date' => '2026-12-26',
                    'reopen_note' => 'Buka kembali pukul 09.00 WIB.',
                ],
            ],
        ];

        // Friday 2026-12-25 10:00 WIB (normally open, overridden by holiday)
        $nowUtc = CarbonImmutable::parse('2026-12-25 10:00:00', 'Asia/Jakarta')->utc();
        $decision = $evaluator->evaluate($snapshot, $nowUtc);

        $this->assertFalse($decision->isOpen);
        $this->assertSame('holiday', $decision->reason);
        $this->assertSame('holiday:2026-12-25', $decision->windowKey);
        $this->assertStringContainsString('Selamat Natal', (string) $decision->replyText);
        $this->assertStringContainsString('2026-12-26', (string) $decision->replyText);
    }

    public function test_multi_day_weekend_closure_produces_identical_window_key_anchored_to_last_open_shift_end(): void
    {
        $evaluator = new ScheduleEvaluator;
        $snapshot = [
            'timezone' => 'Asia/Jakarta',
            'templates' => ['closed_message' => 'Kami sedang tutup.'],
            'holidays' => [],
            'business_hours' => [
                ['day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00'],
                ['day_of_week' => 2, 'start_time' => '09:00:00', 'end_time' => '17:00:00'],
                ['day_of_week' => 3, 'start_time' => '09:00:00', 'end_time' => '17:00:00'],
                ['day_of_week' => 4, 'start_time' => '09:00:00', 'end_time' => '17:00:00'],
                ['day_of_week' => 5, 'start_time' => '09:00:00', 'end_time' => '17:00:00'],
            ],
        ];

        // Friday 2026-12-04 17:00 WIB -> Monday 2026-12-07 09:00 WIB
        $friNight = CarbonImmutable::parse('2026-12-04 18:00:00', 'Asia/Jakarta')->utc();
        $satMorning = CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Jakarta')->utc();
        $sunNight = CarbonImmutable::parse('2026-12-06 23:30:00', 'Asia/Jakarta')->utc();
        $monEarly = CarbonImmutable::parse('2026-12-07 08:30:00', 'Asia/Jakarta')->utc();

        $expectedKey = 'closed:2026-12-04T17:00+07:00';
        $this->assertSame($expectedKey, $evaluator->evaluate($snapshot, $friNight)->windowKey);
        $this->assertSame($expectedKey, $evaluator->evaluate($snapshot, $satMorning)->windowKey);
        $this->assertSame($expectedKey, $evaluator->evaluate($snapshot, $sunNight)->windowKey);
        $this->assertSame($expectedKey, $evaluator->evaluate($snapshot, $monEarly)->windowKey);
    }

    public function test_supports_multi_range_shifts_and_midnight_split_shifts(): void
    {
        $evaluator = new ScheduleEvaluator;
        $snapshot = [
            'timezone' => 'Asia/Jakarta',
            'templates' => ['closed_message' => 'Tutup'],
            'holidays' => [],
            'business_hours' => [
                ['day_of_week' => 1, 'start_time' => '08:00:00', 'end_time' => '12:00:00'],
                ['day_of_week' => 1, 'start_time' => '22:00:00', 'end_time' => '24:00:00'],
                ['day_of_week' => 2, 'start_time' => '00:00:00', 'end_time' => '06:00:00'],
            ],
        ];

        // Monday 2026-12-07 & Tuesday 2026-12-08
        $this->assertTrue($evaluator->evaluate($snapshot, CarbonImmutable::parse('2026-12-07 23:30:00', 'Asia/Jakarta')->utc())->isOpen);
        $this->assertTrue($evaluator->evaluate($snapshot, CarbonImmutable::parse('2026-12-08 00:00:00', 'Asia/Jakarta')->utc())->isOpen);
        $this->assertFalse($evaluator->evaluate($snapshot, CarbonImmutable::parse('2026-12-08 06:00:00', 'Asia/Jakarta')->utc())->isOpen);
    }
}

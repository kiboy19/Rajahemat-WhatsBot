<?php

namespace Tests\Unit\Domains\Outbound;

use App\Domains\Outbound\Data\PacingPreCheckDecision;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutboundPacingServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): WhatsappAccount
    {
        return WhatsappAccount::create(array_merge([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'timezone' => 'Asia/Jakarta',
            'broadcast_delay_min_sec' => 30,
            'broadcast_delay_max_sec' => 60,
            'broadcast_batch_size' => 15,
            'broadcast_batch_cooldown_min_sec' => 600,
            'broadcast_batch_cooldown_max_sec' => 900,
            'broadcast_hourly_limit' => 30,
            'broadcast_daily_limit' => 100,
            'broadcast_window_start' => '08:00:00',
            'broadcast_window_end' => '20:30:00',
            'broadcast_circuit_breaker_threshold' => 3,
        ], $overrides));
    }

    public function test_circuit_breaker_pauses_on_consecutive_failures_or_high_failure_rate(): void
    {
        $account = $this->makeAccount(['broadcast_circuit_breaker_threshold' => 3]);
        $service = app(OutboundPacingService::class);
        $nowUtc = CarbonImmutable::parse('2026-12-05 03:00:00', 'UTC'); // 10:00 WIB

        $d1 = $service->evaluateBeforeSend($account, consecutiveFailures: 3, totalProcessedSinceReset: 3, totalFailedSinceReset: 3, nowUtc: $nowUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_PAUSE, $d1->action);
        $this->assertSame('circuit_breaker_consecutive_errors', $d1->reason);

        // Under 20 processed -> high failure rate does not trigger yet
        $d2 = $service->evaluateBeforeSend($account, consecutiveFailures: 1, totalProcessedSinceReset: 10, totalFailedSinceReset: 5, nowUtc: $nowUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_ALLOW, $d2->action);

        // >= 20 processed and > 15% failed (4/20 = 20%) -> pause
        $d3 = $service->evaluateBeforeSend($account, consecutiveFailures: 1, totalProcessedSinceReset: 20, totalFailedSinceReset: 4, nowUtc: $nowUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_PAUSE, $d3->action);
        $this->assertSame('circuit_breaker_high_failure_rate', $d3->reason);
    }

    public function test_quiet_hours_defers_to_next_wib_window_start(): void
    {
        $account = $this->makeAccount([
            'broadcast_window_start' => '08:00:00',
            'broadcast_window_end' => '20:30:00',
        ]);
        $service = app(OutboundPacingService::class);

        // 21:00 WIB (14:00 UTC) -> defer to tomorrow 08:00 WIB (01:00 UTC next day)
        $lateNightUtc = CarbonImmutable::parse('2026-12-05 14:00:00', 'UTC');
        $d1 = $service->evaluateBeforeSend($account, 0, 0, 0, $lateNightUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_DEFER, $d1->action);
        $this->assertSame('2026-12-06T01:00:00+00:00', $d1->nextDispatchAtUtc?->toIso8601String());

        // 06:30 WIB (23:30 UTC previous day) -> defer to SAME day 08:00 WIB (01:00 UTC)
        $earlyMorningUtc = CarbonImmutable::parse('2026-12-04 23:30:00', 'UTC');
        $d2 = $service->evaluateBeforeSend($account, 0, 0, 0, $earlyMorningUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_DEFER, $d2->action);
        $this->assertSame('2026-12-05T01:00:00+00:00', $d2->nextDispatchAtUtc?->toIso8601String());

        // 10:00 WIB (03:00 UTC) -> allow
        $openUtc = CarbonImmutable::parse('2026-12-05 03:00:00', 'UTC');
        $d3 = $service->evaluateBeforeSend($account, 0, 0, 0, $openUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_ALLOW, $d3->action);
    }

    public function test_hourly_and_daily_quotas_defer_cleanly(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount([
            'broadcast_hourly_limit' => 2,
            'broadcast_daily_limit' => 3,
        ]);
        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Quota Test',
            'status' => Campaign::STATUS_RUNNING,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'content_fingerprint' => hash('sha256', 'text|Halo|'),
            'created_by_user_id' => $owner->id,
        ]);

        $nowUtc = CarbonImmutable::parse('2026-12-05 05:00:00', 'UTC'); // 12:00 WIB

        for ($i = 1; $i <= 2; $i++) {
            $contact = Contact::create([
                'whatsapp_account_id' => $account->id,
                'external_chat_id' => "62812000000{$i}@c.us",
                'phone_e164' => "+62812000000{$i}",
            ]);
            CampaignRecipient::create([
                'campaign_id' => $campaign->id,
                'contact_id' => $contact->id,
                'target_chat_id_snapshot' => $contact->external_chat_id,
                'status' => CampaignRecipient::STATUS_SUBMITTED,
                'submitted_at' => $nowUtc->subMinutes(40 - ($i * 5)), // oldest at 04:25 UTC
            ]);
        }

        $service = app(OutboundPacingService::class);

        // Hourly limit (2/2) reached -> defer until oldest + 1 hour + 10s (05:25:10 UTC)
        $dHour = $service->evaluateBeforeSend($account, 0, 2, 0, $nowUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_DEFER, $dHour->action);
        $this->assertSame('hourly_quota_reached', $dHour->reason);
        $this->assertSame('2026-12-05T05:25:10+00:00', $dHour->nextDispatchAtUtc?->toIso8601String());

        // Add 1 earlier send today (outside 60-min window) -> daily quota is disabled (unlimited) so only hourly limit applies!
        $c3 = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628120000003@c.us',
            'phone_e164' => '+628120000003',
        ]);
        CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $c3->id,
            'target_chat_id_snapshot' => $c3->external_chat_id,
            'status' => CampaignRecipient::STATUS_CONFIRMED,
            'submitted_at' => $nowUtc->subHours(3), // 09:00 WIB same day
        ]);

        // Once the rolling 60-min window clears (05:30 UTC), sending is allowed even though 3 >= broadcast_daily_limit (3)
        $afterHourUtc = CarbonImmutable::parse('2026-12-05 05:30:00', 'UTC');
        $dAfter = $service->evaluateBeforeSend($account, 0, 3, 0, $afterHourUtc);
        $this->assertSame(PacingPreCheckDecision::ACTION_ALLOW, $dAfter->action);
    }

    public function test_post_send_plan_returns_micro_delay_then_batch_cooldown_with_reset(): void
    {
        $account = $this->makeAccount([
            'broadcast_delay_min_sec' => 30,
            'broadcast_delay_max_sec' => 60,
            'broadcast_batch_size' => 10,
            'broadcast_batch_cooldown_min_sec' => 600,
            'broadcast_batch_cooldown_max_sec' => 900,
        ]);
        $service = app(OutboundPacingService::class);
        $nowUtc = CarbonImmutable::parse('2026-12-05 05:00:00', 'UTC');

        // Message #5 in batch -> micro-delay 30..60s (text)
        $microText = $service->computePostSendDelay($account, newBatchSentCount: 5, isMedia: false, nowUtc: $nowUtc);
        $this->assertFalse($microText->isBatchCooldown);
        $this->assertSame(5, $microText->nextBatchSentCount);
        $this->assertGreaterThanOrEqual(30, $microText->delaySeconds);
        $this->assertLessThanOrEqual(60, $microText->delaySeconds);

        // Media message -> +5..10s extra
        $microMedia = $service->computePostSendDelay($account, newBatchSentCount: 6, isMedia: true, nowUtc: $nowUtc);
        $this->assertGreaterThanOrEqual(35, $microMedia->delaySeconds);
        $this->assertLessThanOrEqual(70, $microMedia->delaySeconds);

        // Message #10 reaches batch_size -> cooldown 600..900s, resets batch count to 0
        $cooldown = $service->computePostSendDelay($account, newBatchSentCount: 10, isMedia: false, nowUtc: $nowUtc);
        $this->assertTrue($cooldown->isBatchCooldown);
        $this->assertSame(0, $cooldown->nextBatchSentCount);
        $this->assertGreaterThanOrEqual(600, $cooldown->delaySeconds);
        $this->assertLessThanOrEqual(900, $cooldown->delaySeconds);
        $this->assertStringContainsString('Istirahat batch', (string) $cooldown->statusNote);
    }
}

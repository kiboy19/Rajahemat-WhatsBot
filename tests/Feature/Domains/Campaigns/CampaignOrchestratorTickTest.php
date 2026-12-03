<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Domains\Campaigns\Services\CampaignOrchestratorService;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CampaignOrchestratorTickTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(string $slug, bool $ready = true): WhatsappAccount
    {
        return WhatsappAccount::create([
            'label' => strtoupper($slug),
            'waha_session_name' => $slug,
            'connection_status' => $ready ? WhatsappAccount::STATUS_WORKING : WhatsappAccount::STATUS_DISCONNECTED,
            'requires_manual_verification' => false,
        ]);
    }

    private function makeCampaignWithRecipient(WhatsappAccount $account, User $owner, array $campaignAttrs, array $recipientAttrs = []): array
    {
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628'.random_int(100000000, 999999999).'@c.us',
        ]);

        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Camp',
            'status' => Campaign::STATUS_QUEUED,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'content_fingerprint' => hash('sha256', 'text|Halo|'),
            'expires_at' => CarbonImmutable::now('UTC')->addHours(6),
            'confirmed_at' => CarbonImmutable::now('UTC'),
            'created_by_user_id' => $owner->id,
            'confirmed_by_user_id' => $owner->id,
            'total_recipients' => 1,
            ...$campaignAttrs,
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
            ...$recipientAttrs,
        ]);

        return [$campaign, $recipient];
    }

    public function test_stuck_processing_sweeper_moves_only_over_90s_to_needs_review(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount('cs_1');
        $now = CarbonImmutable::now('UTC');

        [, $stuckRec] = $this->makeCampaignWithRecipient($account, $owner, ['status' => Campaign::STATUS_RUNNING], [
            'status' => CampaignRecipient::STATUS_PROCESSING,
            'claimed_at' => $now->subSeconds(95),
        ]);
        [, $freshRec] = $this->makeCampaignWithRecipient($account, $owner, ['status' => Campaign::STATUS_RUNNING], [
            'status' => CampaignRecipient::STATUS_PROCESSING,
            'claimed_at' => $now->subSeconds(30),
        ]);

        $stats = app(CampaignOrchestratorService::class)->tick($now);

        $this->assertSame(1, $stats['stuck_moved_to_review']);
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $stuckRec->fresh()->status);
        $this->assertSame('worker_crash_unknown_outcome', $stuckRec->fresh()->skip_or_fail_reason);
        $this->assertSame(CampaignRecipient::STATUS_PROCESSING, $freshRec->fresh()->status);
    }

    public function test_expiry_sweeper_closes_expired_campaigns_and_skips_pending_or_paused_recipients(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount('cs_1');
        $now = CarbonImmutable::now('UTC');

        [$expiredScheduled, $r1] = $this->makeCampaignWithRecipient($account, $owner, [
            'status' => Campaign::STATUS_SCHEDULED,
            'scheduled_at' => $now->subHours(2),
            'expires_at' => $now->subMinute(),
        ]);
        [$expiredPaused, $r2] = $this->makeCampaignWithRecipient($account, $owner, [
            'status' => Campaign::STATUS_PAUSED,
            'expires_at' => $now->subSecond(),
        ], ['status' => CampaignRecipient::STATUS_PAUSED]);

        $stats = app(CampaignOrchestratorService::class)->tick($now);

        $this->assertSame(2, $stats['expired_campaigns']);
        $this->assertSame(Campaign::STATUS_EXPIRED, $expiredScheduled->fresh()->status);
        $this->assertSame(Campaign::STATUS_EXPIRED, $expiredPaused->fresh()->status);
        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $r1->fresh()->status);
        $this->assertSame('campaign_expired', $r1->fresh()->skip_or_fail_reason);
        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $r2->fresh()->status);
        $this->assertSame('campaign_expired', $r2->fresh()->skip_or_fail_reason);
    }

    public function test_r03_scheduled_promotor_and_fifo_one_running_campaign_per_account(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $accA = $this->makeAccount('cs_a', ready: true);
        $accB = $this->makeAccount('cs_b', ready: true);
        $accOffline = $this->makeAccount('cs_off', ready: false);
        $now = CarbonImmutable::now('UTC');

        // Two due scheduled campaigns on Account A -> oldest promotes to running, 2nd stays queued
        [$campA1] = $this->makeCampaignWithRecipient($accA, $owner, [
            'name' => 'A1',
            'status' => Campaign::STATUS_SCHEDULED,
            'scheduled_at' => $now->subMinutes(5),
            'confirmed_at' => $now->subMinutes(10),
        ]);
        [$campA2] = $this->makeCampaignWithRecipient($accA, $owner, [
            'name' => 'A2',
            'status' => Campaign::STATUS_SCHEDULED,
            'scheduled_at' => $now->subMinutes(3),
            'confirmed_at' => $now->subMinutes(5),
        ]);

        // Independent Account B promotes in parallel
        [$campB1] = $this->makeCampaignWithRecipient($accB, $owner, [
            'name' => 'B1',
            'status' => Campaign::STATUS_SCHEDULED,
            'scheduled_at' => $now->subMinute(),
        ]);

        // Offline account stays queued (cannot run until connected)
        [$campOff] = $this->makeCampaignWithRecipient($accOffline, $owner, [
            'name' => 'Off1',
            'status' => Campaign::STATUS_SCHEDULED,
            'scheduled_at' => $now->subMinute(),
        ]);

        $stats = app(CampaignOrchestratorService::class)->tick($now);

        $this->assertSame(4, $stats['promoted_scheduled']);
        $this->assertSame(2, $stats['promoted_running']);
        $this->assertSame(Campaign::STATUS_RUNNING, $campA1->fresh()->status);
        $this->assertSame(Campaign::STATUS_QUEUED, $campA2->fresh()->status);
        $this->assertSame(Campaign::STATUS_RUNNING, $campB1->fresh()->status);
        $this->assertSame(Campaign::STATUS_QUEUED, $campOff->fresh()->status);

        Queue::assertPushedOn('broadcast', ProcessCampaignNextRecipientJob::class);
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, 2);
    }

    public function test_rekicker_dispatches_idle_running_campaign_and_skips_locked_session(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $accIdle = $this->makeAccount('cs_idle');
        $accBusy = $this->makeAccount('cs_busy');
        $now = CarbonImmutable::now('UTC');

        [$idleCamp] = $this->makeCampaignWithRecipient($accIdle, $owner, [
            'status' => Campaign::STATUS_RUNNING,
            'started_at' => $now->subMinutes(10),
        ]);
        [$busyCamp] = $this->makeCampaignWithRecipient($accBusy, $owner, [
            'status' => Campaign::STATUS_RUNNING,
            'started_at' => $now->subMinutes(10),
        ]);

        $busyLock = Cache::lock("lock:broadcast_session:{$accBusy->id}", 90);
        $this->assertTrue($busyLock->get());

        try {
            $stats = app(CampaignOrchestratorService::class)->tick($now);
        } finally {
            $busyLock->release();
        }

        $this->assertSame(1, $stats['rekicked_running']);
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, 1);
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, fn (ProcessCampaignNextRecipientJob $j): bool => $j->campaignId === $idleCamp->id);

        // Command exits 0
        $this->artisan('campaigns:tick')->assertExitCode(0);
    }
}

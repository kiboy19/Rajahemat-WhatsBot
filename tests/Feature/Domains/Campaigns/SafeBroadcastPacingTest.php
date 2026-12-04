<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Domains\Campaigns\Services\CampaignLifecycleService;
use App\Domains\Campaigns\Services\CampaignOrchestratorService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SafeBroadcastPacingTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): WhatsappAccount
    {
        return WhatsappAccount::create(array_merge([
            'label' => 'CS Safe',
            'waha_session_name' => 'cs_safe',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'timezone' => 'Asia/Jakarta',
            'broadcast_delay_min_sec' => 15,
            'broadcast_delay_max_sec' => 20,
            'broadcast_batch_size' => 2,
            'broadcast_batch_cooldown_min_sec' => 600,
            'broadcast_batch_cooldown_max_sec' => 600,
            'broadcast_hourly_limit' => 30,
            'broadcast_daily_limit' => 100,
            'broadcast_window_start' => '00:00:00',
            'broadcast_window_end' => '24:00:00',
            'broadcast_circuit_breaker_threshold' => 2,
        ], $overrides));
    }

    private function makeOptedInContact(WhatsappAccount $account, string $phone, ?string $name = null, ?CarbonImmutable $lastInbound = null): Contact
    {
        $digits = ltrim($phone, '+');
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => "{$digits}@c.us",
            'phone_e164' => $phone,
            'display_name' => $name,
            'last_inbound_at' => $lastInbound,
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
            'consented_at' => now('UTC'),
        ]);

        return $contact;
    }

    public function test_personalization_opt_out_footer_batch_cooldown_and_orchestrator_respect_next_dispatch_at(): void
    {
        Queue::fake();

        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount(['broadcast_batch_size' => 2]);

        $c1 = $this->makeOptedInContact($account, '+628120000001', 'Budi');
        $c2 = $this->makeOptedInContact($account, '+628120000002', null);
        $c3 = $this->makeOptedInContact($account, '+628120000003', 'Siti');

        $sentTexts = new \stdClass;
        $sentTexts->items = [];

        $this->app->instance(WahaGatewayInterface::class, new class($sentTexts) implements WahaGatewayInterface
        {
            private int $seq = 0;

            public function __construct(private readonly \stdClass $sentTexts) {}

            public function createAndStartSession(string $sessionName): WahaSessionInfo { throw new \RuntimeException('unused'); }
            public function getSession(string $sessionName): WahaSessionInfo { throw new \RuntimeException('unused'); }
            public function stopSession(string $sessionName): void {}
            public function logoutSession(string $sessionName): void {}
            public function getQrCode(string $sessionName): WahaQrCode { throw new \RuntimeException('unused'); }
            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                $this->sentTexts->items[] = [$chatId, $text];

                return new WahaSendResult('waha_msg_'.(++$this->seq));
            }
            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult { throw new \RuntimeException('unused'); }
            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact { return null; }
            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array { return []; }
        });

        $lifecycle = app(CampaignLifecycleService::class);
        $campaign = $lifecycle->createDraft($owner, $account, [
            'name' => 'Promo Personalisasi',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo {nama}, promo spesial hari ini!',
            'append_opt_out_footer' => true,
            'audience_filter_snapshot' => ['all_opted_in' => true],
        ]);
        $campaign = $lifecycle->confirm($owner, $campaign, null);
        $campaign->update(['status' => Campaign::STATUS_RUNNING, 'started_at' => now('UTC')]);

        // Send #1 -> Budi + footer, micro-delay <= 90s -> inline dispatch queued
        app()->call([new ProcessCampaignNextRecipientJob($campaign->id), 'handle']);
        $campaign->refresh();
        $this->assertSame(1, $campaign->batch_sent_count);
        $this->assertStringContainsString('Halo Budi, promo spesial hari ini!', $sentTexts->items[0][1]);
        $this->assertStringContainsString('Balas STOP', $sentTexts->items[0][1]);
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, 1);

        // Clear next_dispatch_at so test can execute #2 immediately
        $campaign->update(['next_dispatch_at' => null]);

        // Send #2 -> fallback "Kak", hits batch_size=2 -> 600s cooldown, NO inline dispatch!
        app()->call([new ProcessCampaignNextRecipientJob($campaign->id), 'handle']);
        $campaign->refresh();
        $this->assertSame(0, $campaign->batch_sent_count);
        $this->assertNotNull($campaign->next_dispatch_at);
        $this->assertStringContainsString('Istirahat batch', (string) $campaign->pacing_status_note);
        $this->assertStringContainsString('Halo Kak, promo spesial hari ini!', $sentTexts->items[1][1]);
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, 1); // still 1, not 2!

        // Orchestrator tick BEFORE next_dispatch_at MUST NOT rekick!
        $orchestrator = app(CampaignOrchestratorService::class);
        $tickEarly = $orchestrator->tick(CarbonImmutable::now('UTC')->addSeconds(300));
        $this->assertSame(0, $tickEarly['rekicked_running']);

        // Orchestrator tick AFTER next_dispatch_at MUST wake campaign!
        $tickDue = $orchestrator->tick(CarbonImmutable::now('UTC')->addSeconds(605));
        $this->assertSame(1, $tickDue['rekicked_running']);
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, 2);
    }

    public function test_circuit_breaker_auto_pauses_on_consecutive_errors_and_resumes_cleanly(): void
    {
        Queue::fake();

        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount(['broadcast_circuit_breaker_threshold' => 2]);

        $this->makeOptedInContact($account, '+628120000011', 'A');
        $this->makeOptedInContact($account, '+628120000012', 'B');
        $this->makeOptedInContact($account, '+628120000013', 'C');

        $state = new \stdClass;
        $state->fail = true;

        $this->app->instance(WahaGatewayInterface::class, new class($state) implements WahaGatewayInterface
        {
            public function __construct(private readonly \stdClass $state) {}

            public function createAndStartSession(string $sessionName): WahaSessionInfo { throw new \RuntimeException('unused'); }
            public function getSession(string $sessionName): WahaSessionInfo { throw new \RuntimeException('unused'); }
            public function stopSession(string $sessionName): void {}
            public function logoutSession(string $sessionName): void {}
            public function getQrCode(string $sessionName): WahaQrCode { throw new \RuntimeException('unused'); }
            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                if ($this->state->fail) {
                    throw new WahaClientException('WAHA API error (403): Restricted', 403);
                }

                return new WahaSendResult('ok_msg_1');
            }
            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult { throw new \RuntimeException('unused'); }
            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact { return null; }
            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array { return []; }
        });

        $lifecycle = app(CampaignLifecycleService::class);
        $campaign = $lifecycle->createDraft($owner, $account, [
            'name' => 'Circuit Breaker Test',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo STOP untuk berhenti',
            'audience_filter_snapshot' => ['all_opted_in' => true],
        ]);
        $campaign = $lifecycle->confirm($owner, $campaign, null);
        $campaign->update(['status' => Campaign::STATUS_RUNNING, 'started_at' => now('UTC')]);

        // Failure #1 -> still running
        app()->call([new ProcessCampaignNextRecipientJob($campaign->id), 'handle']);
        $campaign->refresh();
        $this->assertSame(Campaign::STATUS_RUNNING, $campaign->status);
        $this->assertSame(1, $campaign->consecutive_failures);

        // Failure #2 -> hits threshold 2 -> AUTO-PAUSE!
        $campaign->update(['next_dispatch_at' => null]);
        app()->call([new ProcessCampaignNextRecipientJob($campaign->id), 'handle']);
        $campaign->refresh();
        $this->assertSame(Campaign::STATUS_PAUSED, $campaign->status);
        $this->assertSame('circuit_breaker_consecutive_errors', $campaign->paused_reason);
        $this->assertSame(1, $campaign->recipients()->where('status', CampaignRecipient::STATUS_PAUSED)->count());

        // Owner resumes -> resets consecutive_failures=0 and sets circuit_breaker_reset_at
        $state->fail = false;
        $resumed = $lifecycle->resume($owner, $campaign);
        $this->assertSame(Campaign::STATUS_QUEUED, $resumed->status);
        $this->assertSame(0, $resumed->consecutive_failures);
        $this->assertNotNull($resumed->circuit_breaker_reset_at);

        // Promote & send remaining #3 -> succeeds and completes with errors (2 failed, 1 submitted)
        $resumed->update(['status' => Campaign::STATUS_RUNNING]);
        app()->call([new ProcessCampaignNextRecipientJob($resumed->id), 'handle']);
        $resumed->refresh();
        $this->assertSame(Campaign::STATUS_COMPLETED_WITH_ERRORS, $resumed->status);
    }

    public function test_warm_days_and_frequency_cap_filter_eligible_audience(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $warmRecent = $this->makeOptedInContact($account, '+628120000021', 'Warm', CarbonImmutable::now('UTC')->subDays(5));
        $coldOld = $this->makeOptedInContact($account, '+628120000022', 'Old', CarbonImmutable::now('UTC')->subDays(60));
        $neverChatted = $this->makeOptedInContact($account, '+628120000023', 'Never', null);
        $warmButRecentlyBlasted = $this->makeOptedInContact($account, '+628120000024', 'Blasted', CarbonImmutable::now('UTC')->subDays(2));

        $oldCamp = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Kemarin',
            'status' => Campaign::STATUS_COMPLETED,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Old',
            'content_fingerprint' => hash('sha256', 'text|Old|'),
            'created_by_user_id' => $owner->id,
        ]);
        CampaignRecipient::create([
            'campaign_id' => $oldCamp->id,
            'contact_id' => $warmButRecentlyBlasted->id,
            'target_chat_id_snapshot' => $warmButRecentlyBlasted->external_chat_id,
            'status' => CampaignRecipient::STATUS_CONFIRMED,
            'submitted_at' => CarbonImmutable::now('UTC')->subDays(2),
        ]);

        $lifecycle = app(CampaignLifecycleService::class);
        $eligible = $lifecycle->resolveEligibleAudience($account, [
            'all_opted_in' => true,
            'warm_days' => 30,
            'frequency_cap_days' => 7,
        ]);

        $this->assertSame([$warmRecent->id], $eligible->pluck('id')->all());
    }

    public function test_owner_can_update_account_pacing_settings_with_safe_floors_and_admin_gets_403(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();
        $account = $this->makeAccount();
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $payload = [
            'broadcast_delay_min_sec' => 45,
            'broadcast_delay_max_sec' => 90,
            'broadcast_batch_size' => 10,
            'broadcast_batch_cooldown_min_sec' => 900,
            'broadcast_batch_cooldown_max_sec' => 1200,
            'broadcast_hourly_limit' => 20,
            'broadcast_daily_limit' => 50,
            'broadcast_window_start' => '08:00',
            'broadcast_window_end' => '20:00',
            'broadcast_circuit_breaker_threshold' => 3,
        ];

        // Admin gets 403
        $this->actingAs($admin)->patch("/accounts/{$account->id}/pacing", $payload)->assertStatus(403);

        // Unsafe delay (< 15s) rejected
        $this->actingAs($owner)
            ->patch("/accounts/{$account->id}/pacing", array_merge($payload, ['broadcast_delay_min_sec' => 5]))
            ->assertSessionHasErrors('broadcast_delay_min_sec');

        // Valid preset saved & audited
        $this->actingAs($owner)
            ->patch("/accounts/{$account->id}/pacing", $payload)
            ->assertRedirect()
            ->assertSessionHas('success');

        $account->refresh();
        $this->assertSame(45, $account->broadcast_delay_min_sec);
        $this->assertSame(10, $account->broadcast_batch_size);
        $this->assertSame(50, $account->broadcast_daily_limit);
        $this->assertSame('08:00:00', $account->broadcast_window_start);
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.pacing_updated', 'whatsapp_account_id' => $account->id]);
    }
}

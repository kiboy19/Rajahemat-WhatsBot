<?php

namespace Tests\Feature\Domains\System;

use App\Console\Commands\SchedulerHeartbeatCommand;
use App\Domains\System\Services\SystemHealthService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemHealthAndAuditLogHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_is_blocked_403_from_health_sync_and_audit_logs(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/health')->assertStatus(403);
        $this->actingAs($admin)->post('/health/sync-sessions')->assertStatus(403);
        $this->actingAs($admin)->get('/audit-logs')->assertStatus(403);
    }

    public function test_system_health_service_reports_heartbeat_states_queues_accounts_and_campaigns(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => true,
        ]);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111111111@c.us',
        ]);

        WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'cs_1',
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'wh_fail_1'),
            'processing_status' => WebhookEvent::STATUS_FAILED,
            'received_at' => now('UTC')->subMinutes(10),
        ]);
        WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'cs_1',
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'wh_def_1'),
            'processing_status' => WebhookEvent::STATUS_DEFERRED_ACK,
            'received_at' => now('UTC')->subMinutes(5),
        ]);

        DB::table('failed_jobs')->insert([
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'connection' => 'redis',
            'queue' => 'inbound',
            'payload' => '{}',
            'exception' => 'Test failure',
            'failed_at' => now('UTC'),
        ]);

        $camp = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Paused Camp',
            'status' => Campaign::STATUS_PAUSED,
            'paused_reason' => 'session_disconnected',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'content_fingerprint' => hash('sha256', 'text|Halo|'),
            'created_by_user_id' => $owner->id,
        ]);
        CampaignRecipient::create([
            'campaign_id' => $camp->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_NEEDS_REVIEW,
        ]);

        $service = app(SystemHealthService::class);

        // Missing heartbeat
        Cache::forget(SchedulerHeartbeatCommand::CACHE_KEY);
        $snapMissing = $service->snapshot();
        $this->assertSame('missing', $snapMissing['scheduler']['status']);
        $this->assertSame(1, $snapMissing['queues']['failed_jobs']);
        $this->assertSame(1, $snapMissing['queues']['webhook_failed_24h']);
        $this->assertSame(1, $snapMissing['queues']['webhook_deferred_ack']);
        $this->assertSame(1, $snapMissing['campaigns']['paused_campaigns']);
        $this->assertSame(1, $snapMissing['campaigns']['needs_review_recipients']);
        $this->assertCount(1, $snapMissing['accounts']);

        // Stale heartbeat (> 120s old)
        Cache::put(SchedulerHeartbeatCommand::CACHE_KEY, CarbonImmutable::now('UTC')->subSeconds(180)->toIso8601String(), 3600);
        $this->assertSame('stale', $service->snapshot()['scheduler']['status']);

        // Healthy heartbeat (<= 120s old)
        Cache::put(SchedulerHeartbeatCommand::CACHE_KEY, CarbonImmutable::now('UTC')->subSeconds(30)->toIso8601String(), 3600);
        $this->assertSame('healthy', $service->snapshot()['scheduler']['status']);
    }

    public function test_owner_can_trigger_manual_health_sync_and_filter_audit_logs(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
            'requires_manual_verification' => true,
        ]);

        $this->app->instance(WahaGatewayInterface::class, new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, WhatsappAccount::STATUS_WORKING, '628111111111@c.us', '+628111111111');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                return new WahaSendResult('id');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return new WahaSendResult('id');
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        });

        $this->actingAs($owner)
            ->post('/health/sync-sessions')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(WhatsappAccount::STATUS_WORKING, $account->fresh()->connection_status);
        $this->assertTrue($account->fresh()->requires_manual_verification);

        AuditLog::create([
            'actor_user_id' => $owner->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'campaign.confirmed',
            'metadata' => ['total_recipients' => 10],
            'created_at' => now('UTC'),
        ]);
        AuditLog::create([
            'actor_user_id' => $owner->id,
            'action' => 'system.post_restore_lock',
            'metadata' => ['locked_accounts' => 1],
            'created_at' => now('UTC'),
        ]);

        $this->actingAs($owner)
            ->get('/audit-logs?action=campaign.confirmed')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('logs', 1));

        // Underscore search works on SQLite & PostgreSQL via ESCAPE '\', and account_id filter works
        $this->actingAs($owner)
            ->get('/audit-logs?search=post_restore')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('logs', 1)
                ->where('logs.0.action', 'system.post_restore_lock')
            );

        $this->actingAs($owner)
            ->get("/audit-logs?account_id={$account->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('logs', 1)
                ->where('logs.0.action', 'campaign.confirmed')
            );
    }

    public function test_manual_sync_reports_partial_failure_warning_and_retention_clamps_minimum_one_day(): void
    {
        config(['retention.webhook_events_days' => 0, 'retention.media_assets_days' => -5, 'retention.messages_days' => 0]);
        $ret = app(SystemHealthService::class)->snapshot()['retention'];
        $this->assertSame(1, $ret['webhook_events_days']);
        $this->assertSame(1, $ret['media_assets_days']);
        $this->assertSame(1, $ret['messages_days']);

        $owner = User::factory()->owner()->create();
        WhatsappAccount::create([
            'label' => 'CS Fail',
            'waha_session_name' => 'cs_fail',
            'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
            'requires_manual_verification' => true,
        ]);

        $this->app->instance(WahaGatewayInterface::class, new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                throw new \RuntimeException('WAHA unreachable');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                return new WahaSendResult('id');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return new WahaSendResult('id');
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        });

        $this->actingAs($owner)
            ->post('/health/sync-sessions')
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_trusted_proxies_resolve_client_ip_and_https_from_docker_caddy_bridge(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->withServerVariables([
                'REMOTE_ADDR' => '172.18.0.2',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.45',
                'HTTP_X_FORWARDED_PROTO' => 'https',
            ])
            ->get('/health')
            ->assertOk();

        $this->assertTrue(request()->isSecure());
        $this->assertSame('203.0.113.45', request()->ip());
    }
}

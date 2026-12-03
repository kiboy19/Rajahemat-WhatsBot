<?php

namespace Tests\Feature\Domains\System;

use App\Console\Commands\SchedulerHeartbeatCommand;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Models\WhatsappAccount;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class HeartbeatAndHealthSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_heartbeat_command_writes_utc_timestamp_to_cache(): void
    {
        Cache::forget(SchedulerHeartbeatCommand::CACHE_KEY);

        $this->artisan('system:heartbeat')->assertExitCode(0);

        $stored = Cache::get(SchedulerHeartbeatCommand::CACHE_KEY);
        $this->assertIsString($stored);
        $this->assertNotEmpty($stored);
    }

    public function test_waha_sync_health_preserves_manual_verification_lock_and_isolates_per_account_errors(): void
    {
        $accHealthy = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'expected_phone_e164' => '+628111111111',
            'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
            'requires_manual_verification' => true,
        ]);

        $accBroken = WhatsappAccount::create([
            'label' => 'CS 2',
            'waha_session_name' => 'cs_2',
            'expected_phone_e164' => '+628222222222',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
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
                if ($sessionName === 'cs_2') {
                    throw new RuntimeException('WAHA connection refused');
                }

                return new WahaSessionInfo(
                    sessionName: $sessionName,
                    status: WhatsappAccount::STATUS_WORKING,
                    connectedWaId: '628111111111@c.us',
                    connectedPhoneE164: '+628111111111',
                );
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

        $this->artisan('waha:sync-health')->assertExitCode(0);

        // Healthy account updated for visibility, BUT requires_manual_verification MUST stay true!
        $accHealthy->refresh();
        $this->assertSame(WhatsappAccount::STATUS_WORKING, $accHealthy->connection_status);
        $this->assertSame('+628111111111', $accHealthy->connected_phone_e164);
        $this->assertNotNull($accHealthy->last_seen_at);
        $this->assertTrue($accHealthy->requires_manual_verification);

        // Errored account marked disconnected safely without aborting CS 1 or clearing verification lock
        $accBroken->refresh();
        $this->assertSame(WhatsappAccount::STATUS_DISCONNECTED, $accBroken->connection_status);
        $this->assertTrue($accBroken->requires_manual_verification);
    }

    public function test_waha_sync_health_never_erases_identity_mismatch_on_stopped_session_or_waha_error(): void
    {
        $accMismatchStopped = WhatsappAccount::create([
            'label' => 'Mismatch Stopped',
            'waha_session_name' => 'cs_mm_stopped',
            'expected_phone_e164' => '+628111111111',
            'connected_phone_e164' => '+628999999999',
            'connection_status' => WhatsappAccount::STATUS_IDENTITY_MISMATCH,
            'requires_manual_verification' => true,
        ]);

        $accMismatchError = WhatsappAccount::create([
            'label' => 'Mismatch Error',
            'waha_session_name' => 'cs_mm_err',
            'expected_phone_e164' => '+628222222222',
            'connected_phone_e164' => '+628888888888',
            'connection_status' => WhatsappAccount::STATUS_IDENTITY_MISMATCH,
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
                if ($sessionName === 'cs_mm_err') {
                    throw new RuntimeException('WAHA timeout');
                }

                // WAHA reports disconnected because Laravel stopped the mismatched session
                return new WahaSessionInfo($sessionName, WhatsappAccount::STATUS_DISCONNECTED);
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

        $this->artisan('waha:sync-health')->assertExitCode(0);

        // Both MUST preserve STATUS_IDENTITY_MISMATCH so inbound webhook ingestion remains blocked!
        $this->assertSame(WhatsappAccount::STATUS_IDENTITY_MISMATCH, $accMismatchStopped->fresh()->connection_status);
        $this->assertSame(WhatsappAccount::STATUS_IDENTITY_MISMATCH, $accMismatchError->fresh()->connection_status);
    }

    public function test_console_schedule_registers_all_production_jobs(): void
    {
        $events = app(Schedule::class)->events();
        $commands = array_map(static fn ($e): string => (string) $e->command, $events);
        $joined = implode("\n", $commands);

        $this->assertStringContainsString('system:heartbeat', $joined);
        $this->assertStringContainsString('campaigns:tick', $joined);
        $this->assertStringContainsString('waha:sync-health', $joined);
        $this->assertStringContainsString('app:prune-retention', $joined);
    }
}

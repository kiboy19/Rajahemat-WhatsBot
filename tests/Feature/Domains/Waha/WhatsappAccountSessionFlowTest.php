<?php

namespace Tests\Feature\Domains\Waha;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsappAccountSessionFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_creates_account_fetches_qr_and_confirms_identity_with_audit_logs(): void
    {
        $owner = User::factory()->owner()->create();

        $fakeGateway = new class implements WahaGatewayInterface
        {
            public bool $started = false;

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                $this->started = true;

                return new WahaSessionInfo($sessionName, 'scan_qr');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working', '628110001@c.us', '+628110001', 'Rajahemat CS 1');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', 'SUPER_SECRET_QR_BASE64_BYTES');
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
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        // Create account
        $this->actingAs($owner)
            ->post('/accounts', [
                'label' => 'Rajahemat CS 1',
                'waha_session_name' => 'rajahemat_cs_1',
            ])
            ->assertRedirect('/accounts');

        $account = WhatsappAccount::where('waha_session_name', 'rajahemat_cs_1')->firstOrFail();
        $this->assertTrue($fakeGateway->started);
        $this->assertTrue($account->requires_manual_verification);

        // Fetch QR (owner only; must NOT log QR base64 bytes)
        $qrResp = $this->actingAs($owner)->getJson("/accounts/{$account->id}/qr");
        $qrResp->assertOk()->assertJson([
            'mime_type' => 'image/png',
            'base64_data' => 'SUPER_SECRET_QR_BASE64_BYTES',
        ]);

        $qrAudit = AuditLog::where('action', 'session.qr_viewed')->firstOrFail();
        $this->assertStringNotContainsString('SUPER_SECRET_QR_BASE64_BYTES', json_encode($qrAudit->metadata));

        // Sync WORKING status MUST keep requires_manual_verification = true
        $this->actingAs($owner)->post("/accounts/{$account->id}/sync")->assertRedirect();
        $account->refresh();
        $this->assertSame(WhatsappAccount::STATUS_WORKING, $account->connection_status);
        $this->assertSame('+628110001', $account->connected_phone_e164);
        $this->assertTrue($account->requires_manual_verification);

        // Explicit owner verification binds expected_phone_e164 and unlocks outbound sends
        $this->actingAs($owner)->post("/accounts/{$account->id}/verify")->assertRedirect();
        $account->refresh();
        $this->assertSame('+628110001', $account->expected_phone_e164);
        $this->assertFalse($account->requires_manual_verification);
        $this->assertTrue($account->canSendOutbound());
        $this->assertTrue(AuditLog::where('action', 'session.verified_and_activated')->exists());
    }

    public function test_sync_detects_identity_mismatch_stops_waha_session_and_locks_account(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'expected_phone_e164' => '+628110001',
            'requires_manual_verification' => false,
            'connection_status' => WhatsappAccount::STATUS_WORKING,
        ]);

        $fakeGateway = new class implements WahaGatewayInterface
        {
            public bool $stopped = false;

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return $this->getSession($sessionName);
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working', '6289999999@c.us', '+6289999999', 'Personal HP');
            }

            public function stopSession(string $sessionName): void
            {
                $this->stopped = true;
            }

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
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        $synced = app(WhatsappAccountSessionService::class)->syncSessionStatus($account);

        $this->assertTrue($fakeGateway->stopped);
        $this->assertSame(WhatsappAccount::STATUS_IDENTITY_MISMATCH, $synced->connection_status);
        $this->assertTrue($synced->requires_manual_verification);
        $this->assertFalse($synced->canSendOutbound());
        $this->assertTrue(AuditLog::where('action', 'session.identity_mismatch')->exists());
    }

    public function test_admin_receives_403_for_account_creation_qr_and_verification(): void
    {
        $admin = User::factory()->admin()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $this->actingAs($admin)->get('/accounts')->assertStatus(403);
        $this->actingAs($admin)->post('/accounts', [
            'label' => 'CS 2',
            'waha_session_name' => 'cs_2',
        ])->assertStatus(403);
        $this->actingAs($admin)->getJson("/accounts/{$account->id}/qr")->assertStatus(403);
        $this->actingAs($admin)->post("/accounts/{$account->id}/verify")->assertStatus(403);
        $this->actingAs($admin)->post("/accounts/{$account->id}/logout")->assertStatus(403);
        $this->actingAs($admin)->post("/accounts/{$account->id}/start")->assertStatus(403);
        $this->actingAs($admin)->post("/accounts/{$account->id}/reset")->assertStatus(403);
    }

    public function test_confirm_and_activate_syncs_live_waha_and_rejects_stale_restored_db_working_status(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'Restored CS 1',
            'waha_session_name' => 'restored_cs_1',
            'expected_phone_e164' => '+628110001',
            'connected_phone_e164' => '+628110001',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => true,
        ]);

        // Live WAHA reports disconnected (stale DB must NOT allow verification!)
        $this->app->instance(WahaGatewayInterface::class, new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'scan_qr');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'disconnected');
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
            ->postJson("/accounts/{$account->id}/verify")
            ->assertStatus(422);

        $account->refresh();
        $this->assertSame(WhatsappAccount::STATUS_DISCONNECTED, $account->connection_status);
        $this->assertTrue($account->requires_manual_verification);

        // Owner can reconnect disconnected session back to scan_qr while keeping verification lock
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/start")
            ->assertRedirect();

        $account->refresh();
        $this->assertSame(WhatsappAccount::STATUS_SCAN_QR, $account->connection_status);
        $this->assertTrue($account->requires_manual_verification);
        $this->assertTrue(AuditLog::where('action', 'session.reconnected')->exists());
    }

    public function test_owner_can_reset_trapped_wrong_phone_session_to_fresh_scan_qr(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'RajahematUtama',
            'waha_session_name' => 'ariel',
            'expected_phone_e164' => '+6282112488834',
            'connected_phone_e164' => '+6289999999999',
            'connected_wa_id' => '6289999999999@c.us',
            'connection_status' => WhatsappAccount::STATUS_IDENTITY_MISMATCH,
            'requires_manual_verification' => true,
        ]);

        $fakeGateway = new class implements WahaGatewayInterface
        {
            /** @var list<string> */
            public array $calls = [];

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                $this->calls[] = "createAndStart:{$sessionName}";

                return new WahaSessionInfo($sessionName, 'scan_qr');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'scan_qr');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void
            {
                $this->calls[] = "logout:{$sessionName}";
            }

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', 'FRESH_QR');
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
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/reset")
            ->assertRedirect();

        $account->refresh();
        $this->assertSame(['logout:ariel', 'createAndStart:ariel'], $fakeGateway->calls);
        $this->assertSame(WhatsappAccount::STATUS_SCAN_QR, $account->connection_status);
        $this->assertNull($account->connected_phone_e164);
        $this->assertNull($account->connected_wa_id);
        $this->assertTrue($account->requires_manual_verification);
        $this->assertTrue(AuditLog::where('action', 'session.reset')->exists());
    }
}

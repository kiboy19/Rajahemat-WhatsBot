<?php

namespace Tests\Feature;

use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FoundationConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_utc_storage_timezone_and_waha_defaults_are_configured(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', config('waha.display_timezone'));
        $this->assertSame(5, config('waha.connect_timeout'));
        $this->assertSame(25, config('waha.timeout'));
        $this->assertSame('private', config('filesystems.disks.private_media.visibility'));
    }

    public function test_whatsapp_account_defaults_to_requiring_manual_verification(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'Rajahemat CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
        ]);

        $account->refresh();
        $this->assertTrue($account->requires_manual_verification);
        $this->assertSame('disconnected', $account->connection_status);
        $this->assertSame('Asia/Jakarta', $account->timezone);
        $this->assertSame(15, $account->stale_message_minutes);
        $this->assertSame(2, $account->fallback_repeat_limit);
        $this->assertSame(30, $account->broadcast_delay_min_sec);
        $this->assertSame(60, $account->broadcast_delay_max_sec);
        $this->assertSame(15, $account->broadcast_batch_size);
        $this->assertSame(30, $account->broadcast_hourly_limit);
        $this->assertSame(100, $account->broadcast_daily_limit);
    }

    public function test_webhook_events_enforces_unique_dedup_key(): void
    {
        WebhookEvent::create([
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => str_repeat('a', 64),
            'processing_status' => 'received',
            'received_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        WebhookEvent::create([
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => str_repeat('a', 64),
            'processing_status' => 'received',
            'received_at' => now(),
        ]);
    }
}

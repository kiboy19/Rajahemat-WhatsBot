<?php

namespace Tests\Feature\Domains\Waha;

use App\Domains\Waha\Jobs\ProcessWahaEventJob;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WahaWebhookIngestTest extends TestCase
{
    use RefreshDatabase;

    private string $hmacSecret = 'test-hmac-secret-rajahemat-2026';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'waha.webhook_hmac_secret' => $this->hmacSecret,
        ]);

        Queue::fake();
    }

    public function test_rejects_missing_invalid_or_disallowed_algorithm_hmac_with_401(): void
    {
        $rawBody = json_encode([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => ['id' => 'm1', 'from' => '62812@c.us', 'fromMe' => false, 'body' => 'Hi'],
        ], JSON_THROW_ON_ERROR);

        // Missing header
        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $rawBody)->assertStatus(401);

        // Wrong signature
        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => str_repeat('0', 128),
            'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'sha512',
        ], $rawBody)->assertStatus(401);

        // Disallowed algorithm (md5)
        $md5Sig = hash_hmac('md5', $rawBody, $this->hmacSecret);
        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => $md5Sig,
            'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'md5',
        ], $rawBody)->assertStatus(401);

        // Disallowed algorithm (none)
        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => 'anything',
            'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'none',
        ], $rawBody)->assertStatus(401);

        // Signature over compacted JSON sent against whitespace-padded raw body
        $compactSig = hash_hmac('sha512', $rawBody, $this->hmacSecret);
        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => $compactSig,
            'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'sha512',
        ], '  '.$rawBody.'  ')->assertStatus(401);

        $this->assertSame(0, WebhookEvent::count());
        Queue::assertNothingPushed();
    }

    public function test_accepts_valid_hmac_persists_event_and_dispatches_job_once_for_duplicate_webhooks(): void
    {
        WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
        ]);

        $rawBody = json_encode([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'false_62812@c.us_DUP1',
                'from' => '62812@c.us',
                'fromMe' => false,
                'body' => 'MENU',
                'timestamp' => 1764680400,
            ],
        ], JSON_THROW_ON_ERROR);

        $this->postSignedWebhook($rawBody)->assertOk();
        $this->postSignedWebhook($rawBody)->assertOk();

        $this->assertSame(1, WebhookEvent::count());
        Queue::assertPushedOn('inbound', ProcessWahaEventJob::class);
        Queue::assertPushed(ProcessWahaEventJob::class, 1);
    }

    public function test_quarantines_events_for_identity_mismatch_account_without_dispatching_job(): void
    {
        WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_IDENTITY_MISMATCH,
        ]);

        $rawBody = json_encode([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'false_62812@c.us_MIS1',
                'from' => '62812@c.us',
                'fromMe' => false,
                'body' => 'Halo',
                'timestamp' => 1764680400,
            ],
        ], JSON_THROW_ON_ERROR);

        $this->postSignedWebhook($rawBody)->assertOk();

        $event = WebhookEvent::firstOrFail();
        $this->assertSame(WebhookEvent::STATUS_IGNORED_IDENTITY_MISMATCH, $event->processing_status);
        Queue::assertNothingPushed();
    }

    public function test_persists_ignored_group_event_as_ignored_without_dispatching_job(): void
    {
        $rawBody = json_encode([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'grp_msg_1',
                'from' => '120363@g.us',
                'fromMe' => false,
                'body' => 'Halo grup',
                'timestamp' => 1764680400,
            ],
        ], JSON_THROW_ON_ERROR);

        $this->postSignedWebhook($rawBody)->assertOk();

        $event = WebhookEvent::firstOrFail();
        $this->assertSame(WebhookEvent::STATUS_IGNORED, $event->processing_status);
        Queue::assertNothingPushed();
    }

    public function test_webhook_event_payload_meta_never_stores_raw_chat_body(): void
    {
        $rawBody = json_encode([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'false_62812@c.us_PRIV1',
                'from' => '62812@c.us',
                'fromMe' => false,
                'body' => 'Rahasia pelanggan 12345',
                'timestamp' => 1764680400,
            ],
        ], JSON_THROW_ON_ERROR);

        $this->postSignedWebhook($rawBody)->assertOk();

        $event = WebhookEvent::firstOrFail();
        $serializedMeta = json_encode($event->payload_meta, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Rahasia pelanggan 12345', $serializedMeta);
        $this->assertSame('false_62812@c.us_PRIV1', $event->payload_meta['provider_message_id']);
        $this->assertSame('62812@c.us', $event->payload_meta['external_chat_id']);
    }

    public function test_returns_500_fail_closed_when_hmac_secret_is_unconfigured(): void
    {
        config(['waha.webhook_hmac_secret' => '']);

        $rawBody = json_encode(['event' => 'message', 'session' => 'rajahemat_cs_1', 'payload' => []], JSON_THROW_ON_ERROR);

        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => str_repeat('a', 128),
            'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'sha512',
        ], $rawBody)->assertStatus(500);

        $this->assertSame(0, WebhookEvent::count());
        Queue::assertNothingPushed();
    }

    private function postSignedWebhook(string $rawBody)
    {
        $sig = hash_hmac('sha512', $rawBody, $this->hmacSecret);

        return $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => $sig,
            'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'sha512',
        ], $rawBody);
    }
}

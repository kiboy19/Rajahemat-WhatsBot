<?php

namespace Tests\Feature\Regression;

use App\Domains\Automation\Jobs\SendBotReplyJob;
use App\Domains\Automation\Services\AccountConfigPublisher;
use App\Domains\Automation\Services\AutoReplyEngine;
use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Domains\Campaigns\Services\CampaignLifecycleService;
use App\Domains\Campaigns\Services\CampaignOrchestratorService;
use App\Domains\Inbox\Services\InboundEventHandler;
use App\Domains\Inbox\Services\InboxService;
use App\Domains\Media\Services\PrivateMediaService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Jobs\ProcessWahaEventJob;
use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Models\BusinessHour;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\MediaAsset;
use App\Models\MenuNode;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Full Critical Regression Matrix R-01..R-12 (+ Post-Restore Safety Lock)
 * per Final Design Spec Section 8.1.
 */
class CriticalRegressionMatrixTest extends TestCase
{
    use RefreshDatabase;

    private function createReadyPublishedAccount(string $slug = 'rajahemat_cs_1', string $expectedPhone = '+628100000001'): array
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS '.strtoupper($slug),
            'waha_session_name' => $slug,
            'expected_phone_e164' => $expectedPhone,
            'connected_phone_e164' => $expectedPhone,
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'stale_message_minutes' => 15,
            'fallback_repeat_limit' => 2,
            'broadcast_window_start' => '00:00:00',
            'broadcast_window_end' => '24:00:00',
        ]);

        // Open 24/7 so regression tests run deterministically without freezing Carbon::now()
        for ($d = 0; $d <= 6; $d++) {
            BusinessHour::create([
                'whatsapp_account_id' => $account->id,
                'day_of_week' => $d,
                'start_time' => '00:00:00',
                'end_time' => '24:00:00',
                'is_active' => true,
            ]);
        }

        $root = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Menu Utama V1',
            'body_template' => 'Halo Rajahemat!',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);

        app(AccountConfigPublisher::class)->publish($owner, $account);
        $account->refresh();

        return [$owner, $account, $root];
    }

    private function makeGateway(
        ?callable $onSendText = null,
        ?callable $onGetSession = null,
        ?callable $onStopSession = null,
        ?callable $onResolveLid = null,
    ): WahaGatewayInterface {
        return new class($onSendText, $onGetSession, $onStopSession, $onResolveLid) implements WahaGatewayInterface
        {
            public function __construct(
                private $onSendText,
                private $onGetSession,
                private $onStopSession,
                private $onResolveLid,
            ) {}

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, WhatsappAccount::STATUS_WORKING);
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return $this->onGetSession
                    ? ($this->onGetSession)($sessionName)
                    : new WahaSessionInfo($sessionName, WhatsappAccount::STATUS_WORKING, '628100000001@c.us', '+628100000001');
            }

            public function stopSession(string $sessionName): void
            {
                if ($this->onStopSession) {
                    ($this->onStopSession)($sessionName);
                }
            }

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                return $this->onSendText
                    ? ($this->onSendText)($sessionName, $chatId, $text)
                    : new WahaSendResult('waha_sent_'.uniqid());
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return new WahaSendResult('waha_img_'.uniqid());
            }

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return $this->onResolveLid ? ($this->onResolveLid)($sessionName, $lid) : null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };
    }

    public function test_r01_duplicate_webhook_saves_message_once_and_replies_once(): void
    {
        Queue::fake();
        config(['waha.webhook_hmac_secret' => 'reg_secret_r01']);
        [, $account] = $this->createReadyPublishedAccount();

        $payload = json_encode([
            'id' => 'evt_r01_dup',
            'event' => 'message',
            'session' => $account->waha_session_name,
            'payload' => [
                'id' => 'msg_r01_1',
                'from' => '6281234567890@c.us',
                'fromMe' => false,
                'body' => 'MENU',
                'timestamp' => now('UTC')->getTimestamp(),
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha512', $payload, 'reg_secret_r01');

        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => $sig,
        ], $payload)->assertOk();

        // Identical duplicate webhook -> 200 OK ignored, zero 2nd webhook row or job!
        $this->call('POST', '/internal/webhooks/waha', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => $sig,
        ], $payload)->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame(1, WebhookEvent::count());
        Queue::assertPushed(ProcessWahaEventJob::class, 1);

        // Execute the single queued ProcessWahaEventJob end-to-end -> exactly 1 inbound message & 1 bot reply!
        $dispatched = Queue::pushed(ProcessWahaEventJob::class)->first();
        $dispatched->handle(app(InboundEventHandler::class));

        $this->assertSame(1, Message::where('direction', Message::DIRECTION_INBOUND)->count());
        $this->assertSame(1, Message::where('sender_type', Message::SENDER_BOT)->count());
        Queue::assertPushed(SendBotReplyJob::class, 1);
    }

    public function test_r02_worker_timeout_and_stuck_crash_move_recipient_to_needs_review_with_zero_auto_retry(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        $c2 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628222222222@c.us', 'phone_e164' => '+628222222222']);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD]);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c2->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD]);

        $lifecycle = app(CampaignLifecycleService::class);
        $draft = $lifecycle->createDraft($owner, $account, [
            'name' => 'R02',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo R02',
            'audience_filter_snapshot' => ['all_opted_in' => true],
        ]);
        $camp = $lifecycle->confirm($owner, $draft, null, CarbonImmutable::now('UTC')->addHours(4));
        $camp->update(['status' => Campaign::STATUS_RUNNING]);

        // Timeout on c1 -> needs_review ($tries = 1)
        $job = new ProcessCampaignNextRecipientJob($camp->id);
        $this->assertSame(1, $job->tries);
        $job->handle(
            $this->makeGateway(onSendText: fn () => throw new WahaAmbiguousTimeoutException('Timeout')),
            app(PrivateMediaService::class),
            $lifecycle,
        );
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $camp->recipients()->where('contact_id', $c1->id)->first()->status);

        // Crash leaving c2 in processing > 90s -> sweeper moves to needs_review (never pending)
        $rec2 = $camp->recipients()->where('contact_id', $c2->id)->firstOrFail();
        $rec2->update(['status' => CampaignRecipient::STATUS_PROCESSING, 'claimed_at' => CarbonImmutable::now('UTC')->subSeconds(100)]);
        app(CampaignOrchestratorService::class)->tick(CarbonImmutable::now('UTC'));
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $rec2->fresh()->status);
    }

    public function test_r03_scheduler_restart_releases_due_scheduled_campaign_once_without_duplicate_recipients(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD]);

        $now = CarbonImmutable::now('UTC');
        $camp = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'R03 Scheduled',
            'status' => Campaign::STATUS_SCHEDULED,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo R03',
            'content_fingerprint' => hash('sha256', 'text|Promo R03|'),
            'scheduled_at' => $now->subMinutes(2),
            'expires_at' => $now->addHours(4),
            'confirmed_at' => $now->subHour(),
            'created_by_user_id' => $owner->id,
            'confirmed_by_user_id' => $owner->id,
            'total_recipients' => 1,
        ]);
        CampaignRecipient::create([
            'campaign_id' => $camp->id,
            'contact_id' => $c1->id,
            'target_chat_id_snapshot' => $c1->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
        ]);

        // Tick twice (simulating scheduler restart immediately after promoting)
        $orchestrator = app(CampaignOrchestratorService::class);
        $orchestrator->tick($now);
        $orchestrator->tick($now->addSeconds(5));

        $this->assertSame(Campaign::STATUS_RUNNING, $camp->fresh()->status);
        $this->assertSame(1, $camp->recipients()->count());
        Queue::assertPushed(ProcessCampaignNextRecipientJob::class, 1);
    }

    public function test_r04_session_disconnect_mid_campaign_pauses_recipient_and_campaign_without_auto_resume(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD]);

        $lifecycle = app(CampaignLifecycleService::class);
        $draft = $lifecycle->createDraft($owner, $account, [
            'name' => 'R04',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo R04',
            'audience_filter_snapshot' => ['all_opted_in' => true],
        ]);
        $camp = $lifecycle->confirm($owner, $draft, null, CarbonImmutable::now('UTC')->addHours(4));
        $camp->update(['status' => Campaign::STATUS_RUNNING]);

        // Disconnect session mid-campaign
        $account->update(['connection_status' => WhatsappAccount::STATUS_DISCONNECTED]);
        (new ProcessCampaignNextRecipientJob($camp->id))->handle($this->makeGateway(), app(PrivateMediaService::class), $lifecycle);

        $this->assertSame(Campaign::STATUS_PAUSED, $camp->fresh()->status);
        $this->assertSame('session_disconnected', $camp->fresh()->paused_reason);
        $this->assertSame(CampaignRecipient::STATUS_PAUSED, $camp->recipients()->first()->status);

        // Even after session reconnects, scheduler tick MUST NOT auto-resume paused campaign without Owner action!
        $account->update(['connection_status' => WhatsappAccount::STATUS_WORKING]);
        app(CampaignOrchestratorService::class)->tick(CarbonImmutable::now('UTC'));
        $this->assertSame(Campaign::STATUS_PAUSED, $camp->fresh()->status);
        Queue::assertNothingPushed();

        // Resuming after expires_at has elapsed MUST expire campaign and refuse resume!
        $camp->update(['expires_at' => CarbonImmutable::now('UTC')->subMinute()]);
        try {
            $lifecycle->resume($owner, $camp->fresh());
            $this->fail('Expected ValidationException when resuming past expires_at.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('campaign', $e->errors());
        }
        $this->assertSame(Campaign::STATUS_EXPIRED, $camp->fresh()->status);
    }

    public function test_r05_stop_command_from_lid_links_contact_opts_out_and_cancels_scheduled_recipients(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_CSV_IMPORT]);

        $lifecycle = app(CampaignLifecycleService::class);
        $draft = $lifecycle->createDraft($owner, $account, [
            'name' => 'R05',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo R05',
            'audience_filter_snapshot' => ['all_opted_in' => true],
        ]);
        $camp = $lifecycle->confirm($owner, $draft, CarbonImmutable::now('UTC')->addHour(), CarbonImmutable::now('UTC')->addHours(6));

        $this->app->instance(WahaGatewayInterface::class, $this->makeGateway(
            onResolveLid: fn (string $s, string $lid): WahaResolvedContact => new WahaResolvedContact(phoneE164: '+628111111111', chatId: '628111111111@c.us', lid: $lid),
        ));

        $now = CarbonImmutable::now('UTC');
        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'r05_lid_stop'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $now,
        ]);

        app(InboundEventHandler::class)->handle($wh->id, new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: $account->waha_session_name,
            dedupKey: $wh->dedup_key,
            providerMessageId: 'r05_stop_1',
            externalChatId: '888999@lid',
            externalLid: '888999@lid',
            phoneE164: null,
            fromMe: false,
            body: 'STOP',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $now,
            isIgnored: false,
            ignoreReason: null,
        ));

        $this->assertSame('888999@lid', $c1->fresh()->external_lid);
        $this->assertSame(ContactConsent::STATUS_OPTED_OUT, $c1->fresh()->consent->status);
        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $camp->recipients()->first()->status);
    }

    public function test_r06_admin_takeover_cancels_queued_bot_reply_before_waha_send(): void
    {
        [$owner, $account] = $this->createReadyPublishedAccount();
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id, 'mode' => Conversation::MODE_BOT, 'mode_version' => 1]);
        $botMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Balasan bot R06',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        app(InboxService::class)->takeover($owner, $conv);

        $calls = 0;
        (new SendBotReplyJob($botMsg->id, expectedModeVersion: 1))->handle(
            $this->makeGateway(onSendText: function () use (&$calls): WahaSendResult {
                $calls++;

                return new WahaSendResult('never');
            }),
        );

        $this->assertSame(0, $calls);
        $this->assertSame(Message::STATUS_CANCELLED, $botMsg->fresh()->delivery_status);
    }

    public function test_r07_concurrent_broadcast_workers_prevent_double_send_via_session_lock(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD]);

        $lifecycle = app(CampaignLifecycleService::class);
        $draft = $lifecycle->createDraft($owner, $account, [
            'name' => 'R07',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo R07',
            'audience_filter_snapshot' => ['all_opted_in' => true],
        ]);
        $camp = $lifecycle->confirm($owner, $draft, null, CarbonImmutable::now('UTC')->addHours(4));
        $camp->update(['status' => Campaign::STATUS_RUNNING]);

        $lock = Cache::lock("lock:broadcast_session:{$account->id}", 90);
        $this->assertTrue($lock->get());

        $calls = 0;
        try {
            (new ProcessCampaignNextRecipientJob($camp->id))->handle(
                $this->makeGateway(onSendText: function () use (&$calls): WahaSendResult {
                    $calls++;

                    return new WahaSendResult('never');
                }),
                app(PrivateMediaService::class),
                $lifecycle,
            );
        } finally {
            $lock->release();
        }

        $this->assertSame(0, $calls);
        $this->assertSame(CampaignRecipient::STATUS_PENDING, $camp->recipients()->first()->status);
    }

    public function test_r08_wrong_phone_qr_scan_triggers_identity_mismatch_stops_waha_and_blocks_ingest(): void
    {
        [, $account] = $this->createReadyPublishedAccount('cs_r08', '+628100000008');
        $stopped = false;

        $this->app->instance(WahaGatewayInterface::class, $this->makeGateway(
            onGetSession: fn (string $s): WahaSessionInfo => new WahaSessionInfo($s, WhatsappAccount::STATUS_WORKING, '628999999999@c.us', '+628999999999'),
            onStopSession: function () use (&$stopped): void {
                $stopped = true;
            },
        ));

        app(WhatsappAccountSessionService::class)->syncSessionStatus($account);
        $account->refresh();

        $this->assertTrue($stopped);
        $this->assertSame(WhatsappAccount::STATUS_IDENTITY_MISMATCH, $account->connection_status);
        $this->assertFalse($account->canSendOutbound());

        // Subsequent inbound message is blocked from Inbox ingestion
        $now = CarbonImmutable::now('UTC');
        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'r08_blocked'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $now,
        ]);

        $status = app(InboundEventHandler::class)->handle($wh->id, new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: $account->waha_session_name,
            dedupKey: $wh->dedup_key,
            providerMessageId: 'personal_chat_1',
            externalChatId: '6281234567890@c.us',
            externalLid: null,
            phoneE164: '+6281234567890',
            fromMe: false,
            body: 'Chat pribadi',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $now,
            isIgnored: false,
            ignoreReason: null,
        ));

        $this->assertSame(WebhookEvent::STATUS_IGNORED_IDENTITY_MISMATCH, $status);
        $this->assertSame(0, Message::count());
    }

    public function test_r09_stale_inbound_message_skips_auto_reply_but_still_processes_stop(): void
    {
        Queue::fake();
        [, $account] = $this->createReadyPublishedAccount();
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD]);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id, 'mode' => Conversation::MODE_BOT, 'mode_version' => 1]);

        $staleTime = CarbonImmutable::now('UTC')->subMinutes(30);
        $staleMenu = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'MENU',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $staleTime,
        ]);

        $engine = app(AutoReplyEngine::class);
        $this->assertSame('skipped_stale', $engine->evaluateAndQueue($account, $contact, $conv, $staleMenu)->stage);
        Queue::assertNothingPushed();

        $staleStop = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'STOP',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $staleTime,
        ]);
        $this->assertSame('opt_out', $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $staleStop)->stage);
        $this->assertSame(ContactConsent::STATUS_OPTED_OUT, $contact->fresh()->consent->status);
    }

    public function test_r10_unauthorized_admin_blocked_403_across_accounts_inbox_media_and_campaigns(): void
    {
        Storage::fake('private_media');
        $admin = User::factory()->admin()->create();
        [, $accA] = $this->createReadyPublishedAccount('cs_a', '+628100000011');
        [, $accB] = $this->createReadyPublishedAccount('cs_b', '+628100000022');
        $admin->assignedWhatsappAccounts()->attach($accA->id);

        $contactB = Contact::create(['whatsapp_account_id' => $accB->id, 'external_chat_id' => '628999999999@c.us']);
        $convB = Conversation::create(['whatsapp_account_id' => $accB->id, 'contact_id' => $contactB->id, 'mode' => Conversation::MODE_BOT, 'mode_version' => 1]);
        Storage::disk('private_media')->put('inbound/secret.png', 'png');
        $mediaB = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'inbound/secret.png',
            'mime_type' => 'image/png',
            'size_bytes' => 3,
            'sha256_hash' => hash('sha256', 'png'),
        ]);
        Message::create([
            'conversation_id' => $convB->id,
            'whatsapp_account_id' => $accB->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'media_asset_id' => $mediaB->id,
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);

        $this->actingAs($admin)->get("/inbox/{$convB->id}")->assertStatus(403);
        $this->actingAs($admin)->post("/inbox/{$convB->id}/messages", ['body' => 'Hack'])->assertStatus(403);
        $this->actingAs($admin)->get("/media/{$mediaB->id}")->assertStatus(403);
        $this->actingAs($admin)->get('/accounts')->assertStatus(403);
        $this->actingAs($admin)->get('/contacts')->assertStatus(403);
        $this->actingAs($admin)->get('/campaigns')->assertStatus(403);
        $this->actingAs($admin)->get('/health')->assertStatus(403);
        $this->actingAs($admin)->get('/audit-logs')->assertStatus(403);
    }

    public function test_r11_early_from_me_and_early_ack_merge_cleanly_without_unique_error_or_lost_ack(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id, 'mode' => Conversation::MODE_BOT, 'mode_version' => 1]);

        $now = CarbonImmutable::now('UTC');

        // 1. Early ACK arrives before message row exists -> ProcessWahaEventJob marks deferred_ack & releases for retry, then recovers on replay!
        $whAck = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'r11_early_ack'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $now,
        ]);
        $earlyAckEvent = new NormalizedWahaEvent(
            eventType: 'message.ack',
            sessionName: $account->waha_session_name,
            dedupKey: $whAck->dedup_key,
            providerMessageId: 'r11_delayed_msg_1',
            externalChatId: null,
            externalLid: null,
            phoneE164: null,
            fromMe: true,
            body: null,
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: 2,
            sessionStatus: null,
            providerTimestampUtc: $now,
            isIgnored: false,
            ignoreReason: null,
        );
        $ackJob = new ProcessWahaEventJob($whAck->id, $earlyAckEvent);
        $mockQueueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $mockQueueJob->shouldReceive('attempts')->andReturn(1);
        $mockQueueJob->shouldReceive('release')->once()->with(3);
        $ackJob->setJob($mockQueueJob);
        $ackJob->handle(app(InboundEventHandler::class));
        $this->assertSame(WebhookEvent::STATUS_DEFERRED_ACK, $whAck->fresh()->processing_status);

        // Once outbound message is saved, replaying the released job recovers ACK -> DELIVERED!
        $lateSavedMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Late saved',
            'provider_message_id' => 'r11_delayed_msg_1',
            'delivery_status' => Message::STATUS_SUBMITTED,
            'provider_timestamp' => $now,
        ]);
        $ackJob->handle(app(InboundEventHandler::class));
        $this->assertSame(WebhookEvent::STATUS_PROCESSED, $whAck->fresh()->processing_status);
        $this->assertSame(Message::STATUS_DELIVERED, $lateSavedMsg->fresh()->delivery_status);

        // 2. Early fromMe echo arrives before SendBotReplyJob returns -> merges without UNIQUE error
        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_SYSTEM_EXTERNAL,
            'body' => 'Halo R11',
            'provider_message_id' => 'r11_echo_id',
            'delivery_status' => Message::STATUS_DELIVERED,
            'ack_level' => 2,
            'provider_timestamp' => $now,
        ]);
        $botPending = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Halo R11',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => $now,
        ]);

        (new SendBotReplyJob($botPending->id, expectedModeVersion: 1))->handle(
            $this->makeGateway(onSendText: fn (): WahaSendResult => new WahaSendResult('r11_echo_id')),
        );
        $this->assertSame(1, Message::where('provider_message_id', 'r11_echo_id')->count());
        $this->assertSame(Message::STATUS_DELIVERED, $botPending->fresh()->delivery_status);
    }

    public function test_r12_draft_config_edits_never_affect_live_published_snapshot_until_published(): void
    {
        Queue::fake();
        [, $account, $root] = $this->createReadyPublishedAccount();

        // Edit draft menu title WITHOUT clicking Publish
        $root->update(['title' => 'Draf Belum Terbit']);

        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id, 'mode' => Conversation::MODE_BOT, 'mode_version' => 1]);
        $inbound = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'MENU',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);

        $decision = app(AutoReplyEngine::class)->evaluateAndQueue($account, $contact, $conv, $inbound);
        $botBody = (string) Message::findOrFail($decision->outboundMessageId)->body;

        $this->assertStringContainsString('Menu Utama V1', $botBody);
        $this->assertStringNotContainsString('Draf Belum Terbit', $botBody);
    }

    public function test_post_restore_lock_blocks_outbound_even_after_waha_health_sync(): void
    {
        Queue::fake();
        [$owner, $account] = $this->createReadyPublishedAccount();
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id, 'mode' => Conversation::MODE_BOT, 'mode_version' => 1]);

        $this->artisan('app:post-restore-lock')->assertExitCode(0);

        // Even after 5-minute WAHA health sync sees WORKING with matching phone, account stays locked!
        $this->app->instance(WahaGatewayInterface::class, $this->makeGateway());
        $this->artisan('waha:sync-health')->assertExitCode(0);

        $account->refresh();
        $this->assertTrue($account->requires_manual_verification);
        $this->assertFalse($account->canSendOutbound());

        // Auto-reply stays silent while locked
        $inbound = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'MENU',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);
        $decision = app(AutoReplyEngine::class)->evaluateAndQueue($account, $contact, $conv, $inbound);
        $this->assertSame('skipped_account_not_ready', $decision->stage);
        Queue::assertNothingPushed();

        // Owner verifies & activates -> outbound resumes
        app(WhatsappAccountSessionService::class)->confirmAndActivate($owner, $account);
        $this->assertTrue($account->fresh()->canSendOutbound());
    }
}

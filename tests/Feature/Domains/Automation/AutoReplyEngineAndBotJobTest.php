<?php

namespace Tests\Feature\Domains\Automation;

use App\Domains\Automation\Contracts\OptOutCommandHandlerInterface;
use App\Domains\Automation\Jobs\SendBotReplyJob;
use App\Domains\Automation\Services\AccountConfigPublisher;
use App\Domains\Automation\Services\AutoReplyEngine;
use App\Domains\Inbox\Services\InboundEventHandler;
use App\Domains\Inbox\Services\InboxService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Models\BusinessHour;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class AutoReplyEngineAndBotJobTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedAccount(): array
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'stale_message_minutes' => 15,
            'fallback_repeat_limit' => 2,
        ]);

        // Open Mon-Fri 09:00-17:00 WIB
        for ($d = 1; $d <= 5; $d++) {
            BusinessHour::create([
                'whatsapp_account_id' => $account->id,
                'day_of_week' => $d,
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'is_active' => true,
            ]);
        }

        MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Menu Utama',
            'body_template' => 'Halo Rajahemat!',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);

        app(AccountConfigPublisher::class)->publish($owner, $account);
        $account->refresh();

        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);

        return [$owner, $account, $contact, $conv];
    }

    public function test_stale_inbound_message_skips_auto_reply_but_still_processes_stop_command(): void
    {
        Queue::fake();
        [, $account, $contact, $conv] = $this->createPublishedAccount();

        $optOutCalled = 0;
        $this->app->instance(OptOutCommandHandlerInterface::class, new class($optOutCalled) implements OptOutCommandHandlerInterface
        {
            public function __construct(public int &$calls) {}

            public function handleOptOut(WhatsappAccount $account, Contact $contact, Message $inboundMessage): ?string
            {
                $this->calls++;

                return 'Anda telah berhenti menerima pesan promosi.';
            }
        });

        // Freeze time to Monday 10:00 WIB (open hours)
        $nowUtc = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($nowUtc);
        \Illuminate\Support\Carbon::setTestNow($nowUtc);

        $staleMenu = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'MENU',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $nowUtc->subMinutes(20),
        ]);

        $engine = app(AutoReplyEngine::class);
        $d1 = $engine->evaluateAndQueue($account, $contact, $conv, $staleMenu);
        $this->assertSame('skipped_stale', $d1->stage);
        Queue::assertNothingPushed();

        // Stale STOP must STILL process Stage 2 opt-out!
        $staleStop = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'STOP!',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $nowUtc->subMinutes(20),
        ]);
        $d2 = $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $staleStop);
        $this->assertSame('opt_out', $d2->stage);
        $this->assertSame(1, $optOutCalled);
        Queue::assertPushedOn('inbound', SendBotReplyJob::class);

        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_closed_notice_sent_once_per_continuous_closed_window_and_admin_mode_silences_bot(): void
    {
        Queue::fake();
        [, $account, $contact, $conv] = $this->createPublishedAccount();
        $engine = app(AutoReplyEngine::class);

        // Saturday 10:00 WIB (closed weekend)
        $satUtc = CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($satUtc);
        \Illuminate\Support\Carbon::setTestNow($satUtc);

        $m1 = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Halo',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $satUtc,
        ]);
        $engine->evaluateAndQueue($account, $contact, $conv, $m1);
        Queue::assertPushed(SendBotReplyJob::class, 1);

        // Sunday 12:00 WIB (same continuous weekend closed window) -> NO 2nd closed notice
        $sunUtc = CarbonImmutable::parse('2026-12-06 12:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($sunUtc);
        \Illuminate\Support\Carbon::setTestNow($sunUtc);

        $m2 = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Halo lagi',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $sunUtc,
        ]);
        $d2 = $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $m2);
        $this->assertSame('closed_already_notified', $d2->stage);
        Queue::assertPushed(SendBotReplyJob::class, 1);

        // Admin mode silences bot even during open hours
        $monUtc = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($monUtc);
        \Illuminate\Support\Carbon::setTestNow($monUtc);

        $conv->update(['mode' => Conversation::MODE_ADMIN]);
        $m3 = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'MENU',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $monUtc,
        ]);
        $d3 = $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $m3);
        $this->assertSame('skipped_admin_mode', $d3->stage);
        Queue::assertPushed(SendBotReplyJob::class, 1);

        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_fallback_stops_repeating_after_limit_within_30_minutes_and_resets_on_valid_command(): void
    {
        Queue::fake();
        [, $account, $contact, $conv] = $this->createPublishedAccount();
        $engine = app(AutoReplyEngine::class);

        $monUtc = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($monUtc);
        \Illuminate\Support\Carbon::setTestNow($monUtc);

        // 1st unrecognized + 2nd captionless image -> both dispatch fallback (limit = 2)
        $m1 = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => 'asdfg', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc]);
        $m2 = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => null, 'media_placeholder' => '[Media: sticker]', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc->addMinute()]);
        $m3 = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => 'xyz', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc->addMinutes(2)]);

        $this->assertSame('fallback', $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $m1)->stage);
        $this->assertSame('fallback', $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $m2)->stage);
        $this->assertSame('fallback_suppressed', $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $m3)->stage);
        Queue::assertPushed(SendBotReplyJob::class, 2);

        // Valid command MENU resets consecutive_fallback_count -> 0
        $m4 = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => 'MENU', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc->addMinutes(3)]);
        $this->assertSame('menu', $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $m4)->stage);
        $this->assertSame(0, $conv->fresh()->consecutive_fallback_count);
        Queue::assertPushed(SendBotReplyJob::class, 3);

        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_send_bot_reply_job_cancels_send_if_admin_took_over_while_job_was_queued(): void
    {
        [$owner, $account, , $conv] = $this->createPublishedAccount();

        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Halo kak saya mau pesan',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC')->subSecond(),
            'created_at' => now('UTC')->subSecond(),
        ]);

        $botMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Balasan bot tertunda',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);
        $conv->update([
            'last_message_at' => now('UTC'),
            'last_message_preview' => 'Balasan bot tertunda',
        ]);

        // Admin takes over while job is sitting in queue (R-06)
        app(InboxService::class)->takeover($owner, $conv);

        $sendCalls = 0;
        $fakeGateway = new class($sendCalls) implements WahaGatewayInterface
        {
            public function __construct(public int &$calls) {}

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                $this->calls++;

                return new WahaSendResult('should_not_be_called');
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

        $job = new SendBotReplyJob($botMsg->id, expectedModeVersion: 1, allowInAdminMode: false);
        $this->assertSame(1, $job->tries);
        $job->handle($fakeGateway);

        $this->assertSame(0, $sendCalls);
        $this->assertSame(Message::STATUS_CANCELLED, $botMsg->fresh()->delivery_status);
        $this->assertSame('Halo kak saya mau pesan', $conv->fresh()->last_message_preview);
    }

    public function test_from_me_outbound_echo_never_triggers_auto_reply_end_to_end(): void
    {
        Queue::fake();
        [, $account] = $this->createPublishedAccount();

        $monUtc = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($monUtc);
        \Illuminate\Support\Carbon::setTestNow($monUtc);

        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message.any',
            'dedup_key' => hash('sha256', 'echo_from_me_1'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $monUtc,
        ]);

        $echo = new NormalizedWahaEvent(
            eventType: 'message.any',
            sessionName: $account->waha_session_name,
            dedupKey: $wh->dedup_key,
            providerMessageId: 'echo_1',
            externalChatId: '6281234567890@c.us',
            externalLid: null,
            phoneE164: '+6281234567890',
            fromMe: true,
            body: 'MENU',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $monUtc,
            isIgnored: false,
            ignoreReason: null,
        );

        app(InboundEventHandler::class)->handle($wh->id, $echo);
        Queue::assertNothingPushed();

        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_engine_handles_invalid_numeric_option_stage6_keyword_and_allow_in_admin_mode(): void
    {
        Queue::fake();
        [$owner, $account, $contact, $conv] = $this->createPublishedAccount();
        $root = MenuNode::where('whatsapp_account_id', $account->id)->where('is_root', true)->firstOrFail();

        MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'parent_id' => $root->id,
            'option_key' => '1',
            'title' => 'Info Promo',
            'body_template' => 'Diskon 50%',
            'action_type' => MenuNode::ACTION_STATIC_REPLY,
            'is_active' => true,
        ]);

        KeywordRule::create([
            'whatsapp_account_id' => $account->id,
            'normalized_keyword' => 'ongkir',
            'match_type' => KeywordRule::MATCH_CONTAINS,
            'priority' => 10,
            'action_type' => KeywordRule::ACTION_STATIC_REPLY,
            'response_text' => 'Gratis ongkir seluruh Jawa.',
            'is_active' => true,
        ]);

        app(AccountConfigPublisher::class)->publish($owner, $account);
        $account->refresh();

        $monUtc = CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Jakarta')->utc();
        CarbonImmutable::setTestNow($monUtc);
        \Illuminate\Support\Carbon::setTestNow($monUtc);

        $engine = app(AutoReplyEngine::class);

        // Enter root menu first
        $mMenu = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => 'MENU', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc]);
        $this->assertSame('menu', $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $mMenu)->stage);
        $this->assertSame($root->id, $conv->fresh()->current_menu_node_id);

        // Invalid numeric choice '99' inside active menu -> counts toward fallback & reprints active menu
        $mBadNum = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => '99', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc->addSeconds(10)]);
        $badDecision = $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $mBadNum);
        $this->assertSame('fallback', $badDecision->stage);
        $this->assertSame(1, $conv->fresh()->consecutive_fallback_count);
        $this->assertStringContainsString('1. Info Promo', (string) Message::find($badDecision->outboundMessageId)->body);

        // Stage 6 keyword match resets fallback count and replies with keyword text
        $mKw = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => 'kak berapa ongkir ke bandung?', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc->addSeconds(20)]);
        $kwDecision = $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $mKw);
        $this->assertSame('keyword', $kwDecision->stage);
        $this->assertSame(0, $conv->fresh()->consecutive_fallback_count);
        $this->assertSame('Gratis ongkir seluruh Jawa.', Message::find($kwDecision->outboundMessageId)->body);

        // ADMIN command hands off to admin mode and queues job with allowInAdminMode = true
        $mAdmin = Message::create(['conversation_id' => $conv->id, 'whatsapp_account_id' => $account->id, 'direction' => Message::DIRECTION_INBOUND, 'sender_type' => Message::SENDER_CUSTOMER, 'body' => 'ADMIN', 'delivery_status' => Message::STATUS_DELIVERED, 'provider_timestamp' => $monUtc->addSeconds(30)]);
        $handoffDecision = $engine->evaluateAndQueue($account, $contact, $conv->fresh(), $mAdmin);
        $this->assertSame('handoff_admin', $handoffDecision->stage);
        $this->assertSame(Conversation::MODE_ADMIN, $conv->fresh()->mode);
        Queue::assertPushed(SendBotReplyJob::class, fn (SendBotReplyJob $job): bool => $job->messageId === $handoffDecision->outboundMessageId && $job->allowInAdminMode === true);

        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_send_bot_reply_job_merges_early_echo_handles_ambiguous_timeout_failed_and_allow_in_admin_mode(): void
    {
        [, $account, , $conv] = $this->createPublishedAccount();
        $conv->update(['mode' => Conversation::MODE_ADMIN, 'mode_version' => 2]);

        // Pre-insert early-arriving fromMe webhook echo (R-11)
        $earlyEcho = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_SYSTEM_EXTERNAL,
            'body' => 'Konfirmasi handoff admin',
            'provider_message_id' => 'waha_early_999',
            'delivery_status' => Message::STATUS_DELIVERED,
            'ack_level' => 2,
            'provider_timestamp' => now('UTC'),
        ]);

        $botMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Konfirmasi handoff admin',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        $gateway = new class implements WahaGatewayInterface
        {
            public bool $throwTimeout = false;

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                if ($this->throwTimeout) {
                    throw new WahaAmbiguousTimeoutException('Read timeout');
                }

                return new WahaSendResult('waha_early_999');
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

        // allowInAdminMode: true sends even in MODE_ADMIN and merges early echo (R-11)
        (new SendBotReplyJob($botMsg->id, expectedModeVersion: 2, allowInAdminMode: true))->handle($gateway);
        $botMsg->refresh();
        $this->assertSame('waha_early_999', $botMsg->provider_message_id);
        $this->assertSame(Message::STATUS_DELIVERED, $botMsg->delivery_status);
        $this->assertSame(2, $botMsg->ack_level);
        $this->assertDatabaseMissing('messages', ['id' => $earlyEcho->id]);

        // Ambiguous timeout -> STATUS_NEEDS_REVIEW
        $timeoutMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Pesan timeout',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);
        $gateway->throwTimeout = true;
        (new SendBotReplyJob($timeoutMsg->id, expectedModeVersion: 2, allowInAdminMode: true))->handle($gateway);
        $timeoutMsg->refresh();
        $this->assertSame(Message::STATUS_NEEDS_REVIEW, $timeoutMsg->delivery_status);
        $this->assertSame('AMBIGUOUS_TIMEOUT', $timeoutMsg->error_code);

        // failed() hook marks pending message as FAILED (WORKER_EXCEPTION)
        $failedMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_BOT,
            'body' => 'Pesan gagal worker',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);
        (new SendBotReplyJob($failedMsg->id, expectedModeVersion: 2, allowInAdminMode: true))->failed(new RuntimeException('Worker crash'));
        $failedMsg->refresh();
        $this->assertSame(Message::STATUS_FAILED, $failedMsg->delivery_status);
        $this->assertSame('WORKER_EXCEPTION', $failedMsg->error_code);
    }

    public function test_inbound_event_handler_does_not_deadlock_lock_when_queue_connection_is_sync(): void
    {
        config(['queue.default' => 'sync']);
        [, $account] = $this->createPublishedAccount();

        $sentTexts = [];
        $this->app->instance(WahaGatewayInterface::class, new class($sentTexts) implements WahaGatewayInterface
        {
            public function __construct(public array &$sent) {}

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                $this->sent[] = $text;

                return new WahaSendResult('sync_sent_1');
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

        $nowUtc = CarbonImmutable::now('UTC');
        // Ensure account is open 24/7 so we never freeze Carbon::now() (which Lock::block() relies on)
        $account->businessHours()->delete();
        for ($d = 0; $d <= 6; $d++) {
            BusinessHour::create([
                'whatsapp_account_id' => $account->id,
                'day_of_week' => $d,
                'start_time' => '00:00:00',
                'end_time' => '24:00:00',
                'is_active' => true,
            ]);
        }
        $owner = User::factory()->owner()->create();
        app(AccountConfigPublisher::class)->publish($owner, $account);
        $account->refresh();

        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'sync_queue_reentrancy_test'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $nowUtc,
        ]);

        $inbound = new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: $account->waha_session_name,
            dedupKey: $wh->dedup_key,
            providerMessageId: 'cust_sync_1',
            externalChatId: '6281234567890@c.us',
            externalLid: null,
            phoneE164: '+6281234567890',
            fromMe: false,
            body: 'MENU',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $nowUtc,
            isIgnored: false,
            ignoreReason: null,
        );

        // Must complete cleanly without LockTimeoutException even on sync queue!
        app(InboundEventHandler::class)->handle($wh->id, $inbound);

        $this->assertCount(1, $sentTexts);
        $this->assertStringContainsString('Menu Utama', $sentTexts[0]);
        $this->assertDatabaseHas('messages', [
            'provider_message_id' => 'sync_sent_1',
            'delivery_status' => Message::STATUS_SUBMITTED,
        ]);
    }
}

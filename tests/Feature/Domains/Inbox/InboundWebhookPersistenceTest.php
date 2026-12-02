<?php

namespace Tests\Feature\Domains\Inbox;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Jobs\ProcessWahaEventJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboundWebhookPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbound_customer_message_creates_contact_conversation_message_and_increments_unread(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $event = new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: 'rajahemat_cs_1',
            dedupKey: hash('sha256', 'msg|rajahemat_cs_1|in_1'),
            providerMessageId: 'in_1',
            externalChatId: '6281234567890@c.us',
            externalLid: null,
            phoneE164: '+6281234567890',
            fromMe: false,
            body: 'Halo mau tanya produk',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: CarbonImmutable::now('UTC'),
            isIgnored: false,
            ignoreReason: null,
        );

        $webhook = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => $event->dedupKey,
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);

        (new ProcessWahaEventJob($webhook->id, $event))->handle(app(\App\Domains\Inbox\Services\InboundEventHandler::class));

        $contact = Contact::firstOrFail();
        $this->assertSame('6281234567890@c.us', $contact->external_chat_id);
        $this->assertSame('+6281234567890', $contact->phone_e164);

        $conversation = Conversation::firstOrFail();
        $this->assertSame(Conversation::MODE_BOT, $conversation->mode);
        $this->assertSame(1, $conversation->unread_count);
        $this->assertSame('Halo mau tanya produk', $conversation->last_message_preview);

        $message = Message::firstOrFail();
        $this->assertSame(Message::DIRECTION_INBOUND, $message->direction);
        $this->assertSame(Message::SENDER_CUSTOMER, $message->sender_type);
        $this->assertSame('in_1', $message->provider_message_id);

        $this->assertSame(WebhookEvent::STATUS_PROCESSED, $webhook->fresh()->processing_status);
    }

    public function test_lid_inbound_message_links_to_existing_contact_by_resolved_phone_e164(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
        ]);

        $existing = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);

        $this->bindFakeGateway(resolvedLid: new WahaResolvedContact('104928@lid', '+6281234567890', '6281234567890@c.us'));

        $event = new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: 'rajahemat_cs_1',
            dedupKey: hash('sha256', 'msg|rajahemat_cs_1|lid_1'),
            providerMessageId: 'lid_1',
            externalChatId: '104928@lid',
            externalLid: '104928@lid',
            phoneE164: null,
            fromMe: false,
            body: 'STOP',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: CarbonImmutable::now('UTC'),
            isIgnored: false,
            ignoreReason: null,
        );

        $webhook = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => $event->dedupKey,
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);

        (new ProcessWahaEventJob($webhook->id, $event))->handle(app(\App\Domains\Inbox\Services\InboundEventHandler::class));

        $this->assertSame(1, Contact::count());
        $this->assertSame('104928@lid', $existing->fresh()->external_lid);

        // Now test unresolved @lid marks identity_needs_review = true
        $this->bindFakeGateway(resolvedLid: null);

        $event2 = new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: 'rajahemat_cs_1',
            dedupKey: hash('sha256', 'msg|rajahemat_cs_1|lid_2'),
            providerMessageId: 'lid_2',
            externalChatId: '999999@lid',
            externalLid: '999999@lid',
            phoneE164: null,
            fromMe: false,
            body: 'Halo',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: CarbonImmutable::now('UTC'),
            isIgnored: false,
            ignoreReason: null,
        );

        $webhook2 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => $event2->dedupKey,
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);

        (new ProcessWahaEventJob($webhook2->id, $event2))->handle(app(\App\Domains\Inbox\Services\InboundEventHandler::class));

        $unresolved = Contact::where('external_lid', '999999@lid')->firstOrFail();
        $this->assertTrue($unresolved->identity_needs_review);
    }

    public function test_from_me_external_message_saves_as_system_external_without_duplicating_known_outbound_id(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'rajahemat_cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111@c.us',
            'phone_e164' => '+628111',
        ]);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
        ]);

        // Existing admin message
        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Dari dashboard',
            'provider_message_id' => 'known_out_1',
            'delivery_status' => Message::STATUS_SUBMITTED,
            'provider_timestamp' => now('UTC'),
        ]);

        // Webhook echo for known_out_1 must NOT overwrite sender_type
        $echoEvent = new NormalizedWahaEvent(
            eventType: 'message.any',
            sessionName: 'rajahemat_cs_1',
            dedupKey: hash('sha256', 'msg|rajahemat_cs_1|known_out_1'),
            providerMessageId: 'known_out_1',
            externalChatId: '628111@c.us',
            externalLid: null,
            phoneE164: '+628111',
            fromMe: true,
            body: 'Dari dashboard',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: CarbonImmutable::now('UTC'),
            isIgnored: false,
            ignoreReason: null,
        );
        $wh1 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.any',
            'dedup_key' => $echoEvent->dedupKey,
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        (new ProcessWahaEventJob($wh1->id, $echoEvent))->handle(app(\App\Domains\Inbox\Services\InboundEventHandler::class));

        $this->assertSame(1, Message::where('provider_message_id', 'known_out_1')->count());
        $this->assertSame(Message::SENDER_ADMIN, Message::where('provider_message_id', 'known_out_1')->value('sender_type'));

        // Unknown fromMe message (sent from phone) saves as system_external
        $phoneEvent = new NormalizedWahaEvent(
            eventType: 'message.any',
            sessionName: 'rajahemat_cs_1',
            dedupKey: hash('sha256', 'msg|rajahemat_cs_1|hp_out_2'),
            providerMessageId: 'hp_out_2',
            externalChatId: '628111@c.us',
            externalLid: null,
            phoneE164: '+628111',
            fromMe: true,
            body: 'Dari HP langsung',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: CarbonImmutable::now('UTC'),
            isIgnored: false,
            ignoreReason: null,
        );
        $wh2 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.any',
            'dedup_key' => $phoneEvent->dedupKey,
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        (new ProcessWahaEventJob($wh2->id, $phoneEvent))->handle(app(\App\Domains\Inbox\Services\InboundEventHandler::class));

        $hpMsg = Message::where('provider_message_id', 'hp_out_2')->firstOrFail();
        $this->assertSame(Message::SENDER_SYSTEM_EXTERNAL, $hpMsg->sender_type);
        $this->assertSame(Message::DIRECTION_OUTBOUND, $hpMsg->direction);
    }

    public function test_message_ack_upgrades_delivery_status_monotonically_and_defers_early_unmatched_ack(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'rajahemat_cs_1']);
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111@c.us', 'phone_e164' => '+628111']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id]);
        $msg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Halo',
            'provider_message_id' => 'out_ack_1',
            'delivery_status' => Message::STATUS_SUBMITTED,
            'provider_timestamp' => now('UTC'),
        ]);

        $handler = app(\App\Domains\Inbox\Services\InboundEventHandler::class);

        // ACK 3 (read)
        $whRead = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_3'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $readEvent = new NormalizedWahaEvent('message.ack', 'rajahemat_cs_1', $whRead->dedup_key, 'out_ack_1', '628111@c.us', null, '+628111', true, null, false, null, null, 3, null, CarbonImmutable::now('UTC'), false, null);
        $handler->handle($whRead->id, $readEvent);
        $this->assertSame(Message::STATUS_READ, $msg->fresh()->delivery_status);
        $this->assertSame(3, $msg->fresh()->ack_level);

        // Stale ACK 2 (delivered) must NOT downgrade read back to delivered
        $whDeliv = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_2'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $delivEvent = new NormalizedWahaEvent('message.ack', 'rajahemat_cs_1', $whDeliv->dedup_key, 'out_ack_1', '628111@c.us', null, '+628111', true, null, false, null, null, 2, null, CarbonImmutable::now('UTC'), false, null);
        $handler->handle($whDeliv->id, $delivEvent);
        $this->assertSame(Message::STATUS_READ, $msg->fresh()->delivery_status);

        // Early ACK for not-yet-committed provider_message_id -> deferred_ack
        $whEarly = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_early'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $earlyEvent = new NormalizedWahaEvent('message.ack', 'rajahemat_cs_1', $whEarly->dedup_key, 'not_committed_yet', '628111@c.us', null, '+628111', true, null, false, null, null, 2, null, CarbonImmutable::now('UTC'), false, null);
        $outcome = $handler->handle($whEarly->id, $earlyEvent);
        $this->assertSame(WebhookEvent::STATUS_DEFERRED_ACK, $outcome);
        $this->assertSame(WebhookEvent::STATUS_DEFERRED_ACK, $whEarly->fresh()->processing_status);
    }

    public function test_session_status_working_webhook_triggers_identity_check_without_clearing_manual_verification(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'expected_phone_e164' => '+628110001',
            'requires_manual_verification' => true,
            'connection_status' => WhatsappAccount::STATUS_SCAN_QR,
        ]);

        $this->bindFakeGateway(sessionPhone: '+628110001');

        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'session.status',
            'dedup_key' => hash('sha256', 'st_working'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $statusEvent = new NormalizedWahaEvent('session.status', 'rajahemat_cs_1', $wh->dedup_key, null, null, null, null, false, null, false, null, null, null, 'working', CarbonImmutable::now('UTC'), false, null);

        app(\App\Domains\Inbox\Services\InboundEventHandler::class)->handle($wh->id, $statusEvent);

        $account->refresh();
        $this->assertSame(WhatsappAccount::STATUS_WORKING, $account->connection_status);
        $this->assertTrue($account->requires_manual_verification);
    }

    public function test_ack_zero_pending_never_marks_message_failed_and_only_negative_ack_marks_failed(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'rajahemat_cs_1']);
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111@c.us', 'phone_e164' => '+628111']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id]);
        $msg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Halo',
            'provider_message_id' => 'ack_zero_test',
            'delivery_status' => Message::STATUS_SUBMITTED,
            'provider_timestamp' => now('UTC'),
        ]);

        $handler = app(\App\Domains\Inbox\Services\InboundEventHandler::class);

        // WAHA ack = 0 means PENDING, must NOT mark message as failed
        $whZero = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_zero'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $zeroEvent = new NormalizedWahaEvent('message.ack', 'rajahemat_cs_1', $whZero->dedup_key, 'ack_zero_test', '628111@c.us', null, '+628111', true, null, false, null, null, 0, null, CarbonImmutable::now('UTC'), false, null);
        $handler->handle($whZero->id, $zeroEvent);
        $this->assertSame(Message::STATUS_SUBMITTED, $msg->fresh()->delivery_status);

        // WAHA ack = -1 means ERROR -> marks submitted message failed
        $whNeg = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_neg'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $negEvent = new NormalizedWahaEvent('message.ack', 'rajahemat_cs_1', $whNeg->dedup_key, 'ack_zero_test', '628111@c.us', null, '+628111', true, null, false, null, null, -1, null, CarbonImmutable::now('UTC'), false, null);
        $handler->handle($whNeg->id, $negEvent);
        $this->assertSame(Message::STATUS_FAILED, $msg->fresh()->delivery_status);
    }

    public function test_session_status_working_webhook_does_not_force_working_when_waha_sync_throws(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'expected_phone_e164' => '+628110001',
            'requires_manual_verification' => false,
            'connection_status' => WhatsappAccount::STATUS_SCAN_QR,
        ]);

        $this->app->instance(WahaGatewayInterface::class, new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                throw new \RuntimeException('WAHA unreachable');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                throw new \RuntimeException('WAHA timeout');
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

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        });

        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'session.status',
            'dedup_key' => hash('sha256', 'st_working_fail'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        $statusEvent = new NormalizedWahaEvent('session.status', 'rajahemat_cs_1', $wh->dedup_key, null, null, null, null, false, null, false, null, null, null, 'working', CarbonImmutable::now('UTC'), false, null);

        try {
            app(\App\Domains\Inbox\Services\InboundEventHandler::class)->handle($wh->id, $statusEvent);
        } catch (\Throwable) {
            // Re-throwing for queue retry is expected.
        }

        $this->assertSame(WhatsappAccount::STATUS_SCAN_QR, $account->fresh()->connection_status);
    }

    private function bindFakeGateway(?WahaResolvedContact $resolvedLid = null, string $sessionPhone = '+628110001'): void
    {
        $this->app->instance(WahaGatewayInterface::class, new class($resolvedLid, $sessionPhone) implements WahaGatewayInterface
        {
            public function __construct(
                private readonly ?WahaResolvedContact $resolvedLid,
                private readonly string $sessionPhone,
            ) {}

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return $this->getSession($sessionName);
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working', ltrim($this->sessionPhone, '+').'@c.us', $this->sessionPhone);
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

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return $this->resolvedLid;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        });
    }
}

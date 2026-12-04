<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Domains\Campaigns\Services\CampaignLifecycleService;
use App\Domains\Inbox\Services\InboundEventHandler;
use App\Domains\Media\Services\PrivateMediaService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CampaignExecutionAndAckTest extends TestCase
{
    use RefreshDatabase;

    private function createRunningCampaign(string $contentType = Campaign::CONTENT_TEXT, ?UploadedFile $image = null): array
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'broadcast_delay_min_sec' => 4,
            'broadcast_delay_max_sec' => 12,
            'broadcast_window_start' => '00:00:00',
            'broadcast_window_end' => '24:00:00',
        ]);

        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111', 'tags' => ['vip']]);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_CSV_IMPORT]);

        $c2 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628222222222@c.us', 'phone_e164' => '+628222222222', 'tags' => ['vip']]);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c2->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_CSV_IMPORT]);

        $lifecycle = app(CampaignLifecycleService::class);
        $draft = $lifecycle->createDraft($owner, $account, [
            'name' => 'Promo Test',
            'content_type' => $contentType,
            'body_snapshot' => 'Promo spesial hari ini!',
            'audience_filter_snapshot' => ['tags' => ['vip']],
        ], $image);

        $camp = $lifecycle->confirm($owner, $draft, null, CarbonImmutable::now('UTC')->addHours(6));
        $camp->update(['status' => Campaign::STATUS_RUNNING, 'started_at' => now('UTC')]);

        return [$owner, $account, $camp->fresh(), $c1, $c2];
    }

    private function fakeGateway(callable $onSend): WahaGatewayInterface
    {
        return new class($onSend) implements WahaGatewayInterface
        {
            public function __construct(private $cb) {}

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
                return ($this->cb)('text', $sessionName, $chatId, $text, null);
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return ($this->cb)('image', $sessionName, $chatId, $caption, $mimeType);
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
    }

    public function test_sends_image_campaign_merges_r11_early_echo_preserves_inbox_order_and_self_chains_on_broadcast(): void
    {
        Queue::fake();
        Storage::fake('private_media');
        $png = UploadedFile::fake()->image('promo.png', 100, 100);
        [, $account, $camp, $c1] = $this->createRunningCampaign(Campaign::CONTENT_IMAGE, $png);

        // Pre-existing active inbox conversation for c1 (MUST NOT be bumped by campaign!)
        $oldTs = CarbonImmutable::now('UTC')->subHours(2);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $c1->id,
            'mode' => Conversation::MODE_ADMIN,
            'mode_version' => 2,
            'last_message_at' => $oldTs,
            'last_message_preview' => 'Pertanyaan asli pelanggan',
            'unread_count' => 1,
        ]);

        // Pre-insert early fromMe echo (R-11)
        $earlyEcho = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_SYSTEM_EXTERNAL,
            'body' => 'Promo spesial hari ini!',
            'provider_message_id' => 'camp_waha_img_1',
            'delivery_status' => Message::STATUS_DELIVERED,
            'ack_level' => 2,
            'provider_timestamp' => now('UTC'),
        ]);

        $sentKinds = [];
        $gateway = $this->fakeGateway(function (string $kind, string $session, string $chatId, ?string $body, ?string $mime) use (&$sentKinds): WahaSendResult {
            $sentKinds[] = [$kind, $chatId, $mime];

            return new WahaSendResult('camp_waha_img_1');
        });

        $job = new ProcessCampaignNextRecipientJob($camp->id);
        $this->assertSame(1, $job->tries);
        $job->handle($gateway, app(PrivateMediaService::class), app(CampaignLifecycleService::class));

        $rec1 = $camp->recipients()->where('contact_id', $c1->id)->firstOrFail();
        $this->assertSame(CampaignRecipient::STATUS_CONFIRMED, $rec1->status);
        $this->assertSame('camp_waha_img_1', $rec1->provider_message_id);
        $this->assertSame(1, $rec1->attempt_count);
        $this->assertSame('image', $sentKinds[0][0]);

        // Early echo merged cleanly into campaign message (no duplicate row)
        $this->assertSame(1, Message::where('provider_message_id', 'camp_waha_img_1')->count());
        $mergedMsg = Message::where('provider_message_id', 'camp_waha_img_1')->firstOrFail();
        $this->assertSame(Message::SENDER_CAMPAIGN, $mergedMsg->sender_type);
        $this->assertSame($rec1->id, $mergedMsg->campaign_recipient_id);
        $this->assertSame($earlyEcho->id, $mergedMsg->id);

        // Inbox conversation last_message_at, preview, and unread_count MUST remain untouched!
        $conv->refresh();
        $this->assertSame($oldTs->getTimestamp(), $conv->last_message_at->getTimestamp());
        $this->assertSame('Pertanyaan asli pelanggan', $conv->last_message_preview);
        $this->assertSame(1, $conv->unread_count);

        // Next job self-chained onto broadcast queue
        Queue::assertPushedOn('broadcast', ProcessCampaignNextRecipientJob::class);
    }

    public function test_r11_early_echo_via_inbound_handler_restores_inbox_preview_and_clears_media_placeholder(): void
    {
        Queue::fake();
        Storage::fake('private_media');
        $png = UploadedFile::fake()->image('promo.png', 100, 100);
        [, $account, $camp, $c1] = $this->createRunningCampaign(Campaign::CONTENT_IMAGE, $png);

        $oldTs = CarbonImmutable::now('UTC')->subHours(2);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $c1->id,
            'mode' => Conversation::MODE_ADMIN,
            'mode_version' => 2,
            'last_message_at' => $oldTs,
            'last_message_preview' => 'Pertanyaan asli pelanggan',
            'unread_count' => 1,
        ]);
        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Pertanyaan asli pelanggan',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $oldTs,
            'created_at' => $oldTs,
        ]);

        // Real R-11 sequence: message.any (fromMe=true, hasMedia=true) arrives via webhook FIRST
        $echoTs = CarbonImmutable::now('UTC');
        $wh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message.any',
            'dedup_key' => hash('sha256', 'r11_camp_img_echo'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $echoTs,
        ]);
        app(InboundEventHandler::class)->handle($wh->id, new NormalizedWahaEvent(
            eventType: 'message.any',
            sessionName: $account->waha_session_name,
            dedupKey: $wh->dedup_key,
            providerMessageId: 'camp_waha_r11_live',
            externalChatId: $c1->external_chat_id,
            externalLid: null,
            phoneE164: $c1->phone_e164,
            fromMe: true,
            body: 'Promo spesial hari ini!',
            hasMedia: true,
            mediaUrl: null,
            mediaMimeType: 'image/png',
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $echoTs,
            isIgnored: false,
            ignoreReason: null,
        ));

        // Now ProcessCampaignNextRecipientJob returns HTTP 200 with same providerMessageId
        $gateway = $this->fakeGateway(fn (): WahaSendResult => new WahaSendResult('camp_waha_r11_live'));
        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($gateway, app(PrivateMediaService::class), app(CampaignLifecycleService::class));

        $mergedMsg = Message::where('provider_message_id', 'camp_waha_r11_live')->firstOrFail();
        $this->assertNull($mergedMsg->media_placeholder);

        // Conversation preview & timestamp MUST be restored back to customer's original message!
        $conv->refresh();
        $this->assertSame('Pertanyaan asli pelanggan', $conv->last_message_preview);
        $this->assertSame($oldTs->getTimestamp(), $conv->last_message_at->getTimestamp());
    }

    public function test_r05_pre_send_opt_out_skips_recipient_without_calling_waha_and_chains_immediately(): void
    {
        Queue::fake();
        [, $account, $camp, $c1] = $this->createRunningCampaign();

        // Flip consent to opted_out right before worker claims c1
        ContactConsent::where('contact_id', $c1->id)->update(['status' => ContactConsent::STATUS_OPTED_OUT]);

        $calls = 0;
        $gateway = $this->fakeGateway(function () use (&$calls): WahaSendResult {
            $calls++;

            return new WahaSendResult('never');
        });

        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($gateway, app(PrivateMediaService::class), app(CampaignLifecycleService::class));

        $this->assertSame(0, $calls);
        $rec1 = $camp->recipients()->where('contact_id', $c1->id)->firstOrFail();
        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $rec1->status);
        $this->assertSame('opted_out_before_send', $rec1->skip_or_fail_reason);
        $this->assertSame(0, $rec1->attempt_count);
        Queue::assertPushedOn('broadcast', ProcessCampaignNextRecipientJob::class);
    }

    public function test_r04_disconnected_session_mid_campaign_pauses_recipient_and_campaign_without_chaining(): void
    {
        Queue::fake();
        [, $account, $camp, $c1, $c2] = $this->createRunningCampaign();

        $account->update(['connection_status' => WhatsappAccount::STATUS_DISCONNECTED]);

        $calls = 0;
        $gateway = $this->fakeGateway(function () use (&$calls): WahaSendResult {
            $calls++;

            return new WahaSendResult('never');
        });

        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($gateway, app(PrivateMediaService::class), app(CampaignLifecycleService::class));

        $this->assertSame(0, $calls);
        $this->assertSame(Campaign::STATUS_PAUSED, $camp->fresh()->status);
        $this->assertSame('session_disconnected', $camp->fresh()->paused_reason);
        $this->assertSame(CampaignRecipient::STATUS_PAUSED, $camp->recipients()->where('contact_id', $c1->id)->first()->status);
        $this->assertSame(CampaignRecipient::STATUS_PAUSED, $camp->recipients()->where('contact_id', $c2->id)->first()->status);
        Queue::assertNothingPushed();
    }

    public function test_r02_differentiates_4xx_failed_timeout_needs_review_and_job_failed_hook(): void
    {
        Queue::fake();
        [, , $camp, $c1, $c2] = $this->createRunningCampaign();

        // 1st recipient -> 400 WahaClientException => failed
        $g400 = $this->fakeGateway(fn () => throw new WahaClientException('Bad number', 400));
        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($g400, app(PrivateMediaService::class), app(CampaignLifecycleService::class));
        $this->assertSame(CampaignRecipient::STATUS_FAILED, $camp->recipients()->where('contact_id', $c1->id)->first()->status);

        // 2nd recipient -> WahaAmbiguousTimeoutException => needs_review
        $gTimeout = $this->fakeGateway(fn () => throw new WahaAmbiguousTimeoutException('Read timed out'));
        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($gTimeout, app(PrivateMediaService::class), app(CampaignLifecycleService::class));
        $rec2 = $camp->recipients()->where('contact_id', $c2->id)->first();
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $rec2->status);

        // Next run sees 0 pending left -> marks campaign completed_with_errors
        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($g400, app(PrivateMediaService::class), app(CampaignLifecycleService::class));
        $this->assertSame(Campaign::STATUS_COMPLETED_WITH_ERRORS, $camp->fresh()->status);

        // failed() hook moves claimed processing recipient to needs_review
        $rec2->update(['status' => CampaignRecipient::STATUS_PROCESSING]);
        $crashJob = new ProcessCampaignNextRecipientJob($camp->id);
        $crashJob->claimedRecipientId = $rec2->id;
        $crashJob->failed(new RuntimeException('OOM crash'));
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $rec2->fresh()->status);
    }

    public function test_r07_concurrent_session_lock_prevents_double_send(): void
    {
        Queue::fake();
        [, $account, $camp, $c1] = $this->createRunningCampaign();

        $lock = Cache::lock("lock:broadcast_session:{$account->id}", 90);
        $this->assertTrue($lock->get());

        $calls = 0;
        $gateway = $this->fakeGateway(function () use (&$calls): WahaSendResult {
            $calls++;

            return new WahaSendResult('dup');
        });

        try {
            (new ProcessCampaignNextRecipientJob($camp->id))
                ->handle($gateway, app(PrivateMediaService::class), app(CampaignLifecycleService::class));
        } finally {
            $lock->release();
        }

        $this->assertSame(0, $calls);
        $this->assertSame(CampaignRecipient::STATUS_PENDING, $camp->recipients()->where('contact_id', $c1->id)->first()->status);
    }

    public function test_webhook_ack_updates_campaign_recipient_confirmed_and_late_error_ack_flips_completed_campaign(): void
    {
        [, $account, $camp, $c1, $c2] = $this->createRunningCampaign();
        $rec1 = $camp->recipients()->where('contact_id', $c1->id)->firstOrFail();
        $rec2 = $camp->recipients()->where('contact_id', $c2->id)->firstOrFail();

        $rec1->update(['status' => CampaignRecipient::STATUS_SUBMITTED, 'provider_message_id' => 'waha_camp_ack_1']);
        $rec2->update(['status' => CampaignRecipient::STATUS_SUBMITTED, 'provider_message_id' => 'waha_camp_ack_2']);
        $camp->update(['status' => Campaign::STATUS_COMPLETED, 'finished_at' => now('UTC')]);

        $nowUtc = CarbonImmutable::now('UTC');

        // ACK 2 (delivered) -> confirmed
        $wh1 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_camp_1'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $nowUtc,
        ]);
        app(InboundEventHandler::class)->handle($wh1->id, new NormalizedWahaEvent(
            eventType: 'message.ack',
            sessionName: $account->waha_session_name,
            dedupKey: $wh1->dedup_key,
            providerMessageId: 'waha_camp_ack_1',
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
            providerTimestampUtc: $nowUtc,
            isIgnored: false,
            ignoreReason: null,
        ));

        $this->assertSame(CampaignRecipient::STATUS_CONFIRMED, $rec1->fresh()->status);
        $this->assertNotNull($rec1->fresh()->confirmed_at);
        $this->assertSame(Campaign::STATUS_COMPLETED, $camp->fresh()->status);

        // Late error ACK (-1) on completed campaign -> recipient failed AND campaign completed_with_errors!
        $wh2 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack_camp_2'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $nowUtc,
        ]);
        app(InboundEventHandler::class)->handle($wh2->id, new NormalizedWahaEvent(
            eventType: 'message.ack',
            sessionName: $account->waha_session_name,
            dedupKey: $wh2->dedup_key,
            providerMessageId: 'waha_camp_ack_2',
            externalChatId: null,
            externalLid: null,
            phoneE164: null,
            fromMe: true,
            body: null,
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: -1,
            sessionStatus: null,
            providerTimestampUtc: $nowUtc,
            isIgnored: false,
            ignoreReason: null,
        ));

        $this->assertSame(CampaignRecipient::STATUS_FAILED, $rec2->fresh()->status);
        $this->assertSame(Campaign::STATUS_COMPLETED_WITH_ERRORS, $camp->fresh()->status);
    }

    public function test_early_failed_ack_echo_marks_recipient_failed_and_final_recipient_immediately_finalizes_campaign(): void
    {
        Queue::fake();
        [, $account, $camp, $c1, $c2] = $this->createRunningCampaign();
        // Keep only c1 pending so c1 is the final recipient
        $camp->recipients()->where('contact_id', $c2->id)->delete();

        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $c1->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);

        // Early fromMe echo already marked FAILED (ack_level = -1) before WAHA HTTP 200 returned
        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_SYSTEM_EXTERNAL,
            'body' => 'Promo spesial hari ini!',
            'provider_message_id' => 'early_fail_ack_1',
            'delivery_status' => Message::STATUS_FAILED,
            'ack_level' => -1,
            'provider_timestamp' => now('UTC'),
        ]);

        $gateway = $this->fakeGateway(fn (): WahaSendResult => new WahaSendResult('early_fail_ack_1'));
        (new ProcessCampaignNextRecipientJob($camp->id))
            ->handle($gateway, app(PrivateMediaService::class), app(CampaignLifecycleService::class));

        $rec1 = $camp->recipients()->where('contact_id', $c1->id)->firstOrFail();
        $this->assertSame(CampaignRecipient::STATUS_FAILED, $rec1->status);
        $this->assertSame(-1, $rec1->ack_level);
        // Final recipient immediately finalizes campaign without scheduling a trailing empty job!
        $this->assertSame(Campaign::STATUS_COMPLETED_WITH_ERRORS, $camp->fresh()->status);
        Queue::assertNothingPushed();
    }
}

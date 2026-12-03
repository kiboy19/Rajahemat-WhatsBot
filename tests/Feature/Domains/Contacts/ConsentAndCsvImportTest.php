<?php

namespace Tests\Feature\Domains\Contacts;

use App\Domains\Automation\Jobs\SendBotReplyJob;
use App\Domains\Contacts\Services\ConsentService;
use App\Domains\Contacts\Services\ContactCsvImportService;
use App\Domains\Inbox\Services\InboundEventHandler;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ConsentAndCsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_r05_stop_from_lid_links_contact_records_opt_out_cancels_recipients_and_confirms_once(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
            'display_name' => 'Ani',
        ]);
        $consent = ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
            'consented_at' => now('UTC'),
        ]);

        $camp1 = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo 1',
            'status' => Campaign::STATUS_SCHEDULED,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo A',
            'content_fingerprint' => hash('sha256', 'text|Promo A|'),
            'created_by_user_id' => $owner->id,
        ]);
        $camp2 = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo 2',
            'status' => Campaign::STATUS_PAUSED,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo B',
            'content_fingerprint' => hash('sha256', 'text|Promo B|'),
            'created_by_user_id' => $owner->id,
        ]);

        $recPending = CampaignRecipient::create([
            'campaign_id' => $camp1->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
        ]);
        $recPaused = CampaignRecipient::create([
            'campaign_id' => $camp2->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PAUSED,
        ]);

        // Fake WAHA resolves 999888777@lid -> +6281234567890
        $this->app->instance(WahaGatewayInterface::class, new class implements WahaGatewayInterface
        {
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
                return new WahaSendResult('id');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return new WahaSendResult('id');
            }

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return new WahaResolvedContact(phoneE164: '+6281234567890', chatId: '6281234567890@c.us', lid: $lid);
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        });

        $nowUtc = CarbonImmutable::now('UTC');
        $wh1 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'lid_stop_1'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $nowUtc,
        ]);

        $stopEvent1 = new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: $account->waha_session_name,
            dedupKey: $wh1->dedup_key,
            providerMessageId: 'stop_msg_1',
            externalChatId: '999888777@lid',
            externalLid: '999888777@lid',
            phoneE164: null,
            fromMe: false,
            body: 'STOP!',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $nowUtc,
            isIgnored: false,
            ignoreReason: null,
        );

        app(InboundEventHandler::class)->handle($wh1->id, $stopEvent1);

        $contact->refresh();
        $consent->refresh();
        $this->assertSame('999888777@lid', $contact->external_lid);
        $this->assertSame(ContactConsent::STATUS_OPTED_OUT, $consent->status);
        $this->assertNotNull($consent->revoked_at);
        $this->assertSame(1, ConsentHistory::where('contact_consent_id', $consent->id)->count());
        $this->assertNotNull(ConsentHistory::where('contact_consent_id', $consent->id)->first()->trigger_message_id);

        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $recPending->fresh()->status);
        $this->assertSame('opted_out', $recPending->fresh()->skip_or_fail_reason);
        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $recPaused->fresh()->status);
        $this->assertSame('opted_out', $recPaused->fresh()->skip_or_fail_reason);
        Queue::assertPushedOn('inbound', SendBotReplyJob::class);
        Queue::assertPushed(SendBotReplyJob::class, 1);

        // Second STOP must NOT send duplicate confirmation or add duplicate history
        $wh2 = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'lid_stop_2'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => $nowUtc->addSecond(),
        ]);
        $stopEvent2 = new NormalizedWahaEvent(
            eventType: 'message',
            sessionName: $account->waha_session_name,
            dedupKey: $wh2->dedup_key,
            providerMessageId: 'stop_msg_2',
            externalChatId: '999888777@lid',
            externalLid: '999888777@lid',
            phoneE164: null,
            fromMe: false,
            body: 'berhenti',
            hasMedia: false,
            mediaUrl: null,
            mediaMimeType: null,
            ackLevel: null,
            sessionStatus: null,
            providerTimestampUtc: $nowUtc->addSecond(),
            isIgnored: false,
            ignoreReason: null,
        );

        app(InboundEventHandler::class)->handle($wh2->id, $stopEvent2);
        $this->assertSame(1, ConsentHistory::where('contact_consent_id', $consent->id)->count());
        Queue::assertPushed(SendBotReplyJob::class, 1);
    }

    public function test_csv_import_handles_bom_indonesian_formats_duplicates_and_never_re_opts_in_opted_out_contact(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        // Existing opted_out contact
        $optedOutContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
            'display_name' => 'Lama',
            'tags' => ['lama'],
        ]);
        $optedOutConsent = ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $optedOutContact->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
            'revoked_at' => now('UTC')->subDay(),
        ]);

        // UTF-8 BOM + mixed phone formats + duplicate row + invalid row
        $csv = "\xEF\xBB\xBFphone,display_name,tags\n"
            ."0812-3456-7890,Opted Out User,vip|promo\n"
            ."6281234567890,Duplicate Row,vip\n"
            ."+62 813 1111 2222,Pelanggan Baru,reseller|jakarta\n"
            ."abc123,Nomor Rusak,test\n";

        $result = app(ContactCsvImportService::class)->importFromString($owner, $account, $csv, markOptedIn: true);

        $this->assertSame(1, $result->created);
        $this->assertSame(1, $result->updated);
        $this->assertSame(1, $result->optedInApplied);
        $this->assertSame(1, $result->skippedOptedOut);
        $this->assertSame(1, $result->invalidRows);

        // Opted-out contact MUST remain opted_out!
        $this->assertSame(ContactConsent::STATUS_OPTED_OUT, $optedOutConsent->fresh()->status);
        $this->assertSame(0, ConsentHistory::where('contact_consent_id', $optedOutConsent->id)->count());

        // New contact normalized cleanly and marked opted_in with history
        $newContact = Contact::where('whatsapp_account_id', $account->id)
            ->where('phone_e164', '+6281311112222')
            ->firstOrFail();
        $this->assertSame('6281311112222@c.us', $newContact->external_chat_id);
        $this->assertEqualsCanonicalizing(['reseller', 'jakarta'], $newContact->tags);
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $newContact->consent->status);
        $this->assertSame(1, $newContact->consent->histories()->count());

        // Multiline quoted CSV cell + Excel-stripped leading zero (812...) normalizes to +62812...
        $csv2 = "phone,display_name,tags\n"
            ."81599998888,\"Ibu Sari\nToko Maju\",vip\n";
        $res2 = app(ContactCsvImportService::class)->importFromString($owner, $account, $csv2, markOptedIn: true);
        $this->assertSame(1, $res2->created);
        $this->assertSame(0, $res2->invalidRows);
        $excelContact = Contact::where('whatsapp_account_id', $account->id)
            ->where('phone_e164', '+6281599998888')
            ->firstOrFail();
        $this->assertStringContainsString('Toko Maju', (string) $excelContact->display_name);
    }

    public function test_manual_re_opt_in_requires_mandatory_audit_note_and_logs_history(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
        ]);

        $service = app(ConsentService::class);

        try {
            $service->setManualConsent($owner, $account, $contact, ContactConsent::STATUS_OPTED_IN, '   ');
            $this->fail('Expected ValidationException when audit note is blank on re-opt-in.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }

        $updated = $service->setManualConsent($owner, $account, $contact, ContactConsent::STATUS_OPTED_IN, 'Pelanggan meminta aktif kembali via telepon.');
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $updated->status);
        $this->assertSame(1, $updated->histories()->count());
        $this->assertSame('Pelanggan meminta aktif kembali via telepon.', $updated->histories()->first()->note);
        $this->assertTrue(AuditLog::where('action', 'contact.consent_updated')->exists());
    }

    public function test_merge_lid_contact_preserves_opted_out_precedence_and_moves_messages(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        $target = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
            'tags' => ['vip'],
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $target->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_CSV_IMPORT,
        ]);

        $lidContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '555444333@lid',
            'external_lid' => '555444333@lid',
            'identity_needs_review' => true,
            'tags' => ['lid-tag'],
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $lidContact->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
            'revoked_at' => now('UTC'),
        ]);

        $lidConv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $lidContact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);
        $lidMsg = Message::create([
            'conversation_id' => $lidConv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'STOP',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);

        $merged = app(ConsentService::class)->mergeLidContact($owner, $account, $lidContact, $target);

        $this->assertSame($target->id, $merged->id);
        $this->assertSame('555444333@lid', $merged->external_lid);
        $this->assertFalse($merged->identity_needs_review);
        $this->assertEqualsCanonicalizing(['vip', 'lid-tag'], $merged->tags);
        $this->assertSame(ContactConsent::STATUS_OPTED_OUT, $merged->consent->status);
        $this->assertDatabaseMissing('contacts', ['id' => $lidContact->id]);
        $this->assertSame($merged->id, $lidMsg->fresh()->conversation->contact_id);
        $this->assertTrue(AuditLog::where('action', 'contact.lid_merged')->exists());

        // Merging opted_in @lid into unknown target upgrades target to opted_in
        $unknownTarget = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628777777777@c.us',
            'phone_e164' => '+628777777777',
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $unknownTarget->id,
            'status' => ContactConsent::STATUS_UNKNOWN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
        ]);
        $optedInLid = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '111222333@lid',
            'external_lid' => '111222333@lid',
            'identity_needs_review' => true,
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $optedInLid->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
            'consented_at' => now('UTC'),
        ]);

        $mergedUp = app(ConsentService::class)->mergeLidContact($owner, $account, $optedInLid, $unknownTarget);
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $mergedUp->consent->status);
    }
}

<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase4SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase4_tables_models_and_relations_work(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
            'display_name' => 'Budi',
            'tags' => ['vip'],
        ]);

        $consent = ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
            'consented_at' => now('UTC'),
            'updated_by_user_id' => $owner->id,
        ]);

        $history = ConsentHistory::create([
            'contact_consent_id' => $consent->id,
            'previous_status' => ContactConsent::STATUS_UNKNOWN,
            'new_status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
            'actor_user_id' => $owner->id,
            'note' => 'Opt-in awal dari formulir toko.',
            'created_at' => now('UTC'),
        ]);

        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo Desember',
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Diskon 30% akhir tahun!',
            'content_fingerprint' => hash('sha256', 'text|Diskon 30% akhir tahun!|'),
            'audience_filter_snapshot' => ['tags' => ['vip']],
            'expires_at' => now('UTC')->addDay(),
            'created_by_user_id' => $owner->id,
            'total_recipients' => 1,
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
        ]);

        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);

        $msg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_CAMPAIGN,
            'campaign_recipient_id' => $recipient->id,
            'body' => $campaign->body_snapshot,
            'delivery_status' => Message::STATUS_SUBMITTED,
            'provider_timestamp' => now('UTC'),
            'created_at' => now('UTC'),
        ]);

        $this->assertSame($consent->id, $contact->consent->id);
        $this->assertSame(1, $consent->histories()->count());
        $this->assertSame($history->id, $consent->histories()->first()->id);
        $this->assertSame(1, $account->campaigns()->count());
        $this->assertSame(1, $account->contacts()->count());
        $this->assertSame(1, $campaign->recipients()->count());
        $this->assertSame($recipient->id, $msg->campaignRecipient->id);
    }

    public function test_contact_consent_unique_constraint_rejects_duplicate_account_contact(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);

        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
        ]);

        $this->expectException(QueryException::class);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
        ]);
    }

    public function test_campaign_recipient_unique_constraint_rejects_duplicate_contact_per_campaign(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);
        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo 1',
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'content_fingerprint' => hash('sha256', 'text|Halo|'),
            'created_by_user_id' => $owner->id,
        ]);

        CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
        ]);

        $this->expectException(QueryException::class);
        CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
        ]);
    }
}

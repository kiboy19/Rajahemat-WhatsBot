<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContactsAndCampaignsHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_receives_403_on_all_contacts_and_campaigns_endpoints(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111111111@c.us',
            'phone_e164' => '+628111111111',
        ]);
        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo',
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'content_fingerprint' => hash('sha256', 'text|Halo|'),
            'created_by_user_id' => $owner->id,
        ]);
        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_NEEDS_REVIEW,
        ]);

        $this->actingAs($admin)->get('/contacts')->assertStatus(403);
        $this->actingAs($admin)->post('/contacts/import', ['whatsapp_account_id' => $account->id])->assertStatus(403);
        $this->actingAs($admin)->post("/contacts/{$contact->id}/consent", ['status' => ContactConsent::STATUS_OPTED_IN])->assertStatus(403);
        $this->actingAs($admin)->get('/campaigns')->assertStatus(403);
        $this->actingAs($admin)->get('/campaigns/create')->assertStatus(403);
        $this->actingAs($admin)->post('/campaigns', ['whatsapp_account_id' => $account->id])->assertStatus(403);
        $this->actingAs($admin)->post("/campaigns/{$campaign->id}/confirm")->assertStatus(403);
        $this->actingAs($admin)->post("/campaigns/{$campaign->id}/pause")->assertStatus(403);
        $this->actingAs($admin)->post("/campaigns/{$campaign->id}/recipients/{$recipient->id}/resolve", [
            'decision' => 'mark_sent',
            'note' => 'test',
        ])->assertStatus(403);
    }

    public function test_owner_can_import_csv_manage_consent_tags_history_and_merge_lid(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        $csvFile = UploadedFile::fake()->createWithContent(
            'contacts.csv',
            "phone,display_name,tags\n081234567890,Siti,vip|promo\n",
        );

        $this->actingAs($owner)
            ->post('/contacts/import', [
                'whatsapp_account_id' => $account->id,
                'csv_file' => $csvFile,
                'mark_opted_in' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $contact = Contact::where('phone_e164', '+6281234567890')->firstOrFail();
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $contact->consent->status);

        // Update tags
        $this->actingAs($owner)
            ->patch("/contacts/{$contact->id}/tags", ['tags' => 'vip, jakarta, reseller'])
            ->assertRedirect();
        $this->assertEqualsCanonicalizing(['vip', 'jakarta', 'reseller'], $contact->fresh()->tags);

        // Switch to opted_out, then attempt re-opt-in WITHOUT note -> validation error
        $this->actingAs($owner)
            ->post("/contacts/{$contact->id}/consent", [
                'status' => ContactConsent::STATUS_OPTED_OUT,
                'note' => 'Minta berhenti lewat telepon',
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->post("/contacts/{$contact->id}/consent", [
                'status' => ContactConsent::STATUS_OPTED_IN,
                'note' => '',
            ])
            ->assertSessionHasErrors('note');

        $this->actingAs($owner)
            ->post("/contacts/{$contact->id}/consent", [
                'status' => ContactConsent::STATUS_OPTED_IN,
                'note' => 'Konfirmasi ulang di toko',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($owner)
            ->getJson("/contacts/{$contact->id}/consent-history")
            ->assertOk()
            ->assertJsonCount(3, 'histories');

        // Merge unresolved LID contact
        $lidContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '777888@lid',
            'external_lid' => '777888@lid',
            'identity_needs_review' => true,
        ]);

        $this->actingAs($owner)
            ->post("/contacts/{$lidContact->id}/merge", ['target_contact_id' => $contact->id])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('contacts', ['id' => $lidContact->id]);
        $this->assertSame('777888@lid', $contact->fresh()->external_lid);
    }

    public function test_owner_campaign_wizard_lifecycle_wib_schedule_and_scoped_recipient_reconcile(): void
    {
        Queue::fake();
        Storage::fake('private_media');

        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $c1 = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111111111@c.us',
            'phone_e164' => '+628111111111',
            'tags' => ['vip'],
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $c1->id,
            'status' => ContactConsent::STATUS_OPTED_IN,
            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
        ]);

        // Audience preview JSON
        $this->actingAs($owner)
            ->getJson("/campaigns/audience-preview?whatsapp_account_id={$account->id}&tags[]=vip")
            ->assertOk()
            ->assertJson(['count' => 1]);

        // Create & confirm immediately (send now) with image
        $img = UploadedFile::fake()->image('banner.png', 100, 100);
        $expiresWib = CarbonImmutable::now('Asia/Jakarta')->addHours(12)->format('Y-m-d\TH:i');

        $this->actingAs($owner)
            ->post('/campaigns', [
                'whatsapp_account_id' => $account->id,
                'name' => 'Promo Akhir Tahun',
                'content_type' => Campaign::CONTENT_IMAGE,
                'body_snapshot' => 'Diskon besar!',
                'image' => $img,
                'tags' => ['vip'],
                'send_mode' => 'now',
                'expires_at_wib' => $expiresWib,
                'confirm_now' => true,
            ])
            ->assertRedirect();

        $campaign = Campaign::firstOrFail();
        $this->assertSame(Campaign::STATUS_RUNNING, $campaign->status);
        $this->assertSame(1, $campaign->total_recipients);
        Queue::assertPushedOn('broadcast', ProcessCampaignNextRecipientJob::class);

        // Pause -> Resume -> Cancel
        $this->actingAs($owner)->post("/campaigns/{$campaign->id}/pause")->assertRedirect();
        $this->assertSame(Campaign::STATUS_PAUSED, $campaign->fresh()->status);

        $this->actingAs($owner)->post("/campaigns/{$campaign->id}/resume")->assertRedirect();
        $this->assertSame(Campaign::STATUS_RUNNING, $campaign->fresh()->status);

        // Cross-campaign recipient IDOR must return 404 via scopeBindings
        $otherCampaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Lain',
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'X',
            'content_fingerprint' => hash('sha256', 'text|X|'),
            'created_by_user_id' => $owner->id,
        ]);
        $recipient = $campaign->recipients()->firstOrFail();
        $recipient->update(['status' => CampaignRecipient::STATUS_NEEDS_REVIEW]);

        $this->actingAs($owner)
            ->post("/campaigns/{$otherCampaign->id}/recipients/{$recipient->id}/resolve", [
                'decision' => 'mark_sent',
                'note' => 'IDOR test',
            ])
            ->assertStatus(404);

        // Valid manual resolve on owning campaign succeeds
        $this->actingAs($owner)
            ->post("/campaigns/{$campaign->id}/recipients/{$recipient->id}/resolve", [
                'decision' => 'mark_sent',
                'note' => 'Sudah dicek di HP CS.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(CampaignRecipient::STATUS_CONFIRMED, $recipient->fresh()->status);
    }

    public function test_failed_confirm_now_leaves_no_orphan_draft_or_media_and_binary_csv_is_rejected_cleanly(): void
    {
        Storage::fake('private_media');
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        // confirm_now with 0 eligible opted_in contacts -> validation error, 0 orphan campaigns, 0 orphan media files!
        $img = UploadedFile::fake()->image('orphan.png', 80, 80);
        $this->actingAs($owner)
            ->post('/campaigns', [
                'whatsapp_account_id' => $account->id,
                'name' => 'Jangan Jadi Orphan',
                'content_type' => Campaign::CONTENT_IMAGE,
                'body_snapshot' => 'Halo',
                'image' => $img,
                'tags' => ['tidak-ada'],
                'send_mode' => 'now',
                'confirm_now' => true,
            ])
            ->assertSessionHasErrors('audience');

        $this->assertSame(0, Campaign::count());
        $this->assertSame([], Storage::disk('private_media')->allFiles());

        // Binary (NUL-byte) CSV upload returns clean 422 validation error instead of PostgreSQL 500
        $binaryCsv = UploadedFile::fake()->createWithContent('bad.csv', "PK\x03\x04\x00\x00binary_xlsx_payload");
        $this->actingAs($owner)
            ->post('/contacts/import', [
                'whatsapp_account_id' => $account->id,
                'csv_file' => $binaryCsv,
            ])
            ->assertSessionHasErrors('csv_file');
    }
}

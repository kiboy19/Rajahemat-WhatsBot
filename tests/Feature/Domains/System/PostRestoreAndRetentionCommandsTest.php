<?php

namespace Tests\Feature\Domains\System;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\MediaAsset;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PostRestoreAndRetentionCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_restore_lock_locks_all_accounts_pauses_active_campaigns_and_respects_dry_run(): void
    {
        $owner = User::factory()->owner()->create();
        $acc1 = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $acc2 = WhatsappAccount::create([
            'label' => 'CS 2',
            'waha_session_name' => 'cs_2',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $contact = Contact::create([
            'whatsapp_account_id' => $acc1->id,
            'external_chat_id' => '628111111111@c.us',
            'phone_e164' => '+628111111111',
        ]);

        $runningCamp = Campaign::create([
            'whatsapp_account_id' => $acc1->id,
            'name' => 'Running Camp',
            'status' => Campaign::STATUS_RUNNING,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo',
            'content_fingerprint' => hash('sha256', 'text|Promo|'),
            'created_by_user_id' => $owner->id,
        ]);
        $pendingRec = CampaignRecipient::create([
            'campaign_id' => $runningCamp->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_PENDING,
        ]);

        $queuedCamp = Campaign::create([
            'whatsapp_account_id' => $acc2->id,
            'name' => 'Queued Camp',
            'status' => Campaign::STATUS_QUEUED,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo 2',
            'content_fingerprint' => hash('sha256', 'text|Promo 2|'),
            'created_by_user_id' => $owner->id,
        ]);

        $draftCamp = Campaign::create([
            'whatsapp_account_id' => $acc1->id,
            'name' => 'Draft Camp',
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Draft',
            'content_fingerprint' => hash('sha256', 'text|Draft|'),
            'created_by_user_id' => $owner->id,
        ]);

        // --dry-run must NOT mutate anything
        $this->artisan('app:post-restore-lock --dry-run')->assertExitCode(0);
        $this->assertFalse($acc1->fresh()->requires_manual_verification);
        $this->assertSame(Campaign::STATUS_RUNNING, $runningCamp->fresh()->status);

        // Actual run locks all accounts and pauses running/queued campaigns + pending recipients
        $this->artisan('app:post-restore-lock')->assertExitCode(0);

        $this->assertTrue($acc1->fresh()->requires_manual_verification);
        $this->assertTrue($acc2->fresh()->requires_manual_verification);
        $this->assertFalse($acc1->fresh()->canSendOutbound());

        $this->assertSame(Campaign::STATUS_PAUSED, $runningCamp->fresh()->status);
        $this->assertSame('post_restore_lock', $runningCamp->fresh()->paused_reason);
        $this->assertSame(CampaignRecipient::STATUS_PAUSED, $pendingRec->fresh()->status);

        $this->assertSame(Campaign::STATUS_PAUSED, $queuedCamp->fresh()->status);
        $this->assertSame('post_restore_lock', $queuedCamp->fresh()->paused_reason);

        // Draft untouched
        $this->assertSame(Campaign::STATUS_DRAFT, $draftCamp->fresh()->status);

        $this->assertTrue(AuditLog::where('action', 'system.post_restore_lock')->exists());
    }

    public function test_prune_retention_deletes_expired_records_protects_active_campaign_media_and_never_touches_compliance_tables(): void
    {
        Storage::fake('private_media');
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111111111@c.us',
            'phone_e164' => '+628111111111',
        ]);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);

        $now = CarbonImmutable::now('UTC');

        // Webhook events: 1 old (45d) -> pruned, 1 recent (5d) -> kept
        $oldWh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'cs_1',
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'old_wh'),
            'processing_status' => WebhookEvent::STATUS_PROCESSED,
            'received_at' => $now->subDays(45),
        ]);
        $newWh = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'cs_1',
            'event_type' => 'message',
            'dedup_key' => hash('sha256', 'new_wh'),
            'processing_status' => WebhookEvent::STATUS_PROCESSED,
            'received_at' => $now->subDays(5),
        ]);

        // Media assets: 1 expired unreferenced -> pruned (disk + DB), 1 expired active campaign -> PROTECTED, 1 fresh -> kept
        Storage::disk('private_media')->put('outbound/expired.png', 'old-bytes');
        $expiredMedia = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'outbound/expired.png',
            'mime_type' => 'image/png',
            'size_bytes' => 9,
            'sha256_hash' => hash('sha256', 'old-bytes'),
            'expires_at' => $now->subDays(10),
            'created_at' => $now->subDays(100),
        ]);

        Storage::disk('private_media')->put('outbound/active_camp.png', 'active-bytes');
        $protectedMedia = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'outbound/active_camp.png',
            'mime_type' => 'image/png',
            'size_bytes' => 12,
            'sha256_hash' => hash('sha256', 'active-bytes'),
            'expires_at' => $now->subDays(5),
            'created_at' => $now->subDays(95),
        ]);
        Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Active Promo',
            'status' => Campaign::STATUS_SCHEDULED,
            'content_type' => Campaign::CONTENT_IMAGE,
            'media_asset_id' => $protectedMedia->id,
            'content_fingerprint' => hash('sha256', 'img|active'),
            'created_by_user_id' => $owner->id,
        ]);

        Storage::disk('private_media')->put('outbound/fresh.png', 'fresh-bytes');
        $freshMedia = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'outbound/fresh.png',
            'mime_type' => 'image/png',
            'size_bytes' => 11,
            'sha256_hash' => hash('sha256', 'fresh-bytes'),
            'expires_at' => $now->addDays(60),
            'created_at' => $now->subDays(10),
        ]);

        // Messages: 1 old (400d) -> pruned, 1 recent (30d) -> kept
        $oldMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Pesan lama',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $now->subDays(400),
            'created_at' => $now->subDays(400),
        ]);
        $newMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Pesan baru',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => $now->subDays(30),
            'created_at' => $now->subDays(30),
        ]);

        // Permanent compliance tables (5 years old) MUST NEVER be deleted!
        $consent = ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
        ]);
        $ancientHistory = ConsentHistory::create([
            'contact_consent_id' => $consent->id,
            'previous_status' => ContactConsent::STATUS_OPTED_IN,
            'new_status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
            'note' => 'Bukti STOP permanen',
            'created_at' => $now->subYears(5),
        ]);
        $ancientAudit = AuditLog::create([
            'actor_user_id' => $owner->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'legacy.audit',
            'created_at' => $now->subYears(5),
        ]);

        // --dry-run deletes nothing
        $this->artisan('app:prune-retention --dry-run')->assertExitCode(0);
        $this->assertDatabaseHas('webhook_events', ['id' => $oldWh->id]);
        Storage::disk('private_media')->assertExists('outbound/expired.png');

        // Actual prune
        $this->artisan('app:prune-retention')->assertExitCode(0);

        $this->assertDatabaseMissing('webhook_events', ['id' => $oldWh->id]);
        $this->assertDatabaseHas('webhook_events', ['id' => $newWh->id]);

        $this->assertDatabaseMissing('media_assets', ['id' => $expiredMedia->id]);
        Storage::disk('private_media')->assertMissing('outbound/expired.png');

        $this->assertDatabaseHas('media_assets', ['id' => $protectedMedia->id]);
        Storage::disk('private_media')->assertExists('outbound/active_camp.png');

        $this->assertDatabaseHas('media_assets', ['id' => $freshMedia->id]);
        Storage::disk('private_media')->assertExists('outbound/fresh.png');

        $this->assertDatabaseMissing('messages', ['id' => $oldMsg->id]);
        $this->assertDatabaseHas('messages', ['id' => $newMsg->id]);

        // Permanent compliance tables intact!
        $this->assertDatabaseHas('consent_histories', ['id' => $ancientHistory->id]);
        $this->assertDatabaseHas('audit_logs', ['id' => $ancientAudit->id]);
        $this->assertTrue(AuditLog::where('action', 'system.retention_pruned')->exists());
    }

    public function test_prune_retention_honors_configured_media_days_and_protects_retryable_completed_with_errors_media(): void
    {
        Storage::fake('private_media');
        config(['retention.media_assets_days' => 10]);

        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $now = CarbonImmutable::now('UTC');

        // 15-day-old media with hardcoded +90d expires_at -> MUST be pruned when retention.media_assets_days = 10
        Storage::disk('private_media')->put('outbound/policy_aged.png', 'aged');
        $policyAged = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'outbound/policy_aged.png',
            'mime_type' => 'image/png',
            'size_bytes' => 4,
            'sha256_hash' => hash('sha256', 'aged'),
            'expires_at' => $now->addDays(75),
            'created_at' => $now->subDays(15),
        ]);

        // Retryable completed_with_errors campaign (expires_at in future) -> media MUST be protected!
        Storage::disk('private_media')->put('outbound/retryable_err.png', 'retry');
        $retryableMedia = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'outbound/retryable_err.png',
            'mime_type' => 'image/png',
            'size_bytes' => 5,
            'sha256_hash' => hash('sha256', 'retry'),
            'expires_at' => $now->subDay(),
            'created_at' => $now->subDays(20),
        ]);
        Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Retryable Error Camp',
            'status' => Campaign::STATUS_COMPLETED_WITH_ERRORS,
            'content_type' => Campaign::CONTENT_IMAGE,
            'media_asset_id' => $retryableMedia->id,
            'content_fingerprint' => hash('sha256', 'img|retry'),
            'expires_at' => $now->addHours(12),
            'created_by_user_id' => $owner->id,
        ]);

        $this->artisan('app:prune-retention')->assertExitCode(0);

        $this->assertDatabaseMissing('media_assets', ['id' => $policyAged->id]);
        Storage::disk('private_media')->assertMissing('outbound/policy_aged.png');

        $this->assertDatabaseHas('media_assets', ['id' => $retryableMedia->id]);
        Storage::disk('private_media')->assertExists('outbound/retryable_err.png');
    }
}

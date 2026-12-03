<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Domains\Campaigns\Services\CampaignLifecycleService;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CampaignLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function seedAccountAndContacts(): array
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $c1 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628111111111@c.us', 'phone_e164' => '+628111111111', 'tags' => ['vip']]);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c1->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_CSV_IMPORT]);

        $c2 = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628222222222@c.us', 'phone_e164' => '+628222222222', 'tags' => ['vip', 'reseller']]);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $c2->id, 'status' => ContactConsent::STATUS_OPTED_IN, 'source' => ContactConsent::SOURCE_CSV_IMPORT]);

        $cOptOut = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628333333333@c.us', 'phone_e164' => '+628333333333', 'tags' => ['vip']]);
        ContactConsent::create(['whatsapp_account_id' => $account->id, 'contact_id' => $cOptOut->id, 'status' => ContactConsent::STATUS_OPTED_OUT, 'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT]);

        $cUnknown = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '628444444444@c.us', 'phone_e164' => '+628444444444', 'tags' => ['vip']]);

        return [$owner, $account, $c1, $c2, $cOptOut, $cUnknown];
    }

    public function test_create_draft_text_and_image_computes_deterministic_fingerprint(): void
    {
        Storage::fake('private_media');
        [$owner, $account] = $this->seedAccountAndContacts();
        $service = app(CampaignLifecycleService::class);

        $textCamp = $service->createDraft($owner, $account, [
            'name' => 'Promo Teks',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo promo spesial!',
            'audience_filter_snapshot' => ['tags' => ['vip']],
        ]);
        $this->assertSame(Campaign::STATUS_DRAFT, $textCamp->status);
        $this->assertSame(64, strlen($textCamp->content_fingerprint));
        $this->assertSame(
            $service->computeContentFingerprint(Campaign::CONTENT_TEXT, 'Halo promo spesial!', null),
            $textCamp->content_fingerprint,
        );

        $png = UploadedFile::fake()->image('promo.png', 100, 100);
        $imgCamp = $service->createDraft($owner, $account, [
            'name' => 'Promo Gambar',
            'content_type' => Campaign::CONTENT_IMAGE,
            'body_snapshot' => 'Caption promo',
            'audience_filter_snapshot' => ['tags' => ['vip']],
        ], $png);

        $this->assertNotNull($imgCamp->media_asset_id);
        $this->assertSame(Campaign::CONTENT_IMAGE, $imgCamp->content_type);
        $this->assertSame(64, strlen($imgCamp->content_fingerprint));
    }

    public function test_confirm_freezes_deduplicated_opted_in_recipients_and_sets_scheduled_or_queued(): void
    {
        [$owner, $account, $c1, $c2] = $this->seedAccountAndContacts();
        $service = app(CampaignLifecycleService::class);

        $draft = $service->createDraft($owner, $account, [
            'name' => 'Promo VIP',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Diskon VIP 20%',
            'audience_filter_snapshot' => ['tags' => ['vip'], 'contact_ids' => [$c1->id, $c1->id]],
        ]);

        // Future schedule -> status scheduled + default expires_at (+24h from scheduled)
        $scheduledUtc = CarbonImmutable::now('UTC')->addHours(2);
        $confirmed = $service->confirm($owner, $draft, $scheduledUtc);

        $this->assertSame(Campaign::STATUS_SCHEDULED, $confirmed->status);
        $this->assertSame(2, $confirmed->total_recipients);
        $this->assertNotNull($confirmed->expires_at);
        $this->assertTrue($confirmed->expires_at->greaterThan($scheduledUtc));
        $this->assertEqualsCanonicalizing(
            [$c1->id, $c2->id],
            $confirmed->recipients()->pluck('contact_id')->all(),
        );
        $this->assertTrue(AuditLog::where('action', 'campaign.confirmed')->exists());

        // Immediate send -> status queued
        $draftNow = $service->createDraft($owner, $account, [
            'name' => 'Promo Langsung',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Flash sale!',
            'audience_filter_snapshot' => ['tags' => ['reseller']],
        ]);
        $queued = $service->confirm($owner, $draftNow, null);
        $this->assertSame(Campaign::STATUS_QUEUED, $queued->status);
        $this->assertSame(1, $queued->total_recipients);
    }

    public function test_confirm_and_resume_reject_empty_audience_and_invalid_or_expired_expires_at(): void
    {
        [$owner, $account] = $this->seedAccountAndContacts();
        $service = app(CampaignLifecycleService::class);

        // 0 eligible recipients -> rejected
        $emptyDraft = $service->createDraft($owner, $account, [
            'name' => 'Kosong',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'audience_filter_snapshot' => ['tags' => ['tidak-ada']],
        ]);
        try {
            $service->confirm($owner, $emptyDraft, null);
            $this->fail('Expected ValidationException for 0 eligible recipients.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('audience', $e->errors());
        }

        // expires_at <= scheduled_at & past scheduled_at -> rejected
        $draft = $service->createDraft($owner, $account, [
            'name' => 'Bad Expiry',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'audience_filter_snapshot' => ['tags' => ['vip']],
        ]);
        try {
            $service->confirm($owner, $draft, CarbonImmutable::now('UTC')->subMinutes(10), CarbonImmutable::now('UTC')->addHours(4));
            $this->fail('Expected ValidationException when scheduled_at is in the past.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('scheduled_at_wib', $e->errors());
        }
        $sched = CarbonImmutable::now('UTC')->addHours(4);
        try {
            $service->confirm($owner, $draft, $sched, $sched->subHour());
            $this->fail('Expected ValidationException when expires_at <= scheduled_at.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('expires_at', $e->errors());
        }

        // Resume past expires_at -> expires campaign and rejects
        $confirmed = $service->confirm($owner, $draft, null, CarbonImmutable::now('UTC')->addHour());
        $paused = $service->pause($owner, $confirmed);
        $paused->update(['expires_at' => CarbonImmutable::now('UTC')->subMinute()]);

        try {
            $service->resume($owner, $paused->fresh());
            $this->fail('Expected ValidationException when resuming expired campaign.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('campaign', $e->errors());
        }
        $this->assertSame(Campaign::STATUS_EXPIRED, $paused->fresh()->status);
        $this->assertSame(
            2,
            $paused->recipients()->where('status', CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED)->count(),
        );
    }

    public function test_pause_resume_cancel_and_selective_retry_failed_never_touches_needs_review(): void
    {
        [$owner, $account] = $this->seedAccountAndContacts();
        $service = app(CampaignLifecycleService::class);

        $draft = $service->createDraft($owner, $account, [
            'name' => 'Lifecycle Full',
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo',
            'audience_filter_snapshot' => ['tags' => ['vip']],
        ]);
        $camp = $service->confirm($owner, $draft, null, CarbonImmutable::now('UTC')->addHours(6));

        // Pause -> pending recipients move to paused
        $camp = $service->pause($owner, $camp, 'manual_pause');
        $this->assertSame(Campaign::STATUS_PAUSED, $camp->status);
        $this->assertSame(2, $camp->recipients()->where('status', CampaignRecipient::STATUS_PAUSED)->count());

        // Resume -> paused recipients back to pending, campaign queued
        $camp = $service->resume($owner, $camp);
        $this->assertSame(Campaign::STATUS_QUEUED, $camp->status);
        $this->assertSame(2, $camp->recipients()->where('status', CampaignRecipient::STATUS_PENDING)->count());

        // Simulate completed_with_errors: 1 failed (with stale provider_message_id/ack/submitted_at) + 1 needs_review
        $recipients = $camp->recipients()->orderBy('id')->get();
        $recipients[0]->update([
            'status' => CampaignRecipient::STATUS_FAILED,
            'last_error' => 'WAHA ACK error (-1)',
            'provider_message_id' => 'stale_failed_msg_1',
            'ack_level' => -1,
            'submitted_at' => now('UTC')->subMinute(),
        ]);
        $recipients[1]->update(['status' => CampaignRecipient::STATUS_NEEDS_REVIEW, 'last_error' => 'AMBIGUOUS_TIMEOUT']);
        $camp->update(['status' => Campaign::STATUS_RUNNING]);
        $camp = $service->recalculateStatus($camp);
        $this->assertSame(Campaign::STATUS_COMPLETED_WITH_ERRORS, $camp->status);

        // Retry failed -> ONLY failed resets to pending AND clears stale provider_message_id/ack/submitted_at
        $retried = $service->retryFailed($owner, $camp);
        $this->assertSame(Campaign::STATUS_QUEUED, $retried->status);
        $retriedRec = $recipients[0]->fresh();
        $this->assertSame(CampaignRecipient::STATUS_PENDING, $retriedRec->status);
        $this->assertNull($retriedRec->provider_message_id);
        $this->assertNull($retriedRec->ack_level);
        $this->assertNull($retriedRec->submitted_at);
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $recipients[1]->fresh()->status);

        // Cancel -> pending moves to skipped_or_cancelled; needs_review untouched
        $cancelled = $service->cancel($owner, $retried);
        $this->assertSame(Campaign::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame(CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED, $recipients[0]->fresh()->status);
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $recipients[1]->fresh()->status);
    }
}

<?php

namespace Tests\Feature\Domains\ContactForwarding;

use App\Domains\ContactForwarding\Jobs\ProcessContactForwardDeliveryJob;
use App\Domains\ContactForwarding\Services\ContactForwardOrchestratorService;
use App\Domains\ContactForwarding\Services\ContactForwardService;
use App\Domains\ContactForwarding\Services\RandomSchedulePlannerService;
use App\Domains\Inbox\Services\InboundEventHandler;
use App\Domains\Outbound\Services\OutboundPacingService;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaSendResult;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactForwardDelivery;
use App\Models\ContactForwardJob;
use App\Models\ContactForwardRun;
use App\Models\ContactGroup;
use App\Models\PromoTemplate;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class ContactForwardingTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): WhatsappAccount
    {
        return WhatsappAccount::create(array_merge([
            'label' => 'BOT 1',
            'waha_session_name' => 'bot_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'timezone' => 'Asia/Jakarta',
        ], $overrides));
    }

    private function makeContact(WhatsappAccount $account, string $name, string $phone, ?string $consentStatus = ContactConsent::STATUS_UNKNOWN): Contact
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '628120000001';
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'display_name' => $name,
            'phone_e164' => '+'.$digits,
            'external_chat_id' => "{$digits}@c.us",
        ]);

        if ($consentStatus !== null) {
            ContactConsent::create([
                'contact_id' => $contact->id,
                'whatsapp_account_id' => $account->id,
                'status' => $consentStatus,
            ]);
        }

        return $contact;
    }

    public function test_admin_is_forbidden_and_owner_can_access_contact_forwards(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $this->actingAs($admin)->get('/contact-forwards')->assertForbidden();
        $this->actingAs($admin)->post('/contact-groups', ['whatsapp_account_id' => $account->id, 'name' => 'G1'])->assertForbidden();
        $this->actingAs($admin)->postJson('/contact-forwards/preview-schedule', [])->assertForbidden();

        $this->actingAs($owner)
            ->get('/contact-forwards')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ContactForwards/Index')
                ->has('accounts', 1)
            );
    }

    public function test_contact_group_crud_and_target_resolution_allows_unknown_and_skips_opted_out(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $cUnknown = $this->makeContact($account, 'Budi Unknown', '+628120000001', ContactConsent::STATUS_UNKNOWN);
        $cOptIn = $this->makeContact($account, 'Sari OptIn', '+628120000002', ContactConsent::STATUS_OPTED_IN);
        $cOptOut = $this->makeContact($account, 'Rina Stop', '+628120000003', ContactConsent::STATUS_OPTED_OUT);

        $this->actingAs($owner)
            ->post('/contact-groups', [
                'whatsapp_account_id' => $account->id,
                'name' => 'Buyer ChatGPT',
                'color' => 'indigo',
                'contact_ids' => [$cUnknown->id, $cOptIn->id, $cOptOut->id],
            ])
            ->assertRedirect();

        $this->actingAs($owner)
            ->post('/contact-groups', [
                'whatsapp_account_id' => $account->id,
                'name' => 'Reseller Aktif',
                'color' => 'emerald',
                'contact_ids' => [$cOptIn->id],
            ])
            ->assertRedirect();

        $g1 = ContactGroup::query()->where('name', 'Buyer ChatGPT')->firstOrFail();
        $g2 = ContactGroup::query()->where('name', 'Reseller Aktif')->firstOrFail();

        $resolved = app(ContactForwardService::class)->resolveTargets($account, [$g1->id, $g2->id], []);

        // Unknown + OptIn included & deduplicated (2 unique), OptedOut skipped (1)
        $this->assertCount(2, $resolved['eligible']);
        $this->assertSame(1, $resolved['skipped_opted_out_count']);
        $eligibleIds = array_column($resolved['eligible'], 'id');
        $this->assertContains($cUnknown->id, $eligibleIds);
        $this->assertContains($cOptIn->id, $eligibleIds);
        $this->assertNotContains($cOptOut->id, $eligibleIds);

        // Update & delete
        $this->actingAs($owner)
            ->patch("/contact-groups/{$g1->id}", [
                'name' => 'Buyer ChatGPT VIP',
                'color' => 'amber',
                'contact_ids' => [$cUnknown->id],
            ])
            ->assertRedirect();
        $this->assertSame('Buyer ChatGPT VIP', $g1->fresh()->name);

        $this->actingAs($owner)->delete("/contact-groups/{$g2->id}")->assertRedirect();
        $this->assertDatabaseMissing('contact_groups', ['id' => $g2->id]);
    }

    public function test_random_schedule_planner_respects_second_bounds_multi_session_and_soft_warnings(): void
    {
        $account = $this->makeAccount();
        $planner = app(RandomSchedulePlannerService::class);
        $now = CarbonImmutable::parse('2026-12-17 07:00:00', 'UTC'); // 14:00 WIB

        $targets = [];
        for ($i = 1; $i <= 5; $i++) {
            $targets[] = [
                'id' => $i,
                'chat_id' => "62812000000{$i}@c.us",
                'name' => "Customer {$i}",
                'phone' => "+62812000000{$i}",
            ];
        }

        // Single wave random 30-100 sec
        $single = $planner->plan($account, $targets, [
            'schedule_mode' => RandomSchedulePlannerService::MODE_SINGLE_RANDOM,
            'start_at_wib' => '2026-12-17 14:10',
            'delay_min_sec' => 30,
            'delay_max_sec' => 100,
            'shuffle' => true,
        ], $now);

        $this->assertCount(1, $single['sessions']);
        $this->assertSame(5, $single['summary']['total_deliveries']);
        $items = $single['sessions'][0]['items'];
        for ($i = 1; $i < count($items); $i++) {
            $prev = CarbonImmutable::parse($items[$i - 1]['scheduled_at_utc'], 'UTC');
            $curr = CarbonImmutable::parse($items[$i]['scheduled_at_utc'], 'UTC');
            $diff = $prev->diffInSeconds($curr);
            $this->assertGreaterThanOrEqual(30, $diff);
            $this->assertLessThanOrEqual(100, $diff);
        }

        // Multi-session with aggressive min delay (<20s) & tight gap (<2h) triggers soft warnings
        $multi = $planner->plan($account, $targets, [
            'schedule_mode' => RandomSchedulePlannerService::MODE_MULTI_SESSION_RANDOM,
            'start_at_wib' => '2026-12-17 14:10',
            'delay_min_sec' => 10,
            'delay_max_sec' => 20,
            'session_count' => 3,
            'session_gap_min_hours' => 1,
            'session_gap_max_hours' => 2,
            'max_per_session' => 3,
        ], $now);

        $this->assertCount(3, $multi['sessions']);
        $this->assertSame(9, $multi['summary']['total_deliveries']);
        $this->assertGreaterThanOrEqual(2, count($multi['warnings']));
    }

    public function test_preview_create_worker_forward_realtime_opt_out_skip_and_ack_confirmation(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $c1 = $this->makeContact($account, 'Budi Active', '+628121111001', ContactConsent::STATUS_UNKNOWN);
        $c2 = $this->makeContact($account, 'Sari LateStop', '+628121111002', ContactConsent::STATUS_UNKNOWN);

        $startWib = CarbonImmutable::now('Asia/Jakarta')->addMinute()->format('Y-m-d H:i');

        // 1. Preview schedule
        $previewResp = $this->actingAs($owner)
            ->postJson('/contact-forwards/preview-schedule', [
                'whatsapp_account_id' => $account->id,
                'target_contact_ids' => [$c1->id, $c2->id],
                'schedule_mode' => ContactForwardJob::MODE_SINGLE_RANDOM,
                'start_at_wib' => $startWib,
                'delay_min_sec' => 30,
                'delay_max_sec' => 60,
                'shuffle' => false,
            ])
            ->assertOk()
            ->assertJsonPath('preview.summary.total_deliveries', 2);

        $sessions = $previewResp->json('preview.sessions');

        // 2. Store job with exact previewed sessions
        $this->actingAs($owner)
            ->post('/contact-forwards', [
                'whatsapp_account_id' => $account->id,
                'name' => 'Forward Promo ChatGPT Buyer',
                'source_type' => ContactForwardJob::SOURCE_PROMO_STUDIO,
                'source_chat_id' => '6282112488834@c.us',
                'source_provider_message_id' => 'true_6282112488834@c.us_MASTER999',
                'source_preview' => '🔥 PROMO SPESIAL',
                'source_has_media' => true,
                'source_sender_label' => 'Promo Studio',
                'target_contact_ids' => [$c1->id, $c2->id],
                'schedule_mode' => ContactForwardJob::MODE_SINGLE_RANDOM,
                'start_at_wib' => $startWib,
                'delay_min_sec' => 30,
                'delay_max_sec' => 60,
                'planned_sessions' => $sessions,
            ])
            ->assertRedirect();

        $job = ContactForwardJob::query()->firstOrFail();
        $run = $job->runs()->firstOrFail();
        $this->assertSame(2, $run->deliveries()->count());

        // Regression guard for PostgreSQL SQLSTATE[42803]: show() GROUP BY status must never emit ORDER BY
        $groupByQueries = [];
        \Illuminate\Support\Facades\DB::listen(static function ($query) use (&$groupByQueries): void {
            if (stripos($query->sql, 'group by') !== false && stripos($query->sql, 'contact_forward_deliveries') !== false) {
                $groupByQueries[] = $query->sql;
            }
        });

        $this->actingAs($owner)
            ->get("/contact-forwards/{$job->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ContactForwards/Show')
                ->where('job.id', $job->id)
                ->where('runs.0.pending_count', 2)
                ->has('deliveries', 2)
            );

        $this->assertNotEmpty($groupByQueries);
        foreach ($groupByQueries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('order by', $sql);
        }

        // Set run to running & both deliveries due now so we test worker execution + real-time STOP guard
        $run->update(['status' => ContactForwardRun::STATUS_RUNNING, 'started_at' => now('UTC')]);
        $deliveries = $run->deliveries()->orderBy('id')->get();
        $deliveries[0]->update(['scheduled_at' => now('UTC')->subSeconds(5)]);
        $deliveries[1]->update(['scheduled_at' => now('UTC')->subSeconds(2)]);

        // Contact c2 replies STOP after scheduling, before worker sends!
        $c2->consent()->update(['status' => ContactConsent::STATUS_OPTED_OUT]);

        // 4-way mutual exclusion check while run is running
        $this->assertTrue(app(OutboundPacingService::class)->hasActiveRunningJobOnAccount($account->id));

        $gatewayMock = Mockery::mock(WahaGroupGatewayInterface::class);
        $gatewayMock->shouldReceive('forwardMessage')
            ->once()
            ->with('bot_1', $c1->external_chat_id, 'true_6282112488834@c.us_MASTER999')
            ->andReturn(new WahaSendResult('true_628121111001@c.us_FWD001'));
        $this->app->instance(WahaGroupGatewayInterface::class, $gatewayMock);

        // Process delivery 1 (Budi -> forwarded)
        (new ProcessContactForwardDeliveryJob($run->id))->handle(
            $gatewayMock,
            app(ContactForwardService::class),
            app(OutboundPacingService::class),
        );

        // Anti-burst catch-up guard: overdue delivery 2 MUST be pushed forward by 30-60s (never 2s burst!)
        $runAfterFirst = $run->fresh();
        $d2AfterFirst = $deliveries[1]->fresh();
        $this->assertNotNull($runAfterFirst->next_dispatch_at);
        $this->assertTrue($runAfterFirst->next_dispatch_at->greaterThan(now('UTC')->addSeconds(25)));
        $this->assertTrue($d2AfterFirst->scheduled_at->greaterThan(now('UTC')->addSeconds(25)));

        // Calling worker prematurely while next_dispatch_at is in the future must be a safe no-op
        (new ProcessContactForwardDeliveryJob($run->id))->handle(
            $gatewayMock,
            app(ContactForwardService::class),
            app(OutboundPacingService::class),
        );
        $this->assertSame(ContactForwardDelivery::STATUS_PENDING, $deliveries[1]->fresh()->status);

        // Now fast-forward delivery 2 to due time -> skipped due to real-time Opt-Out
        $run->update(['next_dispatch_at' => now('UTC')->subSecond()]);
        $deliveries[1]->update(['scheduled_at' => now('UTC')->subSecond()]);

        (new ProcessContactForwardDeliveryJob($run->id))->handle(
            $gatewayMock,
            app(ContactForwardService::class),
            app(OutboundPacingService::class),
        );

        $d1 = $deliveries[0]->fresh();
        $d2 = $deliveries[1]->fresh();
        $this->assertSame(ContactForwardDelivery::STATUS_SUBMITTED, $d1->status);
        $this->assertSame('true_628121111001@c.us_FWD001', $d1->provider_message_id);
        $this->assertSame(ContactForwardDelivery::STATUS_SKIPPED, $d2->status);
        $this->assertSame('opted_out', $d2->skip_or_fail_reason);
        $this->assertSame(ContactForwardRun::STATUS_COMPLETED, $run->fresh()->status);

        // ACK confirmation webhook transitions delivery 1 to CONFIRMED (✓✓)
        $webhook = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => 'bot_1',
            'event_type' => 'message.ack',
            'dedup_key' => 'ack-contact-fwd-1',
            'payload_meta' => ['event' => 'message.ack'],
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);

        app(InboundEventHandler::class)->handle(
            $webhook->id,
            new NormalizedWahaEvent(
                eventType: 'message.ack',
                sessionName: 'bot_1',
                dedupKey: 'ack-contact-fwd-1',
                providerMessageId: 'true_628121111001@c.us_FWD001',
                externalChatId: $c1->external_chat_id,
                externalLid: null,
                phoneE164: $c1->phone_e164,
                fromMe: true,
                body: null,
                hasMedia: false,
                mediaUrl: null,
                mediaMimeType: null,
                ackLevel: 2,
                sessionStatus: null,
                providerTimestampUtc: CarbonImmutable::now('UTC'),
                isIgnored: false,
                ignoreReason: null,
            ),
        );

        $this->assertSame(ContactForwardDelivery::STATUS_CONFIRMED, $d1->fresh()->status);
        $this->assertSame(2, $d1->fresh()->ack_level);
    }

    public function test_promo_studio_template_handoff_and_orchestrator_promotion(): void
    {
        Queue::fake();
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $tpl = PromoTemplate::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Template Promo ChatGPT',
            'title' => '🔥 PROMO',
            'last_staged_phone' => '6282112488834',
            'last_staged_chat_id' => '6282112488834@c.us',
            'last_staged_provider_message_id' => 'true_6282112488834@c.us_TPL1',
            'created_by_user_id' => $owner->id,
        ]);

        $this->actingAs($owner)
            ->get("/contact-forwards?staged_template_id={$tpl->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ContactForwards/Index')
                ->where('stagedSource.source_provider_message_id', 'true_6282112488834@c.us_TPL1')
                ->where('stagedSource.source_type', ContactForwardJob::SOURCE_PROMO_STUDIO)
            );

        // Orchestrator promotes due scheduled run to running
        $c1 = $this->makeContact($account, 'Andi', '+628129990001');
        $job = ContactForwardJob::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Due Job',
            'status' => ContactForwardJob::STATUS_ACTIVE,
            'source_type' => ContactForwardJob::SOURCE_PROMO_STUDIO,
            'source_chat_id' => '6282112488834@c.us',
            'source_provider_message_id' => 'true_6282112488834@c.us_TPL1',
            'target_contact_ids' => [$c1->id],
            'schedule_mode' => ContactForwardJob::MODE_SINGLE_RANDOM,
            'created_by_user_id' => $owner->id,
        ]);
        $run = ContactForwardRun::create([
            'contact_forward_job_id' => $job->id,
            'whatsapp_account_id' => $account->id,
            'session_number' => 1,
            'scheduled_at' => now('UTC')->subMinute(),
            'expires_at' => now('UTC')->addHours(24),
            'status' => ContactForwardRun::STATUS_SCHEDULED,
            'total_contacts' => 1,
        ]);
        ContactForwardDelivery::create([
            'contact_forward_run_id' => $run->id,
            'whatsapp_account_id' => $account->id,
            'contact_id' => $c1->id,
            'chat_id' => $c1->external_chat_id,
            'contact_name_snapshot' => 'Andi',
            'phone_snapshot' => $c1->phone_e164,
            'scheduled_at' => now('UTC')->subSeconds(30),
            'status' => ContactForwardDelivery::STATUS_PENDING,
        ]);

        $summary = app(ContactForwardOrchestratorService::class)->tick();
        $this->assertSame(1, $summary['promoted_scheduled']);
        $this->assertSame(1, $summary['promoted_running']);
        $this->assertSame(ContactForwardRun::STATUS_RUNNING, $run->fresh()->status);
    }
}

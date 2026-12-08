<?php

namespace Tests\Feature\Domains\GroupForwarding;

use App\Domains\GroupForwarding\Jobs\ProcessGroupForwardNextDeliveryJob;
use App\Domains\GroupForwarding\Services\GroupForwardOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupForwardScheduleService;
use App\Domains\GroupForwarding\Services\WhatsappGroupSyncService;
use App\Domains\Inbox\Services\InboundEventHandler;
use App\Domains\Waha\Contracts\WahaContactDirectoryInterface;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Domains\Waha\Data\WahaChatEntry;
use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaGroupEntry;
use App\Domains\Waha\Data\WahaGroupJoinInfo;
use App\Domains\Waha\Data\WahaGroupJoinResult;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardJob;
use App\Models\GroupForwardRun;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GroupForwardingTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): WhatsappAccount
    {
        return WhatsappAccount::create(array_merge([
            'label' => 'CS Grup',
            'waha_session_name' => 'cs_grup',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'timezone' => 'Asia/Jakarta',
            'broadcast_delay_min_sec' => 15,
            'broadcast_delay_max_sec' => 20,
            'broadcast_batch_size' => 10,
            'broadcast_batch_cooldown_min_sec' => 600,
            'broadcast_batch_cooldown_max_sec' => 600,
            'broadcast_hourly_limit' => 30,
            'broadcast_daily_limit' => 100,
            'broadcast_window_start' => '00:00:00',
            'broadcast_window_end' => '24:00:00',
            'broadcast_circuit_breaker_threshold' => 2,
        ], $overrides));
    }

    private function makeInboxMessage(
        WhatsappAccount $account,
        string $providerMessageId,
        string $body = 'Promo dari supplier',
        string $chatId = '62812@c.us',
    ): Message {
        $contact = Contact::firstOrCreate(
            ['whatsapp_account_id' => $account->id, 'external_chat_id' => $chatId],
            ['phone_e164' => '+'.preg_replace('/\D+/', '', $chatId), 'display_name' => 'Supplier Utama'],
        );
        $conv = Conversation::firstOrCreate(
            ['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id],
            ['mode' => Conversation::MODE_BOT, 'mode_version' => 1],
        );

        return Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'provider_message_id' => $providerMessageId,
            'body' => $body,
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
            'created_at' => now('UTC'),
        ]);
    }

    public function test_sync_groups_preserves_tags_marks_read_only_and_left_groups(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036301@g.us',
            'subject' => 'Grup Lama',
            'is_announce' => false,
            'is_member' => true,
            'tags' => ['promo-utama'],
        ]);
        WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036399@g.us',
            'subject' => 'Grup Keluar',
            'is_announce' => false,
            'is_member' => true,
            'tags' => [],
        ]);

        $this->app->instance(WahaGroupGatewayInterface::class, new class implements WahaGroupGatewayInterface
        {
            public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array
            {
                return $offset === 0 ? [
                    new WahaGroupEntry('12036301@g.us', 'Grup Jual Beli Baru', false, 80),
                    new WahaGroupEntry('12036302@g.us', 'Grup Pengumuman', true, 50),
                ] : [];
            }

            public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult
            {
                return new WahaSendResult('fwd_1');
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 20): array
            {
                return [];
            }

            public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo
            {
                return null;
            }

            public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult
            {
                return new WahaGroupJoinResult('12036301@g.us');
            }
        });

        $summary = app(WhatsappGroupSyncService::class)->syncGroups($owner, $account);

        $this->assertSame(2, $summary['synced']);
        $this->assertSame(1, $summary['active_writable']);
        $this->assertSame(1, $summary['read_only']);
        $this->assertSame(1, $summary['left_marked']);

        $g1 = WhatsappGroup::where('group_jid', '12036301@g.us')->firstOrFail();
        $this->assertSame('Grup Jual Beli Baru', $g1->subject);
        $this->assertSame(['promo-utama'], $g1->tags); // preserved!
        $this->assertTrue($g1->is_member);

        $gLeft = WhatsappGroup::where('group_jid', '12036399@g.us')->firstOrFail();
        $this->assertFalse($gLeft->is_member);
    }

    public function test_multi_once_and_recurring_schedules_materialize_lazily_and_skip_missed_on_resume(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $g1 = WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036301@g.us',
            'subject' => 'Grup A',
            'is_announce' => false,
            'is_member' => true,
        ]);
        $g2 = WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036302@g.us',
            'subject' => 'Grup B',
            'is_announce' => false,
            'is_member' => true,
        ]);

        $service = app(GroupForwardScheduleService::class);
        $this->makeInboxMessage($account, 'false_62812@c.us_SRC1', 'Promo dari supplier');
        $this->makeInboxMessage($account, 'false_62812@c.us_SRC2', 'Promo panjang');
        $tomorrowWib = CarbonImmutable::now('Asia/Jakarta')->addDay();
        $dayAfterWib = $tomorrowWib->addDay();

        // Multi-once with 2 future slots (deliveries NOT materialized yet!)
        $multiJob = $service->createJob($owner, $account, [
            'name' => 'Forward Multi Slot',
            'source_type' => GroupForwardJob::SOURCE_INBOX,
            'source_chat_id' => '62812@c.us',
            'source_provider_message_id' => 'false_62812@c.us_SRC1',
            'source_preview' => 'Promo dari supplier',
            'target_group_jids' => ['12036301@g.us', '12036302@g.us'],
            'schedule_mode' => GroupForwardJob::MODE_MULTI_ONCE,
            'scheduled_slots_wib' => [
                $tomorrowWib->format('Y-m-d').' 10:00',
                $dayAfterWib->format('Y-m-d').' 19:00',
            ],
        ]);

        $this->assertCount(2, $multiJob->runs);
        $this->assertSame(0, GroupForwardDelivery::where('group_forward_run_id', $multiJob->runs[0]->id)->count());

        // Group B later becomes read-only before run materializes -> automatically marked skipped!
        $g2->update(['is_announce' => true]);
        $service->materializeDeliveriesForRun($multiJob->runs[0]);
        $this->assertDatabaseHas('group_forward_deliveries', [
            'group_forward_run_id' => $multiJob->runs[0]->id,
            'group_jid' => '12036301@g.us',
            'status' => GroupForwardDelivery::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('group_forward_deliveries', [
            'group_forward_run_id' => $multiJob->runs[0]->id,
            'group_jid' => '12036302@g.us',
            'status' => GroupForwardDelivery::STATUS_SKIPPED,
            'skip_or_fail_reason' => 'group_admin_only',
        ]);

        // Pause job, simulate run[0] missed by 1 hour, then resume -> run[0] cancelled as missed_while_paused, run[1] resumed!
        $service->pauseJob($owner, $multiJob);
        $multiJob->runs[0]->update(['scheduled_at' => CarbonImmutable::now('UTC')->subHour()]);
        $resumed = $service->resumeJob($owner, $multiJob);
        $this->assertSame(GroupForwardRun::STATUS_CANCELLED, $resumed->runs[0]->status);
        $this->assertSame('missed_while_paused', $resumed->runs[0]->paused_reason);
        $this->assertSame(GroupForwardRun::STATUS_SCHEDULED, $resumed->runs[1]->status);

        // Recurring mode: > 90 days rejected
        try {
            $service->createJob($owner, $account, [
                'name' => 'Too Long Recurring',
                'source_type' => GroupForwardJob::SOURCE_INBOX,
                'source_chat_id' => '62812@c.us',
                'source_provider_message_id' => 'false_62812@c.us_SRC2',
                'target_group_jids' => ['12036301@g.us'],
                'schedule_mode' => GroupForwardJob::MODE_RECURRING,
                'days_of_week' => [1, 3, 5],
                'times_wib' => ['10:00'],
                'start_date' => $tomorrowWib->format('Y-m-d'),
                'end_date' => $tomorrowWib->addDays(120)->format('Y-m-d'),
            ]);
            $this->fail('Expected ValidationException for > 90 days recurring span.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Invalid calendar date (e.g. Feb 31) must be rejected instead of overflowing silently
        try {
            $service->createJob($owner, $account, [
                'name' => 'Invalid Date Recurring',
                'source_type' => GroupForwardJob::SOURCE_WAHA_CHAT,
                'source_chat_id' => '12036355@g.us',
                'source_provider_message_id' => 'false_12036355@g.us_SRC_BADDATE',
                'target_group_jids' => ['12036301@g.us'],
                'schedule_mode' => GroupForwardJob::MODE_RECURRING,
                'days_of_week' => [1, 3, 5],
                'times_wib' => ['10:00'],
                'start_date' => '2026-02-28',
                'end_date' => '2026-02-31',
            ]);
            $this->fail('Expected ValidationException for invalid calendar date 2026-02-31.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Valid 14-day recurring schedule creates concrete runs
        $recJob = $service->createJob($owner, $account, [
            'name' => 'Rutin Harian 3 Hari',
            'source_type' => GroupForwardJob::SOURCE_WAHA_CHAT,
            'source_chat_id' => '12036355@g.us',
            'source_provider_message_id' => 'false_12036355@g.us_SRC3',
            'target_group_jids' => ['12036301@g.us'],
            'schedule_mode' => GroupForwardJob::MODE_RECURRING,
            'days_of_week' => [0, 1, 2, 3, 4, 5, 6],
            'times_wib' => ['09:00', '19:00'],
            'start_date' => $tomorrowWib->format('Y-m-d'),
            'end_date' => $tomorrowWib->addDays(2)->format('Y-m-d'),
        ]);
        $this->assertCount(6, $recJob->runs);
    }

    public function test_worker_respects_combined_quota_skips_403_without_tripping_breaker_handles_ack_and_exclusivity(): void
    {
        Queue::fake();

        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount([
            'broadcast_hourly_limit' => 2,
            'broadcast_daily_limit' => 5,
            'broadcast_circuit_breaker_threshold' => 2,
        ]);

        // 1 existing CampaignRecipient submitted 10 min ago counts toward combined hourly limit (1/2)
        $runningCamp = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Camp Running',
            'status' => Campaign::STATUS_RUNNING,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Hi',
            'content_fingerprint' => hash('sha256', 'text|Hi|'),
            'created_by_user_id' => $owner->id,
        ]);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111@c.us',
            'phone_e164' => '+628111',
        ]);
        CampaignRecipient::create([
            'campaign_id' => $runningCamp->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_SUBMITTED,
            'submitted_at' => CarbonImmutable::now('UTC')->subMinutes(10),
        ]);

        foreach (['12036301@g.us' => 'Grup Admin Only 403', '12036302@g.us' => 'Grup Sukses', '12036303@g.us' => 'Grup Kuota Tunda'] as $jid => $subj) {
            WhatsappGroup::create([
                'whatsapp_account_id' => $account->id,
                'group_jid' => $jid,
                'subject' => $subj,
                'is_announce' => false,
                'is_member' => true,
            ]);
        }

        $service = app(GroupForwardScheduleService::class);
        $this->makeInboxMessage($account, 'false_628111@c.us_ORIG', 'Promo forward sekarang', '628111@c.us');
        $job = $service->createJob($owner, $account, [
            'name' => 'Forward Sekarang',
            'source_type' => GroupForwardJob::SOURCE_INBOX,
            'source_chat_id' => '628111@c.us',
            'source_provider_message_id' => 'false_628111@c.us_ORIG',
            'target_group_jids' => ['12036301@g.us', '12036302@g.us', '12036303@g.us'],
            'schedule_mode' => GroupForwardJob::MODE_NOW,
        ]);

        // Cross-feature exclusivity: while Campaign is running, GroupForwardRun MUST NOT promote!
        $orchestrator = app(GroupForwardOrchestratorService::class);
        $this->assertNull($orchestrator->promoteNextQueuedForAccount($account));

        // Finish campaign -> now GroupForwardRun promotes cleanly
        $runningCamp->update(['status' => Campaign::STATUS_COMPLETED]);
        $run = $orchestrator->promoteNextQueuedForAccount($account);
        $this->assertNotNull($run);
        $this->assertSame(GroupForwardRun::STATUS_RUNNING, $run->status);

        $this->app->instance(WahaGroupGatewayInterface::class, new class implements WahaGroupGatewayInterface
        {
            public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array { return []; }
            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 20): array { return []; }
            public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo { return null; }
            public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult { return new WahaGroupJoinResult('12036301@g.us'); }
            public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult
            {
                if ($chatId === '12036301@g.us') {
                    throw new WahaClientException('WAHA API error (403): Admin only', 403);
                }

                return new WahaSendResult('true_12036302@g.us_FWD_OK');
            }
        });

        // Delivery #1 -> 403 -> marked skipped, consecutive_failures remains 0!
        app()->call([new ProcessGroupForwardNextDeliveryJob($run->id), 'handle']);
        $run->refresh();
        $this->assertSame(0, $run->consecutive_failures);
        $this->assertDatabaseHas('group_forward_deliveries', [
            'group_forward_run_id' => $run->id,
            'group_jid' => '12036301@g.us',
            'status' => GroupForwardDelivery::STATUS_SKIPPED,
            'skip_or_fail_reason' => 'group_admin_only',
        ]);

        // Delivery #2 -> succeeds (now combined hourly count = 1 campaign + 1 group = 2/2)
        app()->call([new ProcessGroupForwardNextDeliveryJob($run->id), 'handle']);
        $this->assertDatabaseHas('group_forward_deliveries', [
            'group_forward_run_id' => $run->id,
            'group_jid' => '12036302@g.us',
            'status' => GroupForwardDelivery::STATUS_SUBMITTED,
            'provider_message_id' => 'true_12036302@g.us_FWD_OK',
        ]);

        // Delivery #3 -> hits combined hourly quota (2/2) -> deferred with next_dispatch_at!
        app()->call([new ProcessGroupForwardNextDeliveryJob($run->id), 'handle']);
        $run->refresh();
        $this->assertSame(GroupForwardRun::STATUS_RUNNING, $run->status);
        $this->assertNotNull($run->next_dispatch_at);
        $this->assertStringContainsString('Kuota per jam tercapai', (string) $run->pacing_status_note);

        // Webhook ACK level 2 confirms group delivery
        $we = WebhookEvent::create([
            'whatsapp_account_id' => $account->id,
            'waha_session_name' => $account->waha_session_name,
            'event_type' => 'message.ack',
            'dedup_key' => hash('sha256', 'ack|fwd_ok|2'),
            'processing_status' => WebhookEvent::STATUS_RECEIVED,
            'received_at' => now('UTC'),
        ]);
        app(InboundEventHandler::class)->handle($we->id, new NormalizedWahaEvent(
            eventType: 'message.ack',
            sessionName: $account->waha_session_name,
            dedupKey: $we->dedup_key,
            providerMessageId: 'true_12036302@g.us_FWD_OK',
            externalChatId: '12036302@g.us',
            externalLid: null,
            phoneE164: null,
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
        ));
        $this->assertDatabaseHas('group_forward_deliveries', [
            'provider_message_id' => 'true_12036302@g.us_FWD_OK',
            'status' => GroupForwardDelivery::STATUS_CONFIRMED,
            'ack_level' => 2,
        ]);

        // Post-restore lock pauses active group forward runs and jobs
        Artisan::call('app:post-restore-lock');
        $run->refresh();
        $this->assertSame(GroupForwardRun::STATUS_PAUSED, $run->status);
        $this->assertSame('post_restore_lock', $run->paused_reason);
        $this->assertSame(GroupForwardJob::STATUS_PAUSED, $job->fresh()->status);

        // Resuming job while account still requires manual verification must fail
        try {
            $service->resumeJob($owner, $job->fresh());
            $this->fail('Expected ValidationException when resuming job on unverified account.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_http_endpoints_enforce_owner_rbac_and_support_source_browsing_and_resolution(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();
        $account = $this->makeAccount();
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $group = WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036301@g.us',
            'subject' => 'Grup Publik 1',
            'is_announce' => false,
            'is_member' => true,
        ]);

        // Inbox message available as source
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234@c.us',
            'phone_e164' => '+6281234',
            'display_name' => 'Supplier A',
        ]);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);
        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'provider_message_id' => 'false_6281234@c.us_INBOX1',
            'body' => 'Promo stok baru hari ini',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
            'created_at' => now('UTC'),
        ]);

        $this->app->instance(WahaContactDirectoryInterface::class, new class implements WahaContactDirectoryInterface
        {
            public function listContacts(string $sessionName, int $limit = 500, int $offset = 0): array { return []; }
            public function listLids(string $sessionName, int $limit = 1000, int $offset = 0): array { return []; }
            public function listChats(string $sessionName, int $limit = 500, int $offset = 0): array
            {
                return [new WahaChatEntry('12036388@g.us', 'Grup Supplier', time())];
            }
        });

        $this->app->instance(WahaGroupGatewayInterface::class, new class implements WahaGroupGatewayInterface
        {
            public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array { return []; }
            public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult
            {
                throw new WahaAmbiguousTimeoutException('Timeout');
            }
            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 20): array
            {
                return [new WahaChatMessage('false_12036388@g.us_GRPMSG1', false, 'Info promo grup', CarbonImmutable::now('UTC'), true, 'image/jpeg', 'Budi')];
            }

            public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo { return null; }
            public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult { return new WahaGroupJoinResult('12036301@g.us'); }
        });

        // Admin gets 403
        $this->actingAs($admin)->get('/group-forwards')->assertStatus(403);
        $this->actingAs($admin)->post('/group-forwards/sync-groups', ['whatsapp_account_id' => $account->id])->assertStatus(403);

        // Owner can browse Inbox & WAHA source messages + update group tags
        $this->actingAs($owner)
            ->getJson("/group-forwards/source-messages?whatsapp_account_id={$account->id}&source_type=inbox")
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.provider_message_id', 'false_6281234@c.us_INBOX1');

        $this->actingAs($owner)
            ->getJson("/group-forwards/source-chats?whatsapp_account_id={$account->id}")
            ->assertOk()
            ->assertJsonPath('chats.0.chat_id', '12036388@g.us');

        $this->actingAs($owner)
            ->getJson("/group-forwards/source-messages?whatsapp_account_id={$account->id}&source_type=waha_chat&chat_id=12036388@g.us")
            ->assertOk()
            ->assertJsonPath('messages.0.provider_message_id', 'false_12036388@g.us_GRPMSG1');

        $this->actingAs($owner)
            ->patch("/group-forwards/groups/{$group->id}/tags", ['tags' => 'promo, jual-beli'])
            ->assertRedirect();
        $this->assertEqualsCanonicalizing(['promo', 'jual-beli'], $group->fresh()->tags);

        // Owner Inertia pages render 200 OK
        $this->actingAs($owner)->get('/group-forwards')->assertOk();
        $this->actingAs($owner)->get('/group-forwards/create')->assertOk();

        // Tampered Inbox message ID not belonging to this account is rejected
        $this->actingAs($owner)->post('/group-forwards', [
            'whatsapp_account_id' => $account->id,
            'name' => 'Cross Account Tamper',
            'source_type' => GroupForwardJob::SOURCE_INBOX,
            'source_chat_id' => '628999@c.us',
            'source_provider_message_id' => 'non_existent_msg_id',
            'target_group_jids' => ['12036301@g.us'],
            'schedule_mode' => GroupForwardJob::MODE_NOW,
        ])->assertSessionHasErrors('source_provider_message_id');
    }

    public function test_group_forward_ignores_working_hours_window_and_supports_24_hourly_recurring_times(): void
    {
        Queue::fake();

        $owner = User::factory()->owner()->create();
        // Account configured with a strict 09:00-10:00 WIB window (so outside working hours almost all day)
        $account = $this->makeAccount([
            'broadcast_window_start' => '09:00:00',
            'broadcast_window_end' => '10:00:00',
            'broadcast_hourly_limit' => 30,
            'broadcast_daily_limit' => 100,
        ]);

        // 1. OutboundPacingService blocks campaign at 23:30 WIB when enforceSendingWindow = true,
        //    but ALLOWS group forward at 23:30 WIB when enforceSendingWindow = false!
        $pacing = app(\App\Domains\Outbound\Services\OutboundPacingService::class);
        $lateNightUtc = CarbonImmutable::create(2026, 12, 8, 23, 30, 0, 'Asia/Jakarta')->setTimezone('UTC');

        $campaignDecision = $pacing->evaluateBeforeSend($account, 0, 0, 0, $lateNightUtc, enforceSendingWindow: true);
        $this->assertSame(\App\Domains\Outbound\Data\PacingPreCheckDecision::ACTION_DEFER, $campaignDecision->action);
        $this->assertSame('quiet_hours', $campaignDecision->reason);

        $forwardDecision = $pacing->evaluateBeforeSend($account, 0, 0, 0, $lateNightUtc, enforceSendingWindow: false);
        $this->assertSame(\App\Domains\Outbound\Data\PacingPreCheckDecision::ACTION_ALLOW, $forwardDecision->action);

        // 2. Worker actually sends GroupForwardDelivery even when broadcast_window is tight (e.g. 00:01-00:02)
        $account->update([
            'broadcast_window_start' => '00:01:00',
            'broadcast_window_end' => '00:02:00',
        ]);
        WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036377@g.us',
            'subject' => 'Grup 24 Jam',
            'is_announce' => false,
            'is_member' => true,
        ]);

        $this->app->instance(WahaGroupGatewayInterface::class, new class implements WahaGroupGatewayInterface
        {
            public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array { return []; }
            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 20): array { return []; }
            public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo { return null; }
            public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult { return new WahaGroupJoinResult('12036301@g.us'); }
            public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult
            {
                return new WahaSendResult('true_12036377@g.us_NIGHT_OK');
            }
        });

        $service = app(GroupForwardScheduleService::class);
        $nowJob = $service->createJob($owner, $account, [
            'name' => 'Forward 24 Jam',
            'source_type' => GroupForwardJob::SOURCE_WAHA_CHAT,
            'source_chat_id' => '12036355@g.us',
            'source_provider_message_id' => 'false_12036355@g.us_NIGHT1',
            'target_group_jids' => ['12036377@g.us'],
            'schedule_mode' => GroupForwardJob::MODE_NOW,
        ]);
        $run = app(GroupForwardOrchestratorService::class)->promoteNextQueuedForAccount($account);
        $this->assertNotNull($run);

        app()->call([new ProcessGroupForwardNextDeliveryJob($run->id), 'handle']);
        $this->assertDatabaseHas('group_forward_deliveries', [
            'group_forward_run_id' => $run->id,
            'group_jid' => '12036377@g.us',
            'status' => GroupForwardDelivery::STATUS_SUBMITTED,
            'provider_message_id' => 'true_12036377@g.us_NIGHT_OK',
        ]);

        // 3. Recurring mode accepts 24 hourly times per day (00:00..23:00)
        $tomorrowWib = CarbonImmutable::now('Asia/Jakarta')->addDay();
        $all24Hours = array_map(static fn (int $h): string => sprintf('%02d:00', $h), range(0, 23));
        $hourlyJob = $service->createJob($owner, $account, [
            'name' => 'Forward Tiap 1 Jam 24h',
            'source_type' => GroupForwardJob::SOURCE_WAHA_CHAT,
            'source_chat_id' => '12036355@g.us',
            'source_provider_message_id' => 'false_12036355@g.us_HOURLY24',
            'target_group_jids' => ['12036377@g.us'],
            'schedule_mode' => GroupForwardJob::MODE_RECURRING,
            'days_of_week' => [(int) $tomorrowWib->dayOfWeek],
            'times_wib' => $all24Hours,
            'start_date' => $tomorrowWib->format('Y-m-d'),
            'end_date' => $tomorrowWib->format('Y-m-d'),
        ]);
        $this->assertCount(24, $hourlyJob->runs);
    }
}

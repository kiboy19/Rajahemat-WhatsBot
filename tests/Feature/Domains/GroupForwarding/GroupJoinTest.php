<?php

namespace Tests\Feature\Domains\GroupForwarding;

use App\Domains\GroupForwarding\Jobs\ProcessGroupJoinNextItemJob;
use App\Domains\GroupForwarding\Services\GroupJoinOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupJoinService;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Data\WahaGroupEntry;
use App\Domains\Waha\Data\WahaGroupJoinInfo;
use App\Domains\Waha\Data\WahaGroupJoinResult;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\Campaign;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GroupJoinTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): WhatsappAccount
    {
        return WhatsappAccount::create(array_merge([
            'label' => 'CS AutoJoin',
            'waha_session_name' => 'cs_autojoin',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'timezone' => 'Asia/Jakarta',
        ], $overrides));
    }

    public function test_extracts_deduplicates_invite_links_and_enforces_max_limit(): void
    {
        $service = app(GroupJoinService::class);
        $raw = <<<'TXT'
        Halo ini daftar grup promo:
        1. https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv?mode=ac_t
        2. chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv (duplikat!)
        3. https://chat.whatsapp.com/invite/ZyXwVuTsRqPoNmLkJiHgFe
        BareCode1234567890ABCD
        5. teks biasa bukan link
        TXT;

        $links = $service->extractInviteLinks($raw);
        $this->assertCount(3, $links);
        $this->assertSame('AbCdEfGhIjKlMnOpQrStUv', $links[0]['code']);
        $this->assertSame('https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv', $links[0]['url']);
        $this->assertSame('ZyXwVuTsRqPoNmLkJiHgFe', $links[1]['code']);
        $this->assertSame('BareCode1234567890ABCD', $links[2]['code']);

        // > 50 links rejected
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();
        $tooMany = implode("\n", array_map(
            static fn (int $i): string => sprintf('https://chat.whatsapp.com/InviteCodeGroup%07d', $i),
            range(1, 51),
        ));

        try {
            $service->createBatch($owner, $account, ['links_text' => $tooMany]);
            $this->fail('Expected ValidationException when > 50 links.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_worker_processes_joins_upserts_whatsapp_groups_classifies_statuses_and_triggers_cooldown_and_breaker(): void
    {
        Queue::fake();

        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        // Pre-existing group to verify tags are merged (not overwritten)
        WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '12036301@g.us',
            'subject' => 'Nama Lama',
            'is_announce' => false,
            'is_member' => false,
            'tags' => ['existing-tag'],
        ]);

        // Running campaign blocks promotion (3-way mutual exclusion)
        $camp = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Active Camp',
            'status' => Campaign::STATUS_RUNNING,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo',
            'content_fingerprint' => hash('sha256', 'text|Halo|'),
            'created_by_user_id' => $owner->id,
        ]);

        $service = app(GroupJoinService::class);
        $batch = $service->createBatch($owner, $account, [
            'name' => 'Batch Promo 1',
            'links_text' => implode("\n", [
                'https://chat.whatsapp.com/CodeJoinedSuccess11111',
                'https://chat.whatsapp.com/CodeInvalidRevoked2222',
                'https://chat.whatsapp.com/CodeAlreadyMember33333',
                'https://chat.whatsapp.com/CodePendingApproval444',
                'https://chat.whatsapp.com/CodeTransientErr555555',
            ]),
            'auto_tags' => 'jual-beli, promo-baru',
            'delay_min_sec' => 20,
            'delay_max_sec' => 25,
            'batch_size' => 2,
            'batch_cooldown_min_sec' => 600,
            'batch_cooldown_max_sec' => 600,
        ]);

        $orchestrator = app(GroupJoinOrchestratorService::class);
        $this->assertNull($orchestrator->promoteNextQueuedForAccount($account));

        // Finish campaign -> now join batch promotes cleanly
        $camp->update(['status' => Campaign::STATUS_COMPLETED]);
        $promoted = $orchestrator->promoteNextQueuedForAccount($account);
        $this->assertNotNull($promoted);
        $this->assertSame(GroupJoinBatch::STATUS_RUNNING, $promoted->status);

        $this->app->instance(WahaGroupGatewayInterface::class, new class implements WahaGroupGatewayInterface
        {
            public function listGroups(string $sessionName, int $limit = 200, int $offset = 0): array { return []; }
            public function forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult { return new WahaSendResult('ok'); }
            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 20): array { return []; }

            public function getGroupJoinInfo(string $sessionName, string $inviteCodeOrUrl): ?WahaGroupJoinInfo
            {
                if (str_contains($inviteCodeOrUrl, 'CodeJoinedSuccess11111')) {
                    return new WahaGroupJoinInfo('12036301@g.us', 'Grup Jual Beli Solo', false, 120);
                }
                if (str_contains($inviteCodeOrUrl, 'CodePendingApproval444')) {
                    return new WahaGroupJoinInfo('12036304@g.us', 'Grup Reseller VIP', false, 50);
                }

                return null;
            }

            public function joinGroup(string $sessionName, string $inviteCodeOrUrl): WahaGroupJoinResult
            {
                if (str_contains($inviteCodeOrUrl, 'CodeJoinedSuccess11111')) {
                    return new WahaGroupJoinResult('12036301@g.us', false, 'OK');
                }
                if (str_contains($inviteCodeOrUrl, 'CodeInvalidRevoked2222')) {
                    throw new WahaClientException('Invite link revoked or expired', 410);
                }
                if (str_contains($inviteCodeOrUrl, 'CodeAlreadyMember33333')) {
                    throw new WahaClientException('Already a participant in group', 409);
                }
                if (str_contains($inviteCodeOrUrl, 'CodePendingApproval444')) {
                    return new WahaGroupJoinResult('12036304@g.us', true, 'Membership approval required');
                }

                throw new WahaClientException('Too Many Requests', 429);
            }
        });

        // 1. Joined -> upserted into whatsapp_groups with merged tags!
        app()->call([new ProcessGroupJoinNextItemJob($batch->id), 'handle']);
        $this->assertDatabaseHas('group_join_items', [
            'invite_code' => 'CodeJoinedSuccess11111',
            'status' => GroupJoinItem::STATUS_JOINED,
            'joined_group_jid' => '12036301@g.us',
            'group_subject' => 'Grup Jual Beli Solo',
        ]);
        $group = WhatsappGroup::where('group_jid', '12036301@g.us')->firstOrFail();
        $this->assertTrue($group->is_member);
        $this->assertSame('Grup Jual Beli Solo', $group->subject);
        $this->assertEqualsCanonicalizing(['existing-tag', 'jual-beli', 'promo-baru'], $group->tags);

        // 2. Invalid/revoked link -> invalid_or_expired, consecutive_failures remains 0!
        app()->call([new ProcessGroupJoinNextItemJob($batch->id), 'handle']);
        $batch->refresh();
        $this->assertSame(0, $batch->consecutive_failures);
        $this->assertDatabaseHas('group_join_items', [
            'invite_code' => 'CodeInvalidRevoked2222',
            'status' => GroupJoinItem::STATUS_INVALID_OR_EXPIRED,
        ]);

        // 3. Already member -> already_member, consecutive_failures remains 0!
        app()->call([new ProcessGroupJoinNextItemJob($batch->id), 'handle']);
        $this->assertDatabaseHas('group_join_items', [
            'invite_code' => 'CodeAlreadyMember33333',
            'status' => GroupJoinItem::STATUS_ALREADY_MEMBER,
        ]);

        // 4. Pending approval (2nd real join -> hits batch_size=2 -> triggers batch cooldown!)
        app()->call([new ProcessGroupJoinNextItemJob($batch->id), 'handle']);
        $batch->refresh();
        $this->assertDatabaseHas('group_join_items', [
            'invite_code' => 'CodePendingApproval444',
            'status' => GroupJoinItem::STATUS_PENDING_APPROVAL,
        ]);
        $this->assertNotNull($batch->next_dispatch_at);
        $this->assertStringContainsString('Istirahat batch (2 grup)', (string) $batch->status_note);

        // Clear cooldown to process item #5 (429 transient error -> failed & completes batch with errors)
        $batch->update(['next_dispatch_at' => null]);
        app()->call([new ProcessGroupJoinNextItemJob($batch->id), 'handle']);
        $batch->refresh();
        $this->assertDatabaseHas('group_join_items', [
            'invite_code' => 'CodeTransientErr555555',
            'status' => GroupJoinItem::STATUS_FAILED,
        ]);
        $this->assertSame(GroupJoinBatch::STATUS_COMPLETED_WITH_ERRORS, $batch->status);

        // Retry failed re-queues ONLY the failed item
        $retried = $service->retryFailedItems($owner, $batch);
        $this->assertSame(GroupJoinBatch::STATUS_QUEUED, $retried->status);
        $this->assertDatabaseHas('group_join_items', [
            'invite_code' => 'CodeTransientErr555555',
            'status' => GroupJoinItem::STATUS_PENDING,
        ]);

        // Post-restore lock pauses queued/running group join batches
        Artisan::call('app:post-restore-lock');
        $this->assertSame(GroupJoinBatch::STATUS_PAUSED, $batch->fresh()->status);
        $this->assertSame('post_restore_lock', $batch->fresh()->paused_reason);
    }

    public function test_http_endpoints_enforce_owner_rbac_and_render_inertia_pages(): void
    {
        Queue::fake();

        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();
        $account = $this->makeAccount();

        $this->actingAs($admin)->get('/group-forwards/join')->assertStatus(403);
        $this->actingAs($admin)->post('/group-forwards/join', [
            'whatsapp_account_id' => $account->id,
            'links_text' => 'https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv',
        ])->assertStatus(403);

        $this->actingAs($owner)->get('/group-forwards/join')->assertOk();

        $response = $this->actingAs($owner)->post('/group-forwards/join', [
            'whatsapp_account_id' => $account->id,
            'name' => 'Join Massal Test',
            'links_text' => "https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv\nhttps://chat.whatsapp.com/ZyXwVuTsRqPoNmLkJiHgFe",
            'auto_tags' => 'promo',
        ]);
        $response->assertRedirect();

        $batch = GroupJoinBatch::query()->firstOrFail();
        $this->assertSame(2, $batch->total_links);
        $this->actingAs($owner)->get("/group-forwards/join/{$batch->id}")->assertOk();
    }
}

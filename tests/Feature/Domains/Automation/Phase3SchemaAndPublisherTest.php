<?php

namespace Tests\Feature\Domains\Automation;

use App\Domains\Automation\Services\AccountConfigPublisher;
use App\Domains\Automation\Services\AccountConfigValidator;
use App\Models\AccountConfigSnapshot;
use App\Models\AuditLog;
use App\Models\BusinessHour;
use App\Models\CatalogItem;
use App\Models\Holiday;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3SchemaAndPublisherTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase3_tables_models_and_unique_constraints_work(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        BusinessHour::create([
            'whatsapp_account_id' => $account->id,
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'is_active' => true,
        ]);

        Holiday::create([
            'whatsapp_account_id' => $account->id,
            'holiday_date' => '2026-12-25',
            'name' => 'Libur Natal',
            'custom_message' => 'Kami libur Natal.',
            'reopen_date' => '2026-12-26',
            'is_active' => true,
        ]);

        $item = CatalogItem::create([
            'whatsapp_account_id' => $account->id,
            'category' => 'Paket Hemat',
            'name' => 'Paket A',
            'short_description' => 'Hemat 50%',
            'product_url' => 'https://rajahemat.id/paket-a',
            'is_active' => true,
        ]);

        $root = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Menu Utama',
            'body_template' => 'Selamat datang di Rajahemat!',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);

        KeywordRule::create([
            'whatsapp_account_id' => $account->id,
            'normalized_keyword' => 'harga',
            'match_type' => KeywordRule::MATCH_EXACT,
            'priority' => 10,
            'action_type' => KeywordRule::ACTION_SHOW_CATALOG_ITEM,
            'target_catalog_item_id' => $item->id,
            'is_active' => true,
        ]);

        $snap = AccountConfigSnapshot::create([
            'whatsapp_account_id' => $account->id,
            'version' => 1,
            'payload_json' => ['business_hours' => []],
            'published_by_user_id' => $owner->id,
            'published_at' => now('UTC'),
        ]);

        $account->update(['active_config_snapshot_id' => $snap->id]);
        $account->refresh();

        $this->assertSame(1, $account->businessHours()->count());
        $this->assertSame(1, $account->holidays()->count());
        $this->assertSame(1, $account->catalogItems()->count());
        $this->assertSame(1, $account->menuNodes()->count());
        $this->assertSame(1, $account->keywordRules()->count());
        $this->assertSame($snap->id, $account->activeConfigSnapshot->id);
        $this->assertSame($root->id, $account->menuNodes()->first()->id);

        // Duplicate snapshot version rejected
        $this->expectException(QueryException::class);
        AccountConfigSnapshot::create([
            'whatsapp_account_id' => $account->id,
            'version' => 1,
            'payload_json' => [],
            'published_by_user_id' => $owner->id,
            'published_at' => now('UTC'),
        ]);
    }

    public function test_validator_rejects_zero_shifts_overlapping_shifts_menu_cycles_and_reserved_keywords(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $validator = app(AccountConfigValidator::class);

        // 0 shifts + 0 root menu
        $errors = $validator->validate($account);
        $this->assertNotEmpty($errors);

        // Add overlapping shifts on Monday
        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '13:00:00', 'is_active' => true]);
        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '12:00:00', 'end_time' => '17:00:00', 'is_active' => true]);

        // Add root + cyclic children + duplicate option key
        $root = MenuNode::create(['whatsapp_account_id' => $account->id, 'title' => 'Root', 'action_type' => MenuNode::ACTION_SUBMENU, 'is_root' => true, 'is_active' => true]);
        $childA = MenuNode::create(['whatsapp_account_id' => $account->id, 'parent_id' => $root->id, 'option_key' => '1', 'title' => 'A', 'action_type' => MenuNode::ACTION_SUBMENU, 'is_active' => true]);
        $childB = MenuNode::create(['whatsapp_account_id' => $account->id, 'parent_id' => $childA->id, 'option_key' => '1', 'title' => 'B', 'action_type' => MenuNode::ACTION_SUBMENU, 'is_active' => true]);
        $childA->update(['parent_id' => $childB->id]); // cycle A <-> B!
        MenuNode::create(['whatsapp_account_id' => $account->id, 'parent_id' => $root->id, 'option_key' => '2', 'title' => 'Dup 1', 'action_type' => MenuNode::ACTION_STATIC_REPLY, 'body_template' => 'Hi', 'is_active' => true]);
        MenuNode::create(['whatsapp_account_id' => $account->id, 'parent_id' => $root->id, 'option_key' => '2', 'title' => 'Dup 2', 'action_type' => MenuNode::ACTION_STATIC_REPLY, 'body_template' => 'Hi', 'is_active' => true]);

        // Inactive catalog item referenced by menu
        $inactiveItem = CatalogItem::create([
            'whatsapp_account_id' => $account->id,
            'category' => 'Promo',
            'name' => 'Nonaktif',
            'short_description' => 'Desc',
            'is_active' => false,
        ]);
        MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'parent_id' => $root->id,
            'option_key' => '3',
            'title' => 'Item Nonaktif',
            'action_type' => MenuNode::ACTION_SHOW_CATALOG_ITEM,
            'target_catalog_item_id' => $inactiveItem->id,
            'is_active' => true,
        ]);

        // Reserved system keyword collision
        KeywordRule::create([
            'whatsapp_account_id' => $account->id,
            'normalized_keyword' => 'stop',
            'match_type' => KeywordRule::MATCH_EXACT,
            'priority' => 1,
            'action_type' => KeywordRule::ACTION_STATIC_REPLY,
            'response_text' => 'Custom',
            'is_active' => true,
        ]);

        $joined = implode("\n", $validator->validate($account));
        $this->assertStringContainsString('tumpang tindih', $joined);
        $this->assertStringContainsString('siklus', $joined);
        $this->assertStringContainsString('ganda', $joined);
        $this->assertStringContainsString('tidak aktif', $joined);
        $this->assertStringContainsString('perintah sistem', $joined);
    }

    public function test_publisher_creates_immutable_snapshot_and_draft_edits_do_not_affect_published_snapshot(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => true]);
        $root = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Menu Utama V1',
            'body_template' => 'Halo Rajahemat',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);

        $publisher = app(AccountConfigPublisher::class);
        $this->assertTrue($publisher->hasUnpublishedChanges($account));

        $snapshot = $publisher->publish($owner, $account);
        $account->refresh();

        $this->assertSame(1, $snapshot->version);
        $this->assertSame($snapshot->id, $account->active_config_snapshot_id);
        $this->assertFalse($publisher->hasUnpublishedChanges($account));
        $this->assertTrue(AuditLog::where('action', 'config.published')->exists());

        // Mutate draft WITHOUT publishing -> live snapshot MUST stay untouched (R-12)
        $root->update(['title' => 'Menu Draf Belum Terbit']);
        $this->assertTrue($publisher->hasUnpublishedChanges($account));

        $livePayload = $publisher->getActiveSnapshotPayload($account);
        $this->assertSame('Menu Utama V1', $livePayload['menu_nodes'][0]['title']);
    }

    public function test_has_unpublished_changes_ignores_postgresql_jsonb_key_reordering_and_blank_static_reply_is_rejected(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => true]);
        MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Root',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);

        $publisher = app(AccountConfigPublisher::class);
        $snapshot = $publisher->publish($owner, $account);
        $account->refresh();

        // Simulate PostgreSQL jsonb key reordering + cache flush
        $reordered = array_reverse($snapshot->payload_json, true);
        $reordered['templates'] = array_reverse($reordered['templates'], true);
        $snapshot->update(['payload_json' => $reordered]);
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertFalse($publisher->hasUnpublishedChanges($account));

        // Blank response_text on static_reply keyword must fail validator
        KeywordRule::create([
            'whatsapp_account_id' => $account->id,
            'normalized_keyword' => 'kosong',
            'match_type' => KeywordRule::MATCH_EXACT,
            'priority' => 10,
            'action_type' => KeywordRule::ACTION_STATIC_REPLY,
            'response_text' => '   ',
            'is_active' => true,
        ]);

        $errors = implode("\n", app(AccountConfigValidator::class)->validate($account));
        $this->assertStringContainsString('teks balasan', mb_strtolower($errors));
    }
}

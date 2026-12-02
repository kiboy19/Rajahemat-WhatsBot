<?php

namespace Tests\Feature\Domains\Automation;

use App\Models\AccountConfigSnapshot;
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
}

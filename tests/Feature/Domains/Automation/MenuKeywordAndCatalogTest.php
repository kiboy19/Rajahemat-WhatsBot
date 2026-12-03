<?php

namespace Tests\Feature\Domains\Automation;

use App\Domains\Automation\Services\AccountConfigPublisher;
use App\Domains\Automation\Services\CatalogRenderer;
use App\Domains\Automation\Services\KeywordMatcher;
use App\Domains\Automation\Services\MenuNavigator;
use App\Models\BusinessHour;
use App\Models\CatalogItem;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuKeywordAndCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_menu_navigation_traverses_submenu_returns_to_parent_and_keeps_leaf_state_on_category_list(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => true]);

        $activeItem = CatalogItem::create([
            'whatsapp_account_id' => $account->id,
            'category' => 'Paket Hemat',
            'name' => 'Paket Hemat A',
            'short_description' => 'Diskon 30%',
            'product_url' => 'https://rajahemat.id/paket-a',
            'is_active' => true,
        ]);
        $inactiveItem = CatalogItem::create([
            'whatsapp_account_id' => $account->id,
            'category' => 'Paket Hemat',
            'name' => 'Paket Habis B',
            'short_description' => 'Tidak tersedia',
            'is_active' => false,
        ]);

        $root = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Menu Utama',
            'body_template' => 'Halo Rajahemat!',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);
        $produkMenu = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'parent_id' => $root->id,
            'option_key' => '1',
            'title' => 'Lihat Produk',
            'body_template' => 'Pilih kategori produk:',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_active' => true,
        ]);
        MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'parent_id' => $produkMenu->id,
            'option_key' => '1',
            'title' => 'Paket Hemat',
            'action_type' => MenuNode::ACTION_SHOW_CATALOG_CATEGORY,
            'target_category' => 'Paket Hemat',
            'is_active' => true,
        ]);

        $snapshot = app(AccountConfigPublisher::class)->publish($owner, $account)->payload_json;
        $navigator = app(MenuNavigator::class);

        // MENU -> root
        $r1 = $navigator->handle($account, $snapshot, null, 'menu');
        $this->assertTrue($r1['matched']);
        $this->assertSame($root->id, $r1['next_menu_node_id']);
        $this->assertStringContainsString('1. Lihat Produk', $r1['reply_text']);

        // Pick 1 -> submenu Produk
        $r2 = $navigator->handle($account, $snapshot, $root->id, '1');
        $this->assertTrue($r2['matched']);
        $this->assertSame($produkMenu->id, $r2['next_menu_node_id']);
        $this->assertStringContainsString('1. Paket Hemat', $r2['reply_text']);

        // Pick 1 -> flat category list (active items only, inactive hidden live!) AND stays on $produkMenu->id!
        $r3 = $navigator->handle($account, $snapshot, $produkMenu->id, '1');
        $this->assertTrue($r3['matched']);
        $this->assertSame($produkMenu->id, $r3['next_menu_node_id']);
        $this->assertStringContainsString('Paket Hemat A', $r3['reply_text']);
        $this->assertStringContainsString('https://rajahemat.id/paket-a', $r3['reply_text']);
        $this->assertStringNotContainsString($inactiveItem->name, $r3['reply_text']);

        // Live deactivation immediately hides activeItem without re-publish!
        $activeItem->update(['is_active' => false]);
        $r3Empty = $navigator->handle($account, $snapshot, $produkMenu->id, '1');
        $this->assertStringContainsString('tidak tersedia', mb_strtolower($r3Empty['reply_text']));

        // 0 or KEMBALI -> back to root
        $r4 = $navigator->handle($account, $snapshot, $produkMenu->id, '0');
        $this->assertSame($root->id, $r4['next_menu_node_id']);

        // ADMIN -> handoff
        $r5 = $navigator->handle($account, $snapshot, $produkMenu->id, 'admin');
        $this->assertTrue($r5['handoff_admin']);
        $this->assertNull($r5['next_menu_node_id']);
    }

    public function test_deleted_active_menu_node_in_new_snapshot_gracefully_resets_to_root(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => true]);

        $root = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Menu Utama Baru',
            'body_template' => 'Halo!',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);

        $snapshot = app(AccountConfigPublisher::class)->publish($owner, $account)->payload_json;
        $res = app(MenuNavigator::class)->handle($account, $snapshot, 99999, '1');

        $this->assertTrue($res['matched']);
        $this->assertSame($root->id, $res['next_menu_node_id']);
        $this->assertStringContainsString('Menu Utama Baru', $res['reply_text']);
    }

    public function test_deactivated_catalog_item_returns_polite_unavailable_message(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $item = CatalogItem::create([
            'whatsapp_account_id' => $account->id,
            'category' => 'Promo',
            'name' => 'Produk X',
            'short_description' => 'Mantap',
            'is_active' => false,
        ]);

        $text = app(CatalogRenderer::class)->renderItem($account, $item->id);
        $this->assertStringContainsString('tidak tersedia', mb_strtolower($text));
    }

    public function test_keyword_matcher_normalizes_whitespace_case_and_prioritizes_exact_by_priority_asc(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        BusinessHour::create(['whatsapp_account_id' => $account->id, 'day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => true]);
        MenuNode::create(['whatsapp_account_id' => $account->id, 'title' => 'Root', 'action_type' => MenuNode::ACTION_SUBMENU, 'is_root' => true, 'is_active' => true]);

        KeywordRule::create([
            'whatsapp_account_id' => $account->id,
            'normalized_keyword' => 'promo',
            'match_type' => KeywordRule::MATCH_CONTAINS,
            'priority' => 1,
            'action_type' => KeywordRule::ACTION_STATIC_REPLY,
            'response_text' => 'Contains promo',
            'is_active' => true,
        ]);
        KeywordRule::create([
            'whatsapp_account_id' => $account->id,
            'normalized_keyword' => 'harga promo',
            'match_type' => KeywordRule::MATCH_EXACT,
            'priority' => 50,
            'action_type' => KeywordRule::ACTION_STATIC_REPLY,
            'response_text' => 'Exact harga promo',
            'is_active' => true,
        ]);

        $snapshot = app(AccountConfigPublisher::class)->publish($owner, $account)->payload_json;
        $matcher = app(KeywordMatcher::class);

        $exact = $matcher->match($account, $snapshot, KeywordRule::normalize('  HARGA   PROMO  '));
        $this->assertSame('Exact harga promo', $exact['reply_text']);

        $contains = $matcher->match($account, $snapshot, KeywordRule::normalize('ada promo hari ini?'));
        $this->assertSame('Contains promo', $contains['reply_text']);
    }
}

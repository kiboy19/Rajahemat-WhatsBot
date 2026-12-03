<?php

namespace Tests\Feature\Domains\Automation;

use App\Models\CatalogItem;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotConfigAndCatalogHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_manage_draft_schedule_holiday_menu_keyword_and_publish_snapshot(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        // Save schedule + templates
        $this->actingAs($owner)
            ->put("/accounts/{$account->id}/bot-config/schedule", [
                'closed_message_template' => 'Tutup sementara ya kak.',
                'fallback_message_template' => 'Ketik MENU ya.',
                'admin_handoff_message' => 'Menghubungkan ke Admin...',
                'shifts' => [
                    ['day_of_week' => 1, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => true],
                ],
            ])
            ->assertRedirect();

        // Add holiday
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/holidays", [
                'holiday_date' => '2026-12-25',
                'name' => 'Libur Natal',
                'custom_message' => 'Kami libur Natal.',
                'reopen_date' => '2026-12-26',
                'reopen_note' => 'Buka jam 09.00 WIB',
            ])
            ->assertRedirect();

        // Add root menu + child menu
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/menus", [
                'title' => 'Menu Utama',
                'body_template' => 'Selamat datang di Rajahemat!',
                'action_type' => MenuNode::ACTION_SUBMENU,
                'is_root' => true,
            ])
            ->assertRedirect();

        $root = MenuNode::where('whatsapp_account_id', $account->id)->where('is_root', true)->firstOrFail();

        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/menus", [
                'parent_id' => $root->id,
                'option_key' => '1',
                'title' => 'Cara Pemesanan',
                'body_template' => 'Pesan langsung via admin kami.',
                'action_type' => MenuNode::ACTION_STATIC_REPLY,
                'is_root' => false,
            ])
            ->assertRedirect();

        // Blank static_reply response_text must be rejected at controller validation
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/keywords", [
                'keyword' => 'kosong',
                'match_type' => KeywordRule::MATCH_EXACT,
                'priority' => 10,
                'action_type' => KeywordRule::ACTION_STATIC_REPLY,
                'response_text' => '',
            ])
            ->assertSessionHasErrors('response_text');

        // Add keyword
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/keywords", [
                'keyword' => '  Cara   Order ',
                'match_type' => KeywordRule::MATCH_EXACT,
                'priority' => 10,
                'action_type' => KeywordRule::ACTION_STATIC_REPLY,
                'response_text' => 'Silakan pilih paket.',
            ])
            ->assertRedirect();

        $this->assertTrue(KeywordRule::where('normalized_keyword', 'cara order')->exists());

        // Publish snapshot
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/publish")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertNotNull($account->active_config_snapshot_id);
        $this->assertSame(1, $account->activeConfigSnapshot->version);
    }

    public function test_owner_can_crud_live_catalog_items_and_rejects_unsafe_javascript_url(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        // Unsafe javascript: URL must be rejected
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/catalog", [
                'category' => 'Promo',
                'name' => 'Bad Link',
                'short_description' => 'XSS attempt',
                'product_url' => 'javascript:alert(1)',
            ])
            ->assertSessionHasErrors('product_url');

        // Valid HTTPS URL succeeds
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/catalog", [
                'category' => 'Paket Hemat',
                'name' => 'Paket Super',
                'short_description' => 'Hemat besar',
                'product_url' => 'https://rajahemat.id/super',
            ])
            ->assertRedirect();

        $item = CatalogItem::firstOrFail();
        $this->assertTrue($item->is_active);

        $this->actingAs($owner)
            ->patch("/accounts/{$account->id}/catalog/{$item->id}", [
                'is_active' => false,
            ])
            ->assertRedirect();

        $this->assertFalse($item->fresh()->is_active);

        $this->actingAs($owner)
            ->delete("/accounts/{$account->id}/catalog/{$item->id}")
            ->assertRedirect();

        $this->assertSame(0, CatalogItem::count());
    }

    public function test_admin_receives_403_and_cross_account_scoped_bindings_return_404(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();

        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);
        $admin->assignedWhatsappAccounts()->attach($accountA->id);

        $itemB = CatalogItem::create([
            'whatsapp_account_id' => $accountB->id,
            'category' => 'Promo',
            'name' => 'Item B',
            'short_description' => 'Milik B',
        ]);

        // Admin blocked 403 on all config & catalog routes
        $this->actingAs($admin)->post("/accounts/{$accountA->id}/bot-config/publish")->assertStatus(403);
        $this->actingAs($admin)->post("/accounts/{$accountA->id}/catalog", [
            'category' => 'A',
            'name' => 'X',
            'short_description' => 'Y',
        ])->assertStatus(403);

        // Cross-account IDOR attempt (accountA URL with accountB item) -> 404 via scopeBindings
        $this->actingAs($owner)
            ->delete("/accounts/{$accountA->id}/catalog/{$itemB->id}")
            ->assertStatus(404);
        $this->assertDatabaseHas('catalog_items', ['id' => $itemB->id]);
    }

    public function test_invalid_publish_invalid_schedule_time_clearable_templates_and_trimmed_updates(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'closed_message_template' => 'Template Lama',
            'fallback_message_template' => 'Fallback Lama',
            'admin_handoff_message' => 'Handoff Lama',
        ]);

        // Publishing invalid draft (0 shifts, 0 root menu) returns validation error and creates no snapshot
        $this->actingAs($owner)
            ->post("/accounts/{$account->id}/bot-config/publish")
            ->assertSessionHasErrors('publish');
        $this->assertNull($account->fresh()->active_config_snapshot_id);

        // Invalid times rejected on schedule save (25:00, 24:30, or start_time = 24:00)
        $this->actingAs($owner)
            ->put("/accounts/{$account->id}/bot-config/schedule", [
                'shifts' => [
                    ['day_of_week' => 1, 'start_time' => '24:00', 'end_time' => '25:00', 'is_active' => true],
                ],
            ])
            ->assertSessionHasErrors(['shifts.0.start_time', 'shifts.0.end_time']);

        // Explicitly clearing templates via empty string / null clears stored column to null
        $this->actingAs($owner)
            ->put("/accounts/{$account->id}/bot-config/schedule", [
                'closed_message_template' => '',
                'fallback_message_template' => null,
                'admin_handoff_message' => '',
                'shifts' => [
                    ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '24:00', 'is_active' => true],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertNull($account->closed_message_template);
        $this->assertNull($account->fallback_message_template);
        $this->assertNull($account->admin_handoff_message);

        // Update menu trims option_key and target_category
        $root = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'title' => 'Root',
            'action_type' => MenuNode::ACTION_SUBMENU,
            'is_root' => true,
            'is_active' => true,
        ]);
        $child = MenuNode::create([
            'whatsapp_account_id' => $account->id,
            'parent_id' => $root->id,
            'option_key' => '1',
            'title' => 'Kategori',
            'action_type' => MenuNode::ACTION_SHOW_CATALOG_CATEGORY,
            'target_category' => 'Lama',
            'is_active' => true,
        ]);

        $this->actingAs($owner)
            ->patch("/accounts/{$account->id}/bot-config/menus/{$child->id}", [
                'option_key' => '  2  ',
                'target_category' => '  Paket Hemat  ',
                'title' => '  Promo Baru  ',
            ])
            ->assertRedirect();

        $child->refresh();
        $this->assertSame('2', $child->option_key);
        $this->assertSame('Paket Hemat', $child->target_category);
        $this->assertSame('Promo Baru', $child->title);

        // Update catalog item trims category, name, short_description
        $item = CatalogItem::create([
            'whatsapp_account_id' => $account->id,
            'category' => 'Awal',
            'name' => 'Produk',
            'short_description' => 'Desc',
        ]);

        $this->actingAs($owner)
            ->patch("/accounts/{$account->id}/catalog/{$item->id}", [
                'category' => '  Paket Hemat  ',
                'name' => '  Paket A  ',
                'short_description' => '  Deskripsi rapi  ',
            ])
            ->assertRedirect();

        $item->refresh();
        $this->assertSame('Paket Hemat', $item->category);
        $this->assertSame('Paket A', $item->name);
        $this->assertSame('Deskripsi rapi', $item->short_description);
    }
}

<?php

namespace Tests\Feature\Ui;

use App\Models\Campaign;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InertiaPagesRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_and_login_page_renders_inertia_component(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/inbox')->assertRedirect('/login');

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));
    }

    public function test_owner_renders_accounts_users_and_inbox_inertia_pages_with_expected_props(): void
    {
        $owner = User::factory()->owner()->create();
        WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        $this->actingAs($owner)
            ->get('/')
            ->assertRedirect('/inbox');

        $this->actingAs($owner)
            ->get('/accounts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounts/Index')
                ->has('accounts', 1)
                ->has('admins')
            );

        $this->actingAs($owner)
            ->get('/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/Index')
                ->has('users', 1)
                ->has('accounts', 1)
            );

        $this->actingAs($owner)
            ->get('/inbox')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inbox/Index')
                ->has('accounts', 1)
                ->has('conversations')
                ->has('filters')
            );
    }

    public function test_admin_renders_inbox_only_with_assigned_accounts_and_is_blocked_from_accounts_and_users(): void
    {
        $admin = User::factory()->admin()->create();
        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);
        $admin->assignedWhatsappAccounts()->attach($accountA->id);

        $this->actingAs($admin)
            ->get('/inbox')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inbox/Index')
                ->has('accounts', 1)
                ->where('accounts.0.id', $accountA->id)
            );

        $this->actingAs($admin)
            ->get("/inbox?account_id={$accountB->id}")
            ->assertStatus(403);

        $this->actingAs($admin)->get('/accounts')->assertStatus(403);
        $this->actingAs($admin)->get('/users')->assertStatus(403);
        $this->actingAs($admin)->get("/accounts/{$accountA->id}/bot-config")->assertStatus(403);
        $this->actingAs($admin)->get("/accounts/{$accountA->id}/catalog")->assertStatus(403);
    }

    public function test_owner_renders_bot_config_and_catalog_inertia_pages(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);

        $this->actingAs($owner)
            ->get("/accounts/{$account->id}/bot-config")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('BotConfig/Edit')
                ->where('account.id', $account->id)
                ->has('shifts')
                ->has('holidays')
                ->has('menus')
                ->has('keywords')
            );

        $this->actingAs($owner)
            ->get("/accounts/{$account->id}/catalog")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Catalog/Index')
                ->where('account.id', $account->id)
                ->has('items')
            );
    }

    public function test_owner_renders_contacts_and_campaigns_inertia_pages(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo UI',
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Halo promo',
            'content_fingerprint' => hash('sha256', 'text|Halo promo|'),
            'created_by_user_id' => $owner->id,
        ]);

        $this->actingAs($owner)
            ->get('/contacts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Contacts/Index')
                ->has('accounts', 1)
                ->has('contacts')
            );

        $this->actingAs($owner)
            ->get('/campaigns')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Campaigns/Index')
                ->has('campaigns', 1)
            );

        $this->actingAs($owner)
            ->get('/campaigns/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Campaigns/Create')
                ->has('accounts', 1)
                ->has('optedInContacts')
            );

        $this->actingAs($owner)
            ->get("/campaigns/{$campaign->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Campaigns/Show')
                ->where('campaign.id', $campaign->id)
                ->has('statusCounts')
                ->has('recipients')
            );

        $this->actingAs($owner)
            ->get('/health')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Health/Index')
                ->has('health.scheduler')
                ->has('health.queues')
                ->has('health.accounts', 1)
                ->has('health.campaigns')
                ->has('health.retention')
            );

        $this->actingAs($owner)
            ->get('/audit-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('AuditLogs/Index')
                ->has('logs')
                ->has('actions')
                ->has('accounts', 1)
            );
    }
}

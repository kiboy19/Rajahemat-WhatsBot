<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AuthAndRbacPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_login_and_inactive_user_is_rejected(): void
    {
        $active = User::factory()->owner()->create([
            'email' => 'owner@rajahemat.id',
            'password' => 'secret1234',
        ]);

        $inactive = User::factory()->admin()->inactive()->create([
            'email' => 'disabled@rajahemat.id',
            'password' => 'secret1234',
        ]);

        // Inactive user cannot log in
        $this->post('/login', [
            'email' => 'disabled@rajahemat.id',
            'password' => 'secret1234',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Active user logs in cleanly
        $this->post('/login', [
            'email' => 'owner@rajahemat.id',
            'password' => 'secret1234',
        ])->assertRedirect('/inbox');
        $this->assertAuthenticatedAs($active);

        // If authenticated user becomes inactive, next request rejects them
        $active->update(['is_active' => false]);
        $this->get('/users')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_owner_can_create_admin_and_assign_whatsapp_accounts_with_audit_log(): void
    {
        $owner = User::factory()->owner()->create();
        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);

        $this->actingAs($owner)
            ->post('/users', [
                'name' => 'Admin CS 1',
                'email' => 'cs1@rajahemat.id',
                'password' => 'password123',
                'role' => User::ROLE_ADMIN,
                'account_ids' => [$accountA->id],
            ])
            ->assertRedirect('/users');

        $created = User::where('email', 'cs1@rajahemat.id')->firstOrFail();
        $this->assertTrue($created->isAdmin());
        $this->assertTrue($created->canAccessWhatsappAccount($accountA));
        $this->assertFalse($created->canAccessWhatsappAccount($accountB));

        $this->actingAs($owner)
            ->put("/users/{$created->id}/accounts", [
                'account_ids' => [$accountB->id],
            ])
            ->assertRedirect();

        $this->assertFalse($created->canAccessWhatsappAccount($accountA));
        $this->assertTrue($created->canAccessWhatsappAccount($accountB));
        $this->assertTrue(AuditLog::where('action', 'user.created')->exists());
        $this->assertTrue(AuditLog::where('action', 'user.accounts_assigned')->exists());
    }

    public function test_admin_receives_403_on_user_management_and_unassigned_account_policies(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);
        $admin->assignedWhatsappAccounts()->attach($accountA->id);

        $this->actingAs($admin)->get('/users')->assertStatus(403);
        $this->actingAs($admin)->post('/users', [
            'name' => 'X',
            'email' => 'x@rajahemat.id',
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
        ])->assertStatus(403);
        $this->actingAs($admin)->put("/users/{$other->id}/accounts", [
            'account_ids' => [$accountA->id],
        ])->assertStatus(403);

        $this->assertTrue(Gate::forUser($admin)->allows('accessInbox', $accountA));
        $this->assertFalse(Gate::forUser($admin)->allows('accessInbox', $accountB));
        $this->assertFalse(Gate::forUser($admin)->allows('viewQr', $accountA));
        $this->assertFalse(Gate::forUser($admin)->allows('manage', $accountA));
    }

    public function test_login_is_rate_limited_and_owner_cannot_demote_self(): void
    {
        $owner = User::factory()->owner()->create([
            'email' => 'owner2@rajahemat.id',
            'password' => 'secret1234',
        ]);

        // Owner cannot demote self to admin
        $this->actingAs($owner)
            ->patch("/users/{$owner->id}", ['role' => User::ROLE_ADMIN])
            ->assertSessionHasErrors('role');
        $this->assertTrue($owner->fresh()->isOwner());

        // Logout and hit /login 6 times with wrong password -> 6th returns 429
        $this->post('/logout');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'owner2@rajahemat.id', 'password' => 'wrong'])->assertStatus(302);
        }
        $this->post('/login', ['email' => 'owner2@rajahemat.id', 'password' => 'wrong'])->assertStatus(429);
    }
}

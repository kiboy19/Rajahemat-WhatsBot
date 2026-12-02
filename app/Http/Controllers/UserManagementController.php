<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UserManagementController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('manage', User::class);

        $users = User::query()
            ->with('assignedWhatsappAccounts:id,label,waha_session_name')
            ->orderBy('role', 'desc')
            ->orderBy('name')
            ->get()
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'is_active' => $u->is_active,
                'assigned_account_ids' => $u->assignedWhatsappAccounts->pluck('id')->values()->all(),
            ]);

        $accounts = WhatsappAccount::query()
            ->orderBy('label')
            ->get(['id', 'label', 'waha_session_name', 'connection_status']);

        return Inertia::render('Users/Index', [
            'users' => $users,
            'accounts' => $accounts,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', User::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in([User::ROLE_OWNER, User::ROLE_ADMIN])],
            'account_ids' => ['sometimes', 'array'],
            'account_ids.*' => ['integer', 'exists:whatsapp_accounts,id'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
            'is_active' => true,
        ]);

        if ($user->isAdmin() && ! empty($data['account_ids'])) {
            $user->assignedWhatsappAccounts()->sync($data['account_ids']);
        }

        AuditLog::create([
            'actor_user_id' => $request->user()->id,
            'action' => 'user.created',
            'subject_type' => User::class,
            'subject_id' => $user->id,
            'metadata' => [
                'role' => $user->role,
                'assigned_account_ids' => $data['account_ids'] ?? [],
            ],
            'ip_address' => $request->ip(),
            'created_at' => now('UTC'),
        ]);

        return redirect()->route('users.index')->with('success', 'Pengguna berhasil ditambahkan.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage', User::class);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'role' => ['sometimes', Rule::in([User::ROLE_OWNER, User::ROLE_ADMIN])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($user->id === $request->user()->id) {
            if (array_key_exists('is_active', $data) && ! $data['is_active']) {
                return back()->withErrors(['is_active' => 'Tidak dapat menonaktifkan akun sendiri.']);
            }
            if (array_key_exists('role', $data) && $data['role'] !== User::ROLE_OWNER) {
                return back()->withErrors(['role' => 'Tidak dapat menurunkan peran akun pemilik sendiri.']);
            }
        }

        $user->update($data);

        AuditLog::create([
            'actor_user_id' => $request->user()->id,
            'action' => 'user.updated',
            'subject_type' => User::class,
            'subject_id' => $user->id,
            'metadata' => [
                'role' => $user->role,
                'is_active' => $user->is_active,
            ],
            'ip_address' => $request->ip(),
            'created_at' => now('UTC'),
        ]);

        return back()->with('success', 'Data pengguna diperbarui.');
    }

    public function syncAccounts(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('manage', User::class);

        $data = $request->validate([
            'account_ids' => ['present', 'array'],
            'account_ids.*' => ['integer', 'exists:whatsapp_accounts,id'],
        ]);

        if ($user->isOwner()) {
            return back()->withErrors(['account_ids' => 'Pemilik sudah memiliki akses ke semua nomor WhatsApp.']);
        }

        $user->assignedWhatsappAccounts()->sync($data['account_ids']);

        AuditLog::create([
            'actor_user_id' => $request->user()->id,
            'action' => 'user.accounts_assigned',
            'subject_type' => User::class,
            'subject_id' => $user->id,
            'metadata' => ['account_ids' => $data['account_ids']],
            'ip_address' => $request->ip(),
            'created_at' => now('UTC'),
        ]);

        return back()->with('success', 'Penugasan nomor WhatsApp diperbarui.');
    }
}

<?php

namespace App\Domains\ContactForwarding\Http\Controllers;

use App\Domains\ContactForwarding\Services\ContactGroupService;
use App\Http\Controllers\Controller;
use App\Models\ContactGroup;
use App\Models\WhatsappAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ContactGroupController extends Controller
{
    public function __construct(
        private readonly ContactGroupService $groupService,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', Rule::in(ContactGroup::COLORS)],
            'contact_ids' => ['sometimes', 'array', 'max:5000'],
            'contact_ids.*' => ['integer'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $group = $this->groupService->create($request->user(), $account, $data, $request->ip());

        return back()->with('success', "Grup Kontak \"{$group->name}\" berhasil dibuat.");
    }

    public function update(Request $request, ContactGroup $contactGroup): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', Rule::in(ContactGroup::COLORS)],
            'contact_ids' => ['sometimes', 'array', 'max:5000'],
            'contact_ids.*' => ['integer'],
        ]);

        $group = $this->groupService->update($request->user(), $contactGroup, $data, $request->ip());

        return back()->with('success', "Grup Kontak \"{$group->name}\" diperbarui.");
    }

    public function syncMembers(Request $request, ContactGroup $contactGroup): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'contact_ids' => ['present', 'array', 'max:5000'],
            'contact_ids.*' => ['integer'],
        ]);

        $group = $this->groupService->syncMembers($request->user(), $contactGroup, $data['contact_ids'], $request->ip());

        return back()->with('success', "Anggota Grup Kontak \"{$group->name}\" diperbarui.");
    }

    public function destroy(Request $request, ContactGroup $contactGroup): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $name = $contactGroup->name;
        $this->groupService->delete($request->user(), $contactGroup, $request->ip());

        return back()->with('success', "Grup Kontak \"{$name}\" dihapus.");
    }
}

<?php

namespace App\Domains\Automation\Http\Controllers;

use App\Domains\Automation\Services\AccountConfigPublisher;
use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\WhatsappAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BotConfigController extends Controller
{
    public function __construct(
        private readonly AccountConfigPublisher $publisher,
    ) {}

    public function edit(WhatsappAccount $account): Response
    {
        Gate::authorize('manage', $account);

        $account->load('activeConfigSnapshot');

        $shifts = $account->businessHours()
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get(['id', 'day_of_week', 'start_time', 'end_time', 'is_active']);

        $holidays = $account->holidays()
            ->orderBy('holiday_date')
            ->get()
            ->map(fn (Holiday $h): array => [
                'id' => $h->id,
                'holiday_date' => $h->holiday_date->format('Y-m-d'),
                'name' => $h->name,
                'custom_message' => $h->custom_message,
                'reopen_date' => $h->reopen_date?->format('Y-m-d'),
                'reopen_note' => $h->reopen_note,
                'is_active' => $h->is_active,
            ]);

        $menus = $account->menuNodes()
            ->orderBy('is_root', 'desc')
            ->orderBy('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $keywords = $account->keywordRules()
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $catalogItems = $account->catalogItems()
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('name')
            ->get(['id', 'category', 'name']);

        $categories = $catalogItems->pluck('category')->unique()->values()->all();

        return Inertia::render('BotConfig/Edit', [
            'account' => [
                'id' => $account->id,
                'label' => $account->label,
                'waha_session_name' => $account->waha_session_name,
                'timezone' => $account->timezone,
                'closed_message_template' => $account->closed_message_template ?? '',
                'fallback_message_template' => $account->fallback_message_template ?? '',
                'admin_handoff_message' => $account->admin_handoff_message ?? '',
                'stale_message_minutes' => $account->stale_message_minutes,
                'fallback_repeat_limit' => $account->fallback_repeat_limit,
            ],
            'activeSnapshot' => $account->activeConfigSnapshot ? [
                'version' => $account->activeConfigSnapshot->version,
                'published_at' => $account->activeConfigSnapshot->published_at?->toIso8601String(),
            ] : null,
            'hasUnpublishedChanges' => $this->publisher->hasUnpublishedChanges($account),
            'shifts' => $shifts,
            'holidays' => $holidays,
            'menus' => $menus,
            'keywords' => $keywords,
            'catalogItems' => $catalogItems,
            'categories' => $categories,
        ]);
    }

    public function updateSchedule(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $data = $request->validate([
            'closed_message_template' => ['nullable', 'string', 'max:2000'],
            'fallback_message_template' => ['nullable', 'string', 'max:2000'],
            'admin_handoff_message' => ['nullable', 'string', 'max:2000'],
            'stale_message_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'fallback_repeat_limit' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'shifts' => ['present', 'array'],
            'shifts.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'shifts.*.start_time' => ['required', 'string', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'shifts.*.end_time' => ['required', 'string', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'shifts.*.is_active' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($account, $data): void {
            $account->update([
                'closed_message_template' => $data['closed_message_template'] ?? $account->closed_message_template,
                'fallback_message_template' => $data['fallback_message_template'] ?? $account->fallback_message_template,
                'admin_handoff_message' => $data['admin_handoff_message'] ?? $account->admin_handoff_message,
                'stale_message_minutes' => $data['stale_message_minutes'] ?? $account->stale_message_minutes,
                'fallback_repeat_limit' => $data['fallback_repeat_limit'] ?? $account->fallback_repeat_limit,
            ]);

            $account->businessHours()->delete();

            foreach ($data['shifts'] as $shift) {
                $account->businessHours()->create([
                    'day_of_week' => (int) $shift['day_of_week'],
                    'start_time' => $this->normalizeTime($shift['start_time']),
                    'end_time' => $this->normalizeTime($shift['end_time']),
                    'is_active' => (bool) ($shift['is_active'] ?? true),
                ]);
            }
        });

        return back()->with('success', 'Draf jadwal operasional & template disimpan. Klik Validasi & Terbitkan agar berlaku live.');
    }

    public function storeHoliday(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $data = $request->validate([
            'holiday_date' => [
                'required',
                'date_format:Y-m-d',
                Rule::unique('holidays', 'holiday_date')->where('whatsapp_account_id', $account->id),
            ],
            'name' => ['required', 'string', 'max:120'],
            'custom_message' => ['required', 'string', 'max:2000'],
            'reopen_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:holiday_date'],
            'reopen_note' => ['nullable', 'string', 'max:255'],
        ]);

        $account->holidays()->create([
            ...$data,
            'is_active' => true,
        ]);

        return back()->with('success', 'Tanggal libur ditambahkan ke draf.');
    }

    public function destroyHoliday(WhatsappAccount $account, Holiday $holiday): RedirectResponse
    {
        Gate::authorize('manage', $account);
        abort_unless($holiday->whatsapp_account_id === $account->id, 404);

        $holiday->delete();

        return back()->with('success', 'Tanggal libur dihapus dari draf.');
    }

    public function storeMenu(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $data = $request->validate([
            'parent_id' => ['nullable', 'integer', Rule::exists('menu_nodes', 'id')->where('whatsapp_account_id', $account->id)],
            'option_key' => ['nullable', 'string', 'max:16'],
            'title' => ['required', 'string', 'max:160'],
            'body_template' => ['nullable', 'string', 'max:2000'],
            'action_type' => ['required', Rule::in(MenuNode::ACTIONS)],
            'target_catalog_item_id' => ['nullable', 'integer', Rule::exists('catalog_items', 'id')->where('whatsapp_account_id', $account->id)],
            'target_category' => ['nullable', 'string', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_root' => ['sometimes', 'boolean'],
        ]);

        $isRoot = (bool) ($data['is_root'] ?? false);
        $account->menuNodes()->create([
            'parent_id' => $isRoot ? null : ($data['parent_id'] ?? null),
            'option_key' => $isRoot ? null : (isset($data['option_key']) ? trim($data['option_key']) : null),
            'title' => $data['title'],
            'body_template' => $data['body_template'] ?? null,
            'action_type' => $data['action_type'],
            'target_catalog_item_id' => $data['target_catalog_item_id'] ?? null,
            'target_category' => $data['target_category'] ?? null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_root' => $isRoot,
            'is_active' => true,
        ]);

        return back()->with('success', 'Node menu ditambahkan ke draf.');
    }

    public function updateMenu(Request $request, WhatsappAccount $account, MenuNode $menuNode): RedirectResponse
    {
        Gate::authorize('manage', $account);
        abort_unless($menuNode->whatsapp_account_id === $account->id, 404);

        $data = $request->validate([
            'parent_id' => ['nullable', 'integer', Rule::exists('menu_nodes', 'id')->where('whatsapp_account_id', $account->id)],
            'option_key' => ['nullable', 'string', 'max:16'],
            'title' => ['sometimes', 'string', 'max:160'],
            'body_template' => ['nullable', 'string', 'max:2000'],
            'action_type' => ['sometimes', Rule::in(MenuNode::ACTIONS)],
            'target_catalog_item_id' => ['nullable', 'integer', Rule::exists('catalog_items', 'id')->where('whatsapp_account_id', $account->id)],
            'target_category' => ['nullable', 'string', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $menuNode->update($data);

        return back()->with('success', 'Node menu diperbarui pada draf.');
    }

    public function destroyMenu(WhatsappAccount $account, MenuNode $menuNode): RedirectResponse
    {
        Gate::authorize('manage', $account);
        abort_unless($menuNode->whatsapp_account_id === $account->id, 404);

        $menuNode->delete();

        return back()->with('success', 'Node menu dihapus dari draf.');
    }

    public function storeKeyword(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $data = $request->validate([
            'keyword' => ['required', 'string', 'max:160'],
            'match_type' => ['required', Rule::in([KeywordRule::MATCH_EXACT, KeywordRule::MATCH_CONTAINS])],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'action_type' => ['required', Rule::in(KeywordRule::ACTIONS)],
            'response_text' => [
                Rule::requiredIf(fn () => $request->input('action_type') === KeywordRule::ACTION_STATIC_REPLY),
                'nullable',
                'string',
                'max:2000',
            ],
            'target_menu_node_id' => ['nullable', 'integer', Rule::exists('menu_nodes', 'id')->where('whatsapp_account_id', $account->id)],
            'target_catalog_item_id' => ['nullable', 'integer', Rule::exists('catalog_items', 'id')->where('whatsapp_account_id', $account->id)],
            'target_category' => ['nullable', 'string', 'max:100'],
        ]);

        $account->keywordRules()->create([
            'normalized_keyword' => KeywordRule::normalize($data['keyword']),
            'match_type' => $data['match_type'],
            'priority' => (int) ($data['priority'] ?? 100),
            'action_type' => $data['action_type'],
            'response_text' => $data['response_text'] ?? null,
            'target_menu_node_id' => $data['target_menu_node_id'] ?? null,
            'target_catalog_item_id' => $data['target_catalog_item_id'] ?? null,
            'target_category' => $data['target_category'] ?? null,
            'is_active' => true,
        ]);

        return back()->with('success', 'Aturan keyword ditambahkan ke draf.');
    }

    public function destroyKeyword(WhatsappAccount $account, KeywordRule $keywordRule): RedirectResponse
    {
        Gate::authorize('manage', $account);
        abort_unless($keywordRule->whatsapp_account_id === $account->id, 404);

        $keywordRule->delete();

        return back()->with('success', 'Aturan keyword dihapus dari draf.');
    }

    public function publish(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $snapshot = $this->publisher->publish($request->user(), $account, $request->ip());

        return back()->with('success', "Konfigurasi bot berhasil diterbitkan (Versi #{$snapshot->version}).");
    }

    private function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? "{$time}:00" : $time;
    }
}

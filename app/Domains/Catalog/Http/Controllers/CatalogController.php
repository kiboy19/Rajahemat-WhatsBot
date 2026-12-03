<?php

namespace App\Domains\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\WhatsappAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    public function index(WhatsappAccount $account): Response
    {
        Gate::authorize('manage', $account);

        $items = $account->catalogItems()
            ->orderBy('category')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return Inertia::render('Catalog/Index', [
            'account' => [
                'id' => $account->id,
                'label' => $account->label,
                'waha_session_name' => $account->waha_session_name,
            ],
            'items' => $items,
        ]);
    }

    public function store(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $data = $request->validate([
            'category' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:160'],
            'short_description' => ['required', 'string', 'max:1500'],
            'product_url' => ['nullable', 'url:http,https', 'max:500'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $account->catalogItems()->create([
            'category' => trim($data['category']),
            'name' => trim($data['name']),
            'short_description' => trim($data['short_description']),
            'product_url' => $data['product_url'] ?? null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => true,
        ]);

        return back()->with('success', 'Produk berhasil ditambahkan ke katalog live.');
    }

    public function update(Request $request, WhatsappAccount $account, CatalogItem $catalogItem): RedirectResponse
    {
        Gate::authorize('manage', $account);
        abort_unless($catalogItem->whatsapp_account_id === $account->id, 404);

        $data = $request->validate([
            'category' => ['sometimes', 'string', 'max:100'],
            'name' => ['sometimes', 'string', 'max:160'],
            'short_description' => ['sometimes', 'string', 'max:1500'],
            'product_url' => ['nullable', 'url:http,https', 'max:500'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        foreach (['category', 'name', 'short_description'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = trim((string) $data[$field]);
            }
        }

        $catalogItem->update($data);

        return back()->with('success', 'Item katalog diperbarui (langsung berlaku live).');
    }

    public function destroy(WhatsappAccount $account, CatalogItem $catalogItem): RedirectResponse
    {
        Gate::authorize('manage', $account);
        abort_unless($catalogItem->whatsapp_account_id === $account->id, 404);

        $catalogItem->delete();

        return back()->with('success', 'Item katalog dihapus.');
    }
}

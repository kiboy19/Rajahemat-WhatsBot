<?php

namespace App\Domains\Contacts\Http\Controllers;

use App\Domains\Contacts\Services\ConsentService;
use App\Domains\Contacts\Services\ContactCsvImportService;
use App\Domains\Contacts\Services\WahaContactSyncService;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContactController extends Controller
{
    public function __construct(
        private readonly ConsentService $consentService,
        private readonly ContactCsvImportService $csvImporter,
        private readonly WahaContactSyncService $wahaSync,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Contact::class);

        $accountId = $request->integer('account_id') ?: null;
        $consentFilter = $request->string('consent')->trim()->toString();
        $needsReviewOnly = $request->boolean('needs_review');
        $search = $request->string('search')->trim()->toString();

        $accounts = WhatsappAccount::query()
            ->orderBy('id')
            ->get(['id', 'label', 'waha_session_name', 'connection_status', 'requires_manual_verification'])
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'connection_status' => $a->connection_status,
                'requires_manual_verification' => $a->requires_manual_verification,
                'can_sync' => $a->canSendOutbound(),
            ])
            ->values();

        $query = Contact::query()
            ->with(['whatsappAccount:id,label', 'consent'])
            ->orderByDesc('identity_needs_review')
            ->orderByDesc('id');

        if ($accountId !== null) {
            $query->where('whatsapp_account_id', $accountId);
        }

        if ($needsReviewOnly) {
            $query->where('identity_needs_review', true);
        }

        if (in_array($consentFilter, [ContactConsent::STATUS_OPTED_IN, ContactConsent::STATUS_OPTED_OUT], true)) {
            $query->whereHas('consent', static fn ($q) => $q->where('status', $consentFilter));
        } elseif ($consentFilter === ContactConsent::STATUS_UNKNOWN) {
            $query->where(static function ($q): void {
                $q->whereDoesntHave('consent')
                    ->orWhereHas('consent', static fn ($sq) => $sq->where('status', ContactConsent::STATUS_UNKNOWN));
            });
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $pattern = "%{$escaped}%";
            $query->where(static function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(COALESCE(display_name, \'\')) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(phone_e164, \'\')) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(external_chat_id, \'\')) LIKE ?', [$pattern]);
            });
        }

        $paginator = $query->paginate(50)->withQueryString();

        $contacts = $paginator->getCollection()->map(static fn (Contact $c): array => [
            'id' => $c->id,
            'whatsapp_account_id' => $c->whatsapp_account_id,
            'account_label' => $c->whatsappAccount?->label ?? '-',
            'external_chat_id' => $c->external_chat_id,
            'external_lid' => $c->external_lid,
            'phone_e164' => $c->phone_e164,
            'display_name' => $c->display_name,
            'identity_needs_review' => $c->identity_needs_review,
            'tags' => $c->tags ?? [],
            'consent_status' => $c->consent?->status ?? ContactConsent::STATUS_UNKNOWN,
            'consent_source' => $c->consent?->source,
            'consented_at' => $c->consent?->consented_at?->toIso8601String(),
            'revoked_at' => $c->consent?->revoked_at?->toIso8601String(),
        ])->values();

        // Candidate phone targets per account represented by @lid contacts (prevents cross-account starvation)
        $lidAccountIds = $contacts
            ->where('identity_needs_review', true)
            ->pluck('whatsapp_account_id')
            ->unique()
            ->values();

        $mergeTargets = collect();
        foreach ($lidAccountIds as $lidAccId) {
            $targetsForAcc = Contact::query()
                ->where('whatsapp_account_id', $lidAccId)
                ->where('identity_needs_review', false)
                ->whereNotNull('phone_e164')
                ->orderBy('phone_e164')
                ->limit(200)
                ->get(['id', 'whatsapp_account_id', 'phone_e164', 'display_name']);
            $mergeTargets = $mergeTargets->merge($targetsForAcc);
        }

        return Inertia::render('Contacts/Index', [
            'accounts' => $accounts,
            'contacts' => $contacts,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'mergeTargets' => $mergeTargets->values(),
            'filters' => [
                'account_id' => $accountId,
                'consent' => $consentFilter,
                'needs_review' => $needsReviewOnly,
                'search' => $search,
            ],
            'importSummary' => $request->session()->get('importSummary'),
            'syncSummary' => $request->session()->get('syncSummary'),
        ]);
    }

    public function previewWahaSync(Request $request): JsonResponse
    {
        Gate::authorize('manage', Contact::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'source' => ['required', Rule::in(WahaContactSyncService::SOURCES)],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);

        try {
            $preview = $this->wahaSync->preview(
                actor: $request->user(),
                account: $account,
                source: $data['source'],
            );
        } catch (WahaClientException|WahaAmbiguousTimeoutException $e) {
            Log::warning('WAHA contact sync preview failed', [
                'whatsapp_account_id' => $account->id,
                'source' => $data['source'],
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Gagal menarik kontak dari WhatsApp. Pastikan sesi WhatsApp sedang aktif (Working) lalu coba beberapa saat lagi.',
            ], 502);
        }

        return response()->json($preview->toArray());
    }

    public function commitWahaSync(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Contact::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'sync_token' => ['required', 'string', 'max:100'],
            'selected_keys' => ['required', 'array', 'min:1', 'max:'.WahaContactSyncService::MAX_PREVIEW_ITEMS],
            'selected_keys.*' => ['string', 'max:40'],
            'mark_opted_in' => ['sometimes', 'boolean'],
            'extra_tags' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->wahaSync->commit(
            actor: $request->user(),
            syncToken: $data['sync_token'],
            accountId: (int) $data['whatsapp_account_id'],
            selectedKeys: array_values($data['selected_keys']),
            markOptedIn: (bool) ($data['mark_opted_in'] ?? true),
            extraTagsRaw: (string) ($data['extra_tags'] ?? ''),
            ipAddress: $request->ip(),
        );

        $msg = "Sinkronisasi WhatsApp selesai: {$result->created} baru, {$result->updated} diperbarui, {$result->optedInApplied} Opt-In diterapkan";
        if ($result->skippedOptedOut > 0) {
            $msg .= ", {$result->skippedOptedOut} kontak Opt-Out dilindungi (tidak diubah)";
        }

        return back()
            ->with('success', $msg.'.')
            ->with('syncSummary', [
                'created' => $result->created,
                'updated' => $result->updated,
                'opted_in_applied' => $result->optedInApplied,
                'skipped_opted_out' => $result->skippedOptedOut,
            ]);
    }

    public function import(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Contact::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'csv_file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
            'mark_opted_in' => ['sometimes', 'boolean'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $content = (string) $request->file('csv_file')->get();
        $result = $this->csvImporter->importFromString(
            actor: $request->user(),
            account: $account,
            csvContent: $content,
            markOptedIn: (bool) ($data['mark_opted_in'] ?? true),
            ipAddress: $request->ip(),
        );

        $msg = "Impor selesai: {$result->created} baru, {$result->updated} diperbarui, {$result->optedInApplied} Opt-In diterapkan";
        if ($result->skippedOptedOut > 0) {
            $msg .= ", {$result->skippedOptedOut} kontak Opt-Out dilindungi (tidak diubah)";
        }
        if ($result->invalidRows > 0) {
            $msg .= ", {$result->invalidRows} baris tidak valid dilewati";
        }

        return back()
            ->with('success', $msg.'.')
            ->with('importSummary', [
                'created' => $result->created,
                'updated' => $result->updated,
                'opted_in_applied' => $result->optedInApplied,
                'skipped_opted_out' => $result->skippedOptedOut,
                'invalid_rows' => $result->invalidRows,
                'row_errors' => $result->rowErrors,
            ]);
    }

    public function updateTags(Request $request, Contact $contact): RedirectResponse
    {
        Gate::authorize('manage', $contact);

        $data = $request->validate([
            'tags' => ['nullable', 'string', 'max:500'],
        ]);

        $parts = preg_split('/[,|]+/', (string) ($data['tags'] ?? '')) ?: [];
        $tags = array_values(array_unique(array_filter(
            array_map(static fn (string $t): string => mb_substr(mb_strtolower(trim($t)), 0, 50), $parts),
            static fn (string $t): bool => $t !== '',
        )));

        $contact->update(['tags' => $tags]);

        return back()->with('success', 'Tag kontak diperbarui.');
    }

    public function updateConsent(Request $request, Contact $contact): RedirectResponse
    {
        Gate::authorize('manage', $contact);

        $data = $request->validate([
            'status' => ['required', Rule::in(ContactConsent::STATUSES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($contact->whatsapp_account_id);
        $this->consentService->setManualConsent(
            actor: $request->user(),
            account: $account,
            contact: $contact,
            newStatus: $data['status'],
            note: $data['note'] ?? null,
            ipAddress: $request->ip(),
        );

        return back()->with('success', 'Status persetujuan kontak diperbarui dan dicatat di riwayat.');
    }

    public function merge(Request $request, Contact $contact): RedirectResponse
    {
        Gate::authorize('manage', $contact);

        $data = $request->validate([
            'target_contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')],
        ]);

        $account = WhatsappAccount::query()->findOrFail($contact->whatsapp_account_id);
        $target = Contact::query()->findOrFail($data['target_contact_id']);

        $this->consentService->mergeLidContact(
            actor: $request->user(),
            account: $account,
            lidContact: $contact,
            targetContact: $target,
            ipAddress: $request->ip(),
        );

        return back()->with('success', 'Kontak @lid berhasil digabungkan.');
    }

    public function consentHistory(Contact $contact): JsonResponse
    {
        Gate::authorize('viewAny', Contact::class);

        $consent = $contact->consent()->with(['histories.actor:id,name'])->first();
        $histories = $consent?->histories->map(static fn ($h): array => [
            'id' => $h->id,
            'previous_status' => $h->previous_status,
            'new_status' => $h->new_status,
            'source' => $h->source,
            'actor_name' => $h->actor?->name,
            'note' => $h->note,
            'created_at' => $h->created_at?->toIso8601String(),
        ])->values()->all() ?? [];

        return response()->json([
            'contact_id' => $contact->id,
            'current_status' => $consent?->status ?? ContactConsent::STATUS_UNKNOWN,
            'histories' => $histories,
        ]);
    }
}

<?php

namespace App\Domains\GroupForwarding\Http\Controllers;

use App\Domains\GroupForwarding\Services\GroupJoinOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupJoinService;
use App\Http\Controllers\Controller;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\WhatsappAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GroupJoinController extends Controller
{
    public function __construct(
        private readonly GroupJoinService $joinService,
        private readonly GroupJoinOrchestratorService $orchestrator,
    ) {}

    public function index(): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $accounts = WhatsappAccount::query()
            ->orderBy('label')
            ->get()
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'connection_status' => $a->connection_status,
                'can_send' => $a->canSendOutbound(),
            ])
            ->values();

        $batches = GroupJoinBatch::query()
            ->with(['whatsappAccount:id,label'])
            ->withCount([
                'items as joined_count' => static fn ($q) => $q->where('status', GroupJoinItem::STATUS_JOINED),
                'items as pending_approval_count' => static fn ($q) => $q->where('status', GroupJoinItem::STATUS_PENDING_APPROVAL),
                'items as already_member_count' => static fn ($q) => $q->where('status', GroupJoinItem::STATUS_ALREADY_MEMBER),
                'items as invalid_count' => static fn ($q) => $q->where('status', GroupJoinItem::STATUS_INVALID_OR_EXPIRED),
                'items as failed_count' => static fn ($q) => $q->where('status', GroupJoinItem::STATUS_FAILED),
                'items as pending_count' => static fn ($q) => $q->whereIn('status', [
                    GroupJoinItem::STATUS_PENDING,
                    GroupJoinItem::STATUS_PROCESSING,
                    GroupJoinItem::STATUS_PAUSED,
                ]),
            ])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(static fn (GroupJoinBatch $b): array => [
                'id' => $b->id,
                'name' => $b->name,
                'account_label' => $b->whatsappAccount?->label ?? '-',
                'status' => $b->status,
                'auto_tags' => $b->auto_tags ?? [],
                'total_links' => $b->total_links,
                'joined_count' => (int) ($b->joined_count ?? 0),
                'pending_approval_count' => (int) ($b->pending_approval_count ?? 0),
                'already_member_count' => (int) ($b->already_member_count ?? 0),
                'invalid_count' => (int) ($b->invalid_count ?? 0),
                'failed_count' => (int) ($b->failed_count ?? 0),
                'pending_count' => (int) ($b->pending_count ?? 0),
                'status_note' => $b->status_note,
                'next_dispatch_at' => $b->next_dispatch_at?->toIso8601String(),
                'created_at' => $b->created_at?->toIso8601String(),
            ])
            ->values();

        return Inertia::render('GroupForwards/JoinIndex', [
            'accounts' => $accounts,
            'batches' => $batches,
            'limits' => [
                'max_links_per_batch' => GroupJoinService::MAX_LINKS_PER_BATCH,
                'min_delay_sec' => GroupJoinService::MIN_DELAY_SEC,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'name' => ['nullable', 'string', 'max:160'],
            'links_text' => ['required', 'string', 'max:30000'],
            'auto_tags' => ['nullable', 'string', 'max:300'],
            'delay_min_sec' => ['nullable', 'integer', 'min:20', 'max:300'],
            'delay_max_sec' => ['nullable', 'integer', 'min:20', 'max:600'],
            'batch_size' => ['nullable', 'integer', 'min:2', 'max:15'],
            'batch_cooldown_min_sec' => ['nullable', 'integer', 'min:180', 'max:3600'],
            'batch_cooldown_max_sec' => ['nullable', 'integer', 'min:180', 'max:7200'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $batch = $this->joinService->createBatch($request->user(), $account, $data, $request->ip());

        $this->orchestrator->promoteNextQueuedForAccount($account);

        return redirect()
            ->route('group-joins.show', $batch)
            ->with('success', "Antrean Auto Join dibuat untuk {$batch->total_links} link grup unik (diproses berurutan dengan jeda aman).");
    }

    public function show(GroupJoinBatch $batch): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $batch->load(['whatsappAccount:id,label,connection_status,requires_manual_verification']);

        $counts = [
            'pending' => $batch->items()->whereIn('status', [GroupJoinItem::STATUS_PENDING, GroupJoinItem::STATUS_PROCESSING])->count(),
            'paused' => $batch->items()->where('status', GroupJoinItem::STATUS_PAUSED)->count(),
            'joined' => $batch->items()->where('status', GroupJoinItem::STATUS_JOINED)->count(),
            'pending_approval' => $batch->items()->where('status', GroupJoinItem::STATUS_PENDING_APPROVAL)->count(),
            'already_member' => $batch->items()->where('status', GroupJoinItem::STATUS_ALREADY_MEMBER)->count(),
            'invalid_or_expired' => $batch->items()->where('status', GroupJoinItem::STATUS_INVALID_OR_EXPIRED)->count(),
            'failed' => $batch->items()->where('status', GroupJoinItem::STATUS_FAILED)->count(),
            'cancelled' => $batch->items()->where('status', GroupJoinItem::STATUS_CANCELLED)->count(),
        ];

        $items = $batch->items()
            ->orderBy('id')
            ->get()
            ->map(static fn (GroupJoinItem $item): array => [
                'id' => $item->id,
                'invite_code' => $item->invite_code,
                'invite_url' => $item->invite_url,
                'status' => $item->status,
                'joined_group_jid' => $item->joined_group_jid,
                'group_subject' => $item->group_subject,
                'attempt_count' => $item->attempt_count,
                'processed_at' => $item->processed_at?->toIso8601String(),
                'error_message' => $item->error_message,
            ])
            ->values();

        return Inertia::render('GroupForwards/JoinShow', [
            'batch' => [
                'id' => $batch->id,
                'name' => $batch->name,
                'status' => $batch->status,
                'account_label' => $batch->whatsappAccount?->label ?? '-',
                'account_can_send' => $batch->whatsappAccount?->canSendOutbound() ?? false,
                'auto_tags' => $batch->auto_tags ?? [],
                'delay_min_sec' => $batch->delay_min_sec,
                'delay_max_sec' => $batch->delay_max_sec,
                'batch_size' => $batch->batch_size,
                'batch_cooldown_min_sec' => $batch->batch_cooldown_min_sec,
                'batch_cooldown_max_sec' => $batch->batch_cooldown_max_sec,
                'total_links' => $batch->total_links,
                'next_dispatch_at' => $batch->next_dispatch_at?->toIso8601String(),
                'status_note' => $batch->status_note,
                'paused_reason' => $batch->paused_reason,
                'started_at' => $batch->started_at?->toIso8601String(),
                'finished_at' => $batch->finished_at?->toIso8601String(),
                'created_at' => $batch->created_at?->toIso8601String(),
            ],
            'counts' => $counts,
            'items' => $items,
        ]);
    }

    public function pause(Request $request, GroupJoinBatch $batch): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->joinService->pauseBatch($request->user(), $batch, $request->ip());

        return back()->with('success', 'Antrean Auto Join berhasil dijeda.');
    }

    public function resume(Request $request, GroupJoinBatch $batch): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $resumed = $this->joinService->resumeBatch($request->user(), $batch, $request->ip());

        if ($resumed->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($resumed->whatsappAccount);
        }

        return back()->with('success', 'Antrean Auto Join dilanjutkan kembali.');
    }

    public function cancel(Request $request, GroupJoinBatch $batch): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->joinService->cancelBatch($request->user(), $batch, $request->ip());

        return back()->with('success', 'Antrean Auto Join dibatalkan.');
    }

    public function retryFailed(Request $request, GroupJoinBatch $batch): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $retried = $this->joinService->retryFailedItems($request->user(), $batch, $request->ip());

        if ($retried->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($retried->whatsappAccount);
        }

        return back()->with('success', 'Link berstatus gagal dimasukkan kembali ke antrean.');
    }
}

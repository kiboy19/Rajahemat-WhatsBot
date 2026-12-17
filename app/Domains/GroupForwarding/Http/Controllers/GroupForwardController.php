<?php

namespace App\Domains\GroupForwarding\Http\Controllers;

use App\Domains\GroupForwarding\Services\GroupForwardOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupForwardScheduleService;
use App\Domains\GroupForwarding\Services\WhatsappGroupSyncService;
use App\Domains\Waha\Contracts\WahaContactDirectoryInterface;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Http\Controllers\Controller;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardJob;
use App\Models\GroupForwardRun;
use App\Models\Message;
use App\Models\PromoTemplate;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GroupForwardController extends Controller
{
    public function __construct(
        private readonly WhatsappGroupSyncService $groupSync,
        private readonly GroupForwardScheduleService $scheduleService,
        private readonly GroupForwardOrchestratorService $orchestrator,
        private readonly WahaContactDirectoryInterface $directory,
        private readonly WahaGroupGatewayInterface $groupGateway,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $accountId = $request->integer('account_id') ?: null;

        $accounts = WhatsappAccount::query()
            ->orderBy('id')
            ->get(['id', 'label', 'waha_session_name', 'connection_status', 'requires_manual_verification'])
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'connection_status' => $a->connection_status,
                'can_send' => $a->canSendOutbound(),
            ])
            ->values();

        $jobsQuery = GroupForwardJob::query()
            ->with(['whatsappAccount:id,label', 'runs:id,group_forward_job_id,status,scheduled_at,next_dispatch_at,pacing_status_note'])
            ->orderByDesc('id');

        if ($accountId !== null) {
            $jobsQuery->where('whatsapp_account_id', $accountId);
        }

        $jobs = $jobsQuery->limit(100)->get()->map(static function (GroupForwardJob $job): array {
            $runs = $job->runs;
            $nextRun = $runs->first(static fn (GroupForwardRun $r): bool => in_array($r->status, [
                GroupForwardRun::STATUS_RUNNING,
                GroupForwardRun::STATUS_QUEUED,
                GroupForwardRun::STATUS_SCHEDULED,
            ], true));

            return [
                'id' => $job->id,
                'name' => $job->name,
                'account_label' => $job->whatsappAccount?->label ?? '-',
                'status' => $job->status,
                'schedule_mode' => $job->schedule_mode,
                'source_type' => $job->source_type,
                'source_preview' => $job->source_preview,
                'source_has_media' => $job->source_has_media,
                'target_groups_count' => count($job->target_group_jids ?? []),
                'total_runs' => $runs->count(),
                'completed_runs' => $runs->whereIn('status', [GroupForwardRun::STATUS_COMPLETED, GroupForwardRun::STATUS_COMPLETED_WITH_ERRORS])->count(),
                'next_run_at' => $nextRun?->next_dispatch_at?->toIso8601String() ?? $nextRun?->scheduled_at?->toIso8601String(),
                'next_run_status' => $nextRun?->status,
                'pacing_status_note' => $nextRun?->pacing_status_note,
                'created_at' => $job->created_at?->toIso8601String(),
            ];
        });

        $groupsQuery = WhatsappGroup::query()
            ->with('whatsappAccount:id,label')
            ->where('is_member', true)
            ->orderBy('is_announce')
            ->orderBy('subject');

        if ($accountId !== null) {
            $groupsQuery->where('whatsapp_account_id', $accountId);
        }

        $groups = $groupsQuery->limit(500)->get()->map(static fn (WhatsappGroup $g): array => [
            'id' => $g->id,
            'whatsapp_account_id' => $g->whatsapp_account_id,
            'account_label' => $g->whatsappAccount?->label ?? '-',
            'group_jid' => $g->group_jid,
            'subject' => $g->subject,
            'is_announce' => $g->is_announce,
            'tags' => $g->tags ?? [],
            'last_synced_at' => $g->last_synced_at?->toIso8601String(),
        ]);

        return Inertia::render('GroupForwards/Index', [
            'accounts' => $accounts,
            'jobs' => $jobs,
            'groups' => $groups,
            'selectedAccountId' => $accountId,
        ]);
    }

    public function syncGroups(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);

        try {
            $summary = $this->groupSync->syncGroups($request->user(), $account, $request->ip());
        } catch (WahaClientException|WahaAmbiguousTimeoutException $e) {
            Log::warning('WAHA group sync failed', [
                'whatsapp_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Gagal menarik daftar grup dari WAHA. Pastikan sesi WhatsApp sedang aktif (Working).');
        }

        return back()->with(
            'success',
            "Sinkronisasi grup selesai: {$summary['synced']} grup ditemukan ({$summary['active_writable']} bisa dikirimi, {$summary['read_only']} khusus admin)."
        );
    }

    public function updateGroupTags(Request $request, WhatsappGroup $group): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'tags' => ['nullable', 'string', 'max:500'],
        ]);

        $parts = preg_split('/[,|]+/', (string) ($data['tags'] ?? '')) ?: [];
        $tags = array_values(array_unique(array_filter(
            array_map(static fn (string $t): string => mb_substr(mb_strtolower(trim($t)), 0, 50), $parts),
            static fn (string $t): bool => $t !== '',
        )));

        $group->update(['tags' => $tags]);

        return back()->with('success', 'Label preset grup diperbarui.');
    }

    public function create(Request $request): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $accounts = WhatsappAccount::query()
            ->orderBy('id')
            ->get(['id', 'label', 'waha_session_name', 'connection_status', 'requires_manual_verification'])
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'connection_status' => $a->connection_status,
                'can_send' => $a->canSendOutbound(),
            ])
            ->values();

        $groups = WhatsappGroup::query()
            ->where('is_member', true)
            ->orderBy('is_announce')
            ->orderBy('subject')
            ->get(['id', 'whatsapp_account_id', 'group_jid', 'subject', 'is_announce', 'tags']);

        $stagedSource = null;
        if ($request->boolean('from_promo_studio')) {
            $rawStaged = $request->session()->get('promo_studio.staged_source');
            if (is_array($rawStaged) && ! empty($rawStaged['source_provider_message_id'])) {
                $stagedSource = $rawStaged;
            }
        } elseif ($request->integer('staged_template_id') > 0) {
            $tpl = PromoTemplate::query()->find($request->integer('staged_template_id'));
            if ($tpl !== null && $tpl->last_staged_provider_message_id !== null && $tpl->last_staged_chat_id !== null) {
                $stagedSource = [
                    'whatsapp_account_id' => $tpl->whatsapp_account_id ?: ($accounts->first()['id'] ?? null),
                    'name' => $tpl->name,
                    'source_type' => GroupForwardJob::SOURCE_PROMO_STUDIO,
                    'source_chat_id' => $tpl->last_staged_chat_id,
                    'source_provider_message_id' => $tpl->last_staged_provider_message_id,
                    'source_preview' => mb_substr($tpl->custom_caption ?: $tpl->title, 0, 500),
                    'source_has_media' => $tpl->banner_media_asset_id !== null,
                    'source_sender_label' => 'Promo Studio (+'.($tpl->last_staged_phone ?? '').')',
                    'banner_url' => $tpl->banner_media_asset_id !== null ? "/media/{$tpl->banner_media_asset_id}" : null,
                    'staging_phone' => $tpl->last_staged_phone,
                ];
            }
        }

        return Inertia::render('GroupForwards/Create', [
            'accounts' => $accounts,
            'groups' => $groups,
            'stagedSource' => $stagedSource,
        ]);
    }

    public function sourceChats(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        if (! $account->canSendOutbound()) {
            return response()->json(['message' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.'], 422);
        }

        try {
            $chats = $this->directory->listChats($account->waha_session_name, 100, 0);
        } catch (WahaClientException|WahaAmbiguousTimeoutException $e) {
            Log::warning('WAHA source chats fetch failed', [
                'whatsapp_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Gagal memuat daftar chat sumber dari WAHA.'], 502);
        }

        $items = [];
        foreach ($chats as $chat) {
            $lower = strtolower($chat->id);
            if ($lower === 'status@broadcast' || str_ends_with($lower, '@broadcast') || str_ends_with($lower, '@newsletter')) {
                continue;
            }
            $items[] = [
                'chat_id' => $chat->id,
                'label' => $chat->name ?: $chat->id,
                'is_group' => str_ends_with($lower, '@g.us'),
            ];
        }

        return response()->json(['chats' => $items]);
    }

    public function sourceMessages(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'source_type' => ['required', Rule::in([
                GroupForwardJob::SOURCE_INBOX,
                GroupForwardJob::SOURCE_WAHA_CHAT,
            ])],
            'chat_id' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);

        if ($data['source_type'] === GroupForwardJob::SOURCE_INBOX) {
            $search = trim((string) ($data['search'] ?? ''));

            $query = Message::query()
                ->with(['conversation.contact:id,display_name,phone_e164,external_chat_id'])
                ->where('whatsapp_account_id', $account->id)
                ->whereNotNull('provider_message_id')
                ->where('provider_message_id', '!=', '')
                ->orderByDesc('provider_timestamp')
                ->orderByDesc('id');

            if ($search !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
                $query->whereRaw('LOWER(COALESCE(body, \'\')) LIKE ?', ["%{$escaped}%"]);
            }

            $messages = $query->limit(30)->get()->map(static function (Message $m): array {
                $contact = $m->conversation?->contact;
                $senderLabel = $contact?->display_name ?: ($contact?->phone_e164 ?: ($contact?->external_chat_id ?? 'Pelanggan'));

                return [
                    'provider_message_id' => $m->provider_message_id,
                    'chat_id' => $contact?->external_chat_id ?: ($contact?->phone_e164 ?: 'inbox:'.$m->conversation_id),
                    'sender_label' => $m->direction === Message::DIRECTION_OUTBOUND ? 'Anda' : $senderLabel,
                    'body' => $m->body,
                    'has_media' => $m->media_asset_id !== null || $m->media_placeholder !== null,
                    'timestamp' => $m->provider_timestamp?->toIso8601String(),
                ];
            })->values();

            return response()->json(['messages' => $messages]);
        }

        $chatId = trim((string) ($data['chat_id'] ?? ''));
        if ($chatId === '') {
            return response()->json(['messages' => []]);
        }
        if (! $account->canSendOutbound()) {
            return response()->json(['message' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.'], 422);
        }

        try {
            $wahaMessages = $this->groupGateway->getRecentChatMessages($account->waha_session_name, $chatId, 20);
        } catch (WahaClientException|WahaAmbiguousTimeoutException $e) {
            Log::warning('WAHA source messages fetch failed', [
                'whatsapp_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Gagal memuat pesan terbaru dari WAHA.'], 502);
        }

        $mapped = array_map(static fn ($m): array => [
            'provider_message_id' => $m->providerMessageId,
            'chat_id' => $chatId,
            'sender_label' => $m->fromMe ? 'Anda' : ($m->senderName ?: $chatId),
            'body' => $m->body,
            'has_media' => $m->hasMedia,
            'timestamp' => $m->timestampUtc->toIso8601String(),
        ], $wahaMessages);

        return response()->json(['messages' => $mapped]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'name' => ['required', 'string', 'max:160'],
            'source_type' => ['required', Rule::in([
                GroupForwardJob::SOURCE_INBOX,
                GroupForwardJob::SOURCE_WAHA_CHAT,
                GroupForwardJob::SOURCE_PROMO_STUDIO,
            ])],
            'source_chat_id' => ['required', 'string', 'max:120'],
            'source_provider_message_id' => ['required', 'string', 'max:255'],
            'source_preview' => ['nullable', 'string', 'max:500'],
            'source_has_media' => ['sometimes', 'boolean'],
            'source_sender_label' => ['nullable', 'string', 'max:160'],
            'target_group_jids' => ['required', 'array', 'min:1', 'max:500'],
            'target_group_jids.*' => ['string', 'max:120'],
            'schedule_mode' => ['required', Rule::in(GroupForwardJob::SCHEDULE_MODES)],
            'scheduled_slots_wib' => ['sometimes', 'array'],
            'scheduled_slots_wib.*' => ['string'],
            'days_of_week' => ['sometimes', 'array'],
            'days_of_week.*' => ['integer', 'between:0,6'],
            'times_wib' => ['sometimes', 'array'],
            'times_wib.*' => ['string'],
            'start_date' => ['nullable', 'string'],
            'end_date' => ['nullable', 'string'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $job = $this->scheduleService->createJob($request->user(), $account, $data, $request->ip());

        if ($job->schedule_mode === GroupForwardJob::MODE_NOW) {
            $this->orchestrator->promoteNextQueuedForAccount($account);
        }

        return redirect()
            ->route('group-forwards.show', $job)
            ->with('success', "Tugas Forward Grup berhasil dibuat dengan {$job->runs->count()} jadwal eksekusi.");
    }

    public function show(Request $request, GroupForwardJob $job): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $job->load(['whatsappAccount:id,label,connection_status,requires_manual_verification']);

        $selectedRunId = $request->integer('run_id') ?: null;

        $runs = $job->runs()
            ->withCount([
                'deliveries as pending_count' => static fn ($q) => $q->whereIn('status', [GroupForwardDelivery::STATUS_PENDING, GroupForwardDelivery::STATUS_PROCESSING]),
                'deliveries as paused_count' => static fn ($q) => $q->where('status', GroupForwardDelivery::STATUS_PAUSED),
                'deliveries as submitted_count' => static fn ($q) => $q->where('status', GroupForwardDelivery::STATUS_SUBMITTED),
                'deliveries as confirmed_count' => static fn ($q) => $q->where('status', GroupForwardDelivery::STATUS_CONFIRMED),
                'deliveries as failed_count' => static fn ($q) => $q->where('status', GroupForwardDelivery::STATUS_FAILED),
                'deliveries as needs_review_count' => static fn ($q) => $q->where('status', GroupForwardDelivery::STATUS_NEEDS_REVIEW),
                'deliveries as skipped_count' => static fn ($q) => $q->where('status', GroupForwardDelivery::STATUS_SKIPPED),
            ])
            ->get();

        $activeRun = $selectedRunId !== null
            ? $runs->firstWhere('id', $selectedRunId)
            : ($runs->firstWhere('status', GroupForwardRun::STATUS_RUNNING) ?? $runs->first());

        $deliveries = $activeRun !== null
            ? $activeRun->deliveries()
                ->orderByRaw("CASE WHEN status = 'needs_review' THEN 0 WHEN status = 'failed' THEN 1 WHEN status = 'processing' THEN 2 ELSE 3 END")
                ->orderBy('id')
                ->limit(500)
                ->get()
                ->map(static fn (GroupForwardDelivery $d): array => [
                    'id' => $d->id,
                    'group_jid' => $d->group_jid,
                    'group_subject_snapshot' => $d->group_subject_snapshot,
                    'status' => $d->status,
                    'provider_message_id' => $d->provider_message_id,
                    'ack_level' => $d->ack_level,
                    'attempt_count' => $d->attempt_count,
                    'submitted_at' => $d->submitted_at?->toIso8601String(),
                    'confirmed_at' => $d->confirmed_at?->toIso8601String(),
                    'skip_or_fail_reason' => $d->skip_or_fail_reason,
                    'last_error' => $d->last_error,
                ])
                ->values()
            : collect();

        return Inertia::render('GroupForwards/Show', [
            'job' => [
                'id' => $job->id,
                'name' => $job->name,
                'status' => $job->status,
                'account_label' => $job->whatsappAccount?->label ?? '-',
                'account_can_send' => $job->whatsappAccount?->canSendOutbound() ?? false,
                'source_type' => $job->source_type,
                'source_sender_label' => $job->source_sender_label,
                'source_preview' => $job->source_preview,
                'source_has_media' => $job->source_has_media,
                'schedule_mode' => $job->schedule_mode,
                'recurrence_config' => $job->recurrence_config,
                'target_groups_count' => count($job->target_group_jids ?? []),
                'created_at' => $job->created_at?->toIso8601String(),
            ],
            'runs' => $runs->map(static fn (GroupForwardRun $r): array => [
                'id' => $r->id,
                'status' => $r->status,
                'scheduled_at' => $r->scheduled_at?->toIso8601String(),
                'expires_at' => $r->expires_at?->toIso8601String(),
                'next_dispatch_at' => $r->next_dispatch_at?->toIso8601String(),
                'pacing_status_note' => $r->pacing_status_note,
                'paused_reason' => $r->paused_reason,
                'total_groups' => $r->total_groups,
                'started_at' => $r->started_at?->toIso8601String(),
                'finished_at' => $r->finished_at?->toIso8601String(),
                'pending_count' => (int) ($r->pending_count ?? 0),
                'paused_count' => (int) ($r->paused_count ?? 0),
                'submitted_count' => (int) ($r->submitted_count ?? 0),
                'confirmed_count' => (int) ($r->confirmed_count ?? 0),
                'failed_count' => (int) ($r->failed_count ?? 0),
                'needs_review_count' => (int) ($r->needs_review_count ?? 0),
                'skipped_count' => (int) ($r->skipped_count ?? 0),
            ])->values(),
            'selectedRunId' => $activeRun?->id,
            'deliveries' => $deliveries,
        ]);
    }

    public function pauseJob(Request $request, GroupForwardJob $job): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->scheduleService->pauseJob($request->user(), $job, $request->ip());

        return back()->with('success', 'Seluruh jadwal tugas forward berhasil dijeda.');
    }

    public function resumeJob(Request $request, GroupForwardJob $job): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $resumed = $this->scheduleService->resumeJob($request->user(), $job, $request->ip());

        if ($resumed->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($resumed->whatsappAccount);
        }

        return back()->with('success', 'Tugas forward dilanjutkan (jadwal terlewat > 15 menit dilewati otomatis demi keamanan).');
    }

    public function cancelJob(Request $request, GroupForwardJob $job): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->scheduleService->cancelJob($request->user(), $job, $request->ip());

        return back()->with('success', 'Seluruh jadwal tugas forward dibatalkan.');
    }

    public function pauseRun(Request $request, GroupForwardJob $job, GroupForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($run->group_forward_job_id === $job->id, 404);

        $this->scheduleService->pauseRun($request->user(), $run, 'manual_pause', $request->ip());

        return back()->with('success', 'Jadwal eksekusi berhasil dijeda.');
    }

    public function resumeRun(Request $request, GroupForwardJob $job, GroupForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($run->group_forward_job_id === $job->id, 404);

        $resumed = $this->scheduleService->resumeRun($request->user(), $run, $request->ip());
        if ($resumed->status === GroupForwardRun::STATUS_QUEUED && $job->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($job->whatsappAccount);
        }

        return back()->with('success', 'Jadwal eksekusi dilanjutkan.');
    }

    public function cancelRun(Request $request, GroupForwardJob $job, GroupForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($run->group_forward_job_id === $job->id, 404);

        $this->scheduleService->cancelRun($request->user(), $run, $request->ip());

        return back()->with('success', 'Jadwal eksekusi dibatalkan.');
    }

    public function retryFailedRun(Request $request, GroupForwardJob $job, GroupForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($run->group_forward_job_id === $job->id, 404);

        $this->scheduleService->retryFailedDeliveries($request->user(), $run, $request->ip());
        if ($job->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($job->whatsappAccount);
        }

        return back()->with('success', 'Pengiriman grup berstatus gagal diantrekan ulang.');
    }

    public function resolveDelivery(Request $request, GroupForwardJob $job, GroupForwardDelivery $delivery): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($delivery->run?->group_forward_job_id === $job->id, 404);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['mark_sent', 'mark_failed'])],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $this->scheduleService->resolveNeedsReviewDelivery(
            actor: $request->user(),
            delivery: $delivery,
            decision: $data['decision'],
            note: $data['note'],
            ipAddress: $request->ip(),
        );

        return back()->with('success', 'Status Perlu Tinjauan berhasil diselesaikan dan dicatat di Audit Log.');
    }
}

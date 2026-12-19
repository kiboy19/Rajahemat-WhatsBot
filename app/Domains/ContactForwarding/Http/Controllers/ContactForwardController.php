<?php

namespace App\Domains\ContactForwarding\Http\Controllers;

use App\Domains\ContactForwarding\Services\ContactForwardOrchestratorService;
use App\Domains\ContactForwarding\Services\ContactForwardService;
use App\Domains\ContactForwarding\Services\ContactGroupService;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactForwardDelivery;
use App\Models\ContactForwardJob;
use App\Models\ContactForwardRun;
use App\Models\PromoTemplate;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ContactForwardController extends Controller
{
    public function __construct(
        private readonly ContactGroupService $groupService,
        private readonly ContactForwardService $forwardService,
        private readonly ContactForwardOrchestratorService $orchestrator,
    ) {}

    public function index(Request $request): Response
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

        $stagedSource = $this->resolveStagedSource($request, $accounts->all());
        $requestedTab = (string) $request->query('tab', '');
        $initialTab = in_array($requestedTab, ['create', 'groups', 'jobs'], true)
            ? $requestedTab
            : ($stagedSource !== null || $request->integer('group_id') > 0 ? 'create' : 'create');

        $contactGroups = $this->groupService->listGroups();

        $contacts = Contact::query()
            ->with([
                'consent:id,contact_id,whatsapp_account_id,status',
                'contactGroups:id',
            ])
            ->orderBy('display_name')
            ->orderBy('id')
            ->limit(2500)
            ->get(['id', 'whatsapp_account_id', 'display_name', 'phone_e164', 'external_chat_id', 'tags', 'last_inbound_at'])
            ->map(static fn (Contact $c): array => [
                'id' => $c->id,
                'whatsapp_account_id' => $c->whatsapp_account_id,
                'display_name' => $c->display_name ?: ($c->phone_e164 ?: ($c->external_chat_id ?: "Kontak #{$c->id}")),
                'phone_e164' => $c->phone_e164,
                'external_chat_id' => $c->external_chat_id,
                'consent_status' => $c->consent?->status ?? ContactConsent::STATUS_UNKNOWN,
                'group_ids' => $c->contactGroups->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                'has_valid_chat' => (is_string($c->external_chat_id) && trim($c->external_chat_id) !== '')
                    || (is_string($c->phone_e164) && strlen((string) preg_replace('/\D+/', '', $c->phone_e164)) >= 8),
            ])
            ->values();

        $jobs = ContactForwardJob::query()
            ->with([
                'whatsappAccount:id,label',
                'runs:id,contact_forward_job_id,session_number,status,scheduled_at,next_dispatch_at,pacing_status_note,total_contacts',
            ])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(static function (ContactForwardJob $job): array {
                $runs = $job->runs;
                $nextRun = $runs->first(static fn (ContactForwardRun $r): bool => in_array($r->status, [
                    ContactForwardRun::STATUS_RUNNING,
                    ContactForwardRun::STATUS_QUEUED,
                    ContactForwardRun::STATUS_SCHEDULED,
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
                    'target_contacts_count' => count($job->target_contact_ids ?? []),
                    'total_runs' => $runs->count(),
                    'completed_runs' => $runs->whereIn('status', [
                        ContactForwardRun::STATUS_COMPLETED,
                        ContactForwardRun::STATUS_COMPLETED_WITH_ERRORS,
                    ])->count(),
                    'total_deliveries' => (int) $runs->sum('total_contacts'),
                    'next_run_at' => $nextRun?->next_dispatch_at?->toIso8601String() ?? $nextRun?->scheduled_at?->toIso8601String(),
                    'pacing_status_note' => $nextRun?->pacing_status_note,
                    'created_at' => $job->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return Inertia::render('ContactForwards/Index', [
            'accounts' => $accounts,
            'contactGroups' => $contactGroups,
            'contacts' => $contacts,
            'jobs' => $jobs,
            'stagedSource' => $stagedSource,
            'initialTab' => $initialTab,
            'initialGroupId' => $request->integer('group_id') ?: null,
        ]);
    }

    public function previewSchedule(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'contact_group_ids' => ['sometimes', 'array', 'max:50'],
            'contact_group_ids.*' => ['integer'],
            'target_contact_ids' => ['sometimes', 'array', 'max:5000'],
            'target_contact_ids.*' => ['integer'],
            'schedule_mode' => ['required', Rule::in(ContactForwardJob::SCHEDULE_MODES)],
            'start_at_wib' => ['nullable', 'string', 'max:40'],
            'delay_min_sec' => ['required', 'integer', 'min:5', 'max:600'],
            'delay_max_sec' => ['required', 'integer', 'min:5', 'max:900'],
            'shuffle' => ['sometimes', 'boolean'],
            'batch_rest_enabled' => ['sometimes', 'boolean'],
            'batch_rest_every' => ['sometimes', 'integer', 'min:5', 'max:100'],
            'batch_rest_min_sec' => ['sometimes', 'integer', 'min:30', 'max:1800'],
            'batch_rest_max_sec' => ['sometimes', 'integer', 'min:30', 'max:3600'],
            'session_count' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'session_gap_min_hours' => ['sometimes', 'integer', 'min:1', 'max:48'],
            'session_gap_max_hours' => ['sometimes', 'integer', 'min:1', 'max:72'],
            'max_per_session' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $preview = $this->forwardService->previewSchedule($account, $data);

        return response()->json(['preview' => $preview]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')],
            'name' => ['required', 'string', 'max:160'],
            'source_type' => ['required', Rule::in([
                ContactForwardJob::SOURCE_PROMO_STUDIO,
                ContactForwardJob::SOURCE_INBOX,
                ContactForwardJob::SOURCE_WAHA_CHAT,
            ])],
            'source_chat_id' => ['required', 'string', 'max:120'],
            'source_provider_message_id' => ['required', 'string', 'max:255'],
            'source_preview' => ['nullable', 'string', 'max:500'],
            'source_has_media' => ['sometimes', 'boolean'],
            'source_sender_label' => ['nullable', 'string', 'max:160'],
            'contact_group_ids' => ['sometimes', 'array', 'max:50'],
            'contact_group_ids.*' => ['integer'],
            'target_contact_ids' => ['sometimes', 'array', 'max:5000'],
            'target_contact_ids.*' => ['integer'],
            'schedule_mode' => ['required', Rule::in(ContactForwardJob::SCHEDULE_MODES)],
            'start_at_wib' => ['nullable', 'string', 'max:40'],
            'delay_min_sec' => ['required', 'integer', 'min:5', 'max:600'],
            'delay_max_sec' => ['required', 'integer', 'min:5', 'max:900'],
            'shuffle' => ['sometimes', 'boolean'],
            'batch_rest_enabled' => ['sometimes', 'boolean'],
            'batch_rest_every' => ['sometimes', 'integer', 'min:5', 'max:100'],
            'batch_rest_min_sec' => ['sometimes', 'integer', 'min:30', 'max:1800'],
            'batch_rest_max_sec' => ['sometimes', 'integer', 'min:30', 'max:3600'],
            'session_count' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'session_gap_min_hours' => ['sometimes', 'integer', 'min:1', 'max:48'],
            'session_gap_max_hours' => ['sometimes', 'integer', 'min:1', 'max:72'],
            'max_per_session' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'planned_sessions' => ['sometimes', 'nullable', 'array', 'max:30'],
        ]);

        $account = WhatsappAccount::query()->findOrFail($data['whatsapp_account_id']);
        $job = $this->forwardService->createJob($request->user(), $account, $data, $request->ip());

        if ($job->runs->contains('status', ContactForwardRun::STATUS_QUEUED)) {
            $this->orchestrator->promoteNextQueuedForAccount($account);
        }

        return redirect()
            ->route('contact-forwards.show', $job)
            ->with('success', "Tugas Forward Kontak \"{$job->name}\" berhasil dijadwalkan ({$job->runs->count()} sesi).");
    }

    public function show(Request $request, ContactForwardJob $contactForwardJob): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $contactForwardJob->load(['whatsappAccount:id,label,connection_status,requires_manual_verification', 'runs']);

        $selectedRunId = $request->integer('run_id') ?: ($contactForwardJob->runs->first()?->id ?? null);

        $runs = $contactForwardJob->runs->map(static function (ContactForwardRun $r): array {
            $counts = $r->deliveries()
                ->reorder()
                ->selectRaw('status, COUNT(*) as cnt')
                ->groupBy('status')
                ->pluck('cnt', 'status')
                ->all();

            return [
                'id' => $r->id,
                'session_number' => $r->session_number,
                'status' => $r->status,
                'scheduled_at' => $r->scheduled_at?->toIso8601String(),
                'expires_at' => $r->expires_at?->toIso8601String(),
                'next_dispatch_at' => $r->next_dispatch_at?->toIso8601String(),
                'pacing_status_note' => $r->pacing_status_note,
                'paused_reason' => $r->paused_reason,
                'total_contacts' => $r->total_contacts,
                'started_at' => $r->started_at?->toIso8601String(),
                'finished_at' => $r->finished_at?->toIso8601String(),
                'pending_count' => (int) ($counts[ContactForwardDelivery::STATUS_PENDING] ?? 0),
                'paused_count' => (int) ($counts[ContactForwardDelivery::STATUS_PAUSED] ?? 0),
                'submitted_count' => (int) ($counts[ContactForwardDelivery::STATUS_SUBMITTED] ?? 0),
                'confirmed_count' => (int) ($counts[ContactForwardDelivery::STATUS_CONFIRMED] ?? 0),
                'failed_count' => (int) ($counts[ContactForwardDelivery::STATUS_FAILED] ?? 0),
                'needs_review_count' => (int) ($counts[ContactForwardDelivery::STATUS_NEEDS_REVIEW] ?? 0),
                'skipped_count' => (int) ($counts[ContactForwardDelivery::STATUS_SKIPPED] ?? 0),
            ];
        })->values();

        $deliveries = $selectedRunId !== null
            ? ContactForwardDelivery::query()
                ->where('contact_forward_run_id', $selectedRunId)
                ->orderBy('scheduled_at')
                ->orderBy('id')
                ->limit(1000)
                ->get()
                ->map(static fn (ContactForwardDelivery $d): array => [
                    'id' => $d->id,
                    'chat_id' => $d->chat_id,
                    'contact_name_snapshot' => $d->contact_name_snapshot,
                    'phone_snapshot' => $d->phone_snapshot,
                    'scheduled_at' => $d->scheduled_at?->toIso8601String(),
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

        return Inertia::render('ContactForwards/Show', [
            'job' => [
                'id' => $contactForwardJob->id,
                'name' => $contactForwardJob->name,
                'status' => $contactForwardJob->status,
                'account_label' => $contactForwardJob->whatsappAccount?->label ?? '-',
                'account_can_send' => $contactForwardJob->whatsappAccount?->canSendOutbound() ?? false,
                'source_type' => $contactForwardJob->source_type,
                'source_sender_label' => $contactForwardJob->source_sender_label,
                'source_preview' => $contactForwardJob->source_preview,
                'source_has_media' => $contactForwardJob->source_has_media,
                'schedule_mode' => $contactForwardJob->schedule_mode,
                'schedule_config' => $contactForwardJob->schedule_config,
                'target_contacts_count' => count($contactForwardJob->target_contact_ids ?? []),
                'created_at' => $contactForwardJob->created_at?->toIso8601String(),
            ],
            'runs' => $runs,
            'selectedRunId' => $selectedRunId,
            'deliveries' => $deliveries,
        ]);
    }

    public function pause(Request $request, ContactForwardJob $contactForwardJob): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->forwardService->pauseJob($request->user(), $contactForwardJob, $request->ip());

        return back()->with('success', 'Tugas forward kontak dijeda.');
    }

    public function resume(Request $request, ContactForwardJob $contactForwardJob): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $job = $this->forwardService->resumeJob($request->user(), $contactForwardJob, $request->ip());
        if ($job->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($job->whatsappAccount);
        }

        return back()->with('success', 'Tugas forward kontak dilanjutkan.');
    }

    public function cancel(Request $request, ContactForwardJob $contactForwardJob): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->forwardService->cancelJob($request->user(), $contactForwardJob, $request->ip());

        return back()->with('success', 'Tugas forward kontak dibatalkan.');
    }

    public function pauseRun(Request $request, ContactForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->forwardService->pauseRun($request->user(), $run, $request->ip());

        return back()->with('success', "Sesi #{$run->session_number} dijeda.");
    }

    public function resumeRun(Request $request, ContactForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $resumed = $this->forwardService->resumeRun($request->user(), $run, $request->ip());
        if ($resumed->status === ContactForwardRun::STATUS_QUEUED && $resumed->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($resumed->whatsappAccount);
        }

        return back()->with('success', "Sesi #{$run->session_number} dilanjutkan.");
    }

    public function cancelRun(Request $request, ContactForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $this->forwardService->cancelRun($request->user(), $run, $request->ip());

        return back()->with('success', "Sesi #{$run->session_number} dibatalkan.");
    }

    public function retryFailedRun(Request $request, ContactForwardRun $run): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $retried = $this->forwardService->retryFailedDeliveries($request->user(), $run, $request->ip());
        if ($retried->whatsappAccount !== null) {
            $this->orchestrator->promoteNextQueuedForAccount($retried->whatsappAccount);
        }

        return back()->with('success', "Kontak gagal pada Sesi #{$run->session_number} dimasukkan ulang ke antrean.");
    }

    public function resolveDelivery(Request $request, ContactForwardDelivery $delivery): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['mark_sent', 'mark_failed'])],
            'note' => ['required', 'string', 'max:250'],
        ]);

        $this->forwardService->resolveNeedsReviewDelivery($request->user(), $delivery, $data['decision'], $data['note'], $request->ip());

        return back()->with('success', 'Status pengiriman kontak berhasil ditinjau.');
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @return ?array<string, mixed>
     */
    private function resolveStagedSource(Request $request, array $accounts): ?array
    {
        if ($request->boolean('from_promo_studio')) {
            $rawStaged = $request->session()->get('promo_studio.staged_source');
            if (is_array($rawStaged) && ! empty($rawStaged['source_provider_message_id'])) {
                return $rawStaged;
            }
        }

        if ($request->integer('staged_template_id') > 0) {
            $tpl = PromoTemplate::query()->find($request->integer('staged_template_id'));
            if ($tpl !== null && $tpl->last_staged_provider_message_id !== null && $tpl->last_staged_chat_id !== null) {
                return [
                    'whatsapp_account_id' => $tpl->whatsapp_account_id ?: ($accounts[0]['id'] ?? null),
                    'name' => $tpl->name,
                    'source_type' => ContactForwardJob::SOURCE_PROMO_STUDIO,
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

        return null;
    }
}

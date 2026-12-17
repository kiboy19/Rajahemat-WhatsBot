<?php

namespace App\Domains\ContactForwarding\Services;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactForwardDelivery;
use App\Models\ContactForwardJob;
use App\Models\ContactForwardRun;
use App\Models\ContactGroup;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactForwardService
{
    public const MISSED_GRACE_MINUTES = 15;

    public function __construct(
        private readonly RandomSchedulePlannerService $planner,
    ) {}

    /**
     * Resolve deduplicated contacts from selected ContactGroups and/or explicit contact_ids.
     * Opt-In rule: contacts inside Contact Groups or explicitly chosen are eligible WITHOUT requiring opted_in,
     * EXCEPT contacts with status = opted_out (STOP) which are ALWAYS skipped automatically.
     *
     * @param  list<int>  $contactGroupIds
     * @param  list<int>  $contactIds
     * @return array{
     *     eligible: list<array{id: int, chat_id: string, name: string, phone: ?string}>,
     *     skipped_opted_out_count: int,
     *     skipped_invalid_count: int
     * }
     */
    public function resolveTargets(WhatsappAccount $account, array $contactGroupIds, array $contactIds): array
    {
        $groupIds = array_values(array_unique(array_filter(array_map('intval', $contactGroupIds), static fn (int $v): bool => $v > 0)));
        $explicitIds = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn (int $v): bool => $v > 0)));

        $groupMemberIds = [];
        if ($groupIds !== []) {
            $groupMemberIds = DB::table('contact_group_members')
                ->join('contact_groups', 'contact_groups.id', '=', 'contact_group_members.contact_group_id')
                ->where('contact_groups.whatsapp_account_id', $account->id)
                ->whereIn('contact_groups.id', $groupIds)
                ->pluck('contact_group_members.contact_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        }

        $allIds = array_values(array_unique(array_merge($groupMemberIds, $explicitIds)));
        if ($allIds === []) {
            return [
                'eligible' => [],
                'skipped_opted_out_count' => 0,
                'skipped_invalid_count' => 0,
            ];
        }

        $contacts = Contact::query()
            ->with(['consent:id,contact_id,whatsapp_account_id,status'])
            ->where('whatsapp_account_id', $account->id)
            ->whereIn('id', $allIds)
            ->orderBy('id')
            ->get();

        $eligible = [];
        $skippedOptedOut = 0;
        $skippedInvalid = 0;

        foreach ($contacts as $contact) {
            if ($contact->consent?->status === ContactConsent::STATUS_OPTED_OUT) {
                $skippedOptedOut++;
                continue;
            }

            $chatId = trim((string) ($contact->external_chat_id ?? ''));
            if ($chatId === '') {
                $digits = preg_replace('/\D+/', '', (string) ($contact->phone_e164 ?? '')) ?? '';
                if ($digits !== '' && strlen($digits) >= 8) {
                    $chatId = "{$digits}@c.us";
                }
            }

            if ($chatId === '') {
                $skippedInvalid++;
                continue;
            }

            $eligible[] = [
                'id' => $contact->id,
                'chat_id' => $chatId,
                'name' => mb_substr($contact->display_name ?: ($contact->phone_e164 ?: $chatId), 0, 160),
                'phone' => $contact->phone_e164,
            ];
        }

        return [
            'eligible' => $eligible,
            'skipped_opted_out_count' => $skippedOptedOut,
            'skipped_invalid_count' => $skippedInvalid,
        ];
    }

    /**
     * Build a live random schedule preview without persisting anything.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function previewSchedule(WhatsappAccount $account, array $input, ?CarbonImmutable $nowUtc = null): array
    {
        $resolved = $this->resolveTargets(
            account: $account,
            contactGroupIds: (array) ($input['contact_group_ids'] ?? []),
            contactIds: (array) ($input['target_contact_ids'] ?? []),
        );

        if ($resolved['eligible'] === []) {
            throw ValidationException::withMessages([
                'target_contact_ids' => 'Tidak ada kontak aktif yang dapat dikirimi (pastikan kontak bukan Opted-Out dan memiliki nomor WA valid).',
            ]);
        }

        $plan = $this->planner->plan($account, $resolved['eligible'], $input, $nowUtc);
        $plan['skipped_opted_out_count'] = $resolved['skipped_opted_out_count'];
        $plan['skipped_invalid_count'] = $resolved['skipped_invalid_count'];

        return $plan;
    }

    /**
     * Create a ContactForwardJob along with its sessions (runs) and exact-second deliveries.
     *
     * @param  array<string, mixed>  $input
     */
    public function createJob(
        User $actor,
        WhatsappAccount $account,
        array $input,
        ?string $ipAddress = null,
    ): ContactForwardJob {
        if (! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'whatsapp_account_id' => 'Nomor WhatsApp harus berstatus Working dan terverifikasi sebelum menjadwalkan forward kontak.',
            ]);
        }

        $groupIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($input['contact_group_ids'] ?? [])),
            static fn (int $v): bool => $v > 0,
        )));

        $resolved = $this->resolveTargets(
            account: $account,
            contactGroupIds: $groupIds,
            contactIds: (array) ($input['target_contact_ids'] ?? []),
        );

        if ($resolved['eligible'] === []) {
            throw ValidationException::withMessages([
                'target_contact_ids' => 'Pilih minimal satu Grup Kontak atau kontak aktif (non Opted-Out).',
            ]);
        }

        $eligibleById = [];
        foreach ($resolved['eligible'] as $item) {
            $eligibleById[$item['id']] = $item;
        }

        $sourceType = (string) ($input['source_type'] ?? ContactForwardJob::SOURCE_PROMO_STUDIO);
        $sourceProviderMessageId = trim((string) ($input['source_provider_message_id'] ?? ''));
        $sourceChatId = trim((string) ($input['source_chat_id'] ?? ''));
        $sourcePreview = isset($input['source_preview']) ? mb_substr(trim((string) $input['source_preview']), 0, 500) : null;
        $sourceHasMedia = (bool) ($input['source_has_media'] ?? false);
        $sourceSenderLabel = isset($input['source_sender_label']) ? mb_substr(trim((string) $input['source_sender_label']), 0, 160) : null;

        if ($sourceType === ContactForwardJob::SOURCE_INBOX) {
            $inboxMessage = Message::query()
                ->with(['conversation.contact:id,display_name,phone_e164,external_chat_id'])
                ->where('whatsapp_account_id', $account->id)
                ->where('provider_message_id', $sourceProviderMessageId)
                ->first();

            if ($inboxMessage === null) {
                throw ValidationException::withMessages([
                    'source_provider_message_id' => 'Pesan sumber Inbox tidak ditemukan pada nomor WhatsApp yang dipilih.',
                ]);
            }

            $contact = $inboxMessage->conversation?->contact;
            $contactLabel = $contact?->display_name ?: ($contact?->phone_e164 ?: ($contact?->external_chat_id ?? 'Pelanggan'));
            $sourceChatId = $contact?->external_chat_id ?: ($contact?->phone_e164 ?: 'inbox:'.$inboxMessage->conversation_id);
            $sourceHasMedia = $inboxMessage->media_asset_id !== null || $inboxMessage->media_placeholder !== null;
            $sourceSenderLabel = mb_substr($inboxMessage->direction === Message::DIRECTION_OUTBOUND ? 'Anda' : $contactLabel, 0, 160);
            $sourcePreview = $inboxMessage->body !== null
                ? mb_substr(trim((string) $inboxMessage->body), 0, 500)
                : ($sourceHasMedia ? '[Media / Lampiran]' : null);
        }

        $nowUtc = CarbonImmutable::now('UTC');
        $scheduleMode = (string) ($input['schedule_mode'] ?? ContactForwardJob::MODE_SINGLE_RANDOM);

        // Use exact user-previewed sessions if provided & valid, otherwise generate fresh random plan
        $plannedSessions = $this->extractValidPlannedSessions($input['planned_sessions'] ?? null, $eligibleById, $nowUtc);
        if ($plannedSessions === null) {
            $plan = $this->planner->plan($account, $resolved['eligible'], $input, $nowUtc);
            $plannedSessions = $plan['sessions'];
        }

        $validGroupIds = ContactGroup::query()
            ->where('whatsapp_account_id', $account->id)
            ->whereIn('id', $groupIds)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $scheduleConfig = [
            'start_at_wib' => (string) ($input['start_at_wib'] ?? ''),
            'delay_min_sec' => (int) ($input['delay_min_sec'] ?? 30),
            'delay_max_sec' => (int) ($input['delay_max_sec'] ?? 100),
            'shuffle' => filter_var($input['shuffle'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'batch_rest_enabled' => filter_var($input['batch_rest_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'batch_rest_every' => (int) ($input['batch_rest_every'] ?? 15),
            'session_count' => count($plannedSessions),
            'session_gap_min_hours' => (int) ($input['session_gap_min_hours'] ?? 2),
            'session_gap_max_hours' => (int) ($input['session_gap_max_hours'] ?? 4),
            'max_per_session' => isset($input['max_per_session']) && is_numeric($input['max_per_session'])
                ? (int) $input['max_per_session']
                : null,
        ];

        return DB::transaction(function () use (
            $actor,
            $account,
            $input,
            $sourceType,
            $sourceChatId,
            $sourceProviderMessageId,
            $sourcePreview,
            $sourceHasMedia,
            $sourceSenderLabel,
            $validGroupIds,
            $eligibleById,
            $scheduleMode,
            $scheduleConfig,
            $plannedSessions,
            $nowUtc,
            $ipAddress,
        ): ContactForwardJob {
            $job = ContactForwardJob::create([
                'whatsapp_account_id' => $account->id,
                'name' => mb_substr(trim((string) $input['name']), 0, 160),
                'status' => ContactForwardJob::STATUS_ACTIVE,
                'source_type' => $sourceType,
                'source_chat_id' => $sourceChatId,
                'source_provider_message_id' => $sourceProviderMessageId,
                'source_preview' => $sourcePreview,
                'source_has_media' => $sourceHasMedia,
                'source_sender_label' => $sourceSenderLabel,
                'contact_group_ids' => $validGroupIds,
                'target_contact_ids' => array_keys($eligibleById),
                'schedule_mode' => $scheduleMode,
                'schedule_config' => $scheduleConfig,
                'created_by_user_id' => $actor->id,
            ]);

            $totalDeliveries = 0;

            foreach ($plannedSessions as $sIdx => $session) {
                $items = $session['items'];
                if ($items === []) {
                    continue;
                }

                $firstItemAt = CarbonImmutable::parse($items[0]['scheduled_at_utc'], 'UTC');
                $lastItemAt = CarbonImmutable::parse($items[count($items) - 1]['scheduled_at_utc'], 'UTC');
                $isDueImmediately = $firstItemAt->lessThanOrEqualTo($nowUtc->addSeconds(30));

                $run = ContactForwardRun::create([
                    'contact_forward_job_id' => $job->id,
                    'whatsapp_account_id' => $account->id,
                    'session_number' => (int) ($session['session_number'] ?? ($sIdx + 1)),
                    'scheduled_at' => $firstItemAt,
                    'expires_at' => $lastItemAt->addHours(24),
                    'status' => $isDueImmediately ? ContactForwardRun::STATUS_QUEUED : ContactForwardRun::STATUS_SCHEDULED,
                    'total_contacts' => count($items),
                ]);

                $deliveryRows = [];
                foreach ($items as $item) {
                    $contactId = (int) $item['id'];
                    $snap = $eligibleById[$contactId];
                    $deliveryRows[] = [
                        'contact_forward_run_id' => $run->id,
                        'whatsapp_account_id' => $account->id,
                        'contact_id' => $contactId,
                        'chat_id' => $snap['chat_id'],
                        'contact_name_snapshot' => $snap['name'],
                        'phone_snapshot' => $snap['phone'],
                        'scheduled_at' => CarbonImmutable::parse($item['scheduled_at_utc'], 'UTC'),
                        'status' => ContactForwardDelivery::STATUS_PENDING,
                        'attempt_count' => 0,
                        'created_at' => $nowUtc,
                        'updated_at' => $nowUtc,
                    ];
                    $totalDeliveries++;
                }

                foreach (array_chunk($deliveryRows, 250) as $chunk) {
                    ContactForwardDelivery::insert($chunk);
                }
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'contact_forward.created',
                'subject_type' => ContactForwardJob::class,
                'subject_id' => $job->id,
                'metadata' => [
                    'schedule_mode' => $scheduleMode,
                    'sessions' => count($plannedSessions),
                    'total_deliveries' => $totalDeliveries,
                ],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $job->fresh(['runs']);
        });
    }

    public function pauseJob(User $actor, ContactForwardJob $job, ?string $ipAddress = null): ContactForwardJob
    {
        return DB::transaction(function () use ($actor, $job, $ipAddress): ContactForwardJob {
            $locked = ContactForwardJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ContactForwardJob::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['job' => 'Hanya tugas forward kontak aktif yang dapat dijeda.']);
            }
            $nowUtc = CarbonImmutable::now('UTC');

            $locked->update(['status' => ContactForwardJob::STATUS_PAUSED]);
            $runs = $locked->runs()
                ->whereIn('status', [ContactForwardRun::STATUS_SCHEDULED, ContactForwardRun::STATUS_QUEUED, ContactForwardRun::STATUS_RUNNING])
                ->lockForUpdate()
                ->get();

            foreach ($runs as $run) {
                $run->update([
                    'status' => ContactForwardRun::STATUS_PAUSED,
                    'paused_reason' => 'manual_job_pause',
                    'next_dispatch_at' => null,
                ]);
                $run->deliveries()
                    ->where('status', ContactForwardDelivery::STATUS_PENDING)
                    ->update(['status' => ContactForwardDelivery::STATUS_PAUSED, 'updated_at' => $nowUtc]);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.job_paused',
                'subject_type' => ContactForwardJob::class,
                'subject_id' => $locked->id,
                'metadata' => ['paused_runs' => $runs->count()],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh(['runs']);
        });
    }

    public function resumeJob(User $actor, ContactForwardJob $job, ?string $ipAddress = null): ContactForwardJob
    {
        return DB::transaction(function () use ($actor, $job, $ipAddress): ContactForwardJob {
            $locked = ContactForwardJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ContactForwardJob::STATUS_PAUSED) {
                throw ValidationException::withMessages(['job' => 'Hanya tugas yang dijeda yang dapat dilanjutkan.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['job' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $runs = $locked->runs()->where('status', ContactForwardRun::STATUS_PAUSED)->lockForUpdate()->get();

            foreach ($runs as $run) {
                if ($run->expires_at->lessThanOrEqualTo($nowUtc)) {
                    $this->expireLockedRun($run, $nowUtc);
                    continue;
                }

                $isFuture = $run->scheduled_at !== null && $run->scheduled_at->greaterThan($nowUtc);
                $run->deliveries()
                    ->where('status', ContactForwardDelivery::STATUS_PAUSED)
                    ->update(['status' => ContactForwardDelivery::STATUS_PENDING, 'updated_at' => $nowUtc]);

                $run->update([
                    'status' => $isFuture ? ContactForwardRun::STATUS_SCHEDULED : ContactForwardRun::STATUS_QUEUED,
                    'paused_reason' => null,
                    'pacing_status_note' => null,
                    'next_dispatch_at' => null,
                    'consecutive_failures' => 0,
                    'circuit_breaker_reset_at' => $nowUtc,
                ]);
            }

            $locked->update(['status' => ContactForwardJob::STATUS_ACTIVE]);
            $this->refreshParentJobStatus($locked->id);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.job_resumed',
                'subject_type' => ContactForwardJob::class,
                'subject_id' => $locked->id,
                'metadata' => ['resumed_runs' => $runs->count()],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh(['runs']);
        });
    }

    public function cancelJob(User $actor, ContactForwardJob $job, ?string $ipAddress = null): ContactForwardJob
    {
        return DB::transaction(function () use ($actor, $job, $ipAddress): ContactForwardJob {
            $locked = ContactForwardJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [ContactForwardJob::STATUS_ACTIVE, ContactForwardJob::STATUS_PAUSED], true)) {
                throw ValidationException::withMessages(['job' => 'Tugas forward kontak sudah selesai atau dibatalkan.']);
            }
            $nowUtc = CarbonImmutable::now('UTC');

            $runs = $locked->runs()
                ->whereIn('status', [
                    ContactForwardRun::STATUS_SCHEDULED,
                    ContactForwardRun::STATUS_QUEUED,
                    ContactForwardRun::STATUS_RUNNING,
                    ContactForwardRun::STATUS_PAUSED,
                ])
                ->lockForUpdate()
                ->get();

            foreach ($runs as $run) {
                $run->update([
                    'status' => ContactForwardRun::STATUS_CANCELLED,
                    'next_dispatch_at' => null,
                    'finished_at' => $nowUtc,
                ]);
                $run->deliveries()
                    ->whereIn('status', [ContactForwardDelivery::STATUS_PENDING, ContactForwardDelivery::STATUS_PAUSED])
                    ->update([
                        'status' => ContactForwardDelivery::STATUS_SKIPPED,
                        'skip_or_fail_reason' => 'job_cancelled',
                        'updated_at' => $nowUtc,
                    ]);
            }

            $locked->update(['status' => ContactForwardJob::STATUS_CANCELLED]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.job_cancelled',
                'subject_type' => ContactForwardJob::class,
                'subject_id' => $locked->id,
                'metadata' => ['cancelled_runs' => $runs->count()],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh(['runs']);
        });
    }

    public function pauseRun(User $actor, ContactForwardRun $run, ?string $ipAddress = null): ContactForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $ipAddress): ContactForwardRun {
            $locked = ContactForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [ContactForwardRun::STATUS_SCHEDULED, ContactForwardRun::STATUS_QUEUED, ContactForwardRun::STATUS_RUNNING], true)) {
                throw ValidationException::withMessages(['run' => 'Sesi ini tidak dapat dijeda pada status saat ini.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->update([
                'status' => ContactForwardRun::STATUS_PAUSED,
                'paused_reason' => 'manual_pause',
                'next_dispatch_at' => null,
            ]);
            $locked->deliveries()
                ->where('status', ContactForwardDelivery::STATUS_PENDING)
                ->update(['status' => ContactForwardDelivery::STATUS_PAUSED, 'updated_at' => $nowUtc]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.run_paused',
                'subject_type' => ContactForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function resumeRun(User $actor, ContactForwardRun $run, ?string $ipAddress = null): ContactForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $ipAddress): ContactForwardRun {
            $locked = ContactForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $nowUtc = CarbonImmutable::now('UTC');
            if ($locked->status !== ContactForwardRun::STATUS_PAUSED) {
                throw ValidationException::withMessages(['run' => 'Hanya sesi yang dijeda yang dapat dilanjutkan.']);
            }
            if ($locked->expires_at->lessThanOrEqualTo($nowUtc)) {
                $this->expireLockedRun($locked, $nowUtc);
                throw ValidationException::withMessages(['run' => 'Sesi telah melewati batas kedaluwarsa.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['run' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $isFuture = $locked->scheduled_at !== null && $locked->scheduled_at->greaterThan($nowUtc);
            $locked->deliveries()
                ->where('status', ContactForwardDelivery::STATUS_PAUSED)
                ->update(['status' => ContactForwardDelivery::STATUS_PENDING, 'updated_at' => $nowUtc]);

            $locked->update([
                'status' => $isFuture ? ContactForwardRun::STATUS_SCHEDULED : ContactForwardRun::STATUS_QUEUED,
                'paused_reason' => null,
                'pacing_status_note' => null,
                'next_dispatch_at' => null,
                'consecutive_failures' => 0,
                'circuit_breaker_reset_at' => $nowUtc,
            ]);
            $locked->job()->where('status', ContactForwardJob::STATUS_PAUSED)->update(['status' => ContactForwardJob::STATUS_ACTIVE]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.run_resumed',
                'subject_type' => ContactForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function cancelRun(User $actor, ContactForwardRun $run, ?string $ipAddress = null): ContactForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $ipAddress): ContactForwardRun {
            $locked = ContactForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $nowUtc = CarbonImmutable::now('UTC');
            if (! in_array($locked->status, [
                ContactForwardRun::STATUS_SCHEDULED,
                ContactForwardRun::STATUS_QUEUED,
                ContactForwardRun::STATUS_RUNNING,
                ContactForwardRun::STATUS_PAUSED,
            ], true)) {
                throw ValidationException::withMessages(['run' => 'Sesi sudah selesai atau dibatalkan.']);
            }

            $locked->update([
                'status' => ContactForwardRun::STATUS_CANCELLED,
                'next_dispatch_at' => null,
                'finished_at' => $nowUtc,
            ]);
            $locked->deliveries()
                ->whereIn('status', [ContactForwardDelivery::STATUS_PENDING, ContactForwardDelivery::STATUS_PAUSED])
                ->update([
                    'status' => ContactForwardDelivery::STATUS_SKIPPED,
                    'skip_or_fail_reason' => 'run_cancelled',
                    'updated_at' => $nowUtc,
                ]);
            $this->refreshParentJobStatus($locked->contact_forward_job_id);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.run_cancelled',
                'subject_type' => ContactForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function retryFailedDeliveries(User $actor, ContactForwardRun $run, ?string $ipAddress = null): ContactForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $ipAddress): ContactForwardRun {
            $locked = ContactForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ContactForwardRun::STATUS_COMPLETED_WITH_ERRORS) {
                throw ValidationException::withMessages(['run' => 'Hanya sesi selesai dengan error yang dapat diulang.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['run' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $failed = $locked->deliveries()->where('status', ContactForwardDelivery::STATUS_FAILED)->orderBy('id')->get();
            if ($failed->isEmpty()) {
                throw ValidationException::withMessages(['run' => 'Tidak ada kontak gagal untuk diulang.']);
            }

            $cfg = $locked->job?->schedule_config ?? [];
            $minD = max(10, (int) ($cfg['delay_min_sec'] ?? 30));
            $maxD = max($minD, (int) ($cfg['delay_max_sec'] ?? 60));
            $cursor = $nowUtc->addSeconds(5);

            foreach ($failed as $idx => $item) {
                if ($idx > 0) {
                    $cursor = $cursor->addSeconds(random_int($minD, $maxD));
                }
                $item->update([
                    'status' => ContactForwardDelivery::STATUS_PENDING,
                    'scheduled_at' => $cursor,
                    'skip_or_fail_reason' => null,
                    'last_error' => null,
                    'claimed_at' => null,
                ]);
            }

            $locked->update([
                'status' => ContactForwardRun::STATUS_QUEUED,
                'expires_at' => $cursor->addHours(24),
                'finished_at' => null,
                'next_dispatch_at' => null,
                'pacing_status_note' => null,
                'consecutive_failures' => 0,
                'circuit_breaker_reset_at' => $nowUtc,
            ]);
            $locked->job()->update(['status' => ContactForwardJob::STATUS_ACTIVE]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.run_retried_failed',
                'subject_type' => ContactForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => ['requeued' => $failed->count()],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function resolveNeedsReviewDelivery(
        User $actor,
        ContactForwardDelivery $delivery,
        string $decision,
        string $note,
        ?string $ipAddress = null,
    ): ContactForwardDelivery {
        $trimmedNote = trim($note);
        if ($trimmedNote === '') {
            throw ValidationException::withMessages(['note' => 'Catatan audit wajib diisi.']);
        }
        if (! in_array($decision, ['mark_sent', 'mark_failed'], true)) {
            throw ValidationException::withMessages(['decision' => 'Keputusan tidak valid.']);
        }

        return DB::transaction(function () use ($actor, $delivery, $decision, $trimmedNote, $ipAddress): ContactForwardDelivery {
            $locked = ContactForwardDelivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ContactForwardDelivery::STATUS_NEEDS_REVIEW) {
                throw ValidationException::withMessages(['delivery' => 'Item ini tidak berstatus Perlu Tinjauan.']);
            }
            $nowUtc = CarbonImmutable::now('UTC');

            if ($decision === 'mark_sent') {
                $locked->update([
                    'status' => ContactForwardDelivery::STATUS_CONFIRMED,
                    'confirmed_at' => $nowUtc,
                    'skip_or_fail_reason' => 'manual_marked_sent',
                    'last_error' => null,
                ]);
            } else {
                $locked->update([
                    'status' => ContactForwardDelivery::STATUS_FAILED,
                    'skip_or_fail_reason' => 'manual_marked_failed',
                ]);
            }

            $run = ContactForwardRun::query()->whereKey($locked->contact_forward_run_id)->lockForUpdate()->first();
            if ($run !== null) {
                $this->recalculateRunAndJobStatus($run);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'contact_forward.delivery_resolved',
                'subject_type' => ContactForwardDelivery::class,
                'subject_id' => $locked->id,
                'metadata' => ['decision' => $decision, 'note' => mb_substr($trimmedNote, 0, 250)],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function expireLockedRun(ContactForwardRun $locked, CarbonImmutable $nowUtc): void
    {
        $locked->update([
            'status' => ContactForwardRun::STATUS_EXPIRED,
            'next_dispatch_at' => null,
            'finished_at' => $nowUtc,
        ]);
        $locked->deliveries()
            ->whereIn('status', [ContactForwardDelivery::STATUS_PENDING, ContactForwardDelivery::STATUS_PAUSED])
            ->update([
                'status' => ContactForwardDelivery::STATUS_SKIPPED,
                'skip_or_fail_reason' => 'run_expired',
                'updated_at' => $nowUtc,
            ]);

        $this->refreshParentJobStatus($locked->contact_forward_job_id);
    }

    public function recalculateRunAndJobStatus(ContactForwardRun $run): ContactForwardRun
    {
        return DB::transaction(function () use ($run): ContactForwardRun {
            $locked = ContactForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [
                ContactForwardRun::STATUS_RUNNING,
                ContactForwardRun::STATUS_COMPLETED,
                ContactForwardRun::STATUS_COMPLETED_WITH_ERRORS,
            ], true)) {
                return $locked;
            }

            $stillOpen = $locked->deliveries()
                ->whereIn('status', [
                    ContactForwardDelivery::STATUS_PENDING,
                    ContactForwardDelivery::STATUS_PROCESSING,
                    ContactForwardDelivery::STATUS_PAUSED,
                ])
                ->exists();

            if ($stillOpen) {
                return $locked;
            }

            $hasProblems = $locked->deliveries()
                ->whereIn('status', [ContactForwardDelivery::STATUS_FAILED, ContactForwardDelivery::STATUS_NEEDS_REVIEW])
                ->exists();

            $locked->update([
                'status' => $hasProblems ? ContactForwardRun::STATUS_COMPLETED_WITH_ERRORS : ContactForwardRun::STATUS_COMPLETED,
                'next_dispatch_at' => null,
                'pacing_status_note' => null,
                'finished_at' => $locked->finished_at ?? CarbonImmutable::now('UTC'),
            ]);

            $this->refreshParentJobStatus($locked->contact_forward_job_id);

            return $locked->fresh();
        });
    }

    public function refreshParentJobStatus(int $jobId): void
    {
        $job = ContactForwardJob::query()->find($jobId);
        if ($job === null || $job->status === ContactForwardJob::STATUS_CANCELLED) {
            return;
        }

        $hasActive = $job->runs()
            ->whereIn('status', [
                ContactForwardRun::STATUS_SCHEDULED,
                ContactForwardRun::STATUS_QUEUED,
                ContactForwardRun::STATUS_RUNNING,
                ContactForwardRun::STATUS_PAUSED,
            ])
            ->exists();

        if (! $hasActive) {
            $job->update(['status' => ContactForwardJob::STATUS_COMPLETED]);
        }
    }

    /**
     * Validate and accept user-approved previewed sessions so exact timestamps match the preview 1-to-1.
     *
     * @param  array<int, array{id: int, chat_id: string, name: string, phone: ?string}>  $eligibleById
     * @return ?list<array{session_number: int, items: list<array{id: int, scheduled_at_utc: string}>}>
     */
    private function extractValidPlannedSessions(mixed $rawSessions, array $eligibleById, CarbonImmutable $nowUtc): ?array
    {
        if (! is_array($rawSessions) || $rawSessions === []) {
            return null;
        }

        $cleanSessions = [];
        $totalItems = 0;

        foreach ($rawSessions as $sIdx => $session) {
            if (! is_array($session) || ! is_array($session['items'] ?? null)) {
                return null;
            }

            $cleanItems = [];
            foreach ($session['items'] as $item) {
                if (! is_array($item)) {
                    return null;
                }
                $cid = (int) ($item['id'] ?? 0);
                if (! isset($eligibleById[$cid])) {
                    continue;
                }
                $atRaw = trim((string) ($item['scheduled_at_utc'] ?? ''));
                if ($atRaw === '') {
                    return null;
                }
                try {
                    $atUtc = CarbonImmutable::parse($atRaw, 'UTC');
                } catch (\Throwable) {
                    return null;
                }

                // If user spent a few seconds reviewing preview, clamp slightly past timestamps cleanly to now
                if ($atUtc->lessThan($nowUtc->subMinutes(10))) {
                    return null;
                }
                if ($atUtc->lessThan($nowUtc)) {
                    $atUtc = $nowUtc;
                }

                $cleanItems[] = [
                    'id' => $cid,
                    'scheduled_at_utc' => $atUtc->toIso8601String(),
                ];
                $totalItems++;
            }

            if ($cleanItems !== []) {
                $cleanSessions[] = [
                    'session_number' => (int) ($session['session_number'] ?? ($sIdx + 1)),
                    'items' => $cleanItems,
                ];
            }
        }

        if ($cleanSessions === [] || $totalItems === 0 || $totalItems > RandomSchedulePlannerService::MAX_TOTAL_DELIVERIES) {
            return null;
        }

        return $cleanSessions;
    }
}

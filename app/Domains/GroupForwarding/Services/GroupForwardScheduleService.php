<?php

namespace App\Domains\GroupForwarding\Services;

use App\Models\AuditLog;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardJob;
use App\Models\GroupForwardRun;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupForwardScheduleService
{
    public const MAX_MULTI_ONCE_SLOTS = 100;
    public const MAX_RECURRING_DAYS_SPAN = 90;
    public const MAX_RECURRING_TIMES_PER_DAY = 24;
    public const MAX_RECURRING_RUNS = 720;
    public const MISSED_GRACE_MINUTES = 15;

    /**
     * @param  array<string, mixed>  $input
     */
    public function createJob(
        User $actor,
        WhatsappAccount $account,
        array $input,
        ?string $ipAddress = null,
    ): GroupForwardJob {
        if (! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'whatsapp_account_id' => 'Nomor WhatsApp harus berstatus Working dan terverifikasi sebelum menjadwalkan forward grup.',
            ]);
        }

        $targetJids = array_values(array_unique(array_filter(
            array_map(static fn ($j): string => trim((string) $j), (array) ($input['target_group_jids'] ?? [])),
            static fn (string $j): bool => $j !== '' && str_ends_with(strtolower($j), '@g.us'),
        )));

        if ($targetJids === []) {
            throw ValidationException::withMessages([
                'target_group_jids' => 'Pilih minimal satu grup tujuan yang valid.',
            ]);
        }

        $writableGroups = WhatsappGroup::query()
            ->where('whatsapp_account_id', $account->id)
            ->whereIn('group_jid', $targetJids)
            ->where('is_member', true)
            ->where('is_announce', false)
            ->get()
            ->keyBy('group_jid');

        if ($writableGroups->isEmpty()) {
            throw ValidationException::withMessages([
                'target_group_jids' => 'Tidak ada grup tujuan aktif yang dapat dikirimi pesan (pastikan grup sudah disinkronkan dan bukan khusus admin).',
            ]);
        }

        $validJids = $writableGroups->keys()->values()->all();
        $sourceType = (string) ($input['source_type'] ?? GroupForwardJob::SOURCE_INBOX);
        $sourceProviderMessageId = trim((string) ($input['source_provider_message_id'] ?? ''));
        $sourceChatId = trim((string) ($input['source_chat_id'] ?? ''));
        $sourcePreview = isset($input['source_preview']) ? mb_substr(trim((string) $input['source_preview']), 0, 500) : null;
        $sourceHasMedia = (bool) ($input['source_has_media'] ?? false);
        $sourceSenderLabel = isset($input['source_sender_label']) ? mb_substr(trim((string) $input['source_sender_label']), 0, 160) : null;

        if ($sourceType === GroupForwardJob::SOURCE_INBOX) {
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

        $scheduleMode = (string) ($input['schedule_mode'] ?? GroupForwardJob::MODE_NOW);
        $tz = $account->timezone ?: 'Asia/Jakarta';
        $nowUtc = CarbonImmutable::now('UTC');

        [$runTimesUtc, $recurrenceConfig] = $this->resolveRunSchedule($scheduleMode, $input, $tz, $nowUtc);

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
            $validJids,
            $scheduleMode,
            $recurrenceConfig,
            $runTimesUtc,
            $nowUtc,
            $ipAddress,
        ): GroupForwardJob {
            $job = GroupForwardJob::create([
                'whatsapp_account_id' => $account->id,
                'name' => trim((string) $input['name']),
                'status' => GroupForwardJob::STATUS_ACTIVE,
                'source_type' => $sourceType,
                'source_chat_id' => $sourceChatId,
                'source_provider_message_id' => $sourceProviderMessageId,
                'source_preview' => $sourcePreview,
                'source_has_media' => $sourceHasMedia,
                'source_sender_label' => $sourceSenderLabel,
                'target_group_jids' => $validJids,
                'schedule_mode' => $scheduleMode,
                'recurrence_config' => $recurrenceConfig,
                'created_by_user_id' => $actor->id,
            ]);

            foreach ($runTimesUtc as $scheduledUtc) {
                $isImmediate = $scheduleMode === GroupForwardJob::MODE_NOW;
                $effectiveStart = $scheduledUtc ?? $nowUtc;

                $run = GroupForwardRun::create([
                    'group_forward_job_id' => $job->id,
                    'whatsapp_account_id' => $account->id,
                    'scheduled_at' => $isImmediate ? null : $scheduledUtc,
                    'expires_at' => $effectiveStart->addHours(24),
                    'status' => $isImmediate ? GroupForwardRun::STATUS_QUEUED : GroupForwardRun::STATUS_SCHEDULED,
                    'total_groups' => count($validJids),
                ]);

                if ($isImmediate) {
                    $this->materializeDeliveriesForRun($run);
                }
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'group_forward.created',
                'subject_type' => GroupForwardJob::class,
                'subject_id' => $job->id,
                'metadata' => [
                    'schedule_mode' => $scheduleMode,
                    'total_runs' => count($runTimesUtc),
                    'target_groups' => count($validJids),
                ],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $job->fresh(['runs']);
        });
    }

    /**
     * Lazily materialize deliveries for a run when entering queued status.
     * Re-checks whatsapp_groups so groups that became read-only or left are marked skipped cleanly.
     */
    public function materializeDeliveriesForRun(GroupForwardRun $run): int
    {
        if ($run->deliveries()->exists()) {
            return $run->deliveries()->count();
        }

        $job = $run->job()->firstOrFail();
        $jids = is_array($job->target_group_jids) ? $job->target_group_jids : [];
        if ($jids === []) {
            return 0;
        }

        $groupsByJid = WhatsappGroup::query()
            ->where('whatsapp_account_id', $run->whatsapp_account_id)
            ->whereIn('group_jid', $jids)
            ->get()
            ->keyBy('group_jid');

        $nowUtc = CarbonImmutable::now('UTC');
        $rows = [];

        foreach ($jids as $jid) {
            $group = $groupsByJid->get($jid);
            $status = GroupForwardDelivery::STATUS_PENDING;
            $reason = null;

            if ($group === null || ! $group->is_member) {
                $status = GroupForwardDelivery::STATUS_SKIPPED;
                $reason = 'left_group';
            } elseif ($group->is_announce) {
                $status = GroupForwardDelivery::STATUS_SKIPPED;
                $reason = 'group_admin_only';
            }

            $rows[] = [
                'group_forward_run_id' => $run->id,
                'whatsapp_account_id' => $run->whatsapp_account_id,
                'group_jid' => $jid,
                'group_subject_snapshot' => $group?->subject ?? $jid,
                'status' => $status,
                'attempt_count' => 0,
                'skip_or_fail_reason' => $reason,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            GroupForwardDelivery::insert($chunk);
        }

        $run->update(['total_groups' => count($rows)]);

        return count($rows);
    }

    public function pauseJob(User $actor, GroupForwardJob $job, ?string $ipAddress = null): GroupForwardJob
    {
        return DB::transaction(function () use ($actor, $job, $ipAddress): GroupForwardJob {
            $locked = GroupForwardJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== GroupForwardJob::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['job' => 'Hanya tugas forward berstatus aktif yang dapat dijeda.']);
            }
            $nowUtc = CarbonImmutable::now('UTC');

            $locked->update(['status' => GroupForwardJob::STATUS_PAUSED]);

            $activeRuns = $locked->runs()
                ->whereIn('status', [GroupForwardRun::STATUS_SCHEDULED, GroupForwardRun::STATUS_QUEUED, GroupForwardRun::STATUS_RUNNING])
                ->lockForUpdate()
                ->get();

            foreach ($activeRuns as $run) {
                $run->update([
                    'status' => GroupForwardRun::STATUS_PAUSED,
                    'paused_reason' => 'manual_job_pause',
                    'next_dispatch_at' => null,
                ]);
                $run->deliveries()
                    ->where('status', GroupForwardDelivery::STATUS_PENDING)
                    ->update(['status' => GroupForwardDelivery::STATUS_PAUSED, 'updated_at' => $nowUtc]);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.job_paused',
                'subject_type' => GroupForwardJob::class,
                'subject_id' => $locked->id,
                'metadata' => ['paused_runs' => $activeRuns->count()],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh(['runs']);
        });
    }

    public function resumeJob(User $actor, GroupForwardJob $job, ?string $ipAddress = null): GroupForwardJob
    {
        return DB::transaction(function () use ($actor, $job, $ipAddress): GroupForwardJob {
            $locked = GroupForwardJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== GroupForwardJob::STATUS_PAUSED) {
                throw ValidationException::withMessages(['job' => 'Hanya tugas forward yang dijeda yang dapat dilanjutkan.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['job' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $missedCutoff = $nowUtc->subMinutes(self::MISSED_GRACE_MINUTES);

            $pausedRuns = $locked->runs()
                ->where('status', GroupForwardRun::STATUS_PAUSED)
                ->lockForUpdate()
                ->get();

            $resumedCount = 0;
            $skippedMissed = 0;

            foreach ($pausedRuns as $run) {
                if ($run->expires_at->lessThanOrEqualTo($nowUtc)) {
                    $this->expireLockedRun($run, $nowUtc);
                    continue;
                }

                // Prevent catch-up spam bursts: skip scheduled runs missed by > 15 minutes
                if ($run->scheduled_at !== null && $run->scheduled_at->lessThan($missedCutoff)) {
                    $run->update([
                        'status' => GroupForwardRun::STATUS_CANCELLED,
                        'paused_reason' => 'missed_while_paused',
                        'finished_at' => $nowUtc,
                    ]);
                    $run->deliveries()
                        ->whereIn('status', [GroupForwardDelivery::STATUS_PENDING, GroupForwardDelivery::STATUS_PAUSED])
                        ->update([
                            'status' => GroupForwardDelivery::STATUS_SKIPPED,
                            'skip_or_fail_reason' => 'missed_while_paused',
                            'updated_at' => $nowUtc,
                        ]);
                    $skippedMissed++;
                    continue;
                }

                $isFuture = $run->scheduled_at !== null && $run->scheduled_at->greaterThan($nowUtc);
                $run->deliveries()
                    ->where('status', GroupForwardDelivery::STATUS_PAUSED)
                    ->update(['status' => GroupForwardDelivery::STATUS_PENDING, 'updated_at' => $nowUtc]);

                $run->update([
                    'status' => $isFuture ? GroupForwardRun::STATUS_SCHEDULED : GroupForwardRun::STATUS_QUEUED,
                    'paused_reason' => null,
                    'pacing_status_note' => null,
                    'next_dispatch_at' => null,
                    'consecutive_failures' => 0,
                    'circuit_breaker_reset_at' => $nowUtc,
                ]);

                if (! $isFuture) {
                    $this->materializeDeliveriesForRun($run);
                }
                $resumedCount++;
            }

            $this->refreshParentJobStatus($locked->id);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.job_resumed',
                'subject_type' => GroupForwardJob::class,
                'subject_id' => $locked->id,
                'metadata' => ['resumed_runs' => $resumedCount, 'skipped_missed' => $skippedMissed],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh(['runs']);
        });
    }

    public function cancelJob(User $actor, GroupForwardJob $job, ?string $ipAddress = null): GroupForwardJob
    {
        return DB::transaction(function () use ($actor, $job, $ipAddress): GroupForwardJob {
            $locked = GroupForwardJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [GroupForwardJob::STATUS_ACTIVE, GroupForwardJob::STATUS_PAUSED], true)) {
                throw ValidationException::withMessages(['job' => 'Tugas forward sudah selesai atau dibatalkan.']);
            }
            $nowUtc = CarbonImmutable::now('UTC');

            $runs = $locked->runs()
                ->whereIn('status', [
                    GroupForwardRun::STATUS_SCHEDULED,
                    GroupForwardRun::STATUS_QUEUED,
                    GroupForwardRun::STATUS_RUNNING,
                    GroupForwardRun::STATUS_PAUSED,
                ])
                ->lockForUpdate()
                ->get();

            foreach ($runs as $run) {
                $run->update([
                    'status' => GroupForwardRun::STATUS_CANCELLED,
                    'next_dispatch_at' => null,
                    'finished_at' => $nowUtc,
                ]);
                $run->deliveries()
                    ->whereIn('status', [GroupForwardDelivery::STATUS_PENDING, GroupForwardDelivery::STATUS_PAUSED])
                    ->update([
                        'status' => GroupForwardDelivery::STATUS_SKIPPED,
                        'skip_or_fail_reason' => 'job_cancelled',
                        'updated_at' => $nowUtc,
                    ]);
            }

            $locked->update(['status' => GroupForwardJob::STATUS_CANCELLED]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.job_cancelled',
                'subject_type' => GroupForwardJob::class,
                'subject_id' => $locked->id,
                'metadata' => ['cancelled_runs' => $runs->count()],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh(['runs']);
        });
    }

    public function pauseRun(User $actor, GroupForwardRun $run, string $reason = 'manual_pause', ?string $ipAddress = null): GroupForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $reason, $ipAddress): GroupForwardRun {
            $locked = GroupForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [GroupForwardRun::STATUS_SCHEDULED, GroupForwardRun::STATUS_QUEUED, GroupForwardRun::STATUS_RUNNING], true)) {
                throw ValidationException::withMessages(['run' => 'Jadwal ini tidak dapat dijeda pada status saat ini.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->update([
                'status' => GroupForwardRun::STATUS_PAUSED,
                'paused_reason' => $reason,
                'next_dispatch_at' => null,
            ]);
            $locked->deliveries()
                ->where('status', GroupForwardDelivery::STATUS_PENDING)
                ->update(['status' => GroupForwardDelivery::STATUS_PAUSED, 'updated_at' => $nowUtc]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.run_paused',
                'subject_type' => GroupForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => ['reason' => $reason],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function resumeRun(User $actor, GroupForwardRun $run, ?string $ipAddress = null): GroupForwardRun
    {
        $wasExpired = false;

        $result = DB::transaction(function () use ($actor, $run, $ipAddress, &$wasExpired): GroupForwardRun {
            $locked = GroupForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $nowUtc = CarbonImmutable::now('UTC');

            if ($locked->status !== GroupForwardRun::STATUS_PAUSED) {
                throw ValidationException::withMessages(['run' => 'Hanya jadwal yang dijeda yang dapat dilanjutkan.']);
            }
            if ($locked->expires_at->lessThanOrEqualTo($nowUtc)) {
                $this->expireLockedRun($locked, $nowUtc);
                $wasExpired = true;

                return $locked->fresh();
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['run' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $isFuture = $locked->scheduled_at !== null && $locked->scheduled_at->greaterThan($nowUtc);
            $locked->deliveries()
                ->where('status', GroupForwardDelivery::STATUS_PAUSED)
                ->update(['status' => GroupForwardDelivery::STATUS_PENDING, 'updated_at' => $nowUtc]);

            $locked->update([
                'status' => $isFuture ? GroupForwardRun::STATUS_SCHEDULED : GroupForwardRun::STATUS_QUEUED,
                'paused_reason' => null,
                'pacing_status_note' => null,
                'next_dispatch_at' => null,
                'consecutive_failures' => 0,
                'circuit_breaker_reset_at' => $nowUtc,
            ]);

            if (! $isFuture) {
                $this->materializeDeliveriesForRun($locked);
            }

            $locked->job()->where('status', GroupForwardJob::STATUS_PAUSED)->update(['status' => GroupForwardJob::STATUS_ACTIVE]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.run_resumed',
                'subject_type' => GroupForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });

        if ($wasExpired) {
            throw ValidationException::withMessages(['run' => 'Jadwal telah melewati batas kedaluwarsa.']);
        }

        return $result;
    }

    public function cancelRun(User $actor, GroupForwardRun $run, ?string $ipAddress = null): GroupForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $ipAddress): GroupForwardRun {
            $locked = GroupForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $nowUtc = CarbonImmutable::now('UTC');

            if (! in_array($locked->status, [
                GroupForwardRun::STATUS_SCHEDULED,
                GroupForwardRun::STATUS_QUEUED,
                GroupForwardRun::STATUS_RUNNING,
                GroupForwardRun::STATUS_PAUSED,
            ], true)) {
                throw ValidationException::withMessages(['run' => 'Jadwal sudah selesai atau dibatalkan.']);
            }

            $locked->update([
                'status' => GroupForwardRun::STATUS_CANCELLED,
                'next_dispatch_at' => null,
                'finished_at' => $nowUtc,
            ]);
            $locked->deliveries()
                ->whereIn('status', [GroupForwardDelivery::STATUS_PENDING, GroupForwardDelivery::STATUS_PAUSED])
                ->update([
                    'status' => GroupForwardDelivery::STATUS_SKIPPED,
                    'skip_or_fail_reason' => 'run_cancelled',
                    'updated_at' => $nowUtc,
                ]);

            $this->refreshParentJobStatus($locked->group_forward_job_id);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.run_cancelled',
                'subject_type' => GroupForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function retryFailedDeliveries(User $actor, GroupForwardRun $run, ?string $ipAddress = null): GroupForwardRun
    {
        return DB::transaction(function () use ($actor, $run, $ipAddress): GroupForwardRun {
            $locked = GroupForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== GroupForwardRun::STATUS_COMPLETED_WITH_ERRORS) {
                throw ValidationException::withMessages(['run' => 'Hanya jadwal berstatus selesai dengan error yang dapat diulang.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['run' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $requeued = $locked->deliveries()
                ->where('status', GroupForwardDelivery::STATUS_FAILED)
                ->update([
                    'status' => GroupForwardDelivery::STATUS_PENDING,
                    'skip_or_fail_reason' => null,
                    'last_error' => null,
                    'claimed_at' => null,
                    'updated_at' => $nowUtc,
                ]);

            if ($requeued === 0) {
                throw ValidationException::withMessages(['run' => 'Tidak ada grup berstatus gagal (failed) untuk diulang. Item needs_review harus ditinjau manual.']);
            }

            $locked->update([
                'status' => GroupForwardRun::STATUS_QUEUED,
                'expires_at' => $nowUtc->addHours(24),
                'finished_at' => null,
                'next_dispatch_at' => null,
                'pacing_status_note' => null,
                'consecutive_failures' => 0,
                'circuit_breaker_reset_at' => $nowUtc,
            ]);
            $locked->job()->update(['status' => GroupForwardJob::STATUS_ACTIVE]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.run_retried_failed',
                'subject_type' => GroupForwardRun::class,
                'subject_id' => $locked->id,
                'metadata' => ['requeued' => $requeued],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function resolveNeedsReviewDelivery(
        User $actor,
        GroupForwardDelivery $delivery,
        string $decision,
        string $note,
        ?string $ipAddress = null,
    ): GroupForwardDelivery {
        $trimmedNote = trim($note);
        if ($trimmedNote === '') {
            throw ValidationException::withMessages(['note' => 'Catatan audit wajib diisi saat menyelesaikan status Perlu Tinjauan.']);
        }
        if (! in_array($decision, ['mark_sent', 'mark_failed'], true)) {
            throw ValidationException::withMessages(['decision' => 'Keputusan resolusi tidak valid.']);
        }

        return DB::transaction(function () use ($actor, $delivery, $decision, $trimmedNote, $ipAddress): GroupForwardDelivery {
            $locked = GroupForwardDelivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== GroupForwardDelivery::STATUS_NEEDS_REVIEW) {
                throw ValidationException::withMessages(['delivery' => 'Item ini tidak berstatus Perlu Tinjauan.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            if ($decision === 'mark_sent') {
                $locked->update([
                    'status' => GroupForwardDelivery::STATUS_CONFIRMED,
                    'confirmed_at' => $nowUtc,
                    'skip_or_fail_reason' => 'manual_marked_sent',
                    'last_error' => null,
                ]);
            } else {
                $locked->update([
                    'status' => GroupForwardDelivery::STATUS_FAILED,
                    'skip_or_fail_reason' => 'manual_marked_failed',
                ]);
            }

            $run = GroupForwardRun::query()->whereKey($locked->group_forward_run_id)->lockForUpdate()->first();
            if ($run !== null) {
                $this->recalculateRunAndJobStatus($run);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_forward.delivery_resolved',
                'subject_type' => GroupForwardDelivery::class,
                'subject_id' => $locked->id,
                'metadata' => ['decision' => $decision, 'note' => mb_substr($trimmedNote, 0, 250)],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function expireLockedRun(GroupForwardRun $locked, CarbonImmutable $nowUtc): void
    {
        $locked->update([
            'status' => GroupForwardRun::STATUS_EXPIRED,
            'next_dispatch_at' => null,
            'finished_at' => $nowUtc,
        ]);
        $locked->deliveries()
            ->whereIn('status', [GroupForwardDelivery::STATUS_PENDING, GroupForwardDelivery::STATUS_PAUSED])
            ->update([
                'status' => GroupForwardDelivery::STATUS_SKIPPED,
                'skip_or_fail_reason' => 'run_expired',
                'updated_at' => $nowUtc,
            ]);

        $this->refreshParentJobStatus($locked->group_forward_job_id);
    }

    public function recalculateRunAndJobStatus(GroupForwardRun $run): GroupForwardRun
    {
        $updated = DB::transaction(function () use ($run): GroupForwardRun {
            $locked = GroupForwardRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [
                GroupForwardRun::STATUS_RUNNING,
                GroupForwardRun::STATUS_COMPLETED,
                GroupForwardRun::STATUS_COMPLETED_WITH_ERRORS,
            ], true)) {
                return $locked;
            }

            $stillOpen = $locked->deliveries()
                ->whereIn('status', [
                    GroupForwardDelivery::STATUS_PENDING,
                    GroupForwardDelivery::STATUS_PROCESSING,
                    GroupForwardDelivery::STATUS_PAUSED,
                ])
                ->exists();

            if ($stillOpen) {
                return $locked;
            }

            $hasProblems = $locked->deliveries()
                ->whereIn('status', [GroupForwardDelivery::STATUS_FAILED, GroupForwardDelivery::STATUS_NEEDS_REVIEW])
                ->exists();

            $locked->update([
                'status' => $hasProblems ? GroupForwardRun::STATUS_COMPLETED_WITH_ERRORS : GroupForwardRun::STATUS_COMPLETED,
                'next_dispatch_at' => null,
                'pacing_status_note' => null,
                'finished_at' => $locked->finished_at ?? now('UTC'),
            ]);

            $this->refreshParentJobStatus($locked->group_forward_job_id);

            return $locked->fresh();
        });

        return $updated;
    }

    public function refreshParentJobStatus(int $jobId): void
    {
        $job = GroupForwardJob::query()->find($jobId);
        if ($job === null || $job->status === GroupForwardJob::STATUS_CANCELLED) {
            return;
        }

        $hasActiveRuns = $job->runs()
            ->whereIn('status', [
                GroupForwardRun::STATUS_SCHEDULED,
                GroupForwardRun::STATUS_QUEUED,
                GroupForwardRun::STATUS_RUNNING,
                GroupForwardRun::STATUS_PAUSED,
            ])
            ->exists();

        if (! $hasActiveRuns) {
            $job->update(['status' => GroupForwardJob::STATUS_COMPLETED]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: list<?CarbonImmutable>, 1: ?array<string, mixed>}
     */
    private function resolveRunSchedule(string $mode, array $input, string $tz, CarbonImmutable $nowUtc): array
    {
        if ($mode === GroupForwardJob::MODE_NOW) {
            return [[null], null];
        }

        if ($mode === GroupForwardJob::MODE_MULTI_ONCE) {
            $rawSlots = is_array($input['scheduled_slots_wib'] ?? null) ? $input['scheduled_slots_wib'] : [];
            $uniqueUtc = [];

            foreach ($rawSlots as $slot) {
                $str = trim((string) $slot);
                if ($str === '') {
                    continue;
                }
                try {
                    $parsed = CarbonImmutable::parse($str, $tz)->setTimezone('UTC');
                } catch (\Throwable) {
                    throw ValidationException::withMessages(['scheduled_slots_wib' => "Format tanggal & jam tidak valid: {$str}."]);
                }

                if (! $parsed->greaterThan($nowUtc)) {
                    throw ValidationException::withMessages(['scheduled_slots_wib' => 'Semua jadwal kirim (WIB) harus berada di masa depan.']);
                }

                $uniqueUtc[$parsed->toIso8601String()] = $parsed;
            }

            if ($uniqueUtc === []) {
                throw ValidationException::withMessages(['scheduled_slots_wib' => 'Tambahkan minimal 1 tanggal & jam jadwal (WIB).']);
            }
            if (count($uniqueUtc) > self::MAX_MULTI_ONCE_SLOTS) {
                throw ValidationException::withMessages(['scheduled_slots_wib' => 'Maksimal '.self::MAX_MULTI_ONCE_SLOTS.' slot jadwal per tugas forward.']);
            }

            ksort($uniqueUtc);

            return [array_values($uniqueUtc), null];
        }

        if ($mode === GroupForwardJob::MODE_RECURRING) {
            $days = array_values(array_unique(array_filter(
                array_map('intval', (array) ($input['days_of_week'] ?? [])),
                static fn (int $d): bool => $d >= 0 && $d <= 6,
            )));
            sort($days);

            $times = array_values(array_unique(array_filter(
                array_map(static fn ($t): string => trim((string) $t), (array) ($input['times_wib'] ?? [])),
                static fn (string $t): bool => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $t) === 1,
            )));
            sort($times);

            if ($days === []) {
                throw ValidationException::withMessages(['days_of_week' => 'Pilih minimal 1 hari untuk jadwal berulang.']);
            }
            if ($times === [] || count($times) > self::MAX_RECURRING_TIMES_PER_DAY) {
                throw ValidationException::withMessages(['times_wib' => 'Isi antara 1 hingga '.self::MAX_RECURRING_TIMES_PER_DAY.' jam kirim (WIB) per hari untuk jadwal berulang.']);
            }

            $startDateStr = trim((string) ($input['start_date'] ?? ''));
            $endDateStr = trim((string) ($input['end_date'] ?? ''));

            try {
                $startDate = CarbonImmutable::createFromFormat('!Y-m-d', $startDateStr, $tz);
                $endDate = CarbonImmutable::createFromFormat('!Y-m-d', $endDateStr, $tz);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['end_date' => 'Tanggal mulai dan tanggal berakhir wajib berformat YYYY-MM-DD.']);
            }

            if ($startDate === false || $endDate === false || $startDate->format('Y-m-d') !== $startDateStr || $endDate->format('Y-m-d') !== $endDateStr) {
                throw ValidationException::withMessages(['end_date' => 'Tanggal mulai atau tanggal berakhir tidak valid (periksa kalender YYYY-MM-DD).']);
            }

            if ($endDate->lessThan($startDate)) {
                throw ValidationException::withMessages(['end_date' => 'Tanggal berakhir harus sama dengan atau setelah tanggal mulai.']);
            }
            if ($startDate->diffInDays($endDate) > self::MAX_RECURRING_DAYS_SPAN) {
                throw ValidationException::withMessages(['end_date' => 'Rentang jadwal berulang maksimal '.self::MAX_RECURRING_DAYS_SPAN.' hari.']);
            }

            $slots = [];
            $cursor = $startDate;
            while ($cursor->lessThanOrEqualTo($endDate)) {
                if (in_array((int) $cursor->dayOfWeek, $days, true)) {
                    foreach ($times as $hm) {
                        [$h, $m] = explode(':', $hm);
                        $slotUtc = $cursor->setTime((int) $h, (int) $m, 0)->setTimezone('UTC');
                        if ($slotUtc->greaterThan($nowUtc)) {
                            $slots[] = $slotUtc;
                        }
                    }
                }
                $cursor = $cursor->addDay();
            }

            if ($slots === []) {
                throw ValidationException::withMessages(['end_date' => 'Tidak ada jadwal masa depan yang dihasilkan dari rentang tanggal dan hari tersebut.']);
            }
            if (count($slots) > self::MAX_RECURRING_RUNS) {
                throw ValidationException::withMessages(['end_date' => 'Total jadwal berulang melebihi batas aman ('.self::MAX_RECURRING_RUNS.' eksekusi). Kurangi rentang tanggal atau jumlah jam per hari.']);
            }

            return [$slots, [
                'days_of_week' => $days,
                'times_wib' => $times,
                'start_date' => $startDateStr,
                'end_date' => $endDateStr,
            ]];
        }

        throw ValidationException::withMessages(['schedule_mode' => 'Mode penjadwalan tidak valid.']);
    }
}

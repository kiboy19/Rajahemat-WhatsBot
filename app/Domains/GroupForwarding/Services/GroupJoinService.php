<?php

namespace App\Domains\GroupForwarding\Services;

use App\Models\AuditLog;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupJoinService
{
    public const MAX_LINKS_PER_BATCH = 50;
    public const MIN_DELAY_SEC = 20;
    public const CIRCUIT_BREAKER_THRESHOLD = 3;

    /**
     * Extract unique WhatsApp group invite codes from raw multi-line text or pasted chat copy.
     *
     * @return list<array{code: string, url: string}>
     */
    public function extractInviteLinks(string $rawText): array
    {
        $codes = [];

        if (preg_match_all('/(?:https?:\/\/)?(?:www\.)?chat\.whatsapp\.com\/(?:invite\/)?([A-Za-z0-9]{15,32})/i', $rawText, $matches) > 0) {
            foreach ($matches[1] as $code) {
                $codes[$code] = "https://chat.whatsapp.com/{$code}";
            }
        }

        // Also support bare 20-26 character invite codes on standalone lines
        foreach (preg_split('/\r?\n/', $rawText) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && preg_match('/^[A-Za-z0-9]{20,26}$/', $trimmed) === 1) {
                $codes[$trimmed] = "https://chat.whatsapp.com/{$trimmed}";
            }
        }

        $result = [];
        foreach ($codes as $code => $url) {
            $result[] = ['code' => (string) $code, 'url' => $url];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function parseTags(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/[,|]+/', $raw) ?: [];
        $tags = [];
        foreach ($parts as $part) {
            $clean = mb_substr(strtolower(trim($part)), 0, 40);
            if ($clean !== '') {
                $tags[$clean] = $clean;
            }
            if (count($tags) >= 10) {
                break;
            }
        }

        return array_values($tags);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createBatch(
        User $actor,
        WhatsappAccount $account,
        array $input,
        ?string $ipAddress = null,
    ): GroupJoinBatch {
        if (! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'whatsapp_account_id' => 'Nomor WhatsApp harus berstatus Working dan terverifikasi sebelum melakukan Auto Join Grup.',
            ]);
        }

        $links = $this->extractInviteLinks((string) ($input['links_text'] ?? ''));
        if ($links === []) {
            throw ValidationException::withMessages([
                'links_text' => 'Tidak ditemukan link grup WhatsApp valid (format https://chat.whatsapp.com/...).',
            ]);
        }

        if (count($links) > self::MAX_LINKS_PER_BATCH) {
            throw ValidationException::withMessages([
                'links_text' => 'Maksimal '.self::MAX_LINKS_PER_BATCH.' link grup unik per tugas agar akun tetap aman (ditemukan '.count($links).' link).',
            ]);
        }

        $delayMin = max(self::MIN_DELAY_SEC, min(300, (int) ($input['delay_min_sec'] ?? 45)));
        $delayMax = max($delayMin, min(600, (int) ($input['delay_max_sec'] ?? 90)));
        $batchSize = max(2, min(15, (int) ($input['batch_size'] ?? 5)));
        $cooldownMin = max(180, min(3600, (int) ($input['batch_cooldown_min_sec'] ?? 600)));
        $cooldownMax = max($cooldownMin, min(7200, (int) ($input['batch_cooldown_max_sec'] ?? 900)));
        $autoTags = $this->parseTags(isset($input['auto_tags']) ? (string) $input['auto_tags'] : null);
        $nowUtc = CarbonImmutable::now('UTC');

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            $name = 'Auto Join '.count($links).' Grup ('.$nowUtc->setTimezone('Asia/Jakarta')->format('d/m H:i').' WIB)';
        }

        return DB::transaction(function () use (
            $actor,
            $account,
            $name,
            $autoTags,
            $delayMin,
            $delayMax,
            $batchSize,
            $cooldownMin,
            $cooldownMax,
            $links,
            $nowUtc,
            $ipAddress,
        ): GroupJoinBatch {
            $batch = GroupJoinBatch::create([
                'whatsapp_account_id' => $account->id,
                'name' => mb_substr($name, 0, 160),
                'status' => GroupJoinBatch::STATUS_QUEUED,
                'auto_tags' => $autoTags,
                'delay_min_sec' => $delayMin,
                'delay_max_sec' => $delayMax,
                'batch_size' => $batchSize,
                'batch_cooldown_min_sec' => $cooldownMin,
                'batch_cooldown_max_sec' => $cooldownMax,
                'total_links' => count($links),
                'created_by_user_id' => $actor->id,
            ]);

            $rows = [];
            foreach ($links as $entry) {
                $rows[] = [
                    'group_join_batch_id' => $batch->id,
                    'whatsapp_account_id' => $account->id,
                    'invite_code' => $entry['code'],
                    'invite_url' => $entry['url'],
                    'status' => GroupJoinItem::STATUS_PENDING,
                    'attempt_count' => 0,
                    'created_at' => $nowUtc,
                    'updated_at' => $nowUtc,
                ];
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                GroupJoinItem::insert($chunk);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'group_join.batch_created',
                'subject_type' => GroupJoinBatch::class,
                'subject_id' => $batch->id,
                'metadata' => [
                    'total_links' => count($links),
                    'delay_range' => "{$delayMin}-{$delayMax}s",
                    'batch_size' => $batchSize,
                    'auto_tags' => $autoTags,
                ],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $batch->fresh(['items']);
        });
    }

    public function pauseBatch(User $actor, GroupJoinBatch $batch, ?string $ipAddress = null): GroupJoinBatch
    {
        return DB::transaction(function () use ($actor, $batch, $ipAddress): GroupJoinBatch {
            $locked = GroupJoinBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [GroupJoinBatch::STATUS_QUEUED, GroupJoinBatch::STATUS_RUNNING], true)) {
                throw ValidationException::withMessages(['batch' => 'Hanya tugas join yang sedang antre atau berjalan yang dapat dijeda.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->update([
                'status' => GroupJoinBatch::STATUS_PAUSED,
                'paused_reason' => 'manual_pause',
                'next_dispatch_at' => null,
            ]);

            $locked->items()
                ->where('status', GroupJoinItem::STATUS_PENDING)
                ->update(['status' => GroupJoinItem::STATUS_PAUSED, 'updated_at' => $nowUtc]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_join.batch_paused',
                'subject_type' => GroupJoinBatch::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function resumeBatch(User $actor, GroupJoinBatch $batch, ?string $ipAddress = null): GroupJoinBatch
    {
        return DB::transaction(function () use ($actor, $batch, $ipAddress): GroupJoinBatch {
            $locked = GroupJoinBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== GroupJoinBatch::STATUS_PAUSED) {
                throw ValidationException::withMessages(['batch' => 'Hanya tugas join yang dijeda yang dapat dilanjutkan.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['batch' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->items()
                ->where('status', GroupJoinItem::STATUS_PAUSED)
                ->update(['status' => GroupJoinItem::STATUS_PENDING, 'updated_at' => $nowUtc]);

            $hasPending = $locked->items()->where('status', GroupJoinItem::STATUS_PENDING)->exists();
            if (! $hasPending) {
                $this->recalculateBatchStatus($locked);

                return $locked->fresh();
            }

            $locked->update([
                'status' => GroupJoinBatch::STATUS_QUEUED,
                'paused_reason' => null,
                'status_note' => null,
                'next_dispatch_at' => null,
                'consecutive_failures' => 0,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_join.batch_resumed',
                'subject_type' => GroupJoinBatch::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function cancelBatch(User $actor, GroupJoinBatch $batch, ?string $ipAddress = null): GroupJoinBatch
    {
        return DB::transaction(function () use ($actor, $batch, $ipAddress): GroupJoinBatch {
            $locked = GroupJoinBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [
                GroupJoinBatch::STATUS_QUEUED,
                GroupJoinBatch::STATUS_RUNNING,
                GroupJoinBatch::STATUS_PAUSED,
            ], true)) {
                throw ValidationException::withMessages(['batch' => 'Tugas join sudah selesai atau dibatalkan.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->update([
                'status' => GroupJoinBatch::STATUS_CANCELLED,
                'next_dispatch_at' => null,
                'finished_at' => $nowUtc,
            ]);

            $locked->items()
                ->whereIn('status', [GroupJoinItem::STATUS_PENDING, GroupJoinItem::STATUS_PAUSED])
                ->update(['status' => GroupJoinItem::STATUS_CANCELLED, 'updated_at' => $nowUtc]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_join.batch_cancelled',
                'subject_type' => GroupJoinBatch::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function retryFailedItems(User $actor, GroupJoinBatch $batch, ?string $ipAddress = null): GroupJoinBatch
    {
        return DB::transaction(function () use ($actor, $batch, $ipAddress): GroupJoinBatch {
            $locked = GroupJoinBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [
                GroupJoinBatch::STATUS_COMPLETED_WITH_ERRORS,
                GroupJoinBatch::STATUS_PAUSED,
            ], true)) {
                throw ValidationException::withMessages(['batch' => 'Hanya tugas yang selesai dengan error atau dijeda yang dapat mengulang link gagal.']);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                throw ValidationException::withMessages(['batch' => 'Nomor WhatsApp belum berstatus Working & terverifikasi.']);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $requeued = $locked->items()
                ->where('status', GroupJoinItem::STATUS_FAILED)
                ->update([
                    'status' => GroupJoinItem::STATUS_PENDING,
                    'error_message' => null,
                    'claimed_at' => null,
                    'updated_at' => $nowUtc,
                ]);

            if ($requeued === 0) {
                throw ValidationException::withMessages(['batch' => 'Tidak ada link berstatus gagal (failed) untuk diulang.']);
            }

            $locked->items()
                ->where('status', GroupJoinItem::STATUS_PAUSED)
                ->update(['status' => GroupJoinItem::STATUS_PENDING, 'updated_at' => $nowUtc]);

            $locked->update([
                'status' => GroupJoinBatch::STATUS_QUEUED,
                'paused_reason' => null,
                'status_note' => null,
                'next_dispatch_at' => null,
                'finished_at' => null,
                'consecutive_failures' => 0,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'group_join.batch_retried_failed',
                'subject_type' => GroupJoinBatch::class,
                'subject_id' => $locked->id,
                'metadata' => ['requeued' => $requeued],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function recalculateBatchStatus(GroupJoinBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $locked = GroupJoinBatch::query()->whereKey($batch->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            if (in_array($locked->status, [
                GroupJoinBatch::STATUS_PAUSED,
                GroupJoinBatch::STATUS_CANCELLED,
            ], true)) {
                return;
            }

            $hasRemaining = $locked->items()
                ->whereIn('status', [GroupJoinItem::STATUS_PENDING, GroupJoinItem::STATUS_PROCESSING])
                ->exists();

            if ($hasRemaining) {
                return;
            }

            $hasErrors = $locked->items()
                ->whereIn('status', [GroupJoinItem::STATUS_FAILED, GroupJoinItem::STATUS_INVALID_OR_EXPIRED])
                ->exists();

            $locked->update([
                'status' => $hasErrors ? GroupJoinBatch::STATUS_COMPLETED_WITH_ERRORS : GroupJoinBatch::STATUS_COMPLETED,
                'next_dispatch_at' => null,
                'status_note' => null,
                'finished_at' => $locked->finished_at ?? CarbonImmutable::now('UTC'),
            ]);
        });
    }
}

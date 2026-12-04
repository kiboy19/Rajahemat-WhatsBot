<?php

namespace App\Domains\Automation\Services;

use App\Models\AccountConfigSnapshot;
use App\Models\AuditLog;
use App\Models\KeywordRule;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountConfigPublisher
{
    public function __construct(
        private readonly AccountConfigValidator $validator,
    ) {}

    public function publish(User $actor, WhatsappAccount $account, ?string $ipAddress = null): AccountConfigSnapshot
    {
        $errors = $this->validator->validate($account);
        if ($errors !== []) {
            throw ValidationException::withMessages(['publish' => $errors]);
        }

        $payload = $this->buildDraftPayload($account);

        $snapshot = DB::transaction(function () use ($actor, $account, $payload, $ipAddress): AccountConfigSnapshot {
            $lockedAccount = WhatsappAccount::query()
                ->whereKey($account->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Row lock on $lockedAccount above serializes concurrent publishes per account;
            // PostgreSQL forbids FOR UPDATE combined with aggregate functions like MAX().
            $nextVersion = ((int) AccountConfigSnapshot::query()
                ->where('whatsapp_account_id', $lockedAccount->id)
                ->max('version')) + 1;

            $created = AccountConfigSnapshot::create([
                'whatsapp_account_id' => $lockedAccount->id,
                'version' => $nextVersion,
                'payload_json' => $payload,
                'published_by_user_id' => $actor->id,
                'published_at' => now('UTC'),
            ]);

            $lockedAccount->update([
                'active_config_snapshot_id' => $created->id,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $lockedAccount->id,
                'action' => 'config.published',
                'subject_type' => AccountConfigSnapshot::class,
                'subject_id' => $created->id,
                'metadata' => ['version' => $nextVersion],
                'ip_address' => $ipAddress,
                'created_at' => now('UTC'),
            ]);

            return $created;
        });

        Cache::put($this->cacheKey($snapshot->id), $snapshot->payload_json, now()->addHours(12));

        return $snapshot;
    }

    public function getActiveSnapshotPayload(WhatsappAccount $account): ?array
    {
        if ($account->active_config_snapshot_id === null) {
            return null;
        }

        $snapshotId = $account->active_config_snapshot_id;

        return Cache::remember($this->cacheKey($snapshotId), now()->addHours(12), function () use ($snapshotId): ?array {
            $snapshot = AccountConfigSnapshot::query()->find($snapshotId);

            return $snapshot?->payload_json;
        });
    }

    public function hasUnpublishedChanges(WhatsappAccount $account): bool
    {
        $published = $this->getActiveSnapshotPayload($account);
        if ($published === null) {
            return true;
        }

        $draft = $this->canonicalizeForHash($this->buildDraftPayload($account));
        $normalizedPublished = $this->canonicalizeForHash($published);

        return hash('sha256', json_encode($draft, JSON_THROW_ON_ERROR))
            !== hash('sha256', json_encode($normalizedPublished, JSON_THROW_ON_ERROR));
    }

    private function canonicalizeForHash(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalizeForHash($item), $value);
        }

        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = $this->canonicalizeForHash($v);
        }

        return $value;
    }

    public function buildDraftPayload(WhatsappAccount $account): array
    {
        $businessHours = $account->businessHours()
            ->where('is_active', true)
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->map(fn ($b): array => [
                'day_of_week' => $b->day_of_week,
                'start_time' => $b->start_time,
                'end_time' => $b->end_time,
            ])
            ->values()
            ->all();

        $holidays = $account->holidays()
            ->where('is_active', true)
            ->orderBy('holiday_date')
            ->orderBy('id')
            ->get()
            ->map(fn ($h): array => [
                'holiday_date' => $h->holiday_date->format('Y-m-d'),
                'name' => $h->name,
                'custom_message' => $h->custom_message,
                'reopen_date' => $h->reopen_date?->format('Y-m-d'),
                'reopen_note' => $h->reopen_note,
            ])
            ->values()
            ->all();

        $menuNodes = $account->menuNodes()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn ($m): array => [
                'id' => $m->id,
                'parent_id' => $m->parent_id,
                'option_key' => $m->option_key,
                'title' => $m->title,
                'body_template' => $m->body_template,
                'action_type' => $m->action_type,
                'target_catalog_item_id' => $m->target_catalog_item_id,
                'target_category' => $m->target_category,
                'sort_order' => $m->sort_order,
                'is_root' => $m->is_root,
            ])
            ->values()
            ->all();

        $keywordRules = $account->keywordRules()
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(fn ($k): array => [
                'id' => $k->id,
                'normalized_keyword' => KeywordRule::normalize($k->normalized_keyword),
                'match_type' => $k->match_type,
                'priority' => $k->priority,
                'action_type' => $k->action_type,
                'response_text' => $k->response_text,
                'target_menu_node_id' => $k->target_menu_node_id,
                'target_catalog_item_id' => $k->target_catalog_item_id,
                'target_category' => $k->target_category,
            ])
            ->values()
            ->all();

        return [
            'timezone' => $account->timezone ?: 'Asia/Jakarta',
            'templates' => [
                'closed_message' => $account->closed_message_template
                    ?: 'Halo, saat ini kami sedang di luar jam operasional. Pesan Anda tetap kami terima dan akan dibalas saat jam kerja.',
                'fallback_message' => $account->fallback_message_template
                    ?: 'Maaf, pesan Anda belum kami kenali. Ketik MENU untuk melihat pilihan layanan atau ADMIN untuk terhubung dengan tim kami.',
                'admin_handoff_message' => $account->admin_handoff_message
                    ?: 'Baik, percakapan Anda sedang diteruskan ke Admin kami. Mohon tunggu sebentar.',
            ],
            'business_hours' => $businessHours,
            'holidays' => $holidays,
            'menu_nodes' => $menuNodes,
            'keyword_rules' => $keywordRules,
        ];
    }

    private function cacheKey(int $snapshotId): string
    {
        return "account_config_snapshot:{$snapshotId}";
    }
}

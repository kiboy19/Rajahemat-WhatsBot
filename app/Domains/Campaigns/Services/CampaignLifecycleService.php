<?php

namespace App\Domains\Campaigns\Services;

use App\Domains\Media\Services\PrivateMediaService;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\MediaAsset;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CampaignLifecycleService
{
    public function __construct(
        private readonly PrivateMediaService $mediaService,
    ) {}

    public function computeContentFingerprint(string $contentType, ?string $body, ?MediaAsset $mediaAsset): string
    {
        $normalizedBody = trim((string) ($body ?? ''));
        $mediaHash = $mediaAsset?->sha256_hash ?? '';

        return hash('sha256', "{$contentType}|{$normalizedBody}|{$mediaHash}");
    }

    /**
     * @param  array{tags?: list<string>, contact_ids?: list<int>, all_opted_in?: bool, warm_days?: ?int, frequency_cap_days?: ?int}  $filter
     * @return Collection<int, Contact>
     */
    public function resolveEligibleAudience(WhatsappAccount $account, array $filter): Collection
    {
        $tags = array_values(array_unique(array_filter(
            array_map(static fn ($t): string => mb_strtolower(trim((string) $t)), $filter['tags'] ?? []),
            static fn (string $t): bool => $t !== '',
        )));

        $contactIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $filter['contact_ids'] ?? []),
            static fn (int $id): bool => $id > 0,
        )));

        $allOptedIn = (bool) ($filter['all_opted_in'] ?? ($tags === [] && $contactIds === []));
        $warmDays = isset($filter['warm_days']) && is_numeric($filter['warm_days']) && (int) $filter['warm_days'] > 0
            ? min(365, (int) $filter['warm_days'])
            : null;
        $frequencyCapDays = isset($filter['frequency_cap_days']) && is_numeric($filter['frequency_cap_days']) && (int) $filter['frequency_cap_days'] > 0
            ? min(365, (int) $filter['frequency_cap_days'])
            : null;

        $query = Contact::query()
            ->where('whatsapp_account_id', $account->id)
            ->whereNotNull('external_chat_id')
            ->where('external_chat_id', '!=', '')
            ->whereHas('consent', static function ($q) use ($account): void {
                $q->where('whatsapp_account_id', $account->id)
                    ->where('status', ContactConsent::STATUS_OPTED_IN);
            });

        if ($warmDays !== null) {
            $query->whereNotNull('last_inbound_at')
                ->where('last_inbound_at', '>=', CarbonImmutable::now('UTC')->subDays($warmDays));
        }

        if ($frequencyCapDays !== null) {
            $capCutoff = CarbonImmutable::now('UTC')->subDays($frequencyCapDays);
            $recentlySentContactIds = CampaignRecipient::query()
                ->whereNotNull('submitted_at')
                ->where('submitted_at', '>=', $capCutoff)
                ->whereIn('status', [CampaignRecipient::STATUS_SUBMITTED, CampaignRecipient::STATUS_CONFIRMED])
                ->whereHas('campaign', static fn ($q) => $q->where('whatsapp_account_id', $account->id))
                ->pluck('contact_id')
                ->unique()
                ->all();

            if ($recentlySentContactIds !== []) {
                $query->whereNotIn('id', $recentlySentContactIds);
            }
        }

        $optedInContacts = $query->orderBy('id')->get();

        if ($allOptedIn && $tags === [] && $contactIds === []) {
            return $optedInContacts->values();
        }

        $tagLookup = array_flip($tags);
        $idLookup = array_flip($contactIds);

        return $optedInContacts
            ->filter(static function (Contact $contact) use ($tagLookup, $idLookup): bool {
                if (isset($idLookup[$contact->id])) {
                    return true;
                }

                if ($tagLookup === []) {
                    return false;
                }

                foreach ($contact->tags ?? [] as $contactTag) {
                    if (isset($tagLookup[mb_strtolower(trim((string) $contactTag))])) {
                        return true;
                    }
                }

                return false;
            })
            ->unique('id')
            ->values();
    }

    /**
     * @param  array{name: string, content_type: string, body_snapshot?: ?string, audience_filter_snapshot?: array}  $input
     */
    public function createDraft(
        User $actor,
        WhatsappAccount $account,
        array $input,
        ?UploadedFile $image = null,
    ): Campaign {
        $contentType = (string) ($input['content_type'] ?? Campaign::CONTENT_TEXT);
        if (! in_array($contentType, Campaign::CONTENT_TYPES, true)) {
            throw ValidationException::withMessages(['content_type' => 'Tipe konten kampanye harus text atau image.']);
        }

        $body = isset($input['body_snapshot']) ? trim((string) $input['body_snapshot']) : '';
        if ($contentType === Campaign::CONTENT_TEXT && $body === '') {
            throw ValidationException::withMessages(['body_snapshot' => 'Isi pesan promo wajib diisi untuk kampanye teks.']);
        }

        $mediaAsset = null;
        if ($contentType === Campaign::CONTENT_IMAGE) {
            if ($image === null) {
                throw ValidationException::withMessages(['image' => 'Gambar promo wajib diunggah untuk kampanye gambar.']);
            }
            $mediaAsset = $this->mediaService->storeUploadedImage($image, $actor);
        }

        $fingerprint = $this->computeContentFingerprint($contentType, $body, $mediaAsset);

        return Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => trim((string) $input['name']),
            'status' => Campaign::STATUS_DRAFT,
            'content_type' => $contentType,
            'body_snapshot' => $body !== '' ? $body : null,
            'media_asset_id' => $mediaAsset?->id,
            'content_fingerprint' => $fingerprint,
            'append_opt_out_footer' => (bool) ($input['append_opt_out_footer'] ?? true),
            'audience_filter_snapshot' => $input['audience_filter_snapshot'] ?? [],
            'created_by_user_id' => $actor->id,
            'total_recipients' => 0,
        ]);
    }

    public function confirm(
        User $actor,
        Campaign $campaign,
        ?CarbonImmutable $scheduledAtUtc,
        ?CarbonImmutable $expiresAtUtc = null,
        ?string $ipAddress = null,
    ): Campaign {
        $nowUtc = CarbonImmutable::now('UTC');
        if ($scheduledAtUtc !== null && ! $scheduledAtUtc->greaterThan($nowUtc)) {
            throw ValidationException::withMessages([
                'scheduled_at_wib' => 'Jadwal kirim (WIB) harus lebih besar dari waktu sekarang.',
            ]);
        }

        $effectiveStart = $scheduledAtUtc ?? $nowUtc;

        $resolvedExpiresAt = $expiresAtUtc ?? $effectiveStart->addHours(72);
        if (! $resolvedExpiresAt->greaterThan($nowUtc) || ! $resolvedExpiresAt->greaterThan($effectiveStart)) {
            throw ValidationException::withMessages([
                'expires_at' => 'Waktu kedaluwarsa (expires_at) harus lebih besar dari waktu sekarang dan jadwal kirim.',
            ]);
        }

        return DB::transaction(function () use ($actor, $campaign, $scheduledAtUtc, $resolvedExpiresAt, $nowUtc, $ipAddress): Campaign {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Campaign::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'campaign' => 'Hanya kampanye berstatus draf yang dapat dikonfirmasi.',
                ]);
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            $audience = $this->resolveEligibleAudience($account, $locked->audience_filter_snapshot ?? []);

            if ($audience->isEmpty()) {
                throw ValidationException::withMessages([
                    'audience' => 'Tidak ada kontak Opt-In yang cocok dengan filter audiens ini.',
                ]);
            }

            $locked->recipients()->delete();

            $rows = $audience->map(static fn (Contact $c): array => [
                'campaign_id' => $locked->id,
                'contact_id' => $c->id,
                'target_chat_id_snapshot' => $c->external_chat_id,
                'status' => CampaignRecipient::STATUS_PENDING,
                'attempt_count' => 0,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ])->all();

            foreach (array_chunk($rows, 500) as $chunk) {
                CampaignRecipient::insert($chunk);
            }

            $isFutureSchedule = $scheduledAtUtc !== null && $scheduledAtUtc->greaterThan($nowUtc);
            $nextStatus = $isFutureSchedule ? Campaign::STATUS_SCHEDULED : Campaign::STATUS_QUEUED;

            $locked->update([
                'status' => $nextStatus,
                'scheduled_at' => $isFutureSchedule ? $scheduledAtUtc : null,
                'expires_at' => $resolvedExpiresAt,
                'confirmed_at' => $nowUtc,
                'confirmed_by_user_id' => $actor->id,
                'total_recipients' => count($rows),
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'campaign.confirmed',
                'subject_type' => Campaign::class,
                'subject_id' => $locked->id,
                'metadata' => [
                    'status' => $nextStatus,
                    'total_recipients' => count($rows),
                    'scheduled_at' => $scheduledAtUtc?->toIso8601String(),
                    'expires_at' => $resolvedExpiresAt->toIso8601String(),
                ],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function pause(
        User $actor,
        Campaign $campaign,
        string $reason = 'manual_pause',
        ?string $ipAddress = null,
    ): Campaign {
        return DB::transaction(function () use ($actor, $campaign, $reason, $ipAddress): Campaign {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [Campaign::STATUS_QUEUED, Campaign::STATUS_RUNNING], true)) {
                throw ValidationException::withMessages([
                    'campaign' => 'Kampanye hanya dapat dijeda saat berstatus antre (queued) atau berjalan (running).',
                ]);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->update([
                'status' => Campaign::STATUS_PAUSED,
                'paused_reason' => $reason,
            ]);

            $locked->recipients()
                ->where('status', CampaignRecipient::STATUS_PENDING)
                ->update([
                    'status' => CampaignRecipient::STATUS_PAUSED,
                    'updated_at' => $nowUtc,
                ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'campaign.paused',
                'subject_type' => Campaign::class,
                'subject_id' => $locked->id,
                'metadata' => ['reason' => $reason],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function resume(
        User $actor,
        Campaign $campaign,
        ?string $ipAddress = null,
    ): Campaign {
        $nowUtc = CarbonImmutable::now('UTC');

        $result = DB::transaction(function () use ($actor, $campaign, $nowUtc, $ipAddress): array {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Campaign::STATUS_PAUSED) {
                return ['error' => 'Hanya kampanye yang dijeda yang dapat dilanjutkan.', 'campaign' => $locked];
            }

            if ($locked->expires_at !== null && ! $locked->expires_at->greaterThan($nowUtc)) {
                $this->expireLockedCampaign($locked, $nowUtc);

                return ['error' => 'Kampanye telah melewati batas waktu kedaluwarsa (expires_at) dan otomatis ditutup.', 'campaign' => $locked->fresh()];
            }

            $account = WhatsappAccount::query()->findOrFail($locked->whatsapp_account_id);
            if (! $account->canSendOutbound()) {
                return ['error' => 'Nomor WhatsApp pengirim belum siap (pastikan status Working & sudah terverifikasi).', 'campaign' => $locked];
            }

            $locked->recipients()
                ->where('status', CampaignRecipient::STATUS_PAUSED)
                ->update([
                    'status' => CampaignRecipient::STATUS_PENDING,
                    'updated_at' => $nowUtc,
                ]);

            $locked->update([
                'status' => Campaign::STATUS_QUEUED,
                'paused_reason' => null,
                'pacing_status_note' => null,
                'next_dispatch_at' => null,
                'consecutive_failures' => 0,
                'circuit_breaker_reset_at' => $nowUtc,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'campaign.resumed',
                'subject_type' => Campaign::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return ['error' => null, 'campaign' => $locked->fresh()];
        });

        if ($result['error'] !== null) {
            throw ValidationException::withMessages(['campaign' => $result['error']]);
        }

        return $result['campaign'];
    }

    public function cancel(
        User $actor,
        Campaign $campaign,
        ?string $ipAddress = null,
    ): Campaign {
        return DB::transaction(function () use ($actor, $campaign, $ipAddress): Campaign {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [
                Campaign::STATUS_DRAFT,
                Campaign::STATUS_SCHEDULED,
                Campaign::STATUS_QUEUED,
                Campaign::STATUS_RUNNING,
                Campaign::STATUS_PAUSED,
            ], true)) {
                throw ValidationException::withMessages([
                    'campaign' => 'Kampanye yang sudah selesai atau dibatalkan tidak dapat dibatalkan lagi.',
                ]);
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $locked->recipients()
                ->whereIn('status', [CampaignRecipient::STATUS_PENDING, CampaignRecipient::STATUS_PAUSED])
                ->update([
                    'status' => CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED,
                    'skip_or_fail_reason' => 'campaign_cancelled',
                    'updated_at' => $nowUtc,
                ]);

            $locked->update([
                'status' => Campaign::STATUS_CANCELLED,
                'finished_at' => $nowUtc,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'campaign.cancelled',
                'subject_type' => Campaign::class,
                'subject_id' => $locked->id,
                'metadata' => [],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function retryFailed(
        User $actor,
        Campaign $campaign,
        ?CarbonImmutable $newExpiresAtUtc = null,
        ?string $ipAddress = null,
    ): Campaign {
        $nowUtc = CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($actor, $campaign, $newExpiresAtUtc, $nowUtc, $ipAddress): Campaign {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== Campaign::STATUS_COMPLETED_WITH_ERRORS) {
                throw ValidationException::withMessages([
                    'campaign' => 'Ulangi penerima gagal hanya tersedia untuk kampanye berstatus selesai dengan error.',
                ]);
            }

            $effectiveExpiresAt = $newExpiresAtUtc ?? $locked->expires_at;
            if ($effectiveExpiresAt === null || ! $effectiveExpiresAt->greaterThan($nowUtc)) {
                throw ValidationException::withMessages([
                    'expires_at' => 'Perbarui batas waktu kedaluwarsa (expires_at) ke waktu mendatang sebelum mengulangi pengiriman.',
                ]);
            }

            // STRICT GUARD: ONLY reset STATUS_FAILED — NEVER touch STATUS_NEEDS_REVIEW!
            $resetCount = $locked->recipients()
                ->where('status', CampaignRecipient::STATUS_FAILED)
                ->update([
                    'status' => CampaignRecipient::STATUS_PENDING,
                    'skip_or_fail_reason' => null,
                    'last_error' => null,
                    'provider_message_id' => null,
                    'ack_level' => null,
                    'claimed_at' => null,
                    'submitted_at' => null,
                    'confirmed_at' => null,
                    'updated_at' => $nowUtc,
                ]);

            if ($resetCount === 0) {
                throw ValidationException::withMessages([
                    'campaign' => 'Tidak ada penerima berstatus Gagal (failed) yang dapat diulangi. Penerima Perlu Tinjauan harus direkonsiliasi terpisah.',
                ]);
            }

            $locked->update([
                'status' => Campaign::STATUS_QUEUED,
                'expires_at' => $effectiveExpiresAt,
                'finished_at' => null,
                'paused_reason' => null,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $locked->whatsapp_account_id,
                'action' => 'campaign.retry_failed',
                'subject_type' => Campaign::class,
                'subject_id' => $locked->id,
                'metadata' => ['retried_count' => $resetCount],
                'ip_address' => $ipAddress,
                'created_at' => $nowUtc,
            ]);

            return $locked->fresh();
        });
    }

    public function recalculateStatus(Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($campaign): Campaign {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [Campaign::STATUS_RUNNING, Campaign::STATUS_COMPLETED, Campaign::STATUS_COMPLETED_WITH_ERRORS], true)) {
                return $locked;
            }

            $counts = $locked->recipients()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $activeRemaining = (int) ($counts[CampaignRecipient::STATUS_PENDING] ?? 0)
                + (int) ($counts[CampaignRecipient::STATUS_PAUSED] ?? 0)
                + (int) ($counts[CampaignRecipient::STATUS_PROCESSING] ?? 0);

            if ($activeRemaining > 0) {
                return $locked;
            }

            $errorCount = (int) ($counts[CampaignRecipient::STATUS_FAILED] ?? 0)
                + (int) ($counts[CampaignRecipient::STATUS_NEEDS_REVIEW] ?? 0);

            $finalStatus = $errorCount > 0
                ? Campaign::STATUS_COMPLETED_WITH_ERRORS
                : Campaign::STATUS_COMPLETED;

            $locked->update([
                'status' => $finalStatus,
                'finished_at' => $locked->finished_at ?? now('UTC'),
            ]);

            return $locked->fresh();
        });
    }

    public function expireLockedCampaign(Campaign $locked, CarbonImmutable $nowUtc): void
    {
        $locked->recipients()
            ->whereIn('status', [CampaignRecipient::STATUS_PENDING, CampaignRecipient::STATUS_PAUSED])
            ->update([
                'status' => CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED,
                'skip_or_fail_reason' => 'campaign_expired',
                'updated_at' => $nowUtc,
            ]);

        $locked->update([
            'status' => Campaign::STATUS_EXPIRED,
            'finished_at' => $nowUtc,
        ]);
    }
}

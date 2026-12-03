<?php

namespace App\Domains\Contacts\Services;

use App\Domains\Contacts\Data\WahaSyncCommitResult;
use App\Domains\Contacts\Data\WahaSyncPreviewItem;
use App\Domains\Contacts\Data\WahaSyncPreviewResult;
use App\Domains\Waha\Contracts\WahaContactDirectoryInterface;
use App\Models\AuditLog;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class WahaContactSyncService
{
    public const SOURCE_CONTACTS = 'contacts';
    public const SOURCE_CHATS = 'chats';
    public const SOURCE_BOTH = 'both';

    public const SOURCES = [
        self::SOURCE_CONTACTS,
        self::SOURCE_CHATS,
        self::SOURCE_BOTH,
    ];

    public const MATCH_NEW = 'new';
    public const MATCH_EXISTING_UNKNOWN = 'existing_unknown';
    public const MATCH_EXISTING_OPTED_IN = 'existing_opted_in';
    public const MATCH_EXISTING_OPTED_OUT = 'existing_opted_out';

    public const MAX_PREVIEW_ITEMS = 5000;
    public const PAGE_SIZE = 500;
    public const LID_PAGE_SIZE = 1000;
    public const MAX_PAGES = 20;
    public const CACHE_TTL_MINUTES = 30;

    public function __construct(
        private readonly WahaContactDirectoryInterface $directory,
    ) {}

    public function preview(User $actor, WhatsappAccount $account, string $source): WahaSyncPreviewResult
    {
        $this->assertAccountCanSync($account);

        if (! in_array($source, self::SOURCES, true)) {
            throw ValidationException::withMessages([
                'source' => 'Sumber sinkronisasi tidak valid.',
            ]);
        }

        $selfPhones = array_values(array_filter([
            $account->connected_phone_e164,
            $account->expected_phone_e164,
        ], static fn (?string $p): bool => $p !== null && $p !== ''));

        $lidMap = $this->fetchLidMap($account->waha_session_name);

        $skippedStats = [
            'groups' => 0,
            'non_personal' => 0,
            'self' => 0,
            'unresolved_lid' => 0,
            'invalid_phone' => 0,
            'not_saved_contact' => 0,
        ];

        /** @var array<string, array{key:string, phone_e164:string, chat_id:string, external_lid:?string, display_name:?string, name_priority:int, source_tags:list<string>}> $candidates */
        $candidates = [];
        $truncated = false;

        if (in_array($source, [self::SOURCE_CONTACTS, self::SOURCE_BOTH], true)) {
            $this->collectFromContacts(
                sessionName: $account->waha_session_name,
                selfPhones: $selfPhones,
                lidMap: $lidMap,
                candidates: $candidates,
                skippedStats: $skippedStats,
                truncated: $truncated,
            );
        }

        if (in_array($source, [self::SOURCE_CHATS, self::SOURCE_BOTH], true) && ! $truncated) {
            $this->collectFromChats(
                sessionName: $account->waha_session_name,
                selfPhones: $selfPhones,
                lidMap: $lidMap,
                candidates: $candidates,
                skippedStats: $skippedStats,
                truncated: $truncated,
            );
        }

        $items = $this->classifyAgainstExisting($account, $candidates);

        // Sort: new first, then existing_unknown, existing_opted_in, existing_opted_out; then by display name / phone
        $statusRank = [
            self::MATCH_NEW => 0,
            self::MATCH_EXISTING_UNKNOWN => 1,
            self::MATCH_EXISTING_OPTED_IN => 2,
            self::MATCH_EXISTING_OPTED_OUT => 3,
        ];
        usort($items, static function (WahaSyncPreviewItem $a, WahaSyncPreviewItem $b) use ($statusRank): int {
            $r = ($statusRank[$a->matchStatus] ?? 9) <=> ($statusRank[$b->matchStatus] ?? 9);
            if ($r !== 0) {
                return $r;
            }

            return strcasecmp($a->displayName ?? $a->phoneE164, $b->displayName ?? $b->phoneE164);
        });

        $counts = [
            'total' => count($items),
            'new' => 0,
            'existing_unknown' => 0,
            'existing_opted_in' => 0,
            'existing_opted_out' => 0,
        ];
        $itemsByKey = [];
        foreach ($items as $item) {
            $counts[$item->matchStatus] = ($counts[$item->matchStatus] ?? 0) + 1;
            $itemsByKey[$item->key] = [
                'key' => $item->key,
                'phone_e164' => $item->phoneE164,
                'chat_id' => $item->chatId,
                'external_lid' => $item->externalLid,
                'display_name' => $item->displayName,
                'source_tags' => $item->sourceTags,
            ];
        }

        $syncToken = (string) Str::uuid();
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes(self::CACHE_TTL_MINUTES);

        Cache::put($this->cacheKey($syncToken), [
            'user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'source' => $source,
            'created_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'truncated' => $truncated,
            'items_by_key' => $itemsByKey,
        ], $expiresAt);

        return new WahaSyncPreviewResult(
            syncToken: $syncToken,
            whatsappAccountId: $account->id,
            accountLabel: $account->label,
            source: $source,
            expiresAt: $expiresAt,
            truncated: $truncated,
            skippedStats: $skippedStats,
            counts: $counts,
            items: $items,
        );
    }

    /**
     * @param  list<string>  $selectedKeys
     */
    public function commit(
        User $actor,
        string $syncToken,
        int $accountId,
        array $selectedKeys,
        bool $markOptedIn = true,
        string $extraTagsRaw = '',
        ?string $ipAddress = null,
    ): WahaSyncCommitResult {
        try {
            return Cache::lock("lock:waha_sync:{$syncToken}", 30)->block(5, function () use (
                $actor,
                $syncToken,
                $accountId,
                $selectedKeys,
                $markOptedIn,
                $extraTagsRaw,
                $ipAddress,
            ): WahaSyncCommitResult {
            $cached = Cache::get($this->cacheKey($syncToken));
            if (! is_array($cached)) {
                throw ValidationException::withMessages([
                    'sync_token' => 'Sesi pratinjau sinkronisasi sudah kedaluwarsa atau telah digunakan. Silakan tarik pratinjau ulang.',
                ]);
            }

            if ((int) ($cached['user_id'] ?? 0) !== $actor->id || (int) ($cached['whatsapp_account_id'] ?? 0) !== $accountId) {
                throw ValidationException::withMessages([
                    'sync_token' => 'Sesi pratinjau tidak cocok dengan akun atau pengguna saat ini.',
                ]);
            }

            $account = WhatsappAccount::query()->findOrFail($accountId);
            $this->assertAccountCanSync($account);

            $itemsByKey = is_array($cached['items_by_key'] ?? null) ? $cached['items_by_key'] : [];
            $selectedEntries = [];
            $seen = [];

            foreach ($selectedKeys as $rawKey) {
                $key = (string) $rawKey;
                if ($key === '' || isset($seen[$key]) || ! isset($itemsByKey[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $selectedEntries[] = $itemsByKey[$key];
            }

            if ($selectedEntries === []) {
                throw ValidationException::withMessages([
                    'selected_keys' => 'Pilih minimal satu kontak untuk disimpan.',
                ]);
            }

            $extraTags = $this->parseTags($extraTagsRaw);
            $source = (string) ($cached['source'] ?? self::SOURCE_BOTH);

            $created = 0;
            $updated = 0;
            $optedInApplied = 0;
            $skippedOptedOut = 0;

            DB::transaction(function () use (
                $actor,
                $account,
                $selectedEntries,
                $markOptedIn,
                $extraTags,
                $source,
                $ipAddress,
                &$created,
                &$updated,
                &$optedInApplied,
                &$skippedOptedOut,
            ): void {
                $now = now('UTC');

                foreach (array_chunk($selectedEntries, 200) as $chunk) {
                    $phones = array_column($chunk, 'phone_e164');
                    $chatIds = array_column($chunk, 'chat_id');
                    $lids = array_values(array_filter(
                        array_column($chunk, 'external_lid'),
                        static fn (?string $l): bool => $l !== null && $l !== '',
                    ));

                    $existingContacts = Contact::query()
                        ->where('whatsapp_account_id', $account->id)
                        ->where(static function ($q) use ($phones, $chatIds, $lids): void {
                            $q->whereIn('phone_e164', $phones)
                                ->orWhereIn('external_chat_id', $chatIds);
                            if ($lids !== []) {
                                $q->orWhereIn('external_lid', $lids);
                            }
                        })
                        ->get();

                    $byPhone = [];
                    $byChat = [];
                    $byLid = [];
                    foreach ($existingContacts as $ec) {
                        if ($ec->phone_e164 !== null) {
                            $byPhone[$ec->phone_e164] = $ec;
                        }
                        $byChat[$ec->external_chat_id] = $ec;
                        if ($ec->external_lid !== null) {
                            $byLid[$ec->external_lid] = $ec;
                        }
                    }

                    $existingConsents = ContactConsent::query()
                        ->where('whatsapp_account_id', $account->id)
                        ->whereIn('contact_id', $existingContacts->pluck('id')->all())
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('contact_id');

                    foreach ($chunk as $entry) {
                        $phone = (string) $entry['phone_e164'];
                        $chatId = (string) $entry['chat_id'];
                        $lid = is_string($entry['external_lid'] ?? null) ? $entry['external_lid'] : null;
                        $displayName = is_string($entry['display_name'] ?? null) ? $entry['display_name'] : null;
                        $sourceTags = is_array($entry['source_tags'] ?? null) ? $entry['source_tags'] : [];
                        $incomingTags = array_values(array_unique([...$sourceTags, ...$extraTags]));

                        // Gather all matching rows (phone, chatId, lid) to enforce strict opted_out precedence across split rows
                        $matchedRows = array_values(array_filter([
                            $byPhone[$phone] ?? null,
                            $byChat[$chatId] ?? null,
                            $lid !== null ? ($byLid[$lid] ?? null) : null,
                        ]));

                        // Priority: phone -> chatId -> lid (prevents colliding with unique phone_e164 when both rows exist)
                        $contact = $byPhone[$phone] ?? $byChat[$chatId] ?? ($lid !== null ? ($byLid[$lid] ?? null) : null);

                        if ($contact === null) {
                            $contact = Contact::create([
                                'whatsapp_account_id' => $account->id,
                                'external_chat_id' => $chatId,
                                'external_lid' => $lid,
                                'phone_e164' => $phone,
                                'identity_needs_review' => false,
                                'display_name' => $displayName,
                                'tags' => $incomingTags,
                            ]);
                            $byPhone[$phone] = $contact;
                            $byChat[$chatId] = $contact;
                            if ($lid !== null) {
                                $byLid[$lid] = $contact;
                            }
                            $created++;
                        } else {
                            $mergedTags = array_values(array_unique([...($contact->tags ?? []), ...$incomingTags]));
                            $updates = ['tags' => $mergedTags];

                            if ($contact->phone_e164 === null && ! isset($byPhone[$phone])) {
                                $updates['phone_e164'] = $phone;
                                $updates['identity_needs_review'] = false;
                                $byPhone[$phone] = $contact;
                            }
                            if ($contact->external_lid === null && $lid !== null && ! isset($byLid[$lid])) {
                                $updates['external_lid'] = $lid;
                                $byLid[$lid] = $contact;
                            }
                            if (($contact->display_name === null || trim($contact->display_name) === '') && $displayName !== null) {
                                $updates['display_name'] = $displayName;
                            }

                            $contact->update($updates);
                            $updated++;
                        }

                        if (! $markOptedIn) {
                            continue;
                        }

                        // HARD COMPLIANCE GUARD: If ANY matched row (including split @lid row) is opted_out, NEVER flip to opted_in!
                        $anyMatchedOptedOut = false;
                        foreach ($matchedRows as $mr) {
                            $mrConsent = $existingConsents->get($mr->id);
                            if ($mrConsent !== null && $mrConsent->status === ContactConsent::STATUS_OPTED_OUT) {
                                $anyMatchedOptedOut = true;
                                break;
                            }
                        }

                        $consent = $existingConsents->get($contact->id);

                        if ($anyMatchedOptedOut || ($consent !== null && $consent->status === ContactConsent::STATUS_OPTED_OUT)) {
                            $skippedOptedOut++;
                            continue;
                        }

                        if ($consent === null) {
                            $consent = ContactConsent::create([
                                'whatsapp_account_id' => $account->id,
                                'contact_id' => $contact->id,
                                'status' => ContactConsent::STATUS_OPTED_IN,
                                'source' => ContactConsent::SOURCE_WAHA_SYNC,
                                'consented_at' => $now,
                                'updated_by_user_id' => $actor->id,
                            ]);
                            ConsentHistory::create([
                                'contact_consent_id' => $consent->id,
                                'previous_status' => ContactConsent::STATUS_UNKNOWN,
                                'new_status' => ContactConsent::STATUS_OPTED_IN,
                                'source' => ContactConsent::SOURCE_WAHA_SYNC,
                                'actor_user_id' => $actor->id,
                                'note' => "Disinkronkan dari WhatsApp (sumber: {$source}) oleh {$actor->name}.",
                                'created_at' => $now,
                            ]);
                            $existingConsents->put($contact->id, $consent);
                            $optedInApplied++;
                        } elseif ($consent->status !== ContactConsent::STATUS_OPTED_IN) {
                            $prev = $consent->status;
                            $consent->update([
                                'status' => ContactConsent::STATUS_OPTED_IN,
                                'source' => ContactConsent::SOURCE_WAHA_SYNC,
                                'consented_at' => $now,
                                'updated_by_user_id' => $actor->id,
                            ]);
                            ConsentHistory::create([
                                'contact_consent_id' => $consent->id,
                                'previous_status' => $prev,
                                'new_status' => ContactConsent::STATUS_OPTED_IN,
                                'source' => ContactConsent::SOURCE_WAHA_SYNC,
                                'actor_user_id' => $actor->id,
                                'note' => "Disinkronkan dari WhatsApp (sumber: {$source}) oleh {$actor->name}.",
                                'created_at' => $now,
                            ]);
                            $optedInApplied++;
                        }
                    }
                }

                AuditLog::create([
                    'actor_user_id' => $actor->id,
                    'whatsapp_account_id' => $account->id,
                    'action' => 'contacts.waha_synced',
                    'subject_type' => WhatsappAccount::class,
                    'subject_id' => $account->id,
                    'metadata' => [
                        'source' => $source,
                        'selected_count' => count($selectedEntries),
                        'mark_opted_in' => $markOptedIn,
                        'created' => $created,
                        'updated' => $updated,
                        'opted_in_applied' => $optedInApplied,
                        'skipped_opted_out' => $skippedOptedOut,
                    ],
                    'ip_address' => $ipAddress,
                    'created_at' => $now,
                ]);
            });

            Cache::forget($this->cacheKey($syncToken));

            return new WahaSyncCommitResult(
                created: $created,
                updated: $updated,
                optedInApplied: $optedInApplied,
                skippedOptedOut: $skippedOptedOut,
            );
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'sync_token' => 'Penyimpanan sinkronisasi untuk pratinjau ini sedang diproses. Mohon tunggu sebentar lalu coba lagi.',
            ]);
        }
    }

    private function assertAccountCanSync(WhatsappAccount $account): void
    {
        if (! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'whatsapp_account_id' => 'Nomor WhatsApp harus berstatus terhubung (Working) dan sudah terverifikasi sebelum sinkronisasi kontak.',
            ]);
        }
    }

    /**
     * @return array<string, string> Map of lid => phone_e164
     */
    private function fetchLidMap(string $sessionName): array
    {
        $map = [];
        $offset = 0;
        $prevSig = null;

        try {
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $batch = $this->directory->listLids($sessionName, self::LID_PAGE_SIZE, $offset);
                if ($batch === []) {
                    break;
                }

                $sig = md5(implode('|', array_map(static fn ($m): string => $m->lid, $batch)));
                if ($sig === $prevSig) {
                    break;
                }
                $prevSig = $sig;

                foreach ($batch as $mapping) {
                    if ($mapping->phoneE164 !== null) {
                        $map[$this->normalizeLid($mapping->lid)] = $mapping->phoneE164;
                    }
                }

                if (count($batch) < self::LID_PAGE_SIZE) {
                    break;
                }
                $offset += self::LID_PAGE_SIZE;
            }
        } catch (Throwable) {
            return $map;
        }

        return $map;
    }

    /**
     * @param  list<string>  $selfPhones
     * @param  array<string, string>  $lidMap
     * @param  array<string, array<string, mixed>>  $candidates
     * @param  array<string, int>  $skippedStats
     */
    private function collectFromContacts(
        string $sessionName,
        array $selfPhones,
        array $lidMap,
        array &$candidates,
        array &$skippedStats,
        bool &$truncated,
    ): void {
        $offset = 0;
        $prevSig = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $batch = $this->directory->listContacts($sessionName, self::PAGE_SIZE, $offset);
            if ($batch === []) {
                break;
            }

            $sig = md5(implode('|', array_map(static fn ($c): string => $c->id, $batch)));
            if ($sig === $prevSig) {
                break;
            }
            $prevSig = $sig;

            foreach ($batch as $entry) {
                if ($entry->isGroup || $this->isGroupId($entry->id)) {
                    $skippedStats['groups']++;
                    continue;
                }
                if ($this->isNonPersonalId($entry->id)) {
                    $skippedStats['non_personal']++;
                    continue;
                }
                if ($entry->isMe) {
                    $skippedStats['self']++;
                    continue;
                }
                if ($entry->isMyContact === false || ($entry->isMyContact === null && $entry->name === null && $entry->pushName === null)) {
                    $skippedStats['not_saved_contact']++;
                    continue;
                }

                [$phone, $lid] = $this->resolvePhoneAndLid($entry->id, $entry->phoneE164, $lidMap);
                if ($phone === null) {
                    if ($lid !== null) {
                        $skippedStats['unresolved_lid']++;
                    } else {
                        $skippedStats['invalid_phone']++;
                    }
                    continue;
                }

                if (in_array($phone, $selfPhones, true)) {
                    $skippedStats['self']++;
                    continue;
                }

                $name = $entry->name ?? $entry->pushName;
                $priority = $entry->name !== null ? 3 : ($entry->pushName !== null ? 1 : 0);

                if (! $this->mergeCandidate($candidates, $phone, $lid, $name, $priority, 'wa-kontak')) {
                    $truncated = true;

                    return;
                }
            }

            if (count($batch) < self::PAGE_SIZE) {
                break;
            }
            if ($page === self::MAX_PAGES - 1) {
                $truncated = true;
                break;
            }
            $offset += self::PAGE_SIZE;
        }
    }

    /**
     * @param  list<string>  $selfPhones
     * @param  array<string, string>  $lidMap
     * @param  array<string, array<string, mixed>>  $candidates
     * @param  array<string, int>  $skippedStats
     */
    private function collectFromChats(
        string $sessionName,
        array $selfPhones,
        array $lidMap,
        array &$candidates,
        array &$skippedStats,
        bool &$truncated,
    ): void {
        $offset = 0;
        $prevSig = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $batch = $this->directory->listChats($sessionName, self::PAGE_SIZE, $offset);
            if ($batch === []) {
                break;
            }

            $sig = md5(implode('|', array_map(static fn ($c): string => $c->id, $batch)));
            if ($sig === $prevSig) {
                break;
            }
            $prevSig = $sig;

            foreach ($batch as $entry) {
                if ($this->isGroupId($entry->id)) {
                    $skippedStats['groups']++;
                    continue;
                }
                if ($this->isNonPersonalId($entry->id)) {
                    $skippedStats['non_personal']++;
                    continue;
                }

                [$phone, $lid] = $this->resolvePhoneAndLid($entry->id, null, $lidMap);
                if ($phone === null) {
                    if ($lid !== null) {
                        $skippedStats['unresolved_lid']++;
                    } else {
                        $skippedStats['invalid_phone']++;
                    }
                    continue;
                }

                if (in_array($phone, $selfPhones, true)) {
                    $skippedStats['self']++;
                    continue;
                }

                $priority = $entry->name !== null ? 2 : 0;

                if (! $this->mergeCandidate($candidates, $phone, $lid, $entry->name, $priority, 'wa-chat')) {
                    $truncated = true;

                    return;
                }
            }

            if (count($batch) < self::PAGE_SIZE) {
                break;
            }
            if ($page === self::MAX_PAGES - 1) {
                $truncated = true;
                break;
            }
            $offset += self::PAGE_SIZE;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $candidates
     */
    private function mergeCandidate(
        array &$candidates,
        string $phoneE164,
        ?string $externalLid,
        ?string $displayName,
        int $namePriority,
        string $sourceTag,
    ): bool {
        $key = ltrim($phoneE164, '+');
        $cleanName = $displayName !== null && trim($displayName) !== ''
            ? mb_substr(trim($displayName), 0, 120)
            : null;

        if (! isset($candidates[$key])) {
            if (count($candidates) >= self::MAX_PREVIEW_ITEMS) {
                return false;
            }

            $candidates[$key] = [
                'key' => $key,
                'phone_e164' => $phoneE164,
                'chat_id' => $key.'@c.us',
                'external_lid' => $externalLid,
                'display_name' => $cleanName,
                'name_priority' => $cleanName !== null ? $namePriority : 0,
                'source_tags' => [$sourceTag],
            ];

            return true;
        }

        if (! in_array($sourceTag, $candidates[$key]['source_tags'], true)) {
            $candidates[$key]['source_tags'][] = $sourceTag;
        }
        if ($candidates[$key]['external_lid'] === null && $externalLid !== null) {
            $candidates[$key]['external_lid'] = $externalLid;
        }
        if ($cleanName !== null && $namePriority > $candidates[$key]['name_priority']) {
            $candidates[$key]['display_name'] = $cleanName;
            $candidates[$key]['name_priority'] = $namePriority;
        }

        return true;
    }

    /**
     * @param  array<string, array<string, mixed>>  $candidates
     * @return list<WahaSyncPreviewItem>
     */
    private function classifyAgainstExisting(WhatsappAccount $account, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $existingByPhone = [];
        $existingByChat = [];
        $existingByLid = [];

        foreach (array_chunk(array_values($candidates), 500) as $chunk) {
            $phones = array_column($chunk, 'phone_e164');
            $chatIds = array_column($chunk, 'chat_id');
            $lids = array_values(array_filter(
                array_column($chunk, 'external_lid'),
                static fn (?string $l): bool => $l !== null && $l !== '',
            ));

            $found = Contact::query()
                ->with('consent:id,contact_id,status')
                ->where('whatsapp_account_id', $account->id)
                ->where(static function ($q) use ($phones, $chatIds, $lids): void {
                    $q->whereIn('phone_e164', $phones)
                        ->orWhereIn('external_chat_id', $chatIds);
                    if ($lids !== []) {
                        $q->orWhereIn('external_lid', $lids);
                    }
                })
                ->get();

            foreach ($found as $c) {
                if ($c->phone_e164 !== null) {
                    $existingByPhone[$c->phone_e164] = $c;
                }
                $existingByChat[$c->external_chat_id] = $c;
                if ($c->external_lid !== null) {
                    $existingByLid[$c->external_lid] = $c;
                }
            }
        }

        $items = [];
        foreach ($candidates as $c) {
            $matchedRows = array_values(array_filter([
                $existingByPhone[$c['phone_e164']] ?? null,
                $existingByChat[$c['chat_id']] ?? null,
                $c['external_lid'] !== null ? ($existingByLid[$c['external_lid']] ?? null) : null,
            ]));

            $matched = $matchedRows[0] ?? null;

            if ($matchedRows === []) {
                $matchStatus = self::MATCH_NEW;
            } else {
                $anyOptedOut = false;
                $anyOptedIn = false;
                foreach ($matchedRows as $mr) {
                    $status = $mr->consent?->status ?? ContactConsent::STATUS_UNKNOWN;
                    if ($status === ContactConsent::STATUS_OPTED_OUT) {
                        $anyOptedOut = true;
                        break;
                    }
                    if ($status === ContactConsent::STATUS_OPTED_IN) {
                        $anyOptedIn = true;
                    }
                }

                $matchStatus = $anyOptedOut
                    ? self::MATCH_EXISTING_OPTED_OUT
                    : ($anyOptedIn ? self::MATCH_EXISTING_OPTED_IN : self::MATCH_EXISTING_UNKNOWN);
            }

            $items[] = new WahaSyncPreviewItem(
                key: $c['key'],
                phoneE164: $c['phone_e164'],
                chatId: $c['chat_id'],
                externalLid: $c['external_lid'],
                displayName: $c['display_name'] ?? $matched?->display_name,
                sourceTags: $c['source_tags'],
                matchStatus: $matchStatus,
                defaultSelected: $matchStatus !== self::MATCH_EXISTING_OPTED_OUT,
            );
        }

        return $items;
    }

    /**
     * @param  array<string, string>  $lidMap
     * @return array{0: ?string, 1: ?string} [phoneE164, externalLid]
     */
    private function resolvePhoneAndLid(string $rawId, ?string $hintPhone, array $lidMap): array
    {
        $lower = strtolower($rawId);
        $lid = str_ends_with($lower, '@lid') ? $this->normalizeLid($rawId) : null;

        // Strictly resolve @lid via $lidMap; never trust $hintPhone which may hold LID digits
        if ($lid !== null) {
            $mapped = $lidMap[$lid] ?? null;

            return [$mapped !== null && preg_match('/^\+[1-9]\d{7,14}$/', $mapped) === 1 ? $mapped : null, $lid];
        }

        if ($hintPhone !== null && preg_match('/^\+[1-9]\d{7,14}$/', $hintPhone) === 1) {
            return [$hintPhone, null];
        }

        if (str_contains($rawId, '@')) {
            [$local, $domain] = explode('@', $rawId, 2);
            if (in_array(strtolower($domain), ['c.us', 's.whatsapp.net'], true)) {
                $digits = explode(':', $local)[0];
                if ($digits !== '' && preg_match('/^[1-9]\d{7,14}$/', $digits) === 1) {
                    return ['+'.$digits, null];
                }
            }
        }

        return [null, null];
    }

    private function normalizeLid(string $lid): string
    {
        if (! str_contains($lid, '@')) {
            return strtolower(trim($lid));
        }

        [$local, $domain] = explode('@', trim($lid), 2);
        $userPart = explode(':', $local)[0];

        return $userPart.'@'.strtolower($domain);
    }

    private function isGroupId(string $id): bool
    {
        return str_ends_with(strtolower($id), '@g.us');
    }

    private function isNonPersonalId(string $id): bool
    {
        $lower = strtolower($id);

        return $lower === 'status@broadcast'
            || str_ends_with($lower, '@broadcast')
            || str_ends_with($lower, '@newsletter');
    }

    private function cacheKey(string $syncToken): string
    {
        return "waha_contact_sync:{$syncToken}";
    }

    /**
     * @return list<string>
     */
    private function parseTags(string $rawTags): array
    {
        if (trim($rawTags) === '') {
            return [];
        }

        $parts = preg_split('/[,|]+/', $rawTags) ?: [];
        $tags = [];
        foreach ($parts as $p) {
            $t = mb_strtolower(trim($p));
            if ($t !== '') {
                $tags[] = mb_substr($t, 0, 50);
            }
        }

        return array_values(array_unique($tags));
    }
}

<?php

namespace App\Domains\ContactForwarding\Services;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactGroup;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactGroupService
{
    /**
     * @param  array{name: string, description?: ?string, color?: ?string, contact_ids?: list<int>}  $input
     */
    public function create(User $actor, WhatsappAccount $account, array $input, ?string $ipAddress = null): ContactGroup
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Nama Grup Kontak wajib diisi.']);
        }

        $exists = ContactGroup::query()
            ->where('whatsapp_account_id', $account->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => "Grup Kontak \"{$name}\" sudah ada pada nomor WhatsApp ini."]);
        }

        $color = in_array($input['color'] ?? 'indigo', ContactGroup::COLORS, true)
            ? (string) $input['color']
            : 'indigo';
        $description = isset($input['description']) ? mb_substr(trim((string) $input['description']), 0, 255) : null;
        $contactIds = $this->filterAccountContactIds($account->id, (array) ($input['contact_ids'] ?? []));

        return DB::transaction(function () use ($actor, $account, $name, $description, $color, $contactIds, $ipAddress): ContactGroup {
            $now = CarbonImmutable::now('UTC');

            $group = ContactGroup::create([
                'whatsapp_account_id' => $account->id,
                'name' => $name,
                'description' => $description !== '' ? $description : null,
                'color' => $color,
                'created_by_user_id' => $actor->id,
            ]);

            if ($contactIds !== []) {
                $pivotRows = [];
                foreach ($contactIds as $cid) {
                    $pivotRows[$cid] = ['added_at' => $now];
                }
                $group->contacts()->sync($pivotRows);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'contact_group.created',
                'subject_type' => ContactGroup::class,
                'subject_id' => $group->id,
                'metadata' => ['name' => $name, 'members_count' => count($contactIds)],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);

            return $group->fresh();
        });
    }

    /**
     * @param  array{name?: string, description?: ?string, color?: ?string, contact_ids?: list<int>}  $input
     */
    public function update(User $actor, ContactGroup $group, array $input, ?string $ipAddress = null): ContactGroup
    {
        $name = isset($input['name']) ? mb_substr(trim((string) $input['name']), 0, 120) : $group->name;
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Nama Grup Kontak wajib diisi.']);
        }

        $duplicate = ContactGroup::query()
            ->where('whatsapp_account_id', $group->whatsapp_account_id)
            ->where('id', '!=', $group->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => "Grup Kontak \"{$name}\" sudah digunakan pada nomor ini."]);
        }

        $color = isset($input['color']) && in_array($input['color'], ContactGroup::COLORS, true)
            ? (string) $input['color']
            : $group->color;
        $description = array_key_exists('description', $input)
            ? (trim((string) $input['description']) !== '' ? mb_substr(trim((string) $input['description']), 0, 255) : null)
            : $group->description;

        return DB::transaction(function () use ($actor, $group, $name, $description, $color, $input, $ipAddress): ContactGroup {
            $now = CarbonImmutable::now('UTC');

            $group->update([
                'name' => $name,
                'description' => $description,
                'color' => $color,
            ]);

            if (array_key_exists('contact_ids', $input) && is_array($input['contact_ids'])) {
                $validIds = $this->filterAccountContactIds($group->whatsapp_account_id, $input['contact_ids']);
                $pivotRows = [];
                foreach ($validIds as $cid) {
                    $pivotRows[$cid] = ['added_at' => $now];
                }
                $group->contacts()->sync($pivotRows);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $group->whatsapp_account_id,
                'action' => 'contact_group.updated',
                'subject_type' => ContactGroup::class,
                'subject_id' => $group->id,
                'metadata' => ['name' => $name],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);

            return $group->fresh();
        });
    }

    /**
     * @param  list<int>  $contactIds
     */
    public function syncMembers(User $actor, ContactGroup $group, array $contactIds, ?string $ipAddress = null): ContactGroup
    {
        $validIds = $this->filterAccountContactIds($group->whatsapp_account_id, $contactIds);

        return DB::transaction(function () use ($actor, $group, $validIds, $ipAddress): ContactGroup {
            $now = CarbonImmutable::now('UTC');
            $pivotRows = [];
            foreach ($validIds as $cid) {
                $pivotRows[$cid] = ['added_at' => $now];
            }
            $group->contacts()->sync($pivotRows);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $group->whatsapp_account_id,
                'action' => 'contact_group.members_synced',
                'subject_type' => ContactGroup::class,
                'subject_id' => $group->id,
                'metadata' => ['members_count' => count($validIds)],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);

            return $group->fresh();
        });
    }

    public function delete(User $actor, ContactGroup $group, ?string $ipAddress = null): void
    {
        $accountId = $group->whatsapp_account_id;
        $groupId = $group->id;
        $name = $group->name;

        DB::transaction(function () use ($actor, $group, $accountId, $groupId, $name, $ipAddress): void {
            $group->delete();

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $accountId,
                'action' => 'contact_group.deleted',
                'subject_type' => ContactGroup::class,
                'subject_id' => $groupId,
                'metadata' => ['name' => $name],
                'ip_address' => $ipAddress,
                'created_at' => CarbonImmutable::now('UTC'),
            ]);
        });
    }

    /**
     * @return list<array{
     *     id: int,
     *     whatsapp_account_id: int,
     *     account_label: string,
     *     name: string,
     *     description: ?string,
     *     color: string,
     *     total_contacts: int,
     *     ready_contacts: int,
     *     opted_out_contacts: int,
     *     contact_ids: list<int>
     * }>
     */
    public function listGroups(?int $accountId = null): array
    {
        $query = ContactGroup::query()
            ->with([
                'whatsappAccount:id,label',
                'contacts:id,whatsapp_account_id,external_chat_id',
                'contacts.consent:id,contact_id,whatsapp_account_id,status',
            ])
            ->orderBy('name');

        if ($accountId !== null) {
            $query->where('whatsapp_account_id', $accountId);
        }

        return $query->get()->map(static function (ContactGroup $g): array {
            $total = 0;
            $ready = 0;
            $optedOut = 0;
            $memberIds = [];

            foreach ($g->contacts as $contact) {
                $total++;
                $memberIds[] = $contact->id;
                $isOptedOut = $contact->consent?->status === ContactConsent::STATUS_OPTED_OUT;
                $hasChatId = is_string($contact->external_chat_id) && trim($contact->external_chat_id) !== '';

                if ($isOptedOut) {
                    $optedOut++;
                } elseif ($hasChatId) {
                    $ready++;
                }
            }

            return [
                'id' => $g->id,
                'whatsapp_account_id' => $g->whatsapp_account_id,
                'account_label' => $g->whatsappAccount?->label ?? '-',
                'name' => $g->name,
                'description' => $g->description,
                'color' => $g->color,
                'total_contacts' => $total,
                'ready_contacts' => $ready,
                'opted_out_contacts' => $optedOut,
                'contact_ids' => $memberIds,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, mixed>  $rawIds
     * @return list<int>
     */
    private function filterAccountContactIds(int $accountId, array $rawIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($v): int => (int) $v, $rawIds),
            static fn (int $v): bool => $v > 0,
        )));

        if ($ids === []) {
            return [];
        }

        return Contact::query()
            ->where('whatsapp_account_id', $accountId)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }
}

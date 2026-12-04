<?php

namespace App\Domains\GroupForwarding\Services;

use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WhatsappGroupSyncService
{
    public const PAGE_SIZE = 200;
    public const MAX_PAGES = 15;

    public function __construct(
        private readonly WahaGroupGatewayInterface $groupGateway,
    ) {}

    /**
     * @return array{synced: int, active_writable: int, read_only: int, left_marked: int}
     */
    public function syncGroups(User $actor, WhatsappAccount $account, ?string $ipAddress = null): array
    {
        if (! $account->canSendOutbound()) {
            throw ValidationException::withMessages([
                'whatsapp_account_id' => 'Nomor WhatsApp harus berstatus Working dan terverifikasi untuk sinkronisasi grup.',
            ]);
        }

        $entriesByJid = [];
        $offset = 0;
        $prevSig = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $batch = $this->groupGateway->listGroups($account->waha_session_name, self::PAGE_SIZE, $offset);
            if ($batch === []) {
                break;
            }

            $sig = md5(implode('|', array_map(static fn ($g): string => $g->groupJid, $batch)));
            if ($sig === $prevSig) {
                break;
            }
            $prevSig = $sig;

            foreach ($batch as $entry) {
                $entriesByJid[$entry->groupJid] = $entry;
            }

            if (count($batch) < self::PAGE_SIZE) {
                break;
            }
            $offset += self::PAGE_SIZE;
        }

        $now = now('UTC');
        $seenJids = array_keys($entriesByJid);
        $activeWritable = 0;
        $readOnly = 0;
        $leftMarked = 0;

        DB::transaction(function () use (
            $actor,
            $account,
            $entriesByJid,
            $seenJids,
            $now,
            $ipAddress,
            &$activeWritable,
            &$readOnly,
            &$leftMarked,
        ): void {
            $existing = WhatsappGroup::query()
                ->where('whatsapp_account_id', $account->id)
                ->get()
                ->keyBy('group_jid');

            foreach ($entriesByJid as $jid => $entry) {
                if ($entry->isAnnounce) {
                    $readOnly++;
                } else {
                    $activeWritable++;
                }

                $row = $existing->get($jid);
                if ($row === null) {
                    WhatsappGroup::create([
                        'whatsapp_account_id' => $account->id,
                        'group_jid' => $jid,
                        'subject' => $entry->subject,
                        'is_announce' => $entry->isAnnounce,
                        'is_member' => true,
                        'tags' => [],
                        'last_synced_at' => $now,
                    ]);
                } else {
                    $row->update([
                        'subject' => $entry->subject,
                        'is_announce' => $entry->isAnnounce,
                        'is_member' => true,
                        'last_synced_at' => $now,
                    ]);
                }
            }

            $leftQuery = WhatsappGroup::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('is_member', true);
            if ($seenJids !== []) {
                $leftQuery->whereNotIn('group_jid', $seenJids);
            }
            $leftMarked = $leftQuery->update([
                'is_member' => false,
                'last_synced_at' => $now,
                'updated_at' => $now,
            ]);

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'groups.synced',
                'subject_type' => WhatsappAccount::class,
                'subject_id' => $account->id,
                'metadata' => [
                    'synced' => count($entriesByJid),
                    'active_writable' => $activeWritable,
                    'read_only' => $readOnly,
                    'left_marked' => $leftMarked,
                ],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);
        });

        return [
            'synced' => count($entriesByJid),
            'active_writable' => $activeWritable,
            'read_only' => $readOnly,
            'left_marked' => $leftMarked,
        ];
    }
}

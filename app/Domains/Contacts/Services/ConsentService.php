<?php

namespace App\Domains\Contacts\Services;

use App\Models\AuditLog;
use App\Models\CampaignRecipient;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConsentService
{
    /**
     * Record an opt-out for (account, contact), append history, and cancel pending/paused campaign recipients.
     * Returns true if contact transitioned to opted_out (so caller sends 1 confirmation); false if already opted_out.
     */
    public function recordOptOut(
        WhatsappAccount $account,
        Contact $contact,
        ?Message $triggerMessage = null,
        ?User $actor = null,
        ?string $note = null,
        string $source = ContactConsent::SOURCE_INBOUND_OPT_OUT,
    ): bool {
        return DB::transaction(function () use ($account, $contact, $triggerMessage, $actor, $note, $source): bool {
            $consent = ContactConsent::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('contact_id', $contact->id)
                ->lockForUpdate()
                ->first();

            if ($consent === null) {
                $consent = ContactConsent::create([
                    'whatsapp_account_id' => $account->id,
                    'contact_id' => $contact->id,
                    'status' => ContactConsent::STATUS_UNKNOWN,
                    'source' => $source,
                ]);
                $consent = ContactConsent::query()->whereKey($consent->id)->lockForUpdate()->firstOrFail();
            }

            if ($consent->status === ContactConsent::STATUS_OPTED_OUT) {
                $this->cancelActiveCampaignRecipients($account->id, $contact->id);

                return false;
            }

            $previous = $consent->status;
            $now = now('UTC');

            $consent->update([
                'status' => ContactConsent::STATUS_OPTED_OUT,
                'source' => $source,
                'revoked_at' => $now,
                'updated_by_user_id' => $actor?->id,
            ]);

            ConsentHistory::create([
                'contact_consent_id' => $consent->id,
                'previous_status' => $previous,
                'new_status' => ContactConsent::STATUS_OPTED_OUT,
                'source' => $source,
                'trigger_message_id' => $triggerMessage?->id,
                'actor_user_id' => $actor?->id,
                'note' => $note ?: 'Pelanggan mengirim perintah berhenti (STOP).',
                'created_at' => $now,
            ]);

            $this->cancelActiveCampaignRecipients($account->id, $contact->id);

            return true;
        });
    }

    public function setManualConsent(
        User $actor,
        WhatsappAccount $account,
        Contact $contact,
        string $newStatus,
        ?string $note = null,
        ?string $ipAddress = null,
    ): ContactConsent {
        if (! in_array($newStatus, ContactConsent::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Status persetujuan tidak valid.']);
        }

        if ($contact->whatsapp_account_id !== $account->id) {
            throw ValidationException::withMessages(['contact' => 'Kontak tidak terdaftar pada nomor WhatsApp ini.']);
        }

        $trimmedNote = $note !== null ? trim($note) : '';

        return DB::transaction(function () use ($actor, $account, $contact, $newStatus, $trimmedNote, $ipAddress): ContactConsent {
            $consent = ContactConsent::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('contact_id', $contact->id)
                ->lockForUpdate()
                ->first();

            $previous = $consent?->status ?? ContactConsent::STATUS_UNKNOWN;

            // Mandatory audit note whenever re-opting-in a previously opted_out contact!
            if ($previous === ContactConsent::STATUS_OPTED_OUT && $newStatus === ContactConsent::STATUS_OPTED_IN && $trimmedNote === '') {
                throw ValidationException::withMessages([
                    'note' => 'Catatan audit wajib diisi saat mengaktifkan kembali izin kontak yang pernah Opt-Out.',
                ]);
            }

            $now = now('UTC');
            if ($consent === null) {
                $consent = ContactConsent::create([
                    'whatsapp_account_id' => $account->id,
                    'contact_id' => $contact->id,
                    'status' => $newStatus,
                    'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
                    'consented_at' => $newStatus === ContactConsent::STATUS_OPTED_IN ? $now : null,
                    'revoked_at' => $newStatus === ContactConsent::STATUS_OPTED_OUT ? $now : null,
                    'updated_by_user_id' => $actor->id,
                ]);
            } else {
                $update = [
                    'status' => $newStatus,
                    'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
                    'updated_by_user_id' => $actor->id,
                ];
                if ($newStatus === ContactConsent::STATUS_OPTED_IN) {
                    $update['consented_at'] = $now;
                } elseif ($newStatus === ContactConsent::STATUS_OPTED_OUT) {
                    $update['revoked_at'] = $now;
                }
                $consent->update($update);
            }

            if ($previous !== $newStatus || $trimmedNote !== '') {
                ConsentHistory::create([
                    'contact_consent_id' => $consent->id,
                    'previous_status' => $previous,
                    'new_status' => $newStatus,
                    'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
                    'actor_user_id' => $actor->id,
                    'note' => $trimmedNote !== '' ? $trimmedNote : "Diperbarui manual oleh {$actor->name}.",
                    'created_at' => $now,
                ]);
            }

            if ($newStatus === ContactConsent::STATUS_OPTED_OUT) {
                $this->cancelActiveCampaignRecipients($account->id, $contact->id);
            }

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'contact.consent_updated',
                'subject_type' => ContactConsent::class,
                'subject_id' => $consent->id,
                'metadata' => [
                    'contact_id' => $contact->id,
                    'previous_status' => $previous,
                    'new_status' => $newStatus,
                    'has_note' => $trimmedNote !== '',
                ],
                'ip_address' => $ipAddress,
                'created_at' => $now,
            ]);

            return $consent->fresh();
        });
    }

    public function mergeLidContact(
        User $actor,
        WhatsappAccount $account,
        Contact $lidContact,
        Contact $targetContact,
        ?string $ipAddress = null,
    ): Contact {
        if ($lidContact->id === $targetContact->id) {
            throw ValidationException::withMessages(['target_contact_id' => 'Kontak tujuan harus berbeda dari kontak sumber.']);
        }
        if ($lidContact->whatsapp_account_id !== $account->id || $targetContact->whatsapp_account_id !== $account->id) {
            throw ValidationException::withMessages(['target_contact_id' => 'Kedua kontak harus berada pada nomor WhatsApp yang sama.']);
        }

        return DB::transaction(function () use ($actor, $account, $lidContact, $targetContact, $ipAddress): Contact {
            $lid = Contact::query()->whereKey($lidContact->id)->lockForUpdate()->firstOrFail();
            $target = Contact::query()->whereKey($targetContact->id)->lockForUpdate()->firstOrFail();

            $mergedTags = array_values(array_unique(array_filter(
                array_merge($target->tags ?? [], $lid->tags ?? []),
                static fn ($t): bool => is_string($t) && trim($t) !== '',
            )));

            $targetUpdate = [
                'tags' => $mergedTags,
                'identity_needs_review' => false,
            ];
            if ($target->external_lid === null && $lid->external_lid !== null) {
                $targetUpdate['external_lid'] = $lid->external_lid;
            }
            if ($target->display_name === null && $lid->display_name !== null) {
                $targetUpdate['display_name'] = $lid->display_name;
            }
            if ($lid->last_inbound_at !== null && ($target->last_inbound_at === null || $lid->last_inbound_at->greaterThan($target->last_inbound_at))) {
                $targetUpdate['last_inbound_at'] = $lid->last_inbound_at;
            }
            $target->update($targetUpdate);

            // Merge consent with strict opted_out precedence & preserve full history
            $lidConsent = ContactConsent::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('contact_id', $lid->id)
                ->lockForUpdate()
                ->first();

            if ($lidConsent !== null) {
                $targetConsent = ContactConsent::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->where('contact_id', $target->id)
                    ->lockForUpdate()
                    ->first();

                if ($targetConsent === null) {
                    $lidConsent->update(['contact_id' => $target->id]);
                    $targetConsent = $lidConsent;
                } else {
                    ConsentHistory::query()
                        ->where('contact_consent_id', $lidConsent->id)
                        ->update(['contact_consent_id' => $targetConsent->id]);

                    if ($lidConsent->status === ContactConsent::STATUS_OPTED_OUT && $targetConsent->status !== ContactConsent::STATUS_OPTED_OUT) {
                        $prev = $targetConsent->status;
                        $targetConsent->update([
                            'status' => ContactConsent::STATUS_OPTED_OUT,
                            'source' => $lidConsent->source,
                            'revoked_at' => $lidConsent->revoked_at ?? now('UTC'),
                            'updated_by_user_id' => $actor->id,
                        ]);
                        ConsentHistory::create([
                            'contact_consent_id' => $targetConsent->id,
                            'previous_status' => $prev,
                            'new_status' => ContactConsent::STATUS_OPTED_OUT,
                            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
                            'actor_user_id' => $actor->id,
                            'note' => "Penggabungan kontak @lid (#{$lid->id}) mempertahankan status Opt-Out.",
                            'created_at' => now('UTC'),
                        ]);
                    } elseif ($lidConsent->status === ContactConsent::STATUS_OPTED_IN && $targetConsent->status === ContactConsent::STATUS_UNKNOWN) {
                        $targetConsent->update([
                            'status' => ContactConsent::STATUS_OPTED_IN,
                            'source' => $lidConsent->source,
                            'consented_at' => $lidConsent->consented_at ?? now('UTC'),
                            'updated_by_user_id' => $actor->id,
                        ]);
                        ConsentHistory::create([
                            'contact_consent_id' => $targetConsent->id,
                            'previous_status' => ContactConsent::STATUS_UNKNOWN,
                            'new_status' => ContactConsent::STATUS_OPTED_IN,
                            'source' => ContactConsent::SOURCE_MANUAL_DASHBOARD,
                            'actor_user_id' => $actor->id,
                            'note' => "Penggabungan kontak @lid (#{$lid->id}) membawa status Opt-In.",
                            'created_at' => now('UTC'),
                        ]);
                    }
                    $lidConsent->delete();
                }
            }

            // Merge conversation & messages
            $lidConv = Conversation::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('contact_id', $lid->id)
                ->lockForUpdate()
                ->first();

            if ($lidConv !== null) {
                $targetConv = Conversation::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->where('contact_id', $target->id)
                    ->lockForUpdate()
                    ->first();

                if ($targetConv === null) {
                    $lidConv->update(['contact_id' => $target->id]);
                } else {
                    Message::query()
                        ->where('conversation_id', $lidConv->id)
                        ->update(['conversation_id' => $targetConv->id]);

                    $convUpdate = ['unread_count' => $targetConv->unread_count + $lidConv->unread_count];
                    if ($lidConv->last_message_at !== null && ($targetConv->last_message_at === null || $lidConv->last_message_at->greaterThan($targetConv->last_message_at))) {
                        $convUpdate['last_message_at'] = $lidConv->last_message_at;
                        $convUpdate['last_message_preview'] = $lidConv->last_message_preview;
                    }
                    $targetConv->update($convUpdate);
                    $lidConv->delete();
                }
            }

            // Reassign non-duplicate campaign recipients BEFORE checking opt-out cancellation
            $lidRecipients = CampaignRecipient::query()->where('contact_id', $lid->id)->get();
            foreach ($lidRecipients as $rec) {
                $exists = CampaignRecipient::query()
                    ->where('campaign_id', $rec->campaign_id)
                    ->where('contact_id', $target->id)
                    ->exists();
                if (! $exists) {
                    $rec->update(['contact_id' => $target->id]);
                } else {
                    $rec->delete();
                }
            }

            // Ensure any pending/paused recipients (including newly reassigned @lid ones) are cancelled if merged contact is opted_out
            $finalConsentStatus = ContactConsent::query()
                ->where('whatsapp_account_id', $account->id)
                ->where('contact_id', $target->id)
                ->value('status');
            if ($finalConsentStatus === ContactConsent::STATUS_OPTED_OUT) {
                $this->cancelActiveCampaignRecipients($account->id, $target->id);
            }

            $mergedLidId = $lid->id;
            $lid->delete();

            AuditLog::create([
                'actor_user_id' => $actor->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'contact.lid_merged',
                'subject_type' => Contact::class,
                'subject_id' => $target->id,
                'metadata' => ['merged_lid_contact_id' => $mergedLidId],
                'ip_address' => $ipAddress,
                'created_at' => now('UTC'),
            ]);

            return $target->fresh(['consent']);
        });
    }

    private function cancelActiveCampaignRecipients(int $accountId, int $contactId): void
    {
        CampaignRecipient::query()
            ->where('contact_id', $contactId)
            ->whereIn('status', [CampaignRecipient::STATUS_PENDING, CampaignRecipient::STATUS_PAUSED])
            ->whereHas('campaign', static fn ($q) => $q->where('whatsapp_account_id', $accountId))
            ->update([
                'status' => CampaignRecipient::STATUS_SKIPPED_OR_CANCELLED,
                'skip_or_fail_reason' => 'opted_out',
                'updated_at' => now('UTC'),
            ]);
    }
}

<?php

namespace App\Domains\Inbox\Services;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Models\Contact;
use App\Models\WhatsappAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

class ContactResolverService
{
    public function __construct(
        private readonly WahaGatewayInterface $gateway,
    ) {}

    public function resolveForEvent(WhatsappAccount $account, NormalizedWahaEvent $event): Contact
    {
        $chatId = (string) $event->externalChatId;

        $existing = Contact::query()
            ->where('whatsapp_account_id', $account->id)
            ->where(function ($query) use ($chatId, $event): void {
                $query->where('external_chat_id', $chatId);
                if ($event->externalLid !== null) {
                    $query->orWhere('external_lid', $event->externalLid);
                }
                if ($event->phoneE164 !== null) {
                    $query->orWhere('phone_e164', $event->phoneE164);
                }
            })
            ->first();

        if ($existing !== null) {
            $updates = [];
            if ($event->externalLid !== null && $existing->external_lid === null) {
                $updates['external_lid'] = $event->externalLid;
            }
            if ($event->phoneE164 !== null && $existing->phone_e164 === null) {
                $updates['phone_e164'] = $event->phoneE164;
                $updates['identity_needs_review'] = false;
            }
            if (! $event->fromMe) {
                $updates['last_inbound_at'] = $event->providerTimestampUtc;
            }
            if ($updates !== []) {
                $existing->update($updates);
            }

            return $existing->refresh();
        }

        $resolvedPhone = $event->phoneE164;
        $needsReview = false;

        if ($event->externalLid !== null && $resolvedPhone === null) {
            try {
                $resolved = $this->gateway->resolveLid($account->waha_session_name, $event->externalLid);
                $resolvedPhone = $resolved?->phoneE164;
            } catch (Throwable) {
                $resolvedPhone = null;
            }

            if ($resolvedPhone !== null) {
                $byPhone = Contact::query()
                    ->where('whatsapp_account_id', $account->id)
                    ->where('phone_e164', $resolvedPhone)
                    ->first();

                if ($byPhone !== null) {
                    $byPhone->update([
                        'external_lid' => $event->externalLid,
                        'identity_needs_review' => false,
                        'last_inbound_at' => $event->fromMe ? $byPhone->last_inbound_at : $event->providerTimestampUtc,
                    ]);

                    return $byPhone->refresh();
                }
            } else {
                $needsReview = true;
            }
        }

        try {
            return Contact::create([
                'whatsapp_account_id' => $account->id,
                'external_chat_id' => $chatId,
                'external_lid' => $event->externalLid,
                'phone_e164' => $resolvedPhone,
                'identity_needs_review' => $needsReview,
                'tags' => [],
                'last_inbound_at' => $event->fromMe ? null : $event->providerTimestampUtc,
            ]);
        } catch (UniqueConstraintViolationException) {
            return Contact::query()
                ->where('whatsapp_account_id', $account->id)
                ->where(function ($query) use ($chatId, $resolvedPhone): void {
                    $query->where('external_chat_id', $chatId);
                    if ($resolvedPhone !== null) {
                        $query->orWhere('phone_e164', $resolvedPhone);
                    }
                })
                ->firstOrFail();
        }
    }
}

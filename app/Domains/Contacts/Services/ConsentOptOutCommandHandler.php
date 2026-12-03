<?php

namespace App\Domains\Contacts\Services;

use App\Domains\Automation\Contracts\OptOutCommandHandlerInterface;
use App\Models\Contact;
use App\Models\Message;
use App\Models\WhatsappAccount;

class ConsentOptOutCommandHandler implements OptOutCommandHandlerInterface
{
    public function __construct(
        private readonly ConsentService $consentService,
    ) {}

    public function handleOptOut(WhatsappAccount $account, Contact $contact, Message $inboundMessage): ?string
    {
        $transitioned = $this->consentService->recordOptOut(
            account: $account,
            contact: $contact,
            triggerMessage: $inboundMessage,
        );

        if (! $transitioned) {
            return null;
        }

        return 'Baik, nomor Anda telah berhenti menerima pesan promosi dari kami. Terima kasih.';
    }
}

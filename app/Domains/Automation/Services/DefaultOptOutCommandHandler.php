<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Contracts\OptOutCommandHandlerInterface;
use App\Models\Contact;
use App\Models\Message;
use App\Models\WhatsappAccount;

class DefaultOptOutCommandHandler implements OptOutCommandHandlerInterface
{
    public function handleOptOut(WhatsappAccount $account, Contact $contact, Message $inboundMessage): ?string
    {
        // Tahap 4 replaces this binding with full contact_consents + consent_histories + campaign recipient cancellation.
        return 'Permintaan berhenti menerima pesan promosi telah kami catat. Anda tetap dapat menghubungi kami untuk layanan chat.';
    }
}

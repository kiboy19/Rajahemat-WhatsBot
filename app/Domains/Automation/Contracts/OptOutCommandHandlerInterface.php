<?php

namespace App\Domains\Automation\Contracts;

use App\Models\Contact;
use App\Models\Message;
use App\Models\WhatsappAccount;

interface OptOutCommandHandlerInterface
{
    /**
     * Record opt-out for the given contact on this WhatsApp account.
     * Return a concise 1-time confirmation message if status transitioned to opted_out, or null if already opted_out.
     */
    public function handleOptOut(WhatsappAccount $account, Contact $contact, Message $inboundMessage): ?string;
}

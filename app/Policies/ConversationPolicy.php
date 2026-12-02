<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;

class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): bool
    {
        return $user->canAccessWhatsappAccount($conversation->whatsapp_account_id);
    }

    public function takeover(User $user, Conversation $conversation): bool
    {
        return $user->canAccessWhatsappAccount($conversation->whatsapp_account_id);
    }

    public function reply(User $user, Conversation $conversation): bool
    {
        return $user->canAccessWhatsappAccount($conversation->whatsapp_account_id);
    }

    public function releaseToBot(User $user, Conversation $conversation): bool
    {
        return $user->canAccessWhatsappAccount($conversation->whatsapp_account_id);
    }
}

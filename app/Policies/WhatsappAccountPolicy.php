<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WhatsappAccount;

class WhatsappAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function manage(User $user, ?WhatsappAccount $account = null): bool
    {
        return $user->is_active && $user->isOwner();
    }

    public function viewQr(User $user, WhatsappAccount $account): bool
    {
        return $user->is_active && $user->isOwner();
    }

    public function verify(User $user, WhatsappAccount $account): bool
    {
        return $user->is_active && $user->isOwner();
    }

    public function assignAdmins(User $user, WhatsappAccount $account): bool
    {
        return $user->is_active && $user->isOwner();
    }

    public function accessInbox(User $user, WhatsappAccount $account): bool
    {
        return $user->canAccessWhatsappAccount($account);
    }
}

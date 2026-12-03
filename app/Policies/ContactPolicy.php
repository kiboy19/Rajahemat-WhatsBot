<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;

class ContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->isOwner();
    }

    public function manage(User $user, ?Contact $contact = null): bool
    {
        return $user->is_active && $user->isOwner();
    }
}

<?php

namespace App\Policies;

use App\Models\Campaign;
use App\Models\User;

class CampaignPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->isOwner();
    }

    public function manage(User $user, ?Campaign $campaign = null): bool
    {
        return $user->is_active && $user->isOwner();
    }
}

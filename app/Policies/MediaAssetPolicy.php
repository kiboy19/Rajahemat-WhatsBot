<?php

namespace App\Policies;

use App\Models\MediaAsset;
use App\Models\Message;
use App\Models\User;

class MediaAssetPolicy
{
    public function view(User $user, MediaAsset $mediaAsset): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($user->isOwner()) {
            return true;
        }

        $assignedIds = $user->assignedWhatsappAccounts()->pluck('whatsapp_accounts.id');
        if ($assignedIds->isEmpty()) {
            return false;
        }

        return Message::query()
            ->where('media_asset_id', $mediaAsset->id)
            ->whereIn('whatsapp_account_id', $assignedIds)
            ->exists();
    }
}

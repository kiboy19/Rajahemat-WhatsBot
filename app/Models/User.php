<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_ADMIN = 'admin';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function assignedWhatsappAccounts(): BelongsToMany
    {
        return $this->belongsToMany(WhatsappAccount::class, 'whatsapp_account_user')
            ->withPivot('created_at');
    }

    public function canAccessWhatsappAccount(WhatsappAccount|int $account): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isOwner()) {
            return true;
        }

        $accountId = $account instanceof WhatsappAccount ? $account->id : $account;

        return $this->assignedWhatsappAccounts()
            ->where('whatsapp_accounts.id', $accountId)
            ->exists();
    }
}

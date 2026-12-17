<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contact extends Model
{
    protected $fillable = [
        'whatsapp_account_id',
        'external_chat_id',
        'external_lid',
        'phone_e164',
        'identity_needs_review',
        'display_name',
        'tags',
        'last_inbound_at',
    ];

    protected function casts(): array
    {
        return [
            'identity_needs_review' => 'boolean',
            'tags' => 'array',
            'last_inbound_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function consent(): HasOne
    {
        return $this->hasOne(ContactConsent::class);
    }

    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    public function contactGroups(): BelongsToMany
    {
        return $this->belongsToMany(ContactGroup::class, 'contact_group_members')
            ->withPivot('added_at');
    }
}

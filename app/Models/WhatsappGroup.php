<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappGroup extends Model
{
    protected $fillable = [
        'whatsapp_account_id',
        'group_jid',
        'subject',
        'is_announce',
        'is_member',
        'tags',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'is_announce' => 'boolean',
            'is_member' => 'boolean',
            'tags' => 'array',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }
}

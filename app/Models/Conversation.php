<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    public const MODE_BOT = 'bot';
    public const MODE_ADMIN = 'admin';

    protected $fillable = [
        'whatsapp_account_id',
        'contact_id',
        'mode',
        'mode_version',
        'assigned_admin_id',
        'current_menu_node_id',
        'last_closed_notice_key',
        'consecutive_fallback_count',
        'last_fallback_at',
        'last_message_at',
        'last_message_preview',
        'unread_count',
    ];

    protected function casts(): array
    {
        return [
            'mode_version' => 'integer',
            'current_menu_node_id' => 'integer',
            'consecutive_fallback_count' => 'integer',
            'unread_count' => 'integer',
            'last_fallback_at' => 'immutable_datetime',
            'last_message_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_admin_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}

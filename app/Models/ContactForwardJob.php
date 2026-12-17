<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContactForwardJob extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const SOURCE_PROMO_STUDIO = 'promo_studio';
    public const SOURCE_INBOX = 'inbox';
    public const SOURCE_WAHA_CHAT = 'waha_chat';

    public const MODE_SINGLE_RANDOM = 'single_random';
    public const MODE_MULTI_SESSION_RANDOM = 'multi_session_random';

    public const SCHEDULE_MODES = [
        self::MODE_SINGLE_RANDOM,
        self::MODE_MULTI_SESSION_RANDOM,
    ];

    protected $fillable = [
        'whatsapp_account_id',
        'name',
        'status',
        'source_type',
        'source_chat_id',
        'source_provider_message_id',
        'source_preview',
        'source_has_media',
        'source_sender_label',
        'contact_group_ids',
        'target_contact_ids',
        'schedule_mode',
        'schedule_config',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'source_has_media' => 'boolean',
            'contact_group_ids' => 'array',
            'target_contact_ids' => 'array',
            'schedule_config' => 'array',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ContactForwardRun::class)->orderBy('session_number')->orderBy('id');
    }
}

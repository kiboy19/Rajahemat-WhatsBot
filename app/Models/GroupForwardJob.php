<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GroupForwardJob extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const SOURCE_INBOX = 'inbox';
    public const SOURCE_WAHA_CHAT = 'waha_chat';
    public const SOURCE_PROMO_STUDIO = 'promo_studio';

    public const MODE_NOW = 'now';
    public const MODE_MULTI_ONCE = 'multi_once';
    public const MODE_RECURRING = 'recurring';

    public const SCHEDULE_MODES = [
        self::MODE_NOW,
        self::MODE_MULTI_ONCE,
        self::MODE_RECURRING,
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
        'target_group_jids',
        'schedule_mode',
        'recurrence_config',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'source_has_media' => 'boolean',
            'target_group_jids' => 'array',
            'recurrence_config' => 'array',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(GroupForwardRun::class)->orderBy('scheduled_at')->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

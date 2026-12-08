<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GroupJoinBatch extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'whatsapp_account_id',
        'name',
        'status',
        'auto_tags',
        'delay_min_sec',
        'delay_max_sec',
        'batch_size',
        'batch_cooldown_min_sec',
        'batch_cooldown_max_sec',
        'batch_processed_count',
        'consecutive_failures',
        'next_dispatch_at',
        'status_note',
        'paused_reason',
        'total_links',
        'started_at',
        'finished_at',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'auto_tags' => 'array',
            'delay_min_sec' => 'integer',
            'delay_max_sec' => 'integer',
            'batch_size' => 'integer',
            'batch_cooldown_min_sec' => 'integer',
            'batch_cooldown_max_sec' => 'integer',
            'batch_processed_count' => 'integer',
            'consecutive_failures' => 'integer',
            'next_dispatch_at' => 'immutable_datetime',
            'total_links' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GroupJoinItem::class)->orderBy('id');
    }
}

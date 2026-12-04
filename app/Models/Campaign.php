<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Campaign extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    public const CONTENT_TEXT = 'text';
    public const CONTENT_IMAGE = 'image';

    public const CONTENT_TYPES = [
        self::CONTENT_TEXT,
        self::CONTENT_IMAGE,
    ];

    protected $fillable = [
        'whatsapp_account_id',
        'name',
        'status',
        'content_type',
        'body_snapshot',
        'media_asset_id',
        'content_fingerprint',
        'append_opt_out_footer',
        'audience_filter_snapshot',
        'scheduled_at',
        'expires_at',
        'confirmed_at',
        'started_at',
        'next_dispatch_at',
        'finished_at',
        'created_by_user_id',
        'confirmed_by_user_id',
        'paused_reason',
        'pacing_status_note',
        'batch_sent_count',
        'consecutive_failures',
        'circuit_breaker_reset_at',
        'total_recipients',
    ];

    protected function casts(): array
    {
        return [
            'audience_filter_snapshot' => 'array',
            'append_opt_out_footer' => 'boolean',
            'scheduled_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'next_dispatch_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'circuit_breaker_reset_at' => 'immutable_datetime',
            'batch_sent_count' => 'integer',
            'consecutive_failures' => 'integer',
            'total_recipients' => 'integer',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }
}

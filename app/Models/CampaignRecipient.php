<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CampaignRecipient extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_NEEDS_REVIEW = 'needs_review';
    public const STATUS_SKIPPED_OR_CANCELLED = 'skipped_or_cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAUSED,
        self::STATUS_PROCESSING,
        self::STATUS_SUBMITTED,
        self::STATUS_CONFIRMED,
        self::STATUS_FAILED,
        self::STATUS_NEEDS_REVIEW,
        self::STATUS_SKIPPED_OR_CANCELLED,
    ];

    protected $fillable = [
        'campaign_id',
        'contact_id',
        'target_chat_id_snapshot',
        'status',
        'skip_or_fail_reason',
        'provider_message_id',
        'ack_level',
        'attempt_count',
        'claimed_at',
        'submitted_at',
        'confirmed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'ack_level' => 'integer',
            'attempt_count' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}

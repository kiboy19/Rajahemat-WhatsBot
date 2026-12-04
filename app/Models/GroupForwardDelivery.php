<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupForwardDelivery extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_NEEDS_REVIEW = 'needs_review';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_SKIPPED = 'skipped';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SUBMITTED,
        self::STATUS_CONFIRMED,
        self::STATUS_FAILED,
        self::STATUS_NEEDS_REVIEW,
        self::STATUS_PAUSED,
        self::STATUS_SKIPPED,
    ];

    protected $fillable = [
        'group_forward_run_id',
        'whatsapp_account_id',
        'group_jid',
        'group_subject_snapshot',
        'status',
        'provider_message_id',
        'ack_level',
        'attempt_count',
        'claimed_at',
        'submitted_at',
        'confirmed_at',
        'skip_or_fail_reason',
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

    public function run(): BelongsTo
    {
        return $this->belongsTo(GroupForwardRun::class, 'group_forward_run_id');
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }
}

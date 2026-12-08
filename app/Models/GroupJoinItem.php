<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupJoinItem extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_JOINED = 'joined';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_ALREADY_MEMBER = 'already_member';
    public const STATUS_INVALID_OR_EXPIRED = 'invalid_or_expired';
    public const STATUS_FAILED = 'failed';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'group_join_batch_id',
        'whatsapp_account_id',
        'invite_code',
        'invite_url',
        'status',
        'joined_group_jid',
        'group_subject',
        'attempt_count',
        'claimed_at',
        'processed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(GroupJoinBatch::class, 'group_join_batch_id');
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookEvent extends Model
{
    public const STATUS_RECEIVED = 'received';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_IGNORED = 'ignored';
    public const STATUS_IGNORED_IDENTITY_MISMATCH = 'ignored_identity_mismatch';
    public const STATUS_DEFERRED_ACK = 'deferred_ack';
    public const STATUS_FAILED = 'failed';

    public $timestamps = false;

    protected $fillable = [
        'whatsapp_account_id',
        'waha_session_name',
        'event_type',
        'dedup_key',
        'payload_meta',
        'processing_status',
        'received_at',
        'processed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'payload_meta' => 'array',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }
}

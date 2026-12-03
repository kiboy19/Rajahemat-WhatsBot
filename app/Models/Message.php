<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    public const DIRECTION_INBOUND = 'inbound';
    public const DIRECTION_OUTBOUND = 'outbound';

    public const SENDER_CUSTOMER = 'customer';
    public const SENDER_BOT = 'bot';
    public const SENDER_ADMIN = 'admin';
    public const SENDER_CAMPAIGN = 'campaign';
    public const SENDER_SYSTEM_EXTERNAL = 'system_external';

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_SERVER_ACK = 'server_ack';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_READ = 'read';
    public const STATUS_FAILED = 'failed';
    public const STATUS_NEEDS_REVIEW = 'needs_review';
    public const STATUS_CANCELLED = 'cancelled';

    public $timestamps = false;

    protected $fillable = [
        'conversation_id',
        'whatsapp_account_id',
        'direction',
        'sender_type',
        'sender_user_id',
        'campaign_recipient_id',
        'body',
        'media_asset_id',
        'media_placeholder',
        'provider_message_id',
        'delivery_status',
        'ack_level',
        'provider_timestamp',
        'error_code',
        'error_message',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'ack_level' => 'integer',
            'provider_timestamp' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class);
    }

    public function campaignRecipient(): BelongsTo
    {
        return $this->belongsTo(CampaignRecipient::class);
    }
}

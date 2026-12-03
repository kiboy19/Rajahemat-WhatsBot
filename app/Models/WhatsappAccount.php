<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsappAccount extends Model
{
    public const STATUS_DISCONNECTED = 'disconnected';
    public const STATUS_STARTING = 'starting';
    public const STATUS_SCAN_QR = 'scan_qr';
    public const STATUS_WORKING = 'working';
    public const STATUS_IDENTITY_MISMATCH = 'identity_mismatch';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'label',
        'waha_session_name',
        'expected_phone_e164',
        'connected_phone_e164',
        'connected_wa_id',
        'connection_status',
        'requires_manual_verification',
        'timezone',
        'closed_message_template',
        'fallback_message_template',
        'admin_handoff_message',
        'stale_message_minutes',
        'fallback_repeat_limit',
        'broadcast_delay_min_sec',
        'broadcast_delay_max_sec',
        'active_config_snapshot_id',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'requires_manual_verification' => 'boolean',
            'stale_message_minutes' => 'integer',
            'fallback_repeat_limit' => 'integer',
            'broadcast_delay_min_sec' => 'integer',
            'broadcast_delay_max_sec' => 'integer',
            'last_seen_at' => 'immutable_datetime',
        ];
    }

    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function assignedAdmins(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'whatsapp_account_user')
            ->withPivot('created_at');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function activeConfigSnapshot(): BelongsTo
    {
        return $this->belongsTo(AccountConfigSnapshot::class, 'active_config_snapshot_id');
    }

    public function configSnapshots(): HasMany
    {
        return $this->hasMany(AccountConfigSnapshot::class);
    }

    public function businessHours(): HasMany
    {
        return $this->hasMany(BusinessHour::class);
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class);
    }

    public function catalogItems(): HasMany
    {
        return $this->hasMany(CatalogItem::class);
    }

    public function menuNodes(): HasMany
    {
        return $this->hasMany(MenuNode::class);
    }

    public function keywordRules(): HasMany
    {
        return $this->hasMany(KeywordRule::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function contactConsents(): HasMany
    {
        return $this->hasMany(ContactConsent::class);
    }

    public function canSendOutbound(): bool
    {
        return $this->connection_status === self::STATUS_WORKING
            && ! $this->requires_manual_verification;
    }
}

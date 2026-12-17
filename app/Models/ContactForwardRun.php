<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContactForwardRun extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_COMPLETED_WITH_ERRORS = 'completed_with_errors';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'contact_forward_job_id',
        'whatsapp_account_id',
        'session_number',
        'scheduled_at',
        'expires_at',
        'status',
        'next_dispatch_at',
        'pacing_status_note',
        'consecutive_failures',
        'circuit_breaker_reset_at',
        'paused_reason',
        'total_contacts',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'session_number' => 'integer',
            'scheduled_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'next_dispatch_at' => 'immutable_datetime',
            'circuit_breaker_reset_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'consecutive_failures' => 'integer',
            'total_contacts' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(ContactForwardJob::class, 'contact_forward_job_id');
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(ContactForwardDelivery::class)->orderBy('scheduled_at')->orderBy('id');
    }
}

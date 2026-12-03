<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContactConsent extends Model
{
    public const STATUS_OPTED_IN = 'opted_in';
    public const STATUS_OPTED_OUT = 'opted_out';
    public const STATUS_UNKNOWN = 'unknown';

    public const STATUSES = [
        self::STATUS_OPTED_IN,
        self::STATUS_OPTED_OUT,
        self::STATUS_UNKNOWN,
    ];

    public const SOURCE_MANUAL_DASHBOARD = 'manual_dashboard';
    public const SOURCE_CSV_IMPORT = 'csv_import';
    public const SOURCE_WAHA_SYNC = 'waha_sync';
    public const SOURCE_INBOUND_OPT_OUT = 'inbound_opt_out';
    public const SOURCE_CUSTOMER_REQUEST = 'customer_request';

    protected $fillable = [
        'whatsapp_account_id',
        'contact_id',
        'status',
        'source',
        'consented_at',
        'revoked_at',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'consented_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(ConsentHistory::class)->orderByDesc('created_at')->orderByDesc('id');
    }
}

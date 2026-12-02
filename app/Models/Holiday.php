<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Holiday extends Model
{
    protected $fillable = [
        'whatsapp_account_id',
        'holiday_date',
        'name',
        'custom_message',
        'reopen_date',
        'reopen_note',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'holiday_date' => 'immutable_date',
            'reopen_date' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }
}

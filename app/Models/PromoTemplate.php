<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromoTemplate extends Model
{
    protected $fillable = [
        'whatsapp_account_id',
        'name',
        'title',
        'auto_timestamp',
        'product_title',
        'product_subtitle',
        'price_tiers',
        'products',
        'usdt_rate_idr',
        'auto_convert_usdt',
        'highlights',
        'cta_heading',
        'cta_links',
        'custom_caption',
        'banner_media_asset_id',
        'last_staged_phone',
        'last_staged_chat_id',
        'last_staged_provider_message_id',
        'last_staged_at',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'auto_timestamp' => 'boolean',
            'price_tiers' => 'array',
            'products' => 'array',
            'usdt_rate_idr' => 'integer',
            'auto_convert_usdt' => 'boolean',
            'cta_links' => 'array',
            'last_staged_at' => 'immutable_datetime',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function bannerMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'banner_media_asset_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

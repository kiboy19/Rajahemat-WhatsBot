<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuNode extends Model
{
    public const ACTION_SUBMENU = 'submenu';
    public const ACTION_SHOW_CATALOG_CATEGORY = 'show_catalog_category';
    public const ACTION_SHOW_CATALOG_ITEM = 'show_catalog_item';
    public const ACTION_STATIC_REPLY = 'static_reply';
    public const ACTION_HANDOFF_ADMIN = 'handoff_admin';

    public const ACTIONS = [
        self::ACTION_SUBMENU,
        self::ACTION_SHOW_CATALOG_CATEGORY,
        self::ACTION_SHOW_CATALOG_ITEM,
        self::ACTION_STATIC_REPLY,
        self::ACTION_HANDOFF_ADMIN,
    ];

    protected $fillable = [
        'whatsapp_account_id',
        'parent_id',
        'option_key',
        'title',
        'body_template',
        'action_type',
        'target_catalog_item_id',
        'target_category',
        'sort_order',
        'is_root',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_root' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function targetCatalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'target_catalog_item_id');
    }
}

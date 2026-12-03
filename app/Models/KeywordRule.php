<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KeywordRule extends Model
{
    public const MATCH_EXACT = 'exact';
    public const MATCH_CONTAINS = 'contains';

    public const ACTION_STATIC_REPLY = 'static_reply';
    public const ACTION_OPEN_MENU_NODE = 'open_menu_node';
    public const ACTION_SHOW_CATALOG_ITEM = 'show_catalog_item';
    public const ACTION_SHOW_CATALOG_CATEGORY = 'show_catalog_category';
    public const ACTION_HANDOFF_ADMIN = 'handoff_admin';

    public const ACTIONS = [
        self::ACTION_STATIC_REPLY,
        self::ACTION_OPEN_MENU_NODE,
        self::ACTION_SHOW_CATALOG_ITEM,
        self::ACTION_SHOW_CATALOG_CATEGORY,
        self::ACTION_HANDOFF_ADMIN,
    ];

    protected $fillable = [
        'whatsapp_account_id',
        'normalized_keyword',
        'match_type',
        'priority',
        'action_type',
        'response_text',
        'target_menu_node_id',
        'target_catalog_item_id',
        'target_category',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function whatsappAccount(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class);
    }

    public function targetMenuNode(): BelongsTo
    {
        return $this->belongsTo(MenuNode::class, 'target_menu_node_id');
    }

    public function targetCatalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'target_catalog_item_id');
    }

    public static function normalize(string $raw): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw));

        return mb_strtolower((string) $collapsed);
    }
}

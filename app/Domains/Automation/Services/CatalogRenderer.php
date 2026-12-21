<?php

namespace App\Domains\Automation\Services;

use App\Models\CatalogItem;
use App\Models\WhatsappAccount;

class CatalogRenderer
{
    public const NAV_FOOTER = 'Ketik 0 / KEMBALI untuk menu sebelumnya · MENU untuk awal · ADMIN untuk bantuan';

    public function renderCategory(WhatsappAccount $account, string $category): string
    {
        $items = CatalogItem::query()
            ->where('whatsapp_account_id', $account->id)
            ->where('category', $category)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return "Informasi produk pada kategori *{$category}* sedang tidak tersedia.\n\n".self::NAV_FOOTER;
        }

        $lines = ["*Kategori: {$category}*", ''];
        foreach ($items as $idx => $item) {
            $num = $idx + 1;
            $lines[] = "{$num}. *{$item->name}*";
            foreach (preg_split('/\r\n|\r|\n/', (string) $item->short_description) ?: [] as $descLine) {
                $trimmedLine = trim($descLine);
                if ($trimmedLine !== '') {
                    $lines[] = "   {$trimmedLine}";
                }
            }
            if (! empty($item->product_url)) {
                $lines[] = "   Tautan: {$item->product_url}";
            }
            $lines[] = '';
        }

        $lines[] = self::NAV_FOOTER;

        return implode("\n", $lines);
    }

    public function renderItem(WhatsappAccount $account, int $catalogItemId): string
    {
        $item = CatalogItem::query()
            ->where('whatsapp_account_id', $account->id)
            ->whereKey($catalogItemId)
            ->where('is_active', true)
            ->first();

        if ($item === null) {
            return "Informasi produk ini sedang tidak tersedia.\n\n".self::NAV_FOOTER;
        }

        $lines = [
            "*{$item->name}*",
            $item->short_description,
        ];

        if (! empty($item->product_url)) {
            $lines[] = "Tautan: {$item->product_url}";
        }

        $lines[] = '';
        $lines[] = self::NAV_FOOTER;

        return implode("\n", $lines);
    }
}

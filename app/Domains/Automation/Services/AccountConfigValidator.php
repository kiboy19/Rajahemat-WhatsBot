<?php

namespace App\Domains\Automation\Services;

use App\Models\CatalogItem;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\WhatsappAccount;

class AccountConfigValidator
{
    public const RESERVED_COMMANDS = [
        'stop',
        'berhenti',
        'unsub',
        'unsubscribe',
        'menu',
        'utama',
        'kembali',
        'admin',
        'cs',
        'bantuan admin',
        '0',
    ];

    /**
     * @return list<string>
     */
    public function validate(WhatsappAccount $account): array
    {
        $errors = [];

        $errors = [
            ...$errors,
            ...$this->validateBusinessHours($account),
            ...$this->validateMenuNodes($account),
            ...$this->validateKeywordRules($account),
        ];

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateBusinessHours(WhatsappAccount $account): array
    {
        $errors = [];
        $shifts = $account->businessHours()
            ->where('is_active', true)
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();

        if ($shifts->isEmpty()) {
            return ['Jadwal operasional wajib memiliki minimal 1 shift jam buka aktif.'];
        }

        $byDay = [];
        foreach ($shifts as $shift) {
            $startSec = $this->parseTimeSeconds($shift->start_time);
            $endSec = $this->parseTimeSeconds($shift->end_time);

            if ($startSec === null || $endSec === null || $startSec >= $endSec || $endSec > 86400) {
                $errors[] = "Rentang jam kerja tidak valid pada hari {$shift->day_of_week} ({$shift->start_time} - {$shift->end_time}).";
                continue;
            }

            $byDay[$shift->day_of_week][] = [
                'start' => $startSec,
                'end' => $endSec,
                'label' => "{$shift->start_time}-{$shift->end_time}",
            ];
        }

        foreach ($byDay as $day => $ranges) {
            usort($ranges, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            $maxEnd = $ranges[0]['end'];
            $maxEndLabel = $ranges[0]['label'];
            for ($i = 1; $i < count($ranges); $i++) {
                if ($ranges[$i]['start'] < $maxEnd) {
                    $errors[] = "Konflik jadwal: shift jam kerja tumpang tindih pada hari {$day} ({$maxEndLabel} dan {$ranges[$i]['label']}).";
                }
                if ($ranges[$i]['end'] > $maxEnd) {
                    $maxEnd = $ranges[$i]['end'];
                    $maxEndLabel = $ranges[$i]['label'];
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateMenuNodes(WhatsappAccount $account): array
    {
        $errors = [];
        $nodes = $account->menuNodes()->where('is_active', true)->get();
        $nodesById = $nodes->keyBy('id');

        $roots = $nodes->where('is_root', true);
        if ($roots->count() !== 1) {
            $errors[] = 'Konfigurasi menu wajib memiliki tepat 1 menu utama (root) aktif.';
        }

        $activeCatalogIds = CatalogItem::query()
            ->where('whatsapp_account_id', $account->id)
            ->where('is_active', true)
            ->pluck('id')
            ->flip()
            ->all();

        $seenOptionKeys = [];
        $cycleReported = false;

        foreach ($nodes as $node) {
            if (! $node->is_root) {
                $parent = $node->parent_id !== null ? $nodesById->get($node->parent_id) : null;
                if ($parent === null) {
                    $errors[] = "Menu '{$node->title}' tidak memiliki menu induk aktif yang valid.";
                } elseif ($parent->action_type !== MenuNode::ACTION_SUBMENU) {
                    $errors[] = "Menu '{$node->title}' menunjuk induk '{$parent->title}' yang bukan bertipe submenu.";
                }

                $optionKey = trim((string) $node->option_key);
                $normalizedOptionKey = KeywordRule::normalize($optionKey);
                if ($optionKey === '') {
                    $errors[] = "Menu '{$node->title}' wajib memiliki kode pilihan (option_key).";
                } elseif (in_array($normalizedOptionKey, self::RESERVED_COMMANDS, true)) {
                    $errors[] = "Kode pilihan '{$optionKey}' pada menu '{$node->title}' dicadangkan untuk perintah sistem wajib.";
                } else {
                    $groupKey = ($node->parent_id ?? 0).'|'.$normalizedOptionKey;
                    if (isset($seenOptionKeys[$groupKey])) {
                        $errors[] = "Konflik menu: kode pilihan '{$optionKey}' ganda di bawah induk yang sama.";
                    }
                    $seenOptionKeys[$groupKey] = true;
                }
            }

            // Detect circular parent chain
            $visited = [$node->id => true];
            $cursor = $node->parent_id;
            while ($cursor !== null && $nodesById->has($cursor)) {
                if (isset($visited[$cursor])) {
                    if (! $cycleReported) {
                        $errors[] = "Konflik menu: terdeteksi siklus referensi induk pada node '{$node->title}'.";
                        $cycleReported = true;
                    }
                    break;
                }
                $visited[$cursor] = true;
                $cursor = $nodesById->get($cursor)->parent_id;
            }

            if ($node->action_type === MenuNode::ACTION_SHOW_CATALOG_ITEM) {
                if ($node->target_catalog_item_id === null || ! isset($activeCatalogIds[$node->target_catalog_item_id])) {
                    $errors[] = "Menu '{$node->title}' menunjuk produk katalog yang terhapus atau tidak aktif.";
                }
            }

            if ($node->action_type === MenuNode::ACTION_SHOW_CATALOG_CATEGORY && trim((string) $node->target_category) === '') {
                $errors[] = "Menu '{$node->title}' wajib menentukan nama kategori katalog.";
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateKeywordRules(WhatsappAccount $account): array
    {
        $errors = [];
        $rules = $account->keywordRules()->where('is_active', true)->get();

        $activeMenuIds = $account->menuNodes()->where('is_active', true)->pluck('id')->flip()->all();
        $activeCatalogIds = CatalogItem::query()
            ->where('whatsapp_account_id', $account->id)
            ->where('is_active', true)
            ->pluck('id')
            ->flip()
            ->all();

        $seen = [];
        foreach ($rules as $rule) {
            $normalized = KeywordRule::normalize($rule->normalized_keyword);
            if ($normalized === '') {
                $errors[] = 'Terdapat aturan keyword aktif yang kosong.';
                continue;
            }

            if (in_array($normalized, self::RESERVED_COMMANDS, true)) {
                $errors[] = "Keyword '{$normalized}' menabrak perintah sistem wajib dan tidak dapat digunakan.";
            }

            $key = $normalized.'|'.$rule->match_type;
            if (isset($seen[$key])) {
                $errors[] = "Konflik keyword: kata kunci '{$normalized}' ({$rule->match_type}) ganda.";
            }
            $seen[$key] = true;

            if ($rule->action_type === KeywordRule::ACTION_OPEN_MENU_NODE) {
                if ($rule->target_menu_node_id === null || ! isset($activeMenuIds[$rule->target_menu_node_id])) {
                    $errors[] = "Keyword '{$normalized}' menunjuk node menu yang tidak aktif.";
                }
            }

            if ($rule->action_type === KeywordRule::ACTION_SHOW_CATALOG_ITEM) {
                if ($rule->target_catalog_item_id === null || ! isset($activeCatalogIds[$rule->target_catalog_item_id])) {
                    $errors[] = "Keyword '{$normalized}' menunjuk produk katalog yang tidak aktif.";
                }
            }

            if ($rule->action_type === KeywordRule::ACTION_SHOW_CATALOG_CATEGORY && trim((string) $rule->target_category) === '') {
                $errors[] = "Keyword '{$normalized}' wajib menentukan kategori katalog.";
            }

            if ($rule->action_type === KeywordRule::ACTION_STATIC_REPLY && trim((string) $rule->response_text) === '') {
                $errors[] = "Keyword '{$normalized}' bertipe balasan statis wajib memiliki teks balasan.";
            }
        }

        return $errors;
    }

    private function parseTimeSeconds(string $time): ?int
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', trim($time), $m) !== 1) {
            return null;
        }

        $h = (int) $m[1];
        $min = (int) $m[2];
        $sec = isset($m[3]) ? (int) $m[3] : 0;

        if ($h === 24 && $min === 0 && $sec === 0) {
            return 86400;
        }

        if ($h > 23 || $min > 59 || $sec > 59) {
            return null;
        }

        return ($h * 3600) + ($min * 60) + $sec;
    }
}

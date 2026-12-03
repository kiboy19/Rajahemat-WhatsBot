<?php

namespace App\Domains\Automation\Services;

use App\Models\KeywordRule;
use App\Models\WhatsappAccount;

class KeywordMatcher
{
    public function __construct(
        private readonly CatalogRenderer $catalogRenderer,
        private readonly MenuNavigator $menuNavigator,
    ) {}

    /**
     * @return ?array{reply_text: string, next_menu_node_id: ?int, handoff_admin: bool}
     */
    public function match(WhatsappAccount $account, array $snapshotPayload, string $normalizedInput): ?array
    {
        if ($normalizedInput === '') {
            return null;
        }

        $rules = is_array($snapshotPayload['keyword_rules'] ?? null) ? $snapshotPayload['keyword_rules'] : [];

        // Prioritize exact matches (by priority ASC) before contains matches (by priority ASC)
        $exactMatches = [];
        $containsMatches = [];

        foreach ($rules as $rule) {
            $kw = KeywordRule::normalize((string) ($rule['normalized_keyword'] ?? ''));
            if ($kw === '') {
                continue;
            }

            $type = (string) ($rule['match_type'] ?? KeywordRule::MATCH_EXACT);
            if ($type === KeywordRule::MATCH_EXACT && $normalizedInput === $kw) {
                $exactMatches[] = $rule;
            } elseif ($type === KeywordRule::MATCH_CONTAINS && str_contains($normalizedInput, $kw)) {
                $containsMatches[] = $rule;
            }
        }

        $sorter = static fn (array $a, array $b): int => (((int) ($a['priority'] ?? 100)) <=> ((int) ($b['priority'] ?? 100)))
            ?: (((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0)));

        usort($exactMatches, $sorter);
        usort($containsMatches, $sorter);

        $winner = $exactMatches[0] ?? $containsMatches[0] ?? null;
        if ($winner === null) {
            return null;
        }

        return $this->executeRule($account, $snapshotPayload, $winner);
    }

    /**
     * @return array{reply_text: string, next_menu_node_id: ?int, handoff_admin: bool}
     */
    private function executeRule(WhatsappAccount $account, array $snapshotPayload, array $rule): array
    {
        $action = (string) ($rule['action_type'] ?? KeywordRule::ACTION_STATIC_REPLY);

        if ($action === KeywordRule::ACTION_SHOW_CATALOG_ITEM) {
            return [
                'reply_text' => $this->catalogRenderer->renderItem($account, (int) ($rule['target_catalog_item_id'] ?? 0)),
                'next_menu_node_id' => null,
                'handoff_admin' => false,
            ];
        }

        if ($action === KeywordRule::ACTION_SHOW_CATALOG_CATEGORY) {
            return [
                'reply_text' => $this->catalogRenderer->renderCategory($account, (string) ($rule['target_category'] ?? '')),
                'next_menu_node_id' => null,
                'handoff_admin' => false,
            ];
        }

        if ($action === KeywordRule::ACTION_OPEN_MENU_NODE) {
            $allNodes = is_array($snapshotPayload['menu_nodes'] ?? null) ? $snapshotPayload['menu_nodes'] : [];
            $targetId = (int) ($rule['target_menu_node_id'] ?? 0);
            foreach ($allNodes as $node) {
                if ((int) $node['id'] === $targetId) {
                    return [
                        'reply_text' => $this->menuNavigator->renderSubmenu($node, $allNodes),
                        'next_menu_node_id' => $targetId,
                        'handoff_admin' => false,
                    ];
                }
            }
        }

        if ($action === KeywordRule::ACTION_HANDOFF_ADMIN) {
            return [
                'reply_text' => (string) ($rule['response_text']
                    ?: ($snapshotPayload['templates']['admin_handoff_message'] ?? 'Percakapan dialihkan ke Admin.')),
                'next_menu_node_id' => null,
                'handoff_admin' => true,
            ];
        }

        return [
            'reply_text' => (string) ($rule['response_text'] ?? ''),
            'next_menu_node_id' => null,
            'handoff_admin' => false,
        ];
    }
}

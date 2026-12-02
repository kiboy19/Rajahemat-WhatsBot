<?php

namespace App\Domains\Automation\Services;

use App\Models\MenuNode;
use App\Models\WhatsappAccount;

class MenuNavigator
{
    public function __construct(
        private readonly CatalogRenderer $catalogRenderer,
    ) {}

    /**
     * @return array{reply_text: ?string, next_menu_node_id: ?int, handoff_admin: bool, matched: bool, invalid_numeric_option: bool}
     */
    public function handle(
        WhatsappAccount $account,
        array $snapshotPayload,
        ?int $currentMenuNodeId,
        string $normalizedInput,
    ): array {
        $nodes = is_array($snapshotPayload['menu_nodes'] ?? null) ? $snapshotPayload['menu_nodes'] : [];
        $byId = [];
        $root = null;

        foreach ($nodes as $node) {
            $byId[(int) $node['id']] = $node;
            if (! empty($node['is_root'])) {
                $root = $node;
            }
        }

        if ($root === null) {
            return $this->unmatched($currentMenuNodeId);
        }

        // Global commands
        if (in_array($normalizedInput, ['menu', 'utama'], true)) {
            return [
                'reply_text' => $this->renderSubmenu($root, $nodes),
                'next_menu_node_id' => (int) $root['id'],
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ];
        }

        if (in_array($normalizedInput, ['admin', 'cs', 'bantuan admin'], true)) {
            return [
                'reply_text' => (string) ($snapshotPayload['templates']['admin_handoff_message']
                    ?? 'Baik, percakapan Anda sedang diteruskan ke Admin kami.'),
                'next_menu_node_id' => null,
                'handoff_admin' => true,
                'matched' => true,
                'invalid_numeric_option' => false,
            ];
        }

        // Deleted / inactive active node recovery (post-publish safety)
        if ($currentMenuNodeId !== null && ! isset($byId[$currentMenuNodeId])) {
            return [
                'reply_text' => "Menu sebelumnya telah diperbarui. Berikut menu utama saat ini:\n\n".$this->renderSubmenu($root, $nodes),
                'next_menu_node_id' => (int) $root['id'],
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ];
        }

        $activeNode = $currentMenuNodeId !== null ? $byId[$currentMenuNodeId] : $root;

        if (in_array($normalizedInput, ['kembali', '0'], true)) {
            $parentId = $activeNode['parent_id'] ?? null;
            $target = ($parentId !== null && isset($byId[(int) $parentId])) ? $byId[(int) $parentId] : $root;

            return [
                'reply_text' => $this->renderSubmenu($target, $nodes),
                'next_menu_node_id' => (int) $target['id'],
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ];
        }

        // Child option lookup under active menu node
        $children = $this->childrenOf((int) $activeNode['id'], $nodes);
        foreach ($children as $child) {
            $key = mb_strtolower(trim((string) ($child['option_key'] ?? '')));
            if ($key !== '' && $key === $normalizedInput) {
                return $this->executeNodeAction($account, $snapshotPayload, $activeNode, $child, $nodes);
            }
        }

        // Numeric choice typed while inside an active menu that doesn't match any child
        if ($currentMenuNodeId !== null && ctype_digit($normalizedInput)) {
            return [
                'reply_text' => "Pilihan angka tidak tersedia pada menu ini.\n\n".$this->renderSubmenu($activeNode, $nodes),
                'next_menu_node_id' => (int) $activeNode['id'],
                'handoff_admin' => false,
                'matched' => false,
                'invalid_numeric_option' => true,
            ];
        }

        return $this->unmatched($currentMenuNodeId);
    }

    public function renderSubmenu(array $node, array $allNodes): string
    {
        $lines = ['*'.trim((string) ($node['title'] ?? 'Menu')).'*'];
        if (! empty($node['body_template'])) {
            $lines[] = trim((string) $node['body_template']);
        }

        $children = $this->childrenOf((int) $node['id'], $allNodes);
        if ($children !== []) {
            $lines[] = '';
            foreach ($children as $child) {
                $lines[] = "{$child['option_key']}. {$child['title']}";
            }
        }

        $lines[] = '';
        if (! empty($node['parent_id'])) {
            $lines[] = '0. Kembali ke menu sebelumnya';
        }
        $lines[] = 'Ketik MENU untuk awal · ADMIN untuk bantuan';

        return implode("\n", $lines);
    }

    private function executeNodeAction(
        WhatsappAccount $account,
        array $snapshotPayload,
        array $parentNode,
        array $selectedNode,
        array $allNodes,
    ): array {
        $action = (string) ($selectedNode['action_type'] ?? MenuNode::ACTION_SUBMENU);
        $parentId = (int) $parentNode['id'];

        return match ($action) {
            MenuNode::ACTION_SUBMENU => [
                'reply_text' => $this->renderSubmenu($selectedNode, $allNodes),
                'next_menu_node_id' => (int) $selectedNode['id'],
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ],
            MenuNode::ACTION_SHOW_CATALOG_CATEGORY => [
                'reply_text' => $this->catalogRenderer->renderCategory($account, (string) ($selectedNode['target_category'] ?? '')),
                'next_menu_node_id' => $parentId, // Leaf action stays on parent menu
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ],
            MenuNode::ACTION_SHOW_CATALOG_ITEM => [
                'reply_text' => $this->catalogRenderer->renderItem($account, (int) ($selectedNode['target_catalog_item_id'] ?? 0)),
                'next_menu_node_id' => $parentId, // Leaf action stays on parent menu
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ],
            MenuNode::ACTION_HANDOFF_ADMIN => [
                'reply_text' => (string) ($selectedNode['body_template']
                    ?: ($snapshotPayload['templates']['admin_handoff_message'] ?? 'Percakapan dialihkan ke Admin.')),
                'next_menu_node_id' => null,
                'handoff_admin' => true,
                'matched' => true,
                'invalid_numeric_option' => false,
            ],
            default => [
                'reply_text' => trim((string) ($selectedNode['body_template'] ?: $selectedNode['title']))."\n\n".CatalogRenderer::NAV_FOOTER,
                'next_menu_node_id' => $parentId, // Static leaf stays on parent menu
                'handoff_admin' => false,
                'matched' => true,
                'invalid_numeric_option' => false,
            ],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function childrenOf(int $parentId, array $allNodes): array
    {
        $children = array_values(array_filter(
            $allNodes,
            static fn (array $n): bool => (int) ($n['parent_id'] ?? 0) === $parentId && empty($n['is_root']),
        ));

        usort($children, static function (array $a, array $b): int {
            $sortCmp = ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0));

            return $sortCmp !== 0 ? $sortCmp : (((int) $a['id']) <=> ((int) $b['id']));
        });

        return $children;
    }

    private function unmatched(?int $currentMenuNodeId): array
    {
        return [
            'reply_text' => null,
            'next_menu_node_id' => $currentMenuNodeId,
            'handoff_admin' => false,
            'matched' => false,
            'invalid_numeric_option' => false,
        ];
    }
}

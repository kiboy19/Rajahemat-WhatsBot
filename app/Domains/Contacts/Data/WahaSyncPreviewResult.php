<?php

namespace App\Domains\Contacts\Data;

use Carbon\CarbonImmutable;

readonly class WahaSyncPreviewResult
{
    /**
     * @param  array<string, int>  $skippedStats
     * @param  array<string, int>  $counts
     * @param  list<WahaSyncPreviewItem>  $items
     */
    public function __construct(
        public string $syncToken,
        public int $whatsappAccountId,
        public string $accountLabel,
        public string $source,
        public CarbonImmutable $expiresAt,
        public bool $truncated,
        public array $skippedStats,
        public array $counts,
        public array $items,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sync_token' => $this->syncToken,
            'whatsapp_account_id' => $this->whatsappAccountId,
            'account_label' => $this->accountLabel,
            'source' => $this->source,
            'expires_at' => $this->expiresAt->toIso8601String(),
            'truncated' => $this->truncated,
            'skipped_stats' => $this->skippedStats,
            'counts' => $this->counts,
            'items' => array_map(static fn (WahaSyncPreviewItem $i): array => $i->toArray(), $this->items),
        ];
    }
}

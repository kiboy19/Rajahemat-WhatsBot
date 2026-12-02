<?php

namespace App\Domains\Waha\Jobs;

use App\Domains\Waha\Data\NormalizedWahaEvent;
use App\Models\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessWahaEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly int $webhookEventId,
        public readonly NormalizedWahaEvent $event,
    ) {}

    public function handle(): void
    {
        // Phase 2 & 3 will wire Inbox persistence, @lid resolution, and 7-stage Auto-Reply here.
        WebhookEvent::query()
            ->whereKey($this->webhookEventId)
            ->update([
                'processing_status' => WebhookEvent::STATUS_PROCESSED,
                'processed_at' => now('UTC'),
            ]);
    }
}

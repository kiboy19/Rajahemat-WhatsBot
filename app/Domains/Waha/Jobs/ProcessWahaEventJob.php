<?php

namespace App\Domains\Waha\Jobs;

use App\Domains\Inbox\Services\InboundEventHandler;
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

    public function handle(InboundEventHandler $handler): void
    {
        $status = $handler->handle($this->webhookEventId, $this->event);

        if ($status === WebhookEvent::STATUS_DEFERRED_ACK && $this->attempts() < $this->tries) {
            $this->release(3);
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\MediaAsset;
use App\Models\Message;
use App\Models\PromoTemplate;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PruneRetentionCommand extends Command
{
    protected $signature = 'app:prune-retention {--dry-run : Preview counts without deleting records or files}';

    protected $description = 'Prune expired webhook events, media assets, and old messages per retention policy (never touches consent_histories or audit_logs)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now = CarbonImmutable::now('UTC');

        $webhookDays = max(1, (int) config('retention.webhook_events_days', 30));
        $mediaDays = max(1, (int) config('retention.media_assets_days', 90));
        $messageDays = max(1, (int) config('retention.messages_days', 365));

        $webhookCutoff = $now->subDays($webhookDays);
        $mediaCutoff = $now->subDays($mediaDays);
        $messageCutoff = $now->subDays($messageDays);

        // Protect media assets referenced by active OR retryable (completed_with_errors) campaigns
        $protectedMediaIds = Campaign::query()
            ->whereNotNull('media_asset_id')
            ->where(function ($q) use ($now): void {
                $q->whereIn('status', [
                    Campaign::STATUS_DRAFT,
                    Campaign::STATUS_SCHEDULED,
                    Campaign::STATUS_QUEUED,
                    Campaign::STATUS_RUNNING,
                    Campaign::STATUS_PAUSED,
                ])->orWhere(function ($sq) use ($now): void {
                    $sq->where('status', Campaign::STATUS_COMPLETED_WITH_ERRORS)
                        ->where(function ($rq) use ($now): void {
                            $rq->whereNull('expires_at')
                                ->orWhere('expires_at', '>', $now)
                                ->orWhereHas('recipients', static fn ($rec) => $rec->where('status', 'needs_review'));
                        });
                });
            })
            ->pluck('media_asset_id')
            ->unique()
            ->all();

        if (Schema::hasTable('promo_templates')) {
            $promoBannerIds = PromoTemplate::query()
                ->whereNotNull('banner_media_asset_id')
                ->pluck('banner_media_asset_id')
                ->all();
            $protectedMediaIds = array_values(array_unique(array_merge($protectedMediaIds, $promoBannerIds)));
        }

        $webhookQuery = WebhookEvent::query()->where('received_at', '<', $webhookCutoff);
        $mediaQuery = MediaAsset::query()
            ->where(function ($q) use ($now, $mediaCutoff): void {
                $q->where('created_at', '<', $mediaCutoff)
                    ->orWhere(function ($sq) use ($now): void {
                        $sq->whereNotNull('expires_at')->where('expires_at', '<', $now);
                    });
            })
            ->when($protectedMediaIds !== [], static fn ($q) => $q->whereNotIn('id', $protectedMediaIds));

        $messageQuery = Message::query()->where('created_at', '<', $messageCutoff);

        if ($dryRun) {
            $this->info(sprintf(
                '[DRY RUN] Would prune webhook_events=%d media_assets=%d messages=%d (consent_histories & audit_logs untouched).',
                (clone $webhookQuery)->count(),
                (clone $mediaQuery)->count(),
                (clone $messageQuery)->count(),
            ));

            return self::SUCCESS;
        }

        $prunedWebhooks = (clone $webhookQuery)->delete();
        $prunedMessages = (clone $messageQuery)->delete();

        $prunedMedia = 0;
        $mediaDeleteFailures = 0;
        (clone $mediaQuery)->orderBy('id')->chunkById(200, function ($assets) use (&$prunedMedia, &$mediaDeleteFailures): void {
            foreach ($assets as $asset) {
                try {
                    // Flysystem delete() succeeds silently when file is already absent; only genuine I/O errors throw.
                    Storage::disk($asset->disk)->delete($asset->storage_path);
                } catch (Throwable $e) {
                    $mediaDeleteFailures++;
                    Log::warning('Failed to delete expired private media asset from storage; keeping DB row for retry.', [
                        'media_asset_id' => $asset->id,
                        'disk' => $asset->disk,
                        'error' => mb_substr($e->getMessage(), 0, 200),
                    ]);
                    continue;
                }
                $asset->delete();
                $prunedMedia++;
            }
        });

        AuditLog::create([
            'action' => 'system.retention_pruned',
            'metadata' => [
                'webhook_events_deleted' => $prunedWebhooks,
                'media_assets_deleted' => $prunedMedia,
                'media_delete_failures' => $mediaDeleteFailures,
                'messages_deleted' => $prunedMessages,
                'policy_days' => [
                    'webhook_events' => $webhookDays,
                    'media_assets' => $mediaDays,
                    'messages' => $messageDays,
                ],
            ],
            'created_at' => $now,
        ]);

        $this->info(sprintf(
            'Retention pruned: webhook_events=%d media_assets=%d messages=%d',
            $prunedWebhooks,
            $prunedMedia,
            $prunedMessages,
        ));

        return self::SUCCESS;
    }
}

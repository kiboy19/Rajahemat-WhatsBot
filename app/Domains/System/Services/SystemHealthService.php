<?php

namespace App\Domains\System\Services;

use App\Console\Commands\SchedulerHeartbeatCommand;
use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\ConsentHistory;
use App\Models\MediaAsset;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SystemHealthService
{
    public const HEARTBEAT_STALE_SECONDS = 120;

    /**
     * @return array{
     *     scheduler: array{status: 'healthy'|'stale'|'missing', last_beat_at: ?string, age_seconds: ?int},
     *     queues: array{failed_jobs: int, webhook_failed_24h: int, webhook_deferred_ack: int, recent_webhook_errors: list<array<string, mixed>>},
     *     accounts: list<array<string, mixed>>,
     *     campaigns: array{running_campaigns: int, queued_campaigns: int, paused_campaigns: int, error_campaigns: int, needs_review_recipients: int},
     *     retention: array{webhook_events_days: int, media_assets_days: int, messages_days: int, webhook_events_count: int, media_assets_count: int, messages_count: int, consent_histories_count: int, audit_logs_count: int}
     * }
     */
    public function snapshot(): array
    {
        $nowUtc = CarbonImmutable::now('UTC');

        return [
            'scheduler' => $this->schedulerStatus($nowUtc),
            'queues' => $this->queueAndWebhookStatus($nowUtc),
            'accounts' => $this->accountStatuses(),
            'campaigns' => $this->campaignStatuses(),
            'retention' => $this->retentionStatus(),
        ];
    }

    /**
     * @return array{status: 'healthy'|'stale'|'missing', last_beat_at: ?string, age_seconds: ?int}
     */
    private function schedulerStatus(CarbonImmutable $nowUtc): array
    {
        try {
            $raw = Cache::get(SchedulerHeartbeatCommand::CACHE_KEY);
        } catch (Throwable) {
            $raw = null;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [
                'status' => 'missing',
                'last_beat_at' => null,
                'age_seconds' => null,
            ];
        }

        try {
            $beatAt = CarbonImmutable::parse($raw, 'UTC');
        } catch (Throwable) {
            return [
                'status' => 'missing',
                'last_beat_at' => null,
                'age_seconds' => null,
            ];
        }

        $ageSeconds = max(0, $nowUtc->getTimestamp() - $beatAt->getTimestamp());

        return [
            'status' => $ageSeconds <= self::HEARTBEAT_STALE_SECONDS ? 'healthy' : 'stale',
            'last_beat_at' => $beatAt->toIso8601String(),
            'age_seconds' => $ageSeconds,
        ];
    }

    /**
     * @return array{failed_jobs: int, webhook_failed_24h: int, webhook_deferred_ack: int, recent_webhook_errors: list<array<string, mixed>>}
     */
    private function queueAndWebhookStatus(CarbonImmutable $nowUtc): array
    {
        $failedJobs = Schema::hasTable('failed_jobs')
            ? (int) DB::table('failed_jobs')->count()
            : 0;

        $since24h = $nowUtc->subHours(24);

        $webhookFailed24h = WebhookEvent::query()
            ->where('processing_status', WebhookEvent::STATUS_FAILED)
            ->where('received_at', '>=', $since24h)
            ->count();

        $webhookDeferredAck = WebhookEvent::query()
            ->where('processing_status', WebhookEvent::STATUS_DEFERRED_ACK)
            ->count();

        $recentErrors = WebhookEvent::query()
            ->where('processing_status', WebhookEvent::STATUS_FAILED)
            ->orderByDesc('received_at')
            ->limit(10)
            ->get(['id', 'waha_session_name', 'event_type', 'error_message', 'received_at'])
            ->map(static fn (WebhookEvent $e): array => [
                'id' => $e->id,
                'waha_session_name' => $e->waha_session_name,
                'event_type' => $e->event_type,
                'error_message' => $e->error_message,
                'received_at' => $e->received_at?->toIso8601String(),
            ])
            ->all();

        return [
            'failed_jobs' => $failedJobs,
            'webhook_failed_24h' => $webhookFailed24h,
            'webhook_deferred_ack' => $webhookDeferredAck,
            'recent_webhook_errors' => $recentErrors,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function accountStatuses(): array
    {
        return WhatsappAccount::query()
            ->orderBy('id')
            ->get()
            ->map(static fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'expected_phone_e164' => $a->expected_phone_e164,
                'connected_phone_e164' => $a->connected_phone_e164,
                'connection_status' => $a->connection_status,
                'requires_manual_verification' => $a->requires_manual_verification,
                'can_send_outbound' => $a->canSendOutbound(),
                'has_published_config' => $a->active_config_snapshot_id !== null,
                'last_seen_at' => $a->last_seen_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array{running_campaigns: int, queued_campaigns: int, paused_campaigns: int, error_campaigns: int, needs_review_recipients: int}
     */
    private function campaignStatuses(): array
    {
        $counts = Campaign::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'running_campaigns' => (int) ($counts[Campaign::STATUS_RUNNING] ?? 0),
            'queued_campaigns' => (int) ($counts[Campaign::STATUS_QUEUED] ?? 0),
            'paused_campaigns' => (int) ($counts[Campaign::STATUS_PAUSED] ?? 0),
            'error_campaigns' => (int) ($counts[Campaign::STATUS_COMPLETED_WITH_ERRORS] ?? 0),
            'needs_review_recipients' => CampaignRecipient::query()
                ->where('status', CampaignRecipient::STATUS_NEEDS_REVIEW)
                ->count(),
        ];
    }

    /**
     * Synchronize all WAHA sessions while isolating per-account outages and preserving identity_mismatch / manual verification locks.
     *
     * @return array{synced: int, failed: int}
     */
    public function syncAllSessions(WhatsappAccountSessionService $sessionService): array
    {
        $accounts = WhatsappAccount::query()->orderBy('id')->get();
        $synced = 0;
        $failed = 0;

        foreach ($accounts as $account) {
            try {
                $sessionService->syncSessionStatus($account);
                $synced++;
            } catch (Throwable) {
                if ($account->connection_status !== WhatsappAccount::STATUS_IDENTITY_MISMATCH) {
                    $account->update([
                        'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
                    ]);
                }
                $failed++;
            }
        }

        return [
            'synced' => $synced,
            'failed' => $failed,
        ];
    }

    /**
     * @return array{webhook_events_days: int, media_assets_days: int, messages_days: int, webhook_events_count: int, media_assets_count: int, messages_count: int, consent_histories_count: int, audit_logs_count: int}
     */
    private function retentionStatus(): array
    {
        return [
            'webhook_events_days' => max(1, (int) config('retention.webhook_events_days', 30)),
            'media_assets_days' => max(1, (int) config('retention.media_assets_days', 90)),
            'messages_days' => max(1, (int) config('retention.messages_days', 365)),
            'webhook_events_count' => WebhookEvent::query()->count(),
            'media_assets_count' => MediaAsset::query()->count(),
            'messages_count' => Message::query()->count(),
            'consent_histories_count' => ConsentHistory::query()->count(),
            'audit_logs_count' => AuditLog::query()->count(),
        ];
    }
}

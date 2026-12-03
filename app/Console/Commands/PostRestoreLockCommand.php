<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PostRestoreLockCommand extends Command
{
    protected $signature = 'app:post-restore-lock {--dry-run : Preview counts without modifying database records}';

    protected $description = 'Lock all WhatsApp accounts for manual verification and pause active/queued campaigns after a database restore';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now = CarbonImmutable::now('UTC');

        $accountCount = WhatsappAccount::query()->count();
        $activeCampaignIds = Campaign::query()
            ->whereIn('status', [Campaign::STATUS_RUNNING, Campaign::STATUS_QUEUED])
            ->pluck('id')
            ->all();
        $pendingRecipientCount = $activeCampaignIds !== []
            ? CampaignRecipient::query()
                ->whereIn('campaign_id', $activeCampaignIds)
                ->where('status', CampaignRecipient::STATUS_PENDING)
                ->count()
            : 0;

        if ($dryRun) {
            $this->info(sprintf(
                '[DRY RUN] Would lock %d account(s), pause %d active/queued campaign(s), and pause %d pending recipient(s).',
                $accountCount,
                count($activeCampaignIds),
                $pendingRecipientCount,
            ));

            return self::SUCCESS;
        }

        $stats = DB::transaction(function () use ($now): array {
            $lockedAccounts = WhatsappAccount::query()->update([
                'requires_manual_verification' => true,
                'updated_at' => $now,
            ]);

            $campaignIds = Campaign::query()
                ->whereIn('status', [Campaign::STATUS_RUNNING, Campaign::STATUS_QUEUED])
                ->pluck('id')
                ->all();

            $pausedCampaigns = 0;
            $pausedRecipients = 0;

            if ($campaignIds !== []) {
                $pausedCampaigns = Campaign::query()
                    ->whereIn('id', $campaignIds)
                    ->update([
                        'status' => Campaign::STATUS_PAUSED,
                        'paused_reason' => 'post_restore_lock',
                        'updated_at' => $now,
                    ]);

                $pausedRecipients = CampaignRecipient::query()
                    ->whereIn('campaign_id', $campaignIds)
                    ->where('status', CampaignRecipient::STATUS_PENDING)
                    ->update([
                        'status' => CampaignRecipient::STATUS_PAUSED,
                        'updated_at' => $now,
                    ]);
            }

            AuditLog::create([
                'action' => 'system.post_restore_lock',
                'metadata' => [
                    'locked_accounts' => $lockedAccounts,
                    'paused_campaigns' => $pausedCampaigns,
                    'paused_recipients' => $pausedRecipients,
                ],
                'created_at' => $now,
            ]);

            return [
                'locked_accounts' => $lockedAccounts,
                'paused_campaigns' => $pausedCampaigns,
                'paused_recipients' => $pausedRecipients,
            ];
        });

        $this->info(sprintf(
            'Post-restore lock applied: accounts_locked=%d campaigns_paused=%d recipients_paused=%d',
            $stats['locked_accounts'],
            $stats['paused_campaigns'],
            $stats['paused_recipients'],
        ));

        return self::SUCCESS;
    }
}

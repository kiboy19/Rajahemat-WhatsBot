<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\GroupForwardDelivery;
use App\Models\GroupForwardJob;
use App\Models\GroupForwardRun;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

        $pendingGroupRunCount = Schema::hasTable('group_forward_runs')
            ? GroupForwardRun::query()
                ->whereIn('status', [
                    GroupForwardRun::STATUS_RUNNING,
                    GroupForwardRun::STATUS_QUEUED,
                    GroupForwardRun::STATUS_SCHEDULED,
                ])
                ->count()
            : 0;
        $pendingGroupJoinCount = Schema::hasTable('group_join_batches')
            ? GroupJoinBatch::query()
                ->whereIn('status', [GroupJoinBatch::STATUS_RUNNING, GroupJoinBatch::STATUS_QUEUED])
                ->count()
            : 0;

        if ($dryRun) {
            $this->info(sprintf(
                '[DRY RUN] Would lock %d account(s), pause %d active/queued campaign(s), pause %d pending recipient(s), pause %d active/scheduled group forward run(s), and pause %d group join batch(es).',
                $accountCount,
                count($activeCampaignIds),
                $pendingRecipientCount,
                $pendingGroupRunCount,
                $pendingGroupJoinCount,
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

            $pausedGroupRuns = 0;
            if (Schema::hasTable('group_forward_runs')) {
                $groupRunIds = GroupForwardRun::query()
                    ->whereIn('status', [
                        GroupForwardRun::STATUS_RUNNING,
                        GroupForwardRun::STATUS_QUEUED,
                        GroupForwardRun::STATUS_SCHEDULED,
                    ])
                    ->pluck('id')
                    ->all();

                if ($groupRunIds !== []) {
                    $pausedGroupRuns = GroupForwardRun::query()
                        ->whereIn('id', $groupRunIds)
                        ->update([
                            'status' => GroupForwardRun::STATUS_PAUSED,
                            'paused_reason' => 'post_restore_lock',
                            'next_dispatch_at' => null,
                            'updated_at' => $now,
                        ]);

                    GroupForwardDelivery::query()
                        ->whereIn('group_forward_run_id', $groupRunIds)
                        ->where('status', GroupForwardDelivery::STATUS_PENDING)
                        ->update([
                            'status' => GroupForwardDelivery::STATUS_PAUSED,
                            'updated_at' => $now,
                        ]);

                    GroupForwardJob::query()
                        ->where('status', GroupForwardJob::STATUS_ACTIVE)
                        ->update([
                            'status' => GroupForwardJob::STATUS_PAUSED,
                            'updated_at' => $now,
                        ]);
                }
            }

            $pausedGroupJoins = 0;
            if (Schema::hasTable('group_join_batches')) {
                $joinBatchIds = GroupJoinBatch::query()
                    ->whereIn('status', [GroupJoinBatch::STATUS_RUNNING, GroupJoinBatch::STATUS_QUEUED])
                    ->pluck('id')
                    ->all();

                if ($joinBatchIds !== []) {
                    $pausedGroupJoins = GroupJoinBatch::query()
                        ->whereIn('id', $joinBatchIds)
                        ->update([
                            'status' => GroupJoinBatch::STATUS_PAUSED,
                            'paused_reason' => 'post_restore_lock',
                            'next_dispatch_at' => null,
                            'updated_at' => $now,
                        ]);

                    GroupJoinItem::query()
                        ->whereIn('group_join_batch_id', $joinBatchIds)
                        ->where('status', GroupJoinItem::STATUS_PENDING)
                        ->update([
                            'status' => GroupJoinItem::STATUS_PAUSED,
                            'updated_at' => $now,
                        ]);
                }
            }

            AuditLog::create([
                'action' => 'system.post_restore_lock',
                'metadata' => [
                    'locked_accounts' => $lockedAccounts,
                    'paused_campaigns' => $pausedCampaigns,
                    'paused_recipients' => $pausedRecipients,
                    'paused_group_runs' => $pausedGroupRuns,
                    'paused_group_joins' => $pausedGroupJoins,
                ],
                'created_at' => $now,
            ]);

            return [
                'locked_accounts' => $lockedAccounts,
                'paused_campaigns' => $pausedCampaigns,
                'paused_recipients' => $pausedRecipients,
                'paused_group_runs' => $pausedGroupRuns,
                'paused_group_joins' => $pausedGroupJoins,
            ];
        });

        $this->info(sprintf(
            'Post-restore lock applied: accounts_locked=%d campaigns_paused=%d recipients_paused=%d group_runs_paused=%d group_joins_paused=%d',
            $stats['locked_accounts'],
            $stats['paused_campaigns'],
            $stats['paused_recipients'],
            $stats['paused_group_runs'],
            $stats['paused_group_joins'],
        ));

        return self::SUCCESS;
    }
}

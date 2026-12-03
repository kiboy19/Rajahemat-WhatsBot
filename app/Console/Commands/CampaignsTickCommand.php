<?php

namespace App\Console\Commands;

use App\Domains\Campaigns\Services\CampaignOrchestratorService;
use Illuminate\Console\Command;

class CampaignsTickCommand extends Command
{
    protected $signature = 'campaigns:tick';

    protected $description = 'Run minute-level campaign sweepers (stuck processing, expiry), FIFO promotor, and stalled re-kicker';

    public function handle(CampaignOrchestratorService $orchestrator): int
    {
        $stats = $orchestrator->tick();

        $this->line(sprintf(
            'campaigns:tick stuck=%d expired=%d promoted_scheduled=%d promoted_running=%d rekicked=%d',
            $stats['stuck_moved_to_review'],
            $stats['expired_campaigns'],
            $stats['promoted_scheduled'],
            $stats['promoted_running'],
            $stats['rekicked_running'],
        ));

        return self::SUCCESS;
    }
}

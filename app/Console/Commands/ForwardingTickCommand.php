<?php

namespace App\Console\Commands;

use App\Domains\GroupForwarding\Services\GroupForwardOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupJoinOrchestratorService;
use Illuminate\Console\Command;

class ForwardingTickCommand extends Command
{
    protected $signature = 'forwarding:tick';

    protected $description = 'Promote scheduled group forward runs & bulk group join batches, sweep stuck items, and wake due cooldown jobs.';

    public function handle(
        GroupForwardOrchestratorService $orchestrator,
        GroupJoinOrchestratorService $joinOrchestrator,
    ): int {
        $summary = [
            'forward' => $orchestrator->tick(),
            'join' => $joinOrchestrator->tick(),
        ];

        $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Domains\ContactForwarding\Services\ContactForwardOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupForwardOrchestratorService;
use App\Domains\GroupForwarding\Services\GroupJoinOrchestratorService;
use Illuminate\Console\Command;

class ForwardingTickCommand extends Command
{
    protected $signature = 'forwarding:tick';

    protected $description = 'Promote scheduled group forward runs, contact forward runs & bulk group join batches, sweep stuck items, and wake due jobs.';

    public function handle(
        GroupForwardOrchestratorService $orchestrator,
        ContactForwardOrchestratorService $contactOrchestrator,
        GroupJoinOrchestratorService $joinOrchestrator,
    ): int {
        $summary = [
            'forward' => $orchestrator->tick(),
            'contact_forward' => $contactOrchestrator->tick(),
            'join' => $joinOrchestrator->tick(),
        ];

        $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}

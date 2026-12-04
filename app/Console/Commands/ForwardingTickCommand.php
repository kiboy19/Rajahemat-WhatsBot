<?php

namespace App\Console\Commands;

use App\Domains\GroupForwarding\Services\GroupForwardOrchestratorService;
use Illuminate\Console\Command;

class ForwardingTickCommand extends Command
{
    protected $signature = 'forwarding:tick';

    protected $description = 'Promote scheduled group forward runs, sweep stuck deliveries, and wake due cooldown runs.';

    public function handle(GroupForwardOrchestratorService $orchestrator): int
    {
        $summary = $orchestrator->tick();

        $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}

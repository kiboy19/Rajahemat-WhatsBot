<?php

namespace App\Console\Commands;

use App\Domains\System\Services\SystemHealthService;
use App\Domains\Waha\Services\WhatsappAccountSessionService;
use Illuminate\Console\Command;

class WahaSyncHealthCommand extends Command
{
    protected $signature = 'waha:sync-health';

    protected $description = 'Synchronize live WAHA session statuses every 5 minutes without ever clearing requires_manual_verification';

    public function handle(SystemHealthService $healthService, WhatsappAccountSessionService $sessionService): int
    {
        $stats = $healthService->syncAllSessions($sessionService);

        $this->line("waha:sync-health synced={$stats['synced']} failed={$stats['failed']}");

        return self::SUCCESS;
    }
}

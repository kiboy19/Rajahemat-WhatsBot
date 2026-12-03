<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SchedulerHeartbeatCommand extends Command
{
    public const CACHE_KEY = 'system:scheduler:heartbeat';

    protected $signature = 'system:heartbeat';

    protected $description = 'Write scheduler heartbeat timestamp to cache/Redis for health monitoring';

    public function handle(): int
    {
        $nowIso = CarbonImmutable::now('UTC')->toIso8601String();
        Cache::put(self::CACHE_KEY, $nowIso, now()->addHours(24));

        $this->line("heartbeat={$nowIso}");

        return self::SUCCESS;
    }
}

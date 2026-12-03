<?php

namespace App\Console\Commands;

use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Models\WhatsappAccount;
use Illuminate\Console\Command;
use Throwable;

class WahaSyncHealthCommand extends Command
{
    protected $signature = 'waha:sync-health';

    protected $description = 'Synchronize live WAHA session statuses every 5 minutes without ever clearing requires_manual_verification';

    public function handle(WhatsappAccountSessionService $sessionService): int
    {
        $accounts = WhatsappAccount::query()->orderBy('id')->get();
        $synced = 0;
        $failed = 0;

        foreach ($accounts as $account) {
            try {
                $sessionService->syncSessionStatus($account);
                $synced++;
            } catch (Throwable) {
                // Isolate per-session WAHA outage; NEVER erase identity_mismatch or requires_manual_verification
                if ($account->connection_status !== WhatsappAccount::STATUS_IDENTITY_MISMATCH) {
                    $account->update([
                        'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
                    ]);
                }
                $failed++;
            }
        }

        $this->line("waha:sync-health synced={$synced} failed={$failed}");

        return self::SUCCESS;
    }
}

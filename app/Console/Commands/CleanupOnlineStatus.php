<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DeviceStateService;
use Illuminate\Console\Command;

class CleanupOnlineStatus extends Command
{
    protected $signature = 'cleanup:online-status';

    protected $description = 'Reset stale online_count for users whose devices have expired from Redis';

    public function handle(DeviceStateService $deviceStateService): void
    {
        $flushed = 0;
        do {
            $batch = $deviceStateService->flushDirtyUsers(500);
            $flushed += $batch;
        } while ($batch === 500);

        $affected = User::where('online_count', '>', 0)
            ->where(function ($query) {
                $query->where('last_online_at', '<', now()->subMinutes(10))
                    ->orWhereNull('last_online_at');
            })
            ->update(['online_count' => 0]);

        if ($flushed > 0 || $affected > 0) {
            $this->info("Flushed {$flushed} dirty users and reset online_count for {$affected} stale users.");
        }
    }
}

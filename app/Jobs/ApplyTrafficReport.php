<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class ApplyTrafficReport implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(private int $id)
    {
        $this->onQueue('traffic_fetch');
    }

    public static function store(array $server, array $traffic, string $protocol, int $timestamp): void
    {
        $id = DB::table('v2_server_traffic_pending')->insertGetId([
            'payload' => json_encode(compact('server', 'traffic', 'protocol', 'timestamp'), JSON_THROW_ON_ERROR),
            'created_at' => time(),
            'dispatched_at' => 0,
        ]);
        self::dispatch($id)->afterCommit();
    }

    public static function retryPending(): void
    {
        $now = time();
        $cutoff = $now - 300;
        DB::table('v2_server_traffic_pending')
            ->where('created_at', '<', $cutoff)
            ->where(function ($query) use ($cutoff) {
                $query->where('dispatched_at', 0)
                    ->orWhere('dispatched_at', '<', $cutoff);
            })
            ->select('id')
            ->chunkById(100, function ($rows) use ($now) {
                $ids = $rows->pluck('id')->all();
                if (empty($ids)) {
                    return;
                }
                DB::table('v2_server_traffic_pending')
                    ->whereIn('id', $ids)
                    ->update(['dispatched_at' => $now]);
                foreach ($ids as $id) {
                    self::dispatch($id);
                }
            });
    }

    public function handle(): void
    {
        $userIds = DB::transaction(function () {
            $pending = DB::table('v2_server_traffic_pending')->where('id', $this->id);
            $raw = $pending->lockForUpdate()->value('payload');
            if ($raw === null) {
                return [];
            }
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            ['server' => $server, 'traffic' => $traffic, 'protocol' => $protocol, 'timestamp' => $timestamp] = $data;
            $appliedUserIds = (new TrafficFetchJob($server, $traffic, $protocol, $timestamp))->applyTraffic();
            (new StatUserJob($server, $traffic, $protocol))->handle($timestamp);
            (new StatServerJob($server, $traffic, $protocol))->handle($timestamp);
            $pending->delete();
            return $appliedUserIds;
        }, 3);

        if (!empty($userIds)) {
            Redis::sadd('traffic:pending_check', ...$userIds);
        }
    }
}

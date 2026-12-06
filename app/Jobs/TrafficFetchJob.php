<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    public $tries = 1;
    public $timeout = 20;

    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function applyTraffic(): array
    {
        if (empty($this->data)) {
            return [];
        }

        $now = time();
        $rate = (float) $this->server['rate'];
        $table = (new User())->getTable();
        $userIds = [];

        foreach (array_chunk($this->data, 250, true) as $chunk) {
            $uCases = [];
            $dCases = [];
            $uBindings = [];
            $dBindings = [];
            $ids = [];

            foreach ($chunk as $uid => $v) {
                $uid = (int) $uid;
                $ids[] = $uid;
                $userIds[] = $uid;
                $uCases[] = 'WHEN ? THEN ?';
                $uBindings[] = $uid;
                $uBindings[] = (int) ($v[0] * $rate);
                $dCases[] = 'WHEN ? THEN ?';
                $dBindings[] = $uid;
                $dBindings[] = (int) ($v[1] * $rate);
            }

            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = "UPDATE {$table} SET u = u + CASE id " . implode(' ', $uCases) . ' ELSE 0 END, '
                . 'd = d + CASE id ' . implode(' ', $dCases) . ' ELSE 0 END, '
                . "t = ? WHERE id IN ({$placeholders})";
            DB::update($sql, [...$uBindings, ...$dBindings, $now, ...$ids]);
        }

        return $userIds;
    }

    public function handle(): void
    {
        $userIds = $this->applyTraffic();

        if (!empty($userIds)) {
            Redis::sadd('traffic:pending_check', ...$userIds);
        }
    }
}

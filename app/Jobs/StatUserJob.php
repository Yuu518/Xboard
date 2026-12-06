<?php


namespace App\Jobs;

use App\Models\StatUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd')
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
    }

    public function handle(?int $recordAt = null): void
    {
        $recordAt ??= $this->recordType === 'm'
            ? strtotime(date('Y-m-01'))
            : strtotime(date('Y-m-d'));

        if (empty($this->data)) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            foreach ($this->data as $uid => $v) {
                try {
                    $this->processUserStatForSqlite((int) $uid, $v, $recordAt);
                } catch (\Exception $e) {
                    Log::error('StatUserJob failed for user ' . $uid . ': ' . $e->getMessage());
                    throw $e;
                }
            }
            return;
        }

        foreach (array_chunk($this->data, 250, true) as $chunk) {
            try {
                if ($driver === 'pgsql') {
                    $this->processUserStatBatchForPostgres($chunk, $recordAt);
                } else {
                    $this->processUserStatBatchForOtherDatabases($chunk, $recordAt);
                }
            } catch (\Exception $e) {
                Log::error('StatUserJob batch failed: ' . $e->getMessage());
                throw $e;
            }
        }
    }

    protected function processUserStat(int $uid, array $v, int $recordAt): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $this->processUserStatForSqlite($uid, $v, $recordAt);
        } elseif ($driver === 'pgsql') {
            $this->processUserStatForPostgres($uid, $v, $recordAt);
        } else {
            $this->processUserStatForOtherDatabases($uid, $v, $recordAt);
        }
    }

    protected function processUserStatForSqlite(int $uid, array $v, int $recordAt): void
    {
        $apply = function () use ($uid, $v, $recordAt) {
            $existingRecord = StatUser::where([
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
            ])->first();

            if ($existingRecord) {
                $existingRecord->update([
                    'u' => $existingRecord->u + intval($v[0] * $this->server['rate']),
                    'd' => $existingRecord->d + intval($v[1] * $this->server['rate']),
                    'updated_at' => time(),
                ]);
            } else {
                StatUser::create([
                    'user_id' => $uid,
                    'server_rate' => $this->server['rate'],
                    'record_at' => $recordAt,
                    'record_type' => $this->recordType,
                    'u' => intval($v[0] * $this->server['rate']),
                    'd' => intval($v[1] * $this->server['rate']),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            }
        };

        if (DB::transactionLevel() > 0) {
            $apply();
        } else {
            DB::transaction($apply, 3);
        }
    }

    protected function processUserStatBatchForOtherDatabases(array $chunk, int $recordAt): void
    {
        $now = time();
        $rows = [];
        foreach ($chunk as $uid => $v) {
            $rows[] = [
                'user_id' => (int) $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $this->server['rate']),
                'd' => intval($v[1] * $this->server['rate']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        StatUser::upsert(
            $rows,
            ['user_id', 'server_rate', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => $now,
            ]
        );
    }

    protected function processUserStatBatchForPostgres(array $chunk, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();
        $placeholders = [];
        $bindings = [];

        foreach ($chunk as $uid => $v) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
            $bindings[] = (int) $uid;
            $bindings[] = $this->server['rate'];
            $bindings[] = $recordAt;
            $bindings[] = $this->recordType;
            $bindings[] = intval($v[0] * $this->server['rate']);
            $bindings[] = intval($v[1] * $this->server['rate']);
            $bindings[] = $now;
            $bindings[] = $now;
        }

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES " . implode(', ', $placeholders) . "
                ON CONFLICT (user_id, server_rate, record_at)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, $bindings);
    }

    protected function processUserStatForOtherDatabases(int $uid, array $v, int $recordAt): void
    {
        StatUser::upsert(
            [
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $this->server['rate']),
                'd' => intval($v[1] * $this->server['rate']),
                'created_at' => time(),
                'updated_at' => time(),
            ],
            ['user_id', 'server_rate', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => time(),
            ]
        );
    }

    /**
     * PostgreSQL upsert with arithmetic increments using ON CONFLICT ... DO UPDATE
     */
    protected function processUserStatForPostgres(int $uid, array $v, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();
        $u = intval($v[0] * $this->server['rate']);
        $d = intval($v[1] * $this->server['rate']);

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (user_id, server_rate, record_at)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, [
            $uid,
            $this->server['rate'],
            $recordAt,
            $this->recordType,
            $u,
            $d,
            $now,
            $now,
        ]);
    }
}
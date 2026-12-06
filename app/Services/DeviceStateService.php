<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class DeviceStateService
{
    private const PREFIX = 'user_devices:';
    private const NODE_INDEX_PREFIX = 'node_device_users:';
    private const DIRTY_USERS_KEY = 'device:dirty_users';
    private const TTL = 300;
    private const NODE_INDEX_TTL = 600;

    public function setDevices(int $userId, int $nodeId, array $ips): void
    {
        $key = self::PREFIX . $userId;
        $nodeIndexKey = self::NODE_INDEX_PREFIX . $nodeId;
        $timestamp = time();

        $this->removeNodeDevices($nodeId, $userId);

        // Normalize: strip port suffix and deduplicate
        $ips = array_values(array_unique(array_map([self::class, 'normalizeIP'], $ips)));

        if (!empty($ips)) {
            $fields = [];
            foreach ($ips as $ip) {
                $fields["{$nodeId}:{$ip}"] = $timestamp;
            }
            Redis::pipeline(function ($pipe) use ($key, $nodeIndexKey, $fields, $userId) {
                $pipe->hmset($key, $fields);
                $pipe->expire($key, self::TTL);
                $pipe->sadd($nodeIndexKey, (string) $userId);
                $pipe->expire($nodeIndexKey, self::NODE_INDEX_TTL);
            });
        }

        $this->notifyUpdate($userId);
    }

    /**
     * 获取某节点的所有设备数据
     * 返回: {userId: [ip1, ip2, ...], ...}
     */
    public function getNodeDevices(int $nodeId): array
    {
        $userIds = array_values(array_unique(array_map('intval', Redis::smembers(self::NODE_INDEX_PREFIX . $nodeId) ?: [])));
        if (empty($userIds)) {
            return [];
        }

        $prefix = "{$nodeId}:";
        $now = time();
        $result = [];

        foreach (array_chunk($userIds, 500) as $chunk) {
            $responses = Redis::pipeline(function ($pipe) use ($chunk) {
                foreach ($chunk as $uid) {
                    $pipe->hgetall(self::PREFIX . $uid);
                }
            });

            foreach ($chunk as $index => $uid) {
                $data = is_array($responses[$index] ?? null) ? $responses[$index] : [];
                foreach ($data as $field => $timestamp) {
                    if ($now - (int) $timestamp <= self::TTL && str_starts_with((string) $field, $prefix)) {
                        $result[$uid][] = substr((string) $field, strlen($prefix));
                    }
                }
            }
        }

        return $result;
    }

    /**
     * 删除某节点某用户的设备
     */
    public function removeNodeDevices(int $nodeId, int $userId): void
    {
        $key = self::PREFIX . $userId;
        $prefix = "{$nodeId}:";
        $fieldsToDelete = [];

        foreach (Redis::hkeys($key) as $field) {
            if (str_starts_with((string) $field, $prefix)) {
                $fieldsToDelete[] = $field;
            }
        }

        Redis::pipeline(function ($pipe) use ($key, $fieldsToDelete, $nodeId, $userId) {
            if (!empty($fieldsToDelete)) {
                $pipe->hdel($key, ...$fieldsToDelete);
            }
            $pipe->srem(self::NODE_INDEX_PREFIX . $nodeId, (string) $userId);
        });
    }

    /**
     * 清除节点所有设备数据（用于节点断开连接）
     */
    public function clearAllNodeDevices(int $nodeId): array
    {
        $nodeIndexKey = self::NODE_INDEX_PREFIX . $nodeId;
        $userIds = array_values(array_unique(array_map('intval', Redis::smembers($nodeIndexKey) ?: [])));
        if (empty($userIds)) {
            Redis::del($nodeIndexKey);
            return [];
        }

        $prefix = "{$nodeId}:";
        $affectedUserIds = [];

        foreach (array_chunk($userIds, 500) as $chunk) {
            $responses = Redis::pipeline(function ($pipe) use ($chunk) {
                foreach ($chunk as $uid) {
                    $pipe->hkeys(self::PREFIX . $uid);
                }
            });

            $deletions = [];
            foreach ($chunk as $index => $uid) {
                $fields = is_array($responses[$index] ?? null) ? $responses[$index] : [];
                $matched = [];
                foreach ($fields as $field) {
                    if (str_starts_with((string) $field, $prefix)) {
                        $matched[] = $field;
                    }
                }
                if (!empty($matched)) {
                    $deletions[$uid] = $matched;
                    $affectedUserIds[] = $uid;
                }
            }

            if (!empty($deletions)) {
                Redis::pipeline(function ($pipe) use ($deletions) {
                    foreach ($deletions as $uid => $fields) {
                        $pipe->hdel(self::PREFIX . $uid, ...$fields);
                    }
                });
            }
        }

        Redis::del($nodeIndexKey);
        if (!empty($affectedUserIds)) {
            Redis::sadd(self::DIRTY_USERS_KEY, ...$affectedUserIds);
        }

        return $affectedUserIds;
    }

    /**
     * get user device count (deduplicated by IP, filter expired data)
     */
    public function getDeviceCount(int $userId): int
    {
        $data = Redis::hgetall(self::PREFIX . $userId);
        return self::countActiveIPs(is_array($data) ? $data : [], time());
    }

    /**
     * get user device count (for alivelist interface)
     */
    public function getAliveList(Collection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $userIds = $users->pluck('id')->map(fn($id) => (int) $id)->values()->all();
        $now = time();
        $result = [];

        foreach (array_chunk($userIds, 500) as $chunk) {
            $responses = Redis::pipeline(function ($pipe) use ($chunk) {
                foreach ($chunk as $uid) {
                    $pipe->hgetall(self::PREFIX . $uid);
                }
            });

            foreach ($chunk as $index => $uid) {
                $data = is_array($responses[$index] ?? null) ? $responses[$index] : [];
                $count = self::countActiveIPs($data, $now);
                if ($count > 0) {
                    $result[$uid] = $count;
                }
            }
        }

        return $result;
    }

    /**
     * 获取单个用户的设备明细（含节点与最后上报时间，已过滤过期数据）
     *
     * 返回: [['node_id' => int, 'ip' => string, 'last_seen_at' => int], ...]
     * 与 getUsersDevices() 的区别是保留了 node_id 和时间戳，供用户自查连接来源。
     */
    public function getUserDevices(int $userId): array
    {
        $data = Redis::hgetall(self::PREFIX . $userId);
        $now = time();
        $devices = [];

        foreach ($data as $field => $timestamp) {
            if ($now - (int) $timestamp > self::TTL) {
                continue;
            }

            $separator = strpos($field, ':');
            if ($separator === false) {
                continue;
            }

            $devices[] = [
                'node_id' => (int) substr($field, 0, $separator),
                'ip' => substr($field, $separator + 1),
                'last_seen_at' => (int) $timestamp,
            ];
        }

        return $devices;
    }

    /**
     * get devices of multiple users (for sync.devices, filter expired data)
     */
    public function getUsersDevices(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (empty($userIds)) {
            return [];
        }

        $result = [];
        $now = time();

        foreach (array_chunk($userIds, 500) as $chunk) {
            $responses = Redis::pipeline(function ($pipe) use ($chunk) {
                foreach ($chunk as $uid) {
                    $pipe->hgetall(self::PREFIX . $uid);
                }
            });

            foreach ($chunk as $index => $uid) {
                $data = is_array($responses[$index] ?? null) ? $responses[$index] : [];
                if (empty($data)) {
                    continue;
                }
                $ips = [];
                foreach ($data as $field => $timestamp) {
                    if ($now - (int) $timestamp <= self::TTL) {
                        $separator = strpos((string) $field, ':');
                        if ($separator !== false) {
                            $ips[] = substr((string) $field, $separator + 1);
                        }
                    }
                }
                if (!empty($ips)) {
                    $result[$uid] = array_values(array_unique($ips));
                }
            }
        }

        return $result;
    }

    private static function countActiveIPs(array $data, int $now): int
    {
        if (empty($data)) {
            return 0;
        }
        $ips = [];
        foreach ($data as $field => $timestamp) {
            if ($now - (int) $timestamp <= self::TTL) {
                $separator = strpos((string) $field, ':');
                if ($separator !== false) {
                    $ips[] = substr((string) $field, $separator + 1);
                }
            }
        }
        return count(array_unique($ips));
    }

    /**
     * Strip port from IP address: "1.2.3.4:12345" → "1.2.3.4", "[::1]:443" → "::1"
     */
    private static function normalizeIP(string $ip): string
    {
        // [IPv6]:port
        if (preg_match('/^\[(.+)\]:\d+$/', $ip, $m)) {
            return $m[1];
        }
        // IPv4:port
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m)) {
            return $m[1];
        }
        return $ip;
    }

    /**
     * notify update (throttle control)
     */
    public function notifyUpdate(int $userId): void
    {
        Redis::sadd(self::DIRTY_USERS_KEY, (string) $userId);
    }

    public function flushDirtyUsers(int $batchSize = 500): int
    {
        $rawIds = Redis::spop(self::DIRTY_USERS_KEY, $batchSize);
        if (empty($rawIds)) {
            return 0;
        }

        $userIds = array_values(array_unique(array_filter(array_map('intval', is_array($rawIds) ? $rawIds : [$rawIds]), fn($id) => $id > 0)));
        if (empty($userIds)) {
            return 0;
        }

        $now = time();
        $nowTimestamp = now()->toDateTimeString();
        $responses = Redis::pipeline(function ($pipe) use ($userIds) {
            foreach ($userIds as $uid) {
                $pipe->hgetall(self::PREFIX . $uid);
            }
        });

        $table = (new User())->getTable();
        $countCases = [];
        $countBindings = [];
        $onlineIds = [];

        foreach ($userIds as $index => $uid) {
            $data = is_array($responses[$index] ?? null) ? $responses[$index] : [];
            $count = self::countActiveIPs($data, $now);
            $countCases[] = 'WHEN ? THEN ?';
            $countBindings[] = $uid;
            $countBindings[] = $count;
            if ($count > 0) {
                $onlineIds[] = $uid;
            }
        }

        $idPlaceholders = implode(',', array_fill(0, count($userIds), '?'));
        $sql = "UPDATE {$table} SET online_count = CASE id " . implode(' ', $countCases) . " ELSE online_count END";
        $bindings = $countBindings;

        if (!empty($onlineIds)) {
            $onlinePlaceholders = implode(',', array_fill(0, count($onlineIds), '?'));
            $sql .= ", last_online_at = CASE WHEN id IN ({$onlinePlaceholders}) THEN ? ELSE last_online_at END";
            $bindings = [...$bindings, ...$onlineIds, $nowTimestamp];
        }

        $sql .= " WHERE id IN ({$idPlaceholders})";
        $bindings = [...$bindings, ...$userIds];
        DB::update($sql, $bindings);

        return count($userIds);
    }
}

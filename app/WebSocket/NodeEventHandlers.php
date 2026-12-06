<?php

namespace App\WebSocket;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Workerman\Connection\TcpConnection;

class NodeEventHandlers
{
    public static function pushMachineNodes(int $machineId): bool
    {
        if (!NodeRegistry::getMachine($machineId)) {
            return false;
        }

        try {
            $nodes = ServerService::getMachineNodeList(ServerMachine::find($machineId));
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
        NodeRegistry::refreshMachineNodes($machineId, array_column($nodes, 'id'));
        foreach ($nodes as $item) {
            if (!empty($item['id']) && !empty($item['type'])) {
                NodeRegistry::setNodeType((int) $item['id'], (string) $item['type']);
            }
        }
        return NodeRegistry::sendMachine($machineId, 'sync.nodes', ['nodes' => $nodes]);
    }

    public static function disconnectMachine(int $machineId, string $reason = 'machine credentials revoked'): bool
    {
        $conn = NodeRegistry::getMachine($machineId);
        if (!$conn) {
            return false;
        }

        NodeRegistry::refreshMachineNodes($machineId, []);
        NodeRegistry::removeMachine($machineId, $conn);
        $conn->close(json_encode([
            'event' => 'error',
            'data' => ['message' => $reason],
        ]));
        return true;
    }

    /**
     * Handle pong heartbeat
     */
    public static function handlePong(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);
        if ($conn->syncNotifications ?? false) {
            Cache::put("node_ws_mode:{$nodeId}", ($conn->syncDelta ?? false) ? 'delta' : 'notify', 86400);
        }
    }

    /**
     * Handle node status update
     */
    public static function handleNodeStatus(TcpConnection $conn, int $nodeId, array $data): void
    {
        $cachedType = NodeRegistry::getNodeType($nodeId);
        if ($cachedType === null) {
            $node = Server::find($nodeId);
            if (!$node) return;
            $cachedType = (string) $node->type;
            NodeRegistry::setNodeType($nodeId, $cachedType);
        }

        $nodeType = strtoupper($cachedType);
        Cache::put(\App\Utils\CacheKey::get('SERVER_' . $nodeType . '_LAST_CHECK_AT', $nodeId), time(), 3600);
        ServerService::updateMetricsById($nodeId, $cachedType, $data);

        Log::debug("[WS] Node#{$nodeId} status updated");
    }

    /**
     * Handle device report from node
     * 
     * 数据格式: {"event": "report.devices", "data": {userId: [ip1, ip2, ...], ...}}
     */
    public static function handleDeviceReport(TcpConnection $conn, int $nodeId, array $data): void
    {
        $service = app(DeviceStateService::class);

        if (isset($data['devices']) && is_array($data['devices'])) {
            $data = $data['devices'];
        }

        // Get old data
        $oldDevices = $service->getNodeDevices($nodeId);

        // Calculate diff
        $removedUsers = array_diff_key($oldDevices, $data);
        $newDevices = [];

        foreach ($data as $userId => $ips) {
            if (is_numeric($userId) && is_array($ips)) {
                $newDevices[(int) $userId] = $ips;
            }
        }

        // Handle removed users
        foreach ($removedUsers as $userId => $ips) {
            $service->removeNodeDevices($nodeId, $userId);
            $service->notifyUpdate($userId);
        }

        // Handle new/updated users
        foreach ($newDevices as $userId => $ips) {
            $service->setDevices($userId, $nodeId, $ips);
        }

        // Mark for push
        Redis::sadd('device:push_pending_nodes', $nodeId);

        Log::debug("[WS] Node#{$nodeId} synced " . count($newDevices) . " users, removed " . count($removedUsers));
    }

    /**
     * Handle device state request from node
     */
    public static function handleDeviceRequest(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $users = ServerService::getAvailableUsers($node);
        $userIds = $users->pluck('id')->toArray();

        $service = app(DeviceStateService::class);
        $devices = $service->getUsersDevices($userIds);

        NodeRegistry::send($nodeId, 'sync.devices', [
            'users' => $devices,
        ]);

        Log::debug("[WS] Node#{$nodeId} requested devices, sent " . count($devices) . " users");
    }

    /**
     * Push device state to node
     */
    public static function pushDeviceStateToNode(int $nodeId, DeviceStateService $service): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $users = ServerService::getAvailableUsers($node);
        $userIds = $users->pluck('id')->toArray();
        $devices = $service->getUsersDevices($userIds);

        NodeRegistry::send($nodeId, 'sync.devices', [
            'users' => $devices
        ]);

        Log::debug("[WS] Pushed device state to node#{$nodeId}: " . count($devices) . " users");
    }

    /**
     * Push full config + users to newly connected node
     */
    public static function pushFullSync(TcpConnection $conn, Server $node): void
    {
        $nodeId = (int) $node->id;

        if ($conn->syncNotifications ?? false) {
            NodeRegistry::send($nodeId, 'sync.config', []);
            NodeRegistry::send($nodeId, 'sync.users', []);
            return;
        }

        // Push config
        $config = ServerService::buildNodeConfig($node);
        NodeRegistry::send($nodeId, 'sync.config', [
            'config' => $config,
        ]);

        // Push users
        $users = ServerService::getAvailableUsers($node)->toArray();
        NodeRegistry::send($nodeId, 'sync.users', [
            'users' => $users,
        ]);

        Log::info("[WS] Full sync pushed to node#{$nodeId}", [
            'users' => count($users),
        ]);
    }
}

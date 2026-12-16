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
use Workerman\Timer;
use Workerman\Worker;

class NodeWorker
{
    private const AUTH_TIMEOUT = 10;
    private const PING_INTERVAL = 55;

    public const HEARTBEAT_CACHE_KEY = 'ws_server:heartbeat';
    private const HEARTBEAT_INTERVAL = 10;
    private const HEARTBEAT_TTL = 30;

    private Worker $worker;

    private array $handlers = [
        'pong' => [NodeEventHandlers::class, 'handlePong'],
        'node.status' => [NodeEventHandlers::class, 'handleNodeStatus'],
        'report.devices' => [NodeEventHandlers::class, 'handleDeviceReport'],
        'request.devices' => [NodeEventHandlers::class, 'handleDeviceRequest'],
    ];

    public function __construct(string $host, int $port)
    {
        $this->worker = new Worker("websocket://{$host}:{$port}");
        $this->worker->count = 1;
        $this->worker->name = 'xboard-ws-server';
    }

    public function run(): void
    {
        $this->setupLogging();
        $this->setupCallbacks();
        Worker::runAll();
    }

    private function setupLogging(): void
    {
        $logPath = storage_path('logs');
        if (!is_dir($logPath)) {
            mkdir($logPath, 0777, true);
        }
        Worker::$logFile = $logPath . '/xboard-ws-server.log';
        Worker::$pidFile = $logPath . '/xboard-ws-server.pid';
    }

    private function setupCallbacks(): void
    {
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        $this->worker->onMessage = [$this, 'onMessage'];
        $this->worker->onClose = [$this, 'onClose'];
    }

    public function onWorkerStart(Worker $worker): void
    {
        Log::info("[WS] Worker started, pid={$worker->id}");
        $this->subscribeRedis();
        $this->setupTimers();
    }

    private function setupTimers(): void
    {
        Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        Timer::add(self::HEARTBEAT_INTERVAL, function () {
            Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        });

        Timer::add(self::PING_INTERVAL, function () {
            $seen = [];

            foreach (NodeRegistry::getConnectedNodeIds() as $nodeId) {
                $conn = NodeRegistry::get($nodeId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        $conn->send(json_encode(['event' => 'ping']));
                    }
                }
            }

            foreach (NodeRegistry::getConnectedMachineIds() as $machineId) {
                $conn = NodeRegistry::getMachine($machineId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        $conn->send(json_encode(['event' => 'ping']));
                    }
                }
            }
        });

        Timer::add(10, function () {
            try {
                $pendingNodeIds = Redis::spop('device:push_pending_nodes', 100);
                if (empty($pendingNodeIds)) {
                    return;
                }

                $service = app(DeviceStateService::class);
                foreach ($pendingNodeIds as $nodeId) {
                    $nodeId = (int) $nodeId;
                    if (NodeRegistry::get($nodeId) !== null) {
                        NodeEventHandlers::pushDeviceStateToNode($nodeId, $service);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[WS] Failed to flush pending device pushes', [
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    public function onConnect(TcpConnection $conn): void
    {
        $conn->authTimer = Timer::add(self::AUTH_TIMEOUT, function () use ($conn) {
            if (empty($conn->nodeId) && empty($conn->machineId) && empty($conn->machineNodeIds)) {
                $conn->close(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'auth timeout'],
                ]));
            }
        }, [], false);
    }

    public function onWebSocketConnect(TcpConnection $conn, $httpMessage): void
    {
        $queryString = '';
        if (is_string($httpMessage)) {
            $queryString = parse_url($httpMessage, PHP_URL_QUERY) ?? '';
        } elseif ($httpMessage instanceof \Workerman\Protocols\Http\Request) {
            $queryString = $httpMessage->queryString();
        }

        parse_str($queryString, $params);

        if (isset($conn->authTimer)) {
            Timer::del($conn->authTimer);
        }

        try {
            // 判断认证模式
            if (!empty($params['machine_id'])) {
                $this->authenticateMachine($conn, $params);
            } else {
                $this->authenticateNode($conn, $params);
            }
        } catch (\Throwable $e) {
            Log::error('[WS] Authentication handler error', [
                'error' => $e->getMessage(),
            ]);
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'internal error'],
            ]));
        }
    }

    /**
     * 旧模式：单节点认证
     */
    private function authenticateNode(TcpConnection $conn, array $params): void
    {
        $token = is_string($params['token'] ?? null) ? $params['token'] : '';
        $rawNodeId = is_scalar($params['node_id'] ?? null) ? trim((string) $params['node_id']) : '';

        // 每次认证前刷新常驻进程内 Setting 本地缓存，确保后台轮换 server_token 立即生效
        app(\App\Support\Setting::class)->resetLocalCache();
        $serverToken = (string) admin_setting('server_token', '');
        if ($token === '' || $serverToken === '' || !hash_equals($serverToken, $token)) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid token'],
            ]));
            return;
        }

        $node = $rawNodeId !== '' ? ServerService::getServer($rawNodeId, null) : null;
        if (!$node) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'node not found'],
            ]));
            return;
        }

        $realNodeId = (int) $node->id;
        $conn->nodeId = $realNodeId;
        NodeRegistry::add($realNodeId, $conn);
        Cache::put("node_ws_alive:{$realNodeId}", true, 86400);

        app(DeviceStateService::class)->clearAllNodeDevices($realNodeId);

        Log::debug("[WS] Node#{$realNodeId} connected", [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => ['node_id' => $realNodeId],
        ]));

        NodeEventHandlers::pushFullSync($conn, $node);
    }

    /**
     * 新模式：机器认证，自动注册该机器下所有已启用节点
     */
    private function authenticateMachine(TcpConnection $conn, array $params): void
    {
        $machineId = is_scalar($params['machine_id'] ?? null) ? (int) $params['machine_id'] : 0;
        $token = is_string($params['token'] ?? null) ? $params['token'] : '';

        $machine = ($machineId > 0 && $token !== '')
            ? ServerMachine::where('id', $machineId)->first()
            : null;

        if (!$machine || !$machine->is_active || !is_string($machine->token) || !hash_equals($machine->token, $token)) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid machine credentials'],
            ]));
            return;
        }

        $nodes = ServerService::getMachineNodes($machine);

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();
        NodeRegistry::addMachine($machineId, $conn);

        // 把同一个连接注册到该机器下所有节点
        $nodeIds = [];
        $deviceService = app(DeviceStateService::class);
        foreach ($nodes as $node) {
            NodeRegistry::add($node->id, $conn);
            Cache::put("node_ws_alive:{$node->id}", true, 86400);
            $deviceService->clearAllNodeDevices($node->id);
            $nodeIds[] = $node->id;
        }

        // 连接上记录所属机器和节点列表
        $conn->machineId = $machineId;
        $conn->machineNodeIds = $nodeIds;

        Log::debug("[WS] Machine#{$machineId} connected, nodes: " . implode(',', $nodeIds), [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
            'machines' => NodeRegistry::machineCount(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => [
                'machine_id' => $machineId,
                'node_ids' => $nodeIds,
            ],
        ]));

        // 为每个节点推送完整同步
        foreach ($nodes as $node) {
            NodeEventHandlers::pushFullSync($conn, $node);
        }
    }

    public function onMessage(TcpConnection $conn, $data): void
    {
        $msg = json_decode($data, true);
        if (!is_array($msg)) {
            return;
        }

        $event = $msg['event'] ?? '';

        try {
            // 机器连接：从消息中读取 node_id 来分派到具体节点
            if (!empty($conn->machineNodeIds)) {
                if ($event === 'pong') {
                    foreach ($conn->machineNodeIds as $nid) {
                        Cache::put("node_ws_alive:{$nid}", true, 86400);
                    }
                    return;
                }

                $nodeId = (int) ($msg['data']['node_id'] ?? 0);
                if ($nodeId <= 0 || !in_array($nodeId, $conn->machineNodeIds, true)) {
                    return;
                }
                if (isset($this->handlers[$event])) {
                    $handler = $this->handlers[$event];
                    $handler($conn, $nodeId, $msg['data'] ?? []);
                }
                return;
            }

            // 旧模式：单节点
            $nodeId = $conn->nodeId ?? null;
            if (isset($this->handlers[$event]) && $nodeId) {
                $handler = $this->handlers[$event];
                $handler($conn, $nodeId, $msg['data'] ?? []);
            }
        } catch (\Throwable $e) {
            Log::error('[WS] Message handler error', [
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function onClose(TcpConnection $conn): void
    {
        $service = app(DeviceStateService::class);

        // 机器模式：清理该机器及其当前仍由本连接持有的节点
        if (!empty($conn->machineId) || !empty($conn->machineNodeIds)) {
            $machineId = $conn->machineId ?? 'unknown';
            $nodeIds = $conn->machineNodeIds ?? [];
            foreach ($nodeIds as $nodeId) {
                $nodeId = (int) $nodeId;
                if (NodeRegistry::remove($nodeId, $conn)) {
                    Cache::forget("node_ws_alive:{$nodeId}");
                    $service->clearAllNodeDevices($nodeId);
                }
            }

            if (!empty($conn->machineId)) {
                NodeRegistry::removeMachine((int) $conn->machineId, $conn);
            }

            Log::debug("[WS] Machine#{$machineId} disconnected", [
                'nodes' => $nodeIds,
                'total' => NodeRegistry::count(),
                'machines' => NodeRegistry::machineCount(),
            ]);
            return;
        }

        // 旧模式：单节点
        if (!empty($conn->nodeId)) {
            $nodeId = (int) $conn->nodeId;
            $affectedUserIds = [];
            if (NodeRegistry::remove($nodeId, $conn)) {
                Cache::forget("node_ws_alive:{$nodeId}");
                $affectedUserIds = $service->clearAllNodeDevices($nodeId);
            }

            Log::debug("[WS] Node#{$nodeId} disconnected", [
                'total' => NodeRegistry::count(),
                'affected_users' => count($affectedUserIds),
            ]);
        }
    }

    private function subscribeRedis(): void
    {
        $url = config('database.redis.default.url');
        $host = config('database.redis.default.host', '127.0.0.1');
        $port = config('database.redis.default.port', 6379);
        $password = config('database.redis.default.password');
        $database = config('database.redis.default.database', 0);

        if (is_string($url) && $url !== '') {
            $parsed = parse_url($url);
            if (is_array($parsed)) {
                $host = $parsed['host'] ?? $host;
                $port = $parsed['port'] ?? $port;
                if (isset($parsed['pass'])) {
                    $password = rawurldecode($parsed['pass']);
                }
                if (isset($parsed['path']) && ltrim($parsed['path'], '/') !== '') {
                    $database = (int) ltrim($parsed['path'], '/');
                }
            }
        }

        if (str_starts_with((string) $host, '/')) {
            $redisUri = "unix://{$host}";
        } else {
            $redisUri = "redis://{$host}:{$port}";
        }

        $redis = new \Workerman\Redis\Client($redisUri);

        if ($password) {
            $redis->auth($password);
        }
        if ((int) $database > 0) {
            $redis->select((int) $database);
        }

        $prefix = config('database.redis.options.prefix', '');
        $channel = $prefix . 'node:push';

        $redis->subscribe([$channel], function ($chan, $message) {
            try {
                $payload = json_decode($message, true);
                if (!is_array($payload)) {
                    return;
                }

                $event = $payload['event'] ?? '';
                $data = $payload['data'] ?? [];

                // Machine-level events (e.g., sync.nodes, machine.disconnect)
                $machineId = $payload['machine_id'] ?? null;
                if ($machineId && $event) {
                    if ($event === 'machine.disconnect') {
                        $machineConn = NodeRegistry::getMachine((int) $machineId);
                        if ($machineConn) {
                            $machineConn->close(json_encode([
                                'event' => 'error',
                                'data' => ['message' => $data['reason'] ?? 'machine disconnected'],
                            ]));
                        }
                        return;
                    }

                    $membershipDiff = ['added' => [], 'removed' => []];
                    // Update server-side registry when node membership changes
                    if ($event === 'sync.nodes') {
                        $nodeIds = array_map('intval', array_column($data['nodes'] ?? [], 'id'));
                        $membershipDiff = NodeRegistry::refreshMachineNodes((int) $machineId, $nodeIds);
                    }

                    $sent = NodeRegistry::sendMachine((int) $machineId, $event, $data);
                    if ($sent) {
                        Log::debug("[WS] Pushed {$event} to machine#{$machineId}");
                    }

                    if ($event === 'sync.nodes') {
                        $deviceService = app(DeviceStateService::class);
                        foreach ($membershipDiff['removed'] as $removedId) {
                            Cache::forget("node_ws_alive:{$removedId}");
                            $deviceService->clearAllNodeDevices($removedId);
                        }
                        $machineConn = NodeRegistry::getMachine((int) $machineId);
                        if ($machineConn && !empty($membershipDiff['added'])) {
                            $addedServers = Server::whereIn('id', $membershipDiff['added'])->get();
                            foreach ($addedServers as $server) {
                                Cache::put("node_ws_alive:{$server->id}", true, 86400);
                                $deviceService->clearAllNodeDevices((int) $server->id);
                                NodeEventHandlers::pushFullSync($machineConn, $server);
                            }
                        }
                    }
                    return;
                }

                // Per-node events
                $nodeId = $payload['node_id'] ?? null;
                if (!$nodeId || !$event) {
                    return;
                }

                $sent = NodeRegistry::send((int) $nodeId, $event, $data);
                if ($sent) {
                    Log::debug("[WS] Pushed {$event} to node#{$nodeId}");
                }
            } catch (\Throwable $e) {
                Log::error('[WS] Redis subscribe callback error', [
                    'error' => $e->getMessage(),
                ]);
            }
        });

        Log::info("[WS] Subscribed to Redis channel: {$channel}");
    }
}

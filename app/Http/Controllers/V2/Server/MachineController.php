<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Services\ServerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * machine controller
 */
class MachineController extends Controller
{
    /**
     * get nodes list for machine
     */
    public function nodes(Request $request): Response
    {
        $machine = $this->authenticateMachine($request);

        $payload = [
            'nodes' => ServerService::getMachineNodeList($machine),
            ($request->integer('config_format') === 2 ? 'sync' : 'base_config') => ServerService::syncPolicy(),
        ];

        $body = json_encode($payload);
        $eTag = sha1($body);
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }

        return response($body, 200)
            ->header('Content-Type', 'application/json')
            ->header('ETag', "\"{$eTag}\"");
    }

    /**
     * report machine status
     */
    public function status(Request $request): JsonResponse
    {
        $machine = $this->authenticateMachine($request);
        $this->recordMachineStatus($machine, $request->all());

        return response()->json(['data' => true]);
    }

    public function report(Request $request): JsonResponse
    {
        $machine = $this->authenticateMachine($request);

        $request->validate([
            'status' => 'sometimes|array',
            'nodes' => 'sometimes|array',
        ]);

        $results = [];
        $sharedStatus = $request->input('status');
        if (is_array($sharedStatus) && !empty($sharedStatus)) {
            $results['machine'] = $this->reportPart(function () use ($machine, $sharedStatus) {
                $this->recordMachineStatus($machine, $sharedStatus);
                return [];
            });
        }

        $nodePayloads = $request->input('nodes', []);
        $nodeResults = [];
        if (is_array($nodePayloads) && !empty($nodePayloads)) {
            $servers = Server::where('machine_id', $machine->id)
                ->where('enabled', true)
                ->get()
                ->keyBy('id');

            foreach ($nodePayloads as $rawNodeId => $payload) {
                $nodeId = (int) $rawNodeId;
                $node = $servers->get($nodeId);
                if (!$node || !is_array($payload)) {
                    $nodeResults[$rawNodeId] = [
                        'status' => ['ok' => false, 'code' => !$node ? 404 : 422],
                    ];
                    continue;
                }

                $entry = [];
                $hasTraffic = array_key_exists('traffic', $payload)
                    || array_key_exists('report_stream', $payload)
                    || array_key_exists('report_seq', $payload);
                if ($hasTraffic) {
                    $entry['traffic'] = $this->reportPart(function () use ($node, $payload) {
                        $batch = Validator::make($payload, [
                            'report_stream' => 'required|uuid',
                            'report_seq' => 'required|integer|min:1',
                            'traffic' => 'required|array|min:1',
                            'traffic.*' => 'required|array|size:2',
                            'traffic.*.0' => 'required|integer|min:0',
                            'traffic.*.1' => 'required|integer|min:0',
                        ])->validate();

                        ServerService::processTrafficReport(
                            $node,
                            $batch['traffic'],
                            $batch['report_stream'],
                            (int) $batch['report_seq']
                        );

                        return [
                            'report_stream' => $batch['report_stream'],
                            'report_seq' => (int) $batch['report_seq'],
                        ];
                    });
                }

                $hasStatus = array_key_exists('alive', $payload)
                    || array_key_exists('online', $payload)
                    || array_key_exists('status', $payload)
                    || array_key_exists('metrics', $payload)
                    || (is_array($sharedStatus) && !empty($sharedStatus));
                if ($hasStatus) {
                    $entry['status'] = $this->reportPart(function () use ($node, $payload, $sharedStatus) {
                        Validator::make($payload, [
                            'alive' => 'sometimes|array',
                            'online' => 'sometimes|array',
                            'status' => 'sometimes|array',
                            'metrics' => 'sometimes|array',
                        ])->validate();

                        ServerService::touchNode($node);

                        if (isset($payload['alive']) && is_array($payload['alive']) && !empty($payload['alive'])) {
                            ServerService::processAlive($node->id, $payload['alive']);
                        }
                        if (isset($payload['online']) && is_array($payload['online']) && !empty($payload['online'])) {
                            ServerService::processOnline($node, $payload['online']);
                        }
                        $nodeStatus = isset($payload['status']) && is_array($payload['status']) && !empty($payload['status'])
                            ? $payload['status']
                            : (is_array($sharedStatus) && !empty($sharedStatus) ? $sharedStatus : null);
                        if ($nodeStatus !== null) {
                            ServerService::processStatus($node, $nodeStatus);
                        }
                        if (isset($payload['metrics']) && is_array($payload['metrics']) && !empty($payload['metrics'])) {
                            ServerService::updateMetrics($node, $payload['metrics']);
                        }

                        return [];
                    });
                }

                $nodeResults[$rawNodeId] = (object) $entry;
            }
        }

        $results['nodes'] = (object) $nodeResults;

        return response()->json(['results' => (object) $results]);
    }

    private function recordMachineStatus(ServerMachine $machine, array $input): void
    {
        $data = Validator::make($input, [
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'nullable|integer|min:0',
            'swap.used' => 'nullable|integer|min:0',
            'disk.total' => 'nullable|integer|min:0',
            'disk.used' => 'nullable|integer|min:0',
            'net.in_speed' => 'nullable|numeric|min:0',
            'net.out_speed' => 'nullable|numeric|min:0',
        ])->validate();

        $recordedAt = now()->timestamp;

        $loadStatus = [
            'cpu' => (float) $data['cpu'],
            'mem' => [
                'total' => (int) data_get($data, 'mem.total', 0),
                'used' => (int) data_get($data, 'mem.used', 0),
            ],
            'swap' => [
                'total' => (int) data_get($data, 'swap.total', 0),
                'used' => (int) data_get($data, 'swap.used', 0),
            ],
            'disk' => [
                'total' => (int) data_get($data, 'disk.total', 0),
                'used' => (int) data_get($data, 'disk.used', 0),
            ],
            'updated_at' => $recordedAt,
        ];

        $netInSpeed = data_get($data, 'net.in_speed');
        $netOutSpeed = data_get($data, 'net.out_speed');

        if ($netInSpeed !== null && $netOutSpeed !== null) {
            $loadStatus['net'] = [
                'in_speed' => (float) $netInSpeed,
                'out_speed' => (float) $netOutSpeed,
            ];
        }

        $machine->forceFill([
            'load_status' => $loadStatus,
            'last_seen_at' => $recordedAt,
        ])->save();

        $historyData = [
            'machine_id' => $machine->id,
            'cpu' => (float) $data['cpu'],
            'mem_total' => (int) data_get($data, 'mem.total', 0),
            'mem_used' => (int) data_get($data, 'mem.used', 0),
            'disk_total' => (int) data_get($data, 'disk.total', 0),
            'disk_used' => (int) data_get($data, 'disk.used', 0),
            'recorded_at' => $recordedAt,
        ];

        if ($netInSpeed !== null && $netOutSpeed !== null) {
            $historyData['net_in_speed'] = (float) $netInSpeed;
            $historyData['net_out_speed'] = (float) $netOutSpeed;
        }

        ServerMachineLoadHistory::create($historyData);

        // Time-based cleanup: keep 24h of data, runs on ~5% of requests
        if (random_int(1, 20) === 1) {
            ServerMachineLoadHistory::query()
                ->where('machine_id', $machine->id)
                ->where('recorded_at', '<', now()->subDay()->timestamp)
                ->delete();
        }
    }

    private function reportPart(callable $process): array
    {
        try {
            return ['ok' => true] + $process();
        } catch (ValidationException $e) {
            return ['ok' => false, 'code' => $e->status];
        } catch (HttpExceptionInterface $e) {
            return ['ok' => false, 'code' => $e->getStatusCode()];
        } catch (Throwable $e) {
            report($e);
            return ['ok' => false, 'code' => 500];
        }
    }

    private function authenticateMachine(Request $request): ServerMachine
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '' && !$request->filled('token')) {
            $request->merge(['token' => $bearer]);
        }

        $request->validate([
            'machine_id' => 'required|integer',
            'token' => 'required|string',
        ]);

        $machine = ServerMachine::find((int) $request->input('machine_id'));
        $token = (string) $request->input('token');

        if (!$machine || !$machine->is_active || $machine->token === '' || !hash_equals((string) $machine->token, $token)) {
            abort(403, 'Machine not found or disabled', ['X-Xboard-Machine-State' => 'unavailable']);
        }

        ServerService::touchMachine($machine);

        return $machine;
    }
}

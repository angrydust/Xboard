<?php

namespace App\Observers;

use App\Models\Server;
use App\Services\NodeSyncService;
use Illuminate\Support\Facades\DB;

class ServerObserver
{
    public function created(Server $server): void
    {
        $machineId = $server->machine_id ? (int) $server->machine_id : null;
        if ($machineId) {
            DB::afterCommit(function () use ($machineId) {
                $this->notifyMachineNodesChanged($machineId);
            });
        }
    }

    public function updated(Server $server): void
    {
        // Capture original machine_id before finishSave() calls syncOriginal(),
        // then defer notifications until the transaction commits.
        $serverId = (int) $server->id;
        $groupChanged = $server->wasChanged('group_ids');
        $configChanged = !$groupChanged && $server->wasChanged([
            'server_port',
            'protocol_settings',
            'type',
            'route_ids',
            'custom_outbounds',
            'custom_routes',
            'cert_config',
        ]);
        $machineChanged = $server->wasChanged(['machine_id', 'enabled']);
        $newMachineId = $server->machine_id ? (int) $server->machine_id : null;
        $oldMachineId = $server->getOriginal('machine_id') ? (int) $server->getOriginal('machine_id') : null;

        if (!$groupChanged && !$configChanged && !$machineChanged) {
            return;
        }

        DB::afterCommit(function () use ($serverId, $groupChanged, $configChanged, $machineChanged, $newMachineId, $oldMachineId) {
            if ($groupChanged) {
                NodeSyncService::notifyFullSync($serverId);
            } elseif ($configChanged) {
                NodeSyncService::notifyConfigUpdated($serverId);
            }

            if ($machineChanged) {
                $this->notifyMachineChange($newMachineId, $oldMachineId);
            }
        });
    }

    public function deleted(Server $server): void
    {
        $oldMachineId = $server->getOriginal('machine_id') ?: $server->machine_id;
        if ($oldMachineId) {
            $machineId = (int) $oldMachineId;
            DB::afterCommit(function () use ($machineId) {
                $this->notifyMachineChange(null, $machineId);
            });
        }
    }

    private function notifyMachineChange(?int $newMachineId, ?int $oldMachineId): void
    {
        $notified = [];

        if ($oldMachineId) {
            NodeSyncService::notifyMachineNodesChanged($oldMachineId);
            $notified[] = $oldMachineId;
        }

        if ($newMachineId && !in_array($newMachineId, $notified, true)) {
            NodeSyncService::notifyMachineNodesChanged($newMachineId);
        }
    }

    private function notifyMachineNodesChanged(?int $machineId): void
    {
        if ($machineId) {
            NodeSyncService::notifyMachineNodesChanged($machineId);
        }
    }
}

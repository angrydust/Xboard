<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class CheckTrafficExceeded extends Command
{
    protected $signature = 'check:traffic-exceeded';
    protected $description = '检查流量超标用户并通知节点';

    public function handle()
    {
        $batchSize = 500;
        $totalChecked = 0;
        $totalExceeded = 0;
        $notifiedCount = 0;
        $serversByGroup = [];

        while (true) {
            $rawBatch = Redis::srandmember('traffic:pending_check', $batchSize);
            if (empty($rawBatch)) {
                break;
            }
            $rawBatch = is_array($rawBatch) ? $rawBatch : [$rawBatch];
            $pendingUserIds = array_values(array_unique(array_filter(array_map('intval', $rawBatch), static fn (int $id) => $id > 0)));
            $totalChecked += count($pendingUserIds);

            if (!empty($pendingUserIds)) {
                $exceededUsers = User::toBase()
                    ->whereIn('id', $pendingUserIds)
                    ->whereRaw('u + d >= transfer_enable')
                    ->where('transfer_enable', '>', 0)
                    ->where('banned', 0)
                    ->select(['id', 'group_id'])
                    ->get();

                $totalExceeded += $exceededUsers->count();

                if ($exceededUsers->isNotEmpty()) {
                    $groupedUsers = $exceededUsers->groupBy('group_id');

                    foreach ($groupedUsers as $groupId => $users) {
                        if (!$groupId) {
                            continue;
                        }

                        $userIdsInGroup = $users->pluck('id')->toArray();
                        if (!array_key_exists($groupId, $serversByGroup)) {
                            $serversByGroup[$groupId] = Server::whereJsonContains('group_ids', (string) $groupId)->get();
                        }

                        foreach ($serversByGroup[$groupId] as $server) {
                            if (!NodeSyncService::isNodeOnline($server->id)) {
                                continue;
                            }

                            NodeSyncService::push($server->id, 'sync.user.delta', [
                                'action' => 'remove',
                                'users' => array_map(fn($id) => ['id' => $id], $userIdsInGroup),
                            ]);
                            $notifiedCount++;
                        }
                    }
                }
            }

            // 仅在当前批次查询与推送成功后才从 Redis 集合移除，避免异常丢用户
            Redis::srem('traffic:pending_check', ...$rawBatch);

            if (count($rawBatch) < $batchSize) {
                break;
            }
        }

        if ($totalChecked > 0) {
            $this->info("Checked {$totalChecked} users, notified {$notifiedCount} nodes for {$totalExceeded} exceeded users.");
        }
    }
}

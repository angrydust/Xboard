<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\TrafficResetService;
use Illuminate\Support\Facades\DB;

class UserObserver
{
  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
  }

  public function updated(User $user): void
  {
    // Capture original values synchronously before finishSave() calls syncOriginal(),
    // then defer side effects until the surrounding DB transaction commits.
    $syncFields = ['group_id', 'uuid', 'speed_limit', 'device_limit', 'banned', 'expired_at', 'transfer_enable', 'u', 'd', 'plan_id'];
    $needsSync = $user->wasChanged($syncFields);
    $oldGroupId = $user->wasChanged('group_id') ? $user->getOriginal('group_id') : null;
    $needsRecalc = $user->wasChanged(['plan_id', 'expired_at']);
    $userId = (int) $user->id;

    if (!$needsSync && !$needsRecalc) {
      return;
    }

    DB::afterCommit(function () use ($userId, $oldGroupId, $needsSync, $needsRecalc) {
      if ($needsRecalc) {
        $freshUser = User::find($userId);
        if ($freshUser) {
          $this->recalculateNextResetAt($freshUser);
        }
      }

      if ($needsSync) {
        NodeUserSyncJob::dispatch($userId, 'updated', $oldGroupId !== null ? (int) $oldGroupId : null);
      }
    });
  }

  public function created(User $user): void
  {
    $userId = (int) $user->id;
    DB::afterCommit(function () use ($userId) {
      $freshUser = User::find($userId);
      if ($freshUser) {
        $this->recalculateNextResetAt($freshUser);
      }
      NodeUserSyncJob::dispatch($userId, 'created');
    });
  }

  public function deleted(User $user): void
  {
    $groupId = $user->getOriginal('group_id') ?? $user->group_id;
    if ($groupId) {
      $userId = (int) $user->id;
      $oldGroupId = (int) $groupId;
      DB::afterCommit(function () use ($userId, $oldGroupId) {
        NodeUserSyncJob::dispatch($userId, 'deleted', $oldGroupId);
      });
    }
  }

  /**
   * 根据当前用户状态重新计算 next_reset_at
   */
  private function recalculateNextResetAt(User $user): void
  {
    $user->refresh();
    User::withoutEvents(function () use ($user) {
      $nextResetTime = $this->trafficResetService->calculateNextResetTime($user);
      $user->next_reset_at = $nextResetTime?->timestamp;
      $user->save();
    });
  }
}
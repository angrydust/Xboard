<?php

namespace App\Console\Commands;

use App\Models\CommissionLog;
use Illuminate\Console\Command;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CheckCommission extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:commission';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '返佣服务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->autoCheck();
        $this->autoPayCommission();
    }

    public function autoCheck()
    {
        if ((int)admin_setting('commission_auto_check_enable', 1)) {
            Order::where('commission_status', 0)
                ->where('invite_user_id', '!=', NULL)
                ->where('status', 3)
                ->where('updated_at', '<=', strtotime('-3 day', time()))
                ->update([
                    'commission_status' => 1
                ]);
        }
    }

    public function autoPayCommission()
    {
        $orderIds = Order::where('commission_status', 1)
            ->where('status', Order::STATUS_COMPLETED)
            ->whereNotNull('invite_user_id')
            ->pluck('id');

        foreach ($orderIds as $orderId) {
            try {
                DB::beginTransaction();
                $order = Order::whereKey($orderId)
                    ->where('commission_status', 1)
                    ->where('status', Order::STATUS_COMPLETED)
                    ->whereNotNull('invite_user_id')
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    DB::rollBack();
                    continue;
                }

                // 防止重复发放佣金
                if (CommissionLog::where('trade_no', $order->trade_no)->exists()) {
                    $order->commission_status = 2;
                    $order->save();
                    DB::commit();
                    continue;
                }

                if (!$this->payHandle($order->invite_user_id, $order)) {
                    DB::rollBack();
                    continue;
                }
                $order->commission_status = 2;
                if (!$order->save()) {
                    DB::rollBack();
                    continue;
                }
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
        }
    }

    public function payHandle($inviteUserId, Order $order)
    {
        $level = 3;
        if ((int)admin_setting('commission_distribution_enable', 0)) {
            $commissionShareLevels = [
                0 => (int)admin_setting('commission_distribution_l1'),
                1 => (int)admin_setting('commission_distribution_l2'),
                2 => (int)admin_setting('commission_distribution_l3')
            ];
        } else {
            $commissionShareLevels = [
                0 => 100
            ];
        }
        $visited = [(int) $order->user_id];
        for ($l = 0; $l < $level; $l++) {
            if (!$inviteUserId || in_array((int) $inviteUserId, $visited, true)) {
                break;
            }
            $inviter = User::whereKey($inviteUserId)->lockForUpdate()->first();
            if (!$inviter) {
                break;
            }
            $visited[] = (int) $inviter->id;
            $nextInviteUserId = $inviter->invite_user_id;

            if (!isset($commissionShareLevels[$l])) {
                $inviteUserId = $nextInviteUserId;
                continue;
            }
            $commissionBalance = (int) round($order->commission_balance * ($commissionShareLevels[$l] / 100));
            if ($commissionBalance <= 0) {
                $inviteUserId = $nextInviteUserId;
                continue;
            }
            if ((int)admin_setting('withdraw_close_enable', 0)) {
                $inviter->increment('balance', $commissionBalance);
            } else {
                $inviter->increment('commission_balance', $commissionBalance);
            }
            CommissionLog::create([
                'invite_user_id' => $inviter->id,
                'user_id' => $order->user_id,
                'trade_no' => $order->trade_no,
                'order_amount' => $order->total_amount,
                'get_amount' => $commissionBalance
            ]);
            // update order actual commission balance
            $order->actual_commission_balance = ($order->actual_commission_balance ?? 0) + $commissionBalance;
            $inviteUserId = $nextInviteUserId;
        }
        return true;
    }

}

<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ComissionLogResource;
use App\Http\Resources\InviteCodeResource;
use App\Models\CommissionLog;
use App\Models\InviteCode;
use App\Models\Order;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InviteController extends Controller
{
    public function save(Request $request)
    {
        $userId = (int) $request->user()->id;
        $limit = (int) admin_setting('invite_gen_limit', 5);

        $created = DB::transaction(function () use ($userId, $limit): bool {
            // Serialize concurrent invite code creation for the same user
            User::whereKey($userId)->lockForUpdate()->first();

            if (InviteCode::where('user_id', $userId)->where('status', 0)->count() >= $limit) {
                return false;
            }

            $this->createUniqueInviteCode($userId);
            return true;
        });

        if (!$created) {
            return $this->fail([400, __('The maximum number of creations has been reached')]);
        }

        return $this->success(true);
    }

    /**
     * Persist an unused invite code and retry on unique-key collision.
     */
    private function createUniqueInviteCode(int $userId, int $maxAttempts = 16): InviteCode
    {
        for ($i = 0; $i < $maxAttempts; $i++) {
            $code = Helper::randomChar(8);
            if (InviteCode::where('code', $code)->exists()) {
                continue;
            }

            try {
                return DB::transaction(function () use ($userId, $code): InviteCode {
                    $inviteCode = new InviteCode();
                    $inviteCode->user_id = $userId;
                    $inviteCode->code = $code;
                    $inviteCode->save();
                    return $inviteCode;
                });
            } catch (QueryException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if ($sqlState === '23000' || $sqlState === '23505') {
                    continue;
                }
                throw $e;
            }
        }

        throw new ApiException(__('Invite code generation failed, please try again'));
    }

    public function details(Request $request)
    {
        $current = $request->input('current') ? $request->input('current') : 1;
        $pageSize = $request->input('page_size') >= 10 ? $request->input('page_size') : 10;
        $builder = CommissionLog::where('invite_user_id', $request->user()->id)
            ->where('get_amount', '>', 0)
            ->orderBy('created_at', 'DESC');
        $total = $builder->count();
        $details = $builder->forPage($current, $pageSize)
            ->get();
        return response([
            'data' => ComissionLogResource::collection($details),
            'total' => $total
        ]);
    }

    public function fetch(Request $request)
    {
        $commission_rate = admin_setting('invite_commission', 10);
        $user = User::find($request->user()->id)
                ->load(['codes' => fn($query) => $query->where('status', 0)]);
        if ($user->commission_rate) {
            $commission_rate = $user->commission_rate;
        }
        $uncheck_commission_balance = (int)Order::where('status', 3)
            ->where('commission_status', 0)
            ->where('invite_user_id', $user->id)
            ->sum('commission_balance');
        if (admin_setting('commission_distribution_enable', 0)) {
            $uncheck_commission_balance = $uncheck_commission_balance * (admin_setting('commission_distribution_l1') / 100);
        }
        $stat = [
            //已注册用户数
            (int)User::where('invite_user_id', $user->id)->count(),
            //有效的佣金
            (int)CommissionLog::where('invite_user_id', $user->id)
                ->sum('get_amount'),
            //确认中的佣金
            $uncheck_commission_balance,
            //佣金比例
            (int)$commission_rate,
            //可用佣金
            (int)$user->commission_balance
        ];
        $data = [
            'codes' => InviteCodeResource::collection($user->codes),
            'stat' => $stat
        ];
        return $this->success($data);
    }
}

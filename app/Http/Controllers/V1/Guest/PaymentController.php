<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Plugin\HookManager;

class PaymentController extends Controller
{
    public function notify($method, $uuid, Request $request)
    {
        HookManager::call('payment.notify.before', [$method, $uuid, $request]);
        try {
            $paymentService = new PaymentService($method, null, $uuid);
            $verify = $paymentService->notify($request->input());
            if (!$verify || !is_array($verify)) {
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            if (!empty($verify['ignored'])) {
                return $verify['custom_result'] ?? 'success';
            }
            if (empty($verify['trade_no']) || empty($verify['callback_no'])) {
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            HookManager::call('payment.notify.verified', $verify);
            $paidAmount = isset($verify['paid_amount']) && is_numeric($verify['paid_amount'])
                ? (int) $verify['paid_amount']
                : null;
            if (!$this->handle($verify['trade_no'], $verify['callback_no'], $paymentService->getPaymentId(), $paidAmount)) {
                return $this->fail([400, 'handle error']);
            }
            return (isset($verify['custom_result']) ? $verify['custom_result'] : 'success');
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, 'fail']);
        }
    }

    private function handle($tradeNo, $callbackNo, ?int $paymentId = null, ?int $paidAmount = null): bool
    {
        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            Log::warning('Payment callback rejected: order not found', ['trade_no' => $tradeNo]);
            return false;
        }
        if ($order->status !== Order::STATUS_PENDING)
            return true;
        if ($paymentId !== null && $order->payment_id !== null && (int) $order->payment_id !== $paymentId) {
            Log::warning('Payment callback rejected: payment channel mismatch', [
                'trade_no' => $tradeNo,
                'expected_payment_id' => $order->payment_id,
                'actual_payment_id' => $paymentId,
            ]);
            return false;
        }
        if ($paidAmount !== null) {
            $expectedAmount = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
            if ($paidAmount < $expectedAmount) {
                Log::warning('Payment callback rejected: paid amount mismatch', [
                    'trade_no' => $tradeNo,
                    'expected_amount' => $expectedAmount,
                    'paid_amount' => $paidAmount,
                ]);
                return false;
            }
        }
        $orderService = new OrderService($order);
        if (!$orderService->paid($callbackNo)) {
            return false;
        }

        HookManager::call('payment.notify.success', $order);
        return true;
    }
}

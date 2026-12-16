<?php

namespace Plugin\CoinPayments;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['CoinPayments'] = [
                    'name' => $this->getConfig('display_name', 'CoinPayments'),
                    'icon' => $this->getConfig('icon', '💰'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'coinpayments_merchant_id' => [
                'label' => 'Merchant ID',
                'type' => 'string',
                'required' => true,
                'description' => '商户 ID，填写您在 Account Settings 中得到的 ID'
            ],
            'coinpayments_ipn_secret' => [
                'label' => 'IPN Secret',
                'type' => 'string',
                'required' => true,
                'description' => '通知密钥，填写您在 Merchant Settings 中自行设置的值'
            ],
            'coinpayments_currency' => [
                'label' => '货币代码',
                'type' => 'string',
                'required' => true,
                'description' => '填写您的货币代码（大写），建议与 Merchant Settings 中的值相同'
            ]
        ];
    }

    public function pay($order): array
    {
        $parseUrl = parse_url($order['return_url']);
        $port = isset($parseUrl['port']) ? ":{$parseUrl['port']}" : '';
        $successUrl = "{$parseUrl['scheme']}://{$parseUrl['host']}{$port}";

        $params = [
            'cmd' => '_pay_simple',
            'reset' => 1,
            'merchant' => $this->getConfig('coinpayments_merchant_id'),
            'item_name' => $order['trade_no'],
            'item_number' => $order['trade_no'],
            'want_shipping' => 0,
            'currency' => $this->getConfig('coinpayments_currency'),
            'amountf' => sprintf('%.2f', $order['total_amount'] / 100),
            'success_url' => $successUrl,
            'cancel_url' => $order['return_url'],
            'ipn_url' => $order['notify_url']
        ];

        $params_string = http_build_query($params);

        return [
            'type' => 1,
            'data' => 'https://www.coinpayments.net/index.php?' . $params_string
        ];
    }

    public function notify($params): array
    {
        $expectedMerchant = trim((string) $this->getConfig('coinpayments_merchant_id'));
        $ipnSecret = trim((string) $this->getConfig('coinpayments_ipn_secret'));
        if ($expectedMerchant === '' || $ipnSecret === '') {
            throw new ApiException('CoinPayments IPN is not configured', 500);
        }

        $merchant = (string) ($params['merchant'] ?? '');
        if ($merchant === '' || !hash_equals($expectedMerchant, $merchant)) {
            throw new ApiException('No or incorrect Merchant ID passed', 400);
        }

        $signHeader = trim((string) request()->header('HMAC', ''));
        $rawContent = (string) request()->getContent();

        $signatureValid = false;
        if ($signHeader !== '') {
            if ($rawContent !== '') {
                $rawHmac = hash_hmac('sha512', $rawContent, $ipnSecret);
                $signatureValid = hash_equals($rawHmac, $signHeader);
            }
            if (!$signatureValid) {
                $sortedParams = $params;
                ksort($sortedParams);
                $fallbackHmac = hash_hmac('sha512', http_build_query($sortedParams), $ipnSecret);
                $signatureValid = hash_equals($fallbackHmac, $signHeader);
            }
        }

        if (!$signatureValid) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        $status = (int) ($params['status'] ?? 0);
        if ($status >= 100 || $status === 2) {
            $expectedCurrency = strtoupper(trim((string) $this->getConfig('coinpayments_currency')));
            $actualCurrency = strtoupper(trim((string) ($params['currency1'] ?? '')));
            if ($expectedCurrency === '' || $actualCurrency !== $expectedCurrency) {
                throw new ApiException('Currency mismatch', 400);
            }
            if (!isset($params['amount1']) || !is_numeric($params['amount1']) || (float) $params['amount1'] < 0) {
                throw new ApiException('Invalid payment amount', 400);
            }
            $tradeNo = (string) ($params['item_number'] ?? '');
            $callbackNo = (string) ($params['txn_id'] ?? '');
            if ($tradeNo === '' || $callbackNo === '') {
                throw new ApiException('Missing transaction identifiers', 400);
            }

            return [
                'trade_no' => $tradeNo,
                'callback_no' => $callbackNo,
                'paid_amount' => (int) round((float) $params['amount1'] * 100),
                'custom_result' => 'IPN OK',
            ];
        } else if ($status < 0) {
            throw new ApiException('Payment Timed Out or Error', 400);
        } else {
            return [
                'ignored' => true,
                'custom_result' => 'IPN OK: pending',
            ];
        }
    }
} 
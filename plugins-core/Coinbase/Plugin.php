<?php

namespace Plugin\Coinbase;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['Coinbase'] = [
                    'name' => $this->getConfig('display_name', 'Coinbase'),
                    'icon' => $this->getConfig('icon', '🪙'),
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
            'coinbase_url' => [
                'label' => '接口地址',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API地址'
            ],
            'coinbase_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API密钥'
            ],
            'coinbase_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook签名验证密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'name' => '订阅套餐',
            'description' => '订单号 ' . $order['trade_no'],
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => sprintf('%.2f', $order['total_amount'] / 100),
                'currency' => 'CNY'
            ],
            'metadata' => [
                "outTradeNo" => $order['trade_no'],
            ],
        ];

        $params_string = http_build_query($params);
        $ret_raw = $this->curlPost($this->getConfig('coinbase_url'), $params_string);
        $ret = @json_decode($ret_raw, true);

        if (empty($ret['data']['hosted_url'])) {
            throw new ApiException("error!");
        }
        
        return [
            'type' => 1,
            'data' => $ret['data']['hosted_url'],
        ];
    }

    public function notify($params): array
    {
        $webhookKey = trim((string) $this->getConfig('coinbase_webhook_key'));
        if ($webhookKey === '') {
            throw new ApiException('Webhook key is not configured', 500);
        }

        $rawPayload = (string) request()->getContent();
        $trimmedPayload = trim($rawPayload);
        $json_param = json_decode($trimmedPayload, true);
        if (!is_array($json_param)) {
            throw new ApiException('Invalid webhook payload', 400);
        }

        $signatureHeader = trim((string) request()->header('X-Cc-Webhook-Signature', ''));
        $rawSignature = \hash_hmac('sha256', $rawPayload, $webhookKey);
        $trimmedSignature = \hash_hmac('sha256', $trimmedPayload, $webhookKey);

        if (
            $signatureHeader === ''
            || (!$this->hashEqual($rawSignature, $signatureHeader) && !$this->hashEqual($trimmedSignature, $signatureHeader))
        ) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        $eventType = (string) ($json_param['event']['type'] ?? '');
        if (!in_array($eventType, ['charge:confirmed', 'charge:resolved'], true)) {
            return [
                'ignored' => true,
                'custom_result' => 'success',
            ];
        }

        $out_trade_no = (string) ($json_param['event']['data']['metadata']['outTradeNo'] ?? '');
        $pay_trade_no = (string) ($json_param['event']['id'] ?? '');
        if ($out_trade_no === '' || $pay_trade_no === '') {
            throw new ApiException('Invalid webhook event data', 400);
        }

        $localPricing = $json_param['event']['data']['pricing']['local'] ?? null;
        if (!is_array($localPricing) || strtoupper((string) ($localPricing['currency'] ?? '')) !== 'CNY' || !is_numeric($localPricing['amount'] ?? null)) {
            throw new ApiException('Invalid charge pricing data', 400);
        }

        return [
            'trade_no' => $out_trade_no,
            'callback_no' => $pay_trade_no,
            'paid_amount' => (int) round((float) $localPricing['amount'] * 100),
        ];
    }

    private function curlPost($url, $params = false)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
        curl_setopt(
            $ch,
            CURLOPT_HTTPHEADER,
            array('X-CC-Api-Key:' . $this->getConfig('coinbase_api_key'), 'X-CC-Version: 2018-03-22')
        );
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }

    private function hashEqual($str1, $str2)
    {
        if (function_exists('hash_equals')) {
            return \hash_equals($str1, $str2);
        }

        if (strlen($str1) != strlen($str2)) {
            return false;
        } else {
            $res = $str1 ^ $str2;
            $ret = 0;

            for ($i = strlen($res) - 1; $i >= 0; $i--) {
                $ret |= ord($res[$i]);
            }
            return !$ret;
        }
    }
} 
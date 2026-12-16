<?php

namespace Plugin\Btcpay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['BTCPay'] = [
                    'name' => $this->getConfig('display_name', 'BTCPay'),
                    'icon' => $this->getConfig('icon', '₿'),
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
            'btcpay_url' => [
                'label' => 'API接口所在网址',
                'type' => 'string',
                'required' => true,
                'description' => '包含最后的斜杠，例如：https://your-btcpay.com/'
            ],
            'btcpay_storeId' => [
                'label' => 'Store ID',
                'type' => 'string',
                'required' => true,
                'description' => 'BTCPay商店标识符'
            ],
            'btcpay_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => '个人设置中的API KEY(非商店设置中的)'
            ],
            'btcpay_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook通知密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'jsonResponse' => true,
            'amount' => sprintf('%.2f', $order['total_amount'] / 100),
            'currency' => 'CNY',
            'metadata' => [
                'orderId' => $order['trade_no']
            ]
        ];

        $params_string = @json_encode($params);
        $ret_raw = $this->curlPost($this->getConfig('btcpay_url') . 'api/v1/stores/' . $this->getConfig('btcpay_storeId') . '/invoices', $params_string);
        $ret = @json_decode($ret_raw, true);

        if (empty($ret['checkoutLink'])) {
            throw new ApiException("error!");
        }
        
        return [
            'type' => 1,
            'data' => $ret['checkoutLink'],
        ];
    }

    public function notify($params): array|bool
    {
        $webhookKey = trim((string) $this->getConfig('btcpay_webhook_key'));
        if ($webhookKey === '') {
            throw new ApiException('Webhook key is not configured', 500);
        }

        $rawPayload = (string) request()->getContent();
        $trimmedPayload = trim($rawPayload);
        $signatureHeader = trim((string) request()->header('Btcpay-Sig', ''));
        $json_param = json_decode($trimmedPayload, true);
        if (!is_array($json_param)) {
            throw new ApiException('Invalid webhook payload', 400);
        }

        $rawSignature = "sha256=" . \hash_hmac('sha256', $rawPayload, $webhookKey);
        $trimmedSignature = "sha256=" . \hash_hmac('sha256', $trimmedPayload, $webhookKey);

        if (
            $signatureHeader === ''
            || (!$this->hashEqual($rawSignature, $signatureHeader) && !$this->hashEqual($trimmedSignature, $signatureHeader))
        ) {
            throw new ApiException('HMAC signature does not match', 400);
        }

        if (($json_param['type'] ?? '') !== 'InvoiceSettled') {
            return [
                'ignored' => true,
                'custom_result' => 'success',
            ];
        }

        $invoiceId = (string) ($json_param['invoiceId'] ?? '');
        if ($invoiceId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $invoiceId)) {
            throw new ApiException('Invalid invoiceId', 400);
        }

        $context = stream_context_create(array(
            'http' => array(
                'method' => 'GET',
                'header' => "Authorization:" . "token " . $this->getConfig('btcpay_api_key') . "\r\n"
            )
        ));

        $invoiceRaw = @file_get_contents(
            rtrim((string) $this->getConfig('btcpay_url'), '/') . '/api/v1/stores/' . rawurlencode((string) $this->getConfig('btcpay_storeId')) . '/invoices/' . rawurlencode($invoiceId),
            false,
            $context
        );
        $invoiceDetail = is_string($invoiceRaw) ? json_decode($invoiceRaw, true) : null;
        if (!is_array($invoiceDetail)) {
            throw new ApiException('Failed to fetch BTCPay invoice', 400);
        }

        if (($invoiceDetail['status'] ?? '') !== 'Settled') {
            return [
                'ignored' => true,
                'custom_result' => 'success',
            ];
        }

        if (strtoupper((string) ($invoiceDetail['currency'] ?? '')) !== 'CNY' || !is_numeric($invoiceDetail['amount'] ?? null)) {
            throw new ApiException('Invalid BTCPay invoice amount or currency', 400);
        }

        $out_trade_no = (string) ($invoiceDetail['metadata']['orderId'] ?? '');
        if ($out_trade_no === '') {
            throw new ApiException('Missing orderId in BTCPay invoice', 400);
        }

        return [
            'trade_no' => $out_trade_no,
            'callback_no' => $invoiceId,
            'paid_amount' => (int) round((float) $invoiceDetail['amount'] * 100),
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
            array('Authorization:' . 'token ' . $this->getConfig('btcpay_api_key'), 'Content-Type: application/json')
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
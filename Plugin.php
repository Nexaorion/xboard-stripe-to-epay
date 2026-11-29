<?php

namespace Plugin\StripeToEpay;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    private const PROTOCOL_V1_MAPI = 'v1_mapi';
    private const PROTOCOL_V1_SUBMIT = 'v1_submit';
    private const PROTOCOL_V2 = 'v2';

    private const PERIOD_LABELS = [
        'monthly' => '月付',
        'quarterly' => '季付',
        'half_yearly' => '半年付',
        'yearly' => '年付',
        'two_yearly' => '两年付',
        'three_yearly' => '三年付',
        'onetime' => '一次性',
        'reset_traffic' => '流量重置',
    ];

    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['StripeToEpay'] = [
                    'name' => $this->getConfig('display_name', 'Stripe to EPay'),
                    'icon' => $this->getConfig('icon', '💳'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin',
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'url' => [
                'label' => '支付网关地址',
                'type' => 'string',
                'required' => true,
                'placeholder' => 'https://pay.example.com',
                'description' => 'stripe-to-epay 网关公网地址（含 http:// 或 https://，无需末尾斜杠）',
            ],
            'protocol' => [
                'label' => '接口协议模式',
                'type' => 'string',
                'default' => self::PROTOCOL_V1_MAPI,
                'placeholder' => self::PROTOCOL_V1_MAPI,
                'description' => '可选：v1_mapi（V1 服务端下单 MD5，推荐）、v1_submit（V1 跳转下单 MD5）、v2（V2 服务端下单 RSA2）',
            ],
            'pid' => [
                'label' => '商户 ID (PID)',
                'type' => 'string',
                'required' => true,
                'placeholder' => '1001',
                'description' => '在 stripe-to-epay 后台创建的商户 PID',
            ],
            'key' => [
                'label' => 'V1 通信密钥 (MD5 Key)',
                'type' => 'string',
                'description' => 'V1 协议（v1_mapi / v1_submit）必填',
            ],
            'merchant_private_key' => [
                'label' => 'V2 商户 RSA2 私钥',
                'type' => 'text',
                'description' => 'V2 协议必填，PKCS#8 私钥（支持 PEM 或纯 Base64），用于请求签名',
            ],
            'platform_public_key' => [
                'label' => 'V2 平台 RSA2 公钥',
                'type' => 'text',
                'description' => 'V2 协议必填，来自 stripe-to-epay 商户密钥弹窗（支持 PEM 或纯 Base64），用于响应与回调验签',
            ],
            'type' => [
                'label' => '支付渠道代码',
                'type' => 'string',
                'placeholder' => 'stripe',
                'description' => '对应网关的 epay_type（如 stripe、alipay、wxpay、card），留空则由收银台默认展示全部方式',
            ],
            'product_name_template' => [
                'label' => '商品名称模板',
                'type' => 'string',
                'default' => '{plan_name} ({period})',
                'placeholder' => '{plan_name} ({period})',
                'description' => '支持占位符：{plan_name} 套餐名、{period} 周期、{order_type} 订单类型、{app_name} 站点名、{trade_no} 订单号',
            ],
            'send_customer_email' => [
                'label' => '透传并锁定用户邮箱',
                'type' => 'string',
                'default' => '1',
                'placeholder' => '1',
                'description' => '填 1 开启（默认，收银台展示并锁定 XBoard 账号邮箱），填 0 关闭',
            ],
        ];
    }

    public function pay($order): array
    {
        $gatewayUrl = $this->getGatewayUrl();
        $pid = trim((string) $this->getConfig('pid', ''));
        if ($pid === '') {
            throw new ApiException('StripeToEpay 配置缺少商户 ID (pid)');
        }

        $protocol = $this->resolveProtocol();
        $orderModel = $this->loadOrderModel($order);
        $productName = $this->resolveProductName($orderModel, $order);
        $customerEmail = $this->resolveCustomerEmail($orderModel, $order);

        $params = [
            'pid' => $pid,
            'out_trade_no' => (string) $order['trade_no'],
            'notify_url' => (string) $order['notify_url'],
            'return_url' => (string) $order['return_url'],
            'name' => $productName,
            'money' => number_format(((int) $order['total_amount']) / 100, 2, '.', ''),
        ];

        $paymentType = trim((string) $this->getConfig('type', ''));
        if ($paymentType !== '') {
            $params['type'] = $paymentType;
        }

        if ($customerEmail !== '') {
            $params['customer_email'] = $customerEmail;
        }

        $clientIp = $this->resolveClientIp();
        if ($clientIp !== '') {
            $params['clientip'] = $clientIp;
        }

        if ($protocol === self::PROTOCOL_V2) {
            return $this->payWithV2($gatewayUrl, $params);
        }

        if ($protocol === self::PROTOCOL_V1_SUBMIT) {
            return $this->payWithV1Submit($gatewayUrl, $params);
        }

        return $this->payWithV1Mapi($gatewayUrl, $params);
    }

    public function notify($params): array|bool
    {
        if (!is_array($params)) {
            return false;
        }

        foreach ($params as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                return false;
            }
        }

        $outTradeNo = isset($params['out_trade_no']) ? trim((string) $params['out_trade_no']) : '';
        $tradeNo = isset($params['trade_no']) ? trim((string) $params['trade_no']) : '';
        $sign = isset($params['sign']) ? trim((string) $params['sign']) : '';
        $configuredPid = trim((string) $this->getConfig('pid', ''));

        if ($outTradeNo === '' || $tradeNo === '' || $sign === '' || $configuredPid === '') {
            return false;
        }

        if ((string) ($params['pid'] ?? '') !== $configuredPid) {
            return false;
        }

        if (($params['trade_status'] ?? null) !== 'TRADE_SUCCESS') {
            return false;
        }

        $protocol = $this->resolveProtocol();
        if ($protocol === self::PROTOCOL_V2) {
            if (strtoupper((string) ($params['sign_type'] ?? '')) !== 'RSA2') {
                return false;
            }
            if (!$this->isTimestampFresh($params['timestamp'] ?? null)) {
                return false;
            }
            $platformPublicKey = trim((string) $this->getConfig('platform_public_key', ''));
            if ($platformPublicKey === '') {
                return false;
            }
            if (!$this->verifyRsa2($params, $platformPublicKey, $sign)) {
                return false;
            }
        } else {
            $secret = trim((string) $this->getConfig('key', ''));
            if ($secret === '' || strtoupper((string) ($params['sign_type'] ?? 'MD5')) !== 'MD5') {
                return false;
            }
            $expected = $this->signMd5($params, $secret);
            if (!hash_equals($expected, strtolower($sign))) {
                return false;
            }
        }

        return [
            'trade_no' => $outTradeNo,
            'callback_no' => $tradeNo,
        ];
    }

    protected function payWithV1Submit(string $gatewayUrl, array $params): array
    {
        $secret = $this->requireMd5Key();
        $params['sign'] = $this->signMd5($params, $secret);
        $params['sign_type'] = 'MD5';

        return [
            'type' => 1,
            'data' => $gatewayUrl . '/submit.php?' . http_build_query($params),
        ];
    }

    protected function payWithV1Mapi(string $gatewayUrl, array $params): array
    {
        $secret = $this->requireMd5Key();
        $params['sign'] = $this->signMd5($params, $secret);
        $params['sign_type'] = 'MD5';

        $json = $this->postForm($gatewayUrl . '/mapi.php', $params);
        if ((int) ($json['code'] ?? -1) !== 1) {
            $message = (string) ($json['msg'] ?? '网关下单失败');
            throw new ApiException('StripeToEpay 下单失败：' . $message);
        }

        $payUrl = trim((string) ($json['payurl'] ?? $json['url'] ?? $json['qrcode'] ?? ''));
        if ($payUrl === '') {
            throw new ApiException('StripeToEpay 未返回收银台地址');
        }

        return [
            'type' => 1,
            'data' => $payUrl,
        ];
    }

    protected function payWithV2(string $gatewayUrl, array $params): array
    {
        $privateKey = trim((string) $this->getConfig('merchant_private_key', ''));
        $platformPublicKey = trim((string) $this->getConfig('platform_public_key', ''));
        if ($privateKey === '' || $platformPublicKey === '') {
            throw new ApiException('StripeToEpay V2 模式需要配置商户私钥与平台公钥');
        }

        $params['timestamp'] = (string) time();
        $params['sign'] = $this->signRsa2($params, $privateKey);
        $params['sign_type'] = 'RSA2';

        $json = $this->postForm($gatewayUrl . '/api/pay/create', $params);
        if ((int) ($json['code'] ?? -1) !== 0) {
            $message = (string) ($json['msg'] ?? 'V2 网关下单失败');
            throw new ApiException('StripeToEpay V2 下单失败：' . $message);
        }

        if (!isset($json['sign']) || !is_string($json['sign']) || trim($json['sign']) === '') {
            throw new ApiException('StripeToEpay V2 响应缺少签名');
        }
        if (!$this->verifyRsa2($json, $platformPublicKey, $json['sign'])) {
            throw new ApiException('StripeToEpay V2 响应验签失败');
        }

        $payInfo = trim((string) ($json['pay_info'] ?? ''));
        if ($payInfo === '') {
            throw new ApiException('StripeToEpay V2 未返回支付链接');
        }

        return [
            'type' => 1,
            'data' => $payInfo,
        ];
    }

    protected function postForm(string $endpoint, array $params): array
    {
        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->asForm()
                ->post($endpoint, $params);
        } catch (\Throwable $e) {
            Log::error('[StripeToEpay] Gateway request failed', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);
            throw new ApiException('连接支付网关失败：' . $e->getMessage());
        }

        $decoded = $response->json();
        if (!is_array($decoded)) {
            Log::warning('[StripeToEpay] Non-JSON response from gateway', [
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'body' => substr($response->body(), 0, 500),
            ]);
            throw new ApiException('支付网关返回异常响应 (HTTP ' . $response->status() . ')');
        }

        return $decoded;
    }

    protected function getGatewayUrl(): string
    {
        $url = rtrim(trim((string) $this->getConfig('url', '')), '/');
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            throw new ApiException('StripeToEpay 网关地址无效，请填写包含 http:// 或 https:// 的完整地址');
        }
        return $url;
    }

    protected function requireMd5Key(): string
    {
        $key = trim((string) $this->getConfig('key', ''));
        if ($key === '') {
            throw new ApiException('StripeToEpay V1 模式缺少通信密钥 (key)');
        }
        return $key;
    }

    public function resolveProtocol(): string
    {
        $raw = strtolower(trim((string) $this->getConfig('protocol', self::PROTOCOL_V1_MAPI)));
        return match ($raw) {
            'v2', 'rsa2' => self::PROTOCOL_V2,
            'v1_submit', 'submit' => self::PROTOCOL_V1_SUBMIT,
            default => self::PROTOCOL_V1_MAPI,
        };
    }

    protected function shouldSendCustomerEmail(): bool
    {
        $raw = $this->getConfig('send_customer_email', '1');
        if (is_bool($raw)) {
            return $raw;
        }
        $normalized = strtolower(trim((string) $raw));
        return !in_array($normalized, ['0', 'false', 'no', 'off'], true);
    }

    protected function loadOrderModel(array $order): ?Order
    {
        if (empty($order['trade_no'])) {
            return null;
        }
        try {
            return Order::with(['user', 'plan'])
                ->where('trade_no', $order['trade_no'])
                ->first();
        } catch (\Throwable $e) {
            Log::warning('[StripeToEpay] Failed to query order model', [
                'trade_no' => $order['trade_no'],
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function resolveProductName(?Order $orderModel, array $order): string
    {
        $appName = function_exists('admin_setting')
            ? trim((string) admin_setting('app_name', 'XBoard'))
            : 'XBoard';
        if ($appName === '') {
            $appName = 'XBoard';
        }

        $planName = trim((string) ($orderModel?->plan?->name ?? ''));
        $periodKey = trim((string) ($orderModel?->period ?? ''));
        $periodLabel = self::PERIOD_LABELS[$periodKey] ?? $periodKey;

        $orderTypeLabel = '';
        if ($orderModel !== null && isset($orderModel->type)) {
            $typeMap = Order::$typeMap ?? [];
            $orderTypeLabel = (string) ($typeMap[$orderModel->type] ?? '');
        }

        $template = trim((string) $this->getConfig('product_name_template', '{plan_name} ({period})'));
        if ($template === '') {
            $template = '{plan_name} ({period})';
        }

        $effectivePlanName = $planName !== '' ? $planName : ($appName . ' 订阅');

        $rendered = strtr($template, [
            '{app_name}' => $appName,
            '{plan_name}' => $effectivePlanName,
            '{period}' => $periodLabel,
            '{order_type}' => $orderTypeLabel,
            '{trade_no}' => (string) ($order['trade_no'] ?? ''),
        ]);

        // Clean up empty brackets/separators when optional placeholders (e.g. period) are empty.
        $rendered = preg_replace('/\(\s*\)|\[\s*\]|（\s*）/', '', $rendered) ?? $rendered;
        $rendered = preg_replace('/\s{2,}/', ' ', $rendered) ?? $rendered;
        $rendered = preg_replace(
            '/^[ \t\n\r\x00\x0B\-\x{2013}\x{2014}]+|[ \t\n\r\x00\x0B\-\x{2013}\x{2014}]+$/u',
            '',
            $rendered
        ) ?? $rendered;

        if ($rendered === '') {
            $rendered = $effectivePlanName !== '' ? $effectivePlanName : (string) ($order['trade_no'] ?? '订阅订单');
        }

        if (function_exists('mb_substr')) {
            return mb_substr($rendered, 0, 200, 'UTF-8');
        }
        return substr($rendered, 0, 200);
    }

    public function resolveCustomerEmail(?Order $orderModel, array $order): string
    {
        if (!$this->shouldSendCustomerEmail()) {
            return '';
        }

        $email = trim((string) ($orderModel?->user?->email ?? ''));
        if ($email === '' && !empty($order['user_id'])) {
            try {
                $user = User::find($order['user_id']);
                $email = trim((string) ($user?->email ?? ''));
            } catch (\Throwable) {
                $email = '';
            }
        }

        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        return $email;
    }

    protected function resolveClientIp(): string
    {
        if (!function_exists('request')) {
            return '';
        }
        try {
            return trim((string) (request()?->ip() ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Build canonical EPay sign string identical to stripe-to-epay's buildEpaySignString().
     */
    public function buildSignString(array $params): string
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            $keyStr = (string) $key;
            if ($keyStr === 'sign' || $keyStr === 'sign_type') {
                continue;
            }
            if ($value === null || (!is_string($value) && !is_int($value) && !is_float($value))) {
                continue;
            }
            $valStr = (string) $value;
            if ($valStr === '') {
                continue;
            }
            $filtered[$keyStr] = $valStr;
        }

        ksort($filtered, SORT_STRING);

        $parts = [];
        foreach ($filtered as $k => $v) {
            $parts[] = $k . '=' . $v;
        }

        return implode('&', $parts);
    }

    public function signMd5(array $params, string $secret): string
    {
        return strtolower(md5($this->buildSignString($params) . $secret));
    }

    public function normalizePem(string $key, string $kind): string
    {
        $trimmed = trim($key);
        if (str_contains($trimmed, '-----BEGIN')) {
            return $trimmed;
        }
        $stripped = preg_replace('/\s+/', '', $trimmed) ?? $trimmed;
        $wrapped = trim(chunk_split($stripped, 64, "\n"));
        $header = strtoupper($kind) === 'PRIVATE' ? 'PRIVATE KEY' : 'PUBLIC KEY';
        return "-----BEGIN {$header}-----\n{$wrapped}\n-----END {$header}-----";
    }

    public function signRsa2(array $params, string $privateKey): string
    {
        $pem = $this->normalizePem($privateKey, 'PRIVATE');
        $keyResource = openssl_pkey_get_private($pem);
        if ($keyResource === false) {
            throw new ApiException('StripeToEpay V2 商户 RSA2 私钥格式无效');
        }

        $base = $this->buildSignString($params);
        $signature = '';
        $ok = openssl_sign($base, $signature, $keyResource, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new ApiException('StripeToEpay V2 RSA2 签名计算失败');
        }

        return base64_encode($signature);
    }

    public function verifyRsa2(array $params, string $publicKey, string $receivedSign): bool
    {
        $decoded = base64_decode(trim($receivedSign), true);
        if ($decoded === false) {
            return false;
        }

        $pem = $this->normalizePem($publicKey, 'PUBLIC');
        $keyResource = openssl_pkey_get_public($pem);
        if ($keyResource === false) {
            return false;
        }

        $base = $this->buildSignString($params);
        return openssl_verify($base, $decoded, $keyResource, OPENSSL_ALGO_SHA256) === 1;
    }

    public function isTimestampFresh(mixed $timestamp, int $toleranceSeconds = 300): bool
    {
        if ($timestamp === null || $timestamp === '' || !is_numeric($timestamp)) {
            return false;
        }
        return abs(time() - (int) $timestamp) <= $toleranceSeconds;
    }
}

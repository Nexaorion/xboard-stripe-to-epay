<?php

declare(strict_types=1);

// Minimal stubs for XBoard core classes so Plugin.php can be unit-tested standalone in CI.
namespace App\Contracts {
    interface PaymentInterface
    {
        public function form(): array;
        public function pay($order): array;
        public function notify($params): array|bool;
    }
}

namespace App\Exceptions {
    class ApiException extends \RuntimeException {}
}

namespace App\Services\Plugin {
    abstract class AbstractPlugin
    {
        protected array $config = [];
        protected string $pluginCode;

        public function __construct(string $pluginCode)
        {
            $this->pluginCode = $pluginCode;
        }

        public function getPluginCode(): string
        {
            return $this->pluginCode;
        }

        public function setConfig(array $config): void
        {
            $this->config = $config;
        }

        public function getConfig(?string $key = null, $default = null): mixed
        {
            if ($key === null) {
                return $this->config;
            }
            return $this->config[$key] ?? $default;
        }

        protected function filter(string $hook, callable $callback, int $priority = 20): void {}
    }
}

namespace App\Models {
    class Plan
    {
        public string $name = '';
    }

    class User
    {
        public string $email = '';
        public static function find($id): ?self
        {
            return null;
        }
    }

    class Order
    {
        public static array $typeMap = [
            1 => '新购',
            2 => '续费',
            3 => '升级',
            4 => '流量重置',
        ];
        public ?User $user = null;
        public ?Plan $plan = null;
        public string $period = '';
        public int $type = 1;
    }
}

namespace {
    require_once __DIR__ . '/../Plugin.php';

    function assertTrue(bool $cond, string $message): void
    {
        if (!$cond) {
            fwrite(STDERR, "FAIL: {$message}\n");
            exit(1);
        }
    }

    function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            fwrite(STDERR, "FAIL: {$message}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
            exit(1);
        }
    }

    $plugin = new \Plugin\StripeToEpay\Plugin('stripe_to_epay');
    $plugin->setConfig([
        'url' => 'https://pay.example.com',
        'protocol' => 'v1_mapi',
        'pid' => '1001',
        'key' => 'secret_key_123',
        'product_name_template' => '{plan_name} ({period})',
        'send_customer_email' => '1',
    ]);

    // 1. Product name & email resolution
    $orderModel = new \App\Models\Order();
    $orderModel->plan = new \App\Models\Plan();
    $orderModel->plan->name = '旗舰版订阅';
    $orderModel->user = new \App\Models\User();
    $orderModel->user->email = 'alice+vip@example.com';
    $orderModel->period = 'yearly';
    $orderModel->type = 2;

    assertSame(
        '旗舰版订阅 (年付)',
        $plugin->resolveProductName($orderModel, ['trade_no' => 'XB001']),
        'resolveProductName renders plan name and period'
    );
    assertSame(
        'alice+vip@example.com',
        $plugin->resolveCustomerEmail($orderModel, ['trade_no' => 'XB001', 'user_id' => 1]),
        'resolveCustomerEmail returns valid email'
    );

    // 2. Canonical sign string & V1 MD5 verification (with + and % characters)
    $payload = [
        'pid' => '1001',
        'out_trade_no' => 'XB001',
        'name' => '旗舰版订阅 (年付) + 100% 流量',
        'money' => '199.00',
        'customer_email' => 'alice+vip@example.com',
        'empty' => '',
        'sign' => 'ignored',
        'sign_type' => 'MD5',
    ];
    $expectedBase = 'customer_email=alice+vip@example.com&money=199.00&name=旗舰版订阅 (年付) + 100% 流量&out_trade_no=XB001&pid=1001';
    assertSame($expectedBase, $plugin->buildSignString($payload), 'buildSignString matches stripe-to-epay');

    $v1Notify = [
        'pid' => '1001',
        'trade_no' => 'SE202611290001',
        'out_trade_no' => 'XB001',
        'type' => 'stripe',
        'name' => '旗舰版订阅 (年付)',
        'money' => '199.00',
        'trade_status' => 'TRADE_SUCCESS',
    ];
    $v1Notify['sign'] = $plugin->signMd5($v1Notify, 'secret_key_123');
    $v1Notify['sign_type'] = 'MD5';

    $verifiedV1 = $plugin->notify($v1Notify);
    assertSame(['trade_no' => 'XB001', 'callback_no' => 'SE202611290001'], $verifiedV1, 'V1 notify passes');
    assertSame(false, $plugin->notify(array_merge($v1Notify, ['money' => '0.01'])), 'V1 tampered notify fails');

    // 3. V2 RSA2 sign & verify round-trip
    $res = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    assertTrue($res !== false, 'Generated RSA test keypair');
    openssl_pkey_export($res, $privPem);
    $details = openssl_pkey_get_details($res);
    $pubPem = $details['key'];

    $plugin->setConfig([
        'url' => 'https://pay.example.com',
        'protocol' => 'v2',
        'pid' => '1001',
        'merchant_private_key' => $privPem,
        'platform_public_key' => $pubPem,
    ]);

    $v2Notify = [
        'pid' => '1001',
        'trade_no' => 'SE202611290002',
        'out_trade_no' => 'XB002',
        'type' => 'stripe',
        'name' => '旗舰版订阅 (年付)',
        'money' => '199.00',
        'trade_status' => 'TRADE_SUCCESS',
        'timestamp' => (string) time(),
    ];
    $v2Notify['sign'] = $plugin->signRsa2($v2Notify, $privPem);
    $v2Notify['sign_type'] = 'RSA2';

    $verifiedV2 = $plugin->notify($v2Notify);
    assertSame(['trade_no' => 'XB002', 'callback_no' => 'SE202611290002'], $verifiedV2, 'V2 notify passes');
    assertSame(false, $plugin->notify(array_merge($v2Notify, ['timestamp' => (string) (time() - 600)])), 'V2 expired timestamp fails');

    echo "All StripeToEpay plugin checks passed.\n";
}

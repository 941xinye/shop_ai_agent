<?php

namespace App\Agent\Integrations;

/**
 * 本地 Mock 实现 —— 用于开发调试和单元测试。
 *
 * 数据与原硬编码工具保持一致，确保改造后的行为不变。
 * 上线时在 AppServiceProvider 里换成 ShopifyProvider 或 WooCommerceProvider 即可。
 */
class MockStoreProvider implements StoreProviderInterface
{
    /** @var array<int, array<string, mixed>> */
    private const PRODUCTS = [
        [
            'id' => 'prod_001',
            'sku' => 'TWS-EARBUD-X',
            'name' => '真无线蓝牙耳机',
            'category' => '电子',
            'price' => 19.95,
            'currency' => 'USD',
            'stock' => 120,
            'keywords' => ['tws', 'earbuds', 'bluetooth', 'wireless', 'headphones', 'earphone'],
            'description' => 'IPX5 防水，蓝牙 5.3，单次续航 8 小时',
            'image_url' => 'https://example.com/img/earbuds.jpg',
        ],
        [
            'id' => 'prod_002',
            'sku' => 'LED-LAMP-02',
            'name' => 'LED 护眼台灯',
            'category' => '家居',
            'price' => 15.50,
            'currency' => 'USD',
            'stock' => 40,
            'keywords' => ['led', 'lamp', 'desk lamp', 'table lamp', 'light'],
            'description' => '三档色温调节，无频闪，USB 供电',
            'image_url' => 'https://example.com/img/lamp.jpg',
        ],
        [
            'id' => 'prod_003',
            'sku' => 'PHONE-CASE-03',
            'name' => '磁吸手机壳',
            'category' => '电子',
            'price' => 6.99,
            'currency' => 'USD',
            'stock' => 500,
            'keywords' => ['phone case', 'case', 'cover', 'magsafe'],
            'description' => 'MagSafe 磁吸，PC 硬壳防摔',
            'image_url' => 'https://example.com/img/case.jpg',
        ],
        [
            'id' => 'prod_004',
            'sku' => 'COTTON-TEE-01',
            'name' => '纯棉圆领 T 恤',
            'category' => '服饰',
            'price' => 8.80,
            'currency' => 'USD',
            'stock' => 300,
            'keywords' => ['cotton', 'tee', 't-shirt', 'tshirt', 'shirt'],
            'description' => '100% 精梳棉，多色可选',
            'image_url' => 'https://example.com/img/tee.jpg',
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private const ORDERS = [
        'A1001' => [
            'id' => 'A1001',
            'email' => 'alice@example.com',
            'status' => '已发货',
            'items' => [['sku' => 'TWS-EARBUD-X', 'qty' => 2, 'price' => 19.95]],
            'total_amount' => 39.90,
            'currency' => 'USD',
            'tracking_number' => 'SF1234567890',
            'shipping_country' => 'US',
            'created_at' => '2026-11-28 10:23:00',
        ],
        'A1002' => [
            'id' => 'A1002',
            'email' => 'bob@example.com',
            'status' => '待付款',
            'items' => [['sku' => 'LED-LAMP-02', 'qty' => 1, 'price' => 15.50]],
            'total_amount' => 15.50,
            'currency' => 'USD',
            'tracking_number' => null,
            'shipping_country' => 'GB',
            'created_at' => '2026-12-01 14:05:00',
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private const SHIPPING_RATES = [
        'US' => ['base' => 5.0, 'per_kg' => 3.0, 'days' => '7-12', 'carrier' => 'USPS'],
        'GB' => ['base' => 4.5, 'per_kg' => 2.8, 'days' => '8-15', 'carrier' => 'Royal Mail'],
        'DE' => ['base' => 4.8, 'per_kg' => 2.9, 'days' => '8-15', 'carrier' => 'DHL'],
        'JP' => ['base' => 3.5, 'per_kg' => 2.0, 'days' => '4-7', 'carrier' => 'EMS'],
        'AU' => ['base' => 6.0, 'per_kg' => 3.5, 'days' => '10-18', 'carrier' => 'Australia Post'],
    ];

    public function getProducts(array $filters = []): array
    {
        $keyword = mb_strtolower(trim((string) ($filters['keyword'] ?? '')));
        $limit = (int) ($filters['limit'] ?? 50);

        $products = self::PRODUCTS;

        if ($keyword !== '') {
            $tokens = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
            $products = array_values(array_filter($products, function (array $p) use ($tokens): bool {
                $haystacks = [$p['name'], $p['sku'], $p['category'], ...$p['keywords']];
                foreach ($tokens as $token) {
                    foreach ($haystacks as $haystack) {
                        if (mb_stripos($haystack, $token) !== false) {
                            return true;
                        }
                    }
                }

                return false;
            }));
        }

        $total = count($products);

        return [
            'products' => array_slice($products, 0, $limit),
            'total' => $total,
        ];
    }

    public function getProduct(string $productId): array
    {
        foreach (self::PRODUCTS as $product) {
            if ($product['id'] === $productId || $product['sku'] === $productId) {
                return $product;
            }
        }

        return ['error' => "商品 {$productId} 不存在"];
    }

    public function getOrders(array $filters = []): array
    {
        $status = $filters['status'] ?? null;
        $email = $filters['email'] ?? null;

        $orders = array_values(self::ORDERS);

        if ($status !== null) {
            $orders = array_filter($orders, fn (array $o): bool => $o['status'] === $status);
        }
        if ($email !== null) {
            $orders = array_filter($orders, fn (array $o): bool => $o['email'] === $email);
        }

        return [
            'orders' => array_values($orders),
            'total' => count($orders),
        ];
    }

    public function getOrder(string $orderId): array
    {
        return self::ORDERS[$orderId] ?? ['error' => "订单 {$orderId} 不存在"];
    }

    public function getInventory(string $productId): array
    {
        $product = $this->getProduct($productId);

        if (isset($product['error'])) {
            return ['error' => "商品 {$productId} 不存在"];
        }

        return [
            'product_id' => $product['id'],
            'sku' => $product['sku'],
            'name' => $product['name'],
            'available' => $product['stock'],
        ];
    }

    public function getShippingRates(array $params): array
    {
        $country = strtoupper(trim((string) ($params['country'] ?? '')));
        $weightKg = (float) ($params['weight_kg'] ?? 0);

        $rate = self::SHIPPING_RATES[$country] ?? null;

        if ($rate === null) {
            return ['error' => "暂不支持该目的地：{$country}"];
        }

        return [
            'country' => $country,
            'shipping_fee' => round($rate['base'] + $rate['per_kg'] * $weightKg, 2),
            'currency' => 'USD',
            'estimated_days' => $rate['days'],
            'carrier' => $rate['carrier'],
        ];
    }

    public function getTracking(string $orderId): array
    {
        $order = self::ORDERS[$orderId] ?? null;

        if ($order === null) {
            return ['error' => "订单 {$orderId} 不存在"];
        }

        $tracking = $order['tracking_number'];

        if ($tracking === null) {
            return [
                'order_id' => $orderId,
                'tracking_number' => null,
                'carrier' => null,
                'current' => '暂无物流轨迹（订单尚未发货）',
                'updates' => [],
            ];
        }

        return [
            'order_id' => $orderId,
            'tracking_number' => $tracking,
            'carrier' => 'SF Express',
            'current' => '已到达洛杉矶分拨中心，预计 3 天后派送',
            'updates' => [
                ['time' => '2026-11-30 09:15', 'location' => '深圳', 'status' => '已揽收'],
                ['time' => '2026-12-01 14:30', 'location' => '香港国际枢纽', 'status' => '已登机'],
                ['time' => '2026-12-02 08:20', 'location' => '洛杉矶分拨中心', 'status' => '清关中'],
            ],
        ];
    }
}

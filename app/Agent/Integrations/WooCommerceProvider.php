<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Http;

/**
 * WooCommerce REST API v3 适配器。
 *
 * 文档：https://woocommerce.github.io/woocommerce-rest-api-docs/
 * 鉴权：HTTP Basic Auth（consumer_key + consumer_secret）
 */
class WooCommerceProvider implements StoreProviderInterface
{
    public function __construct(
        private readonly string $storeUrl,   // 如 https://yourstore.com
        private readonly string $consumerKey,
        private readonly string $consumerSecret,
        private readonly int $timeout = 15,
        private readonly ?string $proxy = null, // 出网代理，如 http://127.0.0.1:8800
    ) {}

    private function baseUrl(): string
    {
        return rtrim($this->storeUrl, '/').'/wp-json/wc/v3';
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $params = []): array
    {
        $request = Http::withBasicAuth($this->consumerKey, $this->consumerSecret)
            ->timeout($this->timeout)
            ->acceptJson();

        if ($this->proxy !== null && $this->proxy !== '') {
            $request = $request->withOptions(['proxy' => $this->proxy]);
        }

        $response = $request->get($this->baseUrl().$endpoint, $params);

        if (! $response->successful()) {
            return ['error' => "WooCommerce API 调用失败：HTTP {$response->status()}", 'body' => $response->json()];
        }

        return $response->json() ?? [];
    }

    public function getProducts(array $filters = []): array
    {
        $params = ['per_page' => (int) ($filters['limit'] ?? 10), 'status' => 'publish'];

        if (! empty($filters['keyword'])) {
            $params['search'] = $filters['keyword'];
        }
        if (! empty($filters['category'])) {
            $params['category'] = $filters['category'];
        }

        $data = $this->get('/products', $params);

        if (isset($data['error'])) {
            return ['products' => [], 'total' => 0, 'error' => $data['error']];
        }

        $products = array_map($this->mapProduct(...), $data);

        return ['products' => $products, 'total' => count($products)];
    }

    public function getProduct(string $productId): array
    {
        // 先按 ID 查，再 fallback 到 SKU 搜索
        $data = $this->get("/products/{$productId}");

        if (! empty($data['id'])) {
            return $this->mapProduct($data);
        }

        // Fallback: 搜索 SKU
        if (ctype_alnum(str_replace(['-', '_'], '', $productId))) {
            $list = $this->getProducts(['keyword' => $productId, 'limit' => 50]);
            foreach ($list['products'] as $p) {
                if (($p['sku'] ?? '') === $productId) {
                    return $p;
                }
            }
        }

        return ['error' => "商品 {$productId} 不存在"];
    }

    public function getOrders(array $filters = []): array
    {
        $params = ['per_page' => (int) ($filters['limit'] ?? 10)];

        if (! empty($filters['status'])) {
            $params['status'] = $filters['status'];
        }
        if (! empty($filters['email'])) {
            $params['search'] = $filters['email'];
        }

        $data = $this->get('/orders', $params);

        if (isset($data['error'])) {
            return ['orders' => [], 'total' => 0, 'error' => $data['error']];
        }

        $orders = array_map($this->mapOrder(...), $data);

        return ['orders' => $orders, 'total' => count($orders)];
    }

    public function getOrder(string $orderId): array
    {
        $data = $this->get("/orders/{$orderId}");

        if (! empty($data['id'])) {
            return $this->mapOrder($data);
        }

        return ['error' => "订单 {$orderId} 不存在"];
    }

    public function getInventory(string $productId): array
    {
        $product = $this->getProduct($productId);

        if (isset($product['error'])) {
            return $product;
        }

        return [
            'product_id' => $product['id'],
            'sku' => $product['sku'] ?? '',
            'name' => $product['name'] ?? '',
            'available' => $product['stock'] ?? 0,
        ];
    }

    public function getShippingRates(array $params): array
    {
        // WooCommerce 需要 cart context，此处简化
        return [
            'country' => strtoupper($params['country'] ?? ''),
            'shipping_fee' => 0,
            'currency' => 'USD',
            'estimated_days' => '5-10',
            'carrier' => 'WooCommerce Shipping',
            'note' => 'WooCommerce 真实运费需传购物车，此处返回占位数据',
        ];
    }

    public function getTracking(string $orderId): array
    {
        $order = $this->getOrder($orderId);

        if (isset($order['error'])) {
            return $order;
        }

        $tracking = $order['tracking_number'] ?? null;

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
            'carrier' => 'WooCommerce Shipping',
            'current' => '物流信息查询中',
            'updates' => [],
            'note' => 'WooCommerce 真实轨迹依赖物流插件（如 WooCommerce Shipping & Tax），此处返回基础数据',
        ];
    }

    /**
     * WooCommerce product -> 统一格式。
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function mapProduct(array $raw): array
    {
        $stock = 0;
        if (($raw['stock_status'] ?? '') === 'in_stock') {
            $stock = $raw['stock_quantity'] ?? 999; // 不追踪库存时给个默认值
        }

        $imageUrl = $raw['images'][0]['src'] ?? null;

        return [
            'id' => (string) $raw['id'],
            'sku' => $raw['sku'] ?? '',
            'name' => $raw['name'] ?? '',
            'category' => implode(', ', array_column($raw['categories'] ?? [], 'name')),
            'price' => (float) ($raw['price'] ?? 0),
            'currency' => $raw['currency'] ?? 'USD',
            'stock' => $stock,
            'description' => strip_tags($raw['description'] ?? $raw['short_description'] ?? ''),
            'image_url' => $imageUrl,
        ];
    }

    /**
     * WooCommerce order -> 统一格式。
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function mapOrder(array $raw): array
    {
        $items = array_map(function (array $line): array {
            return [
                'sku' => $line['sku'] ?? '',
                'qty' => (int) ($line['quantity'] ?? 0),
                'price' => (float) ($line['price'] ?? 0),
            ];
        }, $raw['line_items'] ?? []);

        $tracking = null;
        // WooCommerce 追踪号是插件扩展字段，尝试从 meta_data 里取
        foreach ($raw['meta_data'] ?? [] as $meta) {
            if (isset($meta['key']) && stripos($meta['key'], 'tracking') !== false) {
                $tracking = is_array($meta['value']) ? json_encode($meta['value']) : $meta['value'];
                break;
            }
        }

        return [
            'id' => (string) $raw['id'],
            'email' => $raw['billing']['email'] ?? '',
            'status' => $raw['status'] ?? 'unknown',
            'items' => $items,
            'total_amount' => (float) ($raw['total'] ?? 0),
            'currency' => $raw['currency'] ?? 'USD',
            'tracking_number' => $tracking,
            'shipping_country' => $raw['shipping']['country'] ?? '',
            'created_at' => $raw['date_created'] ?? null,
        ];
    }
}

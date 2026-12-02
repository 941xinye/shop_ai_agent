<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Http;

/**
 * Shopify Admin REST API 适配器。
 *
 * 文档：https://shopify.dev/docs/api/admin-rest
 * 鉴权：X-Shopify-Access-Token header
 */
class ShopifyProvider implements StoreProviderInterface
{
    public function __construct(
        private readonly string $domain,      // 如 xxx.myshopify.com
        private readonly string $accessToken, // Admin API Access Token
        private readonly string $apiVersion = '2024-01',
        private readonly int $timeout = 15,
    ) {}

    private function baseUrl(): string
    {
        return "https://{$this->domain}/admin/api/{$this->apiVersion}";
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $params = []): array
    {
        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => $this->accessToken,
            'Accept' => 'application/json',
        ])->timeout($this->timeout)->get($this->baseUrl().$endpoint, $params);

        if (! $response->successful()) {
            return ['error' => "Shopify API 调用失败：HTTP {$response->status()}", 'body' => $response->json()];
        }

        return $response->json() ?? [];
    }

    public function getProducts(array $filters = []): array
    {
        $params = ['limit' => (int) ($filters['limit'] ?? 10)];

        if (! empty($filters['keyword'])) {
            $params['title'] = $filters['keyword'];
        }
        if (! empty($filters['collection_id'])) {
            $params['collection_id'] = $filters['collection_id'];
        }

        $data = $this->get('/products.json', $params);

        if (isset($data['error'])) {
            return ['products' => [], 'total' => 0, 'error' => $data['error']];
        }

        $products = array_map($this->mapProduct(...), $data['products'] ?? []);

        return ['products' => $products, 'total' => count($products)];
    }

    public function getProduct(string $productId): array
    {
        // Shopify 也支持 SKU 查询，这里先按 ID 查，SKU 查不到时 fallback 到列表搜索
        $data = $this->get("/products/{$productId}.json");

        if (! empty($data['product'])) {
            return $this->mapProduct($data['product']);
        }

        // Fallback：用标题搜索再匹配 SKU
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
        $params = ['limit' => (int) ($filters['limit'] ?? 10)];

        if (! empty($filters['status'])) {
            $params['status'] = $filters['status'];
        }
        if (! empty($filters['email'])) {
            $params['email'] = $filters['email'];
        }

        $data = $this->get('/orders.json', $params);

        if (isset($data['error'])) {
            return ['orders' => [], 'total' => 0, 'error' => $data['error']];
        }

        $orders = array_map($this->mapOrder(...), $data['orders'] ?? []);

        return ['orders' => $orders, 'total' => count($orders)];
    }

    public function getOrder(string $orderId): array
    {
        $data = $this->get("/orders/{$orderId}.json");

        if (! empty($data['order'])) {
            return $this->mapOrder($data['order']);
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
        // Shopify 运费计算需要 cart_id + 实时运费 API，这里简化为基础计算
        // 真实场景可走 /shipping_rates/calculate.json
        return [
            'country' => strtoupper($params['country'] ?? ''),
            'shipping_fee' => 0,
            'currency' => 'USD',
            'estimated_days' => '7-12',
            'carrier' => 'Shopify Shipping',
            'note' => 'Shopify 真实运费计算需传入 Cart ID，此处返回占位数据',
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
                'current' => '暂无物流轨迹（订单尚未发货或未提供追踪号）',
                'updates' => [],
            ];
        }

        // Shopify 真实轨迹需要调 CarrierService 端点，此处返回占位
        return [
            'order_id' => $orderId,
            'tracking_number' => $tracking,
            'carrier' => $order['fulfillment_service'] ?? 'Shopify Shipping',
            'current' => '物流信息查询中',
            'updates' => [],
            'note' => 'Shopify 真实轨迹需接入 CarrierService，此处返回基础数据',
        ];
    }

    /**
     * Shopify product -> 统一格式。
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function mapProduct(array $raw): array
    {
        // Shopify 的库存分布在 variants 里，取第一个 variant 作为 SKU/stock 来源
        $variant = $raw['variants'][0] ?? [];

        $imageUrl = null;
        if (! empty($raw['image']['src'])) {
            $imageUrl = $raw['image']['src'];
        } elseif (! empty($variant['image_id'])) {
            $imageUrl = $this->baseUrl()."/products/{$raw['id']}/images/{$variant['image_id']}.json";
        }

        return [
            'id' => (string) $raw['id'],
            'sku' => $variant['sku'] ?? '',
            'name' => $raw['title'] ?? '',
            'category' => $raw['product_type'] ?? '',
            'price' => (float) ($variant['price'] ?? 0),
            'currency' => 'USD',
            'stock' => (int) ($variant['inventory_quantity'] ?? 0),
            'description' => strip_tags($raw['body_html'] ?? ''),
            'image_url' => $imageUrl,
        ];
    }

    /**
     * Shopify order -> 统一格式。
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

        return [
            'id' => (string) $raw['id'],
            'email' => $raw['email'] ?? '',
            'status' => $raw['financial_status'] ?? $raw['fulfillment_status'] ?? 'unknown',
            'items' => $items,
            'total_amount' => (float) ($raw['total_price'] ?? 0),
            'currency' => $raw['currency'] ?? 'USD',
            'tracking_number' => $raw['fulfillments'][0]['tracking_number'] ?? null,
            'shipping_country' => $raw['shipping_address']['country_code'] ?? '',
            'created_at' => $raw['created_at'] ?? null,
        ];
    }
}

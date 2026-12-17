<?php

namespace App\Agent\Integrations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Shopify Admin REST API 适配器。
 *
 * 文档：https://shopify.dev/docs/api/admin-rest
 *
 * 鉴权支持两种模式（2026-01 起 Shopify 变更了自建应用发 token 方式）：
 *  1. Client Credentials（推荐）：配置 client_id + client_secret，自动通过
 *     POST /admin/oauth/access_token 换取 24h 有效的 access_token，临近过期
 *     自动刷新，调用方无感知。
 *  2. Legacy 永久 Token：仅配置 access_token（2026 年前创建的 custom app），
 *     不刷新，直接透传。
 */
class ShopifyProvider implements StoreProviderInterface
{
    /** token 剩余有效期小于该秒数时提前刷新，避免临界过期。 */
    private const REFRESH_THRESHOLD = 300;

    /** 并发刷新时获取锁的最长阻塞等待（秒），防止惊群。 */
    private const LOCK_WAIT = 20;

    /** 刷新锁本身的持有时间（秒）。 */
    private const LOCK_TTL = 30;

    public function __construct(
        private readonly string $domain,      // 如 xxx.myshopify.com
        private readonly string $accessToken = '', // Legacy 永久 Admin API Access Token
        private readonly string $apiVersion = '2024-01',
        private readonly int $timeout = 15,
        private readonly ?string $clientId = null,    // Client Credentials 模式
        private readonly ?string $clientSecret = null,
        private readonly string $tokenCacheKey = '',  // 站点维度隔离，多站点不串 token
        private readonly ?string $proxy = null,       // 出网代理，如 http://127.0.0.1:8800
    ) {}

    /** 配置了代理时返回请求选项，否则返回空数组。 */
    private function proxyOptions(): array
    {
        return $this->proxy !== null && $this->proxy !== '' ? ['proxy' => $this->proxy] : [];
    }

    private function baseUrl(): string
    {
        return "https://{$this->domain}/admin/api/{$this->apiVersion}";
    }

    /** 是否启用 client credentials 自动刷新模式。 */
    private function usesClientCredentials(): bool
    {
        return filled($this->clientId) && filled($this->clientSecret);
    }

    private function tokenCacheKey(): string
    {
        $suffix = $this->tokenCacheKey !== '' ? $this->tokenCacheKey : $this->domain;

        return "shopify:token:{$suffix}";
    }

    private function tokenLockKey(): string
    {
        $suffix = $this->tokenCacheKey !== '' ? $this->tokenCacheKey : $this->domain;

        return "shopify:token:lock:{$suffix}";
    }

    /**
     * 解析当前可用的 access_token。
     *
     * legacy 模式直接返回静态 token；client credentials 模式优先读缓存，
     * 缓存缺失/过期则触发刷新（带锁防并发）。
     */
    private function resolveAccessToken(): string
    {
        if (! $this->usesClientCredentials()) {
            if ($this->accessToken === '') {
                throw new RuntimeException('Shopify 未配置凭证：请设置 access_token 或同时配置 client_id 与 client_secret');
            }

            return $this->accessToken;
        }

        $cached = Cache::get($this->tokenCacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return $this->refreshAccessToken();
    }

    /**
     * 主动刷新 access_token 并写入缓存。
     *
     * 使用 Cache::lock + 双重检查实现 single-flight：并发请求只有一个真正去换 token，
     * 其余等锁后直接读缓存结果，避免重复刷新。
     */
    private function refreshAccessToken(): string
    {
        $lock = Cache::lock($this->tokenLockKey(), self::LOCK_TTL);
        $lock->block(self::LOCK_WAIT);

        try {
            // 双重检查：等锁期间可能已被其他请求刷新
            $cached = Cache::get($this->tokenCacheKey());
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }

            $response = Http::asForm()->withoutRedirecting()
                ->withOptions($this->proxyOptions())
                ->timeout($this->timeout)
                ->post("https://{$this->domain}/admin/oauth/access_token", [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ]);

            if (! $response->successful()) {
                throw new RuntimeException(
                    "Shopify token 刷新失败：HTTP {$response->status()}，响应：{$response->body()}"
                );
            }

            $token = $this->parseTokenResponse($response->json());

            // 提前 REFRESH_THRESHOLD 秒让缓存过期，触发下一次刷新
            $ttl = max($token['expires_in'] - self::REFRESH_THRESHOLD, 60);
            Cache::put($this->tokenCacheKey(), $token['access_token'], $ttl);

            return $token['access_token'];
        } finally {
            $lock->release();
        }
    }

    /**
     * 统一适配 token 响应体，仅产出标准字段，避免业务层散落解析。
     *
     * @return array{access_token: string, expires_in: int}
     */
    private function parseTokenResponse(mixed $data): array
    {
        if (! is_array($data)) {
            throw new RuntimeException('Shopify token 刷新失败：响应体不是 JSON 对象');
        }

        $accessToken = $data['access_token'] ?? null;
        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Shopify token 刷新失败：响应缺少 access_token');
        }

        $expiresIn = (int) ($data['expires_in'] ?? 86400);

        return ['access_token' => $accessToken, 'expires_in' => $expiresIn];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $params = [], ?string &$link = null): array
    {
        try {
            $token = $this->resolveAccessToken();
        } catch (\Exception $e) {
            Log::channel('agent')->warning('shopify_token_resolve_failed', [
                'domain' => $this->domain,
                'mode' => $this->usesClientCredentials() ? 'client_credentials' : 'legacy',
                'error' => $e->getMessage(),
            ]);

            return ['error' => $e->getMessage()];
        }

        $response = $this->sendGet($endpoint, $params, $token);

        // client credentials 模式下，若遇到 401 说明缓存的 token 已失效
        // （被撤销 / 提前过期），清缓存刷新一次后重试请求。
        if ($this->usesClientCredentials() && $response->status() === 401) {
            Cache::forget($this->tokenCacheKey());
            try {
                $token = $this->refreshAccessToken();
            } catch (\Exception $e) {
                Log::channel('agent')->error('shopify_token_401_retry_failed', [
                    'domain' => $this->domain,
                    'error' => $e->getMessage(),
                ]);

                return ['error' => $e->getMessage()];
            }
            $response = $this->sendGet($endpoint, $params, $token);
        }

        if (! $response->successful()) {
            return ['error' => "Shopify API 调用失败：HTTP {$response->status()}", 'body' => $response->json()];
        }

        // Associative decoding would turn an invalid orders object into an empty list.
        if ($endpoint === '/orders.json' && ! is_array($response->object()->orders ?? null)) {
            return ['error' => 'Shopify 订单列表格式无效'];
        }
        $link = $response->header('Link');

        return $response->json() ?? [];
    }

    public function reportOrders(CarbonImmutable $start, CarbonImmutable $end): \Generator
    {
        $params = ['created_at_min' => $start->toIso8601String(), 'created_at_max' => $end->subSecond()->toIso8601String(),
            'status' => 'any', 'limit' => 100, 'fields' => 'id,currency,total_price,line_items'];
        for ($page = 1; $page <= 50; $page++) {
            $rows = $this->get('/orders.json', $params, $link)['orders'] ?? null;
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new RuntimeException('Invalid Shopify order page');
            }
            yield from $rows;
            if (! $link || ! preg_match('/\brel\s*=\s*"?next\b/i', $link)) {
                return;
            }
            // Keep requests on the configured store even if Link contains a different host.
            if (! preg_match('/<([^>]+)>\s*;\s*rel\s*=\s*"?next\b/i', $link, $match)) {
                throw new RuntimeException('Invalid Shopify page link');
            }
            parse_str((string) parse_url($match[1], PHP_URL_QUERY), $query);
            if (! is_string($query['page_info'] ?? null) || $query['page_info'] === '') {
                throw new RuntimeException('Missing Shopify cursor');
            }
            $params = ['limit' => 100, 'page_info' => $query['page_info'], 'fields' => $params['fields']];
        }
        throw new RuntimeException('Order report page limit reached');
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function sendGet(string $endpoint, array $params, string $token)
    {
        return Http::withHeaders([
            'X-Shopify-Access-Token' => $token,
            'Accept' => 'application/json',
        ])->withoutRedirecting()->withOptions($this->proxyOptions())->timeout($this->timeout)->get($this->baseUrl().$endpoint, $params);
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

        if (isset($data['error'])) {
            return $data;
        }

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

        if (isset($data['error'])) {
            return $data;
        }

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

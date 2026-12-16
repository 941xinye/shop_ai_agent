<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Cache;

/**
 * 缓存装饰器 —— 包裹任意 StoreProviderInterface 实现，统一处理缓存策略。
 *
 * 设计意图：
 * - 所有 Provider（Mock / Shopify / WooCommerce）都自动享受缓存加速
 * - 缓存策略集中在这里，不分散在各 Tool 里
 * - 可以通过 config 快速开启/关闭缓存或调整 TTL
 *
 * TTL 分层依据：
 * - 商品数据相对稳定 → 10 分钟
 * - 订单状态会变     → 5 分钟
 * - 库存敏感实时性   → 1 分钟
 * - 运费计算基本不变 → 1 小时
 */
class CacheStoreProvider implements StoreProviderInterface
{
    private const TTL_PRODUCTS = 600;        // 10 分钟

    private const TTL_PRODUCT = 600;        // 10 分钟

    private const TTL_ORDERS = 300;          // 5 分钟

    private const TTL_ORDER = 300;           // 5 分钟

    private const TTL_INVENTORY = 60;        // 1 分钟

    private const TTL_SHIPPING = 3600;       // 1 小时

    private const TTL_TRACKING = 300;        // 5 分钟（物流更新不算特别频繁）

    /**
     * @param  StoreProviderInterface  $inner  被装饰的真实 Provider（如 Shopify/WooCommerce/Mock）
     * @param  string  $prefix  缓存键前缀，默认 store
     * @param  bool  $enabled  是否启用缓存；false 时所有方法直接透传到 inner
     */
    public function __construct(
        private readonly StoreProviderInterface $inner,
        private readonly string $prefix = 'store',
        private readonly bool $enabled = true,
    ) {}

    /**
     * 生成缓存键：前缀 + 方法名 + 参数的 md5，确保不同参数互不串缓存。
     *
     * @param  string  $method  方法名（通常传 __METHOD__）
     * @param  array<string, mixed>  $args  调用参数
     */
    private function key(string $method, array $args = []): string
    {
        $hash = md5(json_encode($args));

        $version = Cache::get($this->prefix.':version', '0');

        return "{$this->prefix}:{$version}:{$method}:{$hash}";
    }

    /**
     * 按筛选条件查询商品列表；缓存未命中时调用内部 Provider，结果缓存 {@see TTL_PRODUCTS} 秒。
     *
     * @param  array<string, mixed>  $filters  筛选条件（如 keyword、limit）
     * @return array<int, array<string, mixed>>
     */
    public function getProducts(array $filters = []): array
    {
        return $this->readProductData(__METHOD__, $filters, self::TTL_PRODUCTS, fn () => $this->inner->getProducts($filters));
    }

    private function readProductData(string $method, array $arguments, int $ttl, callable $read): array
    {
        if (! $this->enabled) {
            return $read();
        }

        $key = $this->key($method, $arguments);
        $cached = Cache::get($key);
        if (is_array($cached) && ! isset($cached['error'])) {
            return $cached;
        }
        $result = $read();
        if (! isset($result['error'])) {
            Cache::put($key, $result, $ttl);
        }

        return $result;
    }

    /**
     * 按商品 ID 查询详情；结果缓存 {@see TTL_PRODUCT} 秒。
     *
     * @param  string  $productId  商品真实 ID
     * @return array<string, mixed>
     */
    public function getProduct(string $productId): array
    {
        return $this->readProductData(__METHOD__, [$productId], self::TTL_PRODUCT, fn () => $this->inner->getProduct($productId));
    }

    /**
     * 按筛选条件查询订单列表；订单状态会变化，缓存 {@see TTL_ORDERS} 秒。
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function getOrders(array $filters = []): array
    {
        if (! $this->enabled) {
            return $this->inner->getOrders($filters);
        }

        return Cache::remember(
            $this->key(__METHOD__, $filters),
            now()->addSeconds(self::TTL_ORDERS),
            fn (): array => $this->inner->getOrders($filters),
        );
    }

    /**
     * 按订单 ID 查询详情；缓存 {@see TTL_ORDER} 秒。
     *
     * @param  string  $orderId  订单真实 ID
     * @return array<string, mixed>
     */
    public function getOrder(string $orderId): array
    {
        if (! $this->enabled) {
            return $this->inner->getOrder($orderId);
        }

        return Cache::remember(
            $this->key(__METHOD__, [$orderId]),
            now()->addSeconds(self::TTL_ORDER),
            fn (): array => $this->inner->getOrder($orderId),
        );
    }

    /**
     * 查询商品库存；库存敏感实时性，缓存仅 {@see TTL_INVENTORY} 秒。
     *
     * @param  string  $productId  商品真实 ID
     * @return array<string, mixed>
     */
    public function getInventory(string $productId): array
    {
        return $this->readProductData(__METHOD__, [$productId], self::TTL_INVENTORY, fn () => $this->inner->getInventory($productId));
    }

    /**
     * 计算运费；运费规则基本不变，缓存 {@see TTL_SHIPPING} 秒。
     *
     * @param  array<string, mixed>  $params  运费计算参数（如国家、重量）
     * @return array<string, mixed>
     */
    public function getShippingRates(array $params): array
    {
        if (! $this->enabled) {
            return $this->inner->getShippingRates($params);
        }

        return Cache::remember(
            $this->key(__METHOD__, $params),
            now()->addSeconds(self::TTL_SHIPPING),
            fn (): array => $this->inner->getShippingRates($params),
        );
    }

    /**
     * 查询物流轨迹；物流更新不算频繁，缓存 {@see TTL_TRACKING} 秒。
     *
     * @param  string  $orderId  订单真实 ID
     * @return array<string, mixed>
     */
    public function getTracking(string $orderId): array
    {
        if (! $this->enabled) {
            return $this->inner->getTracking($orderId);
        }

        return Cache::remember(
            $this->key(__METHOD__, [$orderId]),
            now()->addSeconds(self::TTL_TRACKING),
            fn (): array => $this->inner->getTracking($orderId),
        );
    }
}

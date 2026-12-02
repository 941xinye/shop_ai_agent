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

    public function __construct(
        private readonly StoreProviderInterface $inner,
        private readonly string $prefix = 'store',
        private readonly bool $enabled = true,
    ) {}

    private function key(string $method, array $args = []): string
    {
        $hash = md5(json_encode($args));

        return "{$this->prefix}:{$method}:{$hash}";
    }

    public function getProducts(array $filters = []): array
    {
        if (! $this->enabled) {
            return $this->inner->getProducts($filters);
        }

        return Cache::remember(
            $this->key(__METHOD__, $filters),
            now()->addSeconds(self::TTL_PRODUCTS),
            fn (): array => $this->inner->getProducts($filters),
        );
    }

    public function getProduct(string $productId): array
    {
        if (! $this->enabled) {
            return $this->inner->getProduct($productId);
        }

        return Cache::remember(
            $this->key(__METHOD__, [$productId]),
            now()->addSeconds(self::TTL_PRODUCT),
            fn (): array => $this->inner->getProduct($productId),
        );
    }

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

    public function getInventory(string $productId): array
    {
        if (! $this->enabled) {
            return $this->inner->getInventory($productId);
        }

        return Cache::remember(
            $this->key(__METHOD__, [$productId]),
            now()->addSeconds(self::TTL_INVENTORY),
            fn (): array => $this->inner->getInventory($productId),
        );
    }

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

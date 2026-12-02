<?php

namespace App\Agent\Integrations;

/**
 * 独立站数据统一接口 —— 所有平台适配器都实现这个契约。
 *
 * 设计意图：Agent 工具层只依赖这个接口，不关心后端是 Shopify、WooCommerce
 * 还是本地 Mock，做到「换平台只改配置，不改工具代码」。
 */
interface StoreProviderInterface
{
    /**
     * 搜索/列出商品。
     *
     * @param  array<string, mixed>  $filters  可选过滤条件：keyword、collection、limit 等
     * @return array{products: array<int, array<string, mixed>>, total: int}
     */
    public function getProducts(array $filters = []): array;

    /**
     * 获取单个商品详情。
     *
     * @return array<string, mixed>
     */
    public function getProduct(string $productId): array;

    /**
     * 搜索/列出订单。
     *
     * @param  array<string, mixed>  $filters  可选过滤条件：status、email、limit 等
     * @return array{orders: array<int, array<string, mixed>>, total: int}
     */
    public function getOrders(array $filters = []): array;

    /**
     * 获取单个订单详情。
     *
     * @return array<string, mixed>
     */
    public function getOrder(string $orderId): array;

    /**
     * 获取指定商品的库存信息。
     *
     * @return array{product_id: string, available: int, locations?: array<int, array<string, mixed>>}
     */
    public function getInventory(string $productId): array;

    /**
     * 计算运费。
     *
     * @param  array{country: string, weight_kg: float, items?: array<int, string>}  $params
     * @return array{shipping_fee: float, currency: string, estimated_days: string, carrier?: string}
     */
    public function getShippingRates(array $params): array;

    /**
     * 查物流轨迹 —— 先查订单拿到 tracking_number，再返回轨迹信息。
     *
     * @return array{order_id: string, tracking_number: string|null, carrier: string|null, current: string, updates: array<int, array<string, mixed>>}
     */
    public function getTracking(string $orderId): array;
}

<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 独立站注册表 —— 加载多站点配置、工厂化创建 Provider、按名称查找。
 *
 * 职责：
 * 1. 从 config('services.store.sites') 读取所有站点定义
 * 2. 按站点名称 + driver 创建对应的 Provider 实例（含缓存装饰器）
 * 3. 返回当前可用站点列表（给 SwitchStoreTool 用）
 *
 * 设计：每次调用 provider() 时都重新工厂创建，不缓存实例本身，
 * 这样 CurrentStoreManager 切换站点后，工具拿到的是正确站点的 Provider。
 */
class StoreRegistry
{
    /** The registry is a singleton. Never retain an earlier in-process approval policy. */
    private function siteConfigs(): array
    {
        return config('services.store.sites', []);
    }

    /**
     * 返回所有可用站点的精简列表（供 Agent 展示和匹配）。
     *
     * @return array<int, array{name: string, label: string, driver: string, currency: string}>
     */
    public function list(): array
    {
        return array_values(array_map(
            fn (array $site): array => [
                'name' => (string) $site['name'],
                'label' => (string) ($site['label'] ?? $site['name']),
                'driver' => (string) ($site['driver'] ?? 'mock'),
                'currency' => (string) ($site['currency'] ?? 'USD'),
            ],
            $this->siteConfigs(),
        ));
    }

    /**
     * 按名称查找站点配置。
     *
     * @return array<string, mixed>|null
     */
    public function find(string $name): ?array
    {
        foreach ($this->siteConfigs() as $site) {
            if ((string) ($site['name'] ?? '') === $name) {
                return $site;
            }
        }

        return null;
    }

    /**
     * 宽松匹配：支持 "美国站"、"us"、"美区" 等模糊输入。
     *
     * @return array<string, mixed>|null
     */
    public function match(string $query): ?array
    {
        $query = mb_strtolower(trim($query));
        if ($query === '') {
            return null;
        }

        // 精确匹配 name
        foreach ($this->siteConfigs() as $site) {
            if (mb_strtolower((string) ($site['name'] ?? '')) === $query) {
                return $site;
            }
        }

        // label 包含匹配
        foreach ($this->siteConfigs() as $site) {
            if (mb_strpos(mb_strtolower((string) ($site['label'] ?? '')), $query) !== false) {
                return $site;
            }
        }

        return null;
    }

    /**
     * 为指定站点创建 Provider 实例（含缓存装饰器）。
     */
    public function providerFor(string $name): ?StoreProviderInterface
    {
        $site = $this->find($name);
        if ($site === null) {
            return null;
        }

        $driver = (string) ($site['driver'] ?? 'mock');
        $inner = match ($driver) {
            'shopify' => $this->buildShopify($site),
            'woocommerce' => $this->buildWooCommerce($site),
            default => new MockStoreProvider,
        };

        $cacheEnabled = (bool) config('services.store.cache_enabled', true);

        return new CacheStoreProvider(
            inner: $inner,
            prefix: "store:{$name}",
            enabled: $cacheEnabled,
        );
    }

    /**
     * 清除指定站点的 API 缓存（站点配置变更后调用）。
     */
    public function clearCache(string $name): void
    {
        Cache::forever("store:{$name}:version", (string) Str::uuid());
    }

    /** 站点出网代理（如本地 QuickQ），未配置时返回 null。 */
    private function proxyUrl(): ?string
    {
        $proxy = config('services.store.proxy');

        return is_string($proxy) && $proxy !== '' ? $proxy : null;
    }

    private function buildShopify(array $site): ShopifyProvider
    {
        return new ShopifyProvider(
            domain: (string) ($site['domain'] ?? ''),
            accessToken: (string) ($site['access_token'] ?? ''),
            apiVersion: (string) ($site['api_version'] ?? '2024-01'),
            timeout: (int) ($site['timeout'] ?? 15),
            clientId: isset($site['client_id']) ? (string) $site['client_id'] : null,
            clientSecret: isset($site['client_secret']) ? (string) $site['client_secret'] : null,
            // 站点 name 作为 token 缓存隔离键，多站点互不串 token
            tokenCacheKey: (string) ($site['name'] ?? ''),
            proxy: $this->proxyUrl(),
        );
    }

    public function reportProvider(array $site): WooCommerceProvider|ShopifyProvider|null
    {
        if ($site['driver'] === 'woocommerce' && str_starts_with($site['url'], 'https://') && ! empty($site['consumer_key']) && ! empty($site['consumer_secret'])) {
            return $this->buildWooCommerce($site);
        }
        if ($site['driver'] === 'shopify' && (! empty($site['access_token']) || (! empty($site['client_id']) && ! empty($site['client_secret'])))) {
            return $this->buildShopify($site);
        }

        return null;
    }

    public function wooCommerceFor(string $name): ?WooCommerceProvider
    {
        $site = $this->find($name);

        return ($site['driver'] ?? null) === 'woocommerce' ? $this->buildWooCommerce($site) : null;
    }

    private function buildWooCommerce(array $site): WooCommerceProvider
    {
        return new WooCommerceProvider(
            storeUrl: (string) ($site['url'] ?? ''),
            consumerKey: (string) ($site['consumer_key'] ?? ''),
            consumerSecret: (string) ($site['consumer_secret'] ?? ''),
            caFile: $site['ca_file'] ?? null,
            allowListingReview: ($site['environment'] ?? '') === 'test' && ! empty($site['listing_approvers']) && is_array($site['listing_approvers']),
            timeout: (int) ($site['timeout'] ?? 15),
            proxy: $this->proxyUrl(),
        );
    }
}

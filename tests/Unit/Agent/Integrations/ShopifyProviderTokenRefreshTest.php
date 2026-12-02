<?php

namespace Tests\Unit\Agent\Integrations;

use App\Agent\Integrations\ShopifyProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyProviderTokenRefreshTest extends TestCase
{
    private const DOMAIN = 'demo.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // 注意：不在此调用 Http::fake()（无参）。Laravel 的 fake() 是 merge 追加，
        // 无参 fake 会注册一个「匹配所有 URL 返回空 200」的全局 stub，排在各测试
        // 自己注册的 URL/回调 stub 之前，把请求都吃掉导致响应体为空。
    }

    private function isTokenEndpoint(Request $request): bool
    {
        return str_contains($request->url(), '/admin/oauth/access_token');
    }

    private function isProductsEndpoint(Request $request): bool
    {
        return str_contains($request->url(), '/admin/api/') && str_contains($request->url(), 'products.json');
    }

    public function test_legacy_static_token_is_used_without_hitting_token_endpoint(): void
    {
        Http::fake(function (Request $request) {
            if ($this->isProductsEndpoint($request)) {
                return Http::response(['products' => []]);
            }

            return Http::response([], 404);
        });

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            accessToken: 'shpat_permanent_legacy',
            tokenCacheKey: 'legacy-site',
        );

        $provider->getProducts();

        Http::assertNotSent(fn (Request $r): bool => $this->isTokenEndpoint($r));
        Http::assertSent(function (Request $r): bool {
            return $this->isProductsEndpoint($r)
                && ($r->header('X-Shopify-Access-Token')[0] ?? null) === 'shpat_permanent_legacy';
        });
    }

    public function test_client_credentials_fetches_token_once_and_reuses_cache(): void
    {
        $tokenCalls = 0;
        $businessCalls = 0;
        $sentToken = null;

        Http::fake(function (Request $request) use (&$tokenCalls, &$businessCalls, &$sentToken) {
            if ($this->isTokenEndpoint($request)) {
                $tokenCalls++;

                return Http::response(['access_token' => 'fresh_token', 'expires_in' => 86400]);
            }
            $businessCalls++;
            $sentToken = $request->header('X-Shopify-Access-Token')[0] ?? null;

            return Http::response(['products' => []]);
        });

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            clientId: 'cid',
            clientSecret: 'csec',
            tokenCacheKey: 'us',
        );

        $provider->getProducts();
        $provider->getProducts();

        // 第二次请求应复用缓存，不再触发 token 端点
        $this->assertSame(1, $tokenCalls);
        $this->assertSame(2, $businessCalls);
        $this->assertSame('fresh_token', $sentToken);
        // 缓存里确实存了 token
        $this->assertSame('fresh_token', Cache::get('shopify:token:us'));
    }

    public function test_client_credentials_refreshes_after_cache_is_cleared(): void
    {
        $tokenCalls = 0;

        Http::fake(function (Request $request) use (&$tokenCalls) {
            if ($this->isTokenEndpoint($request)) {
                $tokenCalls++;

                return Http::response(['access_token' => 'tok', 'expires_in' => 86400]);
            }

            return Http::response(['products' => []]);
        });

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            clientId: 'cid',
            clientSecret: 'csec',
            tokenCacheKey: 'us',
        );

        $provider->getProducts();
        $this->assertSame(1, $tokenCalls);

        // 模拟 token 缓存过期（被驱逐）
        Cache::forget('shopify:token:us');

        $provider->getProducts();
        $this->assertSame(2, $tokenCalls);
    }

    public function test_client_credentials_retries_once_after_401_with_fresh_token(): void
    {
        $tokenCalls = 0;
        $businessCalls = 0;

        Http::fake(function (Request $request) use (&$tokenCalls, &$businessCalls) {
            if ($this->isTokenEndpoint($request)) {
                $tokenCalls++;

                return Http::response(['access_token' => "tok_{$tokenCalls}", 'expires_in' => 86400]);
            }
            $businessCalls++;

            // 首次业务请求返回 401（缓存的 token 失效），重试后成功
            return $businessCalls === 1
                ? Http::response(['errors' => 'expired token'], 401)
                : Http::response(['products' => [['id' => 1]]]);
        });

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            clientId: 'cid',
            clientSecret: 'csec',
            tokenCacheKey: 'us',
        );

        $result = $provider->getProducts();

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame(1, $result['total']);
        // 首次获取 + 401 后刷新 = 2 次 token 端点
        $this->assertSame(2, $tokenCalls);
        // 首次 401 + 重试 = 2 次业务端点
        $this->assertSame(2, $businessCalls);
        // 重试用的是刷新后的新 token
        $this->assertSame('tok_2', Cache::get('shopify:token:us'));
    }

    public function test_token_refresh_http_failure_returns_error_and_skips_business_call(): void
    {
        $businessCalls = 0;

        Http::fake(function (Request $request) use (&$businessCalls) {
            if ($this->isTokenEndpoint($request)) {
                return Http::response(['error' => 'invalid_client'], 400);
            }
            $businessCalls++;

            return Http::response(['products' => []]);
        });

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            clientId: 'cid',
            clientSecret: 'csec',
            tokenCacheKey: 'us',
        );

        $result = $provider->getProducts();

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('token 刷新失败', $result['error']);
        $this->assertStringContainsString('HTTP 400', $result['error']);
        $this->assertSame(0, $businessCalls);
    }

    public function test_token_response_without_access_token_returns_error(): void
    {
        Http::fake([
            '*oauth/access_token*' => Http::response(['scope' => 'read_products']),
        ]);

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            clientId: 'cid',
            clientSecret: 'csec',
            tokenCacheKey: 'us',
        );

        $result = $provider->getProducts();

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('缺少 access_token', $result['error']);
    }

    public function test_token_cache_is_isolated_per_site(): void
    {
        Http::fake(function (Request $request) {
            if ($this->isTokenEndpoint($request)) {
                // 按域名区分返回不同 token
                $site = str_contains($request->url(), 'us') ? 'us' : 'eu';

                return Http::response(['access_token' => "tok_{$site}", 'expires_in' => 86400]);
            }

            return Http::response(['products' => []]);
        });

        $us = new ShopifyProvider(domain: 'us.myshopify.com', clientId: 'cid', clientSecret: 'csec', tokenCacheKey: 'us');
        $eu = new ShopifyProvider(domain: 'eu.myshopify.com', clientId: 'cid', clientSecret: 'csec', tokenCacheKey: 'eu');

        $us->getProducts();
        $eu->getProducts();

        $this->assertSame('tok_us', Cache::get('shopify:token:us'));
        $this->assertSame('tok_eu', Cache::get('shopify:token:eu'));
    }

    public function test_legacy_missing_token_returns_clear_error_without_hitting_endpoint(): void
    {
        Http::fake();

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            accessToken: '',
            tokenCacheKey: 'legacy-site',
        );

        $result = $provider->getProducts();

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('未配置凭证', $result['error']);
        // 凭证缺失时不应发起任何网络请求
        Http::assertNothingSent();
    }

    public function test_get_order_propagates_token_refresh_error_instead_of_not_found(): void
    {
        Http::fake(function (Request $request) {
            if ($this->isTokenEndpoint($request)) {
                return Http::response(['error' => 'invalid_client'], 400);
            }

            return Http::response(['orders' => []]);
        });

        $provider = new ShopifyProvider(
            domain: self::DOMAIN,
            clientId: 'cid',
            clientSecret: 'csec',
            tokenCacheKey: 'us',
        );

        $result = $provider->getOrder('123');

        // token 刷新失败应返回真实错误，而不是被掩盖成「订单不存在」
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('token 刷新失败', $result['error']);
        $this->assertStringNotContainsString('不存在', $result['error']);
    }
}

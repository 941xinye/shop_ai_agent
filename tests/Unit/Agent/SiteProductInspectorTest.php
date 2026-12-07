<?php

namespace Tests\Unit\Agent;

use App\Agent\EnvironmentSetup\SiteProductInspector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteProductInspectorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.store.proxy' => null]);
    }

    public function test_returns_false_when_store_api_reports_zero_products(): void
    {
        Http::fake([
            '*/wp-json/wc/store/v1/products*' => Http::response([], 200, ['X-WP-Total' => '0']),
        ]);

        $this->assertFalse($this->inspector()->hasProducts($this->site()));
    }

    public function test_returns_true_when_store_api_reports_products(): void
    {
        Http::fake([
            '*/wp-json/wc/store/v1/products*' => Http::response([['id' => 1, 'name' => '示例']], 200, ['X-WP-Total' => '1']),
        ]);

        $this->assertTrue($this->inspector()->hasProducts($this->site()));
    }

    public function test_falls_back_to_rest_route_when_wp_json_returns_html(): void
    {
        Http::fake(function (Request $request) {
            if (($request['rest_route'] ?? null) === '/wc/store/v1/products') {
                return Http::response([], 200, ['X-WP-Total' => '0']);
            }

            // 固定链接未开启时 /wp-json 返回首页 HTML
            return Http::response('<html><body>coming soon</body></html>', 200);
        });

        $this->assertFalse($this->inspector()->hasProducts($this->site()));

        Http::assertSent(fn (Request $request): bool => ($request['rest_route'] ?? null) === '/wc/store/v1/products');
    }

    public function test_uses_configured_consumer_keys_first(): void
    {
        $site = $this->site();
        $site['consumer_key'] = 'ck_test';
        $site['consumer_secret'] = 'cs_test';

        $hitV3 = false;
        Http::fake(function (Request $request) use (&$hitV3) {
            if (str_contains($request->url(), '/wc/v3/products')) {
                $hitV3 = true;

                return Http::response([['id' => 5, 'name' => '密钥商品']], 200, ['X-WP-Total' => '1']);
            }

            return Http::response('<html>not json</html>', 200);
        });

        $this->assertTrue($this->inspector()->hasProducts($site));
        $this->assertTrue($hitV3);
    }

    public function test_sends_consumer_keys_as_query_params_for_http_sites(): void
    {
        $site = $this->site();
        $site['consumer_key'] = 'ck_test';
        $site['consumer_secret'] = 'cs_test';

        Http::fake(['*' => Http::response([], 200, ['X-WP-Total' => '0'])]);

        $this->inspector()->hasProducts($site);

        // WooCommerce 不支持 HTTP 下的 Basic Auth，只能把密钥放查询参数
        Http::assertSent(fn (Request $request): bool => ($request['consumer_key'] ?? null) === 'ck_test'
            && ($request['consumer_secret'] ?? null) === 'cs_test'
            && ! $request->hasHeader('Authorization'));
    }

    public function test_uses_basic_auth_for_https_sites(): void
    {
        $site = $this->site();
        $site['url'] = 'https://shop.example.com/';
        $site['consumer_key'] = 'ck_test';
        $site['consumer_secret'] = 'cs_test';

        Http::fake(['*' => Http::response([], 200, ['X-WP-Total' => '0'])]);

        $this->assertFalse($this->inspector()->hasProducts($site));

        // 密钥不得出现在 URL 查询串，改用 Basic Auth 头
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization')
            && ! isset($request['consumer_key'])
            && ! isset($request['consumer_secret']));
    }

    public function test_falls_back_to_direct_when_proxy_unreachable(): void
    {
        config(['services.store.proxy' => 'http://127.0.0.1:9']);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            // 配置了代理，首次请求走代理：模拟代理不可达
            if ($calls === 1) {
                throw new ConnectionException('cURL error 7: Failed to connect');
            }

            return Http::response([], 200, ['X-WP-Total' => '0']);
        });

        $this->assertFalse($this->inspector()->hasProducts($this->site()));
        $this->assertSame(2, $calls);
    }

    public function test_does_not_retry_the_proxy_after_it_fails(): void
    {
        config(['services.store.proxy' => 'http://127.0.0.1:9']);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            if ($calls === 1) {
                throw new ConnectionException('cURL error 7: Failed to connect');
            }

            // 直连返回首页 HTML（非商品列表），两个端点都取不到数据
            return Http::response('<html>not json</html>', 200);
        });

        $this->assertNull($this->inspector()->hasProducts($this->site()));

        // 1 次代理失败 + 2 个端点各 1 次直连；若代理失败后仍逐端点重试，会多于 3 次
        $this->assertSame(3, $calls);
    }

    public function test_returns_null_when_no_endpoint_returns_a_product_list(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'unavailable'], 500),
        ]);

        $this->assertNull($this->inspector()->hasProducts($this->site()));
    }

    public function test_returns_null_for_non_woocommerce_driver(): void
    {
        $site = $this->site();
        $site['driver'] = 'shopify';

        Http::fake();

        $this->assertNull($this->inspector()->hasProducts($site));
        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function site(): array
    {
        return [
            'driver' => 'woocommerce',
            'url' => 'http://ur.woo.com/',
            'consumer_key' => '',
            'consumer_secret' => '',
        ];
    }

    private function inspector(): SiteProductInspector
    {
        return app(SiteProductInspector::class);
    }
}

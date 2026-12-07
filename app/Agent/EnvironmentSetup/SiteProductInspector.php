<?php

namespace App\Agent\EnvironmentSetup;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 通过站点自身商品接口判断是否仍有产品数据。
 *
 * 依次尝试「带密钥 REST API → 公开 Store API」与「/wp-json → ?rest_route=」：
 * 固定链接未开启时 /wp-json 会返回首页 HTML，因此保留 ?rest_route= 回退；
 * 密钥鉴权在 HTTPS 下用 Basic Auth（WooCommerce 仅支持 HTTPS Basic Auth），
 * HTTP 站点回退查询参数鉴权；出网代理连接失败后本次调用改为直连。
 * 任一请求返回商品列表（array_is_list）即视为成功，全部失败返回 null，
 * 调用方必须把 null 视为「无法确认」并拒绝删除。
 */
class SiteProductInspector
{
    /**
     * @param  array<string, mixed>  $site
     */
    public function hasProducts(array $site): ?bool
    {
        if ((string) ($site['driver'] ?? '') !== 'woocommerce') {
            return null;
        }

        $url = rtrim((string) ($site['url'] ?? ''), '/');

        if ($url === '') {
            return null;
        }

        $response = $this->requestProducts($site, $url);

        if ($response === null) {
            return null;
        }

        /** @var array<int, mixed> $products send() 已保证响应体是商品列表 */
        $products = $response->json();

        if ($products !== []) {
            return true;
        }

        $total = $response->header('X-WP-Total');

        return is_numeric($total) && (int) $total > 0;
    }

    /**
     * 按「带密钥 REST → 公开 Store API」、「/wp-json → ?rest_route=」、「代理 → 直连」
     * 的顺序逐个尝试，返回首个返回商品列表的响应。
     *
     * @param  array<string, mixed>  $site
     */
    private function requestProducts(array $site, string $url): ?Response
    {
        $key = (string) ($site['consumer_key'] ?? '');
        $secret = (string) ($site['consumer_secret'] ?? '');
        $hasKeys = $key !== '' && $secret !== '';

        // WooCommerce 只在 HTTPS 下接受 Basic Auth，HTTP 站点只能用查询参数鉴权。
        $basicAuth = $hasKeys && str_starts_with(strtolower($url), 'https://') ? [$key, $secret] : null;
        $authQuery = $hasKeys && $basicAuth === null
            ? ['consumer_key' => $key, 'consumer_secret' => $secret]
            : [];

        $endpoints = [];
        if ($hasKeys) {
            $endpoints[] = [$url.'/wp-json/wc/v3/products', $authQuery + ['per_page' => 1], $basicAuth];
            $endpoints[] = [$url.'/', $authQuery + ['rest_route' => '/wc/v3/products', 'per_page' => 1], $basicAuth];
        }
        $endpoints[] = [$url.'/wp-json/wc/store/v1/products', ['per_page' => 1], null];
        $endpoints[] = [$url.'/', ['rest_route' => '/wc/store/v1/products', 'per_page' => 1], null];

        $proxy = config('services.store.proxy');
        $proxyUsable = is_string($proxy) && $proxy !== '';

        foreach ($endpoints as [$endpoint, $query, $auth]) {
            $modes = $proxyUsable ? [$proxy, null] : [null];

            foreach ($modes as $mode) {
                ['response' => $response, 'connectionFailed' => $connectionFailed] = $this->send($endpoint, $query, $mode, $auth);

                if ($response !== null) {
                    return $response;
                }

                if ($mode !== null && $connectionFailed) {
                    // 代理不可达时本次调用不再尝试代理，避免每个端点都白等一次超时
                    $proxyUsable = false;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array{0: string, 1: string}|null  $auth
     * @return array{response: ?Response, connectionFailed: bool}
     */
    private function send(string $endpoint, array $query, ?string $proxy, ?array $auth): array
    {
        try {
            $request = Http::timeout(15)->acceptJson();

            if ($auth !== null) {
                $request = $request->withBasicAuth($auth[0], $auth[1]);
            }

            if ($proxy !== null) {
                $request = $request->withOptions(['proxy' => $proxy]);
            }

            $response = $request->get($endpoint, $query);
        } catch (Throwable) {
            // 异常只可能来自传输层（连接被拒绝/超时），据此判断代理是否可用
            return ['response' => null, 'connectionFailed' => $proxy !== null];
        }

        if (! $response->successful()) {
            return ['response' => null, 'connectionFailed' => false];
        }

        $products = $response->json();

        return [
            'response' => is_array($products) && array_is_list($products) ? $response : null,
            'connectionFailed' => false,
        ];
    }
}

<?php

namespace App\Agent\EnvironmentSetup;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 通过站点自身商品接口判断是否仍有产品数据。
 *
 * WooCommerce 走公开 Store API（无需密钥）；查询失败或平台不支持时返回 null，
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

        try {
            $request = Http::timeout(15)->acceptJson();

            $proxy = config('services.store.proxy');

            if (is_string($proxy) && $proxy !== '') {
                $request = $request->withOptions(['proxy' => $proxy]);
            }

            $response = $request->get($url.'/wp-json/wc/store/v1/products', ['per_page' => 1]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $products = $response->json();

        if (! is_array($products)) {
            return null;
        }

        if ($products !== []) {
            return true;
        }

        $total = $response->header('X-WP-Total');

        return is_numeric($total) && (int) $total > 0;
    }
}

<?php

namespace App\Agent\Integrations;

/**
 * Webhook 签名校验 —— 防伪造请求。
 *
 * Shopify：HMAC-SHA256(req_body, webhook_secret) → X-Shopify-Hmac-Sha256 header
 *   参考：https://shopify.dev/docs/apps/build/webhooks/verify-webhooks
 *
 * WooCommerce：自定义 Header 里带共享密钥（wc-webhook-signature 或自定义）
 *   或直接用 Basic Auth header 里的 password 部分
 */
class WebhookVerifier
{
    /**
     * Shopify 签名校验。
     *
     * @param  array<string, string>  $headers  原始 header 字典
     * @param  string  $rawBody  请求体原文
     */
    public static function shopify(array $headers, string $rawBody, string $webhookSecret): bool
    {
        $hmac = $headers['x-shopify-hmac-sha256']
            ?? $headers['X-Shopify-Hmac-Sha256']
            ?? null;

        if ($hmac === null || $webhookSecret === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $rawBody, $webhookSecret, true));

        return hash_equals($expected, $hmac);
    }

    /**
     * WooCommerce 签名校验。
     * 两种方式：
     *   1) Custom Header: X-Wc-Webhook-Signature: <共享密钥>
     *   2) Basic Auth password 匹配
     */
    public static function woocommerce(array $headers, string $secret): bool
    {
        // 方式 1：自定义 header
        $sig = $headers['x-wc-webhook-signature'] ?? $headers['X-Wc-Webhook-Signature'] ?? null;
        if ($sig !== null && $secret !== '') {
            return hash_equals($secret, $sig);
        }

        // 方式 2：Basic Auth password 部分
        $auth = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (stripos($auth, 'Basic ') === 0) {
            [$user, $pass] = explode(':', base64_decode(substr($auth, 6).'==='), 2);

            return hash_equals($secret, $pass);
        }

        return false;
    }
}

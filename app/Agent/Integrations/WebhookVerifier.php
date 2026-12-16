<?php

namespace App\Agent\Integrations;

final class WebhookVerifier
{
    public static function verify(string $provider, array $headers, string $body, string $secret): bool
    {
        $signature = match ($provider) {
            'woocommerce' => $headers['x-wc-webhook-signature'] ?? null,
            'shopify' => $headers['x-shopify-hmac-sha256'] ?? null,
            default => null,
        };

        return $secret !== '' && is_string($signature)
            && hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), $signature);
    }
}

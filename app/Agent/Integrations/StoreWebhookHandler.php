<?php

namespace App\Agent\Integrations;

use App\Jobs\StoreWebhookJob;
use App\Models\StoreWebhookLog;
use App\Services\AgentNotificationService;
use Illuminate\Support\Facades\Log;
use Throwable;

class StoreWebhookHandler
{
    public function __construct(private readonly StoreRegistry $registry) {}

    public function handle(string $provider, string $storeName, string $topic, string $rawBody, array $headers, ?string $ip = null): array
    {
        $site = $this->registry->find($storeName);
        if (! $site || ($site['driver'] ?? null) !== $provider) {
            return ['ok' => false, 'processed' => false, 'reason' => 'unknown_store'];
        }
        $headers = array_change_key_case($headers);
        $route = AgentNotificationService::routeHash($site);
        $source = $provider === 'shopify' ? ($headers['x-shopify-shop-domain'] ?? '') : ($headers['x-wc-webhook-source'] ?? '');
        $expected = $provider === 'shopify' ? ($site['domain'] ?? '') : ($site['url'] ?? '');
        if (! WebhookVerifier::verify($provider, $headers, $rawBody, (string) ($site['webhook_secret'] ?? ''))
            || ($source !== '' && rtrim($source, '/') !== rtrim($expected, '/'))
            || ($source === '' && $route !== null)) {
            Log::channel('agent')->warning('webhook_verify_failed', ['store' => $storeName]);

            return ['ok' => true, 'processed' => false, 'reason' => 'verify_failed'];
        }
        $payload = json_decode($rawBody, true, flags: JSON_BIGINT_AS_STRING);
        if (! is_array($payload) || $topic === '' || strlen($topic) > 64) {
            return ['ok' => true, 'processed' => false, 'reason' => 'invalid_payload'];
        }
        $log = StoreWebhookLog::query()->createOrFirst([
            'event_id' => StoreWebhookLog::makeEventId($storeName, $provider, $expected, $topic, $headers, $rawBody),
        ], [
            'store_name' => $storeName, 'provider' => $provider, 'topic' => $topic, 'verified' => true,
            'route_hash' => $route, 'dispatched_at' => $route ? now() : null, 'processed' => $route === null, 'payload_json' => $payload, 'ip' => $ip, 'received_at' => now(),
        ]);
        if (! $log->wasRecentlyCreated) {
            return ['ok' => true, 'processed' => $log->processed, 'reason' => 'duplicate'];
        }
        if ($route === null) {
            return ['ok' => true, 'processed' => true, 'reason' => 'notifications_disabled'];
        }
        try {
            StoreWebhookJob::dispatch($log->id);
        } catch (Throwable $error) {
            Log::channel('agent')->error('webhook_dispatch_failed', ['log_id' => $log->id, 'error' => $error::class]);

            return ['ok' => true, 'processed' => false, 'reason' => 'dispatch_failed'];
        }

        return ['ok' => true, 'processed' => true];
    }
}

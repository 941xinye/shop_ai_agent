<?php

namespace Tests\Feature\Agent;

use App\Jobs\SendStoreNotification;
use App\Jobs\StoreWebhookJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StoreNotificationTest extends TestCase
{
    use RefreshDatabase;

    private array $cards = [];

    private int $failures = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(8, 0));
        config(['queue.default' => 'sync', 'services.feishu.base_url' => 'https://cards.test',
            'services.store.report_timezone' => 'Asia/Shanghai', 'services.store.low_stock_threshold' => 5,
            'services.feishu.app_id' => 'fake', 'services.feishu.app_secret' => 'fake',
            'services.store.sites' => [
                ['name' => 'wc', 'driver' => 'woocommerce', 'url' => 'https://shop.test', 'webhook_secret' => 'key', 'notification_chat_id' => 'oc_wc'],
                ['name' => 'us', 'driver' => 'shopify', 'domain' => 'us.myshopify.com', 'webhook_secret' => 'key2', 'notification_chat_id' => 'oc_us'],
            ]]);
        Http::preventStrayRequests();
        Http::fake(['cards.test/open-apis/auth/*' => Http::response(['code' => 0, 'tenant_access_token' => 'fake']),
            'cards.test/open-apis/im/*' => function ($request) {
                $this->cards[] = $request->data();
                if ($this->failures > 0) {
                    $this->failures--;

                    return Http::response(['code' => 0, 'data' => []]);
                }

                return Http::response(['code' => 0, 'data' => ['message_id' => 'card']]);
            }]);
    }

    private function event(string $topic, array $data, string $id, string $site = 'wc', ?string $signature = null): void
    {
        $shop = $site === 'us';
        $provider = $shop ? 'shopify' : 'woocommerce';
        $body = json_encode($data, JSON_THROW_ON_ERROR);
        $sig = $signature ?? base64_encode(hash_hmac('sha256', $body, $shop ? 'key2' : 'key', true));
        $headers = $shop ? ['HTTP_X_SHOPIFY_TOPIC' => $topic, 'HTTP_X_SHOPIFY_HMAC_SHA256' => $sig, 'HTTP_X_SHOPIFY_WEBHOOK_ID' => $id, 'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'us.myshopify.com']
            : ['HTTP_X_WC_WEBHOOK_TOPIC' => $topic, 'HTTP_X_WC_WEBHOOK_SIGNATURE' => $sig, 'HTTP_X_WC_WEBHOOK_DELIVERY_ID' => $id, 'HTTP_X_WC_WEBHOOK_SOURCE' => 'https://shop.test/'];
        $this->call('POST', "/api/webhook/$provider/$site", [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    }

    public function test_invalid_signatures_cannot_reserve_delivery_or_send_personal_data(): void
    {
        $order = ['id' => 32, 'currency' => 'USD', 'total' => '19.90', 'billing' => ['email' => 'private@test.example']];
        $this->event('order.created', $order, 'a', 'wc', 'key');
        Http::assertNothingSent();
        $this->event('order.created', $order, 'a');
        $this->event('order.created', $order, 'a');
        $this->event('order.created', $order, 'b');
        $this->assertCount(1, $this->cards);
        $this->assertSame('oc_wc', $this->cards[0]['receive_id']);
        $this->assertStringContainsString('19.90', $this->cards[0]['content']);
        $this->assertStringNotContainsString('private', $this->cards[0]['content']);
        $this->assertDatabaseHas('store_notifications', ['kind' => 'order', 'status' => 'sent']);
    }

    public function test_database_queue_commits_event_before_delivery_and_does_not_serialize_customer_data(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
        $this->event('orders/cancelled', ['id' => 99, 'email' => 'sensitive@example.test'], 'a', 'us');
        $this->assertDatabaseHas('store_webhook_logs', ['processed' => false]);
        $this->assertDatabaseCount('store_notifications', 0);
        $this->assertStringNotContainsString('sensitive', DB::table('jobs')->sole()->payload);
        Queue::connection('database')->pop()->fire();
        Http::assertNothingSent();
        $this->assertDatabaseHas('store_webhook_logs', ['processed' => true]);
        $this->assertDatabaseHas('store_notifications', ['kind' => 'exception', 'status' => 'pending']);
        $this->assertStringNotContainsString('sensitive', DB::table('jobs')->sole()->payload);
        Queue::connection('database')->pop()->fire();
        $this->assertDatabaseHas('store_notifications', ['status' => 'sent', 'message_id' => 'card']);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertCount(1, $this->cards);
    }

    public function test_site_threshold_and_order_events_are_scoped_even_for_shared_event_ids(): void
    {
        config(['services.store.sites.0.low_stock_threshold' => 2]);
        $this->event('product.updated', ['id' => 1, 'stock_quantity' => 3], 'high');
        $this->event('product.updated', ['id' => 1, 'stock_quantity' => 2], 'low');
        $this->event('order.created', ['id' => 1, 'total' => '9.99', 'currency' => 'USD'], 'order');
        $this->event('orders/create', ['id' => 1, 'total_price' => '9.99', 'currency' => 'USD'], 'order', 'us');
        $this->assertCount(3, $this->cards);
        $this->assertSame(['oc_wc', 'oc_wc', 'oc_us'], array_column($this->cards, 'receive_id'));
        $this->assertSame(3, count(array_unique(array_column($this->cards, 'uuid'))));
    }

    public function test_thresholds_order_exceptions_and_location_scope(): void
    {
        $this->event('product.updated', ['id' => 5, 'stock_quantity' => 6], 'one');
        $this->event('product.updated', ['id' => 5, 'stock_quantity' => null], 'two');
        $this->event('product.updated', ['id' => 5, 'stock_quantity' => 0], 'three');
        $this->event('order.updated', ['id' => 5, 'status' => 'failed'], 'four');
        $this->event('order.updated', ['id' => 5, 'status' => 'processing'], 'five');
        foreach ([1, 2, 2] as $i => $location) {
            $this->event('inventory_levels/update', ['inventory_item_id' => 678, 'location_id' => $location, 'available' => 5 - $i], "inv$i", 'us');
        }
        $this->assertCount(4, $this->cards);
        $this->assertSame(3, DB::table('store_notifications')->where('kind', 'stock')->count());
        $this->assertDatabaseHas('store_notifications', ['kind' => 'exception', 'store_name' => 'wc']);
    }

    public function test_daily_totals_are_exact_deduplicated_and_separated_by_currency_and_store(): void
    {
        foreach (['0.10', '0.20', '7.00'] as $i => $amount) {
            $data = ['id' => 100 + $i, 'total_price' => $amount, 'currency' => $i === 2 ? 'EUR' : 'USD'];
            $this->event('orders/create', $data, "order$i", 'us');
            $this->event('orders/paid', $data, "paid$i", 'us');
        }
        $this->travel(1)->day();
        $this->event('orders/create', ['id' => 999, 'total_price' => '99.00', 'currency' => 'USD'], 'now', 'us');
        $this->artisan('store:daily')->assertSuccessful();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertCount(6, $this->cards);
        $reports = collect($this->cards)->slice(4)->keyBy('receive_id');
        $this->assertStringContainsString('USD 0.30', $reports['oc_us']['content']);
        $this->assertStringContainsString('EUR 7.00', $reports['oc_us']['content']);
        $this->assertStringNotContainsString('99.00', $reports['oc_us']['content']);
        $this->assertStringNotContainsString('USD', $reports['oc_wc']['content']);
    }

    public function test_disabled_routes_and_changed_recipients_cannot_receive_old_events(): void
    {
        Queue::fake();
        config(['services.store.sites.0.webhook_secret' => '']);
        $this->event('order.created', ['id' => 12], 'one');
        config(['services.store.sites.0.webhook_secret' => 'key', 'services.store.sites.0.notification_chat_id' => null]);
        $this->event('order.created', ['id' => 13], 'two');
        config(['services.store.sites.0.notification_chat_id' => 'oc_wc']);
        $this->event('order.created', ['id' => 14], 'three');
        foreach (Queue::pushed(StoreWebhookJob::class) as $job) {
            app()->call([$job, 'handle']);
            app()->call([$job, 'handle']);
        }
        Queue::assertPushed(SendStoreNotification::class, 1);
        config(['services.store.sites.0.notification_chat_id' => 'oc_other']);
        app()->call([Queue::pushed(SendStoreNotification::class)->sole(), 'handle']);
        Http::assertNothingSent();
        $this->assertDatabaseHas('store_notifications', ['status' => 'skipped']);
    }

    public function test_missing_ack_retries_with_stable_uuid_and_stops_after_three_attempts(): void
    {
        $this->failures = 1;
        $this->event('order.created', ['id' => 10], 'a');
        $this->artisan('store:notify-recover')->assertSuccessful();
        $this->assertCount(1, $this->cards);
        $this->travel(1)->minute();
        $this->artisan('store:notify-recover')->assertSuccessful();
        $this->assertCount(2, $this->cards);
        $this->assertNotEmpty($this->cards[0]['uuid']);
        $this->assertSame($this->cards[0]['uuid'], $this->cards[1]['uuid']);
        $this->assertDatabaseHas('store_notifications', ['status' => 'sent', 'attempts' => 2]);
        $this->failures = 9;
        $this->event('order.created', ['id' => 11], 'b');
        for ($i = 0; $i < 4; $i++) {
            $this->travel(3)->minutes();
            $this->artisan('store:notify-recover')->assertSuccessful();
        }
        $this->assertCount(5, $this->cards);
        $this->assertDatabaseHas('store_notifications', ['status' => 'failed', 'attempts' => 3]);
    }

    public function test_recovery_handles_lost_jobs_and_daily_waits_for_previous_day_backlog(): void
    {
        config(['services.store.sites.1.notification_chat_id' => null]);
        $this->travelTo(now()->setTime(15, 59));
        Queue::fake();
        $this->event('order.created', ['id' => 20, 'total' => '8.21', 'currency' => 'USD'], 'late');
        $this->travel(2)->minutes();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertDatabaseCount('store_notifications', 0);
        $this->travel(5)->minutes();
        $this->artisan('store:notify-recover')->assertSuccessful();
        $this->artisan('store:notify-recover')->assertSuccessful();
        Queue::assertPushed(StoreWebhookJob::class, 2);
        app()->call([Queue::pushed(StoreWebhookJob::class)->last(), 'handle']);
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertDatabaseHas('store_notifications', ['report_day' => '2026-12-15', 'kind' => 'order']);
        $this->assertDatabaseHas('store_notifications', ['report_day' => '2026-12-15', 'kind' => 'daily']);
        DB::table('store_notifications')->where('kind', 'order')->update(['status' => 'sending', 'attempts' => 1]);
        $this->travel(6)->minutes();
        $this->artisan('store:notify-recover')->assertSuccessful();
        foreach (Queue::pushed(SendStoreNotification::class) as $job) {
            app()->call([$job, 'handle']);
        }
        $this->assertCount(2, $this->cards);
        $this->assertSame(2, DB::table('store_notifications')->where('status', 'sent')->count());
    }

    public function test_unacknowledged_delivery_is_not_replayed_beyond_deduplication_window(): void
    {
        $this->failures = 1;
        $this->event('order.created', ['id' => 45], 'late');
        $this->travel(61)->minutes();
        $this->artisan('store:notify-recover')->assertSuccessful();
        $this->assertCount(1, $this->cards);
        $this->assertDatabaseHas('store_notifications', ['status' => 'uncertain', 'attempts' => 1]);
    }

    public function test_a_missed_report_is_backfilled_once_after_multi_day_delay(): void
    {
        config(['services.store.sites.1.notification_chat_id' => null]);
        $this->event('order.created', ['id' => 32, 'currency' => 'USD', 'total' => '12.34'], 'missed');
        $this->travel(3)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertDatabaseHas('store_notifications', ['report_day' => '2026-12-15', 'kind' => 'daily', 'status' => 'sent']);
        $this->assertSame(2, DB::table('store_notifications')->where('kind', 'daily')->count());
    }

    public function test_replacement_store_can_reuse_a_delivery_id(): void
    {
        $this->event('order.created', ['id' => 32], 'same');
        config(['services.store.sites.0.url' => 'https://new.test']);
        $body = '{"id":33}';
        $this->call('POST', '/api/webhook/woocommerce/wc', [], [], [], [
            'HTTP_X_WC_WEBHOOK_TOPIC' => 'order.created', 'HTTP_X_WC_WEBHOOK_SOURCE' => 'https://new.test/',
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, 'key', true)),
            'HTTP_X_WC_WEBHOOK_DELIVERY_ID' => 'same', 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();
        $this->assertCount(2, $this->cards);
    }

    public function test_source_and_provider_must_match_configured_store(): void
    {
        config(['services.store.sites.1.domain' => 'other.myshopify.com']);
        $this->event('orders/create', ['id' => 42], 'test', 'us');
        $this->postJson('/api/webhook/shopify/wc', ['id' => 42])->assertNotFound();
        $this->assertDatabaseCount('store_webhook_logs', 0);
        Http::assertNothingSent();
    }
}

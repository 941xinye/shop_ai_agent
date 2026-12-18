<?php

namespace Tests\Feature\Agent;

use App\Jobs\SendStoreNotification;
use App\Jobs\StoreWebhookJob;
use App\Services\AgentNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StoreNotificationTest extends TestCase
{
    use RefreshDatabase;

    private array $cards = [];

    private int $failures = 0;

    public function test_three_mornings_report_each_previous_local_day_once_per_site(): void
    {
        $start = CarbonImmutable::parse('2026-12-19', 'Asia/Shanghai');
        foreach (range(0, 2) as $offset) {
            $day = $start->addDays($offset);
            foreach (['09:00', '09:15', '10:00'] as $slot) {
                $this->travelTo($day->setTimeFromTimeString($slot)->utc());
                if ($offset === 1 && $slot === '09:00') {
                    continue;
                }
                $this->artisan('store:daily')->assertSuccessful();
                $reports = DB::table('store_notifications')->where('kind', 'daily');
                $this->assertSame(2 * ($offset + 1), $reports->count());
                $this->assertSame(2, $reports->where('report_day', $day->subDay()->toDateString())
                    ->distinct()->count('route_hash'));
            }
        }
    }

    public function test_morning_recovery_shares_the_hourly_lock_and_skips_duplicate_reports(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'store:daily'));
        $this->assertCount(2, $events);
        $this->assertCount(1, $events->map(fn ($event) => $event->mutexName())->unique());
        foreach (['08:59' => 0, '09:00' => 1, '09:14' => 0, '09:15' => 1, '10:00' => 1, '10:15' => 0] as $time => $due) {
            $this->travelTo(Carbon::parse("2026-12-18 $time", 'Asia/Shanghai')->utc());
            $this->assertCount($due, $events->filter(fn ($event) => $event->isDue($this->app)), $time);
            if (in_array($time, ['09:15', '10:00'], true)) {
                $this->artisan('store:daily')->assertSuccessful();
                $this->assertSame(2, DB::table('store_notifications')->where('kind', 'daily')->count());
            }
        }
    }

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

    public function test_notification_window_rejects_invalid_expiry(): void
    {
        $site = config('services.store.sites.0') + ['environment' => 'test'];
        foreach ([null, '', now()->addDay()->timestamp.'invalid'] as $until) {
            $this->assertNull(AgentNotificationService::routeHash($site + ['notification_until' => $until]));
        }
    }

    public function test_notification_window_expiring_during_reconciliation_skips_delivery(): void
    {
        $site = config('services.store.sites.0') + ['environment' => 'test', 'notification_until' => now()->addSecond()->timestamp,
            'consumer_key' => 'test', 'consumer_secret' => 'secret'];
        Http::fake(['shop.test/*' => function () {
            $this->travel(2)->seconds();

            return Http::response([['id' => 9, 'currency' => 'USD', 'total' => '10.00']]);
        }]);

        app(AgentNotificationService::class)->daily($site, '2026-12-14');

        Http::assertSentCount(1);
        $this->assertDatabaseCount('store_notifications', 0);
        $this->assertDatabaseCount('store_alert_cases', 0);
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

    public function test_payment_and_incremental_refunds_are_counted_once_on_receipt_day(): void
    {
        $order = ['id' => 17, 'total' => '20.00', 'currency' => 'USD'];
        $this->event('order.created', $order + ['status' => 'pending'], 'create');
        $this->travel(1)->days();
        $paid = $order + ['date_paid_gmt' => '2026-12-16T01:00:00', 'status' => 'processing'];
        $refunds = [['id' => 8, 'total' => '-2.10']];
        $this->event('order.updated', $paid + ['refunds' => $refunds], 'first');
        $this->event('order.updated', $paid + ['refunds' => $refunds], 'repeat');
        $this->travel(1)->days();
        $refunds[] = ['id' => 9, 'total' => '-0.20'];
        $this->event('order.updated', $paid + ['refunds' => $refunds], 'second');
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $reports = DB::table('store_notifications')->where(['kind' => 'daily', 'store_name' => 'wc'])->pluck('content', 'report_day');
        $this->assertStringContainsString('实收 0 · 退款 0', $reports['2026-12-15']);
        $this->assertStringContainsString('实收 20.00 · 退款 2.10 · 净额 17.90', $reports['2026-12-16']);
        $this->assertStringContainsString('实收 0 · 退款 0.20 · 净额 -0.20', $reports['2026-12-17']);
        $this->assertStringContainsString('净额较前日 -18.10', $reports['2026-12-17']);
    }

    public function test_shopify_refund_transactions_and_platform_discrepancies(): void
    {
        config(['services.store.sites.1.access_token' => 'test']);
        Http::fake(['us.myshopify.com/*' => Http::sequence()
            ->push(['orders' => [['id' => 2, 'currency' => 'USD', 'total_price' => '2.00']]], 200, ['Link' => '<https://us.myshopify.com/orders.json?page_info=next>; rel="next"'])
            ->push(['orders' => [['id' => 1, 'currency' => 'EUR', 'total_price' => '7.50']]])]);
        $order = ['id' => 1, 'total_price' => '7.50', 'currency' => 'USD'];
        $this->event('orders/paid', $order, 'paid', 'us');
        $transaction = ['id' => 11, 'kind' => 'refund', 'amount' => '1.25', 'currency' => 'USD'];
        $refund = ['id' => 77, 'order_id' => 1, 'transactions' => [$transaction + ['status' => 'success'], ['id' => 12, 'status' => 'failure'] + $transaction]];
        $this->event('refunds/create', $refund, 'refund', 'us');
        $this->event('orders/updated', $order + ['financial_status' => 'partially_refunded', 'refunds' => [$refund]], 'update', 'us');
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $report = DB::table('store_notifications')->where(['kind' => 'daily', 'store_name' => 'us'])->value('content');
        $this->assertStringContainsString('实收 7.50 · 退款 1.25 · 净额 6.25', $report);
        $this->assertStringContainsString('疑似漏报 1 [2]', $report);
        $this->assertStringContainsString('币种或金额差异 1 [1]', $report);
    }

    public function test_historical_preview_is_repeatable_and_does_not_send_or_include_unverified_logs(): void
    {
        config(['services.store.sites.0.consumer_key' => 'test', 'services.store.sites.0.consumer_secret' => 'secret']);
        Http::fake(['shop.test/*' => Http::response([['id' => 5, 'currency' => 'USD', 'total' => '4.0']])]);
        $this->event('order.created', ['id' => 5, 'total' => '4.00', 'currency' => 'USD', 'status' => 'failed'], 'five');
        $this->event('order.created', ['id' => 6, 'total' => '7.00', 'currency' => 'USD'], 'six');
        DB::table('store_webhook_logs')->where('payload_json->id', 6)->update(['verified' => false]);
        DB::table('store_order_events')->delete();
        $sent = count($this->cards);
        $this->artisan('store:report-backfill')->assertSuccessful();
        $this->artisan('store:report-backfill')->assertSuccessful();
        $this->assertDatabaseCount('store_order_events', 1);
        $this->artisan('store:report-preview wc 2026-12-15')
            ->expectsOutputToContain('订单额 USD 4.00 · 实收 0')
            ->expectsOutputToContain('平台订单 1 · 疑似漏报 0 · 币种或金额差异 0 · 仅回调 0')->assertSuccessful();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'shop.test/') && $request['after'] === '2026-12-14T15:59:59+00:00' && $request['before'] === '2026-12-15T16:00:00+00:00');
        $this->assertCount($sent, $this->cards);
    }

    public function test_incomplete_platform_response_and_uncertain_payments_are_visible(): void
    {
        config(['services.store.sites.1.access_token' => 'test']);
        Http::fake(['us.myshopify.com/*' => Http::response([], 503)]);
        $this->event('orders/create', ['id' => 1, 'financial_status' => 'partially_paid', 'currency' => 'USD', 'total_price' => '100'], 'partial', 'us');
        $this->artisan('store:report-preview us 2026-12-15')
            ->expectsOutputToContain('金额待核对 1 笔')
            ->expectsOutputToContain('实收 0 · 退款 0')
            ->expectsOutputToContain('平台核对未完成')->assertSuccessful();
    }

    public function test_unverified_payment_date_and_refund_without_amount_do_not_inflate_totals(): void
    {
        $this->event('order.created', ['id' => 45, 'total' => '25.00', 'currency' => 'USD', 'status' => 'cancelled', 'date_paid' => '0000-00-00T00:00:00'], 'cancel');
        $this->event('order.updated', ['id' => 45, 'status' => 'refunded'], 'refund');
        $this->artisan('store:report-preview wc 2026-12-15')
            ->expectsOutputToContain('付款 0 单 · 退款 0 笔 · 金额待核对 1 笔')
            ->expectsOutputToContain('订单额 USD 25.00 · 实收 0 · 退款 0 · 净额 0')
            ->expectsOutputToContain('平台未核对')->assertSuccessful();
    }

    public function test_woocommerce_same_second_deliveries_preserve_distinct_orders_and_refund_snapshots(): void
    {
        foreach ([1, 2, 2] as $id) {
            $this->event('order.created', ['id' => $id, 'currency' => 'USD', 'total' => '20.00'], 'same');
        }
        $refunds = [];
        foreach ([3, 4] as $id) {
            $refunds[] = ['id' => $id, 'total' => '-1.00'];
            $this->event('order.updated', ['id' => 1, 'currency' => 'USD', 'refunds' => $refunds], 'same');
        }
        $this->assertDatabaseCount('store_webhook_logs', 4);
        $this->artisan('store:report-preview wc 2026-12-15')
            ->expectsOutputToContain('新增订单 2')
            ->expectsOutputToContain('实收 0 · 退款 2.00 · 净额 -2.00')->assertSuccessful();
    }

    public function test_store_alerts_compare_exact_currency_totals_and_send_one_card_after_preview(): void
    {
        for ($day = 1; $day <= 7; $day++) {
            $this->event('orders/paid', ['id' => $day, 'currency' => 'USD', 'total_price' => '10.00', 'line_items' => [['product_id' => 91], ['product_id' => 91]]], "paid$day", 'us');
            $this->event('orders/paid', ['id' => 100 + $day, 'currency' => 'EUR', 'total_price' => '7.00'], "eur$day", 'us');
            $this->travel(1)->days();
        }
        $this->event('orders/paid', ['id' => 8, 'currency' => 'USD', 'total_price' => '5.00'], 'last', 'us');
        $this->event('orders/paid', ['id' => 108, 'currency' => 'EUR', 'total_price' => '3.51'], 'last-eur', 'us');
        $this->event('orders/create', ['id' => 400, 'financial_status' => 'partially_paid', 'currency' => 'GBP', 'total_price' => '30.00'], 'partial-gbp', 'us');
        $this->event('refunds/create', ['id' => 33, 'order_id' => 8, 'transactions' => [
            ['id' => 42, 'kind' => 'refund', 'status' => 'success', 'amount' => '1.00', 'currency' => 'USD'],
        ]], 'refund', 'us');
        $this->artisan('store:report-preview us 2026-12-22')
            ->expectsOutputToContain('销售骤降 USD')->expectsOutputToContain('退款率异常 USD')->assertSuccessful();
        $this->assertDatabaseMissing('store_notifications', ['kind' => 'business_alert']);
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $this->artisan('store:daily')->assertSuccessful();
        $alert = DB::table('store_notifications')->where('kind', 'business_alert')->sole();
        $this->assertSame('sent', $alert->status);
        $this->assertSame('us', $alert->store_name);
        $this->assertStringContainsString('下降 50.0%', $alert->content);
        $this->assertStringContainsString('退款率异常 USD 20.0%', $alert->content);
        $this->assertStringContainsString('商品 #91 关联付款单从日均 1.0 降至 0', $alert->content);
        $this->assertStringContainsString('订单 #8', $alert->content);
        $this->assertStringNotContainsString('EUR', $alert->content);
        $this->assertStringContainsString('经营异常预警', collect($this->cards)->last()['content']);
    }

    public function test_zero_order_streak_requires_complete_reconciliation_and_only_warns_once(): void
    {
        config(['services.store.sites.0.consumer_key' => 'test', 'services.store.sites.0.consumer_secret' => 'secret', 'services.store.alerts.zero_days' => 2]);
        Http::fake(['shop.test/*' => Http::sequence()->push([])->push([], 503)->push([])->push([])->push([])
            ->push([['id' => 789, 'currency' => 'USD', 'total' => '1.00', 'line_items' => [['product_id' => 444]]]])->push([])->push([])]);
        foreach (range(1, 8) as $day) {
            $this->travel(1)->days();
            $this->artisan('store:daily')->assertSuccessful();
        }
        $alerts = DB::table('store_notifications')->where('kind', 'business_alert')->orderBy('report_day')->pluck('content', 'report_day');
        $this->assertSame(['2026-12-18', '2026-12-20', '2026-12-22'], $alerts->keys()->all());
        $this->assertStringContainsString('连续 2 天零订单', $alerts['2026-12-18']);
        $this->assertStringContainsString('疑似漏报 1 单 [789]', $alerts['2026-12-20']);
        $this->assertStringContainsString('订单 #789 · 商品 #444', $alerts['2026-12-20']);
        $this->assertStringContainsString('连续 2 天零订单', $alerts['2026-12-22']);
        $this->assertStringContainsString('测试结账', $alerts['2026-12-22']);
    }

    public function test_refund_only_day_does_not_divide_by_zero_or_infer_a_sales_baseline(): void
    {
        $this->event('order.updated', ['id' => 9, 'currency' => 'USD', 'refunds' => [['id' => 8, 'total' => '-1.25']]], 'refund');
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $alert = DB::table('store_notifications')->where('kind', 'business_alert')->sole();
        $this->assertStringContainsString('无实收，退款 1.25', $alert->content);
        $this->assertStringNotContainsString('销售骤降', $alert->content);
    }

    public function test_refund_diagnosis_uses_successful_lines_only_and_never_exposes_free_text(): void
    {
        $refund = ['id' => 66, 'order_id' => 19, 'note' => 'damaged item private@test.example', 'refund_line_items' => [
            ['line_item' => ['product_id' => 42, 'name' => 'private@test.example']],
            ['line_item' => ['product_id' => 'invalid']],
        ], 'transactions' => [['id' => 101, 'kind' => 'refund', 'status' => 'success', 'amount' => '5.10', 'currency' => 'USD']]];
        $early = $refund;
        unset($early['refund_line_items']);
        $this->event('refunds/create', $early, 'early', 'us');
        $this->event('refunds/create', $refund, 'refund', 'us');
        $this->event('orders/updated', ['id' => 19, 'line_items' => [['product_id' => 98]], 'refunds' => [$refund]], 'snapshot', 'us');
        $this->event('order.updated', ['id' => 19, 'currency' => 'USD', 'line_items' => [['product_id' => 777]], 'refunds' => [
            ['id' => 101, 'total' => '-4.00', 'reason' => '物流延迟，电话 13812345678'],
        ]], 'wc');
        $this->assertStringNotContainsString('private@', DB::table('store_order_events')->where('currency', 'USD')->pluck('evidence')->implode(''));
        DB::table('store_order_events')->update(['evidence' => null]);
        $this->artisan('store:report-backfill')->assertSuccessful();
        $this->assertDatabaseCount('store_order_events', 2);
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $alerts = DB::table('store_notifications')->where('kind', 'business_alert')->pluck('content', 'store_name');
        $this->assertSame(1, substr_count($alerts['us'], '订单 #19'));
        $this->assertStringContainsString('退款商品 #42', $alerts['us']);
        $this->assertStringContainsString('破损', $alerts['us']);
        $this->assertStringContainsString('包装', $alerts['us']);
        $this->assertStringNotContainsString('#98', $alerts['us']);
        $this->assertStringNotContainsString('777', $alerts['us']);
        $this->assertStringContainsString('订单商品 #777', $alerts['wc']);
        $this->assertStringContainsString('物流延迟', $alerts['wc']);
        $this->assertStringContainsString('承运商', $alerts['wc']);
        $this->assertStringNotContainsString('13812345678', $alerts['wc']);
        $this->assertStringNotContainsString('private@', $alerts['us']);
    }

    public function test_diagnosis_ranks_refunds_and_keeps_cross_day_snapshots_out_of_the_alert(): void
    {
        $refunds = [['id' => 1, 'total' => '-15.00', 'reason' => 'damaged']];
        $this->event('order.updated', ['id' => 10, 'currency' => 'USD', 'refunds' => $refunds], 'old');
        $this->travel(1)->days();
        foreach ([2, 3, 4, 5] as $id) {
            $refunds[] = ['id' => $id, 'total' => "-$id.00", 'reason' => 'custom private text'];
        }
        $this->event('order.updated', ['id' => 10, 'currency' => 'USD', 'refunds' => $refunds], 'new');
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $card = DB::table('store_notifications')->where(['kind' => 'business_alert', 'report_day' => '2026-12-16'])->value('content');
        $this->assertStringContainsString('流水 #5', $card);
        $this->assertStringNotContainsString('流水 #2', $card);
        $this->assertStringNotContainsString('破损', $card);
        $this->assertStringContainsString('原因待核对', $card);
        $this->artisan('store:report-preview wc 2026-12-16')->expectsOutputToContain('流水 #2')->assertSuccessful();
    }

    public function test_partial_then_paid_restores_refund_alerts_without_hiding_other_partial_orders(): void
    {
        $order = ['id' => 70, 'currency' => 'USD', 'total_price' => '20.00'];
        $this->event('orders/create', $order + ['financial_status' => 'partially_paid'], 'part', 'us');
        $this->event('orders/paid', $order, 'paid', 'us');
        $this->event('refunds/create', ['id' => 44, 'order_id' => 70, 'transactions' => [
            ['id' => 33, 'kind' => 'refund', 'status' => 'success', 'amount' => '5.00', 'currency' => 'USD'],
        ]], 'refund', 'us');
        $this->artisan('store:report-preview us 2026-12-15')->expectsOutputToContain('金额待核对 0 笔')
            ->expectsOutputToContain('退款率异常 USD 25.0%')->assertSuccessful();
        $this->event('orders/create', ['id' => 71, 'currency' => 'USD', 'total_price' => '3.00', 'financial_status' => 'partially_paid'], 'pending', 'us');
        $this->artisan('store:report-preview us 2026-12-15')->expectsOutputToContain('金额待核对 1 笔')
            ->doesntExpectOutputToContain('退款率异常')->assertSuccessful();
    }

    public function test_payment_date_must_have_a_real_time_and_no_trailing_garbage(): void
    {
        foreach (['2026-12-15T88:00:00', '2026-12-15T01:00:00bad', '2026-12-15T01:00:00Z'] as $i => $date) {
            $this->event('order.created', ['id' => 20 + $i, 'currency' => 'USD', 'total' => '8.90', 'date_paid_gmt' => $date], "time$i");
        }
        $this->artisan('store:report-preview wc 2026-12-15')->expectsOutputToContain('付款 1 单')->expectsOutputToContain('实收 8.90')->assertSuccessful();
    }

    public function test_reversed_worker_order_keeps_first_valid_amount_and_source_order_lines(): void
    {
        Queue::fake();
        $this->event('orders/paid', ['id' => 7, 'currency' => 'USD', 'total_price' => '9.10', 'line_items' => [['product_id' => 3]]], 'first', 'us');
        $this->travel(1)->days();
        $this->event('orders/updated', ['id' => 7, 'currency' => 'USD', 'total_price' => '99.00', 'financial_status' => 'paid', 'line_items' => [['product_id' => 4]]], 'second', 'us');
        foreach (Queue::pushed(StoreWebhookJob::class)->reverse() as $job) {
            app()->call([$job, 'handle']);
        }
        $this->artisan('store:report-backfill')->assertSuccessful();
        $paid = DB::table('store_order_events')->where('kind', 'paid')->sole();
        $this->assertSame('2026-12-15', $paid->report_day);
        $this->assertSame('9.10', $paid->amount);
        $this->assertSame(['3'], json_decode($paid->evidence, true)['products']);
    }

    public function test_report_waits_for_prior_days_in_its_comparison_window(): void
    {
        Queue::fake();
        $this->event('order.created', ['id' => 20, 'currency' => 'USD', 'total' => '3.10'], 'lag');
        $this->travel(2)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertDatabaseMissing('store_notifications', ['store_name' => 'wc', 'kind' => 'daily']);
        $this->assertDatabaseHas('store_notifications', ['store_name' => 'us', 'kind' => 'daily']);
        app()->call([Queue::pushed(StoreWebhookJob::class)->first(), 'handle']);
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertStringContainsString('近7日 1 单', DB::table('store_notifications')->where(['store_name' => 'wc', 'kind' => 'daily', 'report_day' => '2026-12-16'])->value('content'));
    }

    public function test_incomplete_platform_pages_do_not_confirm_zero_orders(): void
    {
        config(['services.store.sites.0.consumer_key' => 'test', 'services.store.sites.0.consumer_secret' => 'secret',
            'services.store.sites.1.access_token' => 'token', 'services.store.alerts.zero_days' => 1]);
        Http::fake(['shop.test/*' => Http::response([], 200, ['X-WP-Total' => '2', 'X-WP-TotalPages' => '1']),
            'us.myshopify.com/*' => Http::response('{"orders":{}}', 200, ['Content-Type' => 'application/json'])]);
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertDatabaseCount('store_alert_cases', 0);
        foreach (DB::table('store_notifications')->where('kind', 'daily')->pluck('content') as $report) {
            $this->assertStringContainsString('平台核对未完成', $report);
        }
    }

    public function test_losing_daily_run_cannot_create_cases_from_a_different_api_snapshot(): void
    {
        $site = config('services.store.sites.0');
        config(['services.store.sites.0.consumer_key' => 'test', 'services.store.sites.0.consumer_secret' => 'secret']);
        Http::fake(['shop.test/*' => function () use ($site) {
            // A competing run commits while the first run is waiting for its platform query.
            app(AgentNotificationService::class)->daily($site, '2026-12-15');

            return Http::response([['id' => 987, 'currency' => 'USD', 'total' => '10.00']]);
        }]);
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertStringContainsString('平台未核对', DB::table('store_notifications')->where(['kind' => 'daily', 'store_name' => 'wc'])->sole()->content);
        $this->assertDatabaseCount('store_alert_cases', 0);
        $this->assertDatabaseMissing('store_notifications', ['kind' => 'business_alert']);
    }

    public function test_test_site_delivery_expires_even_in_a_running_worker(): void
    {
        config(['services.store.sites.0.environment' => 'test', 'services.store.sites.0.notification_until' => now()->addMinute()->timestamp]);
        $this->event('order.created', ['id' => 81, 'total' => '1.00', 'currency' => 'USD'], 'before');
        $this->assertStringContainsString('【验收测试】', $this->cards[0]['content']);
        Queue::fake();
        $this->event('order.created', ['id' => 82, 'total' => '1.00', 'currency' => 'USD'], 'queued');
        app()->call([Queue::pushed(StoreWebhookJob::class)->first(), 'handle']);
        $this->travel(1)->minutes();
        app()->call([Queue::pushed(SendStoreNotification::class)->first(), 'handle']);
        $this->assertCount(1, $this->cards);
        $this->assertDatabaseHas('store_notifications', ['kind' => 'order', 'status' => 'skipped']);
    }
}

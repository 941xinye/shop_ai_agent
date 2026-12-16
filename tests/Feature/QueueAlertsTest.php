<?php

namespace Tests\Feature;

use App\Services\QueueAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QueueAlertsTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'queue.default' => 'database',
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'fake-secret',
            'services.feishu.ops_chat_id' => 'oc_ops',
            'services.feishu.base_url' => 'https://feishu.test',
        ]);
        Http::preventStrayRequests();
    }

    private function fake(array $rejected = []): void
    {
        Http::fake([
            'feishu.test/open-apis/auth/*' => Http::response(['code' => 0, 'tenant_access_token' => 'fake-token']),
            'feishu.test/open-apis/im/*' => function (Request $request) use ($rejected) {
                $this->sent[] = $request->data();
                $i = count($this->sent);

                return Http::response($rejected[$i] ?? ['code' => 0, 'data' => ['message_id' => 'om_'.$i]]);
            },
        ]);
    }

    private function heartbeat(): void
    {
        event(new Looping('database', 'default,team'));
        event(new Looping('environment', 'environment-setup'));
        event(new Looping('site_clone', 'site-clone'));
    }

    public function test_external_alerts_detect_stopped_scheduler_and_recover_without_queue_jobs(): void
    {
        $this->fake();
        $this->heartbeat();
        $this->artisan('ops:queue-health')->assertFailed();
        Http::assertNothingSent();
        $this->artisan('ops:queue-health --notify')->assertFailed();
        $this->assertFalse(Cache::has('queues:scheduler'));
        $this->artisan('ops:queue-health --notify')->assertFailed();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->artisan('ops:queue-health --notify')->assertSuccessful();
        $this->assertCount(2, $this->sent);
        $this->assertSame('oc_ops', $this->sent[0]['receive_id']);
        $this->assertStringContainsString('scheduler_missing', $this->sent[0]['content']);
        $this->assertStringContainsString('队列已恢复', $this->sent[1]['content']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_retry_uuid_is_stable_until_receipt_and_recovery_is_retried_after_15_minutes(): void
    {
        $this->freezeTime();
        $this->fake([1 => ['code' => 1], 2 => ['code' => 0], 4 => ['code' => 0]]);
        $alerts = app(QueueAlerts::class);
        $issues = ['site-clone:backlog'];
        $alerts->report($issues, []);
        $this->travel(59)->seconds();
        $alerts->report($issues, []);
        $this->assertCount(1, $this->sent);
        $this->travel(1)->seconds();
        $alerts->report($issues, []);
        $this->travel(119)->seconds();
        $alerts->report($issues, []);
        $this->assertCount(2, $this->sent);
        $this->travel(1)->seconds();
        $alerts->report($issues, []);
        $this->assertCount(3, $this->sent);
        $this->assertCount(1, array_unique(array_column($this->sent, 'uuid')));
        $this->travel(16)->minutes();
        $alerts->report([], []);
        $this->travel(1)->minute();
        $alerts->report([], []);
        $alerts->report([], []);
        $this->assertCount(5, $this->sent);
        $this->assertSame($this->sent[3]['uuid'], $this->sent[4]['uuid']);
        $this->assertNotSame($this->sent[2]['uuid'], $this->sent[3]['uuid']);
        $this->assertStringContainsString('已解除', $this->sent[4]['content']);
    }

    public function test_recovery_supersedes_unconfirmed_alert_and_new_incident_has_new_uuid(): void
    {
        $this->fake([1 => ['code' => 0]]);
        $alerts = app(QueueAlerts::class);
        $alerts->report(['default:backlog'], []);
        $alerts->report([], []);
        $alerts->report(['default:backlog'], []);
        $alerts->report(['default:backlog'], []);
        $this->assertCount(3, $this->sent);
        $this->assertCount(3, array_unique(array_column($this->sent, 'uuid')));
        $this->assertStringContainsString('队列已恢复', $this->sent[1]['content']);
    }

    public function test_reminders_changes_lock_and_route_isolation(): void
    {
        $this->fake();
        $alerts = app(QueueAlerts::class);
        $lock = Cache::lock('queues:alerts:lock', 10);
        $lock->get();
        $alerts->report(['a'], []);
        $lock->release();
        Http::assertNothingSent();
        $alerts->report(['a'], []);
        $alerts->report(['b'], []);
        $this->travel(15)->minutes();
        $alerts->report(['b'], []);
        $this->assertCount(3, $this->sent);
        $this->assertNotSame($this->sent[1]['uuid'], $this->sent[2]['uuid']);
        config(['services.feishu.ops_chat_id' => 'oc_other']);
        $alerts->report([], []);
        config(['services.feishu.ops_chat_id' => '']);
        $alerts->report(['c'], []);
        $this->assertCount(3, $this->sent);
    }

    public function test_drill_is_explicit_and_does_not_clear_a_real_alert(): void
    {
        $this->fake();
        $this->artisan('ops:queue-alert-test')->assertSuccessful();
        $this->artisan('ops:queue-health --monitor --notify')->assertExitCode(2);
        Http::assertNothingSent();
        $alerts = app(QueueAlerts::class);
        $alerts->report(['scheduler_missing'], []);
        $this->artisan('ops:queue-alert-test --send')->assertSuccessful();
        $alerts->report([], []);
        $this->assertCount(4, $this->sent);
        foreach ([1, 2] as $i) {
            $this->assertStringContainsString('【演练】', $this->sent[$i]['content']);
        }
        $this->assertStringNotContainsString('演练', $this->sent[3]['content']);
    }

    public function test_monitor_delivers_with_all_workers_down_and_no_scheduler_error_on_transport_failure(): void
    {
        Http::fake(['feishu.test/*' => Http::failedConnection()]);
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertTrue(Cache::has('queues:alert'));
        $this->assertTrue(Cache::has('queues:feishu:'.hash('sha256', 'cli_test|oc_ops')));
    }

    public function test_unconfirmed_drill_stops_before_sending_recovery(): void
    {
        $this->fake([1 => ['code' => 0]]);
        $this->artisan('ops:queue-alert-test --send')->assertFailed();
        $this->assertCount(1, $this->sent);
    }

    public function test_database_outage_does_not_block_alert_lock_token_or_receipt(): void
    {
        $this->fake();
        $original = config('database.default');
        config(['cache.default' => 'database', 'database.default' => 'offline']);
        try {
            $this->artisan('ops:queue-health --notify')->assertFailed();
            $this->artisan('ops:queue-health --notify')->assertFailed();
            $this->assertCount(1, $this->sent);
            $this->assertStringContainsString('probe_failed', $this->sent[0]['content']);
            $this->artisan('ops:queue-health --delivery')->assertSuccessful();
        } finally {
            config(['database.default' => $original, 'cache.default' => 'array']);
        }
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('队列已恢复', $this->sent[1]['content']);
    }

    public function test_failed_recovery_is_visible_without_recursive_alerts_or_business_database(): void
    {
        $this->fake([2 => [], 3 => [], 4 => []]);
        $this->heartbeat();
        $this->artisan('ops:queue-health --notify')->assertFailed();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->artisan('ops:queue-health --delivery')->assertFailed();
        $this->artisan('ops:queue-health')->assertFailed();
        $this->travel(60)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --notify')->assertFailed();
        $this->travel(120)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->assertFailed();
        $status = app(QueueAlerts::class)->deliveryStatus();
        $this->assertSame('failing', $status['status']);
        $this->assertSame('recovery', $status['kind']);
        $this->assertSame(3, $status['attempts']);
        $this->assertCount(4, $this->sent);
        $this->travel(240)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->artisan('ops:queue-health --delivery')->assertSuccessful();
        $this->assertCount(5, $this->sent);
        $this->assertSame($this->sent[1]['uuid'], $this->sent[4]['uuid']);
    }

    public function test_live_drill_marks_both_cards_and_preserves_observed_fault(): void
    {
        $this->fake();
        config(['services.feishu.ops_drill' => true]);
        $this->heartbeat();
        $this->artisan('ops:queue-health --notify')->assertFailed();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->assertCount(2, $this->sent);
        foreach ($this->sent as $request) {
            $this->assertStringContainsString('【演练】', $request['content']);
            $this->assertStringContainsString('scheduler_missing', $request['content']);
        }
    }
}

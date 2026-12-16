<?php

namespace Tests\Feature;

use App\Jobs\ExecuteEnvironmentSetupJob;
use App\Jobs\StoreWebhookJob;
use App\Services\QueueWorkerProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueueHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'queue.health.limit' => 2, 'queue.health.wait' => 600]);
    }

    private function heartbeat(bool $environment = true): void
    {
        event(new Looping('database', 'default,team'));
        event(new Looping('site_clone', 'site-clone'));
        if ($environment) {
            event(new Looping('environment', 'environment-setup'));
        }
    }

    public function test_manual_checks_require_recent_scheduler_and_workers(): void
    {
        $this->heartbeat();
        $this->artisan('ops:queue-health')->expectsOutput('scheduler_missing')->assertFailed();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->artisan('ops:queue-health')->assertSuccessful();
        $this->travel(181)->seconds();
        $this->artisan('ops:queue-health')->expectsOutput('scheduler_missing')->expectsOutput('site-clone:worker_missing')->assertFailed();
    }

    public function test_ready_age_and_depth_exclude_delays_and_alert_once_until_recovery(): void
    {
        Log::spy();
        $this->heartbeat();
        $queue = Queue::connection('database');
        $queue->later(900, new ExecuteEnvironmentSetupJob('delayed'), '', 'default');
        $queue->pushRaw('{}');
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $queue->pushRaw('{}');
        $this->artisan('ops:queue-health --monitor')->expectsOutput('default:backlog')->assertSuccessful();
        $this->artisan('ops:queue-health')->expectsOutput('default:backlog')->assertFailed();
        DB::table('jobs')->where('available_at', '<=', now()->timestamp)->limit(1)->delete();
        $this->travel(600)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->expectsOutput('default:backlog')->assertSuccessful();
        Log::shouldHaveReceived('warning')->once();
        DB::table('jobs')->delete();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        Log::shouldHaveReceived('info')->once();
    }

    public function test_long_job_is_healthy_until_its_deadline_then_alerts_even_with_a_replacement_worker(): void
    {
        $queue = Queue::connection('environment');
        $queue->push(new ExecuteEnvironmentSetupJob('test'));
        $job = $queue->pop('environment-setup');
        event(new JobProcessing('environment', $job));
        $this->travel(7000)->seconds();
        $this->heartbeat(false);
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->travel(231)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->expectsOutput('environment-setup:reservation_timeout')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('queue_worker_leases', 0);
    }

    public function test_dead_process_is_detected_before_long_job_deadline_even_after_worker_restart(): void
    {
        $queue = Queue::connection('environment');
        $queue->push(new ExecuteEnvironmentSetupJob('interrupted'));
        event(new JobProcessing('environment', $queue->pop('environment-setup')));
        DB::table('queue_worker_leases')->update(['pid' => 0]);
        $this->travel(60)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->expectsOutput('environment-setup:reservation_timeout')->assertSuccessful();
        $this->assertDatabaseCount('queue_worker_leases', 0);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_reused_php_pid_cannot_extend_a_dead_worker_lease(): void
    {
        $queue = Queue::connection('environment');
        $queue->push(new ExecuteEnvironmentSetupJob('reused'));
        event(new JobProcessing('environment', $queue->pop('environment-setup')));
        $this->assertDatabaseHas('queue_worker_leases', ['pid' => getmypid()]);
        DB::table('queue_worker_leases')->update(['process_identity' => 'previous-boot:old-ticks']);
        $this->travel(15)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->expectsOutput('environment-setup:reservation_timeout')->assertSuccessful();
        $this->assertDatabaseCount('queue_worker_leases', 0);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_worker_timeout_is_inherited_and_attempt_cleanup_does_not_touch_next_attempt(): void
    {
        $queue = Queue::connection('database');
        $queue->push(new StoreWebhookJob(1));
        $job = $queue->pop('default');
        event(new Looping('database', 'default', new WorkerOptions(timeout: 180)));
        event(new JobProcessing('database', $job));
        $this->assertDatabaseHas('queue_worker_leases', ['deadline' => $job->getJobRecord()->reserved_at + 210]);
        $this->travel(150)->seconds();
        $this->heartbeat();
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->artisan('ops:queue-health')->assertSuccessful();
        $this->travel(151)->seconds();
        $second = $queue->pop('default');
        event(new JobProcessing('database', $second));
        event(new JobAttempted('database', $job, new \RuntimeException));
        $this->assertDatabaseCount('queue_worker_leases', 1);
        $this->assertDatabaseHas('queue_worker_leases', ['attempt' => 2]);
        event(new JobTimedOut('database', $second));
        $this->assertDatabaseCount('queue_worker_leases', 0);
    }

    public function test_finished_job_has_no_busy_cache_or_lease(): void
    {
        $queue = Queue::connection('database');
        $queue->push(new ExecuteEnvironmentSetupJob('missing'), '', 'default');
        $this->artisan('queue:work database --queue=default --once --sleep=0')->assertSuccessful();
        $this->assertDatabaseCount('queue_worker_leases', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFalse(Cache::has('queues:busy:database:1'));
    }

    public function test_remote_pulse_does_not_mask_scheduler_or_other_hosts(): void
    {
        $queue = Queue::connection('environment');
        $queue->push(new ExecuteEnvironmentSetupJob('remote'));
        event(new JobProcessing('environment', $queue->pop('environment-setup')));
        $this->travel(90)->seconds();
        $this->artisan('ops:queue-health --pulse')->assertSuccessful();
        $this->assertFalse(Cache::has('queues:scheduler'));
        DB::table('queue_worker_leases')->update(['host' => 'remote.example']);
        $this->travel(80)->seconds();
        $this->heartbeat(false);
        $this->artisan('ops:queue-health --monitor')->assertSuccessful();
        $this->artisan('ops:queue-health')->assertSuccessful();
        $this->travel(41)->seconds();
        $this->artisan('ops:queue-health')->expectsOutput('environment-setup:reservation_timeout')->assertFailed();
    }

    public function test_monitor_returns_failure_when_probe_itself_fails(): void
    {
        $this->mock(QueueWorkerProbe::class)->shouldReceive('inspect')->once()->andThrow(new \RuntimeException);
        $this->artisan('ops:queue-health --monitor')->expectsOutput('probe_failed:RuntimeException')->assertFailed();
    }

    public function test_unsafe_visibility_timeout_and_queue_collision_fail_health(): void
    {
        config(['queue.connections.database.retry_after' => 180, 'team.queue' => 'site-clone']);
        $this->artisan('ops:queue-health')->expectsOutput('queue_name_collision')->expectsOutput('default:unsafe_retry_after')->assertFailed();
    }
}

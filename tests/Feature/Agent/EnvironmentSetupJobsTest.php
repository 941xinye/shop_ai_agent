<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentAdapter;
use App\Agent\EnvironmentSetup\EnvironmentAdapterRegistry;
use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Agent\EnvironmentSetup\EnvironmentSetupCardBuilder;
use App\Agent\EnvironmentSetup\EnvironmentSetupExecutor;
use App\Agent\Integrations\FeishuClient;
use App\Jobs\ExecuteEnvironmentSetupJob;
use App\Jobs\InspectEnvironmentSetupJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class EnvironmentSetupJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
            'services.feishu.base_url' => 'https://open.feishu.test',
        ]);
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_status']]);
        });
    }

    public function test_healthy_inspection_reuses_existing_test_environment_without_a_confirmation(): void
    {
        $adapter = $this->adapter('healthy');
        $run = $this->createRun('test', 'hyperv_bt', 'inspecting');

        (new InspectEnvironmentSetupJob($run->uuid))->handle(
            new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]),
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame('http://woo-bt.test/', $run->result['public_url']);
        $this->assertNull($run->confirmation_token_hash);
        $this->assertNotNull($run->finished_at);
    }

    public function test_healthy_inspection_does_not_start_site_building(): void
    {
        $adapter = $this->adapter('healthy');
        $run = $this->createRun('test', 'hyperv_bt', 'inspecting');

        (new InspectEnvironmentSetupJob($run->uuid))->handle(
            new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]),
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertNull($run->wizard_step);
        $this->assertSame(0, SiteBuildRun::query()->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '站点标识'));
    }

    public function test_missing_test_environment_creates_a_plan_that_still_requires_confirmation(): void
    {
        $adapter = $this->adapter('missing');
        $run = $this->createRun('test', 'hyperv_bt', 'inspecting');

        (new InspectEnvironmentSetupJob($run->uuid))->handle(
            new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]),
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('awaiting_confirmation', $run->status);
        $this->assertSame('hyperv_bt', $run->plan['platform']);
        $this->assertNotNull($run->confirmation_token_hash);
        $this->assertNotNull($run->confirmation_expires_at);
        $this->assertNotNull($run->plan_hash);
    }

    public function test_unhealthy_test_environment_only_requests_repair_and_never_builds_a_create_plan(): void
    {
        $adapter = $this->adapter('repair');
        $run = $this->createRun('test', 'hyperv_bt', 'inspecting');

        (new InspectEnvironmentSetupJob($run->uuid))->handle(
            new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]),
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame('请先修复现有环境，未创建新虚拟机', $run->last_error);
        $this->assertNull($run->plan_hash);
    }

    public function test_inspection_cannot_overwrite_a_cancellation_that_happens_while_adapter_runs(): void
    {
        $run = $this->createRun('test', 'hyperv_bt', 'inspecting');
        $adapter = new class($run) implements EnvironmentAdapter
        {
            public function __construct(private readonly EnvironmentSetupRun $run) {}

            public function inspect(EnvironmentSetupRun $run): array
            {
                $this->run->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();

                return ['state' => 'healthy', 'details' => ['message' => 'late health result']];
            }

            public function plan(EnvironmentSetupRun $run): array
            {
                return ['environment' => 'test', 'platform' => 'hyperv_bt', 'steps' => []];
            }

            public function execute(EnvironmentSetupRun $run, ?array $credentials): array
            {
                return ['message' => 'should not run'];
            }
        };

        (new InspectEnvironmentSetupJob($run->uuid))->handle(
            new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]),
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertNull($run->fresh()->result);
    }

    public function test_execute_job_uses_long_queue_consumes_credentials_and_clears_them_on_failure(): void
    {
        $adapter = new class implements EnvironmentAdapter
        {
            public ?array $credentials = null;

            public function inspect(EnvironmentSetupRun $run): array
            {
                return ['state' => 'missing', 'details' => []];
            }

            public function plan(EnvironmentSetupRun $run): array
            {
                return ['environment' => 'production', 'platform' => 'windows', 'steps' => []];
            }

            public function execute(EnvironmentSetupRun $run, ?array $credentials): array
            {
                $this->credentials = $credentials;

                throw new RuntimeException('deployment failed with very-secret-password and x1');
            }
        };
        $run = $this->createRun('production', 'windows', 'collecting');
        $vault = app(EnvironmentCredentialVault::class);
        $form = $vault->issueForm($run);
        $vault->acceptForm($run, $form, ['password' => 'very-secret-password', 'pin' => 'x1']);
        $run->storePlan($adapter->plan($run));
        $run->forceFill(['status' => 'queued'])->save();
        $registry = new EnvironmentAdapterRegistry(['windows' => $adapter]);
        $job = new ExecuteEnvironmentSetupJob($run->uuid);

        $job->handle(
            new EnvironmentSetupExecutor($registry),
            $vault,
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('environment', $job->connection);
        $this->assertSame('environment-setup', $job->queue);
        $this->assertSame(7200, $job->timeout);
        $this->assertSame(['password' => 'very-secret-password', 'pin' => 'x1'], $adapter->credentials);
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->credential_payload);
        $this->assertStringNotContainsString('very-secret-password', (string) $run->last_error);
        $this->assertStringNotContainsString('x1', (string) $run->last_error);
        $this->assertNotNull($run->finished_at);
    }

    public function test_execute_job_persists_success_result(): void
    {
        $adapter = new class implements EnvironmentAdapter
        {
            public function inspect(EnvironmentSetupRun $run): array
            {
                return ['state' => 'healthy', 'details' => []];
            }

            public function plan(EnvironmentSetupRun $run): array
            {
                return ['environment' => 'test', 'platform' => 'hyperv_bt', 'steps' => []];
            }

            public function execute(EnvironmentSetupRun $run, ?array $credentials): array
            {
                return ['message' => '测试环境已创建', 'public_url' => 'http://new-test.local/'];
            }
        };
        $run = $this->createRun('test', 'hyperv_bt', 'collecting');
        $run->storePlan($adapter->plan($run));
        $run->forceFill(['status' => 'queued'])->save();

        (new ExecuteEnvironmentSetupJob($run->uuid))->handle(
            new EnvironmentSetupExecutor(new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter])),
            app(EnvironmentCredentialVault::class),
            app(FeishuClient::class),
            app(EnvironmentSetupCardBuilder::class),
        );

        $this->assertSame('succeeded', $run->fresh()->status);
        $this->assertSame('http://new-test.local/', $run->fresh()->result['public_url']);
    }

    public function test_expired_reservation_fails_interrupted_deployment_without_replaying_it(): void
    {
        $run = $this->createRun('production', 'windows', 'running');
        $queue = app('queue')->connection('environment');
        $queue->push(new ExecuteEnvironmentSetupJob($run->uuid));
        $job = $queue->pop('environment-setup');
        $this->assertTrue($job->shouldFailOnTimeout());
        $this->assertSame(1, $job->maxTries());
        $this->travel(config('queue.connections.environment.retry_after') - 1)->seconds();
        $this->assertNull($queue->pop('environment-setup'));
        $this->travel(2)->seconds();
        $this->artisan('queue:work environment --queue=environment-setup --once --sleep=0')->assertSuccessful();
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_late_inspection_failure_preserves_the_next_stage(): void
    {
        $run = $this->createRun('test', 'hyperv_bt', 'awaiting_confirmation');
        (new InspectEnvironmentSetupJob($run->uuid))->failed(new RuntimeException('late timeout'));
        $this->assertSame('awaiting_confirmation', $run->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_queue_failure_callback_also_erases_unconsumed_credentials(): void
    {
        $run = $this->createRun('production', 'windows', 'running');
        $vault = app(EnvironmentCredentialVault::class);
        $form = $vault->issueForm($run);
        $vault->acceptForm($run, $form, ['password' => 'not-yet-consumed']);

        (new ExecuteEnvironmentSetupJob($run->uuid))->failed(new RuntimeException('worker stopped'));

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertNull($run->fresh()->credential_payload);
        $this->assertNull($run->fresh()->credential_form_token_hash);
        $this->assertStringNotContainsString('not-yet-consumed', (string) $run->fresh()->last_error);
        Http::assertSent(function (Request $request): bool {
            if (($request['msg_type'] ?? null) !== 'interactive') {
                return false;
            }
            $card = json_decode((string) $request['content'], true);

            return ($card['header']['title']['content'] ?? '') === '环境搭建需要处理';
        });
    }

    public function test_inspection_failure_callback_marks_failed_and_notifies_retry_card(): void
    {
        $run = $this->createRun('test', 'hyperv_bt', 'inspecting');

        (new InspectEnvironmentSetupJob($run->uuid))->failed(new RuntimeException('worker stopped'));

        $this->assertSame('failed', $run->fresh()->status);
        Http::assertSent(function (Request $request): bool {
            if (($request['msg_type'] ?? null) !== 'interactive') {
                return false;
            }
            $card = json_decode((string) $request['content'], true);

            return ($card['header']['title']['content'] ?? '') === '环境搭建需要处理'
                && str_contains((string) $request['content'], 'environment_retry');
        });
    }

    public function test_failure_callback_does_not_override_cancellation(): void
    {
        $run = $this->createRun('test', 'hyperv_bt', 'cancelled');

        (new ExecuteEnvironmentSetupJob($run->uuid))->failed(new RuntimeException('late failure'));
        (new InspectEnvironmentSetupJob($run->uuid))->failed(new RuntimeException('late failure'));

        $this->assertSame('cancelled', $run->fresh()->status);
    }

    private function adapter(string $state): EnvironmentAdapter
    {
        return new class($state) implements EnvironmentAdapter
        {
            public function __construct(private readonly string $state) {}

            public function inspect(EnvironmentSetupRun $run): array
            {
                $details = match ($this->state) {
                    'healthy' => ['message' => '复用成功', 'public_url' => 'http://woo-bt.test/'],
                    'repair' => ['message' => '请先修复现有环境，未创建新虚拟机'],
                    default => ['message' => '未发现现有环境'],
                };

                return ['state' => $this->state, 'details' => $details];
            }

            public function plan(EnvironmentSetupRun $run): array
            {
                return [
                    'environment' => 'test',
                    'platform' => 'hyperv_bt',
                    'parameters' => [],
                    'steps' => [['id' => 'create', 'name' => '创建测试环境', 'transport' => 'local_powershell', 'script' => 'fixed']],
                ];
            }

            public function execute(EnvironmentSetupRun $run, ?array $credentials): array
            {
                return ['message' => 'done'];
            }
        };
    }

    private function createRun(string $environment, string $platform, string $status): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => '8a8e9694-501d-4c56-9513-'.substr(hash('sha256', $environment.$platform.$status), 0, 12),
            'session_id' => 'session',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => $environment,
            'platform' => $platform,
            'status' => $status,
            'parameters' => [
                'domain' => 'shop.example.com',
                'host' => 'server.example.com',
                'port' => 5986,
                'username' => 'Deployer',
            ],
        ]);
    }
}

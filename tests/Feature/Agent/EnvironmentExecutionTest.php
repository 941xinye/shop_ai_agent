<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentAdapter;
use App\Agent\EnvironmentSetup\EnvironmentAdapterRegistry;
use App\Agent\EnvironmentSetup\EnvironmentSetupExecutor;
use App\Agent\EnvironmentSetup\PlannedEnvironmentExecutor;
use App\Agent\EnvironmentSetup\ProcessRunner;
use App\Agent\EnvironmentSetup\ScriptExecutor;
use App\Models\EnvironmentSetupRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class EnvironmentExecutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_executor_refuses_a_plan_whose_content_no_longer_matches_its_confirmation_hash(): void
    {
        $adapter = new class implements EnvironmentAdapter
        {
            public bool $executed = false;

            public function inspect(EnvironmentSetupRun $run): array
            {
                return ['state' => 'missing', 'details' => []];
            }

            public function plan(EnvironmentSetupRun $run): array
            {
                return ['environment' => 'test', 'platform' => 'hyperv_bt', 'steps' => []];
            }

            public function execute(EnvironmentSetupRun $run, ?array $credentials): array
            {
                $this->executed = true;

                return ['message' => 'done'];
            }
        };
        $run = $this->createRun();
        $run->storePlan($adapter->plan($run));
        $run->forceFill(['plan_json' => '{"steps":[],"environment":"test","platform":"hyperv_bt"}'])->save();
        $executor = new EnvironmentSetupExecutor(new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]));

        try {
            $executor->execute($run->fresh(), null);
            $this->fail('篡改后的计划不应执行');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('计划哈希校验失败', $e->getMessage());
        }
        $this->assertFalse($adapter->executed);
    }

    public function test_executor_runs_the_exact_persisted_plan_through_the_selected_adapter(): void
    {
        $adapter = new class implements EnvironmentAdapter
        {
            public ?array $receivedCredentials = null;

            public ?string $receivedHash = null;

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
                $this->receivedCredentials = $credentials;
                $this->receivedHash = $run->plan_hash;

                return ['message' => 'reused'];
            }
        };
        $run = $this->createRun();
        $run->storePlan($adapter->plan($run));
        $executor = new EnvironmentSetupExecutor(new EnvironmentAdapterRegistry(['hyperv_bt' => $adapter]));

        $result = $executor->execute($run->fresh(), ['private_key' => 'temporary']);

        $this->assertSame(['message' => 'reused'], $result);
        $this->assertSame(['private_key' => 'temporary'], $adapter->receivedCredentials);
        $this->assertSame($run->fresh()->plan_hash, $adapter->receivedHash);
    }

    public function test_failed_remote_step_redacts_secrets_and_does_not_run_following_steps(): void
    {
        $runner = new class implements ProcessRunner
        {
            public int $calls = 0;

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->calls++;

                return ['successful' => false, 'output' => '', 'error' => 'failed with x1'];
            }
        };
        $executor = new PlannedEnvironmentExecutor(new ScriptExecutor($runner));
        $run = $this->createRun();
        $run->forceFill([
            'platform' => 'windows',
            'environment' => 'production',
            'parameters' => [
                'domain' => 'shop.example.com',
                'host' => 'server.example.com',
                'port' => 5986,
                'username' => 'Deployer',
            ],
        ]);
        $run->storePlan([
            'environment' => 'production',
            'platform' => 'windows',
            'parameters' => $run->parameters,
            'steps' => [
                ['id' => 'first', 'name' => '第一步', 'transport' => 'winrm', 'script' => 'Write-Output first'],
                ['id' => 'second', 'name' => '第二步', 'transport' => 'winrm', 'script' => 'Write-Output second'],
            ],
        ]);

        try {
            $executor->execute($run, ['password' => 'x1']);
            $this->fail('失败步骤必须停止执行');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('x1', $e->getMessage());
            $this->assertStringContainsString('[REDACTED]', $e->getMessage());
        }
        $this->assertSame(1, $runner->calls);
    }

    private function createRun(): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => 'f30f7037-ddfe-4de6-8041-33c775f7b73f',
            'session_id' => 'session',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'test',
            'platform' => 'hyperv_bt',
            'status' => 'queued',
            'parameters' => [],
        ]);
    }
}

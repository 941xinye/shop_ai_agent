<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentPlanFactory;
use App\Agent\EnvironmentSetup\HyperVBtAdapter;
use App\Agent\EnvironmentSetup\PlannedEnvironmentExecutor;
use App\Agent\EnvironmentSetup\ProcessRunner;
use App\Agent\EnvironmentSetup\ScriptExecutor;
use App\Models\EnvironmentSetupRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HyperVBtAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_configured_vm_is_reused_only_when_all_health_checks_pass(): void
    {
        [$key, $knownHosts] = $this->connectionFiles();
        config(['environment_setup.test' => $this->connectionConfig($key, $knownHosts)]);
        $runner = new class implements ProcessRunner
        {
            public array $command = [];

            public string $input = '';

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->command = $command;
                $this->input = $input;

                return ['successful' => true, 'output' => 'healthy', 'error' => ''];
            }
        };
        $adapter = $this->adapter($runner);

        $inspection = $adapter->inspect($this->createRun());

        $this->assertSame('healthy', $inspection['state']);
        $this->assertSame('http://woo-bt.test/', $inspection['details']['public_url']);
        $this->assertContains('StrictHostKeyChecking=yes', $runner->command);
        $this->assertContains('UserKnownHostsFile='.$knownHosts, $runner->command);
        $this->assertContains($key, $runner->command);
        $this->assertStringContainsString('systemctl is-active --quiet nginx', $runner->input);
        $this->assertStringContainsString('test -d /www/server/panel', $runner->input);
    }

    public function test_unhealthy_existing_vm_requests_repair_instead_of_recreation(): void
    {
        [$key, $knownHosts] = $this->connectionFiles();
        config(['environment_setup.test' => $this->connectionConfig($key, $knownHosts)]);
        $runner = new class implements ProcessRunner
        {
            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                return ['successful' => false, 'output' => '', 'error' => 'nginx inactive'];
            }
        };

        $inspection = $this->adapter($runner)->inspect($this->createRun());

        $this->assertSame('repair', $inspection['state']);
        $this->assertSame('nginx inactive', $inspection['details']['message']);
    }

    public function test_missing_vm_plan_uses_fixed_non_destructive_hyperv_template(): void
    {
        [$key, $knownHosts] = $this->connectionFiles();
        config(['environment_setup.test' => $this->connectionConfig($key, $knownHosts)]);
        config(['environment_setup.test.host' => '']);
        config(['environment_setup.test.vm' => $this->vmConfig()]);
        $runner = new class implements ProcessRunner
        {
            public array $commands = [];

            public array $inputs = [];

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->commands[] = $command;
                $this->inputs[] = $input;

                if (count($this->commands) === 1) {
                    return ['successful' => true, 'output' => 'created SHOPAGENT_VM_ADDRESS=192.168.161.250', 'error' => ''];
                }

                return ['successful' => true, 'output' => 'healthy', 'error' => ''];
            }
        };
        $adapter = $this->adapter($runner);
        $run = $this->createRun();

        $this->assertSame('missing', $adapter->inspect($run)['state']);
        $plan = $adapter->plan($run);
        $run->storePlan($plan);

        $this->assertSame('local_powershell', $plan['steps'][0]['transport']);
        $this->assertStringContainsString('New-VM', $plan['steps'][0]['script']);
        $this->assertStringContainsString('Get-VM -Name $VmName', $plan['steps'][0]['script']);
        $this->assertStringContainsString('ShopAgent-NewTest', $plan['steps'][0]['script']);
        $this->assertStringContainsString('Get-VMNetworkAdapter -VMName $VmName', $plan['steps'][0]['script']);
        $this->assertStringContainsString('SHOPAGENT_VM_ADDRESS=', $plan['steps'][0]['script']);

        $result = $adapter->execute($run->fresh(), null);
        $this->assertStringContainsString('created', $result['steps'][0]['output']);
        $this->assertSame($plan['steps'][0]['script'], $runner->inputs[0]);
        $this->assertStringNotContainsString('New-VM', implode(' ', $runner->commands[0]));
    }

    public function test_new_vm_is_returned_only_after_its_own_services_pass_health_checks(): void
    {
        [$key, $knownHosts] = $this->connectionFiles();
        config(['environment_setup.test' => $this->connectionConfig($key, $knownHosts)]);
        config(['environment_setup.test.host' => '']);
        config(['environment_setup.test.vm' => $this->vmConfig()]);
        $runner = new class implements ProcessRunner
        {
            public array $calls = [];

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->calls[] = ['command' => $command, 'input' => $input];

                if (count($this->calls) === 1) {
                    return ['successful' => true, 'output' => "created\r\nSHOPAGENT_VM_ADDRESS=192.168.161.250\r\n", 'error' => ''];
                }

                return ['successful' => true, 'output' => 'healthy', 'error' => ''];
            }
        };
        $adapter = $this->adapter($runner);
        $run = $this->createRun();
        $run->storePlan($adapter->plan($run));

        $result = $adapter->execute($run->fresh(), null);

        $this->assertSame('新建 Hyper-V 宝塔环境已通过健康验收。', $result['message']);
        $this->assertSame('192.168.161.250', $result['host']);
        $this->assertCount(2, $runner->calls);
        $this->assertContains('deploy@192.168.161.250', $runner->calls[1]['command']);
        $this->assertContains('StrictHostKeyChecking=yes', $runner->calls[1]['command']);
        $this->assertStringContainsString('cloud-init status --wait', $runner->calls[1]['input']);
        $this->assertStringContainsString('systemctl is-active --quiet nginx', $runner->calls[1]['input']);
        $this->assertStringContainsString('systemctl is-active --quiet mysql', $runner->calls[1]['input']);
        $this->assertStringContainsString('test -d /www/server/panel', $runner->calls[1]['input']);
        $this->assertStringContainsString('PHP_VERSION', $runner->calls[1]['input']);
    }

    public function test_new_vm_health_timeout_fails_without_checking_the_old_host(): void
    {
        [$key, $knownHosts] = $this->connectionFiles();
        config(['environment_setup.test' => $this->connectionConfig($key, $knownHosts)]);
        config(['environment_setup.test.vm' => array_merge($this->vmConfig(), ['readiness_timeout' => 0])]);
        $runner = new class implements ProcessRunner
        {
            public array $calls = [];

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->calls[] = ['command' => $command, 'input' => $input];

                if (count($this->calls) === 1) {
                    return ['successful' => true, 'output' => 'SHOPAGENT_VM_ADDRESS=192.168.161.250', 'error' => ''];
                }

                return ['successful' => false, 'output' => '', 'error' => 'not ready'];
            }
        };
        $adapter = $this->adapter($runner);
        $run = $this->createRun();
        $run->storePlan($adapter->plan($run));

        try {
            $adapter->execute($run->fresh(), null);
            $this->fail('新 VM 未通过健康验收时不得报告成功');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('未在时限内通过健康验收', $e->getMessage());
        }

        $this->assertCount(2, $runner->calls);
        $this->assertContains('deploy@192.168.161.250', $runner->calls[1]['command']);
        $this->assertNotContains('deploy@192.168.161.242', $runner->calls[1]['command']);
    }

    private function adapter(ProcessRunner $runner): HyperVBtAdapter
    {
        $scripts = new ScriptExecutor($runner);

        return new HyperVBtAdapter($scripts, new EnvironmentPlanFactory, new PlannedEnvironmentExecutor($scripts));
    }

    private function createRun(): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => 'e8a562ee-c49d-43d0-b7f0-0b51d4a5764e',
            'session_id' => 'session',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'test',
            'platform' => 'hyperv_bt',
            'status' => 'inspecting',
            'parameters' => [],
        ]);
    }

    /**
     * @return array{string, string}
     */
    private function connectionFiles(): array
    {
        $key = tempnam(sys_get_temp_dir(), 'shopagent-test-key-');
        $knownHosts = tempnam(sys_get_temp_dir(), 'shopagent-test-hosts-');
        file_put_contents($key, 'test-key');
        file_put_contents($knownHosts, 'woo-bt.test ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFake');

        return [$key, $knownHosts];
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionConfig(string $key, string $knownHosts): array
    {
        return [
            'host' => '192.168.161.242',
            'port' => 22,
            'username' => 'deploy',
            'private_key_path' => $key,
            'known_hosts_path' => $knownHosts,
            'domain' => 'woo-bt.test',
            'public_url' => 'http://woo-bt.test/',
            'panel_url' => 'https://woo-bt.test:33375/d32f3f03',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vmConfig(): array
    {
        return [
            'name' => 'ShopAgent-NewTest',
            'base_vhdx' => 'E:\Virtual Machines\Images\ubuntu-base.vhdx',
            'seed_iso' => 'E:\Virtual Machines\Images\bt-seed.iso',
            'switch' => 'Default Switch',
            'memory' => 4294967296,
            'vcpu' => 2,
            'host_public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFake',
            'readiness_timeout' => 5,
            'readiness_interval' => 0,
        ];
    }
}

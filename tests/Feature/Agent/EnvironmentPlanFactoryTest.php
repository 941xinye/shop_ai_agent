<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentPlanFactory;
use App\Models\EnvironmentSetupRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class EnvironmentPlanFactoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixed_templates_cover_bt_cpanel_and_windows_without_extra_parameters(): void
    {
        $expected = ['bt' => 'ssh', 'cpanel' => 'ssh', 'windows' => 'winrm'];

        foreach ($expected as $platform => $transport) {
            $run = $this->createRun($platform);
            $parameters = $run->parameters;
            $parameters['script'] = 'Remove-Item C:\ -Recurse';
            $run->parameters = $parameters;

            $plan = app(EnvironmentPlanFactory::class)->make($run);

            $this->assertSame($transport, $plan['steps'][0]['transport']);
            $this->assertSame($platform, $plan['platform']);
            $this->assertSame([
                'domain' => 'shop.example.com',
                'host' => 'server.example.com',
                'port' => $platform === 'windows' ? 5986 : 22,
                'username' => 'deploy',
            ], $plan['parameters']);
            $this->assertStringNotContainsString('{{', $plan['steps'][0]['script']);
            $this->assertStringNotContainsString('Remove-Item C:', $plan['steps'][0]['script']);
        }
    }

    public function test_command_injection_in_domain_is_rejected_before_rendering(): void
    {
        $run = $this->createRun('bt');
        $parameters = $run->parameters;
        $parameters['domain'] = "shop.example.com'; rm -rf /; #";
        $run->parameters = $parameters;

        $this->expectException(InvalidArgumentException::class);
        app(EnvironmentPlanFactory::class)->make($run);
    }

    public function test_bt_template_detects_real_fpm_socket_and_verifies_php_over_http(): void
    {
        $script = app(EnvironmentPlanFactory::class)->make($this->createRun('bt'))['steps'][0]['script'];

        $this->assertStringContainsString('fastcgi_pass unix:$PHP_FPM_SOCK;', $script);
        $this->assertStringContainsString('shopagent-probe.php', $script);
        $this->assertStringContainsString('php-http-ok', $script);
    }

    public function test_windows_template_registers_fastcgi_handler_and_verifies_php_over_iis(): void
    {
        $script = app(EnvironmentPlanFactory::class)->make($this->createRun('windows'))['steps'][0]['script'];

        $this->assertStringContainsString('New-WebHandler', $script);
        $this->assertStringContainsString('FastCgiModule', $script);
        $this->assertStringContainsString('shopagent-probe.php', $script);
        $this->assertStringContainsString('php-http-ok', $script);
    }

    public function test_cpanel_template_rejects_account_name_collision_with_another_domain(): void
    {
        $script = app(EnvironmentPlanFactory::class)->make($this->createRun('cpanel'))['steps'][0]['script'];

        $this->assertStringContainsString('ACTUAL_DOMAIN', $script);
        $this->assertStringContainsString('账号名已被其他域名使用', $script);
    }

    private function createRun(string $platform): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => '9ee3f0b7-d79d-48d8-a50b-'.substr(hash('sha256', $platform), 0, 12),
            'session_id' => 'session',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'production',
            'platform' => $platform,
            'status' => 'collecting',
            'parameters' => [
                'domain' => 'shop.example.com',
                'host' => 'server.example.com',
                'port' => $platform === 'windows' ? 5986 : 22,
                'username' => 'deploy',
            ],
        ]);
    }
}

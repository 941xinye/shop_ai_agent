<?php

namespace Tests\Unit\Agent;

use App\Agent\EnvironmentSetup\BtSiteProvisioner;
use App\Agent\EnvironmentSetup\ProcessRunner;
use App\Agent\EnvironmentSetup\ScriptExecutor;
use RuntimeException;
use Tests\TestCase;

class BtSiteProvisionerTest extends TestCase
{
    /** 记录远程脚本输入的测试替身 */
    private object $runner;

    /** @var array<int, string> 临时生成的 SSH 凭证文件 */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $key = tempnam(sys_get_temp_dir(), 'shopagent-key-');
        $hosts = tempnam(sys_get_temp_dir(), 'shopagent-hosts-');
        $this->tempFiles = [$key, $hosts];

        config([
            'environment_setup.test.host' => '192.168.161.242',
            'environment_setup.test.private_key_path' => $key,
            'environment_setup.test.known_hosts_path' => $hosts,
            'environment_setup.test.domain' => 'woo-bt.test',
            'environment_setup.test.site_template_path' => '/www/wwwroot/woo-bt.test',
            'environment_setup.test.site_template_domain' => '',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * @param  array{successful: bool, output: string, error: string}  $result
     */
    private function provisioner(array $result = ['successful' => true, 'output' => 'SHOPAGENT_SITE_CREATED=woo-bt-new.test', 'error' => '']): BtSiteProvisioner
    {
        $this->runner = new class($result) implements ProcessRunner
        {
            /** @var array<int, string> */
            public array $inputs = [];

            /** @param  array{successful: bool, output: string, error: string}  $result */
            public function __construct(private readonly array $result) {}

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->inputs[] = $input;

                return $this->result;
            }
        };

        return new BtSiteProvisioner(new ScriptExecutor($this->runner));
    }

    public function test_rejects_domain_values_that_could_escape_the_site_directory(): void
    {
        $provisioner = $this->provisioner();

        foreach (['.', '..', '.example.com', 'example.com.', '-example.com'] as $domain) {
            try {
                $provisioner->provision($domain, 'newshop');
                $this->fail('域名应被拒绝：'.$domain);
            } catch (RuntimeException $e) {
                $this->assertSame('站点域名格式不正确', $e->getMessage());
            }
        }

        $this->assertSame([], $this->runner->inputs);
    }

    public function test_rejects_site_names_that_could_be_injected_into_the_script(): void
    {
        $provisioner = $this->provisioner();

        foreach (['Admin', '1shop', 'shop admin', 'shop;rm -rf /', ''] as $siteName) {
            try {
                $provisioner->provision('woo-bt-new.test', $siteName);
                $this->fail('站点标识应被拒绝：'.$siteName);
            } catch (RuntimeException $e) {
                $this->assertSame('站点标识格式不正确', $e->getMessage());
            }
        }

        $this->assertSame([], $this->runner->inputs);
    }

    public function test_requires_the_test_environment_ssh_configuration(): void
    {
        config(['environment_setup.test.host' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('测试环境缺少 SSH 连接配置');

        $this->provisioner()->provision('woo-bt-new.test', 'newshop');
    }

    public function test_rejects_an_unsafe_template_path_before_running_the_script(): void
    {
        config(['environment_setup.test.site_template_path' => '/www/wwwroot/../etc']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('站点模板路径不合法');

        $this->provisioner()->provision('woo-bt-new.test', 'newshop');
    }

    public function test_renders_domain_and_template_into_the_create_script(): void
    {
        $result = $this->provisioner()->provision('woo-bt-new.test', 'newshop');

        $this->assertSame(['template_created' => false, 'template_domain' => ''], $result);
        $this->assertCount(1, $this->runner->inputs);
        $script = $this->runner->inputs[0];
        $this->assertStringContainsString('DOMAIN=woo-bt-new.test', $script);
        $this->assertStringContainsString('TEMPLATE_ROOT=/www/wwwroot/woo-bt.test', $script);
        $this->assertStringContainsString('TEMPLATE_DOMAIN=woo-bt.test', $script);
        $this->assertStringContainsString('TEMPLATE_EXPLICIT=0', $script);
        $this->assertStringContainsString('SITE_ADMIN_USER=newshop', $script);
        $this->assertStringNotContainsString('{{domain}}', $script);
        $this->assertStringNotContainsString('{{template_root}}', $script);
        $this->assertStringNotContainsString('{{template_domain}}', $script);
        $this->assertStringNotContainsString('{{site_name}}', $script);
    }

    public function test_uses_the_explicitly_selected_template_site(): void
    {
        $result = $this->provisioner()->provision('woo-bt-new.test', 'newshop', 'template.test');

        $script = $this->runner->inputs[0];
        $this->assertStringContainsString('TEMPLATE_ROOT=/www/wwwroot/template.test', $script);
        $this->assertStringContainsString('TEMPLATE_DOMAIN=template.test', $script);
        $this->assertStringContainsString('TEMPLATE_EXPLICIT=1', $script);
        $this->assertSame(['template_created' => false, 'template_domain' => ''], $result);
    }

    public function test_rejects_an_unsafe_explicit_template_domain(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('所选模板站域名格式不正确');

        $this->provisioner()->provision('woo-bt-new.test', 'newshop', '../etc');
    }

    public function test_reports_when_the_site_was_created_as_the_template(): void
    {
        $result = $this->provisioner([
            'successful' => true,
            'output' => "SHOPAGENT_SITE_TEMPLATE_SOURCE=fresh\nSHOPAGENT_SITE_TEMPLATE=woo-bt-new.test\nSHOPAGENT_SITE_CREATED=woo-bt-new.test\n",
            'error' => '',
        ])->provision('woo-bt-new.test', 'newshop');

        $this->assertTrue($result['template_created']);
        $this->assertSame('woo-bt-new.test', $result['template_domain']);
    }

    public function test_fails_when_the_remote_script_returns_failure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('服务器站点创建失败');

        $this->provisioner(['successful' => false, 'output' => '', 'error' => '模板站点不存在'])
            ->provision('woo-bt-new.test', 'newshop');
    }

    public function test_fails_when_the_remote_script_does_not_report_success(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('服务器站点创建失败');

        $this->provisioner(['successful' => true, 'output' => 'done', 'error' => ''])
            ->provision('woo-bt-new.test', 'newshop');
    }
}

<?php

namespace Tests\Unit\Agent;

use App\Agent\EnvironmentSetup\BtSiteServerRemover;
use App\Agent\EnvironmentSetup\ProcessRunner;
use App\Agent\EnvironmentSetup\ScriptExecutor;
use RuntimeException;
use Tests\TestCase;

class BtSiteServerRemoverTest extends TestCase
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
    private function remover(array $result = ['successful' => true, 'output' => 'SHOPAGENT_SITE_DELETED=woo-bt-new.test', 'error' => '']): BtSiteServerRemover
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

        return new BtSiteServerRemover(new ScriptExecutor($this->runner));
    }

    public function test_rejects_domain_values_that_could_escape_the_site_directory(): void
    {
        $remover = $this->remover();

        foreach (['.', '..', '.example.com', 'example.com.', '-example.com'] as $domain) {
            try {
                $remover->remove($domain);
                $this->fail('域名应被拒绝：'.$domain);
            } catch (RuntimeException $e) {
                $this->assertSame('站点域名格式不正确', $e->getMessage());
            }
        }

        $this->assertSame([], $this->runner->inputs);
    }

    public function test_requires_the_test_environment_ssh_configuration(): void
    {
        config(['environment_setup.test.host' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('测试环境缺少 SSH 连接配置');

        $this->remover()->remove('woo-bt-new.test');
    }

    public function test_renders_the_domain_into_the_delete_script(): void
    {
        $this->remover()->remove('woo-bt-new.test');

        $this->assertCount(1, $this->runner->inputs);
        $this->assertStringContainsString('DOMAIN=woo-bt-new.test', $this->runner->inputs[0]);
        $this->assertStringNotContainsString('{{domain}}', $this->runner->inputs[0]);
    }

    public function test_fails_when_the_remote_script_returns_failure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('服务器站点删除失败');

        $this->remover(['successful' => false, 'output' => '', 'error' => 'nginx -t failed'])
            ->remove('woo-bt-new.test');
    }

    public function test_fails_when_the_remote_script_does_not_report_success(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('服务器站点删除失败');

        $this->remover(['successful' => true, 'output' => 'done', 'error' => ''])
            ->remove('woo-bt-new.test');
    }
}

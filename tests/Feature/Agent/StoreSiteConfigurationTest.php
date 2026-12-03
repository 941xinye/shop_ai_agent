<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\DomainResolver;
use App\Agent\EnvironmentSetup\GeneratedStoreSites;
use App\Agent\EnvironmentSetup\HyperVBtAdapter;
use App\Agent\EnvironmentSetup\SiteBuildAgent;
use App\Agent\EnvironmentSetup\SiteBuildCardBuilder;
use App\Agent\EnvironmentSetup\SiteProvisioner;
use App\Agent\EnvironmentSetup\SiteTemplateSetter;
use App\Agent\EnvironmentSetup\TestStoreSiteSetup;
use App\Jobs\ProvisionSiteBuildJob;
use App\Jobs\VerifySiteBuildJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class StoreSiteConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'verify-token';

    private string $generatedPath;

    /** 记录域名解析请求并返回预设地址的测试替身 */
    private object $resolver;

    /** 记录服务器站点创建请求的测试替身 */
    private object $provisioner;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
            'services.feishu.verification_token' => self::TOKEN,
            'services.feishu.encrypt_key' => '',
            'services.feishu.base_url' => 'https://open.feishu.test',
            'services.feishu.event_mode' => 'webhook',
        ]);

        $this->generatedPath = tempnam(sys_get_temp_dir(), 'shopagent-sites-');
        unlink($this->generatedPath);
        config(['environment_setup.test.store_sites_path' => $this->generatedPath]);

        $this->bindDomainResolver();
        $this->bindProvisioner();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->generatedPath);

        parent::tearDown();
    }

    public function test_one_click_site_phrase_requires_a_default_environment(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站'))->assertOk();

        $this->assertSame(0, SiteBuildRun::query()->count());
        $this->assertSame(0, EnvironmentSetupRun::query()->count());
        Queue::assertNotPushed(VerifySiteBuildJob::class);
        $this->assertFileDoesNotExist($this->generatedPath);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '切换测试环境')
            && str_contains((string) ($request['content'] ?? ''), '切换正式环境'));
    }

    public function test_switched_environment_is_reused_until_the_next_switch(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('切换正式环境', 'evt-switch-production'))->assertOk();
        $this->assertSame(0, SiteBuildRun::query()->count());
        Queue::assertNotPushed(VerifySiteBuildJob::class);

        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站', 'evt-build-production'))->assertOk();
        $productionRun = SiteBuildRun::query()->sole();
        $this->assertSame('production', $productionRun->environment);
        $this->assertSame('verifying', $productionRun->status);

        // 不再次切换也必须能连续建站，防止默认环境被实现成一次性读取。
        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站', 'evt-build-production-again'))->assertOk();
        $this->assertSame(2, SiteBuildRun::query()->where('environment', 'production')->count());

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-switch-test'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站', 'evt-build-test'))->assertOk();

        $runs = SiteBuildRun::query()->orderBy('id')->get();
        $this->assertCount(3, $runs);
        $this->assertSame('test', $runs[2]->environment);
        $this->assertSame('verifying', $runs[2]->status);
        Queue::assertPushed(VerifySiteBuildJob::class, 3);
    }

    public function test_environment_switch_during_health_check_keeps_the_old_build_cancelled(): void
    {
        $run = $this->siteRun('verifying', ['environment' => 'test']);
        $this->app->instance(HyperVBtAdapter::class, new class($run) extends HyperVBtAdapter
        {
            public function __construct(private readonly SiteBuildRun $run) {}

            public function inspectCurrent(): array
            {
                app(SiteBuildAgent::class)->handleText(
                    $this->run->session_id,
                    '切换正式环境',
                    $this->run->chat_id,
                    'om_switch',
                    $this->run->user_id,
                );

                return ['state' => 'healthy', 'details' => [
                    'message' => '现有环境健康',
                    'host' => '192.168.161.250',
                    'public_url' => 'http://woo-bt-new.test/',
                    'panel_url' => 'https://woo-bt-new.test:33375/panel',
                ]];
            }
        });

        $this->verify($run);

        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertNull($run->fresh()->wizard_step);
        $this->assertFileDoesNotExist($this->generatedPath);
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '本次将创建新站点'));
    }

    public function test_unready_test_environment_blocks_site_build(): void
    {
        $this->fakeInspection(['state' => 'repair', 'details' => ['message' => 'nginx inactive']]);
        $run = $this->siteRun('verifying', ['environment' => 'test']);

        $this->verify($run);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('请先完成测试环境搭建', (string) $run->last_error);
        $this->assertFileDoesNotExist($this->generatedPath);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '请先完成测试环境搭建'));
    }

    public function test_ready_test_environment_collects_domain_name_and_label_then_creates_the_site(): void
    {
        Queue::fake();
        $this->fakeInspection(['state' => 'healthy', 'details' => [
            'message' => '现有环境健康',
            'host' => '192.168.161.250',
            'public_url' => 'http://woo-bt-new.test/',
            'panel_url' => 'https://woo-bt-new.test:33375/panel',
        ]]);
        $this->resolveDomain('newshop.test');
        $run = $this->siteRun('verifying', ['environment' => 'test']);

        $this->verify($run);

        $this->assertSame('collecting', $run->fresh()->status);
        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '域名'));

        $agent = app(SiteBuildAgent::class);
        $this->assertTrue($agent->handleText($run->session_id, 'http://newshop.test/', 'oc_chat', 'om_msg', 'ou_user'));
        $this->assertSame('site_name', $run->fresh()->wizard_step);
        $this->assertSame([], $this->provisioner->provisioned);

        $this->assertTrue($agent->handleText($run->session_id, 'woobtnew', 'oc_chat', 'om_msg', 'ou_user'));
        $this->assertSame('site_label', $run->fresh()->wizard_step);

        $this->assertTrue($agent->handleText($run->session_id, '新测试站', 'oc_chat', 'om_msg', 'ou_user'));

        // 展示名之后先选择模板站，未选择时回复「默认」按默认模板站处理
        $this->assertSame('collecting', $run->fresh()->status);
        $this->assertSame('site_template', $run->fresh()->wizard_step);
        $this->assertSame([], $this->provisioner->provisioned);

        $this->assertTrue($agent->handleText($run->session_id, '默认', 'oc_chat', 'om_msg', 'ou_user'));

        // 站点创建必须进入队列，不能在飞书回调线程执行
        $this->assertSame('provisioning', $run->fresh()->status);
        $this->assertSame([], $this->provisioner->provisioned);
        Queue::assertPushed(ProvisionSiteBuildJob::class, 1);

        $this->runPushedProvisionJob();

        $run->refresh();
        $this->assertNull($run->wizard_step);
        $this->assertSame('succeeded', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(['newshop.test'], $this->provisioner->provisioned);
        $this->assertSame(['woobtnew'], $this->provisioner->provisionedNames);
        $this->assertSame([null], $this->provisioner->provisionedTemplates);

        $sites = require $this->generatedPath;
        $this->assertCount(1, $sites);
        $this->assertSame('woobtnew', $sites[0]['name']);
        $this->assertSame('新测试站', $sites[0]['label']);
        $this->assertSame('http://newshop.test/', $sites[0]['url']);
        $this->assertSame('192.168.161.250', $sites[0]['ipaddr']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), 'newshop.test'));
    }

    public function test_site_created_without_template_is_reported_as_template_site(): void
    {
        $this->app->instance(SiteProvisioner::class, new class implements SiteProvisioner
        {
            public function provision(string $domain, string $siteName, ?string $templateDomain = null): array
            {
                return ['template_created' => true, 'template_domain' => $domain];
            }
        });

        $this->createSiteThroughDomain('newshop.test', 'newshop', '新站点');

        $run = SiteBuildRun::query()->sole();
        $this->assertSame('succeeded', $run->status);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '设为模板站'));
    }

    public function test_build_can_select_a_template_site(): void
    {
        app(GeneratedStoreSites::class)->put([
            'name' => 'template',
            'label' => '模板站',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
        ]);

        $this->createSiteThroughDomain('newshop.test', 'newshop', '新站点', 'template');

        $this->assertSame(['woo-bt-new.test'], $this->provisioner->provisionedTemplates);
        $this->assertSame('succeeded', SiteBuildRun::query()->sole()->status);
    }

    public function test_unknown_template_site_keeps_the_selection_step(): void
    {
        Queue::fake();
        $this->resolveDomain('newshop.test');
        $run = $this->collectingAtDomain();
        $agent = app(SiteBuildAgent::class);

        $agent->handleText($run->session_id, 'newshop.test', 'oc_chat', 'om_msg', 'ou_user');
        $agent->handleText($run->session_id, 'newshop', 'oc_chat', 'om_msg', 'ou_user');
        $agent->handleText($run->session_id, '新站点', 'oc_chat', 'om_msg', 'ou_user');
        $agent->handleText($run->session_id, 'missing-template', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('collecting', $run->fresh()->status);
        $this->assertSame('site_template', $run->fresh()->wizard_step);
        $this->assertSame([], $this->provisioner->provisioned);
        Queue::assertNotPushed(ProvisionSiteBuildJob::class);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '未找到站点标识'));
    }

    public function test_set_template_site_command_updates_the_default_template(): void
    {
        app(GeneratedStoreSites::class)->put([
            'name' => 'local',
            'label' => '模板站',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
        ]);

        $setter = $this->bindTemplateSetter();

        $this->assertTrue(app(SiteBuildAgent::class)->handleText('session', '设置模板站 local', 'oc_chat', 'om_msg', 'ou_user'));

        $this->assertSame(['woo-bt-new.test'], $setter->domains);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '默认模板站'));
    }

    public function test_set_template_site_command_rejects_unknown_identifier(): void
    {
        $setter = $this->bindTemplateSetter();

        $this->assertTrue(app(SiteBuildAgent::class)->handleText('session', '设置模板站 missing', 'oc_chat', 'om_msg', 'ou_user'));

        $this->assertSame([], $setter->domains);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '未找到站点标识'));
    }

    public function test_set_template_site_command_is_not_swallowed_by_active_wizard(): void
    {
        Queue::fake();
        $run = $this->siteRun('collecting', ['wizard_step' => 'site_domain', 'environment' => 'test']);
        app(GeneratedStoreSites::class)->put([
            'name' => 'local',
            'label' => '模板站',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
        ]);
        $setter = $this->bindTemplateSetter();

        $this->postJson('/webhook/feishu', $this->messagePayload('设置模板站 local', 'evt-set-template'))->assertOk();

        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        $this->assertSame(['woo-bt-new.test'], $setter->domains);
    }

    public function test_site_domain_must_resolve_to_the_test_environment_host(): void
    {
        $this->resolveDomain('remote.test', ['10.0.0.8']);
        $run = $this->collectingAtDomain();

        app(SiteBuildAgent::class)->handleText($run->session_id, 'remote.test', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        $this->assertSame([], $this->provisioner->provisioned);
        $this->assertFileDoesNotExist($this->generatedPath);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '未解析到测试环境'));
    }

    public function test_unresolvable_site_domain_is_rejected(): void
    {
        $run = $this->collectingAtDomain();

        app(SiteBuildAgent::class)->handleText($run->session_id, 'missing.test', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        $this->assertFileDoesNotExist($this->generatedPath);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '无法解析'));
    }

    public function test_invalid_site_domain_is_rejected_before_resolution(): void
    {
        $run = $this->collectingAtDomain();

        app(SiteBuildAgent::class)->handleText($run->session_id, 'not a domain', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        $this->assertSame([], $this->resolver->queries);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '域名格式'));
    }

    public function test_existing_site_with_the_same_domain_is_rejected(): void
    {
        config(['environment_setup.test.host' => '192.168.161.250']);
        config(['services.store.sites' => [[
            'name' => 'existing',
            'label' => '已有站点',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
            'consumer_key' => '',
            'consumer_secret' => '',
            'timeout' => 15,
            'webhook_secret' => '',
            'ipaddr' => '192.168.161.250',
            'bt_domain' => 'https://woo-bt-new.test:33375/panel',
        ]]]);
        $this->fakeInspection(['state' => 'healthy', 'details' => [
            'message' => '现有环境健康',
            'host' => '192.168.161.250',
            'public_url' => 'http://woo-bt-new.test/',
            'panel_url' => 'https://woo-bt-new.test:33375/panel',
        ]]);
        $run = $this->siteRun('verifying', ['environment' => 'test']);

        $this->verify($run);

        $this->assertSame('site_domain', $run->fresh()->wizard_step);

        app(SiteBuildAgent::class)->handleText($run->session_id, 'http://woo-bt-new.test/', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        $this->assertSame([], $this->provisioner->provisioned);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '已被站点'));
    }

    public function test_different_domain_can_be_created_when_an_existing_site_uses_another_domain(): void
    {
        config(['services.store.sites' => [[
            'name' => 'existing',
            'label' => '已有站点',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
            'consumer_key' => '',
            'consumer_secret' => '',
            'timeout' => 15,
            'webhook_secret' => '',
            'ipaddr' => '192.168.161.250',
            'bt_domain' => 'https://woo-bt-new.test:33375/panel',
        ]]]);
        $this->createSiteThroughDomain('newshop.test', 'newshop', '新站点');

        $this->assertSame(['newshop.test'], $this->provisioner->provisioned);
        $sites = require $this->generatedPath;
        $this->assertCount(1, $sites);
        $this->assertSame('http://newshop.test/', $sites[0]['url']);
    }

    public function test_existing_generated_site_with_the_same_domain_is_rejected(): void
    {
        app(GeneratedStoreSites::class)->put([
            'name' => 'generated',
            'label' => '已生成站点',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
            'consumer_key' => '',
            'consumer_secret' => '',
            'timeout' => 15,
            'webhook_secret' => '',
            'ipaddr' => '192.168.161.250',
            'bt_domain' => 'https://woo-bt-new.test:33375/panel',
        ]);
        $this->fakeInspection(['state' => 'healthy', 'details' => [
            'message' => '现有环境健康',
            'host' => '192.168.161.250',
            'public_url' => 'http://woo-bt-new.test/',
            'panel_url' => 'https://woo-bt-new.test:33375/panel',
        ]]);
        $run = $this->siteRun('verifying', ['environment' => 'test']);

        $this->verify($run);

        // 已有生成站点时仍进入域名步骤，不会提前成功或跳过创建校验。
        $this->assertSame('collecting', $run->fresh()->status);
        $this->assertSame('site_domain', $run->fresh()->wizard_step);

        app(SiteBuildAgent::class)->handleText($run->session_id, 'woo-bt-new.test', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_domain', $run->fresh()->wizard_step);
        $this->assertSame([], $this->provisioner->provisioned);
    }

    public function test_provisioning_failure_fails_the_run_without_writing_config(): void
    {
        Queue::fake();
        $this->app->instance(SiteProvisioner::class, new class implements SiteProvisioner
        {
            public function provision(string $domain, string $siteName, ?string $templateDomain = null): array
            {
                throw new RuntimeException('站点模板不存在');
            }
        });
        $run = $this->collectingAtDomain();
        $run->forceFill([
            'wizard_step' => 'site_label',
            'parameters' => ['site_domain' => 'newshop.test', 'site_name' => 'newshop'],
        ])->save();

        app(SiteBuildAgent::class)->handleText($run->session_id, '新测试站', 'oc_chat', 'om_msg', 'ou_user');
        app(SiteBuildAgent::class)->handleText($run->session_id, '默认', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('provisioning', $run->fresh()->status);
        Queue::assertPushed(ProvisionSiteBuildJob::class, 1);

        $this->runPushedProvisionJob();

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->wizard_step);
        $this->assertStringContainsString('站点模板不存在', (string) $run->last_error);
        $this->assertFileDoesNotExist($this->generatedPath);
        Http::assertSent(function (Request $request): bool {
            $text = json_decode((string) ($request['content'] ?? ''), true)['text'] ?? '';

            return str_contains($text, '站点模板不存在') && str_contains($text, '未写入站点配置');
        });
    }

    public function test_site_name_that_already_exists_is_rejected(): void
    {
        // 生成站点写入独立临时文件，避免依赖本地运行期数据
        app(GeneratedStoreSites::class)->put([
            'name' => 'local',
            'label' => '已有站点',
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => 'http://woo-bt-new.test/',
        ]);

        $run = $this->siteRun('collecting', ['wizard_step' => 'site_name', 'environment' => 'test']);
        $run->forceFill(['result' => ['public_url' => 'http://woo-bt-new.test/', 'host' => '192.168.161.250']])->save();

        app(SiteBuildAgent::class)->handleText($run->session_id, 'local', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_name', $run->fresh()->wizard_step);
        $this->assertSame(['local'], array_column(require $this->generatedPath, 'name'));
    }

    public function test_provision_job_failure_closes_a_run_that_is_still_provisioning(): void
    {
        $run = $this->siteRun('provisioning', ['environment' => 'test']);

        (new ProvisionSiteBuildJob($run->uuid))->failed(new RuntimeException('worker stopped'));

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->wizard_step);
        $this->assertStringContainsString('站点创建中断', (string) $run->last_error);
        $this->assertFileDoesNotExist($this->generatedPath);
    }

    public function test_queue_failure_can_close_a_run_that_already_entered_site_collection(): void
    {
        $run = $this->siteRun('collecting', ['wizard_step' => 'site_name', 'environment' => 'test']);

        (new VerifySiteBuildJob($run->uuid))->failed(new RuntimeException('worker stopped'));

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertNull($run->fresh()->wizard_step);
        $this->assertNotNull($run->fresh()->finished_at);
    }

    public function test_cancel_phrase_exits_site_build_and_releases_chat(): void
    {
        $run = $this->siteRun('collecting', ['wizard_step' => 'site_name', 'environment' => 'test']);

        $this->assertTrue(app(SiteBuildAgent::class)->handleText($run->session_id, '取消建站', 'oc_chat', 'om_msg', 'ou_user'));

        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertFileDoesNotExist($this->generatedPath);

        Queue::fake();
        $this->assertFalse(app(SiteBuildAgent::class)->handleText($run->session_id, '你好', 'oc_chat', 'om_msg', 'ou_user'));
    }

    public function test_production_site_build_requires_a_successful_environment_setup(): void
    {
        $run = $this->siteRun('verifying', ['environment' => 'production']);

        $this->verify($run);

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertStringContainsString('请先完成正式环境搭建', (string) $run->fresh()->last_error);
    }

    public function test_production_site_build_shows_manual_config_after_successful_setup(): void
    {
        EnvironmentSetupRun::create([
            'uuid' => (string) Str::uuid(),
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'production',
            'platform' => 'bt',
            'status' => 'succeeded',
            'parameters' => ['domain' => 'shop.example.com', 'host' => 'server.example.com'],
        ]);
        $run = $this->siteRun('verifying', ['environment' => 'production']);

        $this->verify($run);

        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame('https://shop.example.com/', $run->result['config']['url']);
        $this->assertSame('server.example.com', $run->result['config']['ipaddr']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '手动'));
    }

    public function test_starting_site_build_cancels_collecting_environment_wizard(): void
    {
        Queue::fake();
        $environment = EnvironmentSetupRun::create([
            'uuid' => 'c5e5f0e2-3b64-4b1e-9c4f-7f7e5c6d8a31',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'production',
            'platform' => 'bt',
            'status' => 'collecting',
            'wizard_step' => 'domain',
        ]);

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-select-build-environment'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站', 'evt-switch-to-build'))->assertOk();

        $this->assertSame('cancelled', $environment->fresh()->status);
        $this->assertSame('verifying', SiteBuildRun::query()->sole()->status);
    }

    private function createSiteThroughDomain(string $domain, string $name, string $label, string $template = '默认'): void
    {
        Queue::fake();
        $this->resolveDomain($domain);
        $run = $this->collectingAtDomain();
        $agent = app(SiteBuildAgent::class);

        $agent->handleText($run->session_id, $domain, 'oc_chat', 'om_msg', 'ou_user');
        $agent->handleText($run->session_id, $name, 'oc_chat', 'om_msg', 'ou_user');
        $agent->handleText($run->session_id, $label, 'oc_chat', 'om_msg', 'ou_user');
        $agent->handleText($run->session_id, $template, 'oc_chat', 'om_msg', 'ou_user');

        $this->runPushedProvisionJob();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function collectingAtDomain(array $result = [
        'host' => '192.168.161.250',
        'public_url' => 'http://woo-bt-new.test/',
    ]): SiteBuildRun
    {
        $run = $this->siteRun('collecting', ['wizard_step' => 'site_domain', 'environment' => 'test']);
        $run->forceFill(['result' => $result])->save();

        return $run;
    }

    private function bindDomainResolver(): void
    {
        $this->resolver = new class implements DomainResolver
        {
            /** @var array<string, array<int, string>> */
            public array $map = [];

            /** @var array<int, string> */
            public array $queries = [];

            public function resolve(string $host): array
            {
                $this->queries[] = $host;

                return $this->map[$host] ?? [];
            }
        };

        $this->app->instance(DomainResolver::class, $this->resolver);
    }

    /**
     * @param  array<int, string>  $addresses
     */
    private function resolveDomain(string $host, array $addresses = ['192.168.161.250']): void
    {
        $this->resolver->map[$host] = $addresses;
    }

    private function bindProvisioner(): void
    {
        $this->provisioner = new class implements SiteProvisioner
        {
            /** @var array<int, string> */
            public array $provisioned = [];

            /** @var array<int, string> */
            public array $provisionedNames = [];

            /** @var array<int, string|null> */
            public array $provisionedTemplates = [];

            public function provision(string $domain, string $siteName, ?string $templateDomain = null): array
            {
                $this->provisioned[] = $domain;
                $this->provisionedNames[] = $siteName;
                $this->provisionedTemplates[] = $templateDomain;

                return ['template_created' => false, 'template_domain' => ''];
            }
        };

        $this->app->instance(SiteProvisioner::class, $this->provisioner);
    }

    /**
     * 绑定记录模板站设置请求的测试替身。
     *
     * @return object{domains: array<int, string>}
     */
    private function bindTemplateSetter(): object
    {
        $setter = new class implements SiteTemplateSetter
        {
            /** @var array<int, string> */
            public array $domains = [];

            public function setDefault(string $domain): void
            {
                $this->domains[] = $domain;
            }
        };

        $this->app->instance(SiteTemplateSetter::class, $setter);

        return $setter;
    }

    /**
     * 取出队列中的站点创建任务并在当前进程执行，便于断言服务器创建与配置写入。
     */
    private function runPushedProvisionJob(): void
    {
        $job = null;

        Queue::assertPushed(ProvisionSiteBuildJob::class, function (ProvisionSiteBuildJob $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });

        $this->assertInstanceOf(ProvisionSiteBuildJob::class, $job);
        $job->handle(app(TestStoreSiteSetup::class));
    }

    private function verify(SiteBuildRun $run): void
    {
        (new VerifySiteBuildJob($run->uuid))->handle(
            app(SiteBuildCardBuilder::class),
            app(TestStoreSiteSetup::class),
        );
    }

    /**
     * @param  array<string, mixed>  $inspection
     */
    private function fakeInspection(array $inspection): void
    {
        $this->app->instance(HyperVBtAdapter::class, new class($inspection) extends HyperVBtAdapter
        {
            /** @param  array<string, mixed>  $inspection */
            public function __construct(private readonly array $inspection) {}

            public function inspectCurrent(): array
            {
                return $this->inspection;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function siteRun(string $status, array $attributes = []): SiteBuildRun
    {
        return SiteBuildRun::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'test',
            'status' => $status,
            'parameters' => [],
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function messagePayload(string $text, string $eventId = 'evt-1'): array
    {
        return [
            'schema' => '2.0',
            'header' => [
                'event_id' => $eventId,
                'event_type' => 'im.message.receive_v1',
                'token' => self::TOKEN,
            ],
            'event' => [
                'sender' => ['sender_id' => ['open_id' => 'ou_user']],
                'message' => [
                    'message_id' => 'om_msg',
                    'chat_id' => 'oc_chat',
                    'chat_type' => 'group',
                    'message_type' => 'text',
                    'content' => json_encode(['text' => $text], JSON_UNESCAPED_UNICODE),
                ],
            ],
        ];
    }
}

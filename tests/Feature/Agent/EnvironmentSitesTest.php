<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentSiteCatalog;
use App\Agent\EnvironmentSetup\GeneratedStoreSites;
use App\Agent\EnvironmentSetup\SiteProductInspector;
use App\Agent\EnvironmentSetup\SiteServerRemover;
use App\Agent\Integrations\FeishuClient;
use App\Jobs\DeleteEnvironmentSiteJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class EnvironmentSitesTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'verify-token';

    private string $generatedPath;

    /** 记录被要求删除的服务器域名的测试替身 */
    private object $remover;

    /** @var mixed 商品接口的返回体，null 表示返回 500 */
    private mixed $productResponse = [];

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
            'services.store.proxy' => null,
        ]);

        $this->generatedPath = tempnam(sys_get_temp_dir(), 'shopagent-sites-');
        unlink($this->generatedPath);
        config(['environment_setup.test.store_sites_path' => $this->generatedPath]);

        $this->bindRemover();
        $this->fakeHttp();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        @unlink($this->generatedPath);

        parent::tearDown();
    }

    public function test_environment_query_reports_the_current_default_environment(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('查询当前环境', 'evt-current-empty'))->assertOk();
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '尚未设置默认建站环境'));

        $this->postJson('/webhook/feishu', $this->messagePayload('切换正式环境', 'evt-switch-current'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('查询当前环境', 'evt-current-production'))->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '当前默认建站环境：正式环境'));
    }

    public function test_site_list_for_test_environment_contains_generated_and_test_host_sites(): void
    {
        config(['services.store.sites' => [[
            'name' => 'us',
            'label' => '美国站',
            'driver' => 'shopify',
            'domain' => 'us.example.com',
        ]]]);
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-list-test-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('环境站点列表', 'evt-list-test'))->assertOk();

        Http::assertSent(function (Request $request): bool {
            $content = (string) ($request['content'] ?? '');
            $text = json_decode($content, true)['text'] ?? $content;

            return str_contains($text, '测试环境站点列表')
                && str_contains($text, 'newshop')
                && str_contains($text, 'http://woo-bt-new.test/')
                && ! str_contains($text, 'us.example.com');
        });
    }

    public function test_site_list_for_production_excludes_generated_sites_and_mock_sites(): void
    {
        config(['services.store.sites' => [
            ['name' => 'default', 'label' => '本地测试站', 'driver' => 'mock'],
            ['name' => 'us', 'label' => '美国站', 'driver' => 'shopify', 'domain' => 'us.example.com'],
        ]]);
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换正式环境', 'evt-list-production-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('环境站点列表', 'evt-list-production'))->assertOk();

        Http::assertSent(function (Request $request): bool {
            $content = (string) ($request['content'] ?? '');

            return str_contains($content, '正式环境站点列表')
                && str_contains($content, 'us.example.com')
                && ! str_contains($content, '本地测试站')
                && ! str_contains($content, 'newshop');
        });
    }

    public function test_delete_requires_a_default_environment_first(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-delete-no-env'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '请先切换默认建站环境'));
    }

    public function test_delete_rejects_a_url_that_does_not_belong_to_the_current_environment(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-unknown-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://unknown.test/', 'evt-delete-unknown'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '未找到地址或标识为'));
    }

    public function test_delete_by_site_name_removes_the_site(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-name-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 newshop', 'evt-delete-name'))->assertOk();

        Http::assertSent(function (Request $request): bool {
            $text = json_decode((string) ($request['content'] ?? ''), true)['text'] ?? '';

            return str_contains($text, '确认删除站点 newshop');
        });

        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 newshop', 'evt-delete-name-confirm'))->assertOk();
        $this->runPushedDeleteJob();

        $this->assertSame(['woo-bt-new.test'], $this->remover->removed);
        $this->assertSame([], app(GeneratedStoreSites::class)->all());
    }

    public function test_delete_by_unknown_site_name_reports_not_found(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-ghost-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 ghost', 'evt-delete-ghost'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '未找到地址或标识为 ghost'));
    }

    public function test_delete_by_static_site_name_reports_a_manual_hint(): void
    {
        config(['services.store.sites' => [
            ['name' => 'local', 'label' => '本地站', 'driver' => 'woocommerce', 'url' => 'http://woo-bt.test/', 'ipaddr' => '192.168.161.242'],
        ]]);
        config(['environment_setup.test.host' => '192.168.161.242']);

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-static-name-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 local', 'evt-delete-static-name'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '需人工编辑配置文件删除'));
    }

    public function test_delete_refuses_a_site_that_still_has_products(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');
        $this->productResponse = [['id' => 7, 'name' => '示例商品']];

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-product-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-delete-product'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        $this->assertSame('newshop', (require $this->generatedPath)[0]['name']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '仍有产品数据'));
    }

    public function test_delete_refuses_when_product_data_cannot_be_verified(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');
        $this->productResponse = null;

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-unknown-product-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-delete-unknown-product'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        $this->assertFileExists($this->generatedPath);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '无法确认站点'));
    }

    public function test_delete_prompts_for_confirmation_then_removes_the_server_site_and_its_config(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-delete-confirm-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-delete-prompt'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        $this->assertFileExists($this->generatedPath);
        Http::assertSent(function (Request $request): bool {
            $content = (string) ($request['content'] ?? '');
            $text = json_decode($content, true)['text'] ?? $content;

            return str_contains($text, '确认删除站点 http://woo-bt-new.test/');
        });

        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 http://woo-bt-new.test/', 'evt-delete-confirm'))->assertOk();

        // 删除动作必须进入队列，不能阻塞飞书回调线程
        $this->assertSame([], $this->remover->removed);
        $this->assertFileExists($this->generatedPath);
        Queue::assertPushed(DeleteEnvironmentSiteJob::class, 1);

        $this->runPushedDeleteJob();

        $this->assertSame(['woo-bt-new.test'], $this->remover->removed);
        $this->assertSame([], app(GeneratedStoreSites::class)->all());
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '已删除站点'));
    }

    public function test_delete_rejects_a_static_only_test_site_with_a_manual_hint(): void
    {
        config(['services.store.sites' => [
            ['name' => 'local', 'label' => '本地站', 'driver' => 'woocommerce', 'url' => 'http://woo-bt.test/', 'ipaddr' => '192.168.161.242'],
        ]]);
        config(['environment_setup.test.host' => '192.168.161.242']);

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-static-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt.test/', 'evt-static-delete'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '需人工编辑配置文件删除'));
    }

    public function test_delete_is_not_supported_for_production_sites(): void
    {
        config(['services.store.sites' => [
            ['name' => 'us', 'label' => '美国站', 'driver' => 'shopify', 'domain' => 'us.example.com'],
        ]]);

        $this->postJson('/webhook/feishu', $this->messagePayload('切换正式环境', 'evt-delete-production-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 https://us.example.com/', 'evt-delete-production'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '需在服务器面板手动删除'));
    }

    public function test_same_address_configs_are_deleted_as_one_site(): void
    {
        $this->putGeneratedSite('alpha', '站点 A', 'http://woo-bt-new.test/');
        $this->putGeneratedSite('beta', '站点 B', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-duplicate-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-duplicate-delete'))->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '2 个站点配置'));

        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 http://woo-bt-new.test/', 'evt-duplicate-confirm'))->assertOk();
        $this->runPushedDeleteJob();

        $this->assertSame(['woo-bt-new.test'], $this->remover->removed);
        $this->assertSame([], app(GeneratedStoreSites::class)->all());
    }

    public function test_server_removal_failure_keeps_the_config_and_reports_the_error(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');
        $this->app->instance(SiteServerRemover::class, new class implements SiteServerRemover
        {
            public function remove(string $domain): void
            {
                throw new RuntimeException('Nginx 配置错误');
            }
        });

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-remove-fail-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-remove-fail-delete'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 http://woo-bt-new.test/', 'evt-remove-fail-confirm'))->assertOk();
        $this->runPushedDeleteJob();

        $this->assertSame('newshop', (require $this->generatedPath)[0]['name']);
        Http::assertSent(function (Request $request): bool {
            $text = json_decode((string) ($request['content'] ?? ''), true)['text'] ?? '';

            return str_contains($text, 'Nginx 配置错误') && str_contains($text, '站点配置未改动');
        });
    }

    public function test_repeated_confirmation_dispatches_only_one_deletion(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-twice-confirm-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('删除站点 http://woo-bt-new.test/', 'evt-twice-confirm-delete'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 http://woo-bt-new.test/', 'evt-twice-confirm-first'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 http://woo-bt-new.test/', 'evt-twice-confirm-second'))->assertOk();

        Queue::assertPushed(DeleteEnvironmentSiteJob::class, 1);
    }

    public function test_confirmation_without_a_pending_request_removes_nothing(): void
    {
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-stale-confirm-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('确认删除站点 http://woo-bt-new.test/', 'evt-stale-confirm'))->assertOk();

        $this->assertSame([], $this->remover->removed);
        $this->assertFileExists($this->generatedPath);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '已过期或不存在'));
    }

    public function test_catalog_lists_sites_for_the_given_environment(): void
    {
        config(['services.store.sites' => [
            ['name' => 'default', 'label' => '本地测试站', 'driver' => 'mock'],
            ['name' => 'local', 'label' => '本地站', 'driver' => 'woocommerce', 'url' => 'http://woo-bt.test/', 'ipaddr' => '192.168.161.242'],
            ['name' => 'us', 'label' => '美国站', 'driver' => 'shopify', 'domain' => 'us.example.com'],
        ]]);
        config(['environment_setup.test.host' => '192.168.161.242']);
        $this->putGeneratedSite('newshop', '新测试站', 'http://woo-bt-new.test/');

        $catalog = app(EnvironmentSiteCatalog::class);

        $this->assertSame(['newshop', 'local'], array_column($catalog->list('test'), 'name'));
        $this->assertSame(['us'], array_column($catalog->list('production'), 'name'));
        $this->assertSame(['local'], array_column($catalog->staticTestSites(), 'name'));
    }

    private function putGeneratedSite(string $name, string $label, string $url): void
    {
        app(GeneratedStoreSites::class)->put([
            'name' => $name,
            'label' => $label,
            'driver' => 'woocommerce',
            'currency' => 'USD',
            'url' => $url,
            'consumer_key' => '',
            'consumer_secret' => '',
            'timeout' => 15,
            'webhook_secret' => '',
            'ipaddr' => '192.168.161.250',
            'bt_domain' => 'https://woo-bt-new.test:33375/panel',
        ]);
    }

    /**
     * 取出队列中的删除任务并在当前进程执行，便于断言真实删除与回发结果。
     */
    private function runPushedDeleteJob(): void
    {
        $job = null;

        Queue::assertPushed(DeleteEnvironmentSiteJob::class, function (DeleteEnvironmentSiteJob $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });

        $this->assertInstanceOf(DeleteEnvironmentSiteJob::class, $job);

        $job->handle(
            app(FeishuClient::class),
            app(EnvironmentSiteCatalog::class),
            app(SiteProductInspector::class),
            app(SiteServerRemover::class),
        );
    }

    private function bindRemover(): void
    {
        $this->remover = new class implements SiteServerRemover
        {
            /** @var array<int, string> 记录已请求删除的服务器域名 */
            public array $removed = [];

            public function remove(string $domain): void
            {
                $this->removed[] = $domain;
            }
        };

        $this->app->instance(SiteServerRemover::class, $this->remover);
    }

    private function fakeHttp(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            if (str_contains($request->url(), '/wp-json/wc/store/v1/products')) {
                return $this->productResponse === null
                    ? Http::response(['message' => 'unavailable'], 500)
                    : Http::response($this->productResponse);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
        });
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

<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\HyperVBtAdapter;
use App\Agent\EnvironmentSetup\SiteBuildAgent;
use App\Agent\EnvironmentSetup\SiteBuildCardBuilder;
use App\Agent\EnvironmentSetup\TestStoreSiteSetup;
use App\Jobs\VerifySiteBuildJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreSiteConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'verify-token';

    private string $generatedPath;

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

    public function test_one_click_site_phrase_asks_for_environment_instead_of_building_immediately(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站'))->assertOk();

        $run = SiteBuildRun::query()->sole();
        $this->assertSame('collecting', $run->status);
        $this->assertSame('environment', $run->wizard_step);
        $this->assertSame('pending', $run->environment);
        $this->assertSame(0, EnvironmentSetupRun::query()->count());
        Queue::assertNotPushed(VerifySiteBuildJob::class);
        $this->assertFileDoesNotExist($this->generatedPath);

        Http::assertSent(function (Request $request): bool {
            if (($request['msg_type'] ?? null) !== 'interactive') {
                return false;
            }

            $card = json_decode((string) $request['content'], true);

            return ($card['header']['title']['content'] ?? '') === '一键建站';
        });
    }

    public function test_selecting_environment_dispatches_the_readiness_check(): void
    {
        Queue::fake();
        $run = $this->siteRun('collecting', ['wizard_step' => 'environment', 'environment' => 'pending']);

        $response = app(SiteBuildAgent::class)->handleAction([
            'action' => 'site_build_select',
            'run_id' => $run->uuid,
            'environment' => 'test',
        ], 'ou_user');

        $this->assertSame('success', $response['toast']['type']);
        $this->assertSame('test', $run->fresh()->environment);
        $this->assertSame('verifying', $run->fresh()->status);
        Queue::assertPushed(VerifySiteBuildJob::class, fn (VerifySiteBuildJob $job): bool => $job->runId === $run->uuid);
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

    public function test_ready_test_environment_asks_for_site_name_and_writes_config_after_label(): void
    {
        $this->fakeInspection(['state' => 'healthy', 'details' => [
            'message' => '现有环境健康',
            'host' => '192.168.161.250',
            'public_url' => 'http://woo-bt-new.test/',
            'panel_url' => 'https://woo-bt-new.test:33375/panel',
        ]]);
        $run = $this->siteRun('verifying', ['environment' => 'test']);

        $this->verify($run);

        $this->assertSame('collecting', $run->fresh()->status);
        $this->assertSame('site_name', $run->fresh()->wizard_step);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '站点标识'));

        $agent = app(SiteBuildAgent::class);
        $this->assertTrue($agent->handleText($run->session_id, 'woobtnew', 'oc_chat', 'om_msg', 'ou_user'));
        $this->assertSame('site_label', $run->fresh()->wizard_step);

        $this->assertTrue($agent->handleText($run->session_id, '新测试站', 'oc_chat', 'om_msg', 'ou_user'));

        $run->refresh();
        $this->assertNull($run->wizard_step);

        $sites = require $this->generatedPath;
        $this->assertCount(1, $sites);
        $this->assertSame('woobtnew', $sites[0]['name']);
        $this->assertSame('新测试站', $sites[0]['label']);
        $this->assertSame('http://woo-bt-new.test/', $sites[0]['url']);
        $this->assertSame('192.168.161.250', $sites[0]['ipaddr']);
    }

    public function test_site_name_that_already_exists_is_rejected(): void
    {
        $run = $this->siteRun('collecting', ['wizard_step' => 'site_name', 'environment' => 'test']);
        $run->forceFill(['result' => ['public_url' => 'http://woo-bt-new.test/', 'host' => '192.168.161.250']])->save();

        app(SiteBuildAgent::class)->handleText($run->session_id, 'local', 'oc_chat', 'om_msg', 'ou_user');

        $this->assertSame('site_name', $run->fresh()->wizard_step);
        $this->assertFileDoesNotExist($this->generatedPath);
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

        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站', 'evt-switch-to-build'))->assertOk();

        $this->assertSame('cancelled', $environment->fresh()->status);
        $this->assertSame('collecting', SiteBuildRun::query()->sole()->status);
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

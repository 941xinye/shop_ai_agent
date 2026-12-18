<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\ScriptExecutor;
use App\Agent\Integrations\FeishuBot;
use App\Agent\SiteClone\CloneDeployment;
use App\Agent\SiteClone\SiteCloneAgent;
use App\Agent\SiteClone\SiteCloneCardBuilder;
use App\Agent\SiteClone\SiteCloneException;
use App\Jobs\CrawlSiteCloneJob;
use App\Jobs\DeploySiteCloneJob;
use App\Jobs\FeishuMessageJob;
use App\Jobs\PreflightSiteCloneJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteCloneRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteCloneFlowTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'verify-token';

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
            'environment_setup.test.host' => '192.168.161.242',
            'services.store.sites' => [[
                'name' => 'local',
                'label' => '本地测试站',
                'driver' => 'woocommerce',
                'url' => 'http://woo-bt.test/',
                'ipaddr' => '192.168.161.242',
            ]],
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
        });

        Queue::fake();
    }

    public function test_clone_requires_default_environment_before_creating_a_run(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('一键仿站', 'evt-clone-no-env'))->assertOk();

        $this->assertSame(0, SiteCloneRun::query()->count());
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '请先单独切换默认建站环境'));
    }

    public function test_text_entry_collects_source_url_and_target_site_then_dispatches_preflight(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-clone-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('一键仿站', 'evt-clone-start'))->assertOk();

        $run = SiteCloneRun::query()->firstOrFail();
        $this->assertSame('collecting', $run->status);
        $this->assertSame('source_url', $run->wizard_step);
        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '可用站点：local'));

        $this->postJson('/webhook/feishu', $this->messagePayload('https://source.example.com local', 'evt-clone-url'))->assertOk();

        $run->refresh();
        $this->assertSame('preflighting', $run->status);
        $this->assertSame('https://source.example.com/', $run->source_url);
        $this->assertSame('local', $run->site_id);
        $this->assertNull($run->wizard_step);

        Queue::assertPushed(PreflightSiteCloneJob::class, fn (PreflightSiteCloneJob $job): bool => $job->runId === $run->uuid);
        Queue::assertNotPushed(FeishuMessageJob::class);
    }

    public function test_source_url_and_site_can_be_collected_in_two_steps(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-two-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('一键仿站', 'evt-two-start'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('https://source.example.com', 'evt-two-url'))->assertOk();

        $run = SiteCloneRun::query()->firstOrFail();
        $this->assertSame('collecting', $run->status);
        $this->assertSame('site_id', $run->wizard_step);

        $this->postJson('/webhook/feishu', $this->messagePayload('local', 'evt-two-site'))->assertOk();

        $run->refresh();
        $this->assertSame('preflighting', $run->status);
        $this->assertSame('local', $run->site_id);
        Queue::assertPushed(PreflightSiteCloneJob::class);
    }

    public function test_confirmation_is_owner_only_hash_bound_and_single_use(): void
    {
        $run = $this->awaitingRun('hash-001');

        $wrongOwner = app(FeishuBot::class)->handleCardAction($this->cardPayload('site_clone_confirm', $run, 'ou_other', 'evt-card-owner'));
        $this->assertSame('error', $wrongOwner['toast']['type']);
        $this->assertSame('awaiting_confirmation', $run->fresh()->status);

        $tampered = app(FeishuBot::class)->handleCardAction($this->cardPayload('site_clone_confirm', $run, 'ou_user', 'evt-card-tamper', 'other-hash'));
        $this->assertSame('error', $tampered['toast']['type']);

        $confirmed = app(FeishuBot::class)->handleCardAction($this->cardPayload('site_clone_confirm', $run, 'ou_user', 'evt-card-ok', 'hash-001'));
        $this->assertSame('success', $confirmed['toast']['type']);
        $this->assertSame('queued', $run->fresh()->status);
        Queue::assertPushed(CrawlSiteCloneJob::class, 1);

        $replay = app(FeishuBot::class)->handleCardAction($this->cardPayload('site_clone_confirm', $run, 'ou_user', 'evt-card-replay', 'hash-001'));
        $this->assertSame('info', $replay['toast']['type']);
        Queue::assertPushed(CrawlSiteCloneJob::class, 1);
    }

    public function test_expired_confirmation_is_rejected(): void
    {
        $run = $this->awaitingRun('hash-expired');
        $run->forceFill(['confirmation_expires_at' => now()->subMinute()])->save();

        $response = app(FeishuBot::class)->handleCardAction($this->cardPayload('site_clone_confirm', $run, 'ou_user', 'evt-card-expired', 'hash-expired'));

        $this->assertSame('error', $response['toast']['type']);
        $this->assertSame('awaiting_confirmation', $run->fresh()->status);
        Queue::assertNotPushed(CrawlSiteCloneJob::class);
    }

    public function test_cancel_and_cross_wizard_mutual_exclusion(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-cancel-switch'))->assertOk();
        $this->postJson('/webhook/feishu', $this->messagePayload('一键仿站', 'evt-cancel-start'))->assertOk();

        $run = SiteCloneRun::query()->firstOrFail();
        $this->postJson('/webhook/feishu', $this->messagePayload('取消仿站', 'evt-cancel'))->assertOk();
        $this->assertSame('cancelled', $run->fresh()->status);

        $this->postJson('/webhook/feishu', $this->messagePayload('一键仿站', 'evt-cancel-restart'))->assertOk();
        $active = SiteCloneRun::query()->where('status', 'collecting')->latest('id')->firstOrFail();

        $this->postJson('/webhook/feishu', $this->messagePayload('测试环境搭建', 'evt-cancel-env'))->assertOk();

        $this->assertSame('cancelled', $active->fresh()->status);
        $this->assertSame(1, EnvironmentSetupRun::query()->count());
    }

    public function test_menu_button_uses_the_same_wizard(): void
    {
        $this->postJson('/webhook/feishu', $this->messagePayload('切换测试环境', 'evt-menu-switch'))->assertOk();

        $response = app(FeishuBot::class)->handleCardAction([
            'header' => ['event_id' => 'evt-menu-clone', 'event_type' => 'card.action.trigger'],
            'event' => [
                'action' => ['value' => ['action' => 'menu_clone']],
                'operator' => ['open_id' => 'ou_user'],
                'context' => ['open_chat_id' => 'oc_chat', 'open_message_id' => 'om_msg'],
            ],
        ]);

        $this->assertSame('success', $response['toast']['type']);
        $this->assertSame('collecting', SiteCloneRun::query()->firstOrFail()->status);
    }

    public function test_deploy_confirmation_is_single_use_owner_bound_and_checks_artifact(): void
    {
        Storage::fake('local');
        $run = $this->awaitingRun('hash');
        $path = 'site-clone/site-clone-'.$run->uuid.'.zip';
        Storage::disk('local')->put($path, 'tampered');
        $run->update(['status' => 'succeeded', 'artifact_path' => $path, 'artifact_expires_at' => now()->addHour(),
            'result' => ['sha256' => hash('sha256', 'original'), 'deploy_token' => 'once']]);
        $agent = app(SiteCloneAgent::class);
        $value = ['action' => 'site_clone_deploy', 'run_id' => $run->uuid, 'token' => 'once'];
        $this->assertSame('error', $agent->handleAction($value, 'someone')['toast']['type']);
        $this->assertSame('error', $agent->handleAction(['token' => 'invalid'] + $value, 'ou_user')['toast']['type']);
        $this->assertSame('success', $agent->handleAction($value, 'ou_user')['toast']['type']);
        $this->assertSame('error', $agent->handleAction($value, 'ou_user')['toast']['type']);
        Queue::assertPushed(DeploySiteCloneJob::class, 1);
        $job = new DeploySiteCloneJob($run->uuid);
        app()->call([$job, 'handle']);
        $this->assertStringContainsString('校验失败', $run->refresh()->result['deployment_error']);
        $this->assertSame('error', $agent->handleAction($value, 'ou_user')['toast']['type']);
    }

    public function test_visual_review_applies_only_improved_css_and_produces_signed_report(): void
    {
        Storage::fake('local');
        $run = $this->awaitingRun('hash');
        $disk = Storage::disk('local');
        $root = 'site-clone/'.$run->uuid;
        $html = '<style>body{margin:0}header{height:90px}section{height:530px;background:rgb(20,40,90)}footer{height:300px}</style><link rel="stylesheet" href="/theme/assets/css/responsive.css"><header class="sa-site-header">Store</header><section class="sa-hero"><h1>Welcome</h1></section><footer>Info</footer>';
        $disk->put($root.'/work/home.html', $html);
        $prefix = 'site-clone-'.$run->uuid;
        $path = 'site-clone/'.$prefix.'.zip';
        $zip = new \ZipArchive;
        $zip->open($disk->path($path), \ZipArchive::CREATE);
        $zip->addFromString($prefix.'/theme/shop-agent-clone.zip', 'test-theme');
        $zip->addFromString($prefix.'/content.xml', 'test-content');
        $zip->close();
        $run->update(['status' => 'deploy_queued', 'artifact_path' => $path, 'artifact_expires_at' => now()->addHour(),
            'result' => ['sha256' => hash_file('sha256', $disk->path($path))],
            'parameters' => ['site_url' => 'http://woo-bt.test/', 'crawl' => ['pages' => [['type' => 'home', 'url' => $run->source_url, 'file' => 'home.html']], 'images' => [], 'css' => []]]]);
        $script = $this->mock(ScriptExecutor::class);
        $css = '';
        $script->shouldReceive('sshKeyFile')->times(4)->andReturnUsing(function ($connection, $input, $timeout, $command) use (&$css, $html) {
            $this->assertSame(['sudo', '-n', '-u', 'www', 'bash', '-s'], $command);
            $this->assertStringContainsString('cd /www/wwwroot/woo-bt.test', $input);
            if (str_contains($input, 'run install')) {
                $this->assertStringContainsString(base64_encode('test-theme'), $input);
                $this->assertStringContainsString(base64_encode('test-content'), $input);
                $output = 'SA_IMPORTED=2';
            } elseif (str_contains($input, 'run correct')) {
                preg_match('~correction\.css" <<[^\n]+\n(.*?)\nPAYLOAD~s', $input, $match);
                $css = base64_decode($match[1]);
                $output = 'SA_CORRECTED';
            } else {
                $output = 'SA_PAGE='.base64_encode(json_encode(['html' => str_replace('20,40,90', '240,230,210', $html), 'assets' => ['/theme/assets/css/responsive.css' => base64_encode($css)]]));
            }

            return ['successful' => true, 'output' => $output, 'error' => ''];
        });
        $job = new DeploySiteCloneJob($run->uuid);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertSame('succeeded', $run->refresh()->status);
        $this->assertSame(2, $run->result['deployment']['inserted']);
        $report = $run->result['visual'];
        $this->assertTrue($report['applied']);
        $this->assertCount(3, $report['views']);
        foreach ($report['views'] as $view) {
            $this->assertLessThan($view['before'], $view['after']);
        }
        $url = app(SiteCloneCardBuilder::class)->downloadUrl($run, true);
        $this->get($url)->assertDownload('review.zip');
        $this->get($url.'&extra=1')->assertForbidden();
    }

    public function test_production_deploy_requires_its_own_host_and_operator(): void
    {
        $run = $this->awaitingRun('hash');
        $run->update(['environment' => 'production', 'parameters' => ['site_url' => 'https://store.example.org']]);
        config(['services.store.sites' => [['name' => 'local', 'url' => 'https://store.example.org/', 'driver' => 'woocommerce']]]);
        $service = app(CloneDeployment::class);
        foreach ([[], ['store.example.org' => config('environment_setup.test')]] as $ssh) {
            config(['site_clone.production_ssh' => $ssh]);
            try {
                $service->target($run);
                $this->fail('Unauthorized production target');
            } catch (SiteCloneException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        config(['site_clone.production_ssh' => ['store.example.org' => ['operators' => ['ou_user'], 'host' => 'dedicated'] + config('environment_setup.test')]]);
        $this->assertSame('dedicated', $service->target($run)['ssh']['host']);
    }

    private function awaitingRun(string $hash): SiteCloneRun
    {
        return SiteCloneRun::create([
            'uuid' => (string) Str::uuid(),
            'session_id' => FeishuBot::sessionId('oc_chat', 'ou_user'),
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'test',
            'site_id' => 'local',
            'source_url' => 'https://source.example.com/',
            'status' => 'awaiting_confirmation',
            'wizard_step' => null,
            'parameters' => ['site_name' => '本地测试站', 'site_url' => 'http://woo-bt.test/', 'plan' => []],
            'plan_hash' => $hash,
            'confirmation_expires_at' => now()->addMinutes(10),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function cardPayload(string $action, SiteCloneRun $run, string $user, string $eventId, ?string $hash = null): array
    {
        $value = ['action' => $action, 'run_id' => $run->uuid];

        if ($hash !== null) {
            $value['plan_hash'] = $hash;
        }

        return [
            'header' => ['event_id' => $eventId, 'event_type' => 'card.action.trigger'],
            'event' => [
                'action' => ['value' => $value],
                'operator' => ['open_id' => $user],
                'context' => ['open_chat_id' => 'oc_chat', 'open_message_id' => 'om_msg'],
            ],
        ];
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

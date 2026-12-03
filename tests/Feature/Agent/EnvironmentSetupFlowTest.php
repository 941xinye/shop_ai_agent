<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentSetupAgent;
use App\Jobs\ExecuteEnvironmentSetupJob;
use App\Jobs\FeishuMessageJob;
use App\Jobs\InspectEnvironmentSetupJob;
use App\Jobs\VerifySiteBuildJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EnvironmentSetupFlowTest extends TestCase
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
            'app.url' => 'https://shop-agent.test',
        ]);

        Cache::flush();
        $this->fakeFeishu();
    }

    public function test_exact_test_phrase_dispatches_deterministic_inspection_without_llm_router(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('测试环境搭建'))->assertOk();

        Queue::assertPushed(InspectEnvironmentSetupJob::class, function (InspectEnvironmentSetupJob $job): bool {
            return $job->runId === EnvironmentSetupRun::query()->sole()->uuid;
        });
        Queue::assertNotPushed(FeishuMessageJob::class);
        $this->assertSame('inspecting', EnvironmentSetupRun::query()->sole()->status);
    }

    public function test_similar_but_non_exact_text_still_uses_the_normal_message_job(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('请帮我搭建测试环境'))->assertOk();

        Queue::assertPushed(FeishuMessageJob::class);
        Queue::assertNotPushed(InspectEnvironmentSetupJob::class);
        $this->assertSame(0, EnvironmentSetupRun::query()->count());
    }

    public function test_production_phrase_returns_platform_card_and_selection_advances_wizard(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('正式环境搭建', 'evt-production'))->assertOk();

        $run = EnvironmentSetupRun::query()->sole();
        $this->assertSame('production', $run->environment);
        $this->assertSame('pending', $run->platform);
        $this->assertSame('collecting', $run->status);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/messages/om_msg/reply') || $request['msg_type'] !== 'interactive') {
                return false;
            }

            $content = json_decode((string) $request['content'], true);

            return ($content['header']['title']['content'] ?? '') === '正式环境搭建';
        });

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_select',
            'run_id' => $run->uuid,
            'platform' => 'bt',
        ], 'evt-platform'))->assertOk()->assertJsonPath('toast.type', 'success');

        $this->assertSame('bt', $run->fresh()->platform);
        $this->assertSame('domain', $run->fresh()->wizard_step);
        Queue::assertNotPushed(FeishuMessageJob::class);
    }

    public function test_confirmation_callback_enforces_owner_and_dispatches_only_once(): void
    {
        Queue::fake();
        $run = $this->confirmationRun();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_confirm',
            'run_id' => $run->uuid,
            'token' => 'confirm-me',
            'plan_hash' => $run->plan_hash,
        ], 'evt-other-user', 'ou_other'))->assertOk()->assertJsonPath('toast.type', 'error');

        Queue::assertNotPushed(ExecuteEnvironmentSetupJob::class);
        $this->assertSame('awaiting_confirmation', $run->fresh()->status);

        $value = [
            'action' => 'environment_confirm',
            'run_id' => $run->uuid,
            'token' => 'confirm-me',
            'plan_hash' => $run->plan_hash,
        ];
        $this->postJson('/webhook/feishu/card', $this->cardPayload($value, 'evt-confirm'))->assertOk()
            ->assertJsonPath('toast.type', 'success');
        $this->postJson('/webhook/feishu/card', $this->cardPayload($value, 'evt-replay'))->assertOk()
            ->assertJsonPath('toast.type', 'info');

        Queue::assertPushed(ExecuteEnvironmentSetupJob::class, 1);
        $this->assertSame('queued', $run->fresh()->status);
    }

    public function test_production_wizard_collects_non_secret_fields_and_opens_a_signed_one_time_form(): void
    {
        Queue::fake();
        $this->postJson('/webhook/feishu', $this->messagePayload('正式环境搭建', 'evt-wizard-start'))->assertOk();
        $run = EnvironmentSetupRun::query()->sole();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_select',
            'run_id' => $run->uuid,
            'platform' => 'windows',
        ], 'evt-wizard-platform'))->assertOk();

        foreach ([
            'shop.example.com',
            'server.example.com',
            '5986',
            'Deployer',
        ] as $index => $answer) {
            $this->postJson('/webhook/feishu', $this->messagePayload($answer, 'evt-wizard-'.$index))->assertOk();
        }

        $run->refresh();
        $this->assertSame('credentials', $run->wizard_step);
        $this->assertSame([
            'domain' => 'shop.example.com',
            'host' => 'server.example.com',
            'port' => 5986,
            'username' => 'Deployer',
        ], $run->parameters);
        $this->assertNull($run->credential_payload);
        Queue::assertNotPushed(FeishuMessageJob::class);

        $credentialContent = null;
        Http::assertSent(function (Request $request) use (&$credentialContent): bool {
            if (! str_contains($request->url(), '/open-apis/im/v1/messages') || ($request['msg_type'] ?? null) !== 'interactive') {
                return false;
            }

            $card = json_decode((string) $request['content'], true);

            if (($card['header']['title']['content'] ?? '') !== '安全提交凭证') {
                return false;
            }

            $credentialContent = json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return true;
        });
        $this->assertIsString($credentialContent);
        $this->assertStringContainsString('/environment-setup/credentials/', $credentialContent);
        $this->assertStringContainsString('signature=', $credentialContent);
        $this->assertStringNotContainsString('Deployer', $credentialContent);
    }

    public function test_secret_looking_wizard_text_is_rejected_and_not_persisted(): void
    {
        Queue::fake();
        $this->postJson('/webhook/feishu', $this->messagePayload('正式环境搭建', 'evt-secret-start'))->assertOk();
        $run = EnvironmentSetupRun::query()->sole();
        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_select',
            'run_id' => $run->uuid,
            'platform' => 'bt',
        ], 'evt-secret-platform'))->assertOk();

        $this->postJson('/webhook/feishu', $this->messagePayload('password=do-not-save', 'evt-secret-value'))->assertOk();

        $this->assertSame([], $run->fresh()->parameters);
        $this->assertSame('domain', $run->fresh()->wizard_step);
        $this->assertNull($run->fresh()->credential_payload);
        Queue::assertNotPushed(FeishuMessageJob::class);
    }

    public function test_retry_rechecks_failed_test_inspection_without_executing_a_stale_plan(): void
    {
        Queue::fake();
        $run = EnvironmentSetupRun::create([
            'uuid' => '044af15b-3138-48d0-931f-e1086d65c42a',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'test',
            'platform' => 'hyperv_bt',
            'status' => 'failed',
            'last_error' => 'nginx inactive',
        ]);

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_retry',
            'run_id' => $run->uuid,
        ], 'evt-retry-inspect'))->assertOk()->assertJsonPath('toast.type', 'success');

        $this->assertSame('inspecting', $run->fresh()->status);
        $this->assertNull($run->fresh()->last_error);
        Queue::assertPushed(InspectEnvironmentSetupJob::class, 1);
        Queue::assertNotPushed(ExecuteEnvironmentSetupJob::class);
    }

    public function test_production_retry_requires_new_one_time_credentials(): void
    {
        Queue::fake();
        $run = EnvironmentSetupRun::create([
            'uuid' => 'a5f04c53-4bf2-4c55-b9cf-c4519d55827d',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'production',
            'platform' => 'windows',
            'status' => 'failed',
            'parameters' => [
                'domain' => 'shop.example.com',
                'host' => 'server.example.com',
                'port' => 5986,
                'username' => 'Deployer',
            ],
        ]);

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_retry',
            'run_id' => $run->uuid,
        ], 'evt-retry-production'))->assertOk()->assertJsonPath('toast.type', 'success');

        $this->assertSame('collecting', $run->fresh()->status);
        $this->assertSame('credentials', $run->fresh()->wizard_step);
        $this->assertNotNull($run->fresh()->credential_form_token_hash);
        Queue::assertNotPushed(ExecuteEnvironmentSetupJob::class);
    }

    public function test_running_execution_cannot_be_cancelled_as_if_it_were_stopped(): void
    {
        $run = $this->confirmationRun();
        $run->forceFill(['status' => 'running'])->save();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_cancel',
            'run_id' => $run->uuid,
        ], 'evt-cancel-running'))->assertOk()->assertJsonPath('toast.type', 'error');

        $this->assertSame('running', $run->fresh()->status);
    }

    public function test_cancel_phrase_exits_wizard_and_releases_normal_chat(): void
    {
        Queue::fake();
        $this->postJson('/webhook/feishu', $this->messagePayload('正式环境搭建', 'evt-cancel-start'))->assertOk();
        $run = EnvironmentSetupRun::query()->sole();

        $this->postJson('/webhook/feishu', $this->messagePayload('取消环境搭建', 'evt-cancel-wizard'))->assertOk();
        $this->assertSame('cancelled', $run->fresh()->status);

        $this->postJson('/webhook/feishu', $this->messagePayload('你好', 'evt-after-cancel'))->assertOk();
        Queue::assertPushed(FeishuMessageJob::class, fn (FeishuMessageJob $job): bool => $job->input === '你好');
    }

    public function test_idle_wizard_expires_and_does_not_capture_normal_chat(): void
    {
        Queue::fake();
        $run = EnvironmentSetupRun::create([
            'uuid' => '5e66555b-285f-44c5-b886-13ce61b9bb6f',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'production',
            'platform' => 'bt',
            'status' => 'collecting',
            'wizard_step' => 'domain',
            'updated_at' => now()->subMinutes(31),
        ]);

        $this->postJson('/webhook/feishu', $this->messagePayload('正常业务问题', 'evt-idle-normal'))->assertOk();

        $this->assertSame('cancelled', $run->fresh()->status);
        Queue::assertPushed(FeishuMessageJob::class, fn (FeishuMessageJob $job): bool => $job->input === '正常业务问题');
    }

    public function test_domain_containing_secret_word_is_not_mistaken_for_a_credential(): void
    {
        Queue::fake();
        $this->postJson('/webhook/feishu', $this->messagePayload('正式环境搭建', 'evt-secret-domain-start'))->assertOk();
        $run = EnvironmentSetupRun::query()->sole();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'environment_select',
            'run_id' => $run->uuid,
            'platform' => 'bt',
        ], 'evt-secret-domain-platform'))->assertOk();

        $this->postJson('/webhook/feishu', $this->messagePayload('secret-shop.com', 'evt-secret-domain-value'))->assertOk();

        $run->refresh();
        $this->assertSame('host', $run->wizard_step);
        $this->assertSame('secret-shop.com', $run->parameters['domain']);
    }

    public function test_starting_environment_setup_cancels_collecting_site_build_wizard(): void
    {
        Queue::fake();
        $siteBuild = SiteBuildRun::create([
            'uuid' => 'f3e05a9f-6f1a-4a10-9a1b-4f0b9f0e6d21',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'test',
            'status' => 'collecting',
            'wizard_step' => 'site_name',
        ]);

        $this->postJson('/webhook/feishu', $this->messagePayload('测试环境搭建', 'evt-switch-to-env'))->assertOk();

        $this->assertSame('cancelled', $siteBuild->fresh()->status);
        $this->assertSame('inspecting', EnvironmentSetupRun::query()->sole()->status);
    }

    public function test_plan_generation_failure_ends_the_run_and_purges_credentials(): void
    {
        $run = EnvironmentSetupRun::create([
            'uuid' => '9f0b1c8a-9e0d-4c33-8f66-8b7f9a0c1d22',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'production',
            'platform' => 'bt',
            'status' => 'collecting',
            'wizard_step' => 'credentials',
            'parameters' => [],
            'credential_payload' => 'encrypted-placeholder',
        ]);

        $this->assertFalse(app(EnvironmentSetupAgent::class)->credentialsSubmitted($run));

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->wizard_step);
        $this->assertNull($run->credential_payload);
        $this->assertStringContainsString('执行计划生成失败', (string) $run->last_error);
    }

    public function test_menu_phrase_returns_the_five_feature_menu_card(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('菜单', 'evt-menu'))->assertOk();

        Queue::assertNotPushed(FeishuMessageJob::class);
        Http::assertSent(function (Request $request): bool {
            if (($request['msg_type'] ?? null) !== 'interactive') {
                return false;
            }

            $card = json_decode((string) $request['content'], true);
            $encoded = (string) json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return ($card['header']['title']['content'] ?? '') === '建站助手菜单'
                && str_contains($encoded, 'menu_environment_test')
                && str_contains($encoded, 'menu_site_build_environment_test')
                && str_contains($encoded, 'menu_site_build_environment_production')
                && str_contains($encoded, 'menu_site_environment_current')
                && str_contains($encoded, 'menu_site_environment_sites')
                && str_contains($encoded, 'menu_site_build')
                && str_contains($encoded, 'menu_clone')
                && str_contains($encoded, 'menu_collect')
                && str_contains($encoded, 'menu_import');
        });
    }

    public function test_menu_button_for_planned_feature_replies_with_preconditions(): void
    {
        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'menu_collect',
        ], 'evt-menu-collect'))->assertOk()->assertJsonPath('toast.type', 'info');

        Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['content'] ?? ''), '规划中'));
    }

    public function test_menu_site_build_without_a_default_environment_does_not_claim_to_start(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'menu_site_build',
        ], 'evt-menu-build-without-environment'))->assertOk()->assertJsonPath('toast.type', 'info');

        $this->assertSame(0, SiteBuildRun::query()->count());
        Queue::assertNotPushed(VerifySiteBuildJob::class);
    }

    public function test_menu_environment_switch_is_reused_by_the_next_site_build(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'menu_site_build_environment_production',
        ], 'evt-menu-switch-production'))->assertOk()->assertJsonPath('toast.type', 'success');

        $this->assertSame(0, SiteBuildRun::query()->count());
        Queue::assertNotPushed(VerifySiteBuildJob::class);

        $this->postJson('/webhook/feishu', $this->messagePayload('一键建站', 'evt-build-after-menu-switch'))->assertOk();

        $run = SiteBuildRun::query()->sole();
        $this->assertSame('production', $run->environment);
        $this->assertSame('verifying', $run->status);
        Queue::assertPushed(VerifySiteBuildJob::class, 1);
    }

    public function test_menu_button_starts_test_environment_setup_deterministically(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu/card', $this->cardPayload([
            'action' => 'menu_environment_test',
        ], 'evt-menu-env-test'))->assertOk()->assertJsonPath('toast.type', 'success');

        $this->assertSame('inspecting', EnvironmentSetupRun::query()->sole()->status);
        Queue::assertPushed(InspectEnvironmentSetupJob::class, 1);
        Queue::assertNotPushed(FeishuMessageJob::class);
    }

    private function confirmationRun(): EnvironmentSetupRun
    {
        $run = EnvironmentSetupRun::create([
            'uuid' => '436dbf50-22f1-4f26-a9e0-52b46490b7f2',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'test',
            'platform' => 'hyperv_bt',
            'status' => 'collecting',
        ]);
        $run->storePlan(['environment' => 'test', 'platform' => 'hyperv_bt', 'steps' => []]);
        $run->prepareConfirmation('confirm-me', now()->addMinutes(5));

        return $run->fresh();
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

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function cardPayload(array $value, string $eventId, string $userId = 'ou_user'): array
    {
        return [
            'schema' => '2.0',
            'header' => [
                'event_id' => $eventId,
                'event_type' => 'card.action.trigger',
                'token' => self::TOKEN,
            ],
            'event' => [
                'operator' => ['open_id' => $userId],
                'action' => ['value' => $value],
                'context' => [
                    'open_chat_id' => 'oc_chat',
                    'open_message_id' => 'om_card',
                ],
            ],
        ];
    }

    private function fakeFeishu(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token', 'expire' => 7200]);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
        });
    }
}

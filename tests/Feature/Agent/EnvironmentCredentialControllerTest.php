<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Models\EnvironmentSetupRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EnvironmentCredentialControllerTest extends TestCase
{
    use RefreshDatabase;

    private bool $feishuAvailable = true;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
            'services.feishu.base_url' => 'https://open.feishu.test',
        ]);

        URL::forceScheme('https');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            if (! $this->feishuAvailable) {
                return Http::response(['code' => 500, 'msg' => 'feishu unavailable'], 500);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_card']]);
        });
    }

    public function test_valid_form_stores_encrypted_credentials_and_sends_a_confirmation_plan(): void
    {
        $run = $this->createRun();
        $token = app(EnvironmentCredentialVault::class)->issueForm($run);
        $url = URL::temporarySignedRoute('environment-setup.credentials.show', now()->addMinutes(10), [
            'run' => $run->uuid,
            'token' => $token,
        ]);

        $this->get($url)->assertOk()->assertSee('一次性安全凭证表单');
        $this->post($url, [
            '_token' => csrf_token(),
            'password' => 'form-only-secret',
        ])->assertOk()->assertSee('凭证已安全接收');

        $run->refresh();
        $this->assertSame('awaiting_confirmation', $run->status);
        $this->assertNull($run->wizard_step);
        $this->assertNotNull($run->credential_payload);
        $this->assertNotNull($run->plan_hash);
        $this->assertSame('windows', $run->plan['platform']);
        $this->assertSame('shop.example.com', $run->plan['parameters']['domain']);
        $this->assertStringNotContainsString('form-only-secret', $run->plan_json);
        $this->assertStringNotContainsString('form-only-secret', (string) $run->credential_payload);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/open-apis/im/v1/messages?') || ($request['msg_type'] ?? null) !== 'interactive') {
                return false;
            }

            $card = json_decode((string) $request['content'], true);

            return ($card['header']['title']['content'] ?? '') === '确认正式环境执行计划'
                && str_contains((string) $request['content'], 'environment_confirm');
        });

        $this->post($url, [
            '_token' => csrf_token(),
            'password' => 'replayed-secret',
        ])->assertStatus(410);
        $this->get($url)->assertStatus(410);
        $this->assertStringNotContainsString('replayed-secret', (string) $run->fresh()->credential_payload);
    }

    public function test_ssh_validation_failure_does_not_flash_private_key_into_session(): void
    {
        $run = $this->createRun();
        $run->forceFill(['platform' => 'bt'])->save();
        $token = app(EnvironmentCredentialVault::class)->issueForm($run);
        $url = URL::temporarySignedRoute('environment-setup.credentials.show', now()->addMinutes(10), [
            'run' => $run->uuid,
            'token' => $token,
        ]);
        $privateKey = "-----BEGIN OPENSSH PRIVATE KEY-----\nprivate-material-that-must-not-flash\n-----END OPENSSH PRIVATE KEY-----";

        $this->post($url, [
            '_token' => csrf_token(),
            'host_public_key' => 'invalid-host-key',
            'private_key' => $privateKey,
        ])->assertStatus(422);

        $this->assertSame([], session()->get('_old_input', []));
        $this->assertStringNotContainsString('private-material-that-must-not-flash', serialize(session()->all()));
        $this->assertNull($run->fresh()->credential_payload);
    }

    public function test_plain_http_credential_form_is_rejected_before_reading_credentials(): void
    {
        $run = $this->createRun();
        $token = app(EnvironmentCredentialVault::class)->issueForm($run);
        $https = URL::temporarySignedRoute('environment-setup.credentials.show', now()->addMinutes(10), [
            'run' => $run->uuid,
            'token' => $token,
        ]);
        $http = preg_replace('/^https:\/\//', 'http://', $https);

        $this->get($http)->assertStatus(400);
        $this->post($http, ['password' => 'must-not-be-accepted'])->assertStatus(400);
        $this->assertNull($run->fresh()->credential_payload);
    }

    public function test_failed_confirmation_notification_marks_run_retryable_and_purges_credentials(): void
    {
        $this->feishuAvailable = false;
        $run = $this->createRun();
        $token = app(EnvironmentCredentialVault::class)->issueForm($run);
        $url = URL::temporarySignedRoute('environment-setup.credentials.show', now()->addMinutes(10), [
            'run' => $run->uuid,
            'token' => $token,
        ]);

        $this->post($url, [
            '_token' => csrf_token(),
            'password' => 'must-be-purged-on-notify-failure',
        ])->assertStatus(502);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->credential_payload);
        $this->assertNull($run->credential_form_token_hash);
    }

    private function createRun(): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => 'ebee31c8-7c37-41ea-8558-f4762de46f32',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'production',
            'platform' => 'windows',
            'status' => 'collecting',
            'wizard_step' => 'credentials',
            'parameters' => [
                'domain' => 'shop.example.com',
                'host' => 'server.example.com',
                'port' => 5986,
                'username' => 'Deployer',
            ],
        ]);
    }
}

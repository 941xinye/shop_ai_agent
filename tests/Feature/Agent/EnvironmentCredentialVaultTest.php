<?php

namespace Tests\Feature\Agent;

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Models\EnvironmentSetupRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnvironmentCredentialVaultTest extends TestCase
{
    use RefreshDatabase;

    public function test_secure_form_is_single_use_and_credentials_are_encrypted_then_erased_on_consume(): void
    {
        $run = $this->createRun();
        $vault = app(EnvironmentCredentialVault::class);
        $formToken = $vault->issueForm($run);

        $this->assertTrue($vault->acceptForm($run, $formToken, [
            'username' => 'deploy',
            'password' => 'not-in-plain-text',
        ]));

        $stored = (string) $run->fresh()->credential_payload;
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('not-in-plain-text', $stored);
        $this->assertNull($run->fresh()->credential_form_token_hash);
        $this->assertFalse($vault->acceptForm($run->fresh(), $formToken, ['password' => 'replay']));

        $this->assertSame([
            'username' => 'deploy',
            'password' => 'not-in-plain-text',
        ], $vault->consume($run->fresh()));
        $this->assertNull($run->fresh()->credential_payload);
        $this->assertNull($run->fresh()->credential_expires_at);
        $this->assertNull($vault->consume($run->fresh()));
    }

    public function test_expired_secure_form_cannot_store_credentials(): void
    {
        $run = $this->createRun();
        $vault = app(EnvironmentCredentialVault::class);
        $formToken = $vault->issueForm($run, now()->subSecond());

        $this->assertFalse($vault->acceptForm($run, $formToken, ['password' => 'secret']));
        $this->assertNull($run->fresh()->credential_payload);
    }

    public function test_purge_removes_credentials_without_returning_them(): void
    {
        $run = $this->createRun();
        $vault = app(EnvironmentCredentialVault::class);
        $formToken = $vault->issueForm($run);
        $vault->acceptForm($run, $formToken, ['private_key' => 'secret-key']);

        $vault->purge($run);

        $this->assertNull($run->fresh()->credential_payload);
        $this->assertNull($run->fresh()->credential_received_at);
    }

    public function test_cleanup_physically_removes_expired_payloads_and_form_tokens(): void
    {
        $vault = app(EnvironmentCredentialVault::class);
        $payloadRun = $this->createRun();
        $payloadToken = $vault->issueForm($payloadRun);
        $vault->acceptForm($payloadRun, $payloadToken, ['password' => 'expired-secret']);
        $payloadRun->forceFill(['credential_expires_at' => now()->subSecond()])->save();

        $formRun = $this->createRun();
        $vault->issueForm($formRun, now()->subSecond());

        $this->assertSame(2, $vault->purgeExpired());
        $this->assertNull($payloadRun->fresh()->credential_payload);
        $this->assertNull($formRun->fresh()->credential_form_token_hash);
        $this->assertSame(0, $vault->purgeExpired());
    }

    private function createRun(): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => (string) Str::uuid(),
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'environment' => 'production',
            'platform' => 'bt',
            'status' => 'collecting',
        ]);
    }
}

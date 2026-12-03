<?php

namespace Tests\Feature\Agent;

use App\Models\EnvironmentSetupRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnvironmentSetupRunTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmation_is_bound_to_the_initiator_and_cannot_be_replayed(): void
    {
        $run = $this->createRun();

        $run->prepareConfirmation('correct-token', now()->addMinutes(5));

        $this->assertFalse($run->confirm('correct-token', 'ou_other'));
        $this->assertSame('awaiting_confirmation', $run->fresh()->status);

        $this->assertTrue($run->fresh()->confirm('correct-token', 'ou_user'));
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->confirmed_at);

        $this->assertFalse($run->fresh()->confirm('correct-token', 'ou_user'));
        $this->assertSame('queued', $run->fresh()->status);
    }

    public function test_expired_confirmation_is_rejected(): void
    {
        $run = $this->createRun();
        $run->prepareConfirmation('expired-token', now()->subSecond());

        $this->assertFalse($run->confirm('expired-token', 'ou_user'));
        $this->assertSame('awaiting_confirmation', $run->fresh()->status);
        $this->assertNull($run->fresh()->confirmed_at);
    }

    public function test_plan_hash_is_sha256_of_the_exact_persisted_plan(): void
    {
        $run = $this->createRun();
        $plan = [
            'environment' => 'test',
            'platform' => 'hyperv_bt',
            'steps' => [['name' => '检查现有环境', 'script' => "printf 'healthy\\n'"]],
        ];

        $run->storePlan($plan);

        $expected = hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->assertSame($expected, $run->fresh()->plan_hash);
        $this->assertSame($plan, $run->fresh()->plan);
    }

    private function createRun(): EnvironmentSetupRun
    {
        return EnvironmentSetupRun::create([
            'uuid' => '018f-example-4b6f-9a6f-environment',
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'test',
            'platform' => 'hyperv_bt',
            'status' => 'collecting',
        ]);
    }
}

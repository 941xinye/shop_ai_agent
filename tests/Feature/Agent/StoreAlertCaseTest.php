<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuBot;
use App\Agent\Integrations\FeishuClient;
use App\Jobs\SendStoreNotification;
use App\Services\AgentNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StoreAlertCaseTest extends TestCase
{
    use RefreshDatabase;

    private string $reply = '';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(2, 0));
        config(['services.store.alert_claim_minutes' => 60, 'services.store.alert_work_minutes' => 120, 'services.store.alert_supervisors' => ['ou_lead'], 'services.store.alert_operators' => [], 'services.store.sites' => [[
            'name' => 'wc', 'driver' => 'woocommerce', 'url' => 'https://shop.test',
            'webhook_secret' => 'key', 'notification_chat_id' => 'oc_ops',
        ]]]);
        $this->mock(FeishuClient::class)->shouldReceive('replyText')->andReturnUsing(function ($id, $text) {
            $this->reply = $text;

            return [];
        });
    }

    private function message(string $text, string $user = 'ou_me', string $chat = 'oc_ops', ?string $event = null, ?string $target = null): string
    {
        $this->reply = '';
        app(FeishuBot::class)->handleIncomingOrFail(['header' => ['event_type' => 'im.message.receive_v1', 'event_id' => $event ?? bin2hex(random_bytes(8))], 'event' => [
            'sender' => ['sender_type' => 'user', 'sender_id' => ['open_id' => $user]],
            'message' => ['message_id' => 'om_'.($event ?? bin2hex(random_bytes(8))), 'message_type' => 'text', 'chat_id' => $chat, 'mentions' => [['key' => '@_user_1'], ['key' => '@_user_2', 'id' => ['open_id' => $target]]],
                'content' => json_encode(['text' => '@_user_1 '.$text.($target ? ' @_user_2' : '')])],
        ]]);

        return $this->reply;
    }

    private function generate(string $date = '2026-12-16'): array
    {
        $site = config('services.store.sites.0');
        foreach (['USD', 'EUR'] as $i => $currency) {
            DB::table('store_order_events')->insert(['route_hash' => AgentNotificationService::routeHash($site),
                'report_day' => $date, 'order_id' => str_replace('-', '', $date).$i, 'kind' => 'refund', 'reference' => 10 + $i,
                'amount' => '2.10', 'currency' => $currency]);
        }
        app(AgentNotificationService::class)->daily($site, $date);

        return DB::table('store_alert_cases')->where('report_day', $date)->orderBy('id')->pluck('id')->all();
    }

    public function test_combined_alerts_are_independently_claimed_resolved_and_tracked(): void
    {
        [$first, $second] = $this->generate();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertDatabaseCount('store_alert_cases', 2);
        $card = DB::table('store_notifications')->where('kind', 'business_alert')->sole()->content;
        foreach (["A{$first}", "A{$second}", '认领异常'] as $text) {
            $this->assertStringContainsString($text, $card);
        }
        $this->assertStringContainsString('待认领', $this->message('未解决异常'));
        $this->assertStringContainsString('先认领', $this->message("处理异常 A{$first} 已核对"));
        $this->assertStringContainsString('认领成功', $this->message("认领异常 A{$first}", event: 'one'));
        $this->assertSame('', $this->message("认领异常 A{$first}", event: 'one'));
        $this->assertStringContainsString('已由其他人', $this->message("认领异常 A{$first}", 'ou_other'));
        $this->assertStringContainsString('仅认领人', $this->message("处理异常 A{$first} 越权提交", 'ou_other'));
        $this->assertStringContainsString("A{$first}", $this->message('异常列表 我的'));
        $this->assertStringNotContainsString("A{$first}", $this->message('异常列表 我的', 'ou_other'));
        $this->assertStringContainsString('处理结果', $this->message("处理异常 A{$first}"));
        $this->assertStringContainsString('已处理', $this->message("处理异常 A{$first} 已核对退款流水，无重复退款"));
        $this->assertStringContainsString('已处理', $this->message("处理异常 A{$first} 覆盖"));
        $this->assertStringContainsString('已处理', $this->message("认领异常 A{$first}", 'ou_other'));
        $this->assertStringContainsString('已核对退款流水，无重复退款', $this->message("异常详情 A{$first}", 'ou_other'));
        $this->assertStringContainsString("A{$first}", $this->message('异常列表 已处理'));
        $this->assertStringNotContainsString("A{$first}", $this->message('未解决异常'));
        $this->assertStringContainsString("A{$second}", $this->message('未解决异常'));
        $this->travel(1)->days();
        $this->artisan('store:daily')->assertSuccessful();
        $this->assertStringContainsString('未解决异常 1 项', DB::table('store_notifications')->where(['kind' => 'daily', 'report_day' => '2026-12-17'])->value('content'));
    }

    public function test_commands_require_current_binding_identity_and_configured_operator(): void
    {
        [$first] = $this->generate();
        config(['services.store.alert_operators' => ['ou_me']]);
        foreach ([['ou_other', 'oc_ops'], ['ou_me', 'oc_else'], ['unknown', 'oc_ops'], ['', 'oc_ops']] as [$user,$chat]) {
            foreach (["异常详情 A{$first}", "认领异常 A{$first}", '未解决异常', "处理异常 A{$first} 越权"] as $command) {
                $this->assertStringContainsString('无权', $this->message($command, $user, $chat));
            }
        }
        $this->assertStringContainsString('认领成功', $this->message("认领异常 A{$first}"));
        config(['services.store.sites.0.url' => 'https://changed.test']);
        $this->assertStringNotContainsString("A{$first}", $this->message('未解决异常'));
        $this->assertStringNotContainsString('退款', $this->message("异常详情 A{$first}"));
        $this->message("处理异常 A{$first} 无效");
        $this->assertDatabaseHas('store_alert_cases', ['id' => $first, 'resolved_at' => null, 'assignee' => 'ou_me']);
    }

    public function test_unresolved_pages_are_oldest_first_and_results_required(): void
    {
        [$first] = $this->generate('2026-12-14');
        $this->generate('2026-12-15');
        [, $last] = $this->generate('2026-12-16');
        $this->assertStringContainsString("A{$first}", $this->message('未解决异常'));
        $this->assertStringNotContainsString("A{$last}", $this->message('未解决异常'));
        $this->assertStringContainsString("A{$last}", $this->message('未解决异常 2'));
        $this->message("认领异常 A{$first}");
        $this->message("处理异常 A{$first} ".str_repeat('字', 501));
        $this->assertStringContainsString("A{$first}", $this->message('异常列表 处理中'));
        $this->assertStringNotContainsString("A{$first}", $this->message('异常列表 待认领'));
        $this->assertDatabaseHas('store_alert_cases', ['id' => $first, 'resolved_at' => null]);
    }

    public function test_webhook_commands_cannot_use_the_local_missing_token_exemption(): void
    {
        [$first] = $this->generate();
        $payload = ['header' => ['event_type' => 'im.message.receive_v1', 'token' => 'verified'], 'event' => [
            'sender' => ['sender_type' => 'user', 'sender_id' => ['open_id' => 'ou_me']],
            'message' => ['message_id' => 'om_web', 'message_type' => 'text', 'chat_id' => 'oc_ops', 'mentions' => [['key' => '@_user_1']],
                'content' => json_encode(['text' => "@_user_1 认领异常 A{$first}"])],
        ]];
        config(['services.feishu.event_mode' => 'webhook', 'services.feishu.verification_token' => '', 'services.feishu.encrypt_key' => '']);
        $this->postJson('/webhook/feishu', $payload)->assertForbidden();
        config(['services.feishu.verification_token' => 'verified', 'services.feishu.encrypt_key' => 'key']);
        $this->postJson('/webhook/feishu', $payload)->assertForbidden();
        $this->assertDatabaseHas('store_alert_cases', ['id' => $first, 'assignee' => null]);
        config(['services.feishu.encrypt_key' => '']);
        $this->postJson('/webhook/feishu', $payload)->assertOk();
        $this->assertDatabaseHas('store_alert_cases', ['id' => $first, 'assignee' => 'ou_me']);
    }

    public function test_due_reminders_are_deduplicated_escalated_and_revalidated_at_delivery(): void
    {
        [$first, $second] = $this->generate();
        $this->message("认领异常 A{$second}");
        $this->travel(59)->minutes();
        $this->artisan('store:alert-remind')->assertSuccessful();
        $notices = fn () => DB::table('store_notifications')->whereNotNull('case_id')->orderBy('id')->get();
        $this->assertCount(0, $notices());
        $this->travel(1)->minutes();
        $this->artisan('store:alert-remind')->assertSuccessful();
        $this->artisan('store:alert-remind')->assertSuccessful();
        $this->assertSame(['claim_due'], $notices()->pluck('kind')->all());
        $this->travel(60)->minutes();
        $this->artisan('store:alert-remind')->assertSuccessful();
        $this->assertSame(['claim_due', 'claim_escalated', 'work_due'], $notices()->pluck('kind')->all());
        $this->assertStringContainsString("A{$second}", $this->message('异常列表 超时'));
        $client = app(FeishuClient::class);
        $client->shouldReceive('sendCard')->once()->withArgs(function ($chat, $card) {
            return $chat === 'oc_ops' && $card['header']['template'] === 'red' && str_contains(json_encode($card), 'ou_lead');
        })->andReturn(['data' => ['message_id' => 'sent']]);
        $this->message("处理异常 A{$second} 已核实");
        foreach ($notices() as $row) {
            app()->call([new SendStoreNotification($row->id), 'handle']);
        }
        $this->assertSame(['skipped', 'sent', 'skipped'], $notices()->pluck('status')->all());
        $this->message("认领异常 A{$first}");
        $this->travel(240)->minutes();
        $this->artisan('store:alert-remind')->assertSuccessful();
        $this->assertSame('work_escalated', $notices()->last()->kind);
        $this->assertCount(4, $notices());
    }

    public function test_transfer_requires_a_real_authorized_mention_and_keeps_the_original_clock(): void
    {
        config(['services.store.alert_operators' => ['ou_me', 'ou_peer', 'ou_third']]);
        [$first, $second] = $this->generate();
        $this->message("认领异常 A{$first}");
        $this->message("认领异常 A{$second}");
        $this->message("处理异常 A{$second} 正常");
        $this->travel(125)->minutes();
        $this->artisan('store:alert-remind')->assertSuccessful();
        $old = DB::table('store_notifications')->where('kind', 'work_due')->sole();
        $this->assertStringContainsString('仅负责人', $this->message("转派异常 A{$first}", 'ou_third', target: 'ou_peer'));
        $this->assertStringContainsString('无权', $this->message("转派异常 A{$first}", target: 'ou_external'));
        $this->assertStringContainsString('@', $this->message("转派异常 A{$first} ou_peer"));
        $this->assertStringContainsString('转派成功', $this->message("转派异常 A{$first}", event: 'handoff', target: 'ou_peer'));
        $this->assertStringContainsString('仅认领人', $this->message("处理异常 A{$first} 旧人结案"));
        $this->assertStringContainsString("A{$first}", $this->message('异常列表 我的', 'ou_peer'));
        $this->assertStringContainsString('转派', $this->message("异常详情 A{$first}"));
        app()->call([new SendStoreNotification($old->id), 'handle']);
        $this->assertDatabaseHas('store_notifications', ['id' => $old->id, 'status' => 'skipped']);
        $this->artisan('store:alert-remind')->assertSuccessful();
        $this->assertSame(2, DB::table('store_notifications')->where('kind', 'work_due')->count());
        $this->assertStringContainsString('已处理', $this->message("处理异常 A{$first} 新人核实", 'ou_peer'));
        $this->assertStringContainsString('已处理', $this->message("转派异常 A{$first}", 'ou_peer', target: 'ou_me'));
        $this->assertDatabaseCount('store_alert_transfers', 1);
    }

    public function test_efficiency_uses_scoped_creation_cohorts_and_real_elapsed_time(): void
    {
        [$first, $second] = $this->generate();
        $this->travel(30)->minutes();
        $this->message("认领异常 A{$first}");
        $this->travel(60)->minutes();
        $this->message("处理异常 A{$first} 恢复正常");
        $stats = $this->message('异常统计');
        foreach (['新增 2', '已处理 1', '结案率 50.0%', '平均认领 30 分钟', '平均处理 60 分钟', '未认领超时 1', '处理超时 0'] as $value) {
            $this->assertStringContainsString($value, $stats);
        }
        $this->travel(8)->days();
        $this->assertStringContainsString('新增 0', $this->message('异常统计 7'));
        $this->assertStringContainsString('新增 2', $this->message('异常统计 30'));
        $this->assertStringContainsString('无权', $this->message('异常统计 30', chat: 'oc_foreign'));
        $this->assertStringContainsString("A{$second}", $this->message('异常列表 超时'));
    }

    public function test_supervisor_transfer_replay_cannot_reassign_a_returned_case(): void
    {
        [$first] = $this->generate();
        $this->message("认领异常 A{$first}");
        $this->assertStringContainsString('转派成功', $this->message("转派异常 A{$first}", 'ou_lead', event: 'lead', target: 'ou_peer'));
        $this->assertStringContainsString('转派成功', $this->message("转派异常 A{$first}", 'ou_peer', target: 'ou_me'));
        $this->travel(11)->minutes();
        $this->message("转派异常 A{$first}", 'ou_lead', event: 'lead', target: 'ou_peer');
        $this->assertDatabaseHas('store_alert_cases', ['id' => $first, 'assignee' => 'ou_me', 'assignment_version' => 2]);
        $this->assertDatabaseCount('store_alert_transfers', 2);
        $this->assertStringContainsString('转派 2 次', $this->message('异常统计 7'));
    }

    public function test_copying_the_detail_hint_cannot_accidentally_close_a_case(): void
    {
        [$first] = $this->generate();
        $this->message("认领异常 A{$first}");
        $this->message("处理异常 A{$first} 处理结果 / 转派异常 A{$first} @新负责人");
        $this->assertDatabaseHas('store_alert_cases', ['id' => $first, 'resolved_at' => null]);
    }

    public function test_reassigned_case_does_not_accept_former_assignee_with_case_variant_id(): void
    {
        [$first] = $this->generate();
        $this->message("认领异常 A{$first}");
        $this->message("转派异常 A{$first}", target: 'ou_ME');
        $this->assertStringNotContainsString("A{$first}", $this->message('异常列表 我的'));
        $this->assertStringContainsString('仅认领人', $this->message("处理异常 A{$first} 成功"));
        $this->assertStringContainsString('已处理', $this->message("处理异常 A{$first} 成功", 'ou_ME'));
    }
}

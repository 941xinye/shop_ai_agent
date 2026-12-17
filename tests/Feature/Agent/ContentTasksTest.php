<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuBot;
use App\Agent\Integrations\FeishuClient;
use App\Agent\LLMClient;
use App\Agent\Team\ContentTasks;
use App\Jobs\NotifyContentStep;
use App\Jobs\RunContentStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Team\Listing;
use Tests\TestCase;

class ContentTasksTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = "内容矩阵 demo 001\n太贵\n太重\n太慢";

    private const VOC = ['issues' => [['pain' => '价格', 'quote' => '太贵'], ['pain' => '重量', 'quote' => '太重'], ['pain' => '速度', 'quote' => '太慢']]];

    protected function setUp(): void
    {
        parent::setUp();
        // Keep exercising the two-step compatibility path independently of planner coverage.
        config(['team.planning' => false, 'team.cards' => false]);
        Storage::fake('team');
        config(['services.store.sites' => [['name' => 'demo', 'driver' => 'woocommerce', 'url' => 'https://shop.test']]]);
        Queue::fake();
        Http::preventStrayRequests();
        $this->mock(FeishuClient::class)->shouldReceive('replyText', 'sendText')->andReturn([]);
    }

    private function message(string $text, string $user = 'owner', string $id = 'm'): void
    {
        app(FeishuBot::class)->handleIncomingOrFail(['header' => ['event_type' => 'im.message.receive_v1'], 'event' => [
            'sender' => ['sender_id' => ['open_id' => $user]],
            'message' => ['message_id' => $id, 'chat_id' => 'chat', 'message_type' => 'text', 'content' => json_encode(['text' => $text])],
        ]]);
    }

    private function runStep(string $agent): void
    {
        app()->call([new RunContentStep(DB::table('team_tasks')->value('id'), $agent), 'handle']);
    }

    public function test_queue_delivers_draft_and_only_owner_can_retrieve_it(): void
    {
        Queue::fake()->except([RunContentStep::class, NotifyContentStep::class]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->twice()->andReturn(self::VOC, Listing::draft('Watch 选购', '实测草稿'));
        Http::fake(['shop.test/*' => Http::response([['id' => 22, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $feishu = $this->mock(FeishuClient::class);
        // 同步执行时 GEO 已在 VOC 返回前完成，仅推送最终结果。
        $feishu->shouldReceive('sendText')->once()->with('chat', \Mockery::pattern('/实测草稿.*50g/s'))->andReturn([]);
        $feishu->shouldReceive('replyText')->once()->with('m', \Mockery::pattern('/已创建/'))->andReturn([]);
        $feishu->shouldReceive('replyText')->once()->with('q', \Mockery::pattern('/实测草稿/'))->andReturn([]);
        $feishu->shouldReceive('replyText')->once()->with('x', \Mockery::pattern('/未找到/'))->andReturn([]);
        $this->message(self::COMMAND);
        $query = '任务状态 '.DB::table('team_tasks')->value('task_no');
        $this->message($query, 'owner', 'q');
        $this->message($query, 'other', 'x');
    }

    public function test_only_verified_reviews_unlock_a_draft_for_the_exact_numeric_sku(): void
    {
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->twice()->andReturn(self::VOC, Listing::draft('Watch 选购', '正文'));
        Http::fake(['shop.test/*' => Http::response([['id' => 22, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $this->message(self::COMMAND);
        $this->runStep('geo');
        Http::assertNothingSent();
        $this->runStep('voc');
        $this->runStep('voc');
        Queue::assertPushed(RunContentStep::class, 2);
        $this->runStep('geo');
        $this->runStep('geo');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && $request['sku'] === '001');
        $this->assertDatabaseHas('team_tasks', ['status' => 'succeeded']);
        $this->assertStringContainsString('50g', DB::table('team_subtasks')->where('agent', 'geo')->value('output_json'));
    }

    public function test_owner_can_cancel_and_late_jobs_cannot_restart(): void
    {
        $this->message(self::COMMAND);
        $this->message(self::COMMAND);
        $this->assertDatabaseCount('team_tasks', 1);
        $command = '取消任务 '.DB::table('team_tasks')->value('task_no');
        $this->message($command, 'other');
        $this->assertDatabaseHas('team_tasks', ['status' => 'pending']);
        $this->message($command);
        $this->runStep('voc');
        $this->assertSame(2, DB::table('team_subtasks')->where('status', 'cancelled')->count());
        Queue::assertPushed(RunContentStep::class, 1);
    }

    public function test_cancellation_during_analysis_discards_the_result(): void
    {
        $this->message(self::COMMAND);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturnUsing(function () {
            $this->message('取消任务 '.DB::table('team_tasks')->value('task_no'));

            return self::VOC;
        });
        $this->runStep('voc');
        $this->assertDatabaseHas('team_tasks', ['status' => 'cancelled']);
        $this->assertDatabaseMissing('team_subtasks', ['status' => 'succeeded']);
        Queue::assertPushed(RunContentStep::class, 1);
    }

    public function test_rejects_invalid_site_or_malformed_link_and_invented_quotes(): void
    {
        $this->message('内容矩阵 unknown sku 评论');
        $this->message('内容矩阵 demo sku https://');
        Queue::assertNothingPushed();
        $this->message(self::COMMAND);
        $voc = self::VOC;
        $voc['issues'][2]['quote'] = '虚构';
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn($voc);
        $this->runStep('voc');
        $result = json_decode(DB::table('team_subtasks')->where('agent', 'voc')->value('output_json'), true);
        $this->assertSame(['太贵', '太重'], array_column($result['issues'], 'quote'));
        $this->assertSame(2, $result['evidence_count']);
    }

    public function test_missing_specs_stop_before_second_llm_call(): void
    {
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn(self::VOC);
        Http::fake(['shop.test/*' => Http::response([['id' => 22, 'name' => 'Watch', 'sku' => '001']])]);
        $this->message(self::COMMAND);
        $this->runStep('voc');
        $this->runStep('geo');
        $this->assertStringContainsString('[INPUT_MISSING]', DB::table('team_tasks')->value('error'));
    }

    public function test_one_positive_review_produces_a_product_only_draft_with_a_supplement_hint(): void
    {
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->twice()->andReturn(
            ['issues' => []], Listing::draft('Watch 选购', '商品说明')
        );
        Http::fake(['shop.test/*' => Http::response([['id' => 22, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $this->message('内容矩阵 demo 001 5/5 Looks great!');
        $this->runStep('voc');
        $this->runStep('geo');
        $task = DB::table('team_tasks')->sole();
        $this->assertSame('succeeded', $task->status);
        $summary = app(ContentTasks::class)->summary($task->id);
        $this->assertStringContainsString('仅依据商品资料', $summary);
        $this->assertStringContainsString("补充评论 $task->task_no", $summary);
        $this->assertStringContainsString('商品说明', $summary);
    }

    public function test_all_invented_quotes_still_block_generation(): void
    {
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn([
            'issues' => [['pain' => '价格', 'quote' => '不存在的原文']],
        ]);
        $this->message(self::COMMAND);
        $this->runStep('voc');
        $this->assertDatabaseHas('team_tasks', ['status' => 'failed']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'geo', 'status' => 'cancelled']);
    }

    public function test_supplement_is_owner_scoped_redacted_deduplicated_and_keeps_original(): void
    {
        $this->message(self::COMMAND);
        $task = DB::table('team_tasks')->sole();
        $command = "补充评论 $task->task_no\n太贵\n表带太紧 a@example.com";
        $this->message($command, 'owner', 'early');
        DB::table('team_tasks')->update(['status' => 'succeeded']);
        $this->message($command, 'other', 'wrong');
        $this->message("补充评论 $task->task_no 太慢", 'owner', 'duplicate');
        $this->message("补充评论 $task->task_no https://example.com", 'owner', 'url');
        $this->assertDatabaseCount('team_tasks', 1);
        $this->message($command, 'owner', 'add');
        $this->message($command, 'owner', 'add');
        $this->assertDatabaseCount('team_tasks', 2);
        $this->assertDatabaseHas('team_tasks', ['id' => $task->id, 'reviews' => $task->reviews, 'status' => 'succeeded']);
        $this->assertDatabaseHas('team_tasks', ['supplement_of' => $task->task_no, 'reviews' => "太贵\n太重\n太慢\n表带太紧 [REDACTED]", 'status' => 'pending']);
        config(['services.store.sites.0.url' => 'https://other.test']);
        $this->message($command, 'owner', 'changed');
        $this->assertDatabaseCount('team_tasks', 2);
    }

    public function test_supplement_uses_saved_web_evidence_without_refetching_the_link(): void
    {
        $this->message('内容矩阵 demo 001 https://example.com/reviews?secret=hidden');
        $task = DB::table('team_tasks')->sole();
        DB::table('team_tasks')->update(['status' => 'failed', 'fetch_url' => null]);
        DB::table('team_subtasks')->where('agent', 'voc')->update(['status' => 'succeeded',
            'output_json' => json_encode(['reviews' => [['text' => 'too heavy']]])]);
        $this->message("补充评论 $task->task_no\nslow shipping", 'owner', 'add');
        $this->assertDatabaseHas('team_tasks', ['supplement_of' => $task->task_no, 'reviews' => "too heavy\nslow shipping", 'fetch_url' => null]);
        Http::assertNothingSent();
    }

    public function test_late_failure_cannot_cancel_geo_and_recovery_only_requeues_ready_steps(): void
    {
        $this->message(self::COMMAND);
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        $this->artisan('team:recover')->assertSuccessful();
        Queue::assertPushed(RunContentStep::class, 2);
        Queue::assertNotPushed(RunContentStep::class, fn ($job) => $job->agent === 'geo');
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn(self::VOC);
        $job = Queue::pushed(RunContentStep::class)->first();
        app()->call([$job, 'handle']);
        $job->failed(new \RuntimeException('late'));
        $this->assertDatabaseHas('team_tasks', ['status' => 'running']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'geo', 'status' => 'pending']);
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        Queue::assertPushed(RunContentStep::class, 4);
    }

    public function test_nested_quotes_and_repeated_pain_are_rejected(): void
    {
        $this->message('内容矩阵 demo 001 abc');
        $issues = array_map(fn ($quote) => ['pain' => 'heavy', 'quote' => $quote], ['a', 'ab', 'abc']);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn(compact('issues'));
        $this->runStep('voc');
        $result = json_decode(DB::table('team_subtasks')->where('agent', 'voc')->value('output_json'), true);
        $this->assertSame(['ab'], array_column($result['issues'], 'quote'));
    }

    public function test_only_the_owner_of_a_running_step_can_fail_it_and_timeout_never_replays_it(): void
    {
        $this->message(self::COMMAND);
        $taskId = DB::table('team_tasks')->value('id');
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturnUsing(function () use ($taskId) {
            (new RunContentStep($taskId, 'voc'))->failed(new \RuntimeException('not the owner'));
            $this->assertDatabaseHas('team_tasks', ['status' => 'running']);
            $this->travel(11)->minutes();
            $this->artisan('team:recover')->assertSuccessful();

            return self::VOC;
        });
        $this->runStep('voc');
        $this->assertDatabaseHas('team_tasks', ['status' => 'failed']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'voc', 'status' => 'failed', 'attempts' => 1]);
        Queue::assertPushed(RunContentStep::class, 1);
        Queue::assertPushed(NotifyContentStep::class, 1);
    }

    public function test_failed_queue_push_does_not_lose_the_committed_task(): void
    {
        $bus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue down'));
        try {
            $this->message(self::COMMAND);
        } finally {
            Bus::swap($bus);
        }
        $this->assertDatabaseHas('team_tasks', ['status' => 'pending']);
        Queue::assertNothingPushed();
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        Queue::assertPushed(RunContentStep::class, 1);
    }

    public function test_fabricated_weight_blocks_delivery_and_notification_retry_does_not_repeat_generation(): void
    {
        $this->message(self::COMMAND);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->twice()->andReturn(self::VOC, Listing::draft('Watch', 'Weight: 900g'));
        Http::fake(['shop.test/*' => Http::response([['id' => 22, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => 'Weight', 'options' => ['50g']]]]])]);
        $this->runStep('voc');
        $this->runStep('geo');
        $this->assertStringContainsString('900g', DB::table('team_tasks')->value('error'));
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'geo', 'status' => 'failed', 'output_json' => null]);
        $job = Queue::pushed(NotifyContentStep::class)->last();
        $client = $this->mock(FeishuClient::class);
        $client->shouldReceive('sendText')->once()->andThrow(new \RuntimeException('offline'));
        $client->shouldReceive('sendText')->once()->andReturn([]);
        try {
            app()->call([$job, 'handle']);
            $this->fail('Expected delivery failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('offline', $e->getMessage());
        }
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'geo', 'notification_status' => 'sent', 'notification_attempts' => 2]);
        Http::assertSentCount(1);
    }

    public function test_notification_recovery_skips_cancelled_work_and_caps_attempts(): void
    {
        $this->message(self::COMMAND);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn(self::VOC);
        $this->runStep('voc');
        $this->message('取消任务 '.DB::table('team_tasks')->value('task_no'));
        $this->mock(FeishuClient::class)->shouldNotReceive('sendText');
        app()->call([Queue::pushed(NotifyContentStep::class)->first(), 'handle']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'voc', 'notification_status' => 'skipped']);
        DB::table('team_subtasks')->where('agent', 'voc')->update(['notification_status' => 'sending', 'notification_attempts' => 3]);
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'voc', 'notification_status' => 'failed']);
        Queue::assertPushed(NotifyContentStep::class, 1);
    }
}

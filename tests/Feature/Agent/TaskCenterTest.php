<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuClient;
use App\Agent\LLMClient;
use App\Agent\Team\ContentTasks;
use App\Jobs\RunContentStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Team\Listing;
use Tests\TestCase;

class TaskCenterTest extends TestCase
{
    use RefreshDatabase;

    private string $reply = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.store.sites' => [['name' => 'demo', 'driver' => 'woocommerce', 'url' => 'https://shop.test']],
            'team.cards' => false, 'team.planning' => false, 'team.agents.geo.model' => 'test.writer',
            'agent.base_url' => 'https://model.test', 'agent.api_key' => 'fixture',
            'team.model_rates' => ['test.writer' => ['input' => '2', 'output' => '4']]]);
        Queue::fake();
        Storage::fake('team');
        Http::preventStrayRequests();
        $this->mock(FeishuClient::class)->shouldReceive('replyText')->andReturnUsing(function ($id, $text) {
            $this->reply = $text;

            return [];
        });
    }

    private function command(string $text, string $message = 'query', string $user = 'me', string $chat = 'chat', string $session = 's'): string
    {
        $this->reply = '';
        $this->assertTrue(app(ContentTasks::class)->handleText($text, $session, $chat, $user, $message));

        return $this->reply;
    }

    public function test_recent_tasks_filter_paginate_and_protect_all_actions(): void
    {
        $this->command('商品体检 demo A B C D E F', 'start');
        $task = DB::table('team_tasks')->orderBy('id')->first();
        $this->assertStringNotContainsString($task->task_no, $this->command('任务中心'));
        $this->assertStringContainsString($task->task_no, $this->command('任务中心 2'));
        $this->command("取消任务 $task->task_no", 'cancel');
        $this->assertStringContainsString($task->task_no, $this->command('任务中心 已取消'));
        foreach ([['other', 'chat', 's'], ['me', 'other', 's'], ['me', 'chat', 'other']] as $scope) {
            foreach (['任务中心 已取消', "任务详情 $task->task_no", "重试任务 $task->task_no"] as $text) {
                $this->assertStringNotContainsString($task->task_no, $this->command($text, 'foreign', ...$scope));
            }
        }
        $this->assertDatabaseCount('team_tasks', 6);
    }

    public function test_failed_batch_retry_is_one_new_task_with_original_history_preserved(): void
    {
        Http::fake(['shop.test/*' => Http::response([])]);
        $this->command('批量草稿 demo BAD OTHER', 'create');
        $job = Queue::pushed(RunContentStep::class)->first();
        app()->call([$job, 'handle']);
        $task = DB::table('team_tasks')->find($job->taskId);
        $this->assertStringContainsString('未找到已发布', $this->command("任务详情 $task->task_no"));
        config(['services.store.sites.0.url' => 'https://changed.test']);
        $this->assertStringContainsString('站点', $this->command("重试任务 $task->task_no", 'rebound'));
        config(['services.store.sites.0.url' => 'https://shop.test']);
        $reply = $this->command("重试任务 $task->task_no", 'retry');
        $new = DB::table('team_tasks')->where('retry_of', $task->task_no)->sole();
        $this->assertNotSame($task->batch_no, $new->batch_no);
        $this->assertStringContainsString($new->task_no, $reply);
        $this->assertStringContainsString($new->task_no, $this->command("重试任务 $task->task_no", 'retry2'));
        config(['services.store.sites.0.url' => 'https://changed.test']);
        $this->assertStringContainsString($new->task_no, $this->command("重试任务 $task->task_no", 'retry3'));
        $this->assertStringContainsString($task->task_no, $this->command("任务详情 $new->task_no"));
        $this->assertDatabaseCount('team_tasks', 3);
        $this->assertDatabaseCount('listing_reviews', 0);
        $this->assertDatabaseHas('team_tasks', ['id' => $task->id, 'status' => 'failed']);
        Queue::assertPushed(RunContentStep::class, 3);
    }

    public function test_retry_only_uses_stored_redacted_text_and_requires_fresh_url(): void
    {
        $this->command("内容矩阵 demo SKU user@example.test 太重\n太贵\n太慢", 'text');
        $task = DB::table('team_tasks')->sole();
        $this->assertStringContainsString('仅支持', $this->command("重试任务 $task->task_no", 'before'));
        $this->command("取消任务 $task->task_no", 'cancel');
        $this->command("重试任务 $task->task_no", 'retry');
        $new = DB::table('team_tasks')->where('message_id', 'retry')->sole();
        $this->assertStringNotContainsString('user@example.test', $new->reviews);
        $this->assertSame($task->reviews, $new->reviews);
        $this->command('内容矩阵 demo SKU https://reviews.test/a?secret=abc', 'url');
        $url = DB::table('team_tasks')->where('message_id', 'url')->sole();
        $this->command("取消任务 $url->task_no", 'cancel-url');
        $this->assertStringContainsString('链接', $this->command("重试任务 $url->task_no", 'repeat'));
        $this->assertDatabaseCount('team_tasks', 3);
    }

    public function test_rebound_site_stops_queued_retry_before_sending_reviews_to_model(): void
    {
        $this->command("内容矩阵 demo SKU 太重\n太慢\n太贵", 'original');
        $task = DB::table('team_tasks')->sole();
        $this->command("取消任务 $task->task_no", 'cancel');
        $this->command("重试任务 $task->task_no", 'again');
        config(['services.store.sites.0.url' => 'https://replacement.test']);
        $job = Queue::pushed(RunContentStep::class)->last();
        app()->call([$job, 'handle']);
        Http::assertNothingSent();
        $this->assertDatabaseHas('team_tasks', ['id' => $job->taskId, 'status' => 'failed']);
        $this->assertDatabaseCount('team_model_calls', 0);
    }

    public function test_partial_usage_keeps_known_counts_without_reporting_a_complete_cost(): void
    {
        $reply = fn ($draft, $usage) => ['choices' => [['message' => ['content' => json_encode($draft)]]], 'usage' => $usage];
        Http::fake(['shop.test/*' => Http::response([['id' => 1, 'sku' => '001', 'status' => 'publish', 'name' => 'Watch', 'attributes' => [['name' => 'Weight', 'options' => ['50g']]]]]),
            'model.test/*' => Http::sequence()
                ->push($reply(Listing::draft('Watch Guide', 'best watch'), ['prompt_tokens' => 100, 'completion_tokens' => 25]))
                ->push($reply(Listing::draft('Watch Guide', 'Weight: 50g'), ['prompt_tokens' => 15]))]);
        $this->command('批量草稿 demo 001', 'partial');
        foreach (['health', 'geo'] as $agent) {
            app()->call([Queue::pushed(RunContentStep::class)->where('agent', $agent)->sole(), 'handle']);
        }
        $detail = $this->command('任务详情 '.DB::table('team_tasks')->sole()->task_no);
        foreach (['输入 115', '输出 25', '用量不完整', '费用未知'] as $part) {
            $this->assertStringContainsString($part, $detail);
        }
        $this->assertStringNotContainsString('预估 USD', $detail);
    }

    public function test_failed_model_call_is_visible_and_the_worker_clears_its_task_context(): void
    {
        config(['team.agents.voc.model' => 'reviewer']);
        Http::fake(['model.test/*' => Http::sequence()->push(['error' => 'unavailable'], 503)
            ->push(['choices' => [['message' => ['content' => '{}']]], 'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 8]])]);
        $this->command("内容矩阵 demo SKU 太贵\n太重\n太慢", 'start');
        $job = Queue::pushed(RunContentStep::class)->sole();
        try {
            app()->call([$job, 'handle']);
            $this->fail('Expected model failure');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('503', $error->getMessage());
            $job->failed($error);
        }
        app(LLMClient::class)->chatStructured([], [], 'unrelated');
        $task = DB::table('team_tasks')->sole();
        $this->assertSame('failed', $task->status);
        $this->assertDatabaseCount('team_model_calls', 1);
        $detail = $this->command("任务详情 $task->task_no");
        $this->assertStringContainsString('用量不完整', $detail);
        $this->assertStringContainsString('费用未知', $detail);
        $this->assertStringNotContainsString('unavailable', $detail);
        $this->assertStringNotContainsString('unrelated', $detail);
    }

    public function test_missing_rates_do_not_hide_known_tokens_or_imply_free_usage(): void
    {
        config(['team.model_rates' => [], 'team.planning' => true, 'team.agents.lead.model' => 'planner']);
        Http::fake(['model.test/*' => Http::response(['choices' => [['message' => ['content' => '{}']]], 'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 2]])]);
        $this->command("内容矩阵 demo SKU 太贵\n太重\n太慢", 'start');
        app()->call([Queue::pushed(RunContentStep::class)->sole(), 'handle']);
        $task = DB::table('team_tasks')->sole();
        $detail = $this->command("任务详情 $task->task_no");
        $this->assertStringContainsString('输入 80', $detail);
        $this->assertStringContainsString('费用未知', $detail);
        $this->assertStringNotContainsString('USD 0', $detail);
    }

    public function test_usage_counts_rewrites_and_artifacts_without_exposing_input(): void
    {
        $response = fn ($draft) => ['choices' => [['message' => ['content' => json_encode($draft)]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 25]];
        Http::fake(['shop.test/*' => Http::response([['id' => 1, 'sku' => '001', 'status' => 'publish', 'name' => 'Watch', 'attributes' => [['name' => 'Weight', 'options' => ['50g']]]]]),
            'model.test/*' => Http::sequence()->push($response(Listing::draft('Watch Guide', 'best watch')))->push($response(Listing::draft('Watch Guide', 'Weight: 50g')))]);
        $this->command('批量草稿 demo 001', 'start');
        foreach (['health', 'geo'] as $agent) {
            app()->call([Queue::pushed(RunContentStep::class)->where('agent', $agent)->sole(), 'handle']);
        }
        $task = DB::table('team_tasks')->sole();
        $this->assertSame('succeeded', $task->status);
        config(['team.model_rates' => []]);
        $detail = $this->command("任务详情 $task->task_no");
        foreach (['2/2', 'health/report.json', 'geo/content.md', '输入 200', '输出 50', 'USD 0.000600', 'test.writer'] as $part) {
            $this->assertStringContainsString($part, $detail);
        }
        $this->assertStringNotContainsString('Weight: 50g', $detail);
        $this->assertStringContainsString('仅支持', $this->command("重试任务 $task->task_no", 'again'));
    }
}

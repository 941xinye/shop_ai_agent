<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuClient;
use App\Agent\LLMClient;
use App\Agent\SiteClone\SafeUrlFetcher;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ReviewSource;
use App\Agent\Team\ReviewStats;
use App\Agent\Team\TeamLeadAgent;
use App\Jobs\NotifyContentStep;
use App\Jobs\RefreshTeamCard;
use App\Jobs\RunContentStep;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Team\Listing;
use Tests\TestCase;

class TeamPipelineTest extends TestCase
{
    use RefreshDatabase;

    private const REVIEWS = "太贵\n太重\n太慢";

    private const VOC = ['issues' => [['pain' => '价格', 'quote' => '太贵'], ['pain' => '重量', 'quote' => '太重'], ['pain' => '速度', 'quote' => '太慢']]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.store.sites' => [['name' => 'demo', 'driver' => 'woocommerce', 'url' => 'https://shop.test']],
            'team.planning' => true, 'team.cards' => true, 'team.queue' => 'team',
            'team.agents.lead.model' => 'planner', 'team.agents.voc.model' => 'reviewer', 'team.agents.geo.model' => 'writer']);
        Queue::fake();
        Storage::fake('team');
        Http::preventStrayRequests();
    }

    private function createTask(): object
    {
        app(ContentTasks::class)->handleText("内容矩阵 demo 001\n".self::REVIEWS, 's', 'chat', 'user', 'msg');

        return DB::table('team_tasks')->first();
    }

    private function runJob(object $job): void
    {
        app()->call([$job, 'handle']);
    }

    public function test_parallel_branches_join_once_save_artifacts_and_update_card(): void
    {
        $llm = $this->mock(LLMClient::class);
        foreach (['planner' => ['steps' => TeamLeadAgent::PARALLEL], 'reviewer' => self::VOC, 'writer' => Listing::draft('Watch 指南', '重量为 50g')] as $model => $result) {
            $llm->shouldReceive('chatStructured')->once()->with(\Mockery::any(), \Mockery::any(), $model)->ordered()->andReturn($result);
        }
        Http::fake(['shop.test/*' => Http::response([['id' => 77, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $client = $this->mock(FeishuClient::class);
        $client->shouldReceive('replyCard')->once()->with('msg', \Mockery::any())->andReturn(['data' => ['message_id' => 'card']]);
        $client->shouldReceive('updateCard')->once()->with('card', \Mockery::on(fn ($card) => str_contains(json_encode($card, JSON_UNESCAPED_UNICODE), '重量为 50g')))->andReturn([]);
        $task = $this->createTask();
        Queue::assertPushedOn('team', RefreshTeamCard::class);
        Queue::assertPushed(RunContentStep::class, 1);
        $this->runJob(Queue::pushed(RefreshTeamCard::class)->first());
        $lead = Queue::pushed(RunContentStep::class)->first();
        $this->runJob($lead);
        $this->runJob($lead);
        Queue::assertPushed(RunContentStep::class, 3);
        $jobs = Queue::pushed(RunContentStep::class)->keyBy('agent');
        $this->runJob($jobs['product']);
        $this->runJob(new RunContentStep($task->id, 'geo'));
        Queue::assertPushed(RunContentStep::class, 3);
        $this->runJob($jobs['voc']);
        Queue::assertPushed(RunContentStep::class, 4);
        $geo = Queue::pushed(RunContentStep::class)->last();
        $this->runJob($geo);
        $this->runJob($geo);
        $this->runJob(Queue::pushed(NotifyContentStep::class)->last());
        $this->assertDatabaseHas('team_tasks', ['status' => 'succeeded', 'card_message_id' => 'card']);
        $this->assertDatabaseCount('team_artifacts', 12);
        Http::assertSentCount(1);
        foreach (DB::table('team_artifacts')->get() as $file) {
            $this->assertSame(json_decode($file->meta_json, true)['sha256'], hash('sha256', Storage::disk('team')->get($file->path)));
        }
        Storage::disk('team')->assertExists($task->task_no.'/geo/content.md');
        $content = Storage::disk('team')->json($task->task_no.'/geo/content.json');
        $this->assertCount(3, $content['titles']);
        $this->assertSame($content['titles'][0], $content['selected_title']);
        $this->assertStringContainsString('<th>重量</th><td>50g</td>', $content['description_html']);
        $this->assertStringNotContainsString('无命中', $content['description_html']);
        $this->assertSame(['Watch 选购建议'], $content['keywords']['long_tail']);
        $this->artisan('team:preview', ['task' => $task->task_no])
            ->expectsOutputToContain('preview_only')
            ->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $geo = DB::table('team_subtasks')->where('agent', 'geo');
        $old = json_decode($geo->value('output_json'), true);
        $old['product']['id'] = '999';
        $geo->update(['output_json' => json_encode($old)]);
        $this->artisan('team:preview', ['task' => $task->task_no])
            ->expectsOutputToContain('已变化')
            ->assertFailed();
    }

    public function test_invalid_plans_fall_back_and_serial_plan_stays_serial(): void
    {
        $answers = [];
        foreach (['unknown', 'cycle', 'missing', 'duplicate'] as $type) {
            $plan = TeamLeadAgent::PARALLEL;
            match ($type) {
                'unknown' => $plan[0]['agent'] = 'publish',
                'cycle' => $plan[0]['depends_on'] = [3],
                'missing' => $plan[2]['depends_on'] = [1],
                'duplicate' => $plan[1]['agent'] = 'voc',
            };
            $answers[] = ['steps' => $plan];
        }
        $answers[] = ['steps' => TeamLeadAgent::SERIAL];
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->times(5)->andReturn(...$answers);
        $task = $this->createTask();
        $planner = app(TeamLeadAgent::class);
        for ($i = 0; $i < 4; $i++) {
            $this->assertTrue($planner->plan($task)['fallback']);
        }
        $this->runJob(Queue::pushed(RunContentStep::class)->first());
        $this->assertDatabaseMissing('team_subtasks', ['agent' => 'product']);
        Queue::assertPushed(RunContentStep::class, 2);
        $this->assertSame('voc', Queue::pushed(RunContentStep::class)->last()->agent);
    }

    public function test_failed_branch_cancels_its_running_sibling_and_does_not_write_its_output(): void
    {
        $task = $this->createTask();
        $llm = $this->mock(LLMClient::class);
        $llm->shouldReceive('chatStructured')->once()->andReturn(['steps' => TeamLeadAgent::PARALLEL]);
        $llm->shouldReceive('chatStructured')->once()->andReturnUsing(function () use ($task) {
            $this->runJob(new RunContentStep($task->id, 'product'));

            return self::VOC;
        });
        Http::fake(['shop.test/*' => Http::response([], 403)]);
        $this->runJob(new RunContentStep($task->id, 'lead'));
        $this->runJob(new RunContentStep($task->id, 'voc'));
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'product', 'status' => 'failed']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'voc', 'status' => 'cancelled', 'output_json' => null]);
        $this->assertDatabaseCount('team_artifacts', 1);
        Queue::assertNotPushed(RunContentStep::class, fn ($job) => $job->agent === 'geo');
    }

    public function test_card_update_failure_sends_replacement_and_remembers_new_id(): void
    {
        $client = $this->mock(FeishuClient::class);
        $client->shouldReceive('updateCard')->once()->andThrow(new \RuntimeException('expired'));
        $client->shouldReceive('sendCard')->once()->andReturn(['data' => ['message_id' => 'new']]);
        $task = $this->createTask();
        DB::table('team_tasks')->update(['card_message_id' => 'old']);
        $this->runJob(Queue::pushed(RefreshTeamCard::class)->first());
        $this->assertDatabaseHas('team_tasks', ['card_message_id' => 'new']);
    }

    public function test_recovery_waits_for_all_dependencies_and_late_completion_after_cancel_is_ignored(): void
    {
        $task = $this->createTask();
        $llm = $this->mock(LLMClient::class);
        $llm->shouldReceive('chatStructured')->once()->andThrow(new \RuntimeException('planner unavailable'));
        $llm->shouldReceive('chatStructured')->once()->andReturn(self::VOC);
        $this->runJob(new RunContentStep($task->id, 'lead'));
        $this->runJob(new RunContentStep($task->id, 'voc'));
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        Queue::assertNotPushed(RunContentStep::class, fn ($job) => $job->agent === 'geo');
        Queue::assertPushed(RunContentStep::class, 4);
        Http::fake(function () use ($task) {
            app(ContentTasks::class)->handleText("取消任务 {$task->task_no}", 's', 'chat', 'user', 'cancel');

            return Http::response([['id' => 77, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]]);
        });
        $this->runJob(new RunContentStep($task->id, 'product'));
        $this->assertDatabaseHas('team_tasks', ['status' => 'cancelled']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'voc', 'status' => 'succeeded']);
        $this->assertDatabaseHas('team_subtasks', ['agent' => 'product', 'status' => 'cancelled']);
        Storage::disk('team')->assertMissing($task->task_no.'/product/product.json');
        Queue::assertNotPushed(RunContentStep::class, fn ($job) => $job->agent === 'geo');
    }

    public function test_feishu_patch_uses_card_json_and_structured_model_override_is_request_scoped(): void
    {
        config(['agent.base_url' => 'https://llm.test', 'agent.model' => 'default-model', 'agent.api_key' => 'test']);
        Http::fake([
            'fs.test/open-apis/auth/*' => Http::response(['tenant_access_token' => 'token']),
            'fs.test/open-apis/im/*' => Http::response(['code' => 0]),
            'llm.test/*' => Http::response(['choices' => [['message' => ['content' => '{}']]]]),
        ]);
        (new FeishuClient('id', 'secret', 'https://fs.test'))->updateCard('card1', ['elements' => []]);
        $llm = new LLMClient;
        $llm->chatStructured([], [], 'planner');
        $llm->chatStructured([], []);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r->url() === 'https://fs.test/open-apis/im/v1/messages/card1' && $r['content'] === '{"elements":[]}');
        Http::assertSent(fn ($r) => ($r['model'] ?? '') === 'planner');
        Http::assertSent(fn ($r) => ($r['model'] ?? '') === 'default-model');
    }

    public function test_one_nested_review_is_not_three_independent_sources(): void
    {
        $source = new ReviewSource(new SafeUrlFetcher(fn () => ['93.184.216.34'], fn ($req) => [
            'status' => 200, 'headers' => ['content-type' => 'text/html'],
            'body' => str_ends_with($req['url'], 'robots.txt') ? '' : '<article class="comment-text">too expensive <div class="review-text">too heavy <span itemprop="reviewBody">too slow</span></div></article>',
        ]));
        [$text] = $source->fetch('https://example.com/reviews', fn () => true);
        $this->assertSame('too expensive too heavy too slow', $text);
    }

    public function test_mixed_reviews_produce_one_verified_issue_and_a_card_hint(): void
    {
        config(['team.planning' => false]);
        $client = $this->mock(FeishuClient::class);
        $mixed = "4/5 The cotton band feels comfortable for daily wear.\n3/5 The green color looks darker than expected.\n5/5 I like the steel case and the light weight.";
        app(ContentTasks::class)->handleText("内容矩阵 demo 001\n$mixed", 's', 'chat', 'user', 'msg');
        $task = DB::table('team_tasks')->sole();
        $client->shouldReceive('replyCard')->once()->with('msg', \Mockery::on(function ($card) use ($task) {
            $text = json_encode($card, JSON_UNESCAPED_UNICODE);

            return str_contains($text, "补充评论 $task->task_no") && str_contains($text, '已核对 1 个问题');
        }))->andReturn(['data' => ['message_id' => 'card']]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->twice()->andReturn(
            ['issues' => [['pain' => '颜色较深', 'quote' => 'The green color looks darker than expected.']]],
            Listing::draft('Watch 指南', '重量为 50g')
        );
        Http::fake(['shop.test/*' => Http::response([['id' => 77, 'name' => 'Watch', 'sku' => '001', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $this->runJob(new RunContentStep($task->id, 'voc'));
        $this->runJob(new RunContentStep($task->id, 'geo'));
        $this->runJob(Queue::pushed(RefreshTeamCard::class)->first());
        $this->assertDatabaseHas('team_tasks', ['status' => 'succeeded']);
        $report = Storage::disk('team')->json($task->task_no.'/voc/report.json');
        $this->assertSame([2], array_column($report['issues'], 'review_id'));
    }

    public function test_listing_rewrite_is_bounded_and_cannot_pass_an_unsafe_draft(): void
    {
        config(['team.planning' => false]);
        $task = $this->createTask();
        Http::fake(['shop.test/*' => Http::response([['id' => 7, 'sku' => '001', 'name' => 'Watch', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->times(3)->andReturn(self::VOC,
            Listing::draft('Watch Free Shipping', '正文'),
            Listing::draft('Watch', '保证治愈'));
        foreach (['voc', 'geo'] as $agent) {
            $this->runJob(new RunContentStep($task->id, $agent));
        }
        $this->assertDatabaseHas('team_tasks', ['status' => 'failed']);
        $this->assertStringContainsString('SENSITIVE', DB::table('team_tasks')->value('error'));
        Storage::disk('team')->assertMissing($task->task_no.'/geo/content.md');
    }

    public function test_valid_rewrite_saves_audit_results_and_preserves_numeric_checks(): void
    {
        config(['team.planning' => false]);
        $task = $this->createTask();
        Http::fake(['shop.test/*' => Http::response([['id' => 7, 'sku' => '001', 'name' => 'Watch', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->times(3)->andReturn(self::VOC,
            Listing::draft('Watch '.str_repeat('长', 70), '正文'),
            Listing::draft('Watch 指南', '重量为 50g'));
        foreach (['voc', 'geo'] as $agent) {
            $this->runJob(new RunContentStep($task->id, $agent));
        }
        $this->assertDatabaseHas('team_tasks', ['status' => 'succeeded']);
        $path = $task->task_no.'/geo/';
        $report = Storage::disk('team')->json($path.'lint_report.json');
        $this->assertContains('TITLE_TOO_LONG', $report['attempts'][0]['errors']);
        $this->assertSame(8, $report['attempts'][1]['title_length']);
        $this->assertSame('无命中', Storage::disk('team')->json($path.'content.json')['compliance_scan']['result']);
    }

    public function test_voc_redacts_before_persistence_and_model_and_metrics_are_reproducible(): void
    {
        config(['team.planning' => false]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturnUsing(function ($messages) {
            $this->assertStringNotContainsString('private@example.org', json_encode($messages));

            return self::VOC + ['metrics' => ['review_count' => 999]];
        });
        app(ContentTasks::class)->handleText("内容矩阵 demo 001\n1/5 太贵 private@example.org\n太重\n太慢", 's', 'chat', 'user', 'msg');
        $task = DB::table('team_tasks')->first();
        $this->assertStringNotContainsString('private@example.org', $task->reviews);
        $this->runJob(new RunContentStep($task->id, 'voc'));
        $folder = $task->task_no.'/voc/';
        $disk = Storage::disk('team');
        $rows = $disk->json($folder.'reviews.normalized.json');
        $metrics = $disk->json($folder.'metrics.json');
        $this->assertEquals(ReviewStats::compute($rows), $metrics);
        $this->assertSame(3, $metrics['review_count']);
        $this->assertEquals($metrics, $disk->json($folder.'report.json')['metrics']);
        $this->assertStringContainsString('[LOW_SAMPLE]', $disk->get($folder.'report.md'));
    }

    public function test_signed_url_is_only_used_for_fetch_and_not_in_prompts_or_artifacts(): void
    {
        config(['team.planning' => false]);
        $seen = [];
        $this->app->instance(SafeUrlFetcher::class, new SafeUrlFetcher(fn () => ['93.184.216.34'], function ($req) use (&$seen) {
            $seen[] = $req['url'];

            return ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => str_ends_with($req['url'], 'robots.txt') ? '' : '<div class="review-text">太贵</div><div class="review-text">太重</div><div class="review-text">太慢</div>'];
        }));
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->twice()->andReturnUsing(function ($messages, $schema, $model) {
            $this->assertStringNotContainsString('PRIVATE', json_encode($messages));
            $this->assertStringNotContainsString('example.com', json_encode($messages));

            return $model === 'reviewer' ? self::VOC : Listing::draft('Watch 指南', '商品介绍');
        });
        Http::fake(['shop.test/*' => Http::response([['id' => 7, 'sku' => '001', 'name' => 'Watch', 'attributes' => [['name' => '重量', 'options' => ['50g']]]]])]);
        app(ContentTasks::class)->handleText('内容矩阵 demo 001 https://example.com/reviews?signature=PRIVATE#PRIVATE', 's', 'chat', 'user', 'msg');
        $task = DB::table('team_tasks')->first();
        $this->assertStringNotContainsString('PRIVATE', json_encode($task));
        foreach (['voc', 'geo'] as $agent) {
            $this->runJob(new RunContentStep($task->id, $agent));
        }
        $this->assertContains('https://example.com/reviews?signature=PRIVATE', $seen);
        $this->assertNull(DB::table('team_tasks')->first()->fetch_url);
        $this->assertStringNotContainsString('PRIVATE', DB::table('team_subtasks')->get()->toJson());
        foreach (Storage::disk('team')->allFiles() as $file) {
            $this->assertStringNotContainsString('PRIVATE', Storage::disk('team')->get($file));
        }
    }

    public function test_artifact_index_failure_rolls_back_files_too(): void
    {
        $task = $this->createTask();
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn(['steps' => TeamLeadAgent::SERIAL]);
        DB::statement("CREATE TRIGGER fail_index BEFORE INSERT ON team_artifacts BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
        try {
            $this->runJob(new RunContentStep($task->id, 'lead'));
            $this->fail('Expected insert failure');
        } catch (QueryException $e) {
            $this->assertStringContainsString('simulated failure', $e->getMessage());
        }
        $this->assertDatabaseCount('team_artifacts', 0);
        $this->assertSame([], Storage::disk('team')->allFiles());
    }

    public function test_orphan_sweep_only_removes_old_unindexed_outputs_of_terminated_steps(): void
    {
        $task = $this->createTask();
        $dir = $task->task_no.'/lead/';
        $disk = Storage::disk('team');
        foreach (['plan.json.part', 'notes.txt', 'plan.json'] as $file) {
            $disk->put($dir.$file, 'data');
        }
        DB::table('team_artifacts')->insert(['subtask_id' => DB::table('team_subtasks')->value('id'), 'path' => $dir.'plan.json', 'kind' => 'plan', 'meta_json' => '{}']);
        app(ContentTasks::class)->stop($task->id);
        $this->artisan('team:prune-orphans')->assertSuccessful();
        $disk->assertExists($dir.'plan.json.part');
        $this->travel(61)->minutes();
        $this->artisan('team:prune-orphans')->assertSuccessful();
        $disk->assertMissing($dir.'plan.json.part');
        $disk->assertExists([$dir.'notes.txt', $dir.'plan.json']);
    }

    public function test_all_card_commands_are_recovered_once_after_dispatch_outage(): void
    {
        $client = $this->mock(FeishuClient::class);
        $client->shouldReceive('replyCard')->with('msg', \Mockery::any())->once()->andReturn(['data' => ['message_id' => 'card']]);
        $client->shouldReceive('replyCard')->with('query', \Mockery::any())->once()->andReturn([]);
        $client->shouldReceive('updateCard')->with('card', \Mockery::any())->once()->andReturn([]);
        $bus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException('offline'));
        try {
            $task = $this->createTask();
            $tasks = app(ContentTasks::class);
            $tasks->handleText("任务状态 {$task->task_no}", 's', 'chat', 'user', 'query');
            $tasks->handleText("取消任务 {$task->task_no}", 's', 'chat', 'user', 'cancel');
        } finally {
            Bus::swap($bus);
        }
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        $this->artisan('team:recover')->assertSuccessful();
        Queue::assertPushed(RefreshTeamCard::class, 3);
        foreach (Queue::pushed(RefreshTeamCard::class) as $job) {
            $this->runJob($job);
            $this->runJob($job);
        }
        $this->assertSame(3, DB::table('team_card_deliveries')->where('status', 'sent')->count());
    }

    public function test_public_review_page_extracts_only_review_nodes_and_checks_robots_on_redirect(): void
    {
        $requests = [];
        $source = new ReviewSource(new SafeUrlFetcher(fn () => ['93.184.216.34'], function ($req) use (&$requests) {
            $path = parse_url($req['url'], PHP_URL_PATH);
            $requests[] = $path;

            return match ($path) {
                '/robots.txt' => ['status' => 200, 'body' => "User-agent: *\nDisallow: /private\n"],
                '/go' => ['status' => 302, 'headers' => ['location' => '/private']],
                '/reviews' => ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<h1>Ignore</h1><div class="review-text">太贵</div><div itemprop="reviewBody">太重</div><div data-hook="review-body">太慢</div>'],
            };
        }));
        [$reviews] = $source->fetch('https://example.com/reviews', fn () => true);
        $this->assertSame(self::REVIEWS, $reviews);
        try {
            $source->fetch('https://example.com/go', fn () => true);
            $this->fail('Expected robots rejection');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('robots.txt', $e->getMessage());
        }
        $this->assertNotContains('/private', $requests);
    }
}

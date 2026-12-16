<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuClient;
use App\Agent\LLMClient;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ListingReview;
use App\Jobs\NotifyContentStep;
use App\Jobs\RunContentStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Team\Listing;
use Tests\TestCase;

class ProductBatchTest extends TestCase
{
    use RefreshDatabase;

    private string $reply = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.store.sites' => [['name' => 'demo', 'driver' => 'woocommerce', 'url' => 'https://shop.test']],
            'team.planning' => true, 'team.cards' => true, 'team.queue' => 'team', 'team.agents.geo.model' => 'writer']);
        Queue::fake();
        Storage::fake('team');
        Http::preventStrayRequests();
        $this->mock(FeishuClient::class)->shouldReceive('replyText')->andReturnUsing(function ($message, $text) {
            $this->reply = $text;

            return [];
        });
    }

    private function command(string $text, string $message = 'msg', string $user = 'u', string $chat = 'c', string $session = 's'): string
    {
        $this->reply = '';
        $this->assertTrue(app(ContentTasks::class)->handleText($text, $session, $chat, $user, $message));
        $this->assertNotSame('', $this->reply);

        return $this->reply;
    }

    public function test_batch_limits_idempotency_scope_and_cancellation(): void
    {
        foreach (['商品体检 demo ,，', '批量草稿 unknown a', '商品体检 demo '.str_repeat('x', 129), '批量草稿 demo '.implode(',', range(0, 10))] as $bad) {
            $this->command($bad);
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('team_tasks', 0);
        $text = "批量草稿 demo 001，0,001\nA";
        $receipt = $this->command($text);
        $this->assertSame($receipt, $this->command($text));
        $tasks = DB::table('team_tasks')->orderBy('id')->get();
        $this->assertSame(['001', '0', 'A'], $tasks->pluck('sku')->all());
        $batch = $tasks->first()->batch_no;
        $this->assertStringContainsString($batch, $receipt);
        Queue::assertPushed(RunContentStep::class, 3);
        foreach ([['v', 'c', 's'], ['u', 'other', 's'], ['u', 'c', 'other']] as $scope) {
            $this->assertStringContainsString('未找到', $this->command("取消批次 $batch", 'cancel', ...$scope));
            $this->assertStringContainsString('未找到', $this->command("批次状态 $batch", 'query', ...$scope));
        }
        $this->assertDatabaseMissing('team_tasks', ['status' => 'cancelled']);
        $this->assertStringContainsString('已取消 3', $this->command("取消批次 $batch", 'ok'));
        foreach (Queue::pushed(RunContentStep::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Http::assertNothingSent();
        $this->assertSame(6, DB::table('team_subtasks')->where('status', 'cancelled')->count());
    }

    public function test_health_is_read_only_and_delivers_findings_even_without_specs(): void
    {
        $this->enableReview();
        $this->mock(LLMClient::class)->shouldNotReceive('chatStructured');
        Http::fake(['shop.test/*' => Http::response([['id' => 7, 'status' => 'publish', 'sku' => '001', 'name' => 'Watch', 'description' => 'best watch']])]);
        $this->command('商品体检 demo 001');
        $job = Queue::pushed(RunContentStep::class)->sole();
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $task = DB::table('team_tasks')->sole();
        $this->assertSame('succeeded', $task->status);
        Storage::disk('team')->assertExists("$task->task_no/health/report.json");
        $this->assertStringContainsString('INPUT_MISSING', $this->command("批次状态 $task->batch_no", 'query'));
        app(FeishuClient::class)->shouldReceive('sendCard')->once()->with('c', \Mockery::on(fn ($card) => str_contains(json_encode($card), 'ABSOLUTE_CLAIM')))->andReturn(['data' => ['message_id' => 'card']]);
        app()->call([Queue::pushed(NotifyContentStep::class)->sole(), 'handle']);
        $this->assertDatabaseHas('team_tasks', ['card_message_id' => 'card']);
        $response = app(ListingReview::class)->action(['action' => 'listing_request', 'id' => $task->task_no], 'u', 'c', 'card');
        $this->assertSame('error', $response['toast']['type']);
        $this->assertDatabaseCount('listing_reviews', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
    }

    public function test_unpublished_products_never_reach_health_reports_or_drafts(): void
    {
        Http::fake(['shop.test/*' => Http::response([['id' => 8, 'sku' => 'private', 'status' => 'draft', 'name' => 'Private Watch']])]);
        $this->command('批量草稿 demo private');
        app()->call([Queue::pushed(RunContentStep::class)->sole(), 'handle']);
        $this->assertDatabaseHas('team_tasks', ['status' => 'failed']);
        $this->assertDatabaseCount('team_artifacts', 0);
        Queue::assertPushed(RunContentStep::class, 1);
    }

    public function test_rebinding_store_stops_pending_reads_and_generation(): void
    {
        Http::fake(['shop.test/*' => Http::response([['id' => 8, 'sku' => 'first', 'status' => 'publish', 'name' => 'Watch', 'attributes' => [['name' => 'Weight', 'options' => ['50g']]]]])]);
        $this->mock(LLMClient::class)->shouldNotReceive('chatStructured');
        $this->command('批量草稿 demo first second');
        $first = Queue::pushed(RunContentStep::class)->first();
        app()->call([$first, 'handle']);
        Queue::assertPushed(RunContentStep::class, 3);
        config(['services.store.sites.0.url' => 'https://replacement.test']);
        foreach (Queue::pushed(RunContentStep::class)->skip(1) as $job) {
            app()->call([$job, 'handle']);
        }
        Http::assertSentCount(1);
        $this->assertSame(2, DB::table('team_tasks')->where('status', 'failed')->count());
        $this->assertDatabaseCount('team_artifacts', 1);
    }

    public function test_missing_primary_message_id_keeps_notification_retryable(): void
    {
        Http::fake(['shop.test/*' => Http::response([])]);
        $this->command('商品体检 demo missing');
        app()->call([Queue::pushed(RunContentStep::class)->sole(), 'handle']);
        app(FeishuClient::class)->shouldReceive('sendCard')->twice()->andReturn([], ['data' => ['message_id' => 'retry']]);
        $notify = Queue::pushed(NotifyContentStep::class)->sole();
        try {
            app()->call([$notify, 'handle']);
            $this->fail('Missing card ID was accepted');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('team_subtasks', ['notification_status' => 'pending']);
        }
        app()->call([$notify, 'handle']);
        $this->assertDatabaseHas('team_tasks', ['card_message_id' => 'retry']);
        $this->assertDatabaseHas('team_subtasks', ['notification_status' => 'sent', 'notification_attempts' => 2]);
    }

    private function enableReview(): void
    {
        config(['services.store.sites.0' => config('services.store.sites.0') + [
            'environment' => 'test', 'consumer_key' => 'test', 'consumer_secret' => 'test', 'listing_approvers' => ['reviewer'],
            'target_market' => 'US', 'usage_scope_by_sku' => ['ok' => ['daily']],
        ]]);
    }

    public function test_only_completed_draft_can_request_individual_review_after_batch_cancellation(): void
    {
        $this->enableReview();
        $attributes = [];
        foreach (['Weight' => '50g', 'Material' => 'metal', 'Color' => 'blue', 'Shape' => 'round'] as $name => $value) {
            $attributes[] = ['name' => $name, 'options' => [$value]];
        }
        Http::fake(['shop.test/*' => Http::response([['id' => 9, 'status' => 'publish', 'sku' => 'ok', 'name' => 'Watch', 'attributes' => $attributes]])]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->andReturn(Listing::draft('Watch Guide', 'Weight: 50g'));
        $this->command('批量草稿 demo other ok');
        $task = DB::table('team_tasks')->where('sku', 'ok')->sole();
        foreach (['health', 'geo'] as $agent) {
            app()->call([Queue::pushed(RunContentStep::class)->where('taskId', $task->id)->where('agent', $agent)->sole(), 'handle']);
        }
        $this->assertStringContainsString('已取消 1', $this->command("取消批次 $task->batch_no", 'stop'));
        app(FeishuClient::class)->shouldReceive('sendCard')->once()->with('c', \Mockery::on(fn ($card) => str_contains(json_encode($card), 'listing_request')))->andReturn(['data' => ['message_id' => 'draft']]);
        app()->call([Queue::pushed(NotifyContentStep::class)->sole(), 'handle']);
        $this->assertDatabaseCount('listing_reviews', 0);
        $action = ['action' => 'listing_request', 'id' => $task->task_no];
        $reviews = app(ListingReview::class);
        $this->assertSame('error', $reviews->action($action, 'u', 'c', 'msg')['toast']['type']);
        config(['services.store.sites.0.url' => 'https://replacement.test']);
        $this->assertSame('error', $reviews->action($action, 'u', 'c', 'draft')['toast']['type']);
        $this->artisan('team:preview', ['task' => $task->task_no])->assertFailed();
        Http::assertSentCount(1);
        config(['services.store.sites.0.url' => 'https://shop.test']);
        $this->assertSame('success', $reviews->action($action, 'u', 'c', 'draft')['toast']['type']);
        $this->assertDatabaseHas('listing_reviews', ['task_id' => $task->id, 'status' => 'requested']);
    }

    public function test_drafts_use_only_verified_snapshot_and_isolate_failures(): void
    {
        Http::fake(['shop.test/*' => Http::sequence()->push([])->push([['id' => 8, 'status' => 'publish', 'sku' => 'bad', 'name' => 'Watch']])
            ->push([['id' => 9, 'status' => 'publish', 'sku' => 'ok', 'name' => 'Watch', 'description' => 'legacy copy', 'attributes' => [['name' => 'Weight', 'options' => ['50g']]]]])]);
        $this->mock(LLMClient::class)->shouldReceive('chatStructured')->once()->with(\Mockery::on(function ($messages) {
            $input = json_decode($messages[1]['content'], true);

            return $input['voc']['issues'] === [] && $input['specs'] === ['Weight — 50g'] && ! str_contains($messages[1]['content'], 'legacy copy');
        }), \Mockery::any(), 'writer')->andReturn(Listing::draft('Watch Guide', 'Weight: 50g'));
        $this->command('批量草稿 demo gone bad ok');
        foreach (Queue::pushed(RunContentStep::class) as $job) {
            app()->call([$job, 'handle']);
        }
        foreach (Queue::pushed(RunContentStep::class)->where('agent', 'geo') as $job) {
            app()->call([$job, 'handle']);
        }
        $task = DB::table('team_tasks')->where('sku', 'ok')->sole();
        $this->assertSame('succeeded', $task->status);
        Storage::disk('team')->assertExists("$task->task_no/geo/content.json");
        $this->assertStringContainsString('失败 2', $this->command("批次状态 $task->batch_no", 'query'));
        $this->assertDatabaseCount('listing_reviews', 0);
        Queue::assertPushed(NotifyContentStep::class, 3);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}

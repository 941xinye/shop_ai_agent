<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuBot;
use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\Team\ArticleReview;
use App\Agent\Team\ContentWriter;
use App\Agent\Team\Contracts\ProductBrief;
use App\Agent\Team\ListingDraft;
use App\Agent\Team\ListingReview;
use App\Agent\Team\TeamCard;
use App\Jobs\ProcessListingReview;
use App\Jobs\ReconcileArticle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Team\Listing;
use Tests\TestCase;

class ListingReviewTest extends TestCase
{
    use RefreshDatabase;

    private array $raw;

    private string $review;

    private int $writes = 0;

    private bool $articleTimeout = false;

    private array $posts = [];

    private int $articleAttempts = 0;

    private ?array $articleDenied = null;

    private ?\Closure $duringArticlePost = null;

    private bool $timeout = false;

    private bool $noticeFailure = false;

    private bool $editAfterWrite = false;

    private array $cards = [];

    private ?string $fixture = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['services.store.sites' => [['name' => 'test', 'driver' => 'woocommerce', 'url' => 'https://shop.test',
            'environment' => 'test', 'listing_approvers' => ['reviewer'], 'consumer_key' => 'fixture', 'consumer_secret' => 'fixture',
            'target_market' => 'UK', 'usage_scope_by_sku' => ['TEST' => ['daily wear']]]]]);
        $this->raw = ['id' => 15, 'sku' => 'TEST', 'status' => 'publish', 'name' => 'Moonlit Watch', 'date_modified_gmt' => '2026-01-01T12:00:00',
            'short_description' => 'Old summary', 'description' => '<p>Original</p>', 'attributes' => array_map(fn ($name, $value) => ['name' => $name, 'options' => [$value], 'visible' => true],
                ['Weight', 'Case', 'Band', 'Color'], ['50g', 'Steel', 'Cotton', 'Green'])];
        Http::fake(['shop.test/*' => function ($request) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/wp-json/wp/v2/posts')) {
                $this->assertSame('edit', $request['context']);
                if (str_contains($request->url(), '/posts/41?')) {
                    return Http::response($this->posts[0]);
                }
                $this->assertSame(DB::table('article_reviews')->value('draft_slug'), $request['slug']);

                return Http::response($this->posts);
            }
            if ($request->method() === 'POST') {
                $this->articleAttempts++;
                if ($this->duringArticlePost) {
                    ($this->duringArticlePost)();
                }
                $this->assertSame('https://shop.test/wp-json/wp/v2/posts', $request->url());
                $this->assertSame('draft', $request['status']);
                $this->assertStringContainsString('50g', $request['content']);
                if ($this->articleDenied !== null) {
                    return Http::response($this->articleDenied, 403);
                }
                if ($this->articleTimeout) {
                    $this->posts[] = ['id' => 41, 'status' => 'draft', 'slug' => $request['slug'],
                        'title' => ['raw' => $request['title']], 'content' => ['raw' => $request['content']]];
                    throw new ConnectionException('timeout');
                }
                if ($dir = getenv('LISTING_WP_FIXTURE')) {
                    $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Fixtures/Team/woo-review.php'), 'article'], $dir);
                    $process->setInput(json_encode($request->data(), JSON_THROW_ON_ERROR))->mustRun();

                    return Http::response(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR), 201);
                }

                return Http::response(['id' => 41, 'status' => 'draft'], 201);
            }
            if ($request->method() === 'PUT') {
                $this->writes++;
                $this->assertSame(['name', 'short_description', 'description'], array_keys($request->data()));
                if ($this->timeout) {
                    throw new \RuntimeException('unknown outcome');
                }
                $this->raw = $this->fixture ? $this->woo($request->data()) : array_replace($this->raw, $request->data());
                if ($this->editAfterWrite) {
                    $accepted = $this->raw;
                    $this->raw['attributes'][0]['options'] = ['80g'];

                    return Http::response($accepted);
                }
            } elseif ($this->fixture) {
                $this->raw = $this->woo();
            }

            return Http::response($this->raw);
        }]);
        $client = $this->mock(FeishuClient::class);
        $client->shouldReceive('sendCard')->andReturnUsing(function ($chat, $card) {
            $this->cards[] = $card;

            return ['data' => ['message_id' => 'review-card']];
        });
        $client->shouldReceive('updateCard', 'replyCard')->andReturnUsing(function ($id, $card) {
            if ($this->noticeFailure) {
                throw new \RuntimeException('notice offline');
            }
            $this->cards[] = $card;

            return [];
        });
    }

    private function pending(): void
    {
        $id = DB::table('team_tasks')->insertGetId(['task_no' => 'T1', 'message_id' => 'input', 'session_id' => 'session', 'chat_id' => 'group',
            'requester_id' => 'owner', 'card_message_id' => 'original', 'store_name' => 'test', 'sku' => 'TEST', 'locale' => 'en', 'reviews' => 'sample', 'status' => 'succeeded']);
        $task = DB::table('team_tasks')->find($id);
        $product = app(ContentWriter::class)->snapshot($task, app(StoreRegistry::class)->wooCommerceFor('test')->listingForReview((string) $this->raw['id'])['product']);
        $brief = ProductBrief::build($product, config('services.store.sites.0'), [], 'en');
        $draft = Listing::draft('Moonlit Watch Guide', 'Weight: 50g');
        $draft += compact('brief', 'product') + ['selected_title' => $draft['titles'][0], 'description_html' => ListingDraft::html($draft, $brief)];
        DB::table('team_subtasks')->insert(['task_id' => $id, 'step_no' => 3, 'agent' => 'geo', 'status' => 'succeeded', 'output_json' => json_encode($draft)]);
        app(TeamCard::class)->deliver($id);
        $this->assertStringContainsString('listing_request', json_encode($this->cards));
        $this->assertSame('error', $this->click('request', 'other', 'original'));
        $this->assertSame('success', $this->click('request', 'owner', 'original'));
        $this->review = DB::table('listing_reviews')->sole()->id;
        Queue::assertPushed(ProcessListingReview::class);
        $this->work('requested');
        $this->assertDatabaseHas('listing_reviews', ['status' => 'pending']);
        $this->assertStringContainsString('Moonlit Watch Guide', json_encode(end($this->cards)));
        $this->assertStringNotContainsString('Moonlit Watch', DB::table('listing_reviews')->value('snapshot'));
    }

    private function click(string $action, string $actor = 'reviewer', string $message = 'review-card', string $chat = 'group'): string
    {
        return app(FeishuBot::class)->handleCardAction(['header' => ['event_type' => 'card.action.trigger'], 'event' => [
            'operator' => ['open_id' => $actor], 'context' => ['open_chat_id' => $chat, 'open_message_id' => $message],
            'action' => ['value' => ['action' => 'listing_'.$action, 'id' => $action === 'request' ? 'T1' : $this->review]],
        ]])['toast']['type'];
    }

    private function work(string $state): void
    {
        app()->call([new ProcessListingReview($this->review, $state), 'handle']);
    }

    public function test_only_bound_approver_can_write_once_and_restore_exact_content(): void
    {
        if ($dir = getenv('LISTING_WP_FIXTURE')) {
            $this->fixture = $dir;
            $this->raw = $this->woo();
        }
        $before = $this->raw;
        $this->pending();
        $this->assertSame('error', $this->click('approve', 'owner'));
        $this->assertSame('error', $this->click('approve', 'reviewer', 'forged'));
        $this->assertSame('error', $this->click('approve', 'reviewer', 'review-card', 'other'));
        $this->assertSame('success', $this->click('approve'));
        $this->assertSame('error', $this->click('approve'));
        $this->work('approved');
        $this->work('approved');
        $this->assertSame(1, $this->writes);
        $this->assertSame('Moonlit Watch Guide', $this->raw['name']);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'applied']);
        $this->assertSame('success', $this->click('rollback'));
        $this->work('rollback_requested');
        $this->work('rollback_requested');
        $this->assertSame(2, $this->writes);
        foreach (['name', 'description', 'short_description', 'sku', 'status'] as $key) {
            $this->assertSame($before[$key], $this->raw[$key]);
        }
        $this->assertDatabaseHas('listing_reviews', ['status' => 'rolled_back']);
        $this->assertDatabaseHas('listing_review_events', ['actor' => 'reviewer', 'status' => 'applied']);
    }

    public function test_article_requires_fresh_owner_approval_and_never_reposts(): void
    {
        $this->pending();
        $this->artisan('team:evidence T1')->expectsOutputToContain('pending')->assertSuccessful();
        config(['team.wordpress' => ['store' => 'test', 'user' => 'editor', 'password' => 'fixture']]);
        $service = app(ArticleReview::class);
        $owner = ['session_id' => 'session', 'requester_id' => 'owner', 'chat_id' => 'group'];
        $this->assertStringContainsString('权限', $service->handle('文章预览', 'T1', $owner));
        config(['services.store.sites.0.listing_approvers' => ['owner']]);
        $preview = fn () => str($service->handle('文章预览', 'T1', $owner))->afterLast('批准文章 ')->toString();
        $args = $preview();
        $this->assertStringStartsWith('T1 ', $args);
        $this->travel(31)->minutes();
        $this->assertStringContainsString('过期', $service->handle('批准文章', $args, $owner));
        $args = $preview();
        $this->assertStringContainsString('权限', $service->handle('批准文章', $args, ['chat_id' => 'other'] + $owner));
        for ($i = 0; $i < 2; $i++) {
            $this->assertStringStartsWith('WordPress 草稿已创建 #', $service->handle('批准文章', $args, $owner));
        }
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_article_timeout_never_replays_an_uncertain_write(): void
    {
        $this->pending();
        $this->articleTimeout = true;
        config(['team.wordpress' => ['store' => 'test', 'user' => 'editor', 'password' => 'fixture'], 'services.store.sites.0.listing_approvers' => ['owner']]);
        $service = app(ArticleReview::class);
        $owner = ['session_id' => 'session', 'requester_id' => 'owner', 'chat_id' => 'group'];
        $args = str($service->handle('文章预览', 'T1', $owner))->afterLast('批准文章 ')->toString();
        $this->assertStringContainsString('结果未知', $service->handle('批准文章', $args, $owner));
        $this->assertStringContainsString('禁止重复', $service->handle('批准文章', $args, $owner));
        $this->assertStringContainsString('禁止重复', $service->handle('文章预览', 'T1', $owner));
        $this->assertDatabaseHas('article_reviews', ['status' => 'uncertain']);
    }

    private function lostResponse(): array
    {
        $this->pending();
        $this->articleTimeout = true;
        config(['queue.default' => 'database', 'team.wordpress' => ['store' => 'test', 'user' => 'editor', 'password' => 'fixture'],
            'services.store.sites.0.listing_approvers' => ['owner']]);
        $service = app(ArticleReview::class);
        $owner = ['session_id' => 'session', 'requester_id' => 'owner', 'chat_id' => 'group'];
        $args = str($service->handle('文章预览', 'T1', $owner))->afterLast('批准文章 ')->toString();
        $this->assertStringContainsString('结果未知', $service->handle('批准文章', $args, $owner));

        return [$service, $owner, $args];
    }

    public function test_owner_reconciles_lost_response_once_and_evidence_excludes_credentials(): void
    {
        [$service, $owner, $args] = $this->lostResponse();
        $this->assertStringContainsString('T1', $service->handle('待核对文章', '', $owner));
        $other = ['chat_id' => 'other'] + $owner;
        $this->assertStringNotContainsString('T1', $service->handle('待核对文章', '', $other));
        $this->assertStringContainsString('权限', $service->handle('核对文章', 'T1', $other));
        $this->assertStringContainsString('不匹配', $service->handle('核对文章', 'T1 99', $owner));
        $this->assertStringContainsString('#41', $service->handle('核对文章', 'T1', $owner));
        $this->assertStringContainsString('#41', $service->handle('批准文章', $args, $owner));
        $this->assertStringContainsString('#41', $service->handle('文章状态', 'T1', $owner));
        $this->assertSame(1, $this->articleAttempts);
        $this->assertSame(['previewed', 'approved', 'connection_error', 'mismatch', 'reconciled', 'duplicate_blocked'],
            DB::table('article_review_events')->orderBy('id')->pluck('event')->all());
        $this->artisan('team:evidence T1')->expectsOutputToContain('reconciled')
            ->doesntExpectOutputToContain(explode(' ', $args)[1])->doesntExpectOutputToContain('token_hash')
            ->doesntExpectOutputToContain('owner')->assertSuccessful();
    }

    public function test_no_match_ambiguous_edited_and_published_posts_cannot_unlock_a_second_post(): void
    {
        [$service, $owner, $args] = $this->lostResponse();
        $post = $this->posts[0];
        foreach ([[], [$post, $post], [['slug' => 'other'] + $post], [['content' => ['raw' => 'changed']] + $post],
            [['status' => 'publish'] + $post]] as $items) {
            $this->posts = $items;
            $this->assertStringContainsString('禁止重复', $service->handle('核对文章', 'T1', $owner));
            $service->handle('批准文章', $args, $owner);
            $this->assertDatabaseHas('article_reviews', ['status' => 'uncertain', 'post_id' => null]);
        }
        $this->assertSame(1, $this->articleAttempts);
    }

    public function test_worker_death_recovers_via_delayed_job_without_reposting(): void
    {
        [$service] = $this->lostResponse();
        DB::table('article_reviews')->update(['status' => 'writing']);
        $service->recover();
        $this->assertDatabaseHas('article_reviews', ['status' => 'writing']);
        $this->travel(6)->minutes();
        $job = Queue::pushed(ReconcileArticle::class)->sole();
        $job->handle($service);
        $job->handle($service);
        $this->assertDatabaseHas('article_reviews', ['status' => 'created', 'post_id' => 41]);
        $this->assertDatabaseHas('article_review_events', ['event' => 'stalled']);
        $this->assertSame(1, DB::table('article_review_events')->where('event', 'reconciled')->count());
        $this->assertSame(1, $this->articleAttempts);
    }

    public function test_legacy_write_requires_explicit_id_and_matching_raw_content(): void
    {
        [$service, $owner] = $this->lostResponse();
        DB::table('article_reviews')->update(['draft_slug' => null, 'status' => 'writing']);
        $this->travel(6)->minutes();
        $this->artisan('team:recover')->assertSuccessful();
        $this->assertDatabaseHas('article_review_events', ['event' => 'needs_id']);
        $this->assertStringContainsString('#41', $service->handle('核对文章', 'T1 41', $owner));
        $this->assertSame(1, $this->articleAttempts);
    }

    public function test_reentrant_approval_while_post_is_in_flight_does_not_post_again(): void
    {
        $this->pending();
        config(['team.wordpress' => ['store' => 'test', 'user' => 'editor', 'password' => 'fixture'], 'services.store.sites.0.listing_approvers' => ['owner']]);
        $service = app(ArticleReview::class);
        $owner = ['session_id' => 'session', 'requester_id' => 'owner', 'chat_id' => 'group'];
        $args = str($service->handle('文章预览', 'T1', $owner))->afterLast('批准文章 ')->toString();
        $this->duringArticlePost = function () use ($service, $args, $owner) {
            $this->duringArticlePost = null;
            $this->assertStringContainsString('写入中', $service->handle('批准文章', $args, $owner));
        };
        $this->assertStringContainsString('草稿已创建', $service->handle('批准文章', $args, $owner));
        $this->assertSame(1, $this->articleAttempts);
        $this->assertDatabaseHas('article_review_events', ['event' => 'duplicate_blocked', 'status' => 'writing']);
    }

    public function test_automatic_check_stops_on_empty_result_and_manual_recheck_can_recover(): void
    {
        [$service, $owner] = $this->lostResponse();
        $saved = $this->posts;
        $this->posts = [];
        $this->travel(6)->minutes();
        $service->recover();
        $this->posts = $saved;
        $service->recover();
        $this->assertDatabaseHas('article_reviews', ['status' => 'uncertain']);
        $this->assertSame(1, DB::table('article_review_events')->where('event', 'not_found')->count());
        config(['services.store.sites.0.listing_approvers' => []]);
        $this->assertStringContainsString('权限', $service->handle('核对文章', 'T1', $owner));
        config(['services.store.sites.0.listing_approvers' => ['owner']]);
        $this->assertStringContainsString('#41', $service->handle('核对文章', 'T1', $owner));
        $this->assertSame(1, $this->articleAttempts);
    }

    public function test_permission_rejection_invalidates_previous_approval(): void
    {
        $this->pending();
        $this->articleDenied = ['code' => 'rest_cannot_create', 'data' => ['status' => 403]];
        config(['team.wordpress' => ['store' => 'test', 'user' => 'editor', 'password' => 'fixture'], 'services.store.sites.0.listing_approvers' => ['owner']]);
        $service = app(ArticleReview::class);
        $owner = ['session_id' => 'session', 'requester_id' => 'owner', 'chat_id' => 'group'];
        $args = str($service->handle('文章预览', 'T1', $owner))->afterLast('批准文章 ')->toString();
        $this->assertStringContainsString('重新预览', $service->handle('批准文章', $args, $owner));
        $this->assertStringContainsString('过期', $service->handle('批准文章', $args, $owner));
        $this->assertSame(1, $this->articleAttempts);
        $this->assertDatabaseHas('article_review_events', ['event' => 'rejected_403']);
    }

    public function test_proxy_denial_cannot_reopen_an_unconfirmed_write(): void
    {
        $this->pending();
        $this->articleDenied = [];
        config(['team.wordpress' => ['store' => 'test', 'user' => 'editor', 'password' => 'fixture'], 'services.store.sites.0.listing_approvers' => ['owner']]);
        $service = app(ArticleReview::class);
        $owner = ['session_id' => 'session', 'requester_id' => 'owner', 'chat_id' => 'group'];
        $args = str($service->handle('文章预览', 'T1', $owner))->afterLast('批准文章 ')->toString();
        $this->assertStringContainsString('结果未知', $service->handle('批准文章', $args, $owner));
        $this->assertStringContainsString('禁止重复', $service->handle('文章预览', 'T1', $owner));
        $this->assertSame(1, $this->articleAttempts);
    }

    public function test_media_is_private_versioned_and_requires_review(): void
    {
        $this->pending();
        $disk = Storage::fake('team');
        $this->artisan('team:media T1')->assertSuccessful();
        $folder = $disk->directories('T1/media')[0];
        $plan = json_decode($disk->get("$folder/storyboard.json"), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($plan['review_required']);
        $this->assertCount(9, $plan['shots']);
        $this->assertStringContainsString('50g', $disk->get("$folder/social.txt"));
        $this->assertStringContainsString('00:00:27,000', $disk->get("$folder/captions.srt"));
        $this->artisan('team:media T1 --video')->assertFailed();
        $this->assertCount(1, $disk->directories('T1/media'));
        if ($file = getenv('TEAM_TEST_PHOTO')) {
            $this->artisan('team:media', ['task' => 'T1', '--photo' => [$file], '--video' => true])->assertSuccessful();
            $other = array_values(array_diff($disk->directories('T1/media'), [$folder]))[0];
            $this->assertCount(14, $disk->files($other));
            $this->assertSame('ftyp', substr($disk->get("$other/social.mp4"), 4, 4));
        }
    }

    public function test_rejection_does_not_write(): void
    {
        $this->pending();
        $this->assertSame('success', $this->click('reject'));
        $this->assertSame('error', $this->click('approve'));
        $this->work('approved');
        $this->assertSame(0, $this->writes);
    }

    public function test_expiry_prevents_delayed_approval(): void
    {
        $this->pending();
        $this->travel(16)->minutes();
        app(ListingReview::class)->recover();
        $this->assertSame('error', $this->click('approve'));
        $this->assertDatabaseHas('listing_reviews', ['status' => 'expired']);
    }

    public function test_changed_description_blocks_apply_even_with_same_timestamp(): void
    {
        $this->pending();
        $this->click('approve');
        $this->raw['description'] = 'human edit';
        $this->work('approved');
        $this->assertSame(0, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'conflict']);
    }

    public function test_rollback_cannot_overwrite_subsequent_human_edit(): void
    {
        $this->pending();
        $this->click('approve');
        $this->work('approved');
        $this->raw['name'] = 'human edit';
        $this->click('rollback');
        $this->work('rollback_requested');
        $this->assertSame(1, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'rollback_blocked']);
    }

    public function test_unknown_outcome_is_not_replayed(): void
    {
        $this->pending();
        $this->timeout = true;
        $this->click('approve');
        $this->work('approved');
        $this->work('approved');
        $this->assertSame(1, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'uncertain']);
    }

    public function test_production_and_revoked_permission_block_a_queued_write(): void
    {
        $this->pending();
        $this->click('approve');
        config(['services.store.sites.0.listing_approvers' => ['different']]);
        $this->work('approved');
        $this->assertSame(0, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'conflict']);
        config(['services.store.sites.0.environment' => 'production']);
        $this->assertSame('error', $this->click('request', 'owner', 'original'));
        $this->expectException(\DomainException::class);
        app(StoreRegistry::class)->wooCommerceFor('test')->updateListingText('15', ['name' => 'A', 'short_description' => '', 'description' => '']);
    }

    public function test_stale_write_is_flagged_and_never_retried(): void
    {
        $this->pending();
        DB::table('listing_reviews')->update(['status' => 'writing', 'updated_at' => now()->subMinutes(6)]);
        $this->artisan('team:recover')->assertSuccessful();
        $this->work('approved');
        $this->assertSame(0, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'uncertain']);
        $this->assertSame('error', $this->click('request', 'owner', 'original'));
    }

    public function test_notification_failure_keeps_verified_result_and_query_does_not_write(): void
    {
        $this->pending();
        $this->click('approve');
        $this->noticeFailure = true;
        $this->work('approved');
        $this->assertDatabaseHas('listing_reviews', ['status' => 'applied']);
        $this->assertDatabaseHas('listing_review_events', ['status' => 'notice_failed']);
        $this->noticeFailure = false;
        $retry = Queue::pushed(ProcessListingReview::class)->first(fn ($job) => $job->expected === 'applied');
        $this->assertNotNull($retry);
        app()->call([$retry, 'handle']);
        $this->assertStringContainsString('listing_rollback', json_encode(end($this->cards)));
        app(TeamCard::class)->deliver(DB::table('team_tasks')->value('id'), 'query');
        $this->assertStringContainsString('已写入并核验', json_encode(end($this->cards), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->writes);
    }

    public function test_removing_approval_config_preserves_history_and_disables_writes(): void
    {
        $this->pending();
        $this->click('approve');
        $this->work('approved');
        config(['services.store.sites.0.listing_approvers' => []]);
        app(TeamCard::class)->deliver(DB::table('team_tasks')->value('id'), 'query');
        $this->assertStringContainsString('已写入并核验', json_encode(end($this->cards), JSON_UNESCAPED_UNICODE));
        $this->assertSame('error', $this->click('rollback'));
    }

    public function test_new_forbidden_word_in_public_specs_blocks_queued_approval(): void
    {
        $this->pending();
        $this->click('approve');
        config(['services.store.sites.0.forbidden_words' => ['Cotton']]);
        $this->work('approved');
        $this->assertSame(0, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'conflict']);
    }

    public function test_retained_provider_refreshes_cache_after_store_update(): void
    {
        config(['services.store.cache_enabled' => true]);
        $registry = app(StoreRegistry::class);
        $provider = $registry->providerFor('test');
        $this->assertSame('Moonlit Watch', $provider->getProduct('15')['name']);
        $this->raw['name'] = 'Changed';
        $registry->clearCache('test');
        $this->assertSame('Changed', $provider->getProduct('15')['name']);
    }

    public function test_new_attributes_between_put_and_readback_do_not_become_the_rollback_baseline(): void
    {
        $this->pending();
        $this->editAfterWrite = true;
        $this->click('approve');
        $this->work('approved');
        $this->assertDatabaseHas('listing_reviews', ['status' => 'uncertain', 'applied_version' => null]);
        $this->assertSame('error', $this->click('rollback'));
        $this->assertSame(1, $this->writes);
    }

    public function test_same_second_price_change_invalidates_review(): void
    {
        $this->pending();
        $this->click('approve');
        $this->raw['regular_price'] = '29.00';
        $this->work('approved');
        $this->assertSame(0, $this->writes);
        $this->assertDatabaseHas('listing_reviews', ['status' => 'conflict']);
    }

    public function test_rollback_window_is_rechecked_when_queue_runs(): void
    {
        $this->pending();
        $this->click('approve');
        $this->work('approved');
        $this->click('rollback');
        $this->travel(25)->hours();
        $this->work('rollback_requested');
        $this->assertDatabaseHas('listing_reviews', ['status' => 'rollback_blocked']);
        $this->assertSame(1, $this->writes);
    }

    private function woo(array $fields = []): array
    {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Fixtures/Team/woo-review.php')], $this->fixture);
        $process->setInput(json_encode($fields))->setTimeout(60)->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}

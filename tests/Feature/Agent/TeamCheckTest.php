<?php

namespace Tests\Feature\Agent;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TeamCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'queue.default' => 'database',
            'queue.connections.database.queue' => 'default',
            'team.queue' => 'team',
            'services.store.p01_dir' => null,
            'team.wordpress' => ['store' => 'demo', 'user' => 'editor', 'password' => 'secret-value'],
            'services.store.sites' => [[
                'name' => 'demo', 'driver' => 'woocommerce', 'url' => 'https://demo.test',
                'environment' => 'test', 'consumer_key' => 'key', 'consumer_secret' => 'secret',
                'listing_approvers' => ['ou_user'],
            ]],
        ]);
        Http::preventStrayRequests();
    }

    public function test_disabled_site_does_not_require_credentials(): void
    {
        config(['team.wordpress' => []]);
        $this->artisan('team:check')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_invalid_queue_cannot_be_used_as_a_worker_argument(): void
    {
        config(['team.queue' => 'team --once']);
        $this->artisan('team:check --runtime')->assertFailed();
    }

    public function test_missing_approver_prevents_authenticated_requests(): void
    {
        config(['services.store.sites.0.listing_approvers' => []]);
        $this->artisan('team:check')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_draft_check_is_read_only_and_requires_edit_permission(): void
    {
        Http::fake(['demo.test/*' => Http::sequence()
            ->push(['capabilities' => ['edit_posts' => false]])
            ->push(['capabilities' => ['edit_posts' => true]])]);
        $this->artisan('team:check')->assertFailed();
        $this->artisan('team:check')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_local_site_requires_a_readable_product_before_wordpress_auth(): void
    {
        config([
            'services.store.p01_dir' => '/local',
            'services.store.sites.0.name' => 'p01',
            'team.wordpress.store' => 'p01',
        ]);
        Http::fake(['demo.test/wp-json/wc/*' => Http::response([], 401)]);
        $this->artisan('team:check')->expectsOutputToContain('商品读取失败')->assertFailed();
        Http::assertSentCount(1);
    }
}

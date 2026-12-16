<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\DesignTokenExtractor;
use App\Agent\SiteClone\SafeUrlFetcher;
use App\Agent\SiteClone\SiteCloneAgent;
use App\Agent\SiteClone\SiteCloneCardBuilder;
use App\Agent\SiteClone\SiteCloneCrawler;
use App\Agent\SiteClone\WordPressPackageBuilder;
use App\Jobs\CrawlSiteCloneJob;
use App\Jobs\PackageSiteCloneJob;
use App\Jobs\PreflightSiteCloneJob;
use App\Models\SiteCloneRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteCloneJobsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{status: int, headers: array<string, string>, body: string}> */
    private array $pages = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();

        config([
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
            'services.feishu.base_url' => 'https://open.feishu.test',
            'site_clone.storage_path' => 'site-clone',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
        });

        $this->pages = $this->fixturePages();

        $fetcher = new SafeUrlFetcher(
            resolver: static fn (string $host): array => ['93.184.216.34'],
            transport: function (array $request): array {
                $url = (string) $request['url'];

                return $this->pages[$url] ?? [
                    'status' => 404,
                    'headers' => ['content-type' => 'text/plain'],
                    'body' => 'not found',
                ];
            },
        );

        $this->app->instance(SafeUrlFetcher::class, $fetcher);
    }

    public function test_three_jobs_run_in_order_and_produce_an_artifact(): void
    {
        $run = $this->makeRun('preflighting');

        (new PreflightSiteCloneJob($run->uuid))->handle(
            app(SiteCloneCrawler::class),
            app(SiteCloneCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('awaiting_confirmation', $run->status);
        $this->assertNotNull($run->plan_hash);
        $this->assertNotEmpty($run->parameters['plan']);
        $this->assertSame('home', $run->parameters['plan'][0]['type']);

        $run->forceFill(['status' => 'queued'])->save();

        (new CrawlSiteCloneJob($run->uuid))->handle(app(SiteCloneCrawler::class));

        $run->refresh();
        $this->assertSame('packaging', $run->status);
        $this->assertNotEmpty($run->parameters['crawl']['pages']);
        $this->assertNotEmpty($run->parameters['crawl']['css']);
        Queue::assertPushed(PackageSiteCloneJob::class);

        (new PackageSiteCloneJob($run->uuid))->handle(
            app(DesignTokenExtractor::class),
            app(WordPressPackageBuilder::class),
            app(SiteCloneCardBuilder::class),
        );

        $run->refresh();
        $this->assertSame('succeeded', $run->status);
        $this->assertNotNull($run->artifact_path);
        $this->assertTrue(Storage::disk('local')->exists((string) $run->artifact_path));
        $this->assertNotNull($run->artifact_expires_at);
        $this->assertGreaterThanOrEqual(1, (int) ($run->result['content']['pages'] ?? 0));
        $this->assertSame(8, (int) ($run->result['content']['products'] ?? 0));

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path((string) $run->artifact_path)));
        $this->assertNotFalse($zip->locateName('site-clone-'.$run->uuid.'/content.xml'));
        $this->assertNotFalse($zip->locateName('site-clone-'.$run->uuid.'/theme/shop-agent-clone.zip'));
        $zip->close();
    }

    public function test_late_jobs_do_not_revive_cancelled_runs(): void
    {
        $run = $this->makeRun('cancelled');

        (new PreflightSiteCloneJob($run->uuid))->handle(app(SiteCloneCrawler::class), app(SiteCloneCardBuilder::class));
        (new CrawlSiteCloneJob($run->uuid))->handle(app(SiteCloneCrawler::class));
        (new PackageSiteCloneJob($run->uuid))->handle(
            app(DesignTokenExtractor::class),
            app(WordPressPackageBuilder::class),
            app(SiteCloneCardBuilder::class),
        );

        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertNull($run->fresh()->artifact_path);
    }

    public function test_retry_requires_a_fresh_preflight_and_confirmation(): void
    {
        $run = $this->makeRun('failed');
        $run->forceFill(['last_error' => '抓取失败'])->save();

        $response = app(SiteCloneAgent::class)->handleAction([
            'action' => 'site_clone_retry',
            'run_id' => $run->uuid,
        ], 'ou_user');

        $this->assertSame('success', $response['toast']['type']);
        $run->refresh();
        $this->assertSame('preflighting', $run->status);
        $this->assertNull($run->last_error);
        Queue::assertPushed(PreflightSiteCloneJob::class);
    }

    public function test_preflight_failure_marks_the_run_failed_without_a_card_crash(): void
    {
        $run = $this->makeRun('preflighting');
        $this->pages = [];

        (new PreflightSiteCloneJob($run->uuid))->handle(app(SiteCloneCrawler::class), app(SiteCloneCardBuilder::class));

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('预检失败', (string) $run->last_error);
    }

    private function makeRun(string $status): SiteCloneRun
    {
        return SiteCloneRun::create([
            'uuid' => (string) Str::uuid(),
            'session_id' => 'feishu_oc_chat_ou_user',
            'user_id' => 'ou_user',
            'chat_id' => 'oc_chat',
            'message_id' => 'om_msg',
            'environment' => 'test',
            'site_id' => 'local',
            'source_url' => 'https://source.example.com/',
            'status' => $status,
            'wizard_step' => null,
            'parameters' => [
                'source_url' => 'https://source.example.com/',
                'site_name' => '本地测试站',
                'site_url' => 'http://woo-bt.test/',
                'include_sample_products' => true,
            ],
            'result' => null,
        ]);
    }

    /**
     * @return array<string, array{status: int, headers: array<string, string>, body: string}>
     */
    private function fixturePages(): array
    {
        $html = static fn (string $body): array => [
            'status' => 200,
            'headers' => ['content-type' => 'text/html; charset=utf-8'],
            'body' => $body,
        ];

        $home = <<<'HTML'
<!doctype html><html><head><title>Source Shop</title><link rel="stylesheet" href="/assets/app.css"></head>
<body class="home page-template"><main>
<a href="/shop/">Shop</a>
<a href="/product/widget/">Widget</a>
<a href="/product-category/tools/">Tools</a>
<a href="/cart/">Cart</a>
<a href="/checkout/">Checkout</a>
<a href="/my-account/">Account</a>
<a href="/about/">About</a>
<a href="/?s=shoe">Search</a>
<img src="/img/hero.jpg" alt="hero">
</main></body></html>
HTML;

        $shop = <<<'HTML'
<!doctype html><html><head><title>Shop</title></head>
<body class="archive post-type-archive-product woocommerce woocommerce-page">
<ul class="products"><li class="product"><a class="button add_to_cart_button" href="#">Add</a><span class="price">$10</span></li>
<li class="product"><span class="price">$12</span></li><li class="product"><span class="price">$14</span></li></ul>
</body></html>
HTML;

        $product = <<<'HTML'
<!doctype html><html><head><title>Widget</title></head>
<body class="single-product product woocommerce">
<div class="woocommerce-product-gallery"></div><h1 class="product_title">Widget</h1>
<form class="cart"><input class="qty" value="1"><button class="single_add_to_cart_button">Add to cart</button></form>
<div class="woocommerce-tabs"></div><div class="related products"></div>
</body></html>
HTML;

        $category = <<<'HTML'
<!doctype html><html><head><title>Tools</title></head>
<body class="archive tax-product_cat term-tools woocommerce woocommerce-page">
<h1 class="woocommerce-products-header__title">Tools</h1><div class="term-description">Tools category</div>
<ul class="products"><li class="product"><span class="price">$9</span></li><li class="product"><span class="price">$11</span></li></ul>
</body></html>
HTML;

        $about = <<<'HTML'
<!doctype html><html><head><title>About Us - Source Shop</title></head>
<body class="page"><main><article class="entry-content"><h1>About Us</h1>
<p>We are an authorized demo store used to validate the cloned theme layout, typography, spacing and trust content.</p>
<p>This paragraph is intentionally long enough for the sanitizer and content extractor to keep the main article.</p>
<script>alert(1)</script></article></main></body></html>
HTML;

        return [
            'https://source.example.com/' => $html($home),
            'https://source.example.com/shop/' => $html($shop),
            'https://source.example.com/product/widget/' => $html($product),
            'https://source.example.com/product-category/tools/' => $html($category),
            'https://source.example.com/cart/' => $html('<!doctype html><html><head><title>Cart</title></head><body class="woocommerce-cart woocommerce-page"><table class="shop_table cart"><tr><td class="cart_item"></td></tr></table></body></html>'),
            'https://source.example.com/checkout/' => $html('<!doctype html><html><head><title>Checkout</title></head><body class="woocommerce-checkout woocommerce-page"><form class="checkout"><input name="billing_first_name"></form></body></html>'),
            'https://source.example.com/my-account/' => $html('<!doctype html><html><head><title>Account</title></head><body class="woocommerce-account woocommerce-page"><nav class="woocommerce-MyAccount-navigation"></nav></body></html>'),
            'https://source.example.com/about/' => $html($about),
            'https://source.example.com/?s=shoe' => $html('<!doctype html><html><head><title>Search</title></head><body class="search search-results woocommerce-page"><h1>Search</h1></body></html>'),
            'https://source.example.com/assets/app.css' => [
                'status' => 200,
                'headers' => ['content-type' => 'text/css'],
                'body' => ':root{--color-primary:#334455} body{font-family:Inter, sans-serif} .button{background-color:#334455;border-radius:10px} .product{border:1px solid #dddddd} @media (max-width: 620px){.products{grid-template-columns:1fr}}',
            ],
            'https://source.example.com/img/hero.jpg' => [
                'status' => 200,
                'headers' => ['content-type' => 'image/jpeg'],
                'body' => 'fake-image-bytes',
            ],
        ];
    }
}

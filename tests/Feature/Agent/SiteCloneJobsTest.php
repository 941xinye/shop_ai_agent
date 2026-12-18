<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\DesignTokenExtractor;
use App\Agent\SiteClone\ProductExtractor;
use App\Agent\SiteClone\SafeUrlFetcher;
use App\Agent\SiteClone\SiteCloneAgent;
use App\Agent\SiteClone\SiteCloneCardBuilder;
use App\Agent\SiteClone\SiteCloneCrawler;
use App\Agent\SiteClone\WordPressPackageBuilder;
use App\Jobs\CrawlSiteCloneJob;
use App\Jobs\PackageSiteCloneJob;
use App\Jobs\PreflightSiteCloneJob;
use App\Models\SiteCloneRun;
use GuzzleHttp\Client;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\SiteClone\VerifiesWordPress;
use Tests\TestCase;

class SiteCloneJobsTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesWordPress;

    /** @var array<string, array{status: int, headers: array<string, string>, body: string}> */
    private array $pages = [];

    private ?Process $source = null;

    private array $requested = [];

    protected function tearDown(): void
    {
        $this->source?->stop();
        parent::tearDown();
    }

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
                $this->requested[] = $url;

                if ($this->source) {
                    $response = (new Client)->get('http://127.0.0.1:19875/'.hash('sha256', $url), [
                        'allow_redirects' => false, 'http_errors' => false, 'timeout' => 5, 'proxy' => '',
                    ]);

                    return ['status' => $response->getStatusCode(), 'headers' => ['content-type' => $response->getHeaderLine('Content-Type')], 'body' => (string) $response->getBody()];
                }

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
        if (getenv('SITE_CLONE_SCREENSHOTS')) {
            $this->assertNotEmpty(getenv('SITE_CLONE_WP_ARCHIVES'));
            $dir = Storage::disk('local')->path('controlled-source');
            mkdir($dir);
            file_put_contents($dir.'/pages.json', json_encode($this->pages, JSON_THROW_ON_ERROR));
            $this->source = new Process([PHP_BINARY, '-S', '127.0.0.1:19875', base_path('tests/Fixtures/SiteClone/source.php')], $dir);
            $this->source->disableOutput()->start();
            usleep(500000);
            $this->assertTrue($this->source->isRunning(), 'Cannot start controlled source on port 19875');
        }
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
        if ($this->source) {
            $this->source->stop();
            $this->assertSame($run->result['sha256'], hash_file('sha256', Storage::disk('local')->path($run->artifact_path)));
            $prefix = 'site-clone-'.$run->uuid.'/';
            $root = sys_get_temp_dir().'/clone-browser-'.Str::uuid();
            $keep = false;
            try {
                $this->verifyWordPress($root, getenv('SITE_CLONE_WP_ARCHIVES'),
                    $zip->getFromName($prefix.'theme/shop-agent-clone.zip'), $zip->getFromName($prefix.'content.xml'));
                if (getenv('SITE_CLONE_KEEP_PREVIEW') === '1') {
                    $this->assertTrue(copy(base_path('tests/Fixtures/SiteClone/router.php'), $root.'/router.php'));
                    $this->assertTrue(copy(Storage::disk('local')->path($run->artifact_path), $root.'/package.zip'));
                    $this->assertNotFalse(file_put_contents(getenv('SITE_CLONE_SCREENSHOTS').'/preview-dir.txt', $root));
                    $keep = true;
                }
            } finally {
                if (! $keep) {
                    (new Filesystem)->deleteDirectory($root);
                }
            }
        }
        $zip->close();
    }

    public function test_woocommerce_options_preserve_combinations_and_reject_incomplete_prices(): void
    {
        $extractor = app(ProductExtractor::class);
        $url = 'https://source.example.com/product/shirt/';
        $row = [
            'attributes' => ['attribute_pa_color' => 'blue', 'attribute_size' => 'XL'],
            'display_regular_price' => 35, 'display_price' => 25, 'is_in_stock' => true,
            'image' => ['full_src' => '/blue.png'], 'sku' => 'BLUE-XL',
        ];
        $html = static fn (array $rows) => '<h1>Shirt</h1><form data-product_variations="'.htmlspecialchars(json_encode($rows), ENT_QUOTES).'"></form>';
        $product = $extractor->extract($html([$row]), $url);
        $this->assertSame(['color' => ['blue'], 'size' => ['XL']], $product['attributes']);
        $this->assertSame('25', $product['variants'][0]['sale_price']);
        $this->assertSame('https://source.example.com/blue.png', $product['variants'][0]['images'][0]);
        $this->assertNull($extractor->extract($html([$row, $row]), $url));
        $this->assertNull($extractor->extract($html([['display_price' => 'ask'] + $row]), $url));
        $this->assertNull($extractor->extract($html([['attributes' => ['attribute_pa_color' => '']] + $row]), $url));
        $this->assertNull($extractor->extract('<h1>No price</h1>', $url));
    }

    public function test_source_catalog_replaces_samples_and_imports_as_drafts(): void
    {
        $base = 'https://source.example.com/';
        $this->pages[$base.'product/widget/']['body'] = <<<'HTML'
            <html><body><script type="application/ld+json">
            {"@graph":[{"@type":"ProductGroup","name":"Cup","sku":"CUP","category":"Kitchen",
              "description":"Ceramic cup","image":["/red.png","/blue.png"],"hasVariant":[
              {"sku":"CUP-R","color":"Red","image":"/red.png","offers":{"price":"19.50","priceCurrency":"USD","inventoryLevel":{"value":4}}},
              {"sku":"CUP-B","color":"Blue","offers":{"price":20,"priceCurrency":"USD","availability":"https://schema.org/OutOfStock"}}]}]}
            </script><h1>Cup</h1></body></html>
            HTML;
        $this->pages[$base.'product/bag/'] = $this->pages[$base.'product/widget/'];
        $this->pages[$base.'product/bag/']['body'] = <<<'HTML'
            <html><body><script type="application/ld+json">
            {"@type":"Product","name":"Bag","sku":"BAG","description":"Canvas [unsafe]","image":"/blue.png",
              "offers":{"priceCurrency":"USD","price":12,"priceSpecification":[{"price":16,"priceType":"https://schema.org/StrikethroughPrice"}]}}
            </script><h1>Bag</h1></body></html>
            HTML;
        foreach (['red', 'blue'] as $color) {
            $this->pages[$base.$color.'.png'] = ['status' => 200, 'headers' => ['content-type' => 'image/png'],
                'body' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=')];
        }
        $crawler = app(SiteCloneCrawler::class);
        $this->pages[$base.'shop/']['body'] .= '<a href="/product/bag/">Bag</a>';
        $plan = array_values(array_filter($crawler->preflight($base)['plan'], static fn ($item) => $item['type'] === 'product'));
        $this->assertTrue($plan[0]['migrate_product']);
        $this->assertSame($base.'product/bag/', $plan[1]['url']);
        $dir = Storage::disk('local')->path('catalog-work');
        $crawl = $crawler->crawl($plan, $dir, $base);
        $this->assertCount(2, $crawl['images']);
        $package = app(WordPressPackageBuilder::class)->build($this->makeRun('packaging'), $dir, $crawl, (new DesignTokenExtractor)->extract([]), $plan);
        $this->assertSame(2, $package['content']['source_products']);
        $this->assertSame(2, $package['content']['variants']);
        $this->assertSame(['USD'], $package['report']['currencies']);
        $xml = file_get_contents(dirname($package['theme']['zip'], 2).'/content.xml');
        $this->assertSame(2, substr_count($xml, '<wp:status><![CDATA[draft]]>'));
        $this->assertStringNotContainsString('sample-product', $xml);
        $this->assertStringContainsString('Ceramic cup', $xml);
        $this->assertStringNotContainsString('[unsafe]', $xml);
        if ($archives = getenv('SITE_CLONE_WP_ARCHIVES')) {
            $root = sys_get_temp_dir().'/clone-catalog-'.Str::uuid();
            try {
                $this->verifyWordPress($root, $archives, file_get_contents($package['theme']['zip']), $xml, true);
            } finally {
                (new Filesystem)->deleteDirectory($root);
            }
        }
    }

    public function test_browser_renders_bundle_and_api_without_direct_network_access(): void
    {
        $base = 'https://source.example.com/';
        $this->pages[$base]['body'] = '<body>Loading...<script src="/bundle.js"></script></body>';
        $this->pages[$base.'robots.txt'] = ['status' => 200, 'headers' => ['content-type' => 'text/plain'], 'body' => "User-agent: *\nDisallow: /private"];
        $this->pages[$base.'redirect'] = ['status' => 302, 'headers' => ['location' => 'https://other.example.com/data'], 'body' => ''];
        $this->pages[$base.'bundle.js'] = ['status' => 200, 'headers' => ['content-type' => 'application/javascript'], 'body' => <<<'JS'
            fetch('/private');
            fetch('/redirect');
            fetch('/write', {method:'POST'});
            fetch('https://other.example.com/data');
            fetch('/data').then(r => r.json()).then(data => {
                document.title = data.title;
                document.body.innerHTML = '<a href="/product/cup/">Cup</a>';
            });
            JS];
        $this->pages[$base.'data'] = ['status' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => '{"title":"Dynamic Store"}'];
        $crawler = app(SiteCloneCrawler::class);
        $plan = $crawler->preflight($base);
        $this->assertSame('Dynamic Store', $plan['home']['title']);
        $this->assertContains($base.'product/cup/', array_column($plan['plan'], 'url'));
        $dir = Storage::disk('local')->path('render');
        $result = $crawler->crawl([['url' => $base, 'type' => 'home']], $dir, $base);
        $this->assertStringContainsString('Cup', file_get_contents($dir.'/'.$result['pages'][0]['file']));
        $this->assertNotContains($base.'private', $this->requested);
        $this->assertContains($base.'redirect', $this->requested);
        $this->assertNotContains($base.'write', $this->requested);
        $this->assertNotContains('https://other.example.com/data', $this->requested);
    }

    public function test_dynamic_home_explains_why_the_plan_cannot_be_generated(): void
    {
        config(['site_clone.browser.mode' => 'off']);
        $run = $this->makeRun('preflighting');
        $this->pages[$run->source_url]['body'] = '<html><head><title>Store</title></head><body><div id="app">加载中...</div><noscript>Enable scripts</noscript><script src="/bundle.js"></script></body></html>';
        app()->call([new PreflightSiteCloneJob($run->uuid), 'handle']);
        $this->assertSame('failed', $run->refresh()->status);
        $this->assertStringContainsString('静态导出地址', $run->last_error);
        $this->assertNull($run->plan_hash);
    }

    public function test_static_content_and_lazy_bitmap_survive_but_shell_and_fake_images_are_skipped(): void
    {
        $base = 'https://source.example.com/';
        $this->pages[$base]['body'] = '<html><body><p>Store</p><script src="/app.js"></script><img data-lazy-src="/img/store" src="/img/hero.jpg"></body></html>';
        $this->pages[$base.'about/']['body'] = '<div id="root"></div><script src="/app.js"></script>';
        $this->pages[$base.'img/store'] = ['status' => 200, 'headers' => ['content-type' => 'image/png'],
            'body' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=')];
        $result = app(SiteCloneCrawler::class)->crawl([
            ['url' => $base, 'type' => 'home'], ['url' => $base.'about/', 'type' => 'content'],
        ], Storage::disk('local')->path('sample'), $base);
        $this->assertSame(['home'], array_column($result['pages'], 'type'));
        $this->assertSame([$base.'img/store'], array_column($result['images'], 'url'));
        $this->assertStringEndsWith('.png', $result['images'][0]['file']);
        $this->assertStringContainsString('JavaScript', implode("\n", $result['warnings']));
        $this->assertStringContainsString('无效', implode("\n", $result['warnings']));
    }

    public function test_late_preflight_failure_preserves_the_confirmation_plan(): void
    {
        $run = $this->makeRun('preflighting');
        $job = new PreflightSiteCloneJob($run->uuid);
        app()->call([$job, 'handle']);
        $hash = $run->refresh()->plan_hash;
        $job->failed(new \RuntimeException('late failure'));
        $this->assertSame('awaiting_confirmation', $run->refresh()->status);
        $this->assertNotNull($hash);
        $this->assertSame($hash, $run->plan_hash);
    }

    public function test_duplicate_preflight_and_package_jobs_cannot_enter_the_same_stage(): void
    {
        foreach ([PreflightSiteCloneJob::class, PackageSiteCloneJob::class] as $class) {
            $job = new $class('first');
            $entered = [];
            $job->middleware()[0]->handle($job, function () use ($class, &$entered) {
                foreach (['first', 'second'] as $id) {
                    $other = new $class($id);
                    $other->middleware()[0]->handle($other, function () use (&$entered, $id) {
                        $entered[] = $id;
                    });
                }
            });
            $this->assertSame(['second'], $entered);
        }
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

<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\CloneSanitizer;
use App\Agent\SiteClone\DesignTokenExtractor;
use App\Agent\SiteClone\WooCommerceThemeBuilder;
use App\Agent\SiteClone\WordPressPackageBuilder;
use App\Agent\SiteClone\WxrContentBuilder;
use App\Models\SiteCloneRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SiteClonePackageTest extends TestCase
{
    use RefreshDatabase;

    private string $work;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->work = sys_get_temp_dir().'/sa-package-test-'.uniqid();

        foreach (['pages', 'assets/css', 'assets/images'] as $dir) {
            mkdir($this->work.'/'.$dir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->work);

        parent::tearDown();
    }

    public function test_design_tokens_are_extracted_from_css(): void
    {
        $tokens = (new DesignTokenExtractor)->extract([$this->css()]);

        $this->assertSame('#334455', $tokens['colors']['primary']);
        $this->assertSame('#f5f5f5', $tokens['colors']['background']);
        $this->assertSame('Inter,sans-serif', $tokens['fonts']['body']['family']);
        $this->assertSame('10px', $tokens['shape']['radius']);
        $this->assertSame(620, $tokens['breakpoints']['mobile']);
        $this->assertContains('layout.container_width', $tokens['inferred']);
        $this->assertNotEmpty($tokens['palette']);
    }

    public function test_package_contains_theme_content_manifest_report_and_importer_notes(): void
    {
        $this->writeFixtures();
        $tokens = (new DesignTokenExtractor)->extract([$this->css()]);

        $run = SiteCloneRun::create([
            'uuid' => '22222222-2222-4222-8222-222222222222',
            'session_id' => 's',
            'user_id' => 'ou_user',
            'chat_id' => 'c',
            'environment' => 'test',
            'site_id' => 'local',
            'source_url' => 'https://source.example.com/',
            'status' => 'packaging',
            'parameters' => ['include_sample_products' => true],
        ]);

        $builder = new WordPressPackageBuilder(
            new WooCommerceThemeBuilder,
            new WxrContentBuilder,
            new CloneSanitizer,
        );

        $package = $builder->build($run, $this->work, $this->crawlFixture(), $tokens, $this->planFixture());

        $this->assertFileExists($package['absolute_path']);
        $this->assertSame(hash_file('sha256', $package['absolute_path']), $package['sha256']);
        $this->assertSame(8, $package['content']['products']);
        $this->assertGreaterThanOrEqual(1, $package['content']['pages']);
        $this->assertGreaterThanOrEqual(1, $package['content']['categories']);

        $manifest = $package['manifest'];
        $this->assertSame(1, $manifest['schema_version']);
        $this->assertSame($run->uuid, $manifest['run_id']);
        $this->assertNotEmpty($manifest['files_sha256']['content.xml']);
        $this->assertNotEmpty($manifest['files_sha256']['report.json']);
        $this->assertSame(2, count($manifest['assets']));

        $report = $package['report'];
        $this->assertCount(3, $report['template_overrides']);
        $this->assertTrue($report['mobile_review_required']);
        $this->assertContains('layout.container_width', $report['tokens_inferred']);
        $this->assertNotEmpty($report['preserved_features']);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($package['absolute_path']));
        $prefix = 'site-clone-'.$run->uuid.'/';

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $this->assertStringStartsWith($prefix, $name);
            $this->assertStringNotContainsString('..', $name);
        }

        $contentXml = (string) $zip->getFromName($prefix.'content.xml');
        $themeZip = (string) $zip->getFromName($prefix.'theme/shop-agent-clone.zip');
        $import = (string) $zip->getFromName($prefix.'IMPORT.txt');
        $zip->close();

        $this->assertStringContainsString('<wp:wxr_version>1.2</wp:wxr_version>', $contentXml);
        $this->assertStringContainsString('关于我们', $contentXml);
        $this->assertStringContainsString('示例商品', $contentXml);

        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML($contentXml));

        $theme = new \ZipArchive;
        $this->assertTrue($theme->open($package['theme']['zip']));
        $this->assertSame(hash_file('sha256', $package['theme']['zip']), hash('sha256', $themeZip));
        for ($i = 0; $i < $theme->numFiles; $i++) {
            $entry = $theme->getNameIndex($i);
            if (str_ends_with($entry, '.php')) {
                $this->assertNotEmpty(token_get_all($theme->getFromIndex($i), TOKEN_PARSE), $entry);
            }
        }
        $this->assertNotFalse($theme->locateName('shop-agent-clone/assets/css/woocommerce.css'));
        $this->assertNotFalse($theme->locateName('shop-agent-clone/woocommerce/content-product.php'));
        $theme->close();

        $this->assertNotSame('', $themeZip);
        $this->assertStringContainsString('安装顺序', $import);
        $this->assertStringContainsString('Shop、Cart、Checkout、My Account', $import);
        $this->assertNotEmpty($package['theme']['images']);
        if ($archives = getenv('SITE_CLONE_WP_ARCHIVES')) {
            $this->verifyWordPress($archives, $themeZip, $contentXml);
        }
    }

    private function verifyWordPress(string $archives, string $theme, string $content): void
    {
        $root = $this->work.'/smoke';
        mkdir($root);
        file_put_contents($root.'/theme.zip', $theme);
        file_put_contents($root.'/content.xml', $content);
        $wp = $root.'/wordpress';
        $plugins = $wp.'/wp-content/plugins';
        foreach ([
            $archives.'/latest.zip' => $root,
            $archives.'/woocommerce.zip' => $plugins,
            $archives.'/wordpress-importer.zip' => $plugins,
            $archives.'/sqlite-database-integration.zip' => $plugins,
            $root.'/theme.zip' => $wp.'/wp-content/themes',
        ] as $path => $destination) {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path), $path);
            $this->assertTrue($zip->extractTo($destination));
            $zip->close();
        }
        $this->assertTrue(copy($plugins.'/sqlite-database-integration/db.copy', $wp.'/wp-content/db.php'));
        $this->assertTrue(copy(base_path('tests/Fixtures/SiteClone/wp-config.php'), $wp.'/wp-config.php'));
        foreach (['install', 'activate', 'import', 'home', 'shop', 'detail', 'cart', 'checkout', 'myaccount'] as $phase) {
            $process = new Process([
                PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Fixtures/SiteClone/smoke.php'), $phase,
            ], $root);
            $process->setTimeout(120)->mustRun();
            $this->assertStringContainsString("PASS $phase", $process->getOutput(), $process->getErrorOutput());
        }
    }

    public function test_content_page_is_sanitized_before_import(): void
    {
        $this->writeFixtures();
        $tokens = (new DesignTokenExtractor)->extract([$this->css()]);

        $run = SiteCloneRun::create([
            'uuid' => '33333333-3333-4333-8333-333333333333',
            'session_id' => 's',
            'user_id' => 'ou_user',
            'chat_id' => 'c',
            'environment' => 'test',
            'source_url' => 'https://source.example.com/',
            'status' => 'packaging',
            'parameters' => ['include_sample_products' => false],
        ]);

        $package = (new WordPressPackageBuilder(
            new WooCommerceThemeBuilder,
            new WxrContentBuilder,
            new CloneSanitizer,
        ))->build($run, $this->work, $this->crawlFixture(), $tokens, $this->planFixture());

        $zip = new \ZipArchive;
        $zip->open($package['absolute_path']);
        $contentXml = (string) $zip->getFromName('site-clone-'.$run->uuid.'/content.xml');
        $zip->close();

        $this->assertStringNotContainsString('<script', $contentXml);
        $this->assertStringNotContainsString('javascript:', $contentXml);
        $this->assertSame(0, $package['content']['products']);
    }

    private function css(): string
    {
        return <<<'CSS'
:root { --color-primary: #334455; --color-background: #f5f5f5; --color-text: #222222; }
body { font-family: Inter, sans-serif; font-size: 16px; color: #222222; background: #f5f5f5; }
h1 { font-size: 40px; font-weight: 700; }
.button { background-color: #334455; border-radius: 10px; padding: 12px 24px; }
.product { border: 1px solid #dddddd; padding: 18px; }
.price ins { color: #cc0000; }
@media (max-width: 620px) { .products { grid-template-columns: 1fr; } }
@media (max-width: 1000px) { .products { grid-template-columns: repeat(2, 1fr); } }
CSS;
    }

    private function writeFixtures(): void
    {
        file_put_contents($this->work.'/pages/01-home.html', '<html><body class="home woocommerce"><a href="/about/">About</a></body></html>');
        file_put_contents($this->work.'/pages/02-category.html', '<html><head><title>Tools - Source Shop</title></head><body class="archive"><h1>Tools</h1><p>Tools description</p></body></html>');
        file_put_contents($this->work.'/pages/03-about.html', <<<'HTML'
<html><head><title>关于我们 - Source Shop</title></head><body><main><article class="entry-content">
<h1>关于我们</h1>
<p>这是一段足够长的内容，用来验证内容提取、清理与 WXR 导入；脚本与危险链接必须被移除。</p>
<p><a href="javascript:alert(1)">危险链接</a><script>alert(1)</script></p>
</article></main></body></html>
HTML);
        file_put_contents($this->work.'/assets/css/app.css', $this->css());
        file_put_contents($this->work.'/assets/images/hero.jpg', 'fake-image');
    }

    /**
     * @return array<string, mixed>
     */
    private function crawlFixture(): array
    {
        return [
            'pages' => [
                ['url' => 'https://source.example.com/', 'type' => 'home', 'detected_type' => 'home', 'confidence' => 0.95, 'reason' => '首页', 'title' => 'Source Shop', 'file' => 'pages/01-home.html', 'bytes' => 100],
                ['url' => 'https://source.example.com/product-category/tools/', 'type' => 'category', 'detected_type' => 'category', 'confidence' => 0.95, 'reason' => '分类', 'title' => 'Tools - Source Shop', 'file' => 'pages/02-category.html', 'bytes' => 100],
                ['url' => 'https://source.example.com/about/', 'type' => 'content', 'detected_type' => 'content', 'confidence' => 0.65, 'reason' => '内容页', 'title' => '关于我们 - Source Shop', 'file' => 'pages/03-about.html', 'bytes' => 100],
            ],
            'css' => [['url' => 'https://source.example.com/assets/app.css', 'file' => 'assets/css/app.css', 'bytes' => 200]],
            'images' => [['url' => 'https://source.example.com/hero.jpg', 'file' => 'assets/images/hero.jpg', 'bytes' => 11]],
            'warnings' => [],
            'bytes' => 411,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function planFixture(): array
    {
        return [
            ['url' => 'https://source.example.com/', 'type' => 'home', 'confidence' => 0.95, 'reason' => '首页'],
            ['url' => 'https://source.example.com/product-category/tools/', 'type' => 'category', 'confidence' => 0.95, 'reason' => '分类'],
            ['url' => 'https://source.example.com/about/', 'type' => 'content', 'confidence' => 0.65, 'reason' => '内容页'],
        ];
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($dir);
    }
}

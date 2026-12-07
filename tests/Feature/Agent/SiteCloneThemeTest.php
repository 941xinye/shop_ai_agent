<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\DesignTokenExtractor;
use App\Agent\SiteClone\WooCommerceThemeBuilder;
use Tests\TestCase;

class SiteCloneThemeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/sa-theme-test-'.uniqid();
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_theme_contains_required_files_and_only_three_woocommerce_overrides(): void
    {
        $theme = $this->buildTheme();
        $themeDir = $theme['directory'];

        foreach ([
            'style.css', 'functions.php', 'header.php', 'footer.php', 'index.php', 'front-page.php',
            'page.php', 'search.php', 'searchform.php', 'sidebar-shop.php',
            'inc/woocommerce.php', 'inc/category-banners.php', 'inc/template-functions.php',
            'assets/css/tokens.css', 'assets/css/base.css', 'assets/css/woocommerce.css',
            'assets/css/blocks-compat.css', 'assets/css/responsive.css',
        ] as $file) {
            $this->assertFileExists($themeDir.'/'.$file, $file);
        }

        $overrides = glob($themeDir.'/woocommerce/*.php') ?: [];
        sort($overrides);
        $this->assertSame([
            'archive-product.php',
            'content-product.php',
            'content-single-product.php',
        ], array_map('basename', $overrides));

        $this->assertDirectoryDoesNotExist($themeDir.'/woocommerce/cart');
        $this->assertDirectoryDoesNotExist($themeDir.'/woocommerce/checkout');
        $this->assertDirectoryDoesNotExist($themeDir.'/woocommerce/myaccount');

        $this->assertFileExists($theme['zip']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($theme['zip']));
        $this->assertNotFalse($zip->locateName('demo-theme/style.css'));
        $this->assertNotFalse($zip->locateName('demo-theme/woocommerce/archive-product.php'));
        $this->assertFalse($zip->locateName('../evil.txt'));
        $zip->close();
    }

    public function test_theme_declares_woocommerce_support_and_does_not_remove_core_scripts(): void
    {
        $theme = $this->buildTheme();
        $functions = (string) file_get_contents($theme['directory'].'/functions.php');
        $inc = (string) file_get_contents($theme['directory'].'/inc/woocommerce.php');

        $this->assertStringContainsString("add_theme_support('woocommerce')", $functions);
        $this->assertStringContainsString('woocommerce-general', $functions);
        $this->assertStringNotContainsString('wp_dequeue_script', $functions.$inc);
        $this->assertStringNotContainsString('wp_deregister_script', $functions.$inc);
        $this->assertStringContainsString('woocommerce_product_loop_start', $inc);
        $this->assertStringContainsString('woocommerce_after_single_product_summary', $inc.$functions.$this->readTemplates($theme['directory']));
    }

    public function test_css_covers_classic_and_block_selectors_with_responsive_breakpoints(): void
    {
        $theme = $this->buildTheme();
        $css = (string) file_get_contents($theme['directory'].'/assets/css/woocommerce.css');
        $blocks = (string) file_get_contents($theme['directory'].'/assets/css/blocks-compat.css');
        $responsive = (string) file_get_contents($theme['directory'].'/assets/css/responsive.css');

        foreach ([
            '.woocommerce ul.products li.product',
            'li.product:hover',
            '.woocommerce a.button',
            '.single_add_to_cart_button',
            '.checkout-button',
            '.woocommerce table.shop_table',
            '.woocommerce form .form-row input',
            '.woocommerce-products-header',
            '.term-description',
            '.woocommerce-cart',
            '.woocommerce-checkout',
            '.woocommerce-account',
            '.price ins',
        ] as $selector) {
            $this->assertStringContainsString($selector, $css, $selector);
        }

        $this->assertStringContainsString('.wc-block-cart', $blocks);
        $this->assertStringContainsString('.wc-block-checkout', $blocks);
        $this->assertStringContainsString('@media (max-width: 620px)', $responsive);
        $this->assertStringContainsString('@media (max-width: 1000px)', $responsive);
    }

    public function test_templates_keep_woocommerce_hooks_and_version_comments(): void
    {
        $theme = $this->buildTheme();
        $archive = (string) file_get_contents($theme['directory'].'/woocommerce/archive-product.php');
        $card = (string) file_get_contents($theme['directory'].'/woocommerce/content-product.php');
        $single = (string) file_get_contents($theme['directory'].'/woocommerce/content-single-product.php');

        foreach ([$archive, $card, $single] as $template) {
            $this->assertStringContainsString('@version 9.4.0', $template);
        }

        $this->assertStringContainsString("do_action('woocommerce_before_shop_loop')", $archive);
        $this->assertStringContainsString("woocommerce_product_loop_start()", $archive);
        $this->assertStringContainsString("do_action('woocommerce_after_shop_loop_item')", $card);
        $this->assertStringContainsString("do_action('woocommerce_single_product_summary')", $single);
        $this->assertStringContainsString("do_action('woocommerce_after_single_product_summary')", $single);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTheme(): array
    {
        $tokens = (new DesignTokenExtractor())->extract([<<<'CSS'
:root { --color-primary: #334455; }
body { font-family: Inter, sans-serif; font-size: 16px; color: #222; background: #fff; }
.button { background-color: #334455; border-radius: 10px; padding: 14px 26px; }
.product { border: 1px solid #ddd; padding: 18px; }
@media (max-width: 620px) { .products { grid-template-columns: 1fr; } }
@media (max-width: 1000px) { .products { grid-template-columns: repeat(2, 1fr); } }
CSS]);

        return (new WooCommerceThemeBuilder())->build($tokens, [], [
            'slug' => 'demo-theme',
            'name' => 'Demo Theme',
            'tokens_css' => (new DesignTokenExtractor())->cssVariables($tokens),
        ], $this->dir);
    }

    private function readTemplates(string $dir): string
    {
        $content = '';

        foreach (glob($dir.'/woocommerce/*.php') ?: [] as $file) {
            $content .= (string) file_get_contents($file);
        }

        return $content;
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

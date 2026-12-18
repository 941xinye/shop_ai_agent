<?php

namespace App\Agent\SiteClone;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * 生成可上传安装的 WooCommerce classic 主题。
 *
 * 仅覆盖 archive-product、content-product、content-single-product 三个模板；
 * Cart / Checkout / My Account 只提供 CSS，不覆盖任何 PHP 模板。
 */
class WooCommerceThemeBuilder
{
    public const WOOCOMMERCE_BASELINE = '9.4.0';

    /**
     * @param  array<string, mixed>  $tokens
     * @param  array<string, mixed>  $assets
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function build(array $tokens, array $assets, array $options, string $outputDir): array
    {
        $slug = (string) ($options['slug'] ?? config('site_clone.theme.slug', 'shop-agent-clone'));
        $name = (string) ($options['name'] ?? config('site_clone.theme.name', 'Shop Agent Clone'));
        $version = (string) config('site_clone.generator_version', '1.0.0');
        $themeDir = rtrim($outputDir, '/\\').'/'.$slug;

        $this->put($themeDir.'/style.css', $this->styleCss($name, $slug, $version));
        $this->put($themeDir.'/functions.php', $this->functionsPhp($slug, $version));
        $this->put($themeDir.'/header.php', $this->headerPhp());
        $this->put($themeDir.'/footer.php', $this->footerPhp());
        $this->put($themeDir.'/index.php', $this->indexPhp());
        $this->put($themeDir.'/front-page.php', $this->frontPagePhp());
        $this->put($themeDir.'/page.php', $this->pagePhp());
        $this->put($themeDir.'/search.php', $this->searchPhp());
        $this->put($themeDir.'/searchform.php', $this->searchFormPhp());
        $this->put($themeDir.'/sidebar-shop.php', $this->sidebarPhp());
        $this->put($themeDir.'/inc/woocommerce.php', $this->woocommerceInc());
        $this->put($themeDir.'/inc/template-functions.php', $this->templateFunctionsInc());
        $this->put($themeDir.'/inc/category-banners.php', $this->categoryBannersInc((array) ($options['category_banners'] ?? [])));
        $this->put($themeDir.'/woocommerce/archive-product.php', $this->archiveProductTemplate());
        $this->put($themeDir.'/woocommerce/content-product.php', $this->contentProductTemplate());
        $this->put($themeDir.'/woocommerce/content-single-product.php', $this->contentSingleProductTemplate());

        $tokensCss = (string) ($options['tokens_css'] ?? (new DesignTokenExtractor)->cssVariables($tokens));
        $this->put($themeDir.'/assets/css/tokens.css', $tokensCss);
        $this->put($themeDir.'/assets/css/base.css', $this->baseCss());
        $this->put($themeDir.'/assets/css/woocommerce.css', $this->woocommerceCss());
        $this->put($themeDir.'/assets/css/blocks-compat.css', $this->blocksCompatCss());
        $copiedImages = $this->copyImages($themeDir, (array) ($assets['images'] ?? []), (string) ($assets['work_dir'] ?? ''));
        $catalog = [];
        foreach ($options['products'] ?? [] as $product) {
            if (! isset($product['catalog_key'])) {
                continue;
            }
            $localImages = static fn (array $urls): array => array_values(array_filter(array_map(static fn ($url) => $copiedImages[$url] ?? null, $urls)));
            $product['images'] = $localImages($product['images']);
            foreach ($product['variants'] as $index => $variant) {
                $product['variants'][$index]['images'] = $localImages($variant['images']);
            }
            $catalog[$product['catalog_key']] = $product;
        }
        if ($catalog) {
            $data = var_export($catalog, true);
            $this->put($themeDir.'/inc/catalog.php', "<?php\ndefined('ABSPATH') || exit;\nreturn ".$data.";\n");
            $this->put($themeDir.'/inc/catalog-import.php', file_get_contents(resource_path('site-clone/catalog-import.php')));
        }
        $layout = $options['layout'] ?? [];
        $storefront = new StorefrontLayout;
        $content = $storefront->content($layout, $options['destinations'] ?? []);
        $this->put($themeDir.'/inc/storefront.json', json_encode($content, JSON_THROW_ON_ERROR | JSON_HEX_TAG));
        $this->put($themeDir.'/assets/css/responsive.css', $this->responsiveCss($tokens).$storefront->css($layout, $copiedImages));
        $this->sampleImages($themeDir);

        $zipPath = rtrim($outputDir, '/\\').'/'.$slug.'.zip';
        $files = $this->zipDirectory($themeDir, $zipPath);

        return [
            'slug' => $slug,
            'name' => $name,
            'version' => $version,
            'directory' => $themeDir,
            'zip' => $zipPath,
            'sha256' => hash_file('sha256', $zipPath) ?: '',
            'size' => filesize($zipPath) ?: 0,
            'files' => $this->relativeFiles($themeDir, $files),
            'images' => array_values($copiedImages),
            'layout_regions' => array_map('array_keys', $layout),
            'woocommerce_baseline' => self::WOOCOMMERCE_BASELINE,
            'templates' => [
                'woocommerce/archive-product.php',
                'woocommerce/content-product.php',
                'woocommerce/content-single-product.php',
            ],
        ];
    }

    private function styleCss(string $name, string $slug, string $version): string
    {
        return <<<CSS
/*
Theme Name: {$name}
Theme URI: https://example.com/{$slug}
Author: Shop Agent
Description: 由一键仿站生成，支持布局复刻和采样商品导入。Cart、Checkout、My Account 使用 WooCommerce 原生短代码与表单。
Version: {$version}
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 7.4
License: GNU General Public License v2 or later
Text Domain: {$slug}
WC requires at least: 8.0
WC tested up to: 9.4
*/
CSS;
    }

    private function functionsPhp(string $slug, string $version): string
    {
        $textDomain = $slug;

        $php = <<<'PHP'
<?php
/**
 * 主题入口：加载资源、菜单、侧边栏与 WooCommerce 支持。
 *
 * @package ShopAgentClone
 */

if (! defined('ABSPATH')) {
    exit;
}

define('SA_CLONE_VERSION', '__VERSION__');
define('SA_CLONE_TEXT_DOMAIN', '__TEXT_DOMAIN__');

require_once get_template_directory().'/inc/template-functions.php';
require_once get_template_directory().'/inc/category-banners.php';
require_once get_template_directory().'/inc/woocommerce.php';
if (is_file(get_template_directory().'/inc/catalog-import.php')) {
    require_once get_template_directory().'/inc/catalog-import.php';
}

function sa_clone_setup(): void
{
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('custom-logo');
    add_theme_support('automatic-feed-links');
    add_theme_support('html5', ['search-form', 'comment-form', 'comment-list', 'gallery', 'caption', 'style', 'script']);
    add_theme_support('woocommerce');

    register_nav_menus([
        'primary' => '主导航',
        'footer' => '页脚导航',
    ]);
}
add_action('after_setup_theme', 'sa_clone_setup');

function sa_clone_assets(): void
{
    $uri = get_template_directory_uri();

    wp_enqueue_style('sa-tokens', $uri.'/assets/css/tokens.css', [], SA_CLONE_VERSION);
    wp_enqueue_style('sa-base', $uri.'/assets/css/base.css', ['sa-tokens'], SA_CLONE_VERSION);

    // 依赖 woocommerce-general，确保覆盖层在 WooCommerce 核心样式之后加载；未启用 WooCommerce 时不影响基础样式。
    $woocommerceDeps = class_exists('WooCommerce') ? ['sa-base', 'woocommerce-general'] : ['sa-base'];
    wp_enqueue_style('sa-woocommerce', $uri.'/assets/css/woocommerce.css', $woocommerceDeps, SA_CLONE_VERSION);
    wp_enqueue_style('sa-blocks', $uri.'/assets/css/blocks-compat.css', ['sa-woocommerce'], SA_CLONE_VERSION);
    wp_enqueue_style('sa-responsive', $uri.'/assets/css/responsive.css', ['sa-woocommerce', 'sa-blocks'], (string) filemtime(get_template_directory().'/assets/css/responsive.css'));
}
add_action('wp_enqueue_scripts', 'sa_clone_assets', 20);

function sa_clone_widgets(): void
{
    register_sidebar([
        'name' => 'Shop 筛选栏',
        'id' => 'shop-filters',
        'description' => '放置 WooCommerce 价格筛选、属性筛选等小工具。',
        'before_widget' => '<section id="%1$s" class="widget %2$s">',
        'after_widget' => '</section>',
        'before_title' => '<h2 class="widget-title">',
        'after_title' => '</h2>',
    ]);

    register_sidebar([
        'name' => '页脚',
        'id' => 'footer-widgets',
        'before_widget' => '<section id="%1$s" class="widget %2$s">',
        'after_widget' => '</section>',
        'before_title' => '<h2 class="widget-title">',
        'after_title' => '</h2>',
    ]);
}
add_action('widgets_init', 'sa_clone_widgets');

function sa_clone_body_classes(array $classes): array
{
    $classes[] = 'sa-clone-theme';

    return $classes;
}
add_filter('body_class', 'sa_clone_body_classes');
PHP;

        return str_replace(['__VERSION__', '__TEXT_DOMAIN__'], [$version, $textDomain], $php);
    }

    private function headerPhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 主题页头。
 *
 * @package ShopAgentClone
 */
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link screen-reader-text" href="#content">跳到内容</a>
<header class="sa-site-header">
    <div class="sa-container sa-header-inner">
        <div class="sa-site-branding">
            <?php if (has_custom_logo()) : ?>
                <?php the_custom_logo(); ?>
            <?php else : ?>
                <a class="sa-site-title" href="<?php echo esc_url(home_url('/')); ?>"><?php bloginfo('name'); ?></a>
            <?php endif; ?>
        </div>
        <nav class="sa-primary-nav" aria-label="主导航">
            <?php
            if (! has_nav_menu('primary')) {
                sa_clone_menu('header');
            } else {
                wp_nav_menu([
                    'theme_location' => 'primary',
                    'container' => false,
                    'fallback_cb' => false,
                    'depth' => 2,
                ]);
            }
            ?>
        </nav>
        <div class="sa-header-actions">
            <?php if (class_exists('WooCommerce')) : ?>
                <a class="sa-cart-link" href="<?php echo esc_url(wc_get_cart_url()); ?>">
                    购物车
                    <span class="sa-cart-count"><?php echo esc_html((string) (WC()->cart ? WC()->cart->get_cart_contents_count() : 0)); ?></span>
                </a>
                <a class="sa-account-link" href="<?php echo esc_url(wc_get_page_permalink('myaccount')); ?>">我的账户</a>
            <?php endif; ?>
        </div>
    </div>
</header>
<main id="content" class="sa-site-main">
PHP;
    }

    private function footerPhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 主题页脚。
 *
 * @package ShopAgentClone
 */
?>
</main>
<footer class="sa-site-footer">
    <div class="sa-container sa-footer-inner">
        <?php if (is_active_sidebar('footer-widgets')) : ?>
            <div class="sa-footer-widgets"><?php dynamic_sidebar('footer-widgets'); ?></div>
        <?php endif; ?>
        <nav class="sa-footer-nav" aria-label="页脚导航">
            <?php if (has_nav_menu('footer')) : ?>
                <?php wp_nav_menu(['theme_location' => 'footer', 'container' => false, 'fallback_cb' => false, 'depth' => 1]); ?>
            <?php else : ?>
                <?php sa_clone_menu('footer'); ?>
            <?php endif; ?>
        </nav>
        <p class="sa-footer-note">
            <?php echo esc_html(date_i18n('Y')); ?> <?php bloginfo('name'); ?>。
        </p>
    </div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
PHP;
    }

    private function indexPhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 默认模板。
 *
 * @package ShopAgentClone
 */
get_header();
?>
<div class="sa-container sa-content-layout">
    <?php if (have_posts()) : ?>
        <?php while (have_posts()) : the_post(); ?>
            <article id="post-<?php the_ID(); ?>" <?php post_class('sa-post-card'); ?>>
                <h1 class="entry-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h1>
                <div class="entry-content"><?php the_excerpt(); ?></div>
            </article>
        <?php endwhile; ?>
        <?php the_posts_pagination(); ?>
    <?php else : ?>
        <p>没有找到内容。</p>
    <?php endif; ?>
</div>
<?php get_footer(); ?>
PHP;
    }

    private function frontPagePhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 首页：还原源站的首屏层级、分类入口与商品网格。
 *
 * @package ShopAgentClone
 */
get_header();
?>
<section class="sa-hero">
    <?php $hero = sa_clone_storefront(); ?>
    <div class="sa-container sa-hero-inner">
        <div class="sa-hero-copy">
            <p class="sa-eyebrow"><?php bloginfo('name'); ?></p>
            <h1><?php echo esc_html(($hero['title'] ?? '') ?: (get_bloginfo('description') ?: '精选好物，轻松选购')); ?></h1>
            <?php if (! empty($hero['description'])) : ?>
                <p><?php echo esc_html($hero['description']); ?></p>
            <?php endif; ?>
            <div class="sa-hero-actions">
                <?php if (class_exists('WooCommerce')) : ?>
                    <a class="button sa-button-primary" href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>"><?php echo esc_html(($hero['action'] ?? '') ?: '开始选购'); ?></a>
                <?php endif; ?>
                <a class="button sa-button-ghost" href="#featured">查看推荐</a>
            </div>
        </div>
    </div>
</section>

<div class="sa-container sa-home-sections">
    <?php if (shortcode_exists('product_categories')) : ?>
        <section class="sa-home-section sa-categories">
            <h2 class="sa-section-title">商品分类</h2>
            <?php echo do_shortcode('[product_categories number="6" columns="6" hide_empty="0"]'); ?>
        </section>
    <?php endif; ?>

    <section id="featured" class="sa-home-section">
        <h2 class="sa-section-title">推荐商品</h2>
        <?php if (shortcode_exists('products')) : ?>
            <?php echo do_shortcode('[products limit="8" columns="4" orderby="date" order="DESC"]'); ?>
        <?php else : ?>
            <p>安装并启用 WooCommerce 后，这里会显示商品网格。</p>
        <?php endif; ?>
    </section>

    <section class="sa-trust-grid">
        <div class="sa-trust-item"><h3>正品保障</h3><p>保留源站的信息层级，内容可在后台继续编辑。</p></div>
        <div class="sa-trust-item"><h3>快速配送</h3><p>配送方式与运费在 WooCommerce 设置中配置。</p></div>
        <div class="sa-trust-item"><h3>安全支付</h3><p>结账支付由 WooCommerce 支付网关原生处理。</p></div>
    </section>
</div>
<?php get_footer(); ?>
PHP;
    }

    private function pagePhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 静态页面模板。
 *
 * @package ShopAgentClone
 */
get_header();
?>
<div class="sa-container sa-content-layout">
    <?php while (have_posts()) : the_post(); ?>
        <article id="post-<?php the_ID(); ?>" <?php post_class('sa-page'); ?>>
            <h1 class="entry-title"><?php the_title(); ?></h1>
            <div class="entry-content"><?php the_content(); ?></div>
        </article>
    <?php endwhile; ?>
</div>
<?php get_footer(); ?>
PHP;
    }

    private function searchPhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 搜索结果模板；商品搜索仍由 WooCommerce 归档模板接管。
 *
 * @package ShopAgentClone
 */
get_header();
?>
<div class="sa-container sa-content-layout">
    <header class="page-header">
        <h1 class="page-title">搜索结果：<?php echo esc_html(get_search_query()); ?></h1>
        <?php get_search_form(); ?>
    </header>
    <?php if (have_posts()) : ?>
        <div class="sa-search-results">
            <?php while (have_posts()) : the_post(); ?>
                <article <?php post_class('sa-search-result'); ?>>
                    <h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
                    <div><?php the_excerpt(); ?></div>
                </article>
            <?php endwhile; ?>
        </div>
        <?php the_posts_pagination(); ?>
    <?php else : ?>
        <div class="sa-empty-state">
            <h2>没有找到结果</h2>
            <p>请尝试更短的关键词，或返回商店浏览全部商品。</p>
            <?php get_search_form(); ?>
        </div>
    <?php endif; ?>
</div>
<?php get_footer(); ?>
PHP;
    }

    private function searchFormPhp(): string
    {
        return <<<'PHP'
<?php
/**
 * 商店搜索表单。
 *
 * @package ShopAgentClone
 */
?>
<form role="search" method="get" class="sa-search-form" action="<?php echo esc_url(home_url('/')); ?>">
    <label class="screen-reader-text" for="sa-search-field">搜索商品</label>
    <input id="sa-search-field" type="search" name="s" value="<?php echo esc_attr(get_search_query()); ?>" placeholder="搜索商品…">
    <input type="hidden" name="post_type" value="product">
    <button type="submit" class="button">搜索</button>
</form>
PHP;
    }

    private function sidebarPhp(): string
    {
        return <<<'PHP'
<?php
/**
 * Shop 侧边栏：筛选小工具容器。
 *
 * @package ShopAgentClone
 */
?>
<aside id="shop-filters" class="sa-shop-sidebar" aria-label="商品筛选">
    <?php if (is_active_sidebar('shop-filters')) : ?>
        <?php dynamic_sidebar('shop-filters'); ?>
    <?php else : ?>
        <div class="sa-sidebar-placeholder">
            <h2>筛选</h2>
            <p>在「外观 → 小工具」中把价格筛选、属性筛选等拖入「Shop 筛选栏」。</p>
        </div>
    <?php endif; ?>
</aside>
PHP;
    }

    private function sampleImages(string $dir): void
    {
        // Original vector illustrations in the same order as the eight demo products.
        $shapes = [
            '<path d="M79 53 50 65 25 106 59 123 69 107V188H171V107L181 123 215 106 190 65 161 53Q120 91 79 53Z"/><path d="M88 61Q120 108 152 61M74 175H166" fill="none"/>',
            '<path d="M34 155 48 92Q62 117 92 103L109 75 160 120 197 132Q218 138 212 162H35Z"/><path d="M36 152H210L206 171H35ZM113 95 97 111M129 108 115 122M145 120 132 133" fill="#fff"/>',
            '<path d="M51 121V103A69 69 0 0 1 189 103V121" fill="none" stroke-width="14"/><rect x="35" y="107" width="51" height="77" rx="20"/><rect x="154" y="107" width="51" height="77" rx="20"/>',
            '<path d="M68 65H172L157 199H83Z"/><path d="M62 67 70 44H170L178 67ZM75 106H165L160 156H80Z" fill="#fff"/><circle cx="120" cy="131" r="12"/>',
            '<rect x="99" y="32" width="42" height="45" rx="16" fill="none"/><rect x="56" y="49" width="128" height="151" rx="38"/><rect x="73" y="124" width="94" height="59" rx="12" fill="#fff"/><path d="M76 143H163M96 87H144"/>',
            '<path d="M115 110 76 37M120 112 136 26M127 107 164 44" fill="none"/><rect x="70" y="107" width="100" height="91" rx="22"/><path d="M95 87H145V108H95ZM84 138H156V170H84Z" fill="#fff"/>',
            '<path d="M37 85 117 55 203 85V166L119 197 37 166Z"/><path d="M37 85 119 116 203 85 117 55Z" fill="#fff"/><path d="M119 116V197M61 121 94 133" fill="none"/>',
            '<rect x="91" y="19" width="58" height="202" rx="15"/><circle cx="120" cy="120" r="62" fill="#fff"/><circle cx="120" cy="120" r="51"/><path d="M120 82V120L147 136" fill="none" stroke="#fff" stroke-width="8"/>',
        ];
        $palette = ['#86afaf', '#cc8e69', '#758fa7', '#c99376', '#7b9d8e', '#d7ad68', '#98a8bd', '#4f7881'];
        foreach ($shapes as $i => $shape) {
            $this->put($dir.'/assets/images/sample-'.($i + 1).'.svg',
                '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="600" viewBox="0 0 240 240"><rect width="240" height="240" fill="#f4f4f0"/><ellipse cx="120" cy="207" rx="75" ry="8" fill="#e0e3df"/><g stroke="#273c4c" stroke-linejoin="round" stroke-linecap="round" stroke-width="5" fill="'.$palette[$i].'">'.$shape.'</g></svg>');
        }
    }

    private function woocommerceInc(): string
    {
        return <<<'PHP'
<?php
/**
 * WooCommerce 兼容层：只注册支持与 hooks，不 dequeue 核心脚本、不改核心文件。
 *
 * @package ShopAgentClone
 */

if (! defined('ABSPATH')) {
    exit;
}

add_action('after_setup_theme', function (): void {
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
});

add_filter('loop_shop_per_page', static fn (): int => 12, 20);

function sa_clone_sample_url($product): string
{
    if (! $product instanceof WC_Product || $product->get_image_id() || $product->get_gallery_image_ids()) {
        return '';
    }
    $id = (int) $product->get_meta('_sa_sample_image');
    if ($id < 1 || $id > 8 || $product->get_sku() !== sprintf('SA-%03d', $id)) {
        return '';
    }

    return get_template_directory_uri().'/assets/images/sample-'.$id.'.svg';
}

add_filter('woocommerce_product_get_image', static function ($html, $product) {
    $url = sa_clone_sample_url($product);
    return $url ? '<img width="600" height="600" src="'.esc_url($url).'" alt="'.esc_attr($product->get_name()).'">' : $html;
}, 10, 2);

add_filter('woocommerce_single_product_image_thumbnail_html', static function ($html, $attachment) {
    global $product;
    $url = sa_clone_sample_url($product);
    return ! $attachment && $url ? '<div class="woocommerce-product-gallery__image"><img class="wp-post-image" src="'.esc_url($url).'" alt="'.esc_attr($product->get_name()).'"></div>' : $html;
}, 10, 2);

add_filter('woocommerce_store_api_cart_item_images', static function ($images, $item) {
    $url = sa_clone_sample_url($item['data'] ?? null);
    return ! $images && $url ? [(object) ['id' => 0, 'src' => $url, 'thumbnail' => $url, 'srcset' => '', 'sizes' => '', 'name' => $item['data']->get_name(), 'alt' => $item['data']->get_name()]] : $images;
}, 10, 2);

add_filter('woocommerce_output_related_products_args', static function (array $args): array {
    $args['posts_per_page'] = 4;
    $args['columns'] = 4;

    return $args;
});

add_filter('woocommerce_product_loop_start', static function (string $markup): string {
    return '<ul class="products sa-product-grid columns-4">';
});

// 保留所有关键 hooks，第三方插件仍可挂载；主题只负责容器与排版。
add_action('woocommerce_before_main_content', static function (): void {
    echo '<div class="sa-woocommerce-main">';
}, 5);

add_action('woocommerce_after_main_content', static function (): void {
    echo '</div>';
}, 50);
PHP;
    }

    private function templateFunctionsInc(): string
    {
        return <<<'PHP'
<?php
/**
 * 主题辅助函数。
 *
 * @package ShopAgentClone
 */

if (! defined('ABSPATH')) {
    exit;
}

function sa_clone_storefront(): array
{
    static $data;
    return $data ??= (array) json_decode(file_get_contents(__DIR__.'/storefront.json'), true);
}

function sa_clone_menu(string $region): void
{
    $items = sa_clone_storefront()[$region] ?? [];
    $links = [];
    foreach ($items as $item) {
        $type = $item['type'];
        if ($type === 'home') {
            $url = home_url('/');
        } elseif ($type === 'content') {
            $page = get_page_by_path($item['slug']);
            $url = $page && $page->post_status === 'publish' ? get_permalink($page) : '';
        } elseif ($type === 'category') {
            $url = get_term_link($item['slug'], 'product_cat');
        } elseif (function_exists('wc_get_page_permalink')) {
            $url = wc_get_page_permalink($type === 'account' ? 'myaccount' : $type);
        } else {
            continue;
        }
        if (is_string($url) && $url !== '') {
            $links[] = '<li><a href="'.esc_url($url).'">'.esc_html($item['label']).'</a></li>';
        }
    }
    if ($links) {
        echo '<ul>'.implode('', $links).'</ul>';
    }
}

function sa_clone_price_html(): string
{
    global $product;

    if (! $product instanceof WC_Product) {
        return '';
    }

    return $product->get_price_html();
}

function sa_clone_category_banner(string $slug): string
{
    $banners = sa_clone_category_banners();

    if (! isset($banners[$slug])) {
        return '';
    }

    $image = get_template_directory_uri().'/assets/images/'.rawurlencode($banners[$slug]);

    return '<div class="sa-category-banner"><img src="'.esc_url($image).'" alt="'.esc_attr(single_term_title('', false)).'" loading="lazy"></div>';
}

function sa_clone_is_shop_archive(): bool
{
    return function_exists('is_shop') && (is_shop() || is_product_taxonomy());
}
PHP;
    }

    /**
     * @param  array<string, string>  $banners
     */
    private function categoryBannersInc(array $banners): string
    {
        $export = var_export($banners, true);

        return <<<PHP
<?php
/**
 * 分类 slug 到 Banner 图片的映射；图片位于主题 assets/images。
 *
 * @package ShopAgentClone
 */

if (! defined('ABSPATH')) {
    exit;
}

function sa_clone_category_banners(): array
{
    return {$export};
}
PHP;
    }

    private function archiveProductTemplate(): string
    {
        return <<<'PHP'
<?php
/**
 * Shop / 商品分类归档模板。
 *
 * @version 9.4.0
 * @package ShopAgentClone
 */

defined('ABSPATH') || exit;

get_header('shop');

do_action('woocommerce_before_main_content');

$term = is_product_taxonomy() ? get_queried_object() : null;
$banner_slug = $term instanceof WP_Term ? (string) $term->slug : '';

if ($banner_slug !== '' && function_exists('sa_clone_category_banner')) {
    echo sa_clone_category_banner($banner_slug); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
?>
<header class="woocommerce-products-header sa-products-header">
    <?php if (apply_filters('woocommerce_show_page_title', true)) : ?>
        <h1 class="woocommerce-products-header__title page-title"><?php woocommerce_page_title(); ?></h1>
    <?php endif; ?>
    <?php do_action('woocommerce_archive_description'); ?>
</header>

<div class="sa-shop-layout">
    <?php get_sidebar('shop'); ?>

    <div class="sa-shop-main">
        <?php if (woocommerce_product_loop()) : ?>
            <?php do_action('woocommerce_before_shop_loop'); ?>
            <?php woocommerce_product_loop_start(); ?>
            <?php while (have_posts()) : the_post(); ?>
                <?php wc_get_template_part('content', 'product'); ?>
            <?php endwhile; ?>
            <?php woocommerce_product_loop_end(); ?>
            <?php do_action('woocommerce_after_shop_loop'); ?>
        <?php else : ?>
            <?php do_action('woocommerce_no_products_found'); ?>
        <?php endif; ?>
    </div>
</div>
<?php
do_action('woocommerce_after_main_content');
do_action('woocommerce_sidebar');
get_footer('shop');
PHP;
    }

    private function contentProductTemplate(): string
    {
        return <<<'PHP'
<?php
/**
 * 商品卡片：媒体、标题、价格与加购动作。
 *
 * @version 9.4.0
 * @package ShopAgentClone
 */

defined('ABSPATH') || exit;

global $product;

if (empty($product) || ! $product->is_visible()) {
    return;
}
?>
<li <?php wc_product_class('sa-product-card', $product); ?>>
    <?php do_action('woocommerce_before_shop_loop_item'); ?>
    <div class="sa-card-media">
        <?php do_action('woocommerce_before_shop_loop_item_title'); ?>
        <span class="sa-card-hover-label">查看商品</span>
    </div>
    <div class="sa-card-body">
        <?php do_action('woocommerce_shop_loop_item_title'); ?>
        <?php do_action('woocommerce_after_shop_loop_item_title'); ?>
    </div>
    <div class="sa-card-actions">
        <?php do_action('woocommerce_after_shop_loop_item'); ?>
    </div>
</li>
PHP;
    }

    private function contentSingleProductTemplate(): string
    {
        return <<<'PHP'
<?php
/**
 * 单产品模板：保留图库、变体、数量、加购、Tabs 与相关产品 hooks。
 *
 * @version 9.4.0
 * @package ShopAgentClone
 */

defined('ABSPATH') || exit;

global $product;

do_action('woocommerce_before_single_product');

if (post_password_required()) {
    return;
}
?>
<div id="product-<?php the_ID(); ?>" <?php wc_product_class('sa-single-product', $product); ?>>
    <div class="sa-single-main">
        <div class="sa-single-gallery">
            <?php do_action('woocommerce_before_single_product_summary'); ?>
        </div>
        <div class="summary entry-summary sa-single-summary">
            <?php do_action('woocommerce_single_product_summary'); ?>
        </div>
    </div>
    <?php do_action('woocommerce_after_single_product_summary'); ?>
</div>
<?php do_action('woocommerce_after_single_product'); ?>
PHP;
    }

    private function baseCss(): string
    {
        return <<<'CSS'
*,
*::before,
*::after { box-sizing: border-box; }

body {
    margin: 0;
    color: var(--sa-color-text);
    background: var(--sa-color-background);
    font-family: var(--sa-font-body-family);
    font-size: var(--sa-font-body-size);
    font-weight: var(--sa-font-body-weight);
    line-height: var(--sa-font-body-line-height);
    letter-spacing: var(--sa-font-body-letter-spacing);
}

img { max-width: 100%; height: auto; display: block; }
a { color: var(--sa-color-accent); text-decoration: none; }
a:hover { color: var(--sa-color-primary); }

h1, h2, h3, h4, h5, h6 {
    margin: 0 0 .6em;
    font-family: var(--sa-font-heading-family);
    font-weight: var(--sa-font-heading-weight);
    line-height: var(--sa-font-heading-line-height);
    letter-spacing: var(--sa-font-heading-letter-spacing);
}

h1 { font-size: var(--sa-font-heading-size); }

.sa-container {
    width: min(100% - 40px, var(--sa-layout-container-width));
    margin-inline: auto;
}

.sa-site-header { border-bottom: 1px solid var(--sa-color-border); background: var(--sa-color-background); }
.sa-header-inner { display: flex; align-items: center; justify-content: space-between; gap: 24px; min-height: 72px; }
.sa-site-title { font-size: 20px; font-weight: 700; color: var(--sa-color-text); }
.sa-primary-nav ul { display: flex; gap: 20px; margin: 0; padding: 0; list-style: none; }
.sa-header-actions { display: flex; gap: 16px; align-items: center; }
.sa-cart-count { display: inline-grid; place-items: center; min-width: 22px; height: 22px; border-radius: 999px; background: var(--sa-color-primary); color: #fff; font-size: 12px; }

.sa-site-main { min-height: 40vh; }
.sa-content-layout { padding-block: var(--sa-layout-section-spacing); }
.sa-site-footer { border-top: 1px solid var(--sa-color-border); padding-block: 40px; margin-top: 64px; }
.sa-footer-inner { display: grid; gap: 16px; color: color-mix(in srgb, var(--sa-color-text) 70%, transparent); }
.sa-footer-note { margin: 0; font-size: 13px; }

.sa-hero { background: linear-gradient(135deg, color-mix(in srgb, var(--sa-color-primary) 12%, #fff), var(--sa-color-background)); }
.sa-hero-inner { padding-block: 72px; }
.sa-hero-copy { max-width: 640px; }
.sa-eyebrow { text-transform: uppercase; letter-spacing: .12em; font-size: 12px; color: var(--sa-color-primary); }
.sa-hero h1 { font-size: clamp(32px, 5vw, 56px); margin-bottom: 16px; }
.sa-hero-actions { display: flex; gap: 12px; flex-wrap: wrap; margin-top: 24px; }
.sa-home-sections { display: grid; gap: var(--sa-layout-section-spacing); padding-block: var(--sa-layout-section-spacing); }
.sa-section-title { font-size: 26px; }
.sa-trust-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--sa-layout-grid-gap); }
.sa-trust-item { border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); padding: 24px; }

.button,
button,
input[type="submit"],
.wp-block-button__link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: var(--sa-shape-button-height);
    padding: var(--sa-shape-button-padding);
    border: 0;
    border-radius: var(--sa-shape-radius);
    background: var(--sa-color-primary);
    color: #fff;
    font-family: var(--sa-font-button-family);
    font-size: var(--sa-font-button-size);
    font-weight: var(--sa-font-button-weight);
    line-height: var(--sa-font-button-line-height);
    cursor: pointer;
    transition: transform .18s ease, box-shadow .18s ease, background-color .18s ease;
}

.button:hover,
button:hover,
input[type="submit"]:hover,
.wp-block-button__link:hover { background: var(--sa-color-accent); color: #fff; }
.button:focus-visible, button:focus-visible, a:focus-visible { outline: 2px solid var(--sa-color-primary); outline-offset: 2px; }
.sa-button-ghost { background: transparent; color: var(--sa-color-primary); border: var(--sa-shape-border-width) solid var(--sa-color-primary); }

.sa-search-form { display: flex; gap: 8px; }
.sa-search-form input[type="search"] { flex: 1; min-height: var(--sa-shape-button-height); padding: 0 14px; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); }

.sa-empty-state { padding: 48px 0; text-align: center; }

@media (prefers-reduced-motion: reduce) {
    *, *::before, *::after { animation-duration: .01ms !important; transition-duration: .01ms !important; }
}
CSS;
    }

    private function woocommerceCss(): string
    {
        return <<<'CSS'
/* 商品网格与卡片 */
.sa-categories .woocommerce ul.products { grid-template-columns: repeat(auto-fit, minmax(min(140px,100%), 1fr)); }
.sa-categories .woocommerce ul.products::before,
.sa-categories .woocommerce ul.products::after { display: none; }
.sa-categories .woocommerce ul.products li.product-category.product { width: auto; margin: 0; min-width: 0; overflow-wrap: anywhere; }
.sa-categories .woocommerce ul.products li.product-category img[src*="placeholder"] { display: none; }
.woocommerce ul.products li.product span.onsale { margin: 0; inset: 8px 8px auto auto; }
.sa-shop-main { min-width: 0; }
.sa-shop-main .woocommerce-ordering select { max-width: 100%; }
.woocommerce ul.products,
.woocommerce-page ul.products {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: var(--sa-layout-grid-gap);
    margin: 0;
    padding: 0;
    list-style: none;
}

.woocommerce ul.products li.product,
.woocommerce-page ul.products li.product {
    position: relative;
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: var(--sa-layout-card-padding);
    border: var(--sa-shape-border-width) solid var(--sa-color-border);
    border-radius: var(--sa-shape-radius);
    background: var(--sa-color-background);
    box-shadow: var(--sa-shape-shadow);
    transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
}

.woocommerce ul.products li.product:hover,
.woocommerce-page ul.products li.product:hover {
    transform: translateY(-4px);
    border-color: var(--sa-color-primary);
    box-shadow: 0 18px 40px rgba(15, 23, 42, .12);
}

.woocommerce ul.products li.product img { width: 100%; aspect-ratio: 1 / 1; object-fit: cover; border-radius: calc(var(--sa-shape-radius) - 2px); }
.woocommerce ul.products li.product .woocommerce-loop-product__title { margin: 12px 0 6px; font-family: var(--sa-font-body-family); font-size: 16px; font-weight: 600; color: var(--sa-color-text); }
.woocommerce ul.products li.product .sa-card-hover-label { position: absolute; inset: 12px 12px auto auto; padding: 4px 10px; border-radius: 999px; background: rgba(17, 24, 39, .72); color: #fff; font-size: 11px; opacity: 0; transition: opacity .2s ease; }
.woocommerce ul.products li.product:hover .sa-card-hover-label { opacity: 1; }

.woocommerce .price,
.woocommerce-Price-amount { color: var(--sa-color-price); font-size: var(--sa-font-price-size); font-weight: var(--sa-font-price-weight); }
.woocommerce .price del { color: color-mix(in srgb, var(--sa-color-text) 55%, transparent); font-weight: 400; }
.woocommerce .price ins { color: var(--sa-color-sale); text-decoration: none; font-weight: 700; }
.woocommerce .onsale { position: absolute; z-index: 2; top: 12px; left: 12px; padding: 4px 10px; border-radius: 999px; background: var(--sa-color-sale); color: #fff; font-size: 12px; }

/* 按钮 */
.woocommerce a.button,
.woocommerce button.button,
.woocommerce input.button,
.woocommerce #respond input#submit,
.woocommerce .single_add_to_cart_button,
.woocommerce #place_order,
.woocommerce .checkout-button,
.woocommerce a.added_to_cart {
    min-height: var(--sa-shape-button-height);
    padding: var(--sa-shape-button-padding);
    border-radius: var(--sa-shape-radius);
    background: var(--sa-color-primary);
    color: #fff;
    font-family: var(--sa-font-button-family);
    font-size: var(--sa-font-button-size);
    font-weight: var(--sa-font-button-weight);
    line-height: var(--sa-font-button-line-height);
    border: 0;
}

.woocommerce a.button:hover,
.woocommerce button.button:hover,
.woocommerce input.button:hover,
.woocommerce .single_add_to_cart_button:hover,
.woocommerce #place_order:hover,
.woocommerce .checkout-button:hover { background: var(--sa-color-accent); color: #fff; }
.woocommerce .button.alt,
.woocommerce .checkout-button.alt { background: var(--sa-color-primary); }

/* Shop 布局、筛选栏与标题区 */
.sa-shop-layout { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 32px; align-items: start; }
.sa-shop-sidebar { position: sticky; top: 24px; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); padding: 16px; }
.sa-shop-sidebar .widget + .widget { margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--sa-color-border); }
.sa-shop-sidebar ul { margin: 0; padding: 0; list-style: none; }
.sa-shop-sidebar li { margin-bottom: 8px; }

.woocommerce-products-header { margin-bottom: 24px; }
.woocommerce-products-header__title { font-size: clamp(26px, 4vw, 40px); }
.term-description { max-width: 780px; color: color-mix(in srgb, var(--sa-color-text) 78%, transparent); }
.sa-category-banner { margin-bottom: 24px; border-radius: var(--sa-shape-radius); overflow: hidden; }
.sa-category-banner img { width: 100%; max-height: 320px; object-fit: cover; }

.woocommerce .woocommerce-result-count,
.woocommerce .woocommerce-ordering { margin: 0 0 16px; }
.woocommerce .woocommerce-ordering select { min-height: 40px; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); }
.woocommerce nav.woocommerce-pagination ul { display: flex; gap: 6px; border: 0; }
.woocommerce nav.woocommerce-pagination ul li { border: 0; }
.woocommerce nav.woocommerce-pagination ul li a,
.woocommerce nav.woocommerce-pagination ul li span { display: grid; place-items: center; min-width: 38px; height: 38px; border: 1px solid var(--sa-color-border); border-radius: var(--sa-shape-radius); }

/* 单产品 */
.sa-single-main { display: grid; grid-template-columns: minmax(0, 1fr) minmax(320px, 440px); gap: 40px; align-items: start; }
.woocommerce div.product div.images img { border-radius: var(--sa-shape-radius); }
.woocommerce div.product .product_title { font-size: clamp(26px, 4vw, 40px); }
.woocommerce div.product p.price { margin: 12px 0 20px; }
.woocommerce div.product form.cart { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin: 20px 0; }
.woocommerce div.product form.cart .quantity input.qty { width: 84px; min-height: var(--sa-shape-button-height); border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); text-align: center; }
.woocommerce div.product .stock { font-size: 14px; }
.woocommerce div.product .woocommerce-tabs ul.tabs { display: flex; gap: 8px; margin: 0 0 16px; padding: 0; border-bottom: 1px solid var(--sa-color-border); }
.woocommerce div.product .woocommerce-tabs ul.tabs li { margin: 0; border: 0; background: transparent; border-radius: 0; }
.woocommerce div.product .woocommerce-tabs ul.tabs li.active { border-bottom: 2px solid var(--sa-color-primary); }
.woocommerce div.product .woocommerce-tabs ul.tabs li a { padding: 10px 14px; color: var(--sa-color-text); }
.woocommerce div.product .woocommerce-tabs .panel { padding: 20px 0; }
.woocommerce div.product .related.products { margin-top: 48px; }

/* 表格与表单：Cart / Checkout / My Account 共用 */
.woocommerce table.shop_table { width: 100%; border-collapse: collapse; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); overflow: hidden; }
.woocommerce table.shop_table th,
.woocommerce table.shop_table td { padding: 12px 14px; border-bottom: 1px solid var(--sa-color-border); text-align: left; vertical-align: middle; }
.woocommerce table.shop_table thead th { background: color-mix(in srgb, var(--sa-color-primary) 6%, #fff); font-weight: 600; }
.woocommerce table.shop_table tbody tr:last-child td { border-bottom: 0; }
.woocommerce table.shop_table .quantity .qty { width: 78px; min-height: 38px; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); text-align: center; }
.woocommerce table.shop_table .product-remove a.remove { display: inline-grid; place-items: center; width: 26px; height: 26px; border-radius: 999px; background: color-mix(in srgb, var(--sa-color-sale) 12%, #fff); color: var(--sa-color-sale); }
.woocommerce table.shop_table .product-remove a.remove:hover { background: var(--sa-color-sale); color: #fff; }

.woocommerce form .form-row { margin-bottom: 16px; }
.woocommerce form .form-row label { display: block; margin-bottom: 6px; font-weight: 600; font-size: 14px; }
.woocommerce form .form-row .required { color: var(--sa-color-sale); text-decoration: none; }
.woocommerce form .form-row input.input-text,
.woocommerce form .form-row textarea,
.woocommerce form .form-row select,
.woocommerce .cart-collaterals .coupon input[type="text"] {
    width: 100%;
    min-height: 44px;
    padding: 10px 12px;
    border: var(--sa-shape-border-width) solid var(--sa-color-border);
    border-radius: var(--sa-shape-radius);
    background: var(--sa-color-background);
    color: var(--sa-color-text);
    font: inherit;
}
.woocommerce form .form-row input.input-text:focus,
.woocommerce form .form-row textarea:focus,
.woocommerce form .form-row select:focus { border-color: var(--sa-color-primary); outline: 2px solid color-mix(in srgb, var(--sa-color-primary) 20%, transparent); }
.woocommerce form .form-row.woocommerce-invalid input.input-text,
.woocommerce form .form-row.woocommerce-invalid select { border-color: var(--sa-color-sale); }
.woocommerce form .form-row.woocommerce-validated input.input-text { border-color: var(--sa-color-accent); }

.woocommerce .cart-collaterals { display: flex; justify-content: flex-end; margin-top: 24px; }
.woocommerce .cart-collaterals .cart_totals { width: min(100%, 420px); }
.woocommerce .cart_totals h2 { font-size: 20px; }
.woocommerce-cart .shop_table td.product-subtotal { font-weight: 600; }
.woocommerce-cart .shop_table .coupon .input-text { min-height: 44px; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); }
.woocommerce .cart_totals .shop_table { margin-bottom: 16px; }
.woocommerce .wc-proceed-to-checkout { margin-top: 16px; }
.woocommerce .wc-proceed-to-checkout a.checkout-button { display: block; text-align: center; }
.woocommerce .woocommerce-message,
.woocommerce .woocommerce-info,
.woocommerce .woocommerce-error { border-top: 3px solid var(--sa-color-primary); background: color-mix(in srgb, var(--sa-color-primary) 6%, #fff); color: var(--sa-color-text); }
.woocommerce .woocommerce-error { border-top-color: var(--sa-color-sale); }
.woocommerce .woocommerce-info { border-top-color: var(--sa-color-accent); }

.woocommerce-account .woocommerce-MyAccount-navigation { width: 240px; }
.woocommerce-account .woocommerce-MyAccount-navigation ul { margin: 0; padding: 0; list-style: none; }
.woocommerce-account .woocommerce-MyAccount-navigation li a { display: block; padding: 10px 12px; border-radius: var(--sa-shape-radius); color: var(--sa-color-text); }
.woocommerce-account .woocommerce-MyAccount-navigation li.is-active a { background: var(--sa-color-primary); color: #fff; }
.woocommerce-account .woocommerce-MyAccount-content { flex: 1; }
.woocommerce-account .woocommerce { display: flex; gap: 32px; align-items: flex-start; }
.woocommerce-account form.login,
.woocommerce-account form.register,
.woocommerce form.checkout { border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); padding: 24px; }

.woocommerce-checkout .col2-set { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 24px; }
.woocommerce-checkout #order_review_heading { margin-top: 32px; }
.woocommerce-checkout #order_review { border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); padding: 20px; }
.woocommerce-checkout #payment ul.payment_methods { margin: 0; padding: 0; list-style: none; }
.woocommerce-checkout #payment ul.payment_methods li { padding: 12px 0; border-bottom: 1px solid var(--sa-color-border); }
.woocommerce-checkout #payment div.payment_box { margin-top: 8px; padding: 12px; border-radius: var(--sa-shape-radius); background: color-mix(in srgb, var(--sa-color-primary) 5%, #fff); font-size: 14px; }
.woocommerce-checkout .woocommerce-terms-and-conditions-wrapper { margin: 16px 0; }
.woocommerce-checkout .woocommerce-privacy-policy-text { font-size: 13px; color: color-mix(in srgb, var(--sa-color-text) 72%, transparent); }
CSS;
    }

    private function blocksCompatCss(): string
    {
        return <<<'CSS'
/* Cart / Checkout Blocks 与 classic 短代码同时适配，不覆盖 block 模板。 */
.wc-block-cart,
.wc-block-checkout { color: var(--sa-color-text); font-family: var(--sa-font-body-family); }
.wc-block-cart__main,
.wc-block-checkout__main { border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); padding: 20px; }
.wc-block-cart-items__row,
.wc-block-components-order-summary-item { border-bottom: 1px solid var(--sa-color-border); }
.wc-block-components-product-name { font-weight: 600; color: var(--sa-color-text); }
.wc-block-components-product-price,
.wc-block-components-totals-item__value { color: var(--sa-color-price); font-weight: 600; }
.wc-block-cart__submit-button,
.wc-block-components-button,
.wc-block-checkout__actions_row .wc-block-components-button { min-height: var(--sa-shape-button-height); border-radius: var(--sa-shape-radius); background: var(--sa-color-primary); color: #fff; }
.wc-block-cart__submit-button:hover,
.wc-block-components-button:hover { background: var(--sa-color-accent); color: #fff; }
.wc-block-components-text-input input,
.wc-block-components-select select,
.wc-block-components-textarea textarea { min-height: 44px; border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); }
.wc-block-checkout__sidebar { border: var(--sa-shape-border-width) solid var(--sa-color-border); border-radius: var(--sa-shape-radius); padding: 20px; }
.wc-block-components-checkbox { margin-bottom: 12px; }
CSS;
    }

    /**
     * @param  array<string, mixed>  $tokens
     */
    private function responsiveCss(array $tokens): string
    {
        $breakpoints = (array) ($tokens['breakpoints'] ?? []);
        $mobile = max(320, (int) ($breakpoints['mobile'] ?? 576));
        $tablet = max($mobile + 1, (int) ($breakpoints['tablet'] ?? 992));

        return <<<CSS
@media (max-width: {$tablet}px) {
    .woocommerce ul.products,
    .woocommerce-page ul.products { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .sa-shop-layout { grid-template-columns: 1fr; }
    .sa-shop-sidebar { position: static; }
    .sa-single-main { grid-template-columns: 1fr; gap: 24px; }
    .woocommerce-checkout .col2-set { grid-template-columns: 1fr; }
    .sa-trust-grid { grid-template-columns: 1fr; }
}

@media (max-width: {$mobile}px) {
    .woocommerce ul.products,
    .woocommerce-page ul.products { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .sa-header-inner { flex-wrap: wrap; gap: 12px; padding-block: 12px; }
    .sa-primary-nav { order: 3; width: 100%; }
    .sa-primary-nav ul { flex-wrap: wrap; gap: 12px; }
    .sa-hero-inner { padding-block: 48px; }
    .sa-hero-actions .button { width: 100%; }
    .woocommerce table.shop_table { display: block; overflow-x: auto; white-space: nowrap; }
    .woocommerce .cart-collaterals { justify-content: stretch; }
    .woocommerce .cart-collaterals .cart_totals { width: 100%; }
    .woocommerce-account .woocommerce { flex-direction: column; }
    .woocommerce-account .woocommerce-MyAccount-navigation { width: 100%; }
    .woocommerce div.product form.cart .button,
    .woocommerce .checkout-button,
    .woocommerce #place_order { width: 100%; }
    .wc-block-cart__main,
    .wc-block-checkout__main,
    .wc-block-checkout__sidebar { padding: 14px; }
}
CSS;
    }

    /**
     * @param  array<int, array<string, mixed>>  $images
     * @return array<int|string, string>
     */
    private function copyImages(string $themeDir, array $images, string $workDir): array
    {
        $copied = [];
        $target = $themeDir.'/assets/images';
        $this->ensureDirectory($target);

        foreach (array_slice($images, 0, 48) as $index => $image) {
            $source = (string) ($image['file'] ?? '');

            if ($source === '' || $workDir === '') {
                continue;
            }

            $absolute = rtrim($workDir, '/\\').'/'.$source;

            if (! is_file($absolute)) {
                continue;
            }

            $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION)) ?: 'jpg';
            if (! in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                continue;
            }
            $name = sprintf('%02d-%s.%s', $index + 1, substr(sha1($absolute), 0, 8), $extension);

            if (@copy($absolute, $target.'/'.$name)) {
                $copied[$image['url'] ?? $index] = $name;
            }
        }

        return $copied;
    }

    /**
     * @return array<int, string>
     */
    private function zipDirectory(string $sourceDir, string $zipPath): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('缺少 ext-zip 扩展，无法生成主题 ZIP');
        }

        $zip = new ZipArchive;

        if (is_file($zipPath)) {
            @unlink($zipPath);
        }

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建主题 ZIP');
        }

        $files = [];
        $base = rtrim($sourceDir, '/\\');
        $prefix = basename($base);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
            $zip->addFile($file->getPathname(), $prefix.'/'.$relative);
            $files[] = $relative;
        }

        $zip->close();

        return $files;
    }

    /**
     * @param  array<int, string>  $files
     * @return array<int, string>
     */
    private function relativeFiles(string $themeDir, array $files): array
    {
        sort($files);

        return $files;
    }

    private function put(string $path, string $content): void
    {
        $this->ensureDirectory(dirname($path));

        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException('无法写入主题文件：'.$path);
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('无法创建目录：'.$dir);
        }
    }
}

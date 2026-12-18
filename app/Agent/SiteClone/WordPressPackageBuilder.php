<?php

namespace App\Agent\SiteClone;

use App\Models\SiteCloneRun;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * 汇总主题、WXR、清单、报告与安装说明，输出私有、限时下载的总 ZIP。
 */
class WordPressPackageBuilder
{
    public function __construct(
        private readonly WooCommerceThemeBuilder $themes,
        private readonly WxrContentBuilder $wxr,
        private readonly CloneSanitizer $sanitizer,
    ) {}

    /**
     * @param  array<string, mixed>  $crawl
     * @param  array<string, mixed>  $tokens
     * @param  array<int, array<string, mixed>>  $plan
     * @return array<string, mixed>
     */
    public function build(SiteCloneRun $run, string $workDir, array $crawl, array $tokens, array $plan): array
    {
        $storageRoot = Storage::disk('local')->path((string) config('site_clone.storage_path', 'site-clone'));
        $this->ensureDirectory($storageRoot);

        $packageName = 'site-clone-'.$run->uuid;
        $packageDir = $storageRoot.'/'.$packageName;
        $themeOutput = $packageDir.'/theme';

        if (is_dir($packageDir)) {
            $this->deleteDirectory($packageDir);
        }

        $this->ensureDirectory($themeOutput);

        $parameters = (array) ($run->parameters ?? []);
        $crawl['work_dir'] = $workDir;
        $content = $this->content($crawl, $plan, $parameters);
        $crawl['warnings'] = array_merge($crawl['warnings'] ?? [], $content['warnings']);
        $layout = [];
        try {
            $layout = (new StorefrontLayout)->measure($crawl, $workDir);
        } catch (Throwable $e) {
            $crawl['warnings'][] = '浏览器布局测量失败，已使用默认主题布局。请检查 Chrome 和 Playwright。';
        }
        $categoryBanners = $this->categoryBanners($content['categories'], (array) ($crawl['images'] ?? []), $workDir);

        $theme = $this->themes->build($tokens, [
            'images' => (array) ($crawl['images'] ?? []),
            'work_dir' => $workDir,
        ], [
            'slug' => (string) config('site_clone.theme.slug', 'shop-agent-clone'),
            'name' => (string) config('site_clone.theme.name', 'Shop Agent Clone'),
            'tokens_css' => (new DesignTokenExtractor)->cssVariables($tokens),
            'category_banners' => $categoryBanners,
            'layout' => $layout,
            'destinations' => $content['destinations'],
            'products' => $content['products'],
        ], $themeOutput);

        $siteUrl = (string) ($run->source_url ?? ($crawl['pages'][0]['url'] ?? 'https://example.com'));
        $contentXml = $this->wxr->build($content, $siteUrl);
        file_put_contents($packageDir.'/content.xml', $contentXml);

        $report = $this->report($run, $crawl, $tokens, $theme, $content, $plan);
        file_put_contents($packageDir.'/report.json', $this->json($report));
        file_put_contents($packageDir.'/IMPORT.txt', $this->importText($run, $theme, $content, $tokens));

        $manifest = $this->manifest($run, $crawl, $tokens, $theme, $content, $plan);
        file_put_contents($packageDir.'/manifest.json', $this->json($manifest));

        $zipPath = $storageRoot.'/'.$packageName.'.zip';
        $this->zip($packageDir, $zipPath, $packageName);
        $sha256 = hash_file('sha256', $zipPath) ?: '';
        $size = filesize($zipPath) ?: 0;

        $artifactPath = trim((string) config('site_clone.storage_path', 'site-clone'), '/').'/'.$packageName.'.zip';

        return [
            'artifact_path' => $artifactPath,
            'absolute_path' => $zipPath,
            'package_name' => $packageName,
            'sha256' => $sha256,
            'size' => $size,
            'theme' => $theme,
            'manifest' => $manifest,
            'report' => $report,
            'content' => [
                'pages' => count($content['pages']),
                'categories' => count($content['categories']),
                'products' => count($content['products']),
                'source_products' => $content['source_products'],
                'variants' => $content['variants'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $crawl
     * @param  array<int, array<string, mixed>>  $plan
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function content(array $crawl, array $plan, array $parameters): array
    {
        $pages = [];
        $destinations = [];
        $categories = [];
        $seenSlugs = [];

        foreach ((array) ($crawl['pages'] ?? []) as $page) {
            $type = (string) ($page['type'] ?? '');
            if (in_array($type, ['home', 'shop', 'cart', 'account', 'checkout'], true)) {
                $destinations[rtrim($page['url'], '/')] = ['type' => $type];
            }

            if ($type !== 'content') {
                continue;
            }

            $html = $this->readPage((string) ($page['file'] ?? ''), (string) ($crawl['work_dir'] ?? ''));

            if ($html === '') {
                continue;
            }

            $title = $this->cleanTitle((string) ($page['title'] ?? '页面'));
            $slug = $this->slugFromUrl((string) ($page['url'] ?? ''), 'page-'.(count($pages) + 1));

            if (isset($seenSlugs[$slug])) {
                $slug .= '-'.(count($pages) + 1);
            }

            $seenSlugs[$slug] = true;
            $destinations[rtrim($page['url'], '/')] = ['type' => 'content', 'slug' => $slug];
            $body = $this->extractMainContent($html);
            $pages[] = [
                'title' => $title !== '' ? $title : '页面',
                'slug' => $slug,
                // WordPress runs registered shortcodes when rendering imported pages.
                'content' => str_replace(['[', ']'], ['&#91;', '&#93;'], $this->sanitizer->html($body)),
                'excerpt' => mb_substr($this->sanitizer->text($body), 0, 160),
            ];

            if (count($pages) >= 6) {
                break;
            }
        }

        foreach ((array) ($crawl['pages'] ?? []) as $page) {
            if ((string) ($page['type'] ?? '') !== 'category') {
                continue;
            }

            $name = $this->cleanTitle((string) ($page['title'] ?? ''));

            if ($name === '') {
                $name = ucfirst(str_replace('-', ' ', $this->slugFromUrl((string) ($page['url'] ?? ''), 'category')));
            }

            $slug = $this->slugFromUrl((string) ($page['url'] ?? ''), 'category-'.(count($categories) + 1));

            if (isset($seenSlugs[$slug])) {
                continue;
            }

            $seenSlugs[$slug] = true;
            $destinations[rtrim($page['url'], '/')] = ['type' => 'category', 'slug' => $slug];
            $html = $this->readPage((string) ($page['file'] ?? ''), (string) ($crawl['work_dir'] ?? ''));
            $categories[] = [
                'name' => $name,
                'slug' => $slug,
                'description' => mb_substr($this->sanitizer->text($this->extractMainContent($html)), 0, 200),
                'parent' => '',
            ];
        }

        $products = [];
        $warnings = [];
        $skus = [];
        $variants = 0;
        $downloaded = array_column($crawl['images'] ?? [], 'file', 'url');
        foreach ($crawl['pages'] ?? [] as $page) {
            if (empty($page['product_file']) || $page['product_file'] !== $page['file'].'.json') {
                continue;
            }
            $product = json_decode($this->readPage($page['product_file'], $crawl['work_dir']), true, 32, JSON_THROW_ON_ERROR);
            $entries = [$product, ...$product['variants']];
            $keys = array_map('mb_strtolower', array_filter(array_column($entries, 'sku'), static fn ($sku) => $sku !== ''));
            if (isset($products[$product['slug']]) || array_intersect($keys, $skus) || count($keys) !== count(array_unique($keys))) {
                $warnings[] = '商品或 SKU 重复，已跳过：'.$product['name'];

                continue;
            }
            $skus = array_merge($skus, $keys);
            $name = $product['category_name'];
            if ($name !== '') {
                $index = array_search($name, array_column($categories, 'name'), true);
                if ($index === false) {
                    $index = count($categories);
                    $categories[] = ['name' => $name, 'slug' => 'category-'.substr(sha1($name), 0, 12), 'description' => '', 'parent' => ''];
                }
                $product['category'] = $categories[$index]['slug'];
            }
            $missing = array_diff(array_merge(...array_column($entries, 'images')), array_keys($downloaded));
            if ($missing || ! $product['images']) {
                $warnings[] = '部分商品图片不可用：'.$product['name'];
            }
            $product['catalog_key'] = hash('sha256', json_encode($product, JSON_THROW_ON_ERROR));
            $products[$product['slug']] = $product;
            $variants += count($product['variants']);
        }
        $products = array_values($products);
        $sourceProducts = count($products);
        if (! $products && $categories === []) {
            $categories = [
                ['name' => '新品', 'slug' => 'new-arrivals', 'description' => '最新上架商品。', 'parent' => ''],
                ['name' => '热销', 'slug' => 'best-sellers', 'description' => '热销商品。', 'parent' => ''],
            ];
        }

        if (! $products && ($parameters['include_sample_products'] ?? true) !== false) {
            $products = $this->sampleProducts($categories);
        }

        return ['pages' => $pages, 'categories' => $categories, 'products' => $products, 'plan' => $plan, 'destinations' => $destinations,
            'source_products' => $sourceProducts, 'variants' => $variants, 'warnings' => $warnings];
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @return array<int, array<string, mixed>>
     */
    private function sampleProducts(array $categories): array
    {
        $names = ['基础款 T 恤', '轻量运动鞋', '无线蓝牙耳机', '便携咖啡杯', '极简通勤背包', '家居香薰', '桌面收纳盒', '经典腕表'];
        $prices = ['89.00', '299.00', '199.00', '79.00', '259.00', '69.00', '49.00', '499.00'];
        $products = [];

        foreach ($names as $index => $name) {
            $category = $categories[$index % count($categories)] ?? ['slug' => 'new-arrivals', 'name' => '新品'];
            $slug = 'sample-product-'.($index + 1);
            $regular = $prices[$index];

            $products[] = [
                'name' => $name,
                'slug' => $slug,
                'sku' => 'SA-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'sample_image' => $index + 1,
                'regular_price' => $regular,
                'sale_price' => $index === 0 ? '69.00' : '',
                'short_description' => '示例商品，用于预览商品卡片、Shop 网格与单产品页；导入后可替换为真实商品。',
                'description' => '示例商品：用于验证 WooCommerce 商品模板与主题样式，不包含真实库存、支付或配送配置。',
                'stock_status' => 'instock',
                'category' => (string) $category['slug'],
                'category_name' => (string) $category['name'],
            ];
        }

        return $products;
    }

    /**
     * @param  array<int, array<string, mixed>>  $categories
     * @param  array<int, array<string, mixed>>  $images
     * @return array<string, string>
     */
    private function categoryBanners(array $categories, array $images, string $workDir): array
    {
        $banners = [];

        foreach ($categories as $index => $category) {
            if (! isset($images[$index])) {
                break;
            }

            $image = $images[$index];
            $absolute = rtrim($workDir, '/\\').'/'.(string) ($image['file'] ?? '');

            if (! is_file($absolute)) {
                continue;
            }

            $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION)) ?: 'jpg';
            $name = sprintf('%02d-%s.%s', $index + 1, substr(sha1($absolute), 0, 8), $extension);
            $banners[(string) $category['slug']] = $name;
        }

        return $banners;
    }

    /**
     * @param  array<string, mixed>  $crawl
     * @param  array<string, mixed>  $tokens
     * @param  array<string, mixed>  $theme
     * @param  array<string, mixed>  $content
     * @param  array<int, array<string, mixed>>  $plan
     * @return array<string, mixed>
     */
    private function manifest(SiteCloneRun $run, array $crawl, array $tokens, array $theme, array $content, array $plan): array
    {
        $files = [
            'theme/'.basename((string) $theme['zip']) => (string) $theme['sha256'],
            'content.xml' => hash_file('sha256', dirname((string) $theme['directory'], 2).'/content.xml') ?: '',
            'report.json' => hash_file('sha256', dirname((string) $theme['directory'], 2).'/report.json') ?: '',
            'IMPORT.txt' => hash_file('sha256', dirname((string) $theme['directory'], 2).'/IMPORT.txt') ?: '',
        ];

        return [
            'schema_version' => 1,
            'run_id' => $run->uuid,
            'site_id' => $run->site_id,
            'environment' => $run->environment,
            'generator_version' => (string) config('site_clone.generator_version', '1.0.0'),
            'source_url' => $run->source_url,
            'generated_at' => now()->toIso8601String(),
            'pages' => $plan,
            'design_tokens' => $tokens,
            'theme' => [
                'slug' => $theme['slug'],
                'name' => $theme['name'],
                'version' => $theme['version'],
                'zip' => 'theme/'.basename((string) $theme['zip']),
                'sha256' => $theme['sha256'],
                'files' => $theme['files'],
                'woocommerce_baseline' => $theme['woocommerce_baseline'],
            ],
            'content' => [
                'pages' => count((array) $content['pages']),
                'categories' => count((array) $content['categories']),
                'products' => count((array) $content['products']),
            ],
            'assets' => array_merge(
                array_map(static fn (array $item): array => ['type' => 'css', 'url' => $item['url'], 'bytes' => $item['bytes']], (array) ($crawl['css'] ?? [])),
                array_map(static fn (array $item): array => ['type' => 'image', 'url' => $item['url'], 'bytes' => $item['bytes']], (array) ($crawl['images'] ?? [])),
            ),
            'limits' => [
                'pages' => (int) config('site_clone.crawl.max_pages', 20),
                'depth' => (int) config('site_clone.crawl.max_depth', 2),
                'total_bytes' => (int) config('site_clone.crawl.max_total_bytes', 100 * 1024 * 1024),
            ],
            'files_sha256' => $files,
            'warnings' => array_values(array_unique(array_merge((array) ($crawl['warnings'] ?? []), (array) ($tokens['warnings'] ?? [])))),
        ];
    }

    /**
     * @param  array<string, mixed>  $crawl
     * @param  array<string, mixed>  $tokens
     * @param  array<string, mixed>  $theme
     * @param  array<string, mixed>  $content
     * @param  array<int, array<string, mixed>>  $plan
     * @return array<string, mixed>
     */
    private function report(SiteCloneRun $run, array $crawl, array $tokens, array $theme, array $content, array $plan): array
    {
        $detected = [];

        foreach ((array) ($crawl['pages'] ?? []) as $page) {
            $detected[] = [
                'url' => $page['url'] ?? '',
                'type' => $page['type'] ?? 'unknown',
                'detected_type' => $page['detected_type'] ?? 'unknown',
                'confidence' => $page['confidence'] ?? 0,
                'reason' => $page['reason'] ?? '',
            ];
        }

        $unknown = array_values(array_filter($detected, static fn (array $page): bool => $page['type'] === 'unknown'));

        return [
            'schema_version' => 1,
            'run_id' => $run->uuid,
            'source_url' => $run->source_url,
            'page_detection' => $detected,
            'unrecognized_pages' => $unknown,
            'pages_planned' => $plan,
            'tokens_inferred' => $tokens['inferred'] ?? [],
            'template_overrides' => array_map(
                static fn (string $file): array => ['file' => $file, 'woocommerce_version' => WooCommerceThemeBuilder::WOOCOMMERCE_BASELINE],
                (array) $theme['templates'],
            ),
            'preserved_features' => [
                'Cart、Checkout、My Account 不覆盖 PHP 模板，仅提供 CSS 覆盖层。',
                '未 dequeue WooCommerce 核心脚本，保留加购、购物车片段与结账依赖脚本。',
                '保留商品循环、单产品摘要、Tabs、相关产品、购物车、结账、账户导航 hooks。',
                '同时提供 classic 与 Cart/Checkout Blocks 两套选择器。',
                '支付网关输出与条款勾选由 WooCommerce 原生渲染。',
            ],
            'plugin_compatibility' => [
                '筛选栏为注册侧边栏，可放置 WooCommerce 价格/属性筛选 widget 或第三方筛选插件。',
                '愿望清单、快速查看、订阅等依赖 hooks 的插件可继续挂载。',
                'WooCommerce 大版本升级后需按模板版本注释复核。',
            ],
            'mobile_review_required' => true,
            'layout_regions' => $theme['layout_regions'],
            'source_products' => $content['source_products'],
            'variants' => $content['variants'],
            'currencies' => array_values(array_unique(array_column($content['products'], 'currency'))),
            'mobile_note' => '首版移动端断点与布局为推断结果，需在真实设备或浏览器中人工复核。',
            'content_summary' => [
                'pages' => count((array) $content['pages']),
                'categories' => count((array) $content['categories']),
                'products' => count((array) $content['products']),
            ],
            'skipped' => array_values(array_unique((array) ($crawl['warnings'] ?? []))),
            'warnings' => array_values(array_unique(array_merge((array) ($tokens['warnings'] ?? []), [
                '视觉还原为启发式结果，不能宣称像素级一致。',
                '若源站依赖强 JS 渲染，首版可能缺少完整 DOM。',
            ]))),
            'limits' => [
                'pages' => (int) config('site_clone.crawl.max_pages', 20),
                'bytes' => (int) config('site_clone.crawl.max_total_bytes', 100 * 1024 * 1024),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $theme
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $tokens
     */
    private function importText(SiteCloneRun $run, array $theme, array $content, array $tokens): string
    {
        $lines = [
            '一键仿站交付包安装说明',
            '========================',
            '',
            '源站：'.(string) $run->source_url,
            '主题：'.$theme['name'].'（'.$theme['slug'].'）',
            '生成器版本：'.(string) config('site_clone.generator_version', '1.0.0'),
            'WooCommerce 模板基线：'.WooCommerceThemeBuilder::WOOCOMMERCE_BASELINE,
            '',
            '安装顺序：',
            '1. 在 WordPress 后台安装并启用 WooCommerce。',
            '2. 上传并启用 theme/'.$theme['slug'].'.zip。',
            '3. 工具 → 导入 → WordPress，导入 content.xml，作者映射到现有管理员。',
            '4. 设置 → 阅读：把首页设为静态首页。',
            '5. 确认 WooCommerce 的 Shop、Cart、Checkout、My Account 页面已绑定；这些页面必须保留 WooCommerce 短代码或区块，不能替换为静态 HTML。',
            '6. WooCommerce → 设置：配置支付方式、配送区域、税率与条款页面；结账条款勾选由 WooCommerce 原生输出。',
            '7. 外观 → 小工具：把价格筛选、属性筛选等拖入「Shop 筛选栏」。',
            $content['source_products'] ? '8. 请保持本包主题启用，导入器会建立商品草稿、变体及媒体。发布前核对币种、价格、SKU、库存与图片。不会换算币种，未知库存按缺货处理。' : '8. 按需替换示例商品和图片。',
            '',
            '兼容说明：',
            '- 主题只覆盖 archive-product、content-product、content-single-product 三个 WooCommerce 模板；',
            '- Cart、Checkout、My Account 未覆盖 PHP 模板，功能与表单由 WooCommerce 原生处理；',
            '- 未移除 WooCommerce 核心脚本，第三方插件可继续挂载 hooks；',
            '- 同时提供 classic 与 Cart/Checkout Blocks 样式。',
            '',
            '内容包：',
            '- 内容页：'.count((array) $content['pages']).' 个',
            '- 商品分类：'.count((array) $content['categories']).' 个',
            $content['source_products'] ? '- 源站商品草稿：'.$content['source_products'].' 个，变体 '.$content['variants'].' 个。' : '- 示例商品：'.count($content['products']).' 个',
            '',
            '风险提示：',
            '- 视觉令牌为启发式提取，推断项：'.(empty($tokens['inferred']) ? '无' : implode('、', (array) $tokens['inferred'])),
            '- 移动端断点与布局需人工复核；',
            '- 使用前请确认已获得源站的复制与素材使用授权。',
        ];

        return implode("\n", $lines)."\n";
    }

    private function readPage(string $file, string $workDir): string
    {
        if ($file === '' || $workDir === '') {
            return '';
        }

        $absolute = rtrim($workDir, '/\\').'/'.$file;

        return is_file($absolute) ? (string) file_get_contents($absolute) : '';
    }

    private function extractMainContent(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return '';
        }

        $xpath = new DOMXPath($document);
        $queries = [
            '//main',
            '//article',
            '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
            '//*[contains(concat(" ", normalize-space(@class), " "), " product-description ")]',
            '//*[@id="content"]',
            '//body',
        ];

        foreach ($queries as $query) {
            $nodes = $xpath->query($query);

            if ($nodes === false) {
                continue;
            }

            foreach ($nodes as $node) {
                if (! $node instanceof DOMElement) {
                    continue;
                }

                $inner = '';

                foreach ($node->childNodes as $child) {
                    $inner .= $document->saveHTML($child);
                }

                if (mb_strlen($this->sanitizer->text($inner)) >= 80) {
                    return $inner;
                }
            }
        }

        return '';
    }

    private function cleanTitle(string $title): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);

        foreach ([' | ', ' – ', ' — ', ' - '] as $separator) {
            if (str_contains($title, $separator)) {
                $parts = explode($separator, $title);
                $title = trim((string) array_shift($parts));
                break;
            }
        }

        return mb_substr($title, 0, 120);
    }

    private function slugFromUrl(string $url, string $fallback): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        if ($path === '') {
            return $fallback;
        }

        $segments = array_values(array_filter(explode('/', $path)));
        $slug = (string) end($segments);

        foreach (['product-category', 'product_cat', 'category', 'collections', 'collection', 'products', 'product'] as $prefix) {
            if ($slug === $prefix && count($segments) > 1) {
                $slug = (string) $segments[count($segments) - 2];
            }
        }

        $slug = strtolower(preg_replace('/[^a-z0-9-]+/i', '-', $slug) ?? $slug);

        return trim($slug, '-') ?: $fallback;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
    }

    private function zip(string $sourceDir, string $zipPath, string $prefix): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('缺少 ext-zip 扩展，无法生成交付 ZIP');
        }

        if (is_file($zipPath)) {
            @unlink($zipPath);
        }

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建交付 ZIP');
        }

        $base = rtrim($sourceDir, '/\\');
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
            $zip->addFile($file->getPathname(), $prefix.'/'.$relative);
        }

        $zip->close();
    }

    private function deleteDirectory(string $dir): void
    {
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }

            @rmdir($dir);
        } catch (Throwable) {
            // 清理失败不影响后续重新创建目录。
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('无法创建交付目录：'.$dir);
        }
    }
}

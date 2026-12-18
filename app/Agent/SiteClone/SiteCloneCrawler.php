<?php

namespace App\Agent\SiteClone;

use Spatie\Crawler\Enums\ResourceType;
use Spatie\Crawler\UrlParsers\LinkUrlParser;
use Throwable;

/**
 * 预检与抓取：预检只读取首页、导航链接和有限探测；抓取严格按确认后的采样计划执行。
 */
class SiteCloneCrawler
{
    public function __construct(
        private readonly SafeUrlFetcher $fetcher,
        private readonly PageTypeDetector $detector,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preflight(string $sourceUrl): array
    {
        $homeUrl = $this->fetcher->normalizeUrl($sourceUrl);
        $warnings = [];
        $maxHtml = (int) config('site_clone.crawl.max_html_bytes', 2 * 1024 * 1024);
        $robots = $this->robotsFor($homeUrl);

        if (! $this->robotsAllows($homeUrl, $robots)) {
            throw new SiteCloneException('robots.txt 不允许抓取首页', 'robots_disallowed');
        }

        $remaining = (int) config('site_clone.crawl.max_total_bytes');
        $probeDeadline = microtime(true) + 200;
        $home = $this->fetcher->fetch($homeUrl, min($remaining, $maxHtml));

        if (! $home->isSuccessful()) {
            throw new SiteCloneException('首页返回 HTTP '.$home->status, 'home_unreachable');
        }

        $home = $this->renderPage($home, $robots, $remaining);
        $remaining -= $home->bytes;
        $this->requireStaticHome($home->body);
        $homeDetection = $this->detector->detect($home->finalUrl, $home->body);
        $candidates = [[
            'url' => $home->finalUrl,
            'type' => 'home',
            'confidence' => max(0.9, $homeDetection['confidence']),
            'reason' => '首页',
        ]];
        $seen = [$this->candidateKey($home->finalUrl) => true];

        $links = $this->extractUrls($home->body, $home->finalUrl, ResourceType::Link);
        $sameHost = [];
        $organization = (string) (parse_url($home->finalUrl, PHP_URL_HOST) ?? '');

        foreach ($links as $link) {
            $url = $this->stripFragment($link);
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));

            if ($host === '' || $host !== strtolower($organization) || ! $this->isCrawlablePath($url)) {
                continue;
            }

            $key = $this->candidateKey($url);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $guess = $this->detector->guessFromUrl($url);

            if ($guess === null) {
                continue;
            }

            $sameHost[] = ['url' => $url, 'type' => $guess, 'confidence' => 0.55, 'reason' => '导航链接'];
        }

        // 对候选做有限探测，优先补齐不同类型的页面。
        $probeBudget = min(10, (int) config('site_clone.crawl.max_pages', 20));
        $probeOrder = $this->probeOrder($sameHost);
        $probed = 0;

        foreach ($probeOrder as $candidate) {
            if ($probed >= $probeBudget || $remaining <= 0 || microtime(true) >= $probeDeadline) {
                break;
            }

            if (! $this->robotsAllows($candidate['url'], $robots)) {
                continue;
            }

            $probed++;

            try {
                $page = $this->fetcher->fetch($candidate['url'], min($maxHtml, $remaining));
                $page = $this->renderPage($page, $robots, $remaining);
                $remaining -= $page->bytes;
            } catch (Throwable $e) {
                $warnings[] = '探测跳过 '.$candidate['url'].'：'.$e->getMessage();

                continue;
            }

            if (! $page->isSuccessful() || ! $page->isHtml()) {
                continue;
            }

            $detection = $this->detector->detect($page->finalUrl, $page->body);
            if ((int) config('site_clone.crawl.max_depth') >= 2 && in_array($detection['type'], ['shop', 'category'], true)) {
                foreach ($this->extractUrls($page->body, $page->finalUrl, ResourceType::Link) as $link) {
                    $url = $this->stripFragment($link);
                    $key = $this->candidateKey($url);
                    if (isset($seen[$key]) || strtolower((string) parse_url($url, PHP_URL_HOST)) !== strtolower($organization)
                        || ! $this->isCrawlablePath($url) || $this->detector->guessFromUrl($url) !== 'product'
                        || ! $this->robotsAllows($url, $robots)) {
                        continue;
                    }
                    $seen[$key] = true;
                    $sameHost[] = ['url' => $url, 'type' => 'product', 'confidence' => 0.55, 'reason' => '商品列表链接'];
                }
            }
            $candidates[] = [
                'url' => $page->finalUrl,
                'type' => $detection['type'],
                'confidence' => $detection['confidence'],
                'reason' => $detection['reason'],
            ];
        }

        foreach ($sameHost as $candidate) {
            $candidates[] = $candidate;
        }

        $candidates = $this->deduplicate($candidates);
        $plan = $this->detector->buildSamplePlan($candidates, (int) config('site_clone.crawl.max_pages', 20));

        if (! $this->planContainsType($plan, 'home')) {
            array_unshift($plan, ['url' => $home->finalUrl, 'type' => 'home', 'confidence' => 0.9, 'reason' => '首页']);
            $plan = array_slice($plan, 0, (int) config('site_clone.crawl.max_pages', 20));
        }

        foreach ($plan as $index => $sample) {
            if ($sample['type'] === 'product') {
                $plan[$index]['migrate_product'] = true;
            }
        }

        return [
            'source_url' => $home->finalUrl,
            'home' => [
                'title' => $homeDetection['title'],
                'is_woocommerce' => $homeDetection['is_woocommerce'],
                'type' => $homeDetection['type'],
                'confidence' => $homeDetection['confidence'],
                'reason' => $homeDetection['reason'],
            ],
            'candidates' => $candidates,
            'plan' => $plan,
            'warnings' => $warnings,
            'limits' => [
                'max_pages' => (int) config('site_clone.crawl.max_pages', 20),
                'max_depth' => (int) config('site_clone.crawl.max_depth', 2),
                'max_total_bytes' => (int) config('site_clone.crawl.max_total_bytes', 100 * 1024 * 1024),
            ],
        ];
    }

    /**
     * 按采样计划抓取页面与公开样式、图片资源。
     *
     * @param  array<int, array{url: string, type: string, confidence?: float, reason?: string}>  $plan
     * @return array<string, mixed>
     */
    public function crawl(array $plan, string $workDir, string $sourceUrl): array
    {
        $this->ensureDirectory($workDir.'/pages');
        $this->ensureDirectory($workDir.'/assets/css');
        $this->ensureDirectory($workDir.'/assets/images');

        $robots = $this->robotsFor($sourceUrl);
        $maxHtml = (int) config('site_clone.crawl.max_html_bytes', 2 * 1024 * 1024);
        $maxAsset = (int) config('site_clone.crawl.max_asset_bytes', 5 * 1024 * 1024);
        $maxBytes = (int) config('site_clone.crawl.max_total_bytes', 100 * 1024 * 1024);
        $maxPages = (int) config('site_clone.crawl.max_pages', 20);
        $totalBytes = 0;
        $warnings = [];
        $pages = [];
        $cssUrls = [];
        $imageUrls = [];
        $productImages = [];

        foreach (array_slice($plan, 0, $maxPages) as $index => $item) {
            $url = $this->fetcher->normalizeUrl((string) ($item['url'] ?? ''));

            if (! $this->robotsAllows($url, $robots)) {
                $warnings[] = 'robots.txt 禁止抓取：'.$url;

                continue;
            }

            if ($totalBytes >= $maxBytes) {
                $warnings[] = '已达到总下载限额，剩余页面跳过';
                break;
            }

            try {
                $page = $this->fetcher->fetch($url, min($maxHtml, $maxBytes - $totalBytes));
                $page = $this->renderPage($page, $robots, $maxBytes - $totalBytes);
            } catch (Throwable $e) {
                if (($item['type'] ?? '') === 'home') {
                    throw $e;
                }
                $warnings[] = '页面抓取失败 '.$url.'：'.$e->getMessage();

                continue;
            }

            $totalBytes += $page->bytes;
            if (! $page->isSuccessful() || ! $page->isHtml()) {
                $warnings[] = '页面无有效 HTML：'.$url;

                continue;
            }

            if (($item['type'] ?? '') === 'home') {
                $this->requireStaticHome($page->body);
            } elseif ($this->isScriptShell($page->body)) {
                $warnings[] = '跳过依赖 JavaScript 渲染的空页面：'.$url;

                continue;
            }
            $file = sprintf('pages/%02d-%s.html', $index + 1, $this->safeName((string) ($item['type'] ?? 'unknown')));
            file_put_contents($workDir.'/'.$file, $page->body);

            $detection = $this->detector->detect($page->finalUrl, $page->body);
            $productFile = null;
            if (($item['type'] ?? '') === 'product' && ($item['migrate_product'] ?? false)) {
                $product = (new ProductExtractor($this->fetcher))->extract($page->body, $page->finalUrl);
                if ($product) {
                    $productFile = $file.'.json';
                    file_put_contents($workDir.'/'.$productFile, json_encode($product, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                    foreach ([$product, ...$product['variants']] as $entry) {
                        foreach ($entry['images'] as $src) {
                            $productImages[$src] = true;
                        }
                    }
                } else {
                    $warnings[] = '未识别完整商品价格或规格，跳过：'.$page->finalUrl;
                }
            }
            $pages[] = [
                'product_file' => $productFile,
                'url' => $page->finalUrl,
                'type' => (string) ($item['type'] ?? $detection['type']),
                'detected_type' => $detection['type'],
                'confidence' => $detection['confidence'],
                'reason' => $detection['reason'],
                'title' => $detection['title'] !== '' ? $detection['title'] : (string) ($item['reason'] ?? ''),
                'file' => $file,
                'bytes' => $page->bytes,
            ];

            foreach ($this->extractUrls($page->body, $page->finalUrl, ResourceType::Stylesheet) as $cssUrl) {
                if ($this->isCrawlableAsset($cssUrl)) {
                    $cssUrls[$this->stripFragment($cssUrl)] = true;
                }
            }

            foreach ($this->extractUrls($page->body, $page->finalUrl, ResourceType::Image) as $imageUrl) {
                if ($this->isCrawlableAsset($imageUrl)) {
                    $imageUrls[$this->stripFragment($imageUrl)] = true;
                }
            }

            foreach ($this->extractUrls($page->body, $page->finalUrl, ResourceType::OpenGraphImage) as $imageUrl) {
                if ($this->isCrawlableAsset($imageUrl)) {
                    $imageUrls[$this->stripFragment($imageUrl)] = true;
                }
            }
        }

        $css = [];

        foreach (array_slice(array_keys($cssUrls), 0, 10) as $cssUrl) {
            if ($totalBytes >= $maxBytes) {
                break;
            }

            try {
                $resource = $this->fetcher->fetch($cssUrl, min($maxAsset, $maxBytes - $totalBytes));
            } catch (Throwable $e) {
                $warnings[] = '样式抓取失败 '.$cssUrl.'：'.$e->getMessage();

                continue;
            }

            $totalBytes += $resource->bytes;
            if (! $resource->isSuccessful() || ! $resource->isCss()) {
                continue;
            }

            $file = 'assets/css/'.sha1($cssUrl).'.css';
            file_put_contents($workDir.'/'.$file, $resource->body);
            $css[] = ['url' => $cssUrl, 'file' => $file, 'bytes' => $resource->bytes];
        }

        $images = [];

        $selected = array_slice($imageUrls, 0, 12, true) + array_slice($productImages, 0, 36, true);
        foreach (array_keys($selected) as $imageUrl) {
            if ($totalBytes >= $maxBytes) {
                break;
            }

            try {
                $resource = $this->fetcher->fetch($imageUrl, min($maxAsset, $maxBytes - $totalBytes), beforeRequest: function (string $url) use ($robots, $sourceUrl): void {
                    if (parse_url($url, PHP_URL_HOST) === parse_url($sourceUrl, PHP_URL_HOST) && ! $this->robotsAllows($url, $robots)) {
                        throw new SiteCloneException('robots.txt 禁止抓取图片');
                    }
                });
            } catch (Throwable $e) {
                $warnings[] = '图片抓取失败 '.$imageUrl.'：'.$e->getMessage();

                continue;
            }

            $totalBytes += $resource->bytes;
            if (! $resource->isSuccessful() || ! str_starts_with($resource->contentType, 'image/')) {
                continue;
            }

            $extension = $this->imageExtension($resource->body);
            if ($extension === null) {
                $warnings[] = '已跳过无效或不支持的图片，仅支持 JPEG、PNG、GIF 和 WebP。';

                continue;
            }
            $file = 'assets/images/'.sha1($imageUrl).'.'.$extension;
            file_put_contents($workDir.'/'.$file, $resource->body);
            $images[] = ['url' => $imageUrl, 'file' => $file, 'bytes' => $resource->bytes];
        }

        return [
            'pages' => $pages,
            'css' => $css,
            'images' => $images,
            'warnings' => $warnings,
            'bytes' => $totalBytes,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function extractUrls(string $html, string $baseUrl, ResourceType $type): array
    {
        try {
            $urls = (new LinkUrlParser(true, [$type]))->extractUrls($html, $baseUrl);
        } catch (Throwable) {
            return [];
        }

        $result = [];
        if ($type === ResourceType::Image && stripos($html, 'data-') !== false) {
            $dom = new \DOMDocument;
            $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            foreach ((new \DOMXPath($dom))->query('//img/@data-src|//img/@data-lazy-src') as $attribute) {
                $src = trim($attribute->nodeValue);
                if ($src === '') {
                    continue;
                }
                try {
                    $result[] = $this->fetcher->normalizeUrl($src, $baseUrl);
                } catch (SiteCloneException) {
                    continue;
                }
            }
        }

        foreach ($urls as $extracted) {
            if ($extracted->isMalformed()) {
                continue;
            }

            $result[] = $extracted->url;
        }

        return $result;
    }

    private function robotsFor(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return '';
        }

        $scheme = (string) ($parts['scheme'] ?? 'https');
        $origin = $scheme.'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        try {
            $resource = $this->fetcher->fetch($origin.'/robots.txt', 256 * 1024);
        } catch (Throwable) {
            return '';
        }

        if (! $resource->isSuccessful()) {
            return '';
        }

        return $resource->body;
    }

    private function robotsAllows(string $url, string $robots): bool
    {
        if (trim($robots) === '') {
            return true;
        }

        try {
            return (new RobotsPolicy($robots))->allows($url);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<int, array{url: string, type: string, confidence: float, reason: string}>  $candidates
     * @return array<int, array{url: string, type: string, confidence: float, reason: string}>
     */
    private function probeOrder(array $candidates): array
    {
        $order = ['shop' => 0, 'product' => 1, 'category' => 2, 'cart' => 3, 'checkout' => 4, 'account' => 5, 'search' => 6, 'content' => 7];

        usort($candidates, static function (array $a, array $b) use ($order): int {
            return ($order[$a['type']] ?? 9) <=> ($order[$b['type']] ?? 9);
        });

        return $candidates;
    }

    /**
     * @param  array<int, array{url: string, type: string, confidence?: float, reason?: string}>  $candidates
     * @return array<int, array{url: string, type: string, confidence?: float, reason?: string}>
     */
    private function deduplicate(array $candidates): array
    {
        $result = [];
        $seen = [];

        foreach ($candidates as $candidate) {
            $key = $this->candidateKey($candidate['url']);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $result[] = $candidate;
        }

        return $result;
    }

    /**
     * @param  array<int, array{url: string, type: string}>  $plan
     */
    private function planContainsType(array $plan, string $type): bool
    {
        foreach ($plan as $item) {
            if (($item['type'] ?? '') === $type) {
                return true;
            }
        }

        return false;
    }

    private function candidateKey(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = rtrim((string) ($parts['path'] ?? '/'), '/');

        return $host.($path === '' ? '/' : $path).(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function stripFragment(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    private function isCrawlablePath(string $url): bool
    {
        $parts = parse_url($url);
        $path = strtolower((string) ($parts['path'] ?? '/'));
        $query = strtolower((string) ($parts['query'] ?? ''));

        if (preg_match('/\.(?:jpe?g|png|gif|webp|svg|ico|pdf|zip|rar|7z|mp4|mp3|css|js|woff2?|ttf|otf|eot|xml|json|txt)$/i', $path) === 1) {
            return false;
        }

        foreach (['/wp-admin', '/wp-login', '/wp-json', '/feed', '/xmlrpc.php', 'logout', 'add-to-cart=', 'remove_item', 'wc-ajax', '?replytocom='] as $skip) {
            if (str_contains($path, $skip) || str_contains($query, $skip)) {
                return false;
            }
        }

        return true;
    }

    private function isCrawlableAsset(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    private function safeName(string $name): string
    {
        return preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($name)) ?: 'page';
    }

    private function imageExtension(string $body): ?string
    {
        $info = @getimagesizefromstring($body);

        return [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    }

    private function renderPage(FetchedResource $page, string $robots, int $budget): FetchedResource
    {
        $mode = config('site_clone.browser.mode');
        if (! $page->isSuccessful() || ! $page->isHtml() ||
            ($mode !== 'always' && ($mode !== 'auto' || ! $this->isScriptShell($page->body)))) {
            return $page;
        }

        return (new BrowserRenderer($this->fetcher))->render($page, $budget,
            fn (string $url): bool => $this->robotsAllows($url, $robots)
                && ! preg_match('~wp-admin|wp-login|xmlrpc\.php|logout|add-to-cart=|remove_item|wc-ajax~i', rawurldecode($url))
        );
    }

    private function requireStaticHome(string $html): void
    {
        if ($this->isScriptShell($html)) {
            throw new SiteCloneException('首页仅返回 JavaScript 加载框架，无法提取静态内容。请提供已获授权的服务端渲染页面或静态导出地址。', 'dynamic_home');
        }
    }

    private function isScriptShell(string $html): bool
    {
        if (stripos($html, '<script') === false) {
            return false;
        }
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query('//script|//style|//noscript|//template|//head') as $hidden) {
            $hidden->parentNode?->removeChild($hidden);
        }
        $text = html_entity_decode($dom->textContent);

        return ! $xpath->query('//body//a[@href]|//body//img[@src or @data-src or @data-lazy-src]|//body//form')->length
            && preg_match('/^\s*(?:loading|加载中|正在加载)?[.…\s]*$/iu', $text) === 1;
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new SiteCloneException('无法创建仿站工作目录', 'write_failed');
        }
    }
}

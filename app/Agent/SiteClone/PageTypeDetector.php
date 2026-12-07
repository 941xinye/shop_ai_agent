<?php

namespace App\Agent\SiteClone;

/**
 * 页面类型识别：优先读取 WooCommerce body class，其次用 URL 与 DOM 特征启发式判断。
 */
class PageTypeDetector
{
    private const PRIORITY = ['home', 'shop', 'product', 'category', 'cart', 'checkout', 'account', 'search', 'content'];

    /**
     * @return array{type: string, confidence: float, reason: string, is_woocommerce: bool, body_classes: array<int, string>, title: string}
     */
    public function detect(string $url, string $html): array
    {
        $bodyClasses = $this->bodyClasses($html);
        $title = $this->title($html);
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? '/'));
        $query = strtolower((string) (parse_url($url, PHP_URL_QUERY) ?? ''));
        $isWoo = in_array('woocommerce', $bodyClasses, true)
            || in_array('woocommerce-page', $bodyClasses, true)
            || (bool) preg_grep('/^woocommerce-/', $bodyClasses);

        $woo = $this->detectWooCommerce($bodyClasses, $path, $query);

        if ($woo !== null) {
            return [
                'type' => $woo['type'],
                'confidence' => 0.95,
                'reason' => $woo['reason'],
                'is_woocommerce' => true,
                'body_classes' => $bodyClasses,
                'title' => $title,
            ];
        }

        $urlType = $this->guessFromUrl($url);

        if ($urlType !== null && ! in_array($urlType, ['content', 'search'], true)) {
            return [
                'type' => $urlType,
                'confidence' => 0.7,
                'reason' => 'URL 路径匹配：'.$urlType,
                'is_woocommerce' => $isWoo,
                'body_classes' => $bodyClasses,
                'title' => $title,
            ];
        }

        $heuristic = $this->detectHeuristic($html, $path, $query);

        if ($heuristic !== null) {
            $heuristic['is_woocommerce'] = $isWoo;
            $heuristic['body_classes'] = $bodyClasses;
            $heuristic['title'] = $title;

            return $heuristic;
        }

        if ($urlType !== null) {
            return [
                'type' => $urlType,
                'confidence' => $urlType === 'content' ? 0.65 : 0.55,
                'reason' => 'URL 路径匹配：'.$urlType,
                'is_woocommerce' => $isWoo,
                'body_classes' => $bodyClasses,
                'title' => $title,
            ];
        }

        return [
            'type' => 'unknown',
            'confidence' => 0.2,
            'reason' => '未发现 WooCommerce 标记或明确的电商页面特征',
            'is_woocommerce' => $isWoo,
            'body_classes' => $bodyClasses,
            'title' => $title,
        ];
    }

    /**
     * URL 粗分类，供预检阶段优先抓取候选页面。
     */
    public function guessFromUrl(string $url): ?string
    {
        $parts = parse_url($url);
        $path = strtolower((string) ($parts['path'] ?? '/'));
        $query = strtolower((string) ($parts['query'] ?? ''));

        if (str_contains($query, 's=') || preg_match('#/(search|search-results)(/|$)#', $path) === 1) {
            return 'search';
        }

        if (preg_match('#/(cart|basket)(/|$)#', $path) === 1) {
            return 'cart';
        }

        if (preg_match('#/(checkout)(/|$)#', $path) === 1) {
            return 'checkout';
        }

        if (preg_match('#/(my-account|account|login|register)(/|$)#', $path) === 1) {
            return 'account';
        }

        if (preg_match('#/(product|products|item)/([^/]+)#', $path) === 1) {
            return 'product';
        }

        if (preg_match('#/(product-category|product_cat|category|categories|collections?)/#', $path) === 1) {
            return 'category';
        }

        if (preg_match('#/(shop|store|catalog)(/|$)#', $path) === 1) {
            return 'shop';
        }

        if (preg_match('#/(about|about-us|contact|contact-us|faq|shipping|delivery|returns?|refunds?|privacy|terms|policy)#', $path) === 1) {
            return 'content';
        }

        if ($path === '/' || $path === '') {
            return 'home';
        }

        return null;
    }

    /**
     * 按配置的采样数量生成待抓取页面计划。
     *
     * @param  array<int, array{url: string, type: string, confidence?: float, reason?: string}>  $candidates
     * @return array<int, array{url: string, type: string, confidence: float, reason: string}>
     */
    public function buildSamplePlan(array $candidates, ?int $maxPages = null): array
    {
        $samples = (array) config('site_clone.samples', []);
        $limit = $maxPages ?? (int) config('site_clone.crawl.max_pages', 20);
        $plan = [];
        $seen = [];

        foreach (self::PRIORITY as $type) {
            $quota = (int) ($samples[$type] ?? 0);

            if ($quota <= 0) {
                continue;
            }

            $count = 0;

            foreach ($candidates as $candidate) {
                if (count($plan) >= $limit) {
                    break 2;
                }

                $url = (string) ($candidate['url'] ?? '');

                if ($url === '' || isset($seen[$url]) || (string) ($candidate['type'] ?? '') !== $type) {
                    continue;
                }

                if ((float) ($candidate['confidence'] ?? 0) < 0.35) {
                    continue;
                }

                $seen[$url] = true;
                $plan[] = [
                    'url' => $url,
                    'type' => $type,
                    'confidence' => (float) ($candidate['confidence'] ?? 0),
                    'reason' => (string) ($candidate['reason'] ?? ''),
                ];
                $count++;

                if ($count >= $quota) {
                    break;
                }
            }
        }

        return $plan;
    }

    /**
     * @param  array<int, string>  $classes
     * @return array{type: string, reason: string}|null
     */
    private function detectWooCommerce(array $classes, string $path, string $query): ?array
    {
        $has = static fn (string $class): bool => in_array($class, $classes, true);

        if ($has('woocommerce-cart')) {
            return ['type' => 'cart', 'reason' => 'WooCommerce body class: woocommerce-cart'];
        }

        if ($has('woocommerce-checkout')) {
            return ['type' => 'checkout', 'reason' => 'WooCommerce body class: woocommerce-checkout'];
        }

        if ($has('woocommerce-account')) {
            return ['type' => 'account', 'reason' => 'WooCommerce body class: woocommerce-account'];
        }

        if ($has('single-product') || ($has('product') && $has('single'))) {
            return ['type' => 'product', 'reason' => 'WooCommerce body class: single-product'];
        }

        if ($has('product_cat') || $has('tax-product_cat') || $has('product_tag') || $has('product-category')) {
            return ['type' => 'category', 'reason' => 'WooCommerce body class: product_cat'];
        }

        if ($has('search') || $has('search-results')) {
            return ['type' => 'search', 'reason' => 'WooCommerce body class: search'];
        }

        if ($has('post-type-archive-product') || $has('woocommerce-shop')) {
            return ['type' => 'shop', 'reason' => 'WooCommerce body class: post-type-archive-product'];
        }

        if ($has('home') || $has('front-page')) {
            return ['type' => 'home', 'reason' => 'WooCommerce body class: home'];
        }

        if ($has('archive') && ($has('woocommerce-page') || $has('woocommerce'))) {
            return ['type' => 'category', 'reason' => 'WooCommerce archive 页面'];
        }

        // 有些主题不输出 page 类型 class，退回路径判断。
        if ($has('woocommerce-page')) {
            $guessed = $this->guessFromUrl('https://example.test'.$path.($query === '' ? '' : '?'.$query));

            if ($guessed !== null) {
                return ['type' => $guessed, 'reason' => 'WooCommerce 页面结合 URL 判断：'.$guessed];
            }
        }

        return null;
    }

    /**
     * @return array{type: string, confidence: float, reason: string}|null
     */
    private function detectHeuristic(string $html, string $path, string $query): ?array
    {
        $lower = strtolower($html);
        $scores = [
            'product' => 0,
            'shop' => 0,
            'category' => 0,
            'cart' => 0,
            'checkout' => 0,
            'account' => 0,
            'search' => 0,
        ];

        if (str_contains($lower, 'add-to-cart') || str_contains($lower, 'add_to_cart')) {
            $scores['product'] += 3;
            $scores['shop'] += 1;
        }

        if (str_contains($lower, 'single_add_to_cart_button') || preg_match('/class="[^"]*\bproduct\b[^"]*"/', $lower) === 1) {
            $scores['product'] += 2;
        }

        if (str_contains($lower, 'woocommerce-product-gallery') || str_contains($lower, 'product-gallery')) {
            $scores['product'] += 3;
        }

        if (str_contains($lower, 'woocommerce-product-details__short-description') || str_contains($lower, 'product-tabs')) {
            $scores['product'] += 2;
        }

        $productCards = preg_match_all('/class="[^"]*\b(product|product-card|product-item)\b[^"]*"/', $lower);

        if ($productCards >= 3) {
            $scores['shop'] += 3;
            $scores['category'] += 2;
        }

        if (str_contains($lower, 'shop_table') || str_contains($lower, 'cart_item') || str_contains($lower, 'cart-total')) {
            $scores['cart'] += 4;
        }

        if (str_contains($lower, 'billing_first_name') || str_contains($lower, 'woocommerce-checkout') || str_contains($lower, 'checkout-form')) {
            $scores['checkout'] += 4;
        }

        if (str_contains($lower, 'woocommerce-MyAccount-navigation') || str_contains($lower, 'my-account') || str_contains($lower, 'account-navigation')) {
            $scores['account'] += 3;
        }

        if (str_contains($lower, 'search-results') || str_contains($lower, 'search-result')) {
            $scores['search'] += 2;
        }

        if (str_contains($query, 's=')) {
            $scores['search'] += 4;
        }

        if (preg_match('#/(shop|store|catalog)(/|$)#', $path) === 1) {
            $scores['shop'] += 3;
        }

        if (preg_match('#/(product-category|category|collections?)/#', $path) === 1) {
            $scores['category'] += 3;
        }

        arsort($scores);
        $type = (string) array_key_first($scores);
        $score = (int) ($scores[$type] ?? 0);

        if ($score < 2) {
            return null;
        }

        return [
            'type' => $type,
            'confidence' => min(0.85, 0.45 + $score * 0.08),
            'reason' => 'DOM 启发式评分：'.$score,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function bodyClasses(string $html): array
    {
        if (preg_match('/<body\b[^>]*\bclass\s*=\s*["\']([^"\']*)["\']/i', $html, $matches) !== 1) {
            return [];
        }

        $classes = preg_split('/\s+/u', trim($matches[1])) ?: [];

        return array_values(array_filter(array_map('strtolower', $classes)));
    }

    private function title(string $html): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches) === 1) {
            return trim(html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return '';
    }
}

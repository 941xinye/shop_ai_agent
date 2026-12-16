<?php

namespace App\Agent\Team;

use App\Agent\SiteClone\RobotsPolicy;
use App\Agent\SiteClone\SafeUrlFetcher;
use App\Agent\SiteClone\SiteCloneException;
use DomainException;

class ReviewSource
{
    public function __construct(private SafeUrlFetcher $fetcher) {}

    public static function isUrl(string $text): bool
    {
        return (bool) preg_match('~^https?://\S*$~i', trim($text));
    }

    public static function publicUrl(string $url): string
    {
        return preg_split('/[?#]/', trim($url), 2)[0];
    }

    public static function redactLinks(string $text): string
    {
        return preg_replace_callback('~https?://[^\s<>"\']+~iu', fn ($match) => self::publicUrl($match[0]), $text);
    }

    public function fetch(string $url, callable $active): array
    {
        $policies = [];
        try {
            $page = $this->fetcher->fetch(trim($url), min(1048576, (int) config('site_clone.crawl.max_html_bytes', 1048576)), null,
                function (string $current) use (&$policies, $active) {
                    if (! $active()) {
                        throw new DomainException('任务已取消');
                    }
                    $robots = $this->fetcher->normalizeUrl('/robots.txt', $current);
                    if (! isset($policies[$robots])) {
                        $file = $this->fetcher->fetch($robots, 262144);
                        if (! $file->isSuccessful() && ! in_array($file->status, [404, 410], true)) {
                            throw new DomainException('无法确认站点抓取规则，请粘贴评论。');
                        }
                        $policies[$robots] = new RobotsPolicy($file->isSuccessful() ? $file->body : '');
                    }
                    if (! $policies[$robots]->allows($current)) {
                        throw new DomainException('robots.txt 不允许抓取该评论页。');
                    }
                    if (! $active()) {
                        throw new DomainException('任务已取消');
                    }
                });
        } catch (SiteCloneException) {
            throw new DomainException('评论页不可访问或超过抓取限制，请粘贴评论。');
        }
        if (! $page->isSuccessful() || ! $page->isHtml() || trim($page->body) === '') {
            throw new DomainException('请提供公开 HTML 评论页或直接粘贴评论。');
        }
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$page->body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query('//script|//style|//noscript') as $node) {
            $node->parentNode->removeChild($node);
        }
        $lines = [];
        $selector = '@itemprop="reviewBody" or @data-hook="review-body" or contains(concat(" ",normalize-space(@class)," ")," review-text ") or contains(concat(" ",normalize-space(@class)," ")," comment-text ")';
        $seen = [];
        foreach ($xpath->query("//*[$selector][not(ancestor::*[$selector])]") as $node) {
            $container = $xpath->query('ancestor-or-self::*[@data-review-id or @itemprop="review" or @data-hook="review" or starts-with(@id,"comment-") or contains(concat(" ",normalize-space(@class)," ")," review ")][1]', $node)->item(0) ?? $node;
            $id = $container->getAttribute('data-review-id') ?: ($container->getAttribute('id') ?: $container->getNodePath());
            $line = self::redactLinks(trim(preg_replace('/\s+/u', ' ', $node->textContent)));
            $key = mb_strtolower(preg_replace('/[^\pL\pN]/u', '', $line));
            if ($key !== '' && ! isset($seen[$id]) && ! isset($lines[$key])) {
                $lines[$key] = $line;
                $seen[$id] = true;
            }
            if (count($lines) >= 100) {
                break;
            }
        }
        $reviews = mb_substr(implode("\n", array_unique($lines)), 0, 8000);
        if (substr_count($reviews, "\n") < 2) {
            throw new DomainException('[INPUT_MISSING] 未识别到三条静态评论，请逐行粘贴原文。');
        }

        return [$reviews, self::publicUrl($page->finalUrl)];
    }
}

<?php

namespace App\Agent\SiteClone;

use Closure;
use GuzzleHttp\Psr7\Uri;
use Symfony\Component\Process\Process;
use Throwable;

final class BrowserRenderer
{
    public function __construct(private readonly SafeUrlFetcher $fetcher) {}

    /**
     * Replay offline. Only PHP may download missing resources, including redirects.
     *
     * @param  Closure(string):bool  $allowed
     */
    public function render(FetchedResource $page, int $budget, Closure $allowed): FetchedResource
    {
        $url = $page->finalUrl;
        $assets = [];
        $bytes = $page->bytes;
        $limit = (int) config('site_clone.crawl.max_html_bytes');
        $deadline = microtime(true) + 40;
        $origin = static function (string $url): string {
            $uri = new Uri($url);

            return $uri->getScheme().'://'.$uri->getAuthority();
        };
        $guard = function (string $target) use ($allowed, $url, $origin): void {
            if ($origin($target) !== $origin($url) || ! $allowed($target)) {
                throw new SiteCloneException('浏览器资源超出抓取范围', 'browser_scope');
            }
        };

        // A page may need a bundle followed by an API response or a lazy module.
        for ($pass = 0; $pass < 4; $pass++) {
            $process = new Process(['node', base_path('scripts/site-clone-render.mjs')], base_path());
            $process->setInput(json_encode([
                'url' => $url, 'html' => $page->body, 'assets' => $assets,
                'limit' => $limit, 'executablePath' => config('site_clone.browser.path'),
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            $process->setTimeout(15);
            try {
                $process->mustRun();
                $result = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                throw new SiteCloneException('JavaScript 渲染失败，请检查 Node、playwright-core 和 Chrome，或提供静态导出地址。', 'browser_failed');
            }

            $changed = false;
            foreach ($result['missing'] as $assetUrl) {
                $remaining = min($budget - $bytes, (int) config('site_clone.crawl.max_asset_bytes'));
                if ($pass === 3 || $remaining <= 0 || count($assets) >= 12 || microtime(true) >= $deadline) {
                    break;
                }
                if (array_key_exists($assetUrl, $assets)) {
                    continue;
                }
                $assets[$assetUrl] = null;
                try {
                    $guard($assetUrl);
                    $resource = $this->fetcher->fetch($assetUrl, $remaining, beforeRequest: $guard);
                    $bytes += $resource->bytes;
                    if ($resource->isSuccessful()) {
                        $assets[$assetUrl] = ['type' => $resource->contentType, 'data' => base64_encode($resource->body)];
                        $changed = true;
                    }
                } catch (SiteCloneException) {
                    continue;
                }
            }
            if (! $changed) {
                break;
            }
        }

        return new FetchedResource($page->url, $url, $page->status, $page->contentType, $page->headers, $result['body'], $bytes);
    }
}

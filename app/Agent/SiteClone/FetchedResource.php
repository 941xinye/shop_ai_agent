<?php

namespace App\Agent\SiteClone;

/**
 * 一次安全抓取的结果；body 为空时代表内容已流式写入 file。
 */
class FetchedResource
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $url,
        public readonly string $finalUrl,
        public readonly int $status,
        public readonly string $contentType,
        public readonly array $headers,
        public readonly string $body,
        public readonly int $bytes,
        public readonly ?string $file = null,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function isHtml(): bool
    {
        return str_contains($this->contentType, 'text/html') || str_contains($this->contentType, 'application/xhtml');
    }

    public function isCss(): bool
    {
        return str_contains($this->contentType, 'text/css');
    }
}

<?php

namespace App\Agent\SiteClone;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * 清理从源站抓到的 HTML / CSS：移除脚本、事件属性、危险协议与非必要结构。
 */
class CloneSanitizer
{
    private const FORBIDDEN_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'select', 'textarea', 'button',
        'link', 'meta', 'base', 'svg', 'math', 'video', 'audio', 'source', 'track', 'canvas', 'noscript',
        'template', 'applet',
    ];

    private const ALLOWED_ATTRIBUTES = [
        'href', 'src', 'alt', 'title', 'width', 'height', 'colspan', 'rowspan', 'target', 'rel',
    ];

    public function html(string $html): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="sa-sanitize-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return '';
        }

        $root = $document->getElementById('sa-sanitize-root');

        if (! $root instanceof DOMElement) {
            return '';
        }

        $this->cleanNode($root);

        $result = '';

        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return trim($result);
    }

    public function text(string $html): string
    {
        $text = strip_tags($this->html($html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    public function css(string $css): string
    {
        $css = preg_replace('/@import\s+[^;]+;/i', '', $css) ?? $css;
        $css = preg_replace('/expression\s*\([^)]*\)/i', '', $css) ?? $css;
        $css = preg_replace('/\b(?:javascript|vbscript)\s*:/i', '', $css) ?? $css;
        $css = preg_replace('/-moz-binding\s*:[^;]+;/i', '', $css) ?? $css;
        $css = preg_replace('/behavior\s*:[^;]+;/i', '', $css) ?? $css;

        return preg_replace_callback('/url\s*\(\s*(["\']?)(.*?)\1\s*\)/i', function (array $matches): string {
            $url = trim($matches[2]);

            if (preg_match('#^(https?:)?//#i', $url) === 1 || str_starts_with($url, 'data:image/')) {
                return 'url('.$matches[1].$url.$matches[1].')';
            }

            return 'none';
        }, $css) ?? $css;
    }

    private function cleanNode(DOMNode $node): void
    {
        if ($node instanceof DOMElement && in_array(strtolower($node->nodeName), self::FORBIDDEN_TAGS, true)) {
            $node->parentNode?->removeChild($node);

            return;
        }

        if ($node instanceof DOMElement) {
            $this->cleanAttributes($node);
        }

        if ($node->hasChildNodes()) {
            // 复制为数组，避免遍历中删除节点导致跳过。
            $children = [];

            foreach ($node->childNodes as $child) {
                $children[] = $child;
            }

            foreach ($children as $child) {
                if ($child instanceof \DOMComment) {
                    $node->removeChild($child);

                    continue;
                }

                $this->cleanNode($child);
            }
        }
    }

    private function cleanAttributes(DOMElement $element): void
    {
        $attributes = [];

        foreach ($element->attributes as $attribute) {
            $attributes[] = $attribute->nodeName;
        }

        foreach ($attributes as $name) {
            $lower = strtolower($name);
            $value = (string) $element->getAttribute($name);

            if (! in_array($lower, self::ALLOWED_ATTRIBUTES, true) || str_starts_with($lower, 'on')) {
                $element->removeAttribute($name);

                continue;
            }

            if (in_array($lower, ['href', 'src'], true) && ! $this->safeUrl($value, $lower === 'src')) {
                $element->removeAttribute($name);
            }
        }

        if (strtolower($element->nodeName) === 'a' && $element->hasAttribute('href')) {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private function safeUrl(string $url, bool $image): bool
    {
        $url = trim($url);

        if ($url === '') {
            return false;
        }

        if (str_starts_with($url, '#') || str_starts_with($url, '/')) {
            return true;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($image && $scheme === 'data') {
            return preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $url) === 1;
        }

        return in_array($scheme, ['http', 'https', 'mailto', 'tel'], true);
    }
}

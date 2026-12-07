<?php

namespace App\Agent\SiteClone;

use Sabberworm\CSS\CSSList\AtRuleBlockList;
use Sabberworm\CSS\CSSList\CSSList;
use Sabberworm\CSS\OutputFormat;
use Sabberworm\CSS\Parser;
use Sabberworm\CSS\Property\Declaration;
use Sabberworm\CSS\RuleSet\DeclarationBlock;
use Throwable;

/**
 * 从源站 CSS 提取设计令牌。
 *
 * 判定顺序：:root 变量 → 关键选择器声明 → 内置默认值；
 * 使用默认值的令牌会写入 inferred，报告中明确标注为推断项。
 *
 * 所有外部 CSS 都会先经过 CloneSanitizer::css() 以移除 expression、
 * javascript:、@import、behavior、-moz-binding 和非 http/https 的 url()，
 * 避免被入侵的源站把恶意值注入到生成主题的 tokens.css。
 */
class DesignTokenExtractor
{
    private const DEFAULTS = [
        'colors' => [
            'primary' => '#2563eb',
            'accent' => '#0ea5e9',
            'text' => '#1f2937',
            'background' => '#ffffff',
            'border' => '#e5e7eb',
            'price' => '#111827',
            'sale' => '#dc2626',
        ],
        'fonts' => [
            'body' => ['family' => 'system-ui, -apple-system, "Segoe UI", sans-serif', 'size' => '16px', 'weight' => '400', 'line_height' => '1.6', 'letter_spacing' => '0'],
            'heading' => ['family' => 'system-ui, -apple-system, "Segoe UI", sans-serif', 'size' => '32px', 'weight' => '700', 'line_height' => '1.25', 'letter_spacing' => '0'],
            'button' => ['family' => 'inherit', 'size' => '15px', 'weight' => '600', 'line_height' => '1.2', 'letter_spacing' => '0'],
            'price' => ['family' => 'inherit', 'size' => '18px', 'weight' => '600', 'line_height' => '1.3', 'letter_spacing' => '0'],
        ],
        'layout' => ['container_width' => '1200px', 'section_spacing' => '64px', 'grid_gap' => '24px', 'card_padding' => '16px'],
        'shape' => ['radius' => '6px', 'shadow' => 'none', 'border_width' => '1px', 'button_padding' => '12px 24px', 'button_height' => '44px'],
        'breakpoints' => ['mobile' => 576, 'tablet' => 992],
    ];

    public function __construct(private ?CloneSanitizer $sanitizer = null) {}

    private function sanitizer(): CloneSanitizer
    {
        return $this->sanitizer ?? new CloneSanitizer();
    }

    /**
     * @param  array<int, string>  $cssChunks
     * @return array<string, mixed>
     */
    public function extract(array $cssChunks, string $inlineCss = ''): array
    {
        $rules = [];
        $variables = [];
        $breakpoints = [];
        $warnings = [];

        foreach (array_filter(array_merge($cssChunks, [$inlineCss]), static fn ($css): bool => is_string($css) && trim($css) !== '') as $css) {
            $css = $this->sanitizer()->css($css);

            if (trim($css) === '') {
                continue;
            }

            try {
                $document = (new Parser($css))->parse();
                $this->collectRules($document, $rules, $variables, $breakpoints, false);
            } catch (Throwable $e) {
                $warnings[] = 'CSS 解析跳过：'.mb_substr($e->getMessage(), 0, 120);
            }
        }

        $tokens = [
            'colors' => [
                'primary' => $this->colorToken($variables, ['primary', 'brand', 'main'], ['body'], 'background-color')
                    ?? $this->colorToken($variables, ['accent', 'secondary'], ['a'], 'color')
                    ?? $this->pickColor($rules, ['.button', '.btn', 'button[type="submit"]', '.single_add_to_cart_button', '.wp-block-button__link'], 'background-color')
                    ?? self::DEFAULTS['colors']['primary'],
                'accent' => $this->colorToken($variables, ['accent', 'secondary', 'highlight'], [], '')
                    ?? $this->pickColor($rules, ['a', 'a:hover', 'button.link'], 'color')
                    ?? self::DEFAULTS['colors']['accent'],
                'text' => $this->colorToken($variables, ['text', 'foreground'], ['body'], 'color')
                    ?? $this->pickColor($rules, ['body'], 'color')
                    ?? self::DEFAULTS['colors']['text'],
                'background' => $this->colorToken($variables, ['background', 'bg', 'surface'], ['body'], 'background-color')
                    ?? $this->pickColor($rules, ['body', 'html'], 'background-color')
                    ?? $this->pickColor($rules, ['body'], 'background')
                    ?? self::DEFAULTS['colors']['background'],
                'border' => $this->colorToken($variables, ['border'], ['body'], 'border-color')
                    ?? $this->pickColor($rules, ['.product', '.card', '.product-card', 'input', '.form-row input'], 'border-color')
                    ?? self::DEFAULTS['colors']['border'],
                'price' => $this->colorToken($variables, ['price'], ['.price', '.woocommerce-Price-amount'], 'color')
                    ?? $this->pickColor($rules, ['.price', '.woocommerce-Price-amount'], 'color')
                    ?? $this->pickColor($rules, ['body'], 'color')
                    ?? self::DEFAULTS['colors']['price'],
                'sale' => $this->colorToken($variables, ['sale', 'discount', 'promo'], ['ins', '.price ins'], 'color')
                    ?? $this->pickColor($rules, ['ins', '.price ins', '.sale-price', '.product .onsale', '.onsale'], 'color')
                    ?? self::DEFAULTS['colors']['sale'],
            ],
            'fonts' => [
                'body' => $this->fontToken($variables, $rules, 'body', self::DEFAULTS['fonts']['body']),
                'heading' => $this->fontToken($variables, $rules, 'h1', self::DEFAULTS['fonts']['heading'], ['h1', 'h2', '.site-title']),
                'button' => $this->fontToken($variables, $rules, '.button', self::DEFAULTS['fonts']['button'], ['.button', '.btn', 'button[type="submit"]', '.single_add_to_cart_button']),
                'price' => $this->fontToken($variables, $rules, '.price', self::DEFAULTS['fonts']['price'], ['.price', '.woocommerce-Price-amount']),
            ],
            'layout' => [
                'container_width' => $this->sizeToken($rules, ['.container', '.site-content', '.wrapper', '.ast-container', '.elementor-container', '.site-container'], 'max-width')
                    ?? self::DEFAULTS['layout']['container_width'],
                'section_spacing' => $this->sizeToken($rules, ['section', '.section', '.site-main', 'main'], 'padding-top')
                    ?? $this->sizeToken($rules, ['section', '.section'], 'margin-bottom')
                    ?? self::DEFAULTS['layout']['section_spacing'],
                'grid_gap' => $this->sizeToken($rules, ['.products', '.product-grid', '.shop-grid', '.woocommerce ul.products'], 'gap')
                    ?? $this->sizeToken($rules, ['.products', '.product-grid'], 'grid-gap')
                    ?? self::DEFAULTS['layout']['grid_gap'],
                'card_padding' => $this->sizeToken($rules, ['.product', '.product-card', '.card'], 'padding')
                    ?? self::DEFAULTS['layout']['card_padding'],
            ],
            'shape' => [
                'radius' => $this->sizeToken($rules, ['.button', '.btn', 'button[type="submit"]', '.single_add_to_cart_button'], 'border-radius')
                    ?? $this->sizeToken($rules, ['.product', '.product-card', '.card', 'input'], 'border-radius')
                    ?? self::DEFAULTS['shape']['radius'],
                'shadow' => $this->valueToken($rules, ['.product', '.product-card', '.card', '.button', '.btn'], 'box-shadow')
                    ?? self::DEFAULTS['shape']['shadow'],
                'border_width' => $this->sizeToken($rules, ['.product', '.product-card', '.card', 'input'], 'border-width')
                    ?? self::DEFAULTS['shape']['border_width'],
                'button_padding' => $this->valueToken($rules, ['.button', '.btn', 'button[type="submit"]', '.single_add_to_cart_button'], 'padding')
                    ?? self::DEFAULTS['shape']['button_padding'],
                'button_height' => $this->sizeToken($rules, ['.button', '.btn', 'button[type="submit"]', '.single_add_to_cart_button'], 'height')
                    ?? self::DEFAULTS['shape']['button_height'],
            ],
            'breakpoints' => [
                'mobile' => $this->nearestBreakpoint($breakpoints, 576),
                'tablet' => $this->nearestBreakpoint($breakpoints, 992),
            ],
            'palette' => $this->palette($rules),
            'warnings' => $warnings,
        ];

        $tokens['inferred'] = $this->inferredTokens($tokens);

        return $tokens;
    }

    /**
     * 生成可注入主题的 CSS 变量。
     *
     * @param  array<string, mixed>  $tokens
     */
    public function cssVariables(array $tokens): string
    {
        $colors = (array) ($tokens['colors'] ?? []);
        $fonts = (array) ($tokens['fonts'] ?? []);
        $layout = (array) ($tokens['layout'] ?? []);
        $shape = (array) ($tokens['shape'] ?? []);

        $lines = [
            ':root {',
            '  --sa-color-primary: '.$this->safeCssValue($colors['primary'] ?? '#2563eb').';',
            '  --sa-color-accent: '.$this->safeCssValue($colors['accent'] ?? '#0ea5e9').';',
            '  --sa-color-text: '.$this->safeCssValue($colors['text'] ?? '#1f2937').';',
            '  --sa-color-background: '.$this->safeCssValue($colors['background'] ?? '#ffffff').';',
            '  --sa-color-border: '.$this->safeCssValue($colors['border'] ?? '#e5e7eb').';',
            '  --sa-color-price: '.$this->safeCssValue($colors['price'] ?? '#111827').';',
            '  --sa-color-sale: '.$this->safeCssValue($colors['sale'] ?? '#dc2626').';',
        ];

        foreach (['body', 'heading', 'button', 'price'] as $role) {
            $font = (array) ($fonts[$role] ?? []);

            foreach (['family', 'size', 'weight', 'line_height', 'letter_spacing'] as $key) {
                $lines[] = '  --sa-font-'.$role.'-'.str_replace('_', '-', $key).': '.$this->safeCssValue((string) ($font[$key] ?? '')).';';
            }
        }

        foreach ($layout as $key => $value) {
            $lines[] = '  --sa-layout-'.str_replace('_', '-', (string) $key).': '.$this->safeCssValue((string) $value).';';
        }

        foreach ($shape as $key => $value) {
            $lines[] = '  --sa-shape-'.str_replace('_', '-', (string) $key).': '.$this->safeCssValue((string) $value).';';
        }

        $lines[] = '}';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @param  array<string, string>  $variables
     * @param  array<int, int>  $breakpoints
     */
    private function collectRules(CSSList $list, array &$rules, array &$variables, array &$breakpoints, bool $inMedia): void
    {
        foreach ($list->getContents() as $item) {
            if ($item instanceof AtRuleBlockList) {
                $name = strtolower($item->atRuleName());

                if ($name === 'media') {
                    preg_match_all('/(\d+(?:\.\d+)?)px/i', $item->atRuleArgs(), $matches);

                    foreach ((array) ($matches[1] ?? []) as $px) {
                        $breakpoints[] = (int) round((float) $px);
                    }
                }

                if (in_array($name, ['media', 'supports', 'layer'], true)) {
                    $this->collectRules($item, $rules, $variables, $breakpoints, $inMedia || $name === 'media');
                }

                continue;
            }

            if (! $item instanceof DeclarationBlock) {
                continue;
            }

            $selectors = [];

            foreach ($item->getSelectors() as $selector) {
                $selectors[] = strtolower(trim($selector->getSelector()));
            }

            $declarations = [];

            foreach ($item->getDeclarations() as $declaration) {
                if (! $declaration instanceof Declaration) {
                    continue;
                }

                $property = strtolower($declaration->getPropertyName());
                $value = $this->declarationValue($declaration);

                if ($property === '' || $value === '') {
                    continue;
                }

                $declarations[$property] = $value;

                if (str_starts_with($property, '--') && in_array(':root', $selectors, true)) {
                    $variables[$property] = $value;
                }
            }

            if ($declarations !== []) {
                $rules[] = ['selectors' => $selectors, 'declarations' => $declarations, 'media' => $inMedia];
            }
        }
    }

    private function declarationValue(Declaration $declaration): string
    {
        $value = $declaration->getValue();

        if ($value === null) {
            return '';
        }

        if (is_object($value) && method_exists($value, 'render')) {
            try {
                return trim($value->render(OutputFormat::createCompact()));
            } catch (Throwable) {
                return '';
            }
        }

        return trim((string) $value);
    }

    /**
     * @param  array<string, string>  $variables
     * @param  array<int, string>  $names
     * @param  array<int, string>  $selectors
     */
    private function colorToken(array $variables, array $names, array $selectors, string $property): ?string
    {
        foreach ($variables as $name => $value) {
            $lower = strtolower($name);

            foreach ($names as $needle) {
                if (str_contains($lower, $needle) && ($color = $this->extractColor($value)) !== null) {
                    return $color;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @param  array<int, string>  $selectors
     */
    private function pickColor(array $rules, array $selectors, string $property): ?string
    {
        $value = $this->valueToken($rules, $selectors, $property);

        return $value === null ? null : $this->extractColor($value);
    }

    /**
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @param  array<int, string>  $selectors
     */
    private function valueToken(array $rules, array $selectors, string $property): ?string
    {
        $fallback = null;

        foreach ($rules as $rule) {
            $value = $rule['declarations'][$property] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            foreach ($rule['selectors'] as $selector) {
                foreach ($selectors as $needle) {
                    if ($needle !== '' && str_contains($selector, strtolower($needle))) {
                        if (! $rule['media']) {
                            return $value;
                        }

                        $fallback = $value;
                    }
                }
            }
        }

        return $fallback;
    }

    /**
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @param  array<int, string>  $selectors
     */
    private function sizeToken(array $rules, array $selectors, string $property): ?string
    {
        $value = $this->valueToken($rules, $selectors, $property);

        if ($value === null) {
            return null;
        }

        if (preg_match('/(\d+(?:\.\d+)?(?:px|rem|em|%|vh|vw))/i', $value, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @param  array<string, string>  $variables
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @param  array<int, string>  $selectors
     * @param  array<string, string>  $defaults
     * @return array<string, string>
     */
    private function fontToken(array $variables, array $rules, string $prefix, array $defaults, ?array $selectors = null): array
    {
        $selectors = $selectors ?? [$prefix];
        $family = $this->varOrValue($variables, $rules, $selectors, 'font-family', 'family', $prefix);
        $size = $this->varOrValue($variables, $rules, $selectors, 'font-size', 'size', $prefix);
        $weight = $this->varOrValue($variables, $rules, $selectors, 'font-weight', 'weight', $prefix);
        $lineHeight = $this->varOrValue($variables, $rules, $selectors, 'line-height', 'line-height', $prefix);
        $spacing = $this->varOrValue($variables, $rules, $selectors, 'letter-spacing', 'letter-spacing', $prefix);

        return [
            'family' => $family ?? $defaults['family'],
            'size' => $size ?? $defaults['size'],
            'weight' => $weight ?? $defaults['weight'],
            'line_height' => $lineHeight ?? $defaults['line_height'],
            'letter_spacing' => $spacing ?? $defaults['letter_spacing'],
        ];
    }

    /**
     * @param  array<string, string>  $variables
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @param  array<int, string>  $selectors
     */
    private function varOrValue(array $variables, array $rules, array $selectors, string $property, string $varNeedle, string $prefix): ?string
    {
        foreach ($variables as $name => $value) {
            $lower = strtolower($name);

            if (str_contains($lower, $varNeedle) && str_contains($lower, str_replace(['.', '#'], '', $prefix))) {
                return trim($value);
            }
        }

        return $this->valueToken($rules, $selectors, $property);
    }

    private function extractColor(string $value): ?string
    {
        if (preg_match('/#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{3,4})\b/i', $value, $matches) === 1) {
            return $this->expandHex($matches[0]);
        }

        if (preg_match('/(?:rgba?|hsla?)\([^)]*\)/i', $value, $matches) === 1) {
            return $matches[0];
        }

        if (preg_match('/\b(white|black|transparent|currentcolor)\b/i', $value, $matches) === 1) {
            return strtolower($matches[0]);
        }

        return null;
    }

    private function expandHex(string $hex): string
    {
        $hex = strtolower($hex);
        $digits = substr($hex, 1);

        if (strlen($digits) === 3) {
            return '#'.$digits[0].$digits[0].$digits[1].$digits[1].$digits[2].$digits[2];
        }

        if (strlen($digits) === 4) {
            return '#'.$digits[0].$digits[0].$digits[1].$digits[1].$digits[2].$digits[2].$digits[3].$digits[3];
        }

        return $hex;
    }

    /**
     * @param  array<int, array{selectors: array<int, string>, declarations: array<string, string>, media: bool}>  $rules
     * @return array<int, string>
     */
    private function palette(array $rules): array
    {
        $colors = [];

        foreach ($rules as $rule) {
            foreach ($rule['declarations'] as $property => $value) {
                if (! str_contains($property, 'color') && ! str_contains($property, 'background') && ! str_contains($property, 'border')) {
                    continue;
                }

                $color = $this->extractColor($value);

                if ($color !== null) {
                    $colors[$color] = true;
                }
            }
        }

        return array_slice(array_keys($colors), 0, 12);
    }

    /**
     * @param  array<int, int>  $breakpoints
     */
    private function nearestBreakpoint(array $breakpoints, int $default): int
    {
        if ($breakpoints === []) {
            return $default;
        }

        $best = $default;
        $distance = PHP_INT_MAX;

        foreach ($breakpoints as $breakpoint) {
            if ($breakpoint < 320 || $breakpoint > 1600) {
                continue;
            }

            $current = abs($breakpoint - $default);

            if ($current < $distance) {
                $distance = $current;
                $best = $breakpoint;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $tokens
     * @return array<int, string>
     */
    private function inferredTokens(array $tokens): array
    {
        $inferred = [];

        foreach (self::DEFAULTS['colors'] as $key => $default) {
            if (($tokens['colors'][$key] ?? null) === $default) {
                $inferred[] = 'colors.'.$key;
            }
        }

        foreach (self::DEFAULTS['layout'] as $key => $default) {
            if (($tokens['layout'][$key] ?? null) === $default) {
                $inferred[] = 'layout.'.$key;
            }
        }

        foreach (self::DEFAULTS['shape'] as $key => $default) {
            if (($tokens['shape'][$key] ?? null) === $default) {
                $inferred[] = 'shape.'.$key;
            }
        }

        return $inferred;
    }

    private function safeCssValue(string $value): string
    {
        $value = str_replace(['<', '>', '{', '}', ';', "\n", "\r"], '', trim($value));

        return $value === '' ? 'inherit' : mb_substr($value, 0, 300);
    }
}

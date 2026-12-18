<?php

namespace App\Agent\SiteClone;

use DOMDocument;
use DOMXPath;

final class ProductExtractor
{
    public function __construct(private readonly SafeUrlFetcher $fetcher) {}

    public function extract(string $html, string $url): ?array
    {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $first = static fn (string $query): string => trim($xpath->evaluate("string(($query)[1])"));
        $schema = [];
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode($script->textContent, true, 32);
            if (! is_array($data)) {
                continue;
            }
            foreach ((array) ($data['@graph'] ?? (array_is_list($data) ? $data : [$data])) as $node) {
                if (! is_array($node)) {
                    continue;
                }
                $types = (array) ($node['@type'] ?? []);
                if (in_array('ProductGroup', $types, true)) {
                    $schema = $node;
                    break 2;
                }
                if (! $schema && in_array('Product', $types, true)) {
                    $schema = $node;
                }
            }
        }

        $name = $this->text($schema['name'] ?? $first('//h1 | //meta[@property="og:title"]/@content'));
        if ($name === '') {
            return null;
        }
        $offer = $this->offer($schema);
        if (! isset($offer['priceSpecification']['price'])) {
            $offer['price'] ??= $first('//meta[@property="product:price:amount" or @itemprop="price"]/@content');
        }
        $offer['priceCurrency'] ??= $first('//meta[@property="product:price:currency" or @itemprop="priceCurrency"]/@content');
        $sku = $this->text($schema['sku'] ?? $schema['productGroupID'] ?? $first('//*[contains(concat(" ",normalize-space(@class)," ")," sku ")]'), 96);
        $base = $this->pricing($offer);
        $images = $this->images($schema['image'] ?? [], $url);
        foreach ($xpath->query('//*[contains(@class,"woocommerce-product-gallery")]//img | //meta[@property="og:image"]') as $img) {
            $src = $img->getAttribute('data-large_image') ?: $img->getAttribute('data-src') ?: $img->getAttribute('src') ?: $img->getAttribute('content');
            $images = array_merge($images, $this->images($src, $url));
        }

        $raw = $first('//*[@data-product_variations]/@data-product_variations');
        $woo = json_decode($raw, true, 32);
        $variants = [];
        $attributes = [];
        $seen = [];
        $rows = is_array($woo) && $woo ? $woo : ($schema['hasVariant'] ?? []);
        if (! is_array($rows) || count($rows) > 50 || ($raw === 'false' && ! $rows)) {
            return null;
        }
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return null;
            }
            $options = [];
            if ($woo) {
                foreach ((array) ($row['attributes'] ?? []) as $key => $value) {
                    $key = preg_replace('/^attribute_(pa_)?/', '', (string) $key);
                    $options[$key] = $this->text(rawurldecode($this->text($value)), 80);
                }
                $variantOffer = [
                    'price' => $row['display_price'] ?? null,
                    'regular' => $row['display_regular_price'] ?? null,
                    'availability' => isset($row['is_in_stock']) ? ($row['is_in_stock'] ? 'InStock' : 'OutOfStock') : '',
                ];
                $image = $row['image']['full_src'] ?? $row['image']['src'] ?? '';
            } else {
                foreach (['color', 'size', 'material', 'pattern', 'style'] as $key) {
                    if (isset($row[$key])) {
                        $options[$key] = $this->text($row[$key], 80);
                    }
                }
                $variantOffer = $this->offer($row);
                $image = $row['image'] ?? [];
            }
            $pricing = $this->pricing($variantOffer);
            $pricing['currency'] = $pricing['currency'] ?: $base['currency'];
            ksort($options);
            $signature = json_encode($options);
            if (! $options || count($options) > 8 || isset($seen[$signature]) || $pricing['regular_price'] === '') {
                return null;
            }
            $seen[$signature] = true;
            foreach ($options as $key => $value) {
                if (! preg_match('/^[a-z0-9_-]{1,40}$/D', (string) $key) || $value === '' || str_contains($value, '|')) {
                    return null;
                }
                $attributes[$key][] = $value;
            }
            if (array_keys($attributes) !== array_keys($options) || ($variants && array_keys($variants[0]['options']) !== array_keys($options))) {
                return null;
            }
            $variants[] = $pricing + ['options' => $options, 'sku' => $this->text($row['sku'] ?? '', 96), 'images' => array_slice($this->images($image, $url), 0, 1)];
        }
        if (! $variants && ($base['regular_price'] === '' || isset($schema['hasVariant']) || $raw !== '')) {
            return null;
        }
        $currencies = array_unique(array_filter(array_column([$base, ...$variants], 'currency')));
        if (count($currencies) > 1) {
            return null;
        }
        $base['currency'] = reset($currencies) ?: '';
        $category = $schema['category'] ?? $first('//*[contains(@class,"posted_in")]//a');
        $description = $schema['description'] ?? $first('//*[@id="tab-description"] | //*[contains(@class,"woocommerce-product-details__short-description")] | //meta[@property="og:description"]/@content');

        return $base + [
            'name' => $name, 'sku' => $sku, 'slug' => 'source-'.substr(hash('sha256', $url), 0, 16),
            'description' => htmlspecialchars($this->text($description, 8000), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'category_name' => $this->text(is_array($category) ? ($category['name'] ?? $category[0] ?? '') : $category),
            'images' => array_slice(array_values(array_unique($images)), 0, 8),
            'attributes' => array_map(static fn ($values) => array_values(array_unique($values)), $attributes),
            'variants' => $variants,
        ];
    }

    private function offer(array $product): array
    {
        $offers = $product['offers'] ?? [];
        if (! is_array($offers)) {
            return [];
        }

        return array_is_list($offers) ? (count($offers) === 1 && is_array($offers[0]) ? $offers[0] : []) : $offers;
    }

    private function pricing(array $offer): array
    {
        $price = $this->decimal($offer['price'] ?? $offer['priceSpecification']['price'] ?? null);
        $regular = $this->decimal($offer['regular'] ?? null);
        foreach ((array) ($offer['priceSpecification'] ?? []) as $spec) {
            if (is_array($spec) && str_ends_with($this->text($spec['priceType'] ?? ''), 'StrikethroughPrice')) {
                $regular = $this->decimal($spec['price'] ?? null);
            }
        }
        $sale = $price !== '' && (float) $regular > (float) $price;
        $availability = basename($this->text($offer['availability'] ?? ''));
        $quantity = $offer['inventoryLevel']['value'] ?? $offer['inventoryLevel'] ?? null;
        $quantity = is_scalar($quantity) && preg_match('/^\d{1,8}$/D', (string) $quantity) ? (int) $quantity : null;
        $currency = strtoupper($this->text($offer['priceCurrency'] ?? ''));

        return [
            'regular_price' => $sale ? $regular : $price, 'sale_price' => $sale ? $price : '',
            'currency' => preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : '',
            'stock' => $quantity,
            'stock_status' => $quantity === 0 || in_array($availability, ['OutOfStock', 'SoldOut', 'Discontinued'], true) ? 'outofstock' : ($quantity > 0 || $availability === 'InStock' ? 'instock' : 'unknown'),
        ];
    }

    private function decimal(mixed $value): string
    {
        return is_scalar($value) && ! is_bool($value) && preg_match('/^\d{1,10}(?:\.\d{1,6})?$/D', (string) $value) ? (string) $value : '';
    }

    private function text(mixed $value, int $limit = 180): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $text = (new CloneSanitizer)->text((string) $value);
        $text = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', $text);

        return mb_substr(str_replace(['[', ']'], ['［', '］'], $text), 0, $limit);
    }

    private function images(mixed $images, string $url): array
    {
        $result = [];
        if (is_array($images) && ! array_is_list($images)) {
            $images = [$images];
        }
        foreach (array_slice((array) $images, 0, 8) as $image) {
            $src = is_array($image) ? ($image['url'] ?? $image['contentUrl'] ?? '') : $image;
            if (! is_string($src) || $src === '' || strlen($src) > 2048) {
                continue;
            }
            try {
                $result[] = explode('#', $this->fetcher->normalizeUrl($src, $url))[0];
            } catch (SiteCloneException) {
                continue;
            }
        }

        return $result;
    }
}

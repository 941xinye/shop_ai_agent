<?php

namespace App\Agent\Team\Contracts;

use DomainException;

final class ProductBrief
{
    // Only shop-supplied facts are eligible. Marketing copy and review quotes are not product facts.
    public static function build(array $product, array $site, array $issues, string $locale): array
    {
        $specs = array_values(array_unique($product['specs']));
        $brief = [
            'brief_version' => '1B.2', 'source_agent' => 'geo', 'updated_at' => now()->toIso8601String(),
            'product_name' => $product['name'], 'sku' => $product['sku'], 'store' => $product['store'], 'permalink' => $product['permalink'],
            'locale' => $locale, 'platform' => 'woocommerce', 'target_market' => $site['target_market'] ?? null,
            'core_selling_point' => $specs[0] ?? null, 'secondary_points' => array_slice($specs, 1, 5),
            'spec_table' => $specs, 'forbidden_words' => $site['forbidden_words'] ?? [],
            'usage_scope_confirmed' => $site['usage_scope_by_sku'][$product['sku']] ?? [],
            'authorized_brands' => $site['authorized_brands_by_sku'][$product['sku']] ?? [],
            'monitored_brands' => $site['monitored_brands'] ?? [],
            'monitored_scenes' => $site['monitored_scenes'] ?? [],
            'package_content' => $site['package_content_by_sku'][$product['sku']] ?? null,
            'warranty' => $site['warranty_by_sku'][$product['sku']] ?? null,
            'review_insights' => $issues,
        ];
        foreach (['usage_scope_confirmed', 'forbidden_words', 'authorized_brands', 'monitored_brands', 'monitored_scenes'] as $key) {
            if (! is_array($brief[$key]) || ! array_is_list($brief[$key]) || array_filter($brief[$key], fn ($value) => ! is_string($value) || trim($value) === '')) {
                throw new DomainException("[INPUT_MISSING] 配置错误：{$key}");
            }
        }
        foreach (['package_content', 'warranty'] as $key) {
            if ($brief[$key] !== null && ! is_string($brief[$key])) {
                throw new DomainException("[INPUT_MISSING] 配置错误：{$key}");
            }
        }
        // A term approved for one SKU is not automatically approved for any other SKU.
        foreach (['authorized_brands_by_sku' => 'monitored_brands', 'usage_scope_by_sku' => 'monitored_scenes'] as $map => $catalog) {
            foreach ($site[$map] ?? [] as $terms) {
                if (is_array($terms)) {
                    $brief[$catalog] = array_values(array_unique(array_merge($brief[$catalog], array_filter($terms, 'is_string'))));
                }
            }
        }
        $brief['missing_fields'] = self::missing($brief);
        $brief['ready_for_downstream'] = $brief['missing_fields'] === [];

        return $brief;
    }

    private static function missing(array $brief): array
    {
        $missing = [];
        foreach (['product_name', 'target_market', 'platform', 'core_selling_point'] as $field) {
            if (! is_string($brief[$field] ?? null) || trim($brief[$field]) === '') {
                $missing[] = $field;
            }
        }
        foreach (['spec_table' => 1, 'secondary_points' => 3, 'forbidden_words' => 0, 'usage_scope_confirmed' => 1] as $key => $minimum) {
            $values = $brief[$key] ?? null;
            if (! is_array($values) || ! array_is_list($values) || array_filter($values, fn ($v) => ! is_string($v) || trim($v) === '')
                || count(array_unique($values)) < $minimum || ($key === 'secondary_points' && count($values) > 5)) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    public static function requireReady(array $brief): void
    {
        $missing = self::missing($brief);
        if ($missing) {
            throw new DomainException('[UPSTREAM_MISSING] '.implode(', ', $missing));
        }
        $points = [$brief['core_selling_point'], ...$brief['secondary_points']];
        if (count($points) !== count(array_unique($points)) || array_diff($points, $brief['spec_table'])) {
            throw new DomainException('[UPSTREAM_MISSING] 卖点缺少独立参数依据。');
        }
    }
}

<?php

namespace App\Agent\Team;

use App\Agent\Team\Compliance\ComplianceGuard;
use DomainException;

final class ListingDraft
{
    public static function fields(): array
    {
        $strings = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'titles' => $strings + ['minItems' => 3, 'maxItems' => 3, 'uniqueItems' => true],
            'short_description' => ['type' => 'string', 'maxLength' => 300],
            'body' => ['type' => 'string', 'maxLength' => 2800],
            'keywords' => ['type' => 'object', 'required' => ['primary', 'secondary', 'long_tail'],
                'properties' => array_fill_keys(['primary', 'secondary', 'long_tail'], $strings)],
            'brands' => $strings, 'scenes' => $strings,
        ];
    }

    private static function strings(mixed $value, int $min, int $max, int $limit): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $min || count($value) > $max) {
            throw new DomainException('INVALID_LIST');
        }
        $seen = [];
        $out = [];
        foreach ($value as $text) {
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > $limit) {
                throw new DomainException('INVALID_TEXT');
            }
            $clean = trim($text);
            $key = mb_strtolower(preg_replace('/[\s\pP]+/u', '', $clean));
            if ($key === '' || isset($seen[$key])) {
                throw new DomainException('REPEATED_OR_EMPTY_VALUE');
            }
            $seen[$key] = true;
            $out[] = $clean;
        }

        return $out;
    }

    public static function validate(array $raw, array $brief): array
    {
        $titles = self::strings($raw['titles'] ?? null, 3, 3, 180);
        [$short] = self::strings([$raw['short_description'] ?? null], 1, 1, 300);
        [$body] = self::strings([$raw['body'] ?? null], 1, 1, 2800);
        $brands = self::strings($raw['brands'] ?? null, 0, 10, 80);
        $scenes = self::strings($raw['scenes'] ?? null, 0, 10, 100);
        $keywords = [];
        foreach (['primary', 'secondary', 'long_tail'] as $type) {
            $keywords[$type] = self::strings($raw['keywords'][$type] ?? null, 1, 8, 100);
        }
        $checks = array_map(fn ($title) => ListingLint::check($title, $brief['product_name']), $titles);
        $parts = [...$titles, $short, $body, ...$brands, ...$scenes, ...array_merge(...array_values($keywords))];
        $text = implode("\n", $parts);
        $scan = ComplianceGuard::scan($text, $brief['forbidden_words']);
        $policy = ComplianceGuard::checkReferences($text, $brands, $scenes, $brief);
        $errors = array_values(array_unique(array_merge($policy, $scan['errors'], ...array_column($checks, 'errors'))));
        $scan['scope'] .= '、已配置品牌与场景';
        $check = ['title_length' => $checks[0]['title_length'], 'titles' => $checks, 'errors' => $errors];
        if (! $errors) {
            SpecConsistency::verify($text, $brief['spec_table'], $brief['product_name']);
        }

        return [compact('titles', 'body', 'keywords', 'brands', 'scenes') + ['short_description' => $short, 'compliance_scan' => $scan], $check];
    }

    // The model supplies plain text only. All tags and table cells are rendered locally.
    public static function html(array $listing, array $brief): string
    {
        $html = '<h2>'.e($listing['titles'][0]).'</h2><p>'.e($listing['short_description']).'</p>';
        foreach (preg_split('/\R+/u', $listing['body'], -1, PREG_SPLIT_NO_EMPTY) as $paragraph) {
            $html .= '<p>'.e($paragraph).'</p>';
        }
        $points = [$brief['core_selling_point'], ...$brief['secondary_points']];
        $html .= '<ul>';
        foreach ($points as $point) {
            $html .= '<li>'.e($point).'</li>';
        }
        $html .= '</ul>';
        if ($listing['scenes']) {
            $html .= '<p>'.e(implode(' · ', $listing['scenes'])).'</p>';
        }
        $html .= '<table><tbody>';
        foreach ($brief['spec_table'] as $spec) {
            [$field,$value] = explode(' — ', $spec, 2);
            $html .= '<tr><th>'.e($field).'</th><td>'.e($value).'</td></tr>';
        }
        $html .= '</tbody></table>';
        foreach (['package_content', 'warranty'] as $field) {
            if (! empty($brief[$field])) {
                $html .= '<p>'.e($brief[$field]).'</p>';
            }
        }

        return $html;
    }
}

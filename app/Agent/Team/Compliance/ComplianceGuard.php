<?php

namespace App\Agent\Team\Compliance;

final class ComplianceGuard
{
    public static function verifyFacts(array $brief): void
    {
        $facts = implode("\n", [$brief['product_name'], ...$brief['spec_table'], $brief['package_content'], $brief['warranty']]);
        $errors = array_merge(self::scan($facts, $brief['forbidden_words'], true)['errors'],
            self::checkReferences($facts, $brief['authorized_brands'], $brief['usage_scope_confirmed'], $brief));
        if ($errors) {
            throw new \DomainException('[INPUT_REVIEW] 请核实商品资料：'.implode(', ', array_unique($errors)));
        }
    }

    public static function checkReferences(string $text, array $brands, array $scenes, array $brief): array
    {
        $errors = [];
        $normalize = static fn (string $s) => mb_strtolower(trim(mb_convert_kana($s, 'as', 'UTF-8')));
        $text = $normalize($text);
        foreach ([
            [$brands, 'authorized_brands', 'monitored_brands', 'BRAND_UNAUTHORIZED'],
            [$scenes, 'usage_scope_confirmed', 'monitored_scenes', 'SCENE_DROPPED'],
        ] as [$declared,$allowedKey,$catalogKey,$code]) {
            $allowed = array_map($normalize, $brief[$allowedKey]);
            if (array_diff(array_map($normalize, $declared), $allowed)) {
                $errors[] = $code;
            }
            foreach (array_diff(array_map($normalize, $brief[$catalogKey]), $allowed) as $term) {
                if ($term !== '' && str_contains($text, $term)) {
                    $errors[] = $code;
                }
            }
        }
        if (! $brands && preg_match('/兼容|适配品牌|\bcompatible with\b/iu', $text)) {
            $errors[] = 'BRAND_UNDECLARED';
        }
        if (! $scenes && preg_match('/适用于|专为|使用场景|\b(?:ideal for|designed for|suitable for)\b/iu', $text)) {
            $errors[] = 'SCENE_UNDECLARED';
        }

        return array_values(array_unique($errors));
    }

    public static function scan(string $text, array $forbidden, bool $sourceFacts = false): array
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        $errors = [];
        // Only a complete source material field can denote composition instead of a promise.
        $claims = $sourceFacts
            ? preg_replace('/^Material — 100% (?:Cotton|Polyester)$/mi', '', $text)
            : $text;
        if (preg_match('/最好|最佳|永久|绝对|100\s*%|\b(?:best|guaranteed|forever)\b/iu', $claims)) {
            $errors[] = 'ABSOLUTE_CLAIM';
        }
        if (preg_match('/治愈|根治|零风险|保证安全|保证收益|\b(?:cure[sd]?|risk[- ]free|guaranteed returns?)\b/iu', $text)) {
            $errors[] = 'SENSITIVE_CLAIM';
        }
        if (preg_match('~\bTODO\b|https?://|<[/!a-z]|\[REDACTED\]~iu', $text)) {
            $errors[] = 'INVALID_DRAFT';
        }
        foreach ($forbidden as $term) {
            if (is_string($term) && trim($term) !== '' && mb_stripos($text, trim($term)) !== false) {
                $errors[] = 'FORBIDDEN_WORD';
                break;
            }
        }

        return ['result' => $errors ? '需改写' : '无命中', 'errors' => $errors, 'scope' => '绝对化、敏感承诺、禁用词、占位符与外链'];
    }
}

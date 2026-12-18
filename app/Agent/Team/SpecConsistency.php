<?php

namespace App\Agent\Team;

use DomainException;

final class SpecConsistency
{
    // Base unit and decimal shift. Keeping decimal digits avoids float rounding.
    private const UNITS = [
        'mg' => ['mg', 0], '毫克' => ['mg', 0], 'g' => ['mg', 3], '克' => ['mg', 3],
        'kg' => ['mg', 6], '千克' => ['mg', 6], '公斤' => ['mg', 6],
        'mm' => ['mm', 0], '毫米' => ['mm', 0], 'cm' => ['mm', 1], '厘米' => ['mm', 1],
        'm' => ['mm', 3], '米' => ['mm', 3], 'km' => ['mm', 6], '千米' => ['mm', 6],
        'ml' => ['ml', 0], '毫升' => ['ml', 0], 'l' => ['ml', 3], '升' => ['ml', 3],
        'w' => ['w', 0], '瓦' => ['w', 0], 'kw' => ['w', 3], '千瓦' => ['w', 3],
        'mah' => ['mah', 0], 'ah' => ['mah', 3], '毫安时' => ['mah', 0],
        'v' => ['v', 0], '伏' => ['v', 0], 'hz' => ['hz', 0], 'khz' => ['hz', 3],
    ];

    // Compare named measurements, never arbitrary model or SKU digits.
    public static function titleWarnings(string $name, array $specs): array
    {
        $values = [];
        foreach ($specs as $spec) {
            [$field, $value] = explode(' — ', $spec, 2);
            if (preg_match('/^(?:Pack Size|Quantity|Count|包装数量|件数)$/iu', $field) && ctype_digit(trim($value))) {
                $value = trim($value).'-pack';
            }
            foreach (self::measurements($value) as [$kind, $key]) {
                $values[$kind][$key] = true;
            }
        }
        $warnings = [];
        foreach (self::measurements($name) as [$kind, $key, $literal]) {
            if (! isset($values[$kind][$key])) {
                $warnings[] = isset($values[$kind])
                    ? "标题{$kind}「{$literal}」与公开属性可能冲突，请核对"
                    : "标题{$kind}「{$literal}」缺少公开属性佐证";
            }
        }

        return array_values(array_unique($warnings));
    }

    private static function measurements(string $text): iterable
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        $pattern = '/(?<![a-z0-9.])(\d+(?:\.\d+)?)(?:\h*[x×*]\h*(\d+(?:\.\d+)?))?\h*'
            .'(kg|mg|g|千克|公斤|克|毫克|mm|cm|m|in|ft|毫米|厘米|米|-?pack|件装)(?![a-z0-9])/iu';
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER);
        foreach ($matches as [$literal, $first, $second, $unit]) {
            $unit = mb_strtolower($unit);
            $kind = match ($unit) {
                'kg', 'mg', 'g', '千克', '公斤', '克', '毫克' => '重量',
                '-pack', 'pack', '件装' => '件数',
                default => '尺寸',
            };
            $unit = $kind === '件数' ? 'pack' : $unit;
            $parts = $second === '' ? [$first] : [$first, $second];
            $keys = array_map(fn ($part) => self::numbers($part.$unit)->key(), $parts);
            yield [$kind, implode('/', $keys), $literal];
        }
    }

    public static function verify(string $text, array $specs, string $name): void
    {
        $allowed = [];
        $fields = [];
        foreach ($specs as $spec) {
            [$field, $value] = explode(' — ', $spec, 2);
            foreach (self::numbers($value) as $key => $literal) {
                $allowed[$key] = true;
                $fields[$field][$key] = true;
            }
        }
        // Product model numbers are only exempt inside the exact full product name.
        $text = preg_replace('~(?<![\p{Latin}\d])'.preg_quote($name, '~').'(?![\p{Latin}\d])~u', ' ', $text);
        foreach ($fields as $field => $values) {
            $label = preg_quote((string) $field, '~');
            preg_match_all('~(?<!\p{Latin})'.$label.'\h*(?::|：|=|为|是|is)?\h*([+−-]?\d[^\r\n。；;]*)~iu', $text, $claims);
            foreach ($claims[1] as $claim) {
                foreach (self::numbers($claim) as $key => $literal) {
                    if (! isset($values[$key])) {
                        throw new DomainException("[PARAM_DROPPED] {$field} 与商品属性不符，无法核实「{$literal}」。");
                    }
                    break;
                }
            }
        }
        foreach (self::numbers($text) as $key => $literal) {
            if (! isset($allowed[$key])) {
                throw new DomainException('[PARAM_DROPPED] 无法从公开商品属性核实「'.$literal.'」。请核对商品参数后重试。');
            }
        }
    }

    private static function numbers(string $text): iterable
    {
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        preg_match_all('/([+−-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)\h*([a-zA-Z]+|毫安时|千克|公斤|毫克|毫米|厘米|千米|毫升|千瓦|克|米|升|瓦|伏|%|℃|°C)?/u', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $unit = mb_strtolower($match[2] ?? '');
            [$base,$shift] = self::UNITS[$unit] ?? [$unit, 0];
            $number = str_replace([',', '−'], ['', '-'], $match[1]);
            [$whole,$fraction] = array_pad(explode('.', ltrim($number, '+-'), 2), 2, '');
            $digits = ltrim($whole.$fraction, '0');
            $sign = str_starts_with($number, '-') ? '-' : '';
            $power = $shift - strlen($fraction) + strlen($digits) - strlen(rtrim($digits, '0'));
            $value = $digits === '' ? '0' : $sign.rtrim($digits, '0').'e'.$power;
            yield $base.':'.$value => trim($match[0]);
        }
    }
}

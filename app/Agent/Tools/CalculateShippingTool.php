<?php

namespace App\Agent\Tools;

class CalculateShippingTool implements ToolInterface
{
    private const SHIPPING_RATES = [
        'US' => ['base' => 5.0, 'per_kg' => 3.0, 'days' => '7-12'],
        'GB' => ['base' => 4.5, 'per_kg' => 2.8, 'days' => '8-15'],
        'DE' => ['base' => 4.8, 'per_kg' => 2.9, 'days' => '8-15'],
        'JP' => ['base' => 3.5, 'per_kg' => 2.0, 'days' => '4-7'],
        'AU' => ['base' => 6.0, 'per_kg' => 3.5, 'days' => '10-18'],
    ];

    public function name(): string
    {
        return 'calculate_shipping';
    }

    public function description(): string
    {
        return '根据目的国家和包裹重量计算跨境运费与预计时效。用户问运费时调用。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'country' => ['type' => 'string', 'description' => '目的国家代码，两位大写字母，如 US、GB、DE、JP、AU'],
                'weight_kg' => ['type' => 'number', 'description' => '包裹重量，单位公斤，如 1.5'],
            ],
            'required' => ['country', 'weight_kg'],
        ];
    }

    public function execute(array $args): array
    {
        $country = (string) ($args['country'] ?? '');
        $weightKg = (float) ($args['weight_kg'] ?? 0);
        $code = strtoupper(trim($country));
        $rate = self::SHIPPING_RATES[$code] ?? null;

        if ($rate === null) {
            return ['error' => "暂不支持该目的地：{$country}", 'supported_countries' => array_keys(self::SHIPPING_RATES)];
        }

        if ($weightKg <= 0 || $weightKg > 30) {
            return ['error' => '包裹重量需在 0-30 公斤之间'];
        }

        return [
            'country' => $code,
            'weight_kg' => $weightKg,
            'shipping_fee' => round($rate['base'] + $rate['per_kg'] * $weightKg, 2),
            'currency' => 'USD',
            'estimated_days' => $rate['days'],
        ];
    }
}

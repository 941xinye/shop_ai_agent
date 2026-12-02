<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

class CalculateShippingTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    public function name(): string
    {
        return 'calculate_shipping';
    }

    public function description(): string
    {
        return '根据目的国家和包裹重量，向独立站查询跨境运费与预计时效。用户问运费时调用。';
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
        return ['error' => 'calculate_shipping 需要会话上下文'];
    }

    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $country = trim((string) ($args['country'] ?? ''));
        $weightKg = (float) ($args['weight_kg'] ?? 0);
        $code = strtoupper($country);

        if ($code === '') {
            return ['error' => '请提供目的国家代码'];
        }

        if ($weightKg <= 0 || $weightKg > 30) {
            return ['error' => '包裹重量需在 0-30 公斤之间'];
        }

        $provider = $this->storeManager->provider($sessionId ?? '');
        if ($provider === null) {
            return [
                'error' => '未选中独立站，无法计算运费',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        return $provider->getShippingRates([
            'country' => $code,
            'weight_kg' => $weightKg,
        ]);
    }
}

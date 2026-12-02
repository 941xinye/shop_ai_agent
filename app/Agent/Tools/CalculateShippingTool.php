<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

/**
 * 运费计算工具 —— 按目的国家与包裹重量向独立站查询跨境运费与预计时效。
 *
 * 需要会话上下文（必须先选中独立站）。会先校验国家代码非空、重量在 0-30kg 区间，
 * 再调用 provider；未选中站点时返回错误提示。
 */
class CalculateShippingTool implements ContextAwareToolInterface, ToolInterface
{
    /**
     * @param  CurrentStoreManager  $storeManager  当前会话的独立站管理与 provider 解析
     */
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'calculate_shipping';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '根据目的国家和包裹重量，向独立站查询跨境运费与预计时效。用户问运费时调用。';
    }

    /**
     * {@inheritDoc}
     */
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

    /**
     * 无会话上下文直接拒绝 —— 本工具依赖当前选中的独立站。
     *
     * {@inheritDoc}
     *
     * @return array{error: string} 固定返回缺少会话上下文的错误提示
     */
    public function execute(array $args): array
    {
        return ['error' => 'calculate_shipping 需要会话上下文'];
    }

    /**
     * 带会话上下文计算运费。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 country 与 weight_kg
     * @param  string|null  $sessionId  当前会话 ID；无会话场景为 null
     * @return array<string, mixed> 运费与时效结果，或带 error/hint 的错误结果
     */
    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $country = trim((string) ($args['country'] ?? ''));
        $weightKg = (float) ($args['weight_kg'] ?? 0);
        $code = strtoupper($country);

        // 国家代码为空：返回参数错误提示
        if ($code === '') {
            return ['error' => '请提供目的国家代码'];
        }

        // 重量超出允许区间（0-30kg）：返回参数错误提示
        if ($weightKg <= 0 || $weightKg > 30) {
            return ['error' => '包裹重量需在 0-30 公斤之间'];
        }

        // 未选中独立站（provider 为空）：提示先 switch_store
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

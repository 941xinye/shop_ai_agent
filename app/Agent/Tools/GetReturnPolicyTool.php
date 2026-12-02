<?php

namespace App\Agent\Tools;

/**
 * 退货政策查询工具 —— 按品类返回内置的退货政策文案。
 *
 * 不依赖会话上下文（仅实现 ToolInterface）。政策取自本地常量 POLICIES；
 * 未知品类返回"暂无该品类退货政策"的兜底文案。
 */
class GetReturnPolicyTool implements ToolInterface
{
    /** 品类 → 退货政策文案的内置映射 */
    private const POLICIES = [
        '电子' => '签收后 30 天内可退，需保持包装完整，运费买家承担。',
        '家居' => '签收后 14 天内可退，非质量问题运费买家承担。',
    ];

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'get_return_policy';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '查询某品类的退货政策。';
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category' => ['type' => 'string', 'description' => '商品品类，如 电子、家居'],
            ],
            'required' => ['category'],
        ];
    }

    /**
     * 按品类查退货政策。
     *
     * {@inheritDoc}
     *
     * @param  array<string, mixed>  $args  模型参数，需含 category
     * @return array{category: string, policy: string} 品类与对应政策；未知品类走兜底文案
     */
    public function execute(array $args): array
    {
        $category = (string) ($args['category'] ?? '');

        return [
            'category' => $category,
            // 未知品类：返回兜底文案，避免报错
            'policy' => self::POLICIES[$category] ?? '暂无该品类退货政策',
        ];
    }
}

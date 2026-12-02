<?php

namespace App\Agent\Tools;

class GetReturnPolicyTool implements ToolInterface
{
    private const POLICIES = [
        '电子' => '签收后 30 天内可退，需保持包装完整，运费买家承担。',
        '家居' => '签收后 14 天内可退，非质量问题运费买家承担。',
    ];

    public function name(): string
    {
        return 'get_return_policy';
    }

    public function description(): string
    {
        return '查询某品类的退货政策。';
    }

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

    public function execute(array $args): array
    {
        $category = (string) ($args['category'] ?? '');

        return [
            'category' => $category,
            'policy' => self::POLICIES[$category] ?? '暂无该品类退货政策',
        ];
    }
}

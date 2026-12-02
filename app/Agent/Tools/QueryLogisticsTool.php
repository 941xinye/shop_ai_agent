<?php

namespace App\Agent\Tools;

class QueryLogisticsTool implements ToolInterface
{
    private const LOGISTICS = [
        'A1001' => '已到达洛杉矶分拨中心，预计 3 天后派送',
    ];

    public function name(): string
    {
        return 'query_logistics';
    }

    public function description(): string
    {
        return '查询订单的物流轨迹和预计送达时间。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'order_id' => ['type' => 'string', 'description' => '订单号，如 A1001'],
            ],
            'required' => ['order_id'],
        ];
    }

    public function execute(array $args): array
    {
        $orderId = (string) ($args['order_id'] ?? '');
        $info = self::LOGISTICS[$orderId] ?? null;

        return $info
            ? ['order_id' => $orderId, 'logistics' => $info]
            : ['error' => '暂无物流信息'];
    }
}

<?php

namespace App\Agent\Tools;

class QueryOrderTool implements ToolInterface
{
    private const ORDERS = [
        'A1001' => ['status' => '已发货', 'sku' => 'TWS-EARBUD-X', 'qty' => 2, 'amount' => 39.9],
        'A1002' => ['status' => '待付款', 'sku' => 'LED-LAMP-02', 'qty' => 1, 'amount' => 15.5],
    ];

    public function name(): string
    {
        return 'query_order';
    }

    public function description(): string
    {
        return '查询订单状态、商品和金额。用户问到订单时优先调用。';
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

        return self::ORDERS[$orderId] ?? ['error' => "订单 {$orderId} 不存在"];
    }
}

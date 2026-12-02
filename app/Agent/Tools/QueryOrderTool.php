<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

class QueryOrderTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    public function name(): string
    {
        return 'query_order';
    }

    public function description(): string
    {
        return '查询独立站订单的状态、商品、金额和物流单号。用户问到订单时优先调用。';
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
        return ['error' => 'query_order 需要会话上下文'];
    }

    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $orderId = trim((string) ($args['order_id'] ?? ''));

        if ($orderId === '') {
            return ['error' => '请提供订单号'];
        }

        $provider = $this->storeManager->provider($sessionId ?? '');
        if ($provider === null) {
            return [
                'error' => '未选中独立站，无法查询订单',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        return $provider->getOrder($orderId);
    }
}

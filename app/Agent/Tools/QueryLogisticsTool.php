<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

class QueryLogisticsTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    public function name(): string
    {
        return 'query_logistics';
    }

    public function description(): string
    {
        return '查询订单的物流轨迹、追踪号和预计送达时间。用户问"到哪了"、"物流"时调用。';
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
        return ['error' => 'query_logistics 需要会话上下文'];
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
                'error' => '未选中独立站，无法查询物流',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        $result = $provider->getTracking($orderId);

        if (isset($result['error'])) {
            return $result;
        }

        // 让输出对 Agent/人类更友好一点
        $updates = $result['updates'] ?? [];
        $lastUpdate = end($updates) ?: null;

        return [
            'order_id' => $orderId,
            'tracking_number' => $result['tracking_number'],
            'carrier' => $result['carrier'],
            'current' => $result['current'],
            'last_update' => $lastUpdate ? [
                'time' => $lastUpdate['time'] ?? null,
                'location' => $lastUpdate['location'] ?? null,
                'status' => $lastUpdate['status'] ?? null,
            ] : null,
            'total_updates' => count($updates),
            'updates' => $updates,
        ];
    }
}

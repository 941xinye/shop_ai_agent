<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

/**
 * 物流轨迹查询工具 —— 查询订单的物流轨迹、追踪号与预计送达时间。
 *
 * 需要会话上下文（必须先选中独立站）。provider 成功返回后，会重组为对
 * Agent/人类更友好的结构（提取 last_update、统计 total_updates）；provider
 * 返回带 error 时原样透传。
 */
class QueryLogisticsTool implements ContextAwareToolInterface, ToolInterface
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
        return 'query_logistics';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '查询订单的物流轨迹、追踪号和预计送达时间。用户问"到哪了"、"物流"时调用。';
    }

    /**
     * {@inheritDoc}
     */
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

    /**
     * 无会话上下文直接拒绝 —— 本工具依赖当前选中的独立站。
     *
     * {@inheritDoc}
     *
     * @return array{error: string} 固定返回缺少会话上下文的错误提示
     */
    public function execute(array $args): array
    {
        return ['error' => 'query_logistics 需要会话上下文'];
    }

    /**
     * 带会话上下文查询物流轨迹。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 order_id
     * @param  string|null  $sessionId  当前会话 ID；无会话场景为 null
     * @return array<string, mixed> 物流信息，或带 error/hint 的错误结果
     */
    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $orderId = trim((string) ($args['order_id'] ?? ''));

        // 缺少订单号：返回参数错误提示
        if ($orderId === '') {
            return ['error' => '请提供订单号'];
        }

        // 未选中独立站（provider 为空）：提示先 switch_store
        $provider = $this->storeManager->provider($sessionId ?? '');
        if ($provider === null) {
            return [
                'error' => '未选中独立站，无法查询物流',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        $result = $provider->getTracking($orderId);

        // provider 已返回错误（如查无此单）：原样透传
        if (isset($result['error'])) {
            return $result;
        }

        // 让输出对 Agent/人类更友好一点
        $updates = $result['updates'] ?? [];
        // end() 在空数组时返回 false，用 ?: 归一为 null，便于下游判断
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

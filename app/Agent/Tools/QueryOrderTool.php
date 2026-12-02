<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

/**
 * 查询订单工具 —— 按订单号查询独立站订单的状态、商品、金额与物流单号。
 *
 * 需要会话上下文（必须先选中独立站），无上下文时 execute() 返回错误提示。
 */
class QueryOrderTool implements ContextAwareToolInterface, ToolInterface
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
        return 'query_order';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '查询独立站订单的状态、商品、金额和物流单号。用户问到订单时优先调用。';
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
        return ['error' => 'query_order 需要会话上下文'];
    }

    /**
     * 带会话上下文查询订单。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 order_id
     * @param  string|null  $sessionId  当前会话 ID；Planner 等无会话场景为 null
     * @return array<string, mixed> 订单详情，或带 error/hint 的错误结果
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
                'error' => '未选中独立站，无法查询订单',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        return $provider->getOrder($orderId);
    }
}

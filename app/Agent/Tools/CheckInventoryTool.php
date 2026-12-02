<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

/**
 * 库存查询工具 —— 查询指定商品的实时库存数量。
 *
 * 需要会话上下文（必须先选中独立站），无上下文时 execute() 返回错误提示。
 */
class CheckInventoryTool implements ContextAwareToolInterface, ToolInterface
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
        return 'check_inventory';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '查询指定商品的实时库存数量。用户问"有货吗"、"库存多少"时调用。';
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'product_id' => ['type' => 'string', 'description' => '商品 ID 或 SKU，如 prod_001 或 TWS-EARBUD-X'],
            ],
            'required' => ['product_id'],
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
        return ['error' => 'check_inventory 需要会话上下文'];
    }

    /**
     * 带会话上下文查询库存。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 product_id
     * @param  string|null  $sessionId  当前会话 ID；无会话场景为 null
     * @return array<string, mixed> 库存信息，或带 error/hint 的错误结果
     */
    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $productId = trim((string) ($args['product_id'] ?? ''));

        // 缺少商品标识：返回参数错误提示
        if ($productId === '') {
            return ['error' => '请提供商品 ID 或 SKU'];
        }

        // 未选中独立站（provider 为空）：提示先 switch_store
        $provider = $this->storeManager->provider($sessionId ?? '');
        if ($provider === null) {
            return [
                'error' => '未选中独立站，无法查询库存',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        return $provider->getInventory($productId);
    }
}

<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

class CheckInventoryTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    public function name(): string
    {
        return 'check_inventory';
    }

    public function description(): string
    {
        return '查询指定商品的实时库存数量。用户问"有货吗"、"库存多少"时调用。';
    }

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

    public function execute(array $args): array
    {
        return ['error' => 'check_inventory 需要会话上下文'];
    }

    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $productId = trim((string) ($args['product_id'] ?? ''));

        if ($productId === '') {
            return ['error' => '请提供商品 ID 或 SKU'];
        }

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

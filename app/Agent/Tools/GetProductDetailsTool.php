<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

class GetProductDetailsTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    public function name(): string
    {
        return 'get_product_details';
    }

    public function description(): string
    {
        return '获取单个商品的完整详情，包括描述、图片、规格参数等。用户想深入了解某款商品时调用。';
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
        return ['error' => 'get_product_details 需要会话上下文'];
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
                'error' => '未选中独立站，无法获取商品详情',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        $product = $provider->getProduct($productId);

        if (isset($product['error'])) {
            return $product;
        }

        unset($product['keywords']);

        return ['product' => $product];
    }
}

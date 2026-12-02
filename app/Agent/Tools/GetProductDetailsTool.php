<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

/**
 * 商品详情工具 —— 获取单个商品的完整详情（描述、图片、规格参数等）。
 *
 * 需要会话上下文（必须先选中独立站）。返回前剥离内部 keywords 字段；
 * provider 返回带 error 时原样透传。
 */
class GetProductDetailsTool implements ContextAwareToolInterface, ToolInterface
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
        return 'get_product_details';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '获取单个商品的完整详情，包括描述、图片、规格参数等。用户想深入了解某款商品时调用。';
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
        return ['error' => 'get_product_details 需要会话上下文'];
    }

    /**
     * 带会话上下文获取商品详情。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 product_id
     * @param  string|null  $sessionId  当前会话 ID；无会话场景为 null
     * @return array<string, mixed> 含 product 字段的商品详情，或带 error/hint 的错误结果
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
                'error' => '未选中独立站，无法获取商品详情',
                'hint' => '请先调用 switch_store 选择要查询的站点',
            ];
        }

        $product = $provider->getProduct($productId);

        // provider 已返回错误（如商品不存在）：原样透传
        if (isset($product['error'])) {
            return $product;
        }

        // 剥离内部检索用的 keywords 字段
        unset($product['keywords']);

        return ['product' => $product];
    }
}

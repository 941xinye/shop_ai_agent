<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;

class SearchProductTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
    ) {}

    public function name(): string
    {
        return 'search_product';
    }

    public function description(): string
    {
        return '按关键字搜索独立站商品，返回匹配商品的 ID、SKU、名称、品类、价格和库存。id 为商品编号，展示列表时编号列直接使用该值。用户想找商品时调用。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'keyword' => ['type' => 'string', 'description' => '搜索关键字，支持中英文，可匹配商品名、SKU、品类或英文别名'],
            ],
            'required' => ['keyword'],
        ];
    }

    public function execute(array $args): array
    {
        return ['error' => 'search_product 需要会话上下文', 'reflection' => '先调用 list_stores 或 switch_store 确定站点'];
    }

    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));

        if ($keyword === '') {
            return ['error' => '请提供搜索关键字'];
        }

        $provider = $this->storeManager->provider($sessionId ?? '');
        if ($provider === null) {
            return $this->noStoreSelected();
        }

        $result = $provider->getProducts(['keyword' => $keyword, 'limit' => 10]);
        $products = $result['products'] ?? [];

        if ($products === []) {
            return ['keyword' => $keyword, 'count' => 0, 'products' => [], 'message' => '没有找到相关商品'];
        }

        $products = array_map(function (array $p): array {
            unset($p['keywords']);

            return $p;
        }, $products);

        return ['keyword' => $keyword, 'count' => count($products), 'products' => $products];
    }

    private function noStoreSelected(): array
    {
        return [
            'error' => '未选中独立站，无法搜索商品',
            'hint' => '请先调用 switch_store 选择要查询的站点（如 us、eu、jp），或用 list_stores 查看可用站点',
        ];
    }
}

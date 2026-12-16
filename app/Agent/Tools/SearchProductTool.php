<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;
use Illuminate\Http\Client\ConnectionException;

/**
 * 搜索商品工具 —— 按关键字搜索当前独立站的商品，返回匹配商品列表。
 *
 * 需要会话上下文（必须先选中独立站）。返回结果会剥离内部 keywords 字段，
 * 并在无匹配时给出 count=0 的空列表提示。
 */
class SearchProductTool implements ContextAwareToolInterface, ToolInterface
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
        return 'search_product';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '按关键字搜索独立站商品，返回匹配商品的 ID、SKU、名称、品类、价格和库存。id 为商品编号，展示列表时编号列直接使用该值。用户想找商品时调用。';
    }

    /**
     * {@inheritDoc}
     */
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

    /**
     * 无会话上下文直接拒绝 —— 本工具依赖当前选中的独立站。
     *
     * {@inheritDoc}
     *
     * @return array{error: string, reflection: string} 缺少会话上下文的错误提示与建议
     */
    public function execute(array $args): array
    {
        return ['error' => 'search_product 需要会话上下文', 'reflection' => '先调用 list_stores 或 switch_store 确定站点'];
    }

    /**
     * 带会话上下文搜索商品。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 keyword
     * @param  string|null  $sessionId  当前会话 ID；无会话场景为 null
     * @return array<string, mixed> 含 keyword/count/products 的搜索结果，或错误提示
     */
    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));

        // 缺少关键字：返回参数错误提示
        if ($keyword === '') {
            return ['error' => '请提供搜索关键字'];
        }

        // 未选中独立站（provider 为空）：统一走 noStoreSelected() 提示
        $provider = $this->storeManager->provider($sessionId ?? '');
        if ($provider === null) {
            return $this->noStoreSelected();
        }

        try {
            $result = $provider->getProducts(['keyword' => $keyword, 'limit' => 10]);
        } catch (ConnectionException) {
            return ['error' => '店铺连接失败，请稍后重试'];
        }
        if (isset($result['error'])) {
            return ['error' => '商品查询失败，请检查店铺接口和读取权限后重试'];
        }
        $products = $result['products'] ?? [];

        // 无匹配商品：返回空列表与提示信息
        if ($products === []) {
            return ['keyword' => $keyword, 'count' => 0, 'products' => [], 'message' => '没有找到相关商品'];
        }

        // 只保留搜索结果展示需要的摘要字段：
        // provider 的商品详情还包含 description/attributes/images 等大字段，
        // 直接返回会撑大模型上下文；完整字段由 get_product_details 按需获取。
        $products = array_map(function (array $p): array {
            return [
                'id' => (string) ($p['id'] ?? ''),
                'sku' => (string) ($p['sku'] ?? ''),
                'name' => (string) ($p['name'] ?? ''),
                'category' => (string) ($p['category'] ?? ''),
                'price' => (float) ($p['price'] ?? 0),
                'currency' => (string) ($p['currency'] ?? 'USD'),
                'stock' => isset($p['stock']) ? (int) $p['stock'] : null,
                'stock_status' => $p['stock_status'] ?? null,
                'image_url' => $p['image_url'] ?? null,
            ];
        }, $products);

        return ['keyword' => $keyword, 'count' => count($products), 'products' => $products];
    }

    /**
     * 构造"未选中独立站"的统一错误提示。
     *
     * @return array{error: string, hint: string} 错误信息与切换站点的建议
     */
    private function noStoreSelected(): array
    {
        return [
            'error' => '未选中独立站，无法搜索商品',
            'hint' => '请先调用 switch_store 选择要查询的站点（如 us、eu、jp），或用 list_stores 查看可用站点',
        ];
    }
}

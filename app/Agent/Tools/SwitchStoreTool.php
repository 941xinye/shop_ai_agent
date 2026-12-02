<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;

/**
 * 切换当前独立站 —— Agent 自然语言调用。
 *
 * 用户说「查询美国站的耳机」→ 模型先调 switch_store(name="us") → 再调 search_product。
 * 工具会自动宽松匹配："美国站"、"美区"、"us" 都能命中。
 */
class SwitchStoreTool implements ContextAwareToolInterface, ToolInterface
{
    /**
     * @param  CurrentStoreManager  $storeManager  当前会话选中站点的写入与读取
     * @param  StoreRegistry  $registry  可用站点的注册与宽松匹配
     */
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
        private readonly StoreRegistry $registry,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'switch_store';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '切换当前查询的独立站（如美国站、欧洲站、日本站）。用户指定了国家/区域/站点时必须先调用此工具，再查询商品/订单。';
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'store' => ['type' => 'string', 'description' => '站点名称或别名，如 us、美国站、eu、欧洲站、jp、日本站。可用 list_stores 查询。'],
            ],
            'required' => ['store'],
        ];
    }

    /**
     * 无会话上下文：拒绝切换并回退到站点列表，供用户选择。
     *
     * {@inheritDoc}
     *
     * @return array{success: false, error: string, available: array} 切换失败与可用站点列表
     */
    public function execute(array $args): array
    {
        // 无 session 场景（如 Planner 测试），回退到 list 模式
        return [
            'success' => false,
            'error' => '无法切换：当前无会话上下文',
            'available' => $this->registry->list(),
        ];
    }

    /**
     * 带会话上下文切换当前选中站点。
     *
     * @param  array<string, mixed>  $args  模型参数，需含 store
     * @param  string|null  $sessionId  当前会话 ID；为 null 时无法切换
     * @return array<string, mixed> 切换结果（成功含 success/message/current，失败含 error/available）
     */
    public function executeWithContext(array $args, ?string $sessionId): array
    {
        // 无会话上下文：无法写入选中站点
        if ($sessionId === null) {
            return ['error' => '无法切换：无会话上下文', 'available' => $this->registry->list()];
        }

        $store = trim((string) ($args['store'] ?? ''));

        // 未指定站点：返回参数错误并附可用列表
        if ($store === '') {
            return ['error' => '请指定要切换到哪个站点', 'available' => $this->registry->list()];
        }

        // 宽松匹配
        // 支持别名/中英文，如 "美国站"、"美区"、"us"
        $matched = $this->registry->match($store);

        // 未匹配到站点：提示可用站点
        if ($matched === null) {
            return [
                'success' => false,
                'error' => "没有找到站点：{$store}",
                'hint' => '试试以下可用站点：',
                'available' => $this->registry->list(),
            ];
        }

        $result = $this->storeManager->set($sessionId, (string) $matched['name']);

        // 写入失败（如存储异常）：原样返回 provider 的失败结果
        if (! ($result['success'] ?? false)) {
            return $result;
        }

        $current = $this->storeManager->current($sessionId);

        return [
            'success' => true,
            'message' => "已切换到「{$matched['label']}」（{$matched['currency']}）",
            'current' => $current,
        ];
    }
}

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
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
        private readonly StoreRegistry $registry,
    ) {}

    public function name(): string
    {
        return 'switch_store';
    }

    public function description(): string
    {
        return '切换当前查询的独立站（如美国站、欧洲站、日本站）。用户指定了国家/区域/站点时必须先调用此工具，再查询商品/订单。';
    }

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

    public function execute(array $args): array
    {
        // 无 session 场景（如 Planner 测试），回退到 list 模式
        return [
            'success' => false,
            'error' => '无法切换：当前无会话上下文',
            'available' => $this->registry->list(),
        ];
    }

    public function executeWithContext(array $args, ?string $sessionId): array
    {
        if ($sessionId === null) {
            return ['error' => '无法切换：无会话上下文', 'available' => $this->registry->list()];
        }

        $store = trim((string) ($args['store'] ?? ''));

        if ($store === '') {
            return ['error' => '请指定要切换到哪个站点', 'available' => $this->registry->list()];
        }

        // 宽松匹配
        $matched = $this->registry->match($store);

        if ($matched === null) {
            return [
                'success' => false,
                'error' => "没有找到站点：{$store}",
                'hint' => '试试以下可用站点：',
                'available' => $this->registry->list(),
            ];
        }

        $result = $this->storeManager->set($sessionId, (string) $matched['name']);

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

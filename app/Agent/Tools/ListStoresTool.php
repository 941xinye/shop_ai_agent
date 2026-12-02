<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;

/**
 * 列出所有可用独立站 + 当前选中哪个。
 */
class ListStoresTool implements ContextAwareToolInterface, ToolInterface
{
    /**
     * @param  CurrentStoreManager  $storeManager  当前会话选中站点的读取
     * @param  StoreRegistry  $registry  可用站点的注册与列表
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
        return 'list_stores';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '列出所有可用的独立站，以及当前会话选中了哪个站点。用户问「有哪些站点」「我现在查的哪个站」时调用。';
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            // 无参数工具必须序列化成 {}，否则模型接口会报 properties 不是 object
            'properties' => (object) [],
            'required' => [],
        ];
    }

    /**
     * 无会话上下文：只返回可用站点列表，current 置空。
     *
     * {@inheritDoc}
     *
     * @return array{available: array, current: null} 可用站点列表，当前站点为 null
     */
    public function execute(array $args): array
    {
        return ['available' => $this->registry->list(), 'current' => null];
    }

    /**
     * 带会话上下文：返回可用站点与当前选中站点。
     *
     * @param  array<string, mixed>  $args  模型参数（本工具无参数）
     * @param  string|null  $sessionId  当前会话 ID；为 null 时 current 也为 null
     * @return array<string, mixed> 含 available/current/current_name 的站点信息
     */
    public function executeWithContext(array $args, ?string $sessionId): array
    {
        // 无会话（如 Planner）时不读取当前站点，current 保持 null
        $current = $sessionId !== null ? $this->storeManager->current($sessionId) : null;

        return [
            'available' => $this->registry->list(),
            'current' => $current,
            'current_name' => $current['label'] ?? null,
        ];
    }
}

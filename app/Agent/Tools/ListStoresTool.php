<?php

namespace App\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;

/**
 * 列出所有可用独立站 + 当前选中哪个。
 */
class ListStoresTool implements ContextAwareToolInterface, ToolInterface
{
    public function __construct(
        private readonly CurrentStoreManager $storeManager,
        private readonly StoreRegistry $registry,
    ) {}

    public function name(): string
    {
        return 'list_stores';
    }

    public function description(): string
    {
        return '列出所有可用的独立站，以及当前会话选中了哪个站点。用户问「有哪些站点」「我现在查的哪个站」时调用。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            // 无参数工具必须序列化成 {}，否则模型接口会报 properties 不是 object
            'properties' => (object) [],
            'required' => [],
        ];
    }

    public function execute(array $args): array
    {
        return ['available' => $this->registry->list(), 'current' => null];
    }

    public function executeWithContext(array $args, ?string $sessionId): array
    {
        $current = $sessionId !== null ? $this->storeManager->current($sessionId) : null;

        return [
            'available' => $this->registry->list(),
            'current' => $current,
            'current_name' => $current['label'] ?? null,
        ];
    }
}

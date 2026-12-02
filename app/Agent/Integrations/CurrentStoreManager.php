<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Cache;

/**
 * 当前站点状态管理 —— 每个 Session 独立维护"正在查哪个站"。
 *
 * 存储：用 cache 存 session → store_name 映射，TTL 跟随 session。
 * 这样 Agent 工具调用时能根据当前 session 拿到正确站点 Provider。
 */
class CurrentStoreManager
{
    private const CACHE_PREFIX = 'agent_current_store:';

    public function __construct(
        private readonly StoreRegistry $registry,
    ) {}

    private function key(string $sessionId): string
    {
        return self::CACHE_PREFIX.$sessionId;
    }

    /**
     * 获取当前 session 选中的站点名，null = 未选。
     */
    public function get(string $sessionId): ?string
    {
        return Cache::get($this->key($sessionId));
    }

    /**
     * 切换站点 —— 必须是注册表存在的站点。
     *
     * @return array{success: bool, store?: array<string, mixed>, error?: string}
     */
    public function set(string $sessionId, string $storeName): array
    {
        $site = $this->registry->find($storeName);

        if ($site === null) {
            return [
                'success' => false,
                'error' => "站点 {$storeName} 不存在",
                'available' => $this->registry->list(),
            ];
        }

        Cache::put($this->key($sessionId), $storeName, now()->addHour());

        return ['success' => true, 'store' => $this->registry->match($storeName)];
    }

    /**
     * 清除选中状态。
     */
    public function clear(string $sessionId): void
    {
        Cache::forget($this->key($sessionId));
    }

    /**
     * 获取当前 session 的站点配置。
     *
     * @return array<string, mixed>|null
     */
    public function current(string $sessionId): ?array
    {
        $name = $this->get($sessionId);

        return $name ? $this->registry->find($name) : null;
    }

    /**
     * 获取当前 session 的 Provider（或 null 表示未选站点）。
     */
    public function provider(string $sessionId): ?StoreProviderInterface
    {
        $name = $this->get($sessionId);

        return $name ? $this->registry->providerFor($name) : null;
    }

    /**
     * 给新 session 尝试注入默认站点（如果配置了）。
     *
     * 已有选中站点时不覆盖，避免用户手动 switch_store 后下一轮又被改回默认站。
     */
    public function applyDefault(string $sessionId): ?string
    {
        if ($this->get($sessionId) !== null) {
            return null;
        }

        $default = config('services.store.default');
        if ($default === null) {
            return null;
        }

        $site = $this->registry->find($default);
        if ($site === null) {
            return null;
        }

        $this->set($sessionId, $default);

        return $default;
    }
}

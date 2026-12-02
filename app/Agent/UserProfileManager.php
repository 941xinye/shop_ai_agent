<?php

namespace App\Agent;

use Illuminate\Support\Facades\Cache;

/**
 * 会话级用户画像：保存用户明确说过的身份、偏好等稳定信息。
 *
 * 存在的意义：上下文截断会丢掉早期的「我是 VIP」这类信息，
 * 把画像单独存起来并在每次请求时注入 system prompt，就能跨压缩保留关键事实。
 */
class UserProfileManager
{
    /**
     * @return array<string, mixed>
     */
    public function get(string $sessionId): array
    {
        return Cache::get($this->key($sessionId), []);
    }

    /**
     * 合并新画像：身份以新提取值为准，偏好和事实去重累积。
     *
     * @param  array<string, mixed>  $profile
     */
    public function merge(string $sessionId, array $profile): void
    {
        $current = $this->get($sessionId);

        $merged = [
            'name' => $this->text($profile['name'] ?? null) ?? $current['name'] ?? null,
            'vip_level' => $this->text($profile['vip_level'] ?? null) ?? $current['vip_level'] ?? null,
            'preferences' => array_values(array_unique([
                ...$this->list($current['preferences'] ?? []),
                ...$this->list($profile['preferences'] ?? []),
            ])),
            'facts' => array_values(array_unique([
                ...$this->list($current['facts'] ?? []),
                ...$this->list($profile['facts'] ?? []),
            ])),
        ];

        // 没有任何有效信息就不落缓存，避免注入一条空画像
        if ($merged['name'] === null && $merged['vip_level'] === null && $merged['preferences'] === [] && $merged['facts'] === []) {
            return;
        }

        Cache::put(
            $this->key($sessionId),
            $merged,
            now()->addMinutes((int) config('agent.profile_ttl_minutes')),
        );
    }

    public function reset(string $sessionId): void
    {
        Cache::forget($this->key($sessionId));
    }

    /**
     * 生成注入 system prompt 的画像描述；没有画像时返回空串。
     *
     * @param  array<string, mixed>  $profile
     */
    public function toPrompt(array $profile): string
    {
        $parts = [];

        if (! empty($profile['name'])) {
            $parts[] = '称呼='.$profile['name'];
        }

        if (! empty($profile['vip_level'])) {
            $parts[] = '会员等级='.$profile['vip_level'];
        }

        if (! empty($profile['preferences'])) {
            $parts[] = '偏好='.implode('、', $profile['preferences']);
        }

        if (! empty($profile['facts'])) {
            $parts[] = '已确认事实='.implode('、', $profile['facts']);
        }

        if ($parts === []) {
            return '';
        }

        return '用户画像：'.implode('；', $parts).'。回答时自然使用这些信息，不要向用户复述这条说明。';
    }

    /**
     * 模型输出不保证严格符合 Schema，这里做一次边界收敛。
     *
     * @return array<int, string>
     */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function key(string $sessionId): string
    {
        return "agent:profile:{$sessionId}";
    }
}

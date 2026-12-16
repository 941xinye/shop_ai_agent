<?php

namespace App\Agent\Team;

use DomainException;

final class ListingReviewCard
{
    public static function button(string $label, string $action, string $id): array
    {
        $button = ['tag' => 'button', 'type' => $action === 'approve' ? 'primary' : 'default',
            'text' => ['tag' => 'plain_text', 'content' => $label],
            'value' => ['action' => 'listing_'.$action, 'id' => $id]];
        if ($action !== 'request') {
            $button['confirm'] = ['title' => $button['text'], 'text' => ['tag' => 'plain_text',
                'content' => $action === 'reject' ? '拒绝后需重新生成商品草稿。' : '仅修改该测试商品标题、短描述与详情，确认继续？']];
        }

        return $button;
    }

    public static function label(string $state): string
    {
        return match ($state) {
            'requested', 'preparing' => '准备差异中',
            'approved', 'checking', 'writing' => '已批准，正在核验或写入',
            'rollback_requested', 'checking_rollback', 'rolling_back' => '正在核验或回滚',
            'pending' => '待审批', 'rejected' => '已拒绝', 'expired' => '审批已过期',
            'applied' => '已写入并核验', 'rolled_back' => '已回滚并核验',
            'conflict' => '商品或授权已变化，已阻止写入',
            'uncertain' => '写入结果未确认，请人工核对，禁止重复提交',
            'rollback_blocked' => '无法安全回滚，请人工核对',
            default => '审批准备失败，请检查商品、配置或内容长度',
        };
    }

    public static function build(object $task, object $review, ?array $snapshot = null): array
    {
        $text = static fn ($value) => ['tag' => 'div', 'text' => ['tag' => 'plain_text', 'content' => $value]];
        $state = $review->status;
        $title = self::label($state);
        $elements = [$text("测试站 {$task->store_name} · SKU {$task->sku}\n任务 {$task->task_no}\n审批 {$review->id}")];
        if ($snapshot) {
            $elements[] = $text('商品 ID '.$snapshot['id']."\n审批截止 ".$review->expires_at.' '.config('app.timezone'));
            foreach (['name' => '标题', 'short_description' => '短描述', 'description' => '详情 HTML'] as $key => $label) {
                if ($snapshot['before'][$key] === $snapshot['after'][$key]) {
                    continue;
                }
                foreach (['before' => '当前', 'after' => '拟写入'] as $field => $phase) {
                    foreach (mb_str_split($label.' · '.$phase."\n".$snapshot[$field][$key], 1400) as $chunk) {
                        $elements[] = $text($chunk);
                    }
                }
            }
            $elements[] = ['tag' => 'action', 'actions' => [self::button('批准写入', 'approve', $review->id), self::button('拒绝', 'reject', $review->id)]];
        } elseif ($state === 'applied') {
            $elements[] = $text('回滚截止 '.$review->expires_at.' '.config('app.timezone').'。商品被再次修改后将禁止回滚。');
            $elements[] = ['tag' => 'action', 'actions' => [self::button('回滚本次修改', 'rollback', $review->id)]];
        }
        $card = ['config' => ['wide_screen_mode' => true, 'update_multi' => true],
            'header' => ['title' => ['tag' => 'plain_text', 'content' => '商品审核 · '.$title]], 'elements' => $elements];
        if (strlen(json_encode($card, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 24000) {
            throw new DomainException('完整差异过长，不能截断审批。');
        }

        return $card;
    }
}

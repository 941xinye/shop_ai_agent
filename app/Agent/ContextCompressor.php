<?php

namespace App\Agent;

/**
 * 对话上下文压缩器 —— 控制发送给模型的消息长度，避免超出上下文窗口。
 *
 * 提供两种策略：
 *  - truncate()：按"轮次"（以 user 消息作为一轮起点）截断，仅保留尾部
 *    keepRounds 轮，并始终保留开头的 system 消息；
 *  - summarize()：调用 LLM 将较早轮次摘要成一条 system 消息，保留最近
 *    keepRounds 轮原文（keepRounds=0 时摘要全部历史）。
 */
class ContextCompressor
{
    /**
     * 按轮次截断消息：保留开头 system 消息与尾部 keepRounds 轮。
     *
     * @param  array<int, array<string, mixed>>  $messages  原始消息列表
     * @param  int  $keepRounds  保留的最近轮次数；<=0 时只保留 system 消息
     * @return array<int, array<string, mixed>> 截断后的消息列表
     */
    public function truncate(array $messages, int $keepRounds = 6): array
    {
        // 首条是否为 system：截断时始终保留它
        $systemCount = isset($messages[0]) && ($messages[0]['role'] ?? null) === 'system' ? 1 : 0;

        // keepRounds<=0：只保留 system，丢弃全部历史
        if ($keepRounds <= 0) {
            return array_slice($messages, 0, $systemCount);
        }

        // 收集每条 user 消息的下标，作为各轮的起点
        $roundStarts = [];

        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) === 'user') {
                $roundStarts[] = $index;
            }
        }

        $removeRounds = count($roundStarts) - $keepRounds;

        // 轮次未超过保留数：无需截断，原样返回
        if ($removeRounds <= 0) {
            return $messages;
        }

        // 保留 system + 从第 removeRounds 轮起点开始的尾部消息
        return [
            ...array_slice($messages, 0, $systemCount),
            ...array_slice($messages, $roundStarts[$removeRounds]),
        ];
    }

    /**
     * 用 LLM 摘要较早轮次：将 splitAt 之前的历史压缩为一条 system 摘要，
     * 保留其后（最近 keepRounds 轮）的原文。
     *
     * @param  array<int, array<string, mixed>>  $messages  原始消息列表
     * @param  LLMClient  $llm  用于生成摘要的模型客户端
     * @param  int  $keepRounds  保留原文的最近轮次数；0 表示摘要全部历史
     * @return array<int, array<string, mixed>> 压缩后的消息列表
     */
    public function summarize(array $messages, LLMClient $llm, int $keepRounds = 0): array
    {
        // 分离首条 system 与其余历史，system 始终保留在最前
        $system = isset($messages[0]) && ($messages[0]['role'] ?? null) === 'system'
            ? [$messages[0]]
            : [];
        $history = array_slice($messages, count($system));

        // 没有可摘要的历史：原样返回
        if ($history === []) {
            return $messages;
        }

        // 默认摘要全部历史；指定 keepRounds 时仅摘要更早的部分
        $splitAt = count($history);

        if ($keepRounds > 0) {
            // 收集历史中每条 user 消息的下标，作为各轮起点
            $roundStarts = [];

            foreach ($history as $index => $message) {
                if (($message['role'] ?? null) === 'user') {
                    $roundStarts[] = $index;
                }
            }

            // 没有更早的轮次可压缩，保持原样，避免无意义地调用模型。
            if (count($roundStarts) <= $keepRounds) {
                return $messages;
            }

            // 切分点：保留最近 keepRounds 轮，摘要其前的所有内容
            $splitAt = $roundStarts[count($roundStarts) - $keepRounds];
        }

        // 调用模型生成摘要（JSON_UNESCAPED_UNICODE 保留中文原文）
        $summary = $llm->summarize(json_encode(array_slice($history, 0, $splitAt), JSON_UNESCAPED_UNICODE));

        return [
            ...$system,
            ['role' => 'system', 'content' => '此前对话摘要：'.$summary],
            ...array_slice($history, $splitAt),
        ];
    }
}

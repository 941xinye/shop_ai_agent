<?php

namespace App\Agent;

class ContextCompressor
{
    public function truncate(array $messages, int $keepRounds = 6): array
    {
        $systemCount = isset($messages[0]) && ($messages[0]['role'] ?? null) === 'system' ? 1 : 0;

        if ($keepRounds <= 0) {
            return array_slice($messages, 0, $systemCount);
        }

        $roundStarts = [];

        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) === 'user') {
                $roundStarts[] = $index;
            }
        }

        $removeRounds = count($roundStarts) - $keepRounds;

        if ($removeRounds <= 0) {
            return $messages;
        }

        return [
            ...array_slice($messages, 0, $systemCount),
            ...array_slice($messages, $roundStarts[$removeRounds]),
        ];
    }

    public function summarize(array $messages, LLMClient $llm, int $keepRounds = 0): array
    {
        $system = isset($messages[0]) && ($messages[0]['role'] ?? null) === 'system'
            ? [$messages[0]]
            : [];
        $history = array_slice($messages, count($system));

        if ($history === []) {
            return $messages;
        }

        $splitAt = count($history);

        if ($keepRounds > 0) {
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

            $splitAt = $roundStarts[count($roundStarts) - $keepRounds];
        }

        $summary = $llm->summarize(json_encode(array_slice($history, 0, $splitAt), JSON_UNESCAPED_UNICODE));

        return [
            ...$system,
            ['role' => 'system', 'content' => '此前对话摘要：'.$summary],
            ...array_slice($history, $splitAt),
        ];
    }
}

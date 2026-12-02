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

    public function summarize(array $messages, LLMClient $llm): array
    {
        $system = isset($messages[0]) && ($messages[0]['role'] ?? null) === 'system'
            ? [$messages[0]]
            : [];
        $history = array_slice($messages, count($system));

        if ($history === []) {
            return $messages;
        }

        $summary = $llm->summarize(json_encode($history, JSON_UNESCAPED_UNICODE));

        return [
            ...$system,
            ['role' => 'system', 'content' => '此前对话摘要：'.$summary],
        ];
    }
}

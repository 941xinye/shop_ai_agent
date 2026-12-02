<?php

namespace Tests\Unit\Agent;

use App\Agent\ContextCompressor;
use App\Agent\LLMClient;
use Mockery;
use Tests\TestCase;

class ContextCompressorTest extends TestCase
{
    public function test_truncate_keeps_system_prompt_and_recent_complete_rounds(): void
    {
        if (! class_exists(ContextCompressor::class)) {
            $this->fail('ContextCompressor 尚未实现。');
        }

        $system = ['role' => 'system', 'content' => '系统提示'];
        $oldRound = [
            ['role' => 'user', 'content' => '第一轮'],
            ['role' => 'assistant', 'content' => '第一个回答'],
        ];
        $toolRound = [
            ['role' => 'user', 'content' => '第二轮'],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call-1']]],
            ['role' => 'tool', 'tool_call_id' => 'call-1', 'content' => '{"status":"ok"}'],
            ['role' => 'assistant', 'content' => '第二个回答'],
        ];
        $latestRound = [
            ['role' => 'user', 'content' => '第三轮'],
            ['role' => 'assistant', 'content' => '第三个回答'],
        ];

        $result = (new ContextCompressor)->truncate([
            $system, ...$oldRound, ...$toolRound, ...$latestRound,
        ], 2);

        $this->assertSame([$system, ...$toolRound, ...$latestRound], $result);
    }

    public function test_summarize_replaces_history_with_an_llm_generated_summary(): void
    {
        if (! class_exists(ContextCompressor::class)) {
            $this->fail('ContextCompressor 尚未实现。');
        }

        $system = ['role' => 'system', 'content' => '系统提示'];
        $history = [
            ['role' => 'user', 'content' => '我是 VIP'],
            ['role' => 'assistant', 'content' => '已记住'],
        ];
        $historyJson = '[{"role":"user","content":"我是 VIP"},{"role":"assistant","content":"已记住"}]';

        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('summarize')
            ->once()
            ->with($historyJson)
            ->andReturn('用户是 VIP');

        $result = (new ContextCompressor)->summarize([$system, ...$history], $llm);

        $this->assertSame([
            $system,
            ['role' => 'system', 'content' => '此前对话摘要：用户是 VIP'],
        ], $result);
    }

    public function test_summarize_keeps_recent_rounds_and_summarizes_only_older_history(): void
    {
        $system = ['role' => 'system', 'content' => '系统提示'];
        $olderRound = [
            ['role' => 'user', 'content' => '第一轮'],
            ['role' => 'assistant', 'content' => '回答一'],
        ];
        $keptRounds = [
            ['role' => 'user', 'content' => '第二轮'],
            ['role' => 'assistant', 'content' => '回答二'],
            ['role' => 'user', 'content' => '第三轮'],
            ['role' => 'assistant', 'content' => '回答三'],
        ];

        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('summarize')
            ->once()
            ->with('[{"role":"user","content":"第一轮"},{"role":"assistant","content":"回答一"}]')
            ->andReturn('第一轮摘要');

        $result = (new ContextCompressor)->summarize(
            [$system, ...$olderRound, ...$keptRounds],
            $llm,
            2,
        );

        $this->assertSame([
            $system,
            ['role' => 'system', 'content' => '此前对话摘要：第一轮摘要'],
            ...$keptRounds,
        ], $result);
    }

    public function test_summarize_returns_messages_unchanged_when_nothing_is_older_than_the_kept_rounds(): void
    {
        $messages = [
            ['role' => 'system', 'content' => '系统提示'],
            ['role' => 'user', 'content' => '第一轮'],
            ['role' => 'assistant', 'content' => '回答一'],
        ];

        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldNotReceive('summarize');

        $this->assertSame($messages, (new ContextCompressor)->summarize($messages, $llm, 2));
    }
}

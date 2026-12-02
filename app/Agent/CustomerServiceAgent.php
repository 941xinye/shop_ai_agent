<?php

namespace App\Agent;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * 最小 Agent：只有工具调用，没有任何 Agent 框架。
 *
 * 核心循环：带 tools 请求模型 -> 模型返回 tool_calls -> 本地执行工具
 * -> 把结果以 role=tool 塞回 messages -> 再请求模型，直到不再有 tool_calls。
 */
class CustomerServiceAgent
{
    private const ORDERS = [
        'A1001' => ['status' => '已发货', 'sku' => 'TWS-EARBUD-X', 'qty' => 2, 'amount' => 39.9],
        'A1002' => ['status' => '待付款', 'sku' => 'LED-LAMP-02', 'qty' => 1, 'amount' => 15.5],
    ];

    private const LOGISTICS = [
        'A1001' => '已到达洛杉矶分拨中心，预计 3 天后派送',
    ];

    private const POLICIES = [
        '电子' => '签收后 30 天内可退，需保持包装完整，运费买家承担。',
        '家居' => '签收后 14 天内可退，非质量问题运费买家承担。',
    ];

    /** @var array<int, array<string, mixed>> 对话上下文，唯一的会话状态 */
    private array $messages;

    /** @var array<int, array<string, mixed>> */
    private array $tools;

    public function __construct()
    {
        $this->messages = [[
            'role' => 'system',
            'content' => '你是跨境电商客服助手。只依据工具返回值回答，查不到就直说，不要编造。',
        ]];

        // 工具描述就是提示词：模型靠它决定调谁、传什么参数
        $this->tools = [
            $this->tool(
                'query_order',
                '查询订单状态、商品和金额。用户问到订单时优先调用。',
                ['order_id' => ['type' => 'string', 'description' => '订单号，如 A1001']],
                ['order_id'],
            ),
            $this->tool(
                'query_logistics',
                '查询订单的物流轨迹和预计送达时间。',
                ['order_id' => ['type' => 'string', 'description' => '订单号，如 A1001']],
                ['order_id'],
            ),
            $this->tool(
                'get_return_policy',
                '查询某品类的退货政策。',
                ['category' => ['type' => 'string', 'description' => '商品品类，如 电子、家居']],
                ['category'],
            ),
        ];
    }

    /**
     * 多轮对话。$onToolCall 用于观察工具执行过程：
     * fn(string $name, string $argsJson, array $result)
     */
    public function chat(string $input, ?callable $onToolCall = null): string
    {
        $this->messages[] = ['role' => 'user', 'content' => $input];

        $maxSteps = config('agent.max_steps');

        for ($step = 0; $step < $maxSteps; $step++) {
            $message = $this->completion();

            // 没有 tool_calls，说明模型已经给出最终回答
            if (empty($message['tool_calls'])) {
                $content = trim((string) ($message['content'] ?? ''));

                if ($content === '') {
                    throw new RuntimeException('模型返回空回答，对话上下文：'.json_encode($this->messages, JSON_UNESCAPED_UNICODE));
                }

                return $content;
            }

            // 有 tool_calls：先记录 assistant 消息，再逐个执行工具
            $this->appendAssistant($message);

            foreach ($message['tool_calls'] as $call) {
                $name = $call['function']['name'] ?? '';
                $arguments = $call['function']['arguments'] ?? '{}';
                $result = $this->runTool($name, $arguments);

                $onToolCall?->__invoke($name, $arguments, $result);

                $this->messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'] ?? '',
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        return '超过最大步数，已中止。';
    }

    /** 请求一次模型，返回 message 节点 */
    private function completion(): array
    {
        $response = Http::withToken(config('agent.api_key'))
            ->timeout(config('agent.timeout'))
            ->acceptJson()
            ->post(rtrim(config('agent.base_url'), '/').'/chat/completions', [
                'model' => config('agent.model'),
                'messages' => $this->messages,
                'tools' => $this->tools,
                'temperature' => 0,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('模型调用失败：'.$response->status().' '.$response->body());
        }

        $data = $response->json();

        if (empty($data['choices'])) {
            throw new RuntimeException('模型返回空 choices：'.$response->body());
        }

        $message = $data['choices'][0]['message'] ?? null;

        if ($message === null) {
            throw new RuntimeException('模型返回结构异常：'.json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return $message;
    }

    /** 只回传模型需要的字段，避免 reasoning_content 等额外字段污染上下文 */
    private function appendAssistant(array $message): void
    {
        $clean = [
            'role' => 'assistant',
            'content' => $message['content'] ?? null,
            'tool_calls' => $message['tool_calls'],
        ];

        $this->messages[] = $clean;
    }

    /** 执行工具；任何异常都转成 error 交还模型，而不是让程序崩掉 */
    private function runTool(string $name, string $arguments): array
    {
        try {
            $args = json_decode($arguments ?: '{}', true, 512, JSON_THROW_ON_ERROR);

            return match ($name) {
                'query_order' => $this->queryOrder($args['order_id'] ?? ''),
                'query_logistics' => $this->queryLogistics($args['order_id'] ?? ''),
                'get_return_policy' => $this->getReturnPolicy($args['category'] ?? ''),
                default => ['error' => "未知工具：{$name}"],
            };
        } catch (Throwable $e) {
            return ['error' => '工具执行失败：'.$e->getMessage()];
        }
    }

    private function queryOrder(string $orderId): array
    {
        return self::ORDERS[$orderId] ?? ['error' => "订单 {$orderId} 不存在"];
    }

    private function queryLogistics(string $orderId): array
    {
        $info = self::LOGISTICS[$orderId] ?? null;

        return $info
            ? ['order_id' => $orderId, 'logistics' => $info]
            : ['error' => '暂无物流信息'];
    }

    private function getReturnPolicy(string $category): array
    {
        return [
            'category' => $category,
            'policy' => self::POLICIES[$category] ?? '暂无该品类退货政策',
        ];
    }

    private function tool(string $name, string $description, array $properties, array $required): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => $required,
                ],
            ],
        ];
    }
}

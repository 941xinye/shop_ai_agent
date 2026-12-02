<?php

namespace App\Agent;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * 最小 Agent（Phase 0 注释版）：没有 Agent 框架，只有工具调用循环。
 *
 * 一次完整对话的流程：
 *
 *   用户输入
 *     -> 带上 tools 请求模型 /chat/completions
 *     -> 模型返回 tool_calls（要调用哪些工具、传什么参数）
 *     -> 本地执行工具，把结果以 role=tool 写回 messages
 *     -> 再请求模型
 *     -> 直到模型不再返回 tool_calls，给出最终回答
 *
 * 这个循环就是 ReAct（Reason + Act）的简化版，也是所有 Agent 框架的基石。
 *
 * messages 里只有四种 role：
 *   system    系统提示词，设定人设和边界（每次请求都带上，永远在第一条）
 *   user      用户说的话
 *   assistant 模型的输出；如果它决定调工具，这条消息会带 tool_calls 而没有（或只有部分）content
 *   tool      工具执行结果，必须用 tool_call_id 指明"这是哪一个 tool_call 的结果"
 */
class CustomerServiceAgent
{
    // =====================================================================
    // 业务数据：Phase 0 用常量硬编码，Phase 4 再换成数据库查询
    // =====================================================================

    /** @var array<string, array<string, mixed>> 订单号 => 订单详情 */
    private const ORDERS = [
        'A1001' => ['status' => '已发货', 'sku' => 'TWS-EARBUD-X', 'qty' => 2, 'amount' => 39.9],
        'A1002' => ['status' => '待付款', 'sku' => 'LED-LAMP-02', 'qty' => 1, 'amount' => 15.5],
    ];

    /** @var array<string, string> 订单号 => 物流轨迹 */
    private const LOGISTICS = [
        'A1001' => '已到达洛杉矶分拨中心，预计 3 天后派送',
    ];

    /** @var array<string, string> 品类 => 退货政策 */
    private const POLICIES = [
        '电子' => '签收后 30 天内可退，需保持包装完整，运费买家承担。',
        '家居' => '签收后 14 天内可退，非质量问题运费买家承担。',
    ];

    /**
     * 商品库，供 search_product 检索。
     * keywords 是英文别名，只参与匹配、不返回给模型，避免英文提问搜不到中文商品。
     *
     * @var array<int, array<string, mixed>>
     */
    private const PRODUCTS = [
        ['sku' => 'TWS-EARBUD-X', 'name' => '真无线蓝牙耳机', 'category' => '电子', 'price' => 19.95, 'stock' => 120, 'keywords' => ['tws', 'earbuds', 'bluetooth', 'wireless', 'headphones', 'earphone']],
        ['sku' => 'LED-LAMP-02', 'name' => 'LED 护眼台灯', 'category' => '家居', 'price' => 15.50, 'stock' => 40, 'keywords' => ['led', 'lamp', 'desk lamp', 'table lamp', 'light']],
        ['sku' => 'PHONE-CASE-03', 'name' => '磁吸手机壳', 'category' => '电子', 'price' => 6.99, 'stock' => 500, 'keywords' => ['phone case', 'case', 'cover', 'magsafe']],
        ['sku' => 'COTTON-TEE-01', 'name' => '纯棉圆领 T 恤', 'category' => '服饰', 'price' => 8.80, 'stock' => 300, 'keywords' => ['cotton', 'tee', 't-shirt', 'tshirt', 'shirt']],
    ];

    /**
     * 运费价格表：国家代码 => [首重费, 每公斤续重费, 预计时效]。
     * 真实场景应查物流商报价接口，这里先用硬编码价格表练手。
     */
    private const SHIPPING_RATES = [
        'US' => ['base' => 5.0, 'per_kg' => 3.0, 'days' => '7-12'],
        'GB' => ['base' => 4.5, 'per_kg' => 2.8, 'days' => '8-15'],
        'DE' => ['base' => 4.8, 'per_kg' => 2.9, 'days' => '8-15'],
        'JP' => ['base' => 3.5, 'per_kg' => 2.0, 'days' => '4-7'],
        'AU' => ['base' => 6.0, 'per_kg' => 3.5, 'days' => '10-18'],
    ];

    /**
     * 优惠券表：券码 => [类型, 面值, 最低订单金额, 过期日期]。
     * percent 表示折扣百分比，fixed 表示固定立减金额。
     */
    private const COUPONS = [
        'WELCOME10' => ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'expires' => '2027-12-31'],
        'SAVE5' => ['type' => 'fixed', 'value' => 5, 'min_amount' => 30, 'expires' => '2027-06-30'],
        'VIP20' => ['type' => 'percent', 'value' => 20, 'min_amount' => 100, 'expires' => '2027-12-31'],
        'EXPIRED10' => ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'expires' => '2025-12-31'],
    ];

    // =====================================================================
    // 会话状态
    // =====================================================================

    /** @var array<int, array<string, mixed>> 当前会话的对话上下文 */
    private array $messages = [];

    private string $sessionId;

    /** @var array<int, array<string, mixed>> 工具定义（JSON Schema），每次请求都带给模型 */
    private array $tools;

    public function __construct(
        private SessionManager $sessions,
        private ContextCompressor $compressor,
    ) {
        // 工具描述就是提示词：模型靠 description 决定调谁、靠 parameters 决定传什么参数。
        // 描述写得越清楚，模型调错工具/漏参数的概率越低（工具设计 > 模型选择）。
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
            $this->tool(
                'search_product',
                '按关键字搜索商品，返回匹配商品的 SKU、名称、品类、价格和库存。用户想找商品时调用。',
                ['keyword' => ['type' => 'string', 'description' => '搜索关键字，支持中英文，可匹配商品名、SKU、品类或英文别名，如 耳机、电子、earbuds']],
                ['keyword'],
            ),
            $this->tool(
                'calculate_shipping',
                '根据目的国家和包裹重量计算跨境运费与预计时效。用户问运费时调用。',
                [
                    'country' => ['type' => 'string', 'description' => '目的国家代码，两位大写字母，如 US、GB、DE、JP、AU'],
                    'weight_kg' => ['type' => 'number', 'description' => '包裹重量，单位公斤，如 1.5'],
                ],
                ['country', 'weight_kg'],
            ),
            $this->tool(
                'apply_coupon',
                '校验优惠券是否有效，并在提供订单金额时计算优惠金额。用户问优惠券、折扣、促销码时调用。',
                [
                    'code' => ['type' => 'string', 'description' => '优惠券码，如 WELCOME10'],
                    'order_amount' => ['type' => 'number', 'description' => '订单金额，单位美元；提供后可计算优惠，不提供则只校验有效性'],
                ],
                ['code'],
            ),
        ];
    }

    /**
     * 多轮对话：把用户输入追加进上下文，然后跑 ReAct 循环直到模型给出最终回答。
     *
     * $onToolCall 用于观察工具执行过程（CLI 打印 / Web 面板）：
     * fn(string $name, string $argsJson, array $result)
     */
    public function chat(string $sessionId, string $input, ?callable $onToolCall = null): string
    {
        $this->sessionId = $sessionId;
        $this->messages = $this->sessions->getMessages($sessionId);

        // 新会话先写入 system prompt，后续请求都从 Cache 恢复完整上下文。
        if ($this->messages === []) {
            $this->appendMessage([
                'role' => 'system',
                'content' => '你是跨境电商客服助手。只依据工具返回值回答，查不到就直说，不要编造。',
            ]);
        }

        // 1. 先把用户输入写入 messages，role=user
        $this->appendMessage(['role' => 'user', 'content' => $input]);
        $this->compressIfNeeded();

        // max_steps 是保险丝：防止模型陷入"调工具 -> 再调 -> ..."的死循环
        $maxSteps = config('agent.max_steps');

        for ($step = 0; $step < $maxSteps; $step++) {
            // 2. 请求模型。注意每次请求都带完整 messages，模型才能看到历史工具结果
            $message = $this->completion();

            // 3. 没有 tool_calls，说明模型已经给出最终回答，循环结束
            if (empty($message['tool_calls'])) {
                $content = trim((string) ($message['content'] ?? ''));

                if ($content === '') {
                    throw new RuntimeException('模型返回空回答，对话上下文：'.json_encode($this->messages, JSON_UNESCAPED_UNICODE));
                }

                $this->appendMessage(['role' => 'assistant', 'content' => $content]);

                return $content;
            }

            // 4. 有 tool_calls：先把这条 assistant 消息原样写入上下文。
            //    必须保留 tool_calls 字段，因为后面的 role=tool 消息要用 tool_call_id 与之对应。
            $this->appendAssistant($message);

            // 5. 模型一次可能要求调用多个工具，逐个执行
            foreach ($message['tool_calls'] as $call) {
                $name = $call['function']['name'] ?? '';
                // arguments 是 JSON 字符串（不是数组），例如 "{\"order_id\":\"A1001\"}"
                $arguments = $call['function']['arguments'] ?? '{}';
                $result = $this->runTool($name, $arguments);

                $onToolCall?->__invoke($name, $arguments, $result);

                // 6. 工具结果回写：role=tool，tool_call_id 必须和上面那条 tool_call 的 id 一致，
                //    模型靠它把"结果"和"自己刚才的调用请求"配对。
                $this->appendMessage([
                    'role' => 'tool',
                    'tool_call_id' => $call['id'] ?? '',
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ]);
            }

            // 7. 进入下一轮循环：再请求模型，让它基于工具结果继续推理/回答
        }

        // 超过 max_steps 仍未收敛，直接中止，避免无限循环拖垮服务
        $answer = '超过最大步数，已中止。';
        $this->appendMessage(['role' => 'assistant', 'content' => $answer]);

        return $answer;
    }

    /**
     * 请求一次模型，返回 choices[0].message 节点。
     *
     * 走的是 OpenAI 兼容的 /chat/completions 接口，所以 DeepSeek / 豆包 /
     * Moonshot / MiniMax 只要换 base_url + api_key + model 就能复用。
     */
    private function completion(): array
    {
        $response = Http::withToken(config('agent.api_key'))
            ->timeout(config('agent.timeout'))
            ->acceptJson()
            ->post(rtrim(config('agent.base_url'), '/').'/chat/completions', [
                'model' => config('agent.model'),
                'messages' => $this->messages,
                'tools' => $this->tools,
                // temperature=0：客服场景要稳定，减少随机发挥
                'temperature' => 0,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('模型调用失败：'.$response->status().' '.$response->body());
        }

        $data = $response->json();

        // OpenAI 兼容响应结构：
        // { "choices": [ { "message": { "role": "assistant", "content": ..., "tool_calls": [...] } } ] }
        if (empty($data['choices'])) {
            throw new RuntimeException('模型返回空 choices：'.$response->body());
        }

        $message = $data['choices'][0]['message'] ?? null;

        if ($message === null) {
            throw new RuntimeException('模型返回结构异常：'.json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return $message;
    }

    /**
     * 只回传模型需要的字段，避免 reasoning_content 等额外字段污染上下文。
     *
     * tool_calls 的结构是数组，每个元素形如：
     * [
     *   'id' => 'call_xxx',
     *   'type' => 'function',
     *   'function' => ['name' => 'query_order', 'arguments' => '{"order_id":"A1001"}'],
     * ]
     */
    private function appendAssistant(array $message): void
    {
        $clean = [
            'role' => 'assistant',
            'content' => $message['content'] ?? null,
            'tool_calls' => $message['tool_calls'],
        ];

        $this->appendMessage($clean);
    }

    private function compressIfNeeded(): void
    {
        $rounds = count(array_filter(
            $this->messages,
            fn (array $message): bool => ($message['role'] ?? null) === 'user',
        ));

        if ($rounds < config('agent.compress_after_rounds')) {
            return;
        }

        $compressed = $this->compressor->truncate(
            $this->messages,
            config('agent.keep_rounds'),
        );

        $this->sessions->reset($this->sessionId);
        $this->messages = [];

        foreach ($compressed as $message) {
            $this->appendMessage($message);
        }
    }

    private function appendMessage(array $message): void
    {
        $this->messages[] = $message;
        $this->sessions->append($this->sessionId, $message);
    }

    /**
     * 执行工具；任何异常都转成 error 交还模型，而不是让程序崩掉。
     *
     * 这样模型还有机会根据 error 换个参数重试，或者如实告诉用户查不到。
     */
    private function runTool(string $name, string $arguments): array
    {
        try {
            // arguments 是模型生成的 JSON 字符串，可能为空，也可能格式错误，
            // 所以统一兜底成 '{}'，并用 JSON_THROW_ON_ERROR 显式暴露解析失败。
            $args = json_decode($arguments ?: '{}', true, 512, JSON_THROW_ON_ERROR);

            return match ($name) {
                'query_order' => $this->queryOrder($args['order_id'] ?? ''),
                'query_logistics' => $this->queryLogistics($args['order_id'] ?? ''),
                'get_return_policy' => $this->getReturnPolicy($args['category'] ?? ''),
                'search_product' => $this->searchProduct((string) ($args['keyword'] ?? '')),
                'calculate_shipping' => $this->calculateShipping(
                    (string) ($args['country'] ?? ''),
                    (float) ($args['weight_kg'] ?? 0),
                ),
                'apply_coupon' => $this->applyCoupon(
                    (string) ($args['code'] ?? ''),
                    isset($args['order_amount']) ? (float) $args['order_amount'] : null,
                ),
                default => ['error' => "未知工具：{$name}"],
            };
        } catch (Throwable $e) {
            return ['error' => '工具执行失败：'.$e->getMessage()];
        }
    }

    // =====================================================================
    // 具体工具实现
    // =====================================================================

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

    /**
     * 按关键字匹配商品名 / SKU / 品类 / 英文别名，大小写不敏感。
     * 多词英文（如 "bluetooth earbuds"）按空格拆开，任意一个词命中即返回。
     */
    private function searchProduct(string $keyword): array
    {
        $keyword = trim($keyword);

        if ($keyword === '') {
            return ['error' => '请提供搜索关键字'];
        }

        $tokens = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY);

        $matched = array_values(array_filter(self::PRODUCTS, function (array $product) use ($tokens): bool {
            $haystacks = [$product['name'], $product['sku'], $product['category'], ...$product['keywords']];

            foreach ($tokens as $token) {
                foreach ($haystacks as $haystack) {
                    if (mb_stripos($haystack, $token) !== false) {
                        return true;
                    }
                }
            }

            return false;
        }));

        if ($matched === []) {
            return ['keyword' => $keyword, 'count' => 0, 'products' => [], 'message' => '没有找到相关商品'];
        }

        // keywords 只用于检索，不返回给模型，避免噪音
        $products = array_map(function (array $product): array {
            unset($product['keywords']);

            return $product;
        }, $matched);

        return ['keyword' => $keyword, 'count' => count($products), 'products' => $products];
    }

    /** 首重费 + 每公斤续重费 × 重量，重量上限 30kg */
    private function calculateShipping(string $country, float $weightKg): array
    {
        $code = strtoupper(trim($country));
        $rate = self::SHIPPING_RATES[$code] ?? null;

        if ($rate === null) {
            return ['error' => "暂不支持该目的地：{$country}", 'supported_countries' => array_keys(self::SHIPPING_RATES)];
        }

        if ($weightKg <= 0 || $weightKg > 30) {
            return ['error' => '包裹重量需在 0-30 公斤之间'];
        }

        return [
            'country' => $code,
            'weight_kg' => $weightKg,
            'shipping_fee' => round($rate['base'] + $rate['per_kg'] * $weightKg, 2),
            'currency' => 'USD',
            'estimated_days' => $rate['days'],
        ];
    }

    /**
     * 校验优惠券；提供订单金额时顺带算优惠。
     * 不传 order_amount 就只做有效性校验（券是否存在、是否过期）。
     */
    private function applyCoupon(string $code, ?float $orderAmount): array
    {
        $code = strtoupper(trim($code));
        $coupon = self::COUPONS[$code] ?? null;

        if ($coupon === null) {
            return ['valid' => false, 'code' => $code, 'error' => "优惠券 {$code} 不存在"];
        }

        // YYYY-MM-DD 格式可以直接按字符串比较
        if (now()->toDateString() > $coupon['expires']) {
            return ['valid' => false, 'code' => $code, 'error' => "优惠券已过期（{$coupon['expires']}）"];
        }

        if ($orderAmount === null) {
            return [
                'valid' => true,
                'code' => $code,
                'type' => $coupon['type'],
                'value' => $coupon['value'],
                'min_amount' => $coupon['min_amount'],
                'note' => '未提供订单金额，仅校验有效性',
            ];
        }

        if ($orderAmount < $coupon['min_amount']) {
            return [
                'valid' => false,
                'code' => $code,
                'error' => "订单金额需满 {$coupon['min_amount']} 才能使用",
            ];
        }

        $discount = $coupon['type'] === 'percent'
            ? round($orderAmount * $coupon['value'] / 100, 2)
            : min($coupon['value'], $orderAmount);

        return [
            'valid' => true,
            'code' => $code,
            'type' => $coupon['type'],
            'value' => $coupon['value'],
            'order_amount' => $orderAmount,
            'discount' => $discount,
            'final_amount' => round($orderAmount - $discount, 2),
            'currency' => 'USD',
        ];
    }

    // =====================================================================
    // 工具定义构造器
    // =====================================================================

    /**
     * 生成一条 OpenAI Function Calling 格式的工具定义。
     * parameters 是 JSON Schema：properties 描述参数，required 决定哪些必填。
     * required 要和实际必填参数对齐，否则模型可能漏传，工具只能拿到空值。
     */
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

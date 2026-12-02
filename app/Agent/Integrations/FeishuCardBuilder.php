<?php

namespace App\Agent\Integrations;

/**
 * 把工具返回的结构化数据转成飞书卡片。
 *
 * 只有能明确识别的工具结果才出卡片（商品搜索 / 订单 / 运费），
 * 其余情况返回 null，由调用方回退成纯文本。
 */
class FeishuCardBuilder
{
    /**
     * 在一轮对话的工具结果里挑最值得展示的一个生成卡片。
     *
     * @param  array<string, array<string, mixed>>  $toolResults  以工具名为 key 的结果集
     * @param  string  $answer  模型的最终回答，作为卡片备注保留
     * @return array<string, mixed>|null
     */
    public function fromToolResults(array $toolResults, string $answer = ''): ?array
    {
        // 后发生的工具调用优先级更高（例如先查订单再查物流）
        foreach (array_reverse($toolResults, true) as $name => $result) {
            $card = match ($name) {
                'search_product' => $this->productCard($result, $answer),
                'query_order' => $this->orderCard($result, $answer),
                'calculate_shipping' => $this->shippingCard($result, $answer),
                default => null,
            };

            if ($card !== null) {
                return $card;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    public function productCard(array $result, string $answer = ''): ?array
    {
        $products = $result['products'] ?? [];

        if (! is_array($products) || $products === []) {
            return null;
        }

        $elements = [];

        foreach (array_slice($products, 0, 5) as $product) {
            $elements[] = [
                'tag' => 'div',
                'text' => [
                    'tag' => 'lark_md',
                    'content' => sprintf(
                        "**%s. %s**\nSKU：%s　价格：%s　库存：%s",
                        (string) ($product['id'] ?? '-'),
                        (string) ($product['name'] ?? '未命名商品'),
                        (string) ($product['sku'] ?? '-'),
                        $this->money($product['price'] ?? null, (string) ($product['currency'] ?? 'USD')),
                        (string) ($product['stock'] ?? '-'),
                    ),
                ],
            ];
        }

        $first = $products[0];

        if (isset($first['id'])) {
            $elements[] = [
                'tag' => 'action',
                'actions' => [
                    $this->button('查看详情', '查询商品 '.$first['id'].' 的详情', 'primary'),
                ],
            ];
        }

        return $this->card('搜索结果', $elements, $answer);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    public function orderCard(array $result, string $answer = ''): ?array
    {
        $orderId = (string) ($result['id'] ?? '');

        if ($orderId === '' || isset($result['error'])) {
            return null;
        }

        $lines = [
            '**状态**：'.(string) ($result['status'] ?? '-'),
            '**金额**：'.$this->money($result['total_amount'] ?? null, (string) ($result['currency'] ?? 'USD')),
        ];

        if (! empty($result['tracking_number'])) {
            $lines[] = '**物流单号**：'.$result['tracking_number'];
        }

        foreach ($result['items'] ?? [] as $item) {
            $lines[] = sprintf('• %s × %s', (string) ($item['sku'] ?? '-'), (string) ($item['qty'] ?? '-'));
        }

        return $this->card('订单 '.$orderId, [
            ['tag' => 'div', 'text' => ['tag' => 'lark_md', 'content' => implode("\n", $lines)]],
            [
                'tag' => 'action',
                'actions' => [
                    $this->button('催发货', '帮我催一下订单 '.$orderId.' 的发货', 'primary'),
                    $this->button('查物流', '订单 '.$orderId.' 的物流到哪了？'),
                ],
            ],
        ], $answer);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    public function shippingCard(array $result, string $answer = ''): ?array
    {
        if (isset($result['error']) || ! isset($result['shipping_fee'])) {
            return null;
        }

        $lines = [
            '**目的地**：'.(string) ($result['country'] ?? '-'),
            '**运费**：'.$this->money($result['shipping_fee'], (string) ($result['currency'] ?? 'USD')),
            '**预计时效**：'.(string) ($result['estimated_days'] ?? '-').' 天',
        ];

        if (! empty($result['carrier'])) {
            $lines[] = '**承运商**：'.$result['carrier'];
        }

        return $this->card('运费计算结果', [
            ['tag' => 'div', 'text' => ['tag' => 'lark_md', 'content' => implode("\n", $lines)]],
        ], $answer);
    }

    /**
     * 转人工卡片：明确告知用户已转接，并保留路由原因。
     *
     * @param  array{reason?: string, sentiment?: string, answer?: string}  $result
     * @return array<string, mixed>
     */
    public function handoffCard(array $result): array
    {
        $reason = trim((string) ($result['reason'] ?? ''));

        $lines = ['**原因**：'.($reason !== '' ? $reason : '-')];

        $sentiment = match ((string) ($result['sentiment'] ?? '')) {
            'positive' => '满意',
            'negative' => '不满',
            'angry' => '强烈不满',
            'neutral' => '正常',
            default => '',
        };

        if ($sentiment !== '') {
            $lines[] = "**情绪**：{$sentiment}";
        }

        $lines[] = '人工客服会尽快联系你，也可以补充订单号和联系方式以加快处理。';

        return $this->card('已转接人工客服', [
            ['tag' => 'div', 'text' => ['tag' => 'lark_md', 'content' => implode("\n", $lines)]],
        ], (string) ($result['answer'] ?? ''), 'orange');
    }

    /**
     * @param  array<int, array<string, mixed>>  $elements
     * @return array<string, mixed>
     */
    private function card(string $title, array $elements, string $answer, string $template = 'blue'): array
    {
        if ($answer !== '') {
            $elements[] = ['tag' => 'hr'];
            $elements[] = [
                'tag' => 'note',
                'elements' => [
                    ['tag' => 'plain_text', 'content' => mb_substr($answer, 0, 500)],
                ],
            ];
        }

        return [
            'config' => ['wide_screen_mode' => true],
            'header' => [
                'template' => $template,
                'title' => ['tag' => 'plain_text', 'content' => $title],
            ],
            'elements' => $elements,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function button(string $text, string $query, string $type = 'default'): array
    {
        return [
            'tag' => 'button',
            'text' => ['tag' => 'plain_text', 'content' => $text],
            'type' => $type,
            'value' => ['action' => 'query', 'query' => $query],
        ];
    }

    private function money(mixed $amount, string $currency): string
    {
        if (! is_numeric($amount)) {
            return '-';
        }

        return number_format((float) $amount, 2).' '.$currency;
    }
}

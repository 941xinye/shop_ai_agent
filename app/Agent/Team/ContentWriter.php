<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use App\Agent\LLMClient;
use DomainException;
use Illuminate\Http\Client\ConnectionException;

class ContentWriter
{
    public function __construct(private LLMClient $llm, private StoreRegistry $stores, private ReviewSource $source) {}

    public function analyze(string $reviews, callable $active): array
    {
        $url = null;
        if (ReviewSource::isUrl($reviews)) {
            [$reviews,$url] = $this->source->fetch($reviews, $active);
        }
        if (! $active()) {
            return [];
        }
        $lines = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/u', $reviews)), fn ($line) => $line !== '')));
        $result = $this->generate('voc', ['reviews' => $lines], [
            'issues' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['pain', 'quote'],
                    'properties' => ['pain' => ['type' => 'string'], 'quote' => ['type' => 'string']],
                ],
            ],
        ]);
        $issues = [];
        $used = [];
        foreach (is_array($result['issues'] ?? null) ? $result['issues'] : [] as $item) {
            $pain = $item['pain'] ?? null;
            $quote = $item['quote'] ?? null;
            if (! is_string($pain) || ! is_string($quote) || mb_strlen($pain) > 120 || mb_strlen($quote) > 160) {
                continue;
            }
            $key = mb_strtolower(preg_replace('/[^\pL\pN]/u', '', $pain));
            $quote = trim($quote);
            if ($key === '' || isset($issues[$key]) || mb_strlen(preg_replace('/[^\pL\pN]/u', '', $quote)) < 2) {
                continue;
            }
            foreach ($issues as $issue) {
                if (str_contains($quote, $issue['quote']) || str_contains($issue['quote'], $quote)) {
                    continue 2;
                }
            }
            foreach ($lines as $index => $line) {
                if (! isset($used[$index]) && str_contains($line, $quote)) {
                    $used[$index] = true;
                    $issues[$key] = compact('pain', 'quote') + ['review_id' => $index + 1];
                    break;
                }
            }
            if (count($issues) === 3) {
                break;
            }
        }
        if (count($issues) < 3) {
            throw new DomainException('[INPUT_MISSING] 请每行粘贴一条评论，至少三条，需能提取三个不同痛点及独立原文证据。');
        }

        return ['issues' => array_values($issues), 'review_count' => count($lines), 'evidence_count' => count($used), 'reviews' => $lines, 'source' => $url];
    }

    public function product(object $task): array
    {
        try {
            $product = $this->stores->wooCommerceFor($task->store_name)?->getProductBySku($task->sku);
        } catch (ConnectionException) {
            throw new DomainException('店铺连接失败，请检查网络后重试。');
        }
        if (! $product) {
            throw new DomainException('WooCommerce 站点未配置。');
        }
        if (isset($product['error'])) {
            if (($product['code'] ?? null) === 'sku_not_found') {
                throw new DomainException('未找到已发布的商品，请核对 SKU。');
            }
            throw new DomainException(match ($product['http_status'] ?? 0) {
                401,403 => '店铺认证失败或无商品读取权限。',
                404 => '店铺商品接口不存在，请检查 REST 地址。',
                default => '店铺商品接口异常，请稍后重试。',
            });
        }
        $specs = [];
        foreach ($product['attributes'] as $attr) {
            if ($attr['visible'] && $attr['options']) {
                $specs[] = $attr['name'].' — '.implode(', ', $attr['options']);
            }
        }
        if (! $specs || trim($product['name']) === '') {
            throw new DomainException('[INPUT_MISSING] 请补齐商品名称和公开属性后重新提交。');
        }

        return ['name' => $product['name'], 'specs' => $specs, 'permalink' => ReviewSource::publicUrl($product['permalink']), 'sku' => $task->sku, 'store' => $task->store_name];
    }

    public function article(object $task, array $voc, callable $active, ?array $product = null): array
    {
        $product ??= $this->product($task);
        $specs = $product['specs'];
        $voc = ['issues' => array_map(fn ($issue) => array_intersect_key($issue, array_flip(['pain', 'quote', 'review_id'])), $voc['issues'])];
        if (! $active()) {
            return [];
        }
        $result = $this->generate('geo', [
            'locale' => $task->locale,
            'name' => $product['name'],
            'specs' => $specs,
            'voc' => $voc,
        ], ['title' => ['type' => 'string'], 'body' => ['type' => 'string']]);
        foreach (['title' => 180, 'body' => 2800] as $key => $limit) {
            if (! is_string($result[$key] ?? null) || trim($result[$key]) === '' || mb_strlen($result[$key]) > $limit) {
                throw new DomainException('草稿为空或超长，请重新提交。');
            }
        }
        SpecConsistency::verify($result['title']."\n".$result['body'], $specs, $product['name']);
        $source = $task->store_name.' / SKU '.$task->sku.' / '.$product['permalink'];
        $draft = $result['title']."\n\n".$result['body']."\n\n".implode("\n", $specs)."\n来源：".$source;
        if (strlen($draft) > 14500) {
            throw new DomainException('商品资料超出消息长度限制，请精简属性后重新提交。');
        }

        return compact('draft', 'specs', 'source', 'product') + array_intersect_key($result, ['title' => true, 'body' => true]);
    }

    private function generate(string $agent, array $input, array $properties): array
    {
        return $this->llm->chatStructured([
            ['role' => 'system', 'content' => file_get_contents(resource_path("prompts/team/$agent/write.md"))],
            ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        ], ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)], config("team.agents.$agent.model"));
    }
}

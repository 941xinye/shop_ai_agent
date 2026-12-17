<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use App\Agent\LLMClient;
use App\Agent\Team\Compliance\ComplianceGuard;
use App\Agent\Team\Contracts\ProductBrief;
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
        $rows = ReviewStats::normalize($reviews);
        if (! $rows) {
            throw new DomainException('[NO_REVIEWS] 请补充有效评论。');
        }
        $lines = array_column($rows, 'text');
        $result = $this->generate('voc', ['reviews' => $rows, 'metrics' => ReviewStats::compute($rows)], [
            'attributions' => ReviewStats::attributionSchema(),
            'issues' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'required' => ['pain', 'quote'],
                    'properties' => ['pain' => ['type' => 'string'], 'quote' => ['type' => 'string']],
                ],
            ],
        ]);
        if (! is_array($result['issues'] ?? null) || ! array_is_list($result['issues'])) {
            throw new DomainException('[VOC_INVALID] 评论分析格式异常，请重试任务。');
        }
        $rows = ReviewStats::attribute($rows, $result['attributions'] ?? []);
        $metrics = ReviewStats::compute($rows);
        $issues = [];
        $used = [];
        foreach ($result['issues'] as $item) {
            $pain = $item['pain'] ?? null;
            $quote = $item['quote'] ?? null;
            if (! is_string($pain) || ! is_string($quote) || mb_strlen($pain) > 120 || mb_strlen($quote) > 160) {
                continue;
            }
            $pain = ReviewStats::redact($pain);
            $key = mb_strtolower(preg_replace('/[^\pL\pN]/u', '', $pain));
            $quote = trim($quote);
            if ($key === '' || isset($issues[$key]) || mb_strlen(preg_replace('/[^\pL\pN]/u', '', str_replace('[REDACTED]', '', $quote))) < 2) {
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
        if (! $issues && $result['issues']) {
            throw new DomainException('[VOC_INVALID] 模型返回的问题均无法核对原文，请重试或补充评论。');
        }

        return ['issues' => array_values($issues), 'review_count' => count($lines), 'evidence_count' => count($used), 'reviews' => $rows, 'source' => $url, 'metrics' => $metrics];
    }

    public function health(object $task): array
    {
        return ProductHealth::inspect($this, $task, $this->stores->find($task->store_name) ?? []);
    }

    public function product(object $task): array
    {
        return $this->snapshot($task, $this->currentProduct($task));
    }

    public function verifySite(object $task): void
    {
        if (! ProductBatch::matchesSite($task, $this->stores->find($task->store_name))) {
            throw new DomainException('任务站点已变更，请重新提交。');
        }
    }

    public function currentProduct(object $task): array
    {
        $this->verifySite($task);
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

        if (! empty($task->batch_no) && ($product['status'] ?? null) !== 'publish') {
            throw new DomainException('未找到已发布的商品，请核对 SKU。');
        }

        return $product;
    }

    public function snapshot(object $task, array $product): array
    {
        $specs = [];
        foreach ($product['attributes'] as $attr) {
            if ($attr['visible'] && $attr['options']) {
                $specs[] = $attr['name'].' — '.implode(', ', $attr['options']);
            }
        }
        if (! $specs || trim($product['name']) === '') {
            throw new DomainException('[INPUT_MISSING] 请补齐商品名称和公开属性后重新提交。');
        }

        return ['id' => $product['id'], 'name' => $product['name'], 'specs' => $specs, 'permalink' => ReviewSource::publicUrl($product['permalink']), 'sku' => $task->sku, 'store' => $task->store_name];
    }

    public function article(object $task, array $voc, callable $active, ?array $product = null): array
    {
        $product ??= $this->product($task);
        $specs = $product['specs'];
        $voc = ['issues' => array_map(fn ($issue) => array_intersect_key($issue, array_flip(['pain', 'quote', 'review_id'])), $voc['issues'])];
        if (! $active()) {
            return [];
        }
        $site = $this->stores->find($task->store_name);
        if (($site['driver'] ?? null) !== 'woocommerce' || ! ProductBatch::matchesSite($task, $site)) {
            throw new DomainException('站点已变更，请重新提交。');
        }
        $brief = ProductBrief::build($product, $site, $voc['issues'], $task->locale);
        ComplianceGuard::verifyFacts($brief);
        $input = ['locale' => $task->locale, 'name' => $product['name'], 'specs' => $specs, 'voc' => $voc,
            'forbidden_words' => $brief['forbidden_words'], 'usage_scope_confirmed' => $brief['usage_scope_confirmed'],
            'authorized_brands' => $brief['authorized_brands']];
        $lint = ['attempts' => []];
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            if (! $active()) {
                return [];
            }
            $raw = $this->generate('geo', $input, ListingDraft::fields());
            try {
                [$result,$check] = ListingDraft::validate($raw, $brief);
            } catch (DomainException $e) {
                if (str_starts_with($e->getMessage(), '[PARAM_DROPPED]')) {
                    throw $e;
                }
                $check = ['errors' => [$e->getMessage()]];
            }
            $lint['attempts'][] = $check;
            if (! $check['errors']) {
                break;
            }
            if ($attempt === 2) {
                throw new DomainException('[QA_FAILED] 改写后仍未通过检查：'.implode(', ', $check['errors']));
            }
            $input['previous_errors'] = $check['errors'];
        }
        $brief['keyword_classified'] = $result['keywords'];
        unset($brief['monitored_brands'],$brief['monitored_scenes']);
        $result['brief_version'] = $brief['brief_version'];
        $result['selected_title'] = $result['title'] = $result['titles'][0];
        $result['description_html'] = ListingDraft::html($result, $brief);
        $source = $task->store_name.' / SKU '.$task->sku.' / '.$product['permalink'];
        $draft = $result['title']."\n\n".$result['short_description']."\n\n".$result['body']."\n\n".implode("\n", $specs)."\n来源：".$source;
        if (strlen($draft) > 14500) {
            throw new DomainException('商品资料超出消息长度限制，请精简属性后重新提交。');
        }

        return compact('draft', 'specs', 'source', 'product', 'lint', 'brief') + $result;
    }

    private function generate(string $agent, array $input, array $properties): array
    {
        return $this->llm->chatStructured([
            ['role' => 'system', 'content' => file_get_contents(resource_path("prompts/team/$agent/write.md"))],
            ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        ], ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)], config("team.agents.$agent.model"));
    }
}

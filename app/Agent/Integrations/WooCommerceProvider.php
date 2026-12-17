<?php

namespace App\Agent\Integrations;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * WooCommerce REST API v3 适配器。
 *
 * 文档：https://woocommerce.github.io/woocommerce-rest-api-docs/
 * 鉴权：HTTP Basic Auth（consumer_key + consumer_secret）
 */
class WooCommerceProvider implements StoreProviderInterface
{
    public function __construct(
        private readonly string $storeUrl,   // 如 https://yourstore.com
        private readonly string $consumerKey,
        private readonly string $consumerSecret,
        private readonly int $timeout = 15,
        private readonly ?string $proxy = null, // 出网代理，如 http://127.0.0.1:8800
        private readonly bool $allowListingReview = false,
        private readonly ?string $caFile = null,
    ) {}

    private function baseUrl(): string
    {
        return rtrim($this->storeUrl, '/').'/wp-json/wc/v3';
    }

    // Use edit context so that the comparison and backup contain stored HTML, not rendered output.
    public function listingForReview(string $id): array
    {
        $response = $this->listingRequest($id)->get($this->baseUrl().'/products/'.$id, ['context' => 'edit']);
        if (! $response->successful()) {
            throw new \DomainException('商品读取失败。');
        }

        return $this->listingState($id, $response->json());
    }

    private function listingState(string $id, mixed $raw): array
    {
        if (! is_array($raw) || (string) ($raw['id'] ?? '') !== $id || ($raw['status'] ?? '') !== 'publish'
            || ! is_string($raw['name'] ?? null) || ! is_string($raw['description'] ?? null) || ! is_string($raw['short_description'] ?? null)
            || empty($raw['date_modified_gmt'])) {
            throw new \DomainException('商品不可用或缺少版本信息。');
        }
        $fields = ['name' => $raw['name'], 'short_description' => $raw['short_description'], 'description' => $raw['description']];
        // WooCommerce timestamps have second precision. Track non-copy fields separately
        // so a concurrent change cannot become the baseline for a later rollback.
        $metadata = [];
        foreach (['sku', 'type', 'attributes', 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'stock_status'] as $key) {
            $metadata[$key] = $raw[$key] ?? null;
        }
        $revision = hash('sha256', json_encode([$id, $metadata], JSON_THROW_ON_ERROR));

        return ['product' => $this->mapProduct($raw), 'fields' => $fields, 'revision' => $revision,
            'version' => hash('sha256', json_encode([$revision, $raw['date_modified_gmt'], $fields], JSON_THROW_ON_ERROR))];
    }

    public function updateListingText(string $id, array $fields): string
    {
        if (count($fields) !== 3 || array_diff(array_keys($fields), ['name', 'short_description', 'description'])
            || count(array_filter($fields, 'is_string')) !== 3) {
            throw new \DomainException('只能更新标题、短描述和详情。');
        }
        $response = $this->listingRequest($id)->put($this->baseUrl().'/products/'.$id, $fields);
        if (! $response->successful()) {
            throw new \RuntimeException('无法确认商品更新。');
        }

        return $this->listingState($id, $response->json())['version'];
    }

    private function listingRequest(string $id): PendingRequest
    {
        if (! $this->allowListingReview || ! ctype_digit($id) || ! str_starts_with($this->storeUrl, 'https://') || $this->consumerKey === '' || $this->consumerSecret === '') {
            throw new \DomainException('请检查 HTTPS、商品编号和接口配置。');
        }

        return $this->request(true)->withoutRedirecting()->timeout(min(20, max(1, $this->timeout)));
    }

    private function request(bool $review = false): PendingRequest
    {
        $request = Http::withBasicAuth($this->consumerKey, $this->consumerSecret)->acceptJson();
        if ($this->caFile !== null) {
            return $request->withoutRedirecting()->withOptions(['verify' => $this->caFile, 'proxy' => '']);
        }

        return $review || $this->proxy ? $request->withOptions(['proxy' => $this->proxy ?: '']) : $request;
    }

    public function reportOrders(CarbonImmutable $start, CarbonImmutable $end): \Generator
    {
        $params = ['after' => $start->subSecond()->toIso8601String(), 'before' => $end->toIso8601String(),
            'dates_are_gmt' => 'true', 'orderby' => 'id', 'order' => 'asc', 'per_page' => 100, '_fields' => 'id,currency,total,line_items'];
        $received = 0;
        $expected = $pageCount = null;
        for ($page = 1; $page <= 50; $page++) {
            $response = $this->request()->withoutRedirecting()->timeout($this->timeout)
                ->get($this->baseUrl().'/orders', $params + ['page' => $page]);
            $rows = $response->json();
            if (! $response->ok() || ! str_starts_with(ltrim($response->body()), '[') || ! is_array($rows) || ! array_is_list($rows)) {
                throw new \RuntimeException('Invalid WooCommerce order page');
            }
            $total = $response->header('X-WP-Total');
            $pages = $response->header('X-WP-TotalPages');
            if (($total !== '' && ! ctype_digit($total)) || ($pages !== '' && ! ctype_digit($pages))) {
                throw new \RuntimeException('Invalid WooCommerce pagination');
            }
            $expected ??= $total === '' ? null : (int) $total;
            $pageCount ??= $pages === '' ? null : (int) $pages;
            $received += count($rows);
            if (($expected !== null && (string) $expected !== $total)
                || ($pageCount !== null && (string) $pageCount !== $pages)
                || ($pageCount > $page && ! $rows)) {
                throw new \RuntimeException('Inconsistent WooCommerce pagination');
            }
            yield from $rows;
            if ($pageCount !== null ? $page >= $pageCount : count($rows) < 100) {
                if ($expected !== null && $received !== $expected) {
                    throw new \RuntimeException('Incomplete WooCommerce order list');
                }

                return;
            }
        }
        throw new \RuntimeException('Order report page limit reached');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $params = []): array
    {
        $response = $this->request()->timeout($this->timeout)->get($this->baseUrl().$endpoint, $params);

        if (! $response->successful()) {
            return ['error' => "WooCommerce API 调用失败：HTTP {$response->status()}", 'http_status' => $response->status(), 'body' => $response->json()];
        }

        $data = $response->json();

        return is_array($data) ? $data : ['error' => 'WooCommerce 返回了无效数据', 'http_status' => $response->status()];
    }

    public function getProducts(array $filters = []): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 10)));
        $params = ['per_page' => $limit, 'status' => 'publish'];

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $params['search'] = $keyword;
        }
        if (! empty($filters['category'])) {
            $params['category'] = $filters['category'];
        }

        $data = $this->get('/products', $params);

        if (isset($data['error'])) {
            return ['products' => [], 'total' => 0, 'error' => $data['error']];
        }

        if (! array_is_list($data) || array_filter($data, fn ($row) => ! is_array($row) || empty($row['id']))) {
            return ['products' => [], 'total' => 0, 'error' => 'WooCommerce 商品列表格式异常'];
        }
        $products = array_map($this->mapProduct(...), $data);
        // WooCommerce text search can miss exact SKUs, including numeric ones with leading zeroes.
        if ($keyword !== '' && ! str_contains($keyword, ',') && mb_strlen($keyword) <= 128) {
            $index = array_search($keyword, array_column($products, 'sku'), true);
            if ($index !== false) {
                array_unshift($products, array_splice($products, $index, 1)[0]);
            } else {
                $match = $this->getProductBySku($keyword, $params['category'] ?? null);
                if (! isset($match['error'])) {
                    array_unshift($products, $match);
                    $products = array_slice($products, 0, $limit);
                } elseif (($match['code'] ?? '') !== 'sku_not_found') {
                    return ['products' => [], 'total' => 0, 'error' => $match['error']];
                }
            }
        }

        return ['products' => $products, 'total' => count($products)];
    }

    public function getProduct(string $productId): array
    {
        if (ctype_digit($productId)) {
            $data = $this->get("/products/{$productId}");
            if (! empty($data['id'])) {
                return $this->mapProduct($data);
            }
            if (isset($data['error']) && ($data['http_status'] ?? null) !== 404) {
                return $data;
            }
        }

        return $this->getProductBySku($productId);
    }

    public function getProductBySku(string $productId, string|int|null $category = null): array
    {
        $params = ['sku' => $productId, 'status' => 'publish'];
        if ($category !== null) {
            $params['category'] = $category;
        }
        $list = $this->get('/products', $params);
        if (isset($list['error'])) {
            return $list;
        }
        if (! array_is_list($list) || array_filter($list, fn ($row) => ! is_array($row) || empty($row['id']))) {
            return ['error' => 'WooCommerce 商品列表格式异常'];
        }
        foreach ($list as $p) {
            if ($productId !== '' && ($p['sku'] ?? '') === $productId && ! empty($p['id'])) {
                return $this->mapProduct($p);
            }
        }

        return ['error' => "商品 {$productId} 不存在", 'code' => 'sku_not_found'];
    }

    public function getOrders(array $filters = []): array
    {
        $params = ['per_page' => (int) ($filters['limit'] ?? 10)];

        if (! empty($filters['status'])) {
            $params['status'] = $filters['status'];
        }
        if (! empty($filters['email'])) {
            $params['search'] = $filters['email'];
        }

        $data = $this->get('/orders', $params);

        if (isset($data['error'])) {
            return ['orders' => [], 'total' => 0, 'error' => $data['error']];
        }

        $orders = array_map($this->mapOrder(...), $data);

        return ['orders' => $orders, 'total' => count($orders)];
    }

    public function getOrder(string $orderId): array
    {
        $data = $this->get("/orders/{$orderId}");

        if (! empty($data['id'])) {
            return $this->mapOrder($data);
        }

        return ['error' => "订单 {$orderId} 不存在"];
    }

    public function getInventory(string $productId): array
    {
        $product = $this->getProduct($productId);

        if (isset($product['error'])) {
            return $product;
        }

        return [
            'product_id' => $product['id'],
            'sku' => $product['sku'] ?? '',
            'name' => $product['name'] ?? '',
            'available' => $product['stock'],
            'stock_status' => $product['stock_status'],
        ];
    }

    public function getShippingRates(array $params): array
    {
        // WooCommerce 需要 cart context，此处简化
        return [
            'country' => strtoupper($params['country'] ?? ''),
            'shipping_fee' => 0,
            'currency' => 'USD',
            'estimated_days' => '5-10',
            'carrier' => 'WooCommerce Shipping',
            'note' => 'WooCommerce 真实运费需传购物车，此处返回占位数据',
        ];
    }

    public function getTracking(string $orderId): array
    {
        $order = $this->getOrder($orderId);

        if (isset($order['error'])) {
            return $order;
        }

        $tracking = $order['tracking_number'] ?? null;

        if ($tracking === null) {
            return [
                'order_id' => $orderId,
                'tracking_number' => null,
                'carrier' => null,
                'current' => '暂无物流轨迹（订单尚未发货）',
                'updates' => [],
            ];
        }

        return [
            'order_id' => $orderId,
            'tracking_number' => $tracking,
            'carrier' => 'WooCommerce Shipping',
            'current' => '物流信息查询中',
            'updates' => [],
            'note' => 'WooCommerce 真实轨迹依赖物流插件（如 WooCommerce Shipping & Tax），此处返回基础数据',
        ];
    }

    /**
     * WooCommerce product -> 统一格式。
     *
     * 除原有列表/详情字段外，补齐内容生成（VOC / GEO）需要的结构化字段：
     * - 描述同时保留原始 HTML 与纯文本，避免 strip_tags 后丢失段落；
     * - attributes / variations 用于组装参数表；
     * - images 保留完整图库，image_url 继续指向首图；
     * - tags / type / permalink / 尺寸重量 / 评分销量用于关键词与文案上下文。
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function mapProduct(array $raw): array
    {
        $stock = 0;
        if (in_array($raw['stock_status'] ?? '', ['instock', 'in_stock'], true)) {
            $stock = isset($raw['stock_quantity']) ? (int) $raw['stock_quantity'] : null;
        }

        $images = $this->mapImages($raw['images'] ?? []);
        $descriptionHtml = (string) ($raw['description'] ?? '');
        $shortDescriptionHtml = (string) ($raw['short_description'] ?? '');
        $descriptionText = $this->plainText($descriptionHtml);
        $shortDescriptionText = $this->plainText($shortDescriptionHtml);

        return [
            'id' => (string) $raw['id'],
            'sku' => (string) ($raw['sku'] ?? ''),
            'name' => (string) ($raw['name'] ?? ''),
            'type' => (string) ($raw['type'] ?? 'simple'),
            'status' => (string) ($raw['status'] ?? ''),
            'permalink' => (string) ($raw['permalink'] ?? ''),
            'category' => implode(', ', array_column($raw['categories'] ?? [], 'name')),
            'tags' => $this->mapTags($raw['tags'] ?? []),
            'price' => (float) ($raw['price'] ?? 0),
            'regular_price' => (string) ($raw['regular_price'] ?? ''),
            'sale_price' => (string) ($raw['sale_price'] ?? ''),
            'on_sale' => (bool) ($raw['on_sale'] ?? false),
            'currency' => (string) ($raw['currency'] ?? 'USD'),
            'stock' => $stock,
            'stock_status' => (string) ($raw['stock_status'] ?? ''),
            'manage_stock' => (bool) ($raw['manage_stock'] ?? false),
            'backorders' => (string) ($raw['backorders'] ?? ''),
            // 保留原有 description 语义：正文为空时回退到短描述；同时提供显式字段供 GEO 使用。
            'description' => $descriptionText !== '' ? $descriptionText : $shortDescriptionText,
            // 原始 HTML 仅用于内容解析；发布前必须按白名单过滤。
            'description_html' => $descriptionHtml,
            'description_text' => $descriptionText,
            'short_description' => $shortDescriptionText,
            'short_description_html' => $shortDescriptionHtml,
            'attributes' => $this->mapAttributes($raw['attributes'] ?? []),
            'variations' => $this->mapIds($raw['variations'] ?? []),
            'images' => $images,
            'image_url' => $images[0]['src'] ?? null,
            'weight' => (string) ($raw['weight'] ?? ''),
            'dimensions' => [
                'length' => (string) ($raw['dimensions']['length'] ?? ''),
                'width' => (string) ($raw['dimensions']['width'] ?? ''),
                'height' => (string) ($raw['dimensions']['height'] ?? ''),
            ],
            'average_rating' => (float) ($raw['average_rating'] ?? 0),
            'rating_count' => (int) ($raw['rating_count'] ?? 0),
            'total_sales' => (int) ($raw['total_sales'] ?? 0),
            'purchase_note' => $this->plainText((string) ($raw['purchase_note'] ?? '')),
            'date_created' => $raw['date_created'] ?? null,
            'date_modified' => $raw['date_modified'] ?? null,
        ];
    }

    /**
     * 把 HTML 转为适合模型阅读的纯文本。
     *
     * 先移除 script/style 内容（strip_tags 会保留标签内文本），
     * 再把块级标签替换为空格，避免相邻段落粘连；最后解码实体并压缩空白。
     */
    private function plainText(string $html): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html) ?? $html;
        $text = preg_replace('/<br\s*\/?>/i', ' ', $text) ?? $text;
        $text = preg_replace('/<\/(p|li|h[1-6]|div|td|th)>/i', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * WooCommerce images -> 统一图库结构；过滤空地址并保留首图供 image_url 使用。
     *
     * @param  array<int, array<string, mixed>>  $images
     * @return array<int, array{id:int, src:string, alt:string, name:string}>
     */
    private function mapImages(array $images): array
    {
        $mapped = [];

        foreach ($images as $image) {
            $src = trim((string) ($image['src'] ?? ''));
            if ($src === '') {
                continue;
            }

            $mapped[] = [
                'id' => (int) ($image['id'] ?? 0),
                'src' => $src,
                'alt' => (string) ($image['alt'] ?? ''),
                'name' => (string) ($image['name'] ?? ''),
            ];
        }

        return $mapped;
    }

    /**
     * WooCommerce attributes -> 参数表可用结构。
     *
     * @param  array<int, array<string, mixed>>  $attributes
     * @return array<int, array{id:int, name:string, options:array<int, string>, visible:bool, variation:bool}>
     */
    private function mapAttributes(array $attributes): array
    {
        $mapped = [];

        foreach ($attributes as $attribute) {
            $name = trim((string) ($attribute['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $options = [];
            foreach ((array) ($attribute['options'] ?? []) as $option) {
                $option = trim((string) $option);
                if ($option !== '') {
                    $options[] = $option;
                }
            }

            $mapped[] = [
                'id' => (int) ($attribute['id'] ?? 0),
                'name' => $name,
                'options' => array_values(array_unique($options)),
                'visible' => (bool) ($attribute['visible'] ?? true),
                'variation' => (bool) ($attribute['variation'] ?? false),
            ];
        }

        return $mapped;
    }

    /**
     * WooCommerce tags -> 去重后的标签名列表，供关键词分类使用。
     *
     * @param  array<int, array<string, mixed>>  $tags
     * @return array<int, string>
     */
    private function mapTags(array $tags): array
    {
        $names = [];

        foreach ($tags as $tag) {
            $name = trim((string) ($tag['name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * 过滤非正数 ID（如 variations 中的空值），并统一转为整数。
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, int>
     */
    private function mapIds(array $ids): array
    {
        $mapped = [];

        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $mapped[] = $id;
            }
        }

        return array_values(array_unique($mapped));
    }

    /**
     * WooCommerce order -> 统一格式。
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function mapOrder(array $raw): array
    {
        $items = array_map(function (array $line): array {
            return [
                'sku' => $line['sku'] ?? '',
                'qty' => (int) ($line['quantity'] ?? 0),
                'price' => (float) ($line['price'] ?? 0),
            ];
        }, $raw['line_items'] ?? []);

        $tracking = null;
        // WooCommerce 追踪号是插件扩展字段，尝试从 meta_data 里取
        foreach ($raw['meta_data'] ?? [] as $meta) {
            if (isset($meta['key']) && stripos($meta['key'], 'tracking') !== false) {
                $tracking = is_array($meta['value']) ? json_encode($meta['value']) : $meta['value'];
                break;
            }
        }

        return [
            'id' => (string) $raw['id'],
            'email' => $raw['billing']['email'] ?? '',
            'status' => $raw['status'] ?? 'unknown',
            'items' => $items,
            'total_amount' => (float) ($raw['total'] ?? 0),
            'currency' => $raw['currency'] ?? 'USD',
            'tracking_number' => $tracking,
            'shipping_country' => $raw['shipping']['country'] ?? '',
            'created_at' => $raw['date_created'] ?? null,
        ];
    }
}

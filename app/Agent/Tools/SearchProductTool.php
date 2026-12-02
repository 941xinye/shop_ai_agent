<?php

namespace App\Agent\Tools;

class SearchProductTool implements ToolInterface
{
    private const PRODUCTS = [
        ['sku' => 'TWS-EARBUD-X', 'name' => '真无线蓝牙耳机', 'category' => '电子', 'price' => 19.95, 'stock' => 120, 'keywords' => ['tws', 'earbuds', 'bluetooth', 'wireless', 'headphones', 'earphone']],
        ['sku' => 'LED-LAMP-02', 'name' => 'LED 护眼台灯', 'category' => '家居', 'price' => 15.50, 'stock' => 40, 'keywords' => ['led', 'lamp', 'desk lamp', 'table lamp', 'light']],
        ['sku' => 'PHONE-CASE-03', 'name' => '磁吸手机壳', 'category' => '电子', 'price' => 6.99, 'stock' => 500, 'keywords' => ['phone case', 'case', 'cover', 'magsafe']],
        ['sku' => 'COTTON-TEE-01', 'name' => '纯棉圆领 T 恤', 'category' => '服饰', 'price' => 8.80, 'stock' => 300, 'keywords' => ['cotton', 'tee', 't-shirt', 'tshirt', 'shirt']],
    ];

    public function name(): string
    {
        return 'search_product';
    }

    public function description(): string
    {
        return '按关键字搜索商品，返回匹配商品的 SKU、名称、品类、价格和库存。用户想找商品时调用。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'keyword' => ['type' => 'string', 'description' => '搜索关键字，支持中英文，可匹配商品名、SKU、品类或英文别名，如 耳机、电子、earbuds'],
            ],
            'required' => ['keyword'],
        ];
    }

    public function execute(array $args): array
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));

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

        $products = array_map(function (array $product): array {
            unset($product['keywords']);

            return $product;
        }, $matched);

        return ['keyword' => $keyword, 'count' => count($products), 'products' => $products];
    }
}

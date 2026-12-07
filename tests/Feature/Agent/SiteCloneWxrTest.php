<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\WxrContentBuilder;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;

class SiteCloneWxrTest extends TestCase
{
    public function test_wxr_is_valid_and_contains_pages_categories_and_products_only(): void
    {
        $xml = (new WxrContentBuilder())->build([
            'pages' => [
                ['title' => '关于 & 我们', 'slug' => 'about-us', 'content' => '<p>授权与信任内容</p>', 'excerpt' => '摘要'],
                ['title' => '退换货政策', 'slug' => 'returns', 'content' => '<p>7 天无理由</p>'],
            ],
            'categories' => [
                ['name' => '新品', 'slug' => 'new-arrivals', 'description' => '最新', 'parent' => ''],
                ['name' => '配件', 'slug' => 'accessories', 'description' => '配件', 'parent' => 'new-arrivals'],
            ],
            'products' => [[
                'name' => '示例商品',
                'slug' => 'sample-product',
                'sku' => 'SA-001',
                'regular_price' => '99.00',
                'sale_price' => '79.00',
                'short_description' => '简短描述',
                'description' => '描述内容]]>带结束符',
                'stock_status' => 'instock',
                'category' => 'new-arrivals',
                'category_name' => '新品',
            ]],
        ], 'https://target.example.com');

        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($xml), 'WXR 必须是合法 XML');

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('wp', 'http://wordpress.org/export/1.2/');
        $xpath->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');

        $this->assertSame('1.2', $xpath->evaluate('string(/rss/channel/wp:wxr_version)'));
        $this->assertSame(2, $xpath->query('/rss/channel/item[wp:post_type="page"]')->length);
        $this->assertSame(1, $xpath->query('/rss/channel/item[wp:post_type="product"]')->length);
        $this->assertSame(2, $xpath->query('/rss/channel/wp:term[wp:term_taxonomy="product_cat"]')->length);

        $this->assertStringContainsString('关于 & 我们', $xpath->evaluate('string(/rss/channel/item[1]/title)'));
        $this->assertStringContainsString('授权与信任内容', $xpath->evaluate('string(/rss/channel/item[1]/content:encoded)'));
        $this->assertStringContainsString('描述内容]]>带结束符', $xpath->evaluate('string(//item[wp:post_type="product"]/content:encoded)'));

        $sku = $xpath->evaluate('string(//item[wp:post_type="product"]/wp:postmeta[wp:meta_key="_sku"]/wp:meta_value)');
        $price = $xpath->evaluate('string(//item[wp:post_type="product"]/wp:postmeta[wp:meta_key="_price"]/wp:meta_value)');
        $sale = $xpath->evaluate('string(//item[wp:post_type="product"]/wp:postmeta[wp:meta_key="_sale_price"]/wp:meta_value)');

        $this->assertSame('SA-001', $sku);
        $this->assertSame('79.00', $price);
        $this->assertSame('79.00', $sale);

        $this->assertSame(0, $xpath->query('//wp:user | //wp:order | //wp:comment')->length);
    }
}

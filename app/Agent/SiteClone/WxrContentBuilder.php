<?php

namespace App\Agent\SiteClone;

/**
 * 生成 WordPress WXR 1.2 内容包：内容页、商品分类、源站商品草稿或示例商品。
 *
 * 不导入订单、用户、评论、优惠券与附件。
 */
class WxrContentBuilder
{
    /**
     * @param  array<string, mixed>  $content
     */
    public function build(array $content, string $siteUrl): string
    {
        $siteUrl = rtrim($siteUrl, '/').'/';
        $pages = (array) ($content['pages'] ?? []);
        $categories = (array) ($content['categories'] ?? []);
        $products = (array) ($content['products'] ?? []);
        $now = now()->utc();
        $date = $now->format('Y-m-d H:i:s');
        $rfc = $now->format(DATE_RSS);
        $postId = 1000;

        $xml = '<?xml version="1.0" encoding="UTF-8" ?>'."\n";
        $xml .= '<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wfw="http://wellformedweb.org/CommentAPI/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">'."\n";
        $xml .= "<channel>\n";
        $xml .= '  <title>'.self::escape('Shop Agent Clone Content')."</title>\n";
        $xml .= '  <link>'.self::escape($siteUrl)."</link>\n";
        $xml .= '  <description>'.self::escape('一键仿站生成的内容包：内容页、商品分类与商品。')."</description>\n";
        $xml .= '  <pubDate>'.$rfc."</pubDate>\n";
        $xml .= "  <language>zh-CN</language>\n";
        $xml .= "  <wp:wxr_version>1.2</wp:wxr_version>\n";
        $xml .= '  <wp:base_site_url>'.self::escape($siteUrl)."</wp:base_site_url>\n";
        $xml .= '  <wp:base_blog_url>'.self::escape($siteUrl)."</wp:base_blog_url>\n";
        $xml .= "  <wp:author>\n";
        $xml .= "    <wp:author_id>1</wp:author_id>\n";
        $xml .= "    <wp:author_login><![CDATA[admin]]></wp:author_login>\n";
        $xml .= "    <wp:author_email><![CDATA[admin@example.com]]></wp:author_email>\n";
        $xml .= "    <wp:author_display_name><![CDATA[Administrator]]></wp:author_display_name>\n";
        $xml .= "    <wp:author_first_name><![CDATA[]]></wp:author_first_name>\n";
        $xml .= "    <wp:author_last_name><![CDATA[]]></wp:author_last_name>\n";
        $xml .= "  </wp:author>\n";

        foreach (array_values($categories) as $category) {
            $slug = $this->slug((string) ($category['slug'] ?? $category['name'] ?? 'category'));
            $name = (string) ($category['name'] ?? $slug);
            $parent = $this->slug((string) ($category['parent'] ?? ''));
            $description = (string) ($category['description'] ?? '');

            $xml .= "  <wp:term>\n";
            $xml .= "    <wp:term_id>0</wp:term_id>\n";
            $xml .= "    <wp:term_taxonomy>product_cat</wp:term_taxonomy>\n";
            $xml .= '    <wp:term_slug>'.self::escape($slug)."</wp:term_slug>\n";
            $xml .= '    <wp:term_parent>'.self::escape($parent)."</wp:term_parent>\n";
            $xml .= '    <wp:term_name>'.self::cdata($name)."</wp:term_name>\n";
            $xml .= '    <wp:term_description>'.self::cdata($description)."</wp:term_description>\n";
            $xml .= "    <wp:termmeta>\n      <wp:meta_key><![CDATA[display_type]]></wp:meta_key>\n      <wp:meta_value><![CDATA[]]></wp:meta_value>\n    </wp:termmeta>\n";
            $xml .= "  </wp:term>\n";
        }

        foreach ($pages as $page) {
            $title = trim((string) ($page['title'] ?? '页面'));
            $slug = $this->slug((string) ($page['slug'] ?? $title));
            $body = (string) ($page['content'] ?? '');

            $xml .= $this->item(
                postId: $postId++,
                title: $title,
                slug: $slug,
                type: 'page',
                content: $body,
                excerpt: (string) ($page['excerpt'] ?? ''),
                date: $date,
                link: $siteUrl.$slug.'/',
                categories: [],
                meta: [],
            );
        }

        foreach ($products as $product) {
            $title = trim((string) ($product['name'] ?? '示例商品'));
            $slug = $this->slug((string) ($product['slug'] ?? $title));
            $regular = (string) ($product['regular_price'] ?? $product['price'] ?? '0');
            $sale = (string) ($product['sale_price'] ?? '');
            $price = $sale !== '' ? $sale : $regular;
            $sku = (string) ($product['sku'] ?? 'SA-'.strtoupper(substr(sha1($title), 0, 8)));
            $stock = (string) ($product['stock_status'] ?? 'instock');
            $categorySlug = $this->slug((string) ($product['category'] ?? ''));
            $categoryName = (string) ($product['category_name'] ?? $categorySlug);
            $categories = $categorySlug === '' ? [] : [['slug' => $categorySlug, 'name' => $categoryName]];

            $meta = [
                '_sku' => $sku,
                '_regular_price' => $regular,
                '_price' => $price,
                '_stock_status' => $stock,
                '_visibility' => 'visible',
                '_virtual' => 'no',
                '_downloadable' => 'no',
            ];

            if (isset($product['sample_image'])) {
                $meta['_sa_sample_image'] = (string) $product['sample_image'];
            }

            if ($sale !== '') {
                $meta['_sale_price'] = $sale;
            }

            $xml .= $this->item(
                postId: $postId++,
                title: $title,
                slug: $slug,
                type: 'product',
                content: (string) ($product['description'] ?? ($product['short_description'] ?? '')),
                excerpt: (string) ($product['short_description'] ?? ''),
                date: $date,
                link: $siteUrl.'product/'.$slug.'/',
                categories: $categories,
                meta: isset($product['catalog_key']) ? ['_sa_catalog_key' => $product['catalog_key']] : $meta,
                draft: isset($product['catalog_key']),
            );
        }

        $xml .= "</channel>\n</rss>\n";

        return $xml;
    }

    /**
     * @param  array<int, array{slug: string, name: string}>  $categories
     * @param  array<string, string>  $meta
     */
    private function item(
        int $postId,
        string $title,
        string $slug,
        string $type,
        string $content,
        string $excerpt,
        string $date,
        string $link,
        array $categories,
        array $meta,
        bool $draft = false,
    ): string {
        $xml = "  <item>\n";
        $xml .= '    <title>'.self::cdata($title)."</title>\n";
        $xml .= '    <link>'.self::escape($link)."</link>\n";
        $xml .= '    <pubDate>'.now()->utc()->format(DATE_RSS)."</pubDate>\n";
        $xml .= "    <dc:creator><![CDATA[admin]]></dc:creator>\n";
        $xml .= '    <guid isPermaLink="false">'.self::escape($link)."</guid>\n";
        $xml .= "    <description><![CDATA[]]></description>\n";
        $xml .= '    <content:encoded>'.self::cdata($content)."</content:encoded>\n";
        $xml .= '    <excerpt:encoded>'.self::cdata($excerpt)."</excerpt:encoded>\n";
        $xml .= '    <wp:post_id>'.$postId."</wp:post_id>\n";
        $xml .= '    <wp:post_date>'.self::cdata($date)."</wp:post_date>\n";
        $xml .= '    <wp:post_date_gmt>'.self::cdata($date)."</wp:post_date_gmt>\n";
        $xml .= "    <wp:comment_status><![CDATA[closed]]></wp:comment_status>\n";
        $xml .= "    <wp:ping_status><![CDATA[closed]]></wp:ping_status>\n";
        $xml .= '    <wp:post_name>'.self::cdata($slug)."</wp:post_name>\n";
        $xml .= '    <wp:status>'.self::cdata($draft ? 'draft' : 'publish')."</wp:status>\n";
        $xml .= "    <wp:post_parent>0</wp:post_parent>\n";
        $xml .= "    <wp:menu_order>0</wp:menu_order>\n";
        $xml .= '    <wp:post_type>'.self::cdata($type)."</wp:post_type>\n";
        $xml .= "    <wp:post_password><![CDATA[]]></wp:post_password>\n";
        $xml .= "    <wp:is_sticky>0</wp:is_sticky>\n";

        foreach ($categories as $category) {
            $xml .= '    <category domain="product_cat" nicename="'.self::escape((string) $category['slug']).'">'.self::cdata((string) $category['name'])."</category>\n";
        }

        foreach ($meta as $key => $value) {
            $xml .= "    <wp:postmeta>\n";
            $xml .= '      <wp:meta_key>'.self::cdata((string) $key)."</wp:meta_key>\n";
            $xml .= '      <wp:meta_value>'.self::cdata((string) $value)."</wp:meta_value>\n";
            $xml .= "    </wp:postmeta>\n";
        }

        $xml .= "  </item>\n";

        return $xml;
    }

    private function slug(string $value): string
    {
        $value = mb_strtolower(trim($value));

        if ($value === '') {
            return '';
        }

        $value = preg_replace('/[^\p{L}\p{N}]+/u', '-', $value) ?? $value;

        return trim($value, '-');
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function cdata(string $value): string
    {
        $value = str_replace(']]>', ']]]]><![CDATA[>', $value);

        return '<![CDATA['.$value.']]>';
    }
}

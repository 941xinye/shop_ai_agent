<?php

defined('ABSPATH') || exit;

function sa_clone_catalog_key(array $post): string
{
    foreach ($post['postmeta'] ?? [] as $meta) {
        if (($meta['key'] ?? '') === '_sa_catalog_key') {
            return (string) $meta['value'];
        }
    }

    return '';
}

// The default importer matches titles and dates and may append metadata to an unrelated product.
add_filter('wp_import_posts', static function (array $posts): array {
    $catalog = require __DIR__.'/catalog.php';
    foreach ($posts as $index => $post) {
        if ($post['post_type'] !== 'product' || ! ($key = sa_clone_catalog_key($post))) {
            continue;
        }
        if (! isset($catalog[$key]) || ! current_user_can('manage_woocommerce') || ! current_user_can('upload_files')) {
            echo '<p>商品未导入，请检查主题版本、WooCommerce 和导入权限。</p>';
            unset($posts[$index]);

            continue;
        }
        $existing = get_posts(['post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids',
            'numberposts' => 1, 'meta_key' => '_sa_catalog_key', 'meta_value' => $key]);
        foreach ([$catalog[$key], ...$catalog[$key]['variants']] as $row) {
            if ($existing || ($row['sku'] !== '' && wc_get_product_id_by_sku($row['sku']))) {
                echo '<p>'.esc_html('商品已存在或 SKU 冲突，已跳过：'.$post['post_title']).'</p>';
                unset($posts[$index]);
                break;
            }
        }
    }

    return $posts;
});

add_filter('wp_import_existing_post', static function ($existing, $post) {
    return $post['post_type'] === 'product' && sa_clone_catalog_key($post) !== '' ? 0 : $existing;
}, 10, 2);

// Only hydrate fresh drafts created by the WordPress Importer in this request.
add_action('wp_import_insert_post', static function ($id, $original, $post) {
    if (! is_int($id) || ($post['post_type'] ?? '') !== 'product' || ($post['post_status'] ?? '') !== 'draft') {
        return;
    }

    add_action('import_end', static function () use ($id) {
        if (! current_user_can('manage_woocommerce') || ! current_user_can('upload_files') || get_post_status($id) !== 'draft') {
            return;
        }
        $key = get_post_meta($id, '_sa_catalog_key', true);
        if (! $key || get_post_meta($id, '_sa_catalog_imported', true)) {
            return;
        }
        static $catalog;
        $catalog ??= require __DIR__.'/catalog.php';
        if (! isset($catalog[$key])) {
            return;
        }
        try {
            sa_clone_import_product($id, $catalog[$key]);
            update_post_meta($id, '_sa_catalog_imported', 'yes');
        } catch (Throwable $error) {
            update_post_meta($id, '_sa_catalog_error', $error->getMessage());
            echo '<p>'.esc_html('商品草稿 #'.$id.' 导入未完成：'.$error->getMessage()).'</p>';
        }
    });
}, 10, 3);

function sa_clone_product_image(string $name, int $parent): int
{
    static $ids = [];
    if (isset($ids[$name])) {
        return $ids[$name];
    }
    $path = dirname(__DIR__).'/assets/images/'.basename($name);
    $type = wp_check_filetype_and_ext($path, $name);
    if (empty($type['ext']) || ! in_array($type['type'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
        throw new RuntimeException('无效的商品图片');
    }
    $tmp = wp_tempnam($name);
    try {
        if (! $tmp || ! copy($path, $tmp)) {
            throw new RuntimeException('无法暂存商品图片');
        }
        $id = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp], $parent);
        if (is_wp_error($id)) {
            throw new RuntimeException($id->get_error_message());
        }

        return $ids[$name] = $id;
    } finally {
        if ($tmp && is_file($tmp)) {
            wp_delete_file($tmp);
        }
    }
}

function sa_clone_product_fields(WC_Product $item, array $data, int $parent): void
{
    $item->set_sku($data['sku']);
    $item->update_meta_data('_sa_source_currency', $data['currency']);
    $item->update_meta_data('_sa_source_stock_status', $data['stock_status']);
    if (! $data['variants']) {
        $item->set_regular_price($data['regular_price']);
        $item->set_sale_price($data['sale_price']);
        $item->set_price($data['sale_price'] !== '' ? $data['sale_price'] : $data['regular_price']);
        if ($data['stock'] !== null && ! ($data['stock'] > 0 && $data['stock_status'] === 'outofstock')) {
            $item->set_manage_stock(true);
            $item->set_stock_quantity($data['stock']);
        }
        $item->set_stock_status($data['stock_status'] === 'instock' ? 'instock' : 'outofstock');
    }
    $ids = array_map(static fn ($name) => sa_clone_product_image($name, $parent), $data['images']);
    if ($ids) {
        $item->set_image_id(array_shift($ids));
        $item->set_gallery_image_ids($ids);
    }
}

function sa_clone_import_product(int $id, array $data): void
{
    foreach ([$data, ...$data['variants']] as $entry) {
        if ($entry['sku'] !== '' && wc_get_product_id_by_sku($entry['sku'])) {
            throw new RuntimeException('已有同名 SKU，未覆盖原商品：'.$entry['sku']);
        }
    }
    $parent = $data['variants'] ? new WC_Product_Variable($id) : new WC_Product_Simple($id);
    $parent->set_status('draft');
    $attributes = [];
    foreach ($data['attributes'] as $key => $values) {
        $attribute = new WC_Product_Attribute;
        $attribute->set_name($key);
        $attribute->set_options($values);
        $attribute->set_position(count($attributes));
        $attribute->set_visible(true);
        $attribute->set_variation(true);
        $attributes[] = $attribute;
    }
    $parent->set_attributes($attributes);
    sa_clone_product_fields($parent, $data, $id);
    $parent->save();
    foreach ($data['variants'] as $row) {
        $child = new WC_Product_Variation;
        $child->set_parent_id($id);
        $child->set_attributes($row['options']);
        sa_clone_product_fields($child, $row + ['variants' => []], $id);
        $child->save();
    }
    if ($data['variants']) {
        WC_Product_Variable::sync($id);
    }
    wc_delete_product_transients($id);
}

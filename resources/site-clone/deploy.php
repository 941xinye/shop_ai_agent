<?php

// Runs as the site account, from the registered WordPress root. Never served over HTTP.
if (PHP_SAPI !== 'cli' || ! is_file('wp-load.php')) {
    exit(1);
}
[$script, $phase, $url, $release] = $argv;
if (! preg_match('/^sa-[a-f0-9]{32}$/D', $release)) {
    exit(1);
}
$work = __DIR__;
$host = parse_url($url, PHP_URL_HOST);
$_SERVER = array_merge($_SERVER, [
    'HTTP_HOST' => $host.(parse_url($url, PHP_URL_PORT) ? ':'.parse_url($url, PHP_URL_PORT) : ''),
    'SERVER_NAME' => $host, 'SERVER_PORT' => parse_url($url, PHP_URL_PORT) ?: (str_starts_with($url, 'https:') ? 443 : 80),
    'HTTPS' => str_starts_with($url, 'https:') ? 'on' : 'off',
    'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REMOTE_ADDR' => '127.0.0.1', 'PHP_SELF' => '/index.php',
]);
define('WP_USE_THEMES', true);
define('WP_LOAD_IMPORTERS', true);
ob_start();
require getcwd().'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';

function sa_require(bool $ok, string $message): void
{
    if (! $ok) {
        fwrite(STDERR, "SA_ERROR=$message\n");
        exit(1);
    }
}

sa_require(! is_multisite() && untrailingslashit(home_url()) === untrailingslashit($url), 'site_mismatch');
$themes = get_theme_root();
$target = $themes.'/'.$release;
if ($phase === 'snapshot') {
    sa_require(get_stylesheet() === $release, 'theme_changed');
    ob_clean();
    require ABSPATH.'wp-blog-header.php';
    $html = ob_get_clean();
    sa_require(str_contains($html, 'sa-site-header') && str_contains($html, 'sa-hero') && strlen($html) < 4000000, 'homepage');
    $assets = [];
    $dom = new DOMDocument;
    $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $remaining = 12000000;
    foreach ((new DOMXPath($dom))->query('//link[@rel="stylesheet"]/@href | //img/@src') as $attr) {
        $path = parse_url($attr->nodeValue, PHP_URL_PATH);
        if (! is_string($path) || ! preg_match('~^/(?:wp-content/(?:themes|plugins|uploads)|wp-includes)/[a-zA-Z0-9_./-]+\.(css|png|jpe?g|gif|webp|svg)$~iD', $path, $match) || str_contains($path, '..')) {
            continue;
        }
        $file = realpath(ABSPATH.ltrim($path, '/'));
        if (! $file || ! str_starts_with($file, realpath(ABSPATH).DIRECTORY_SEPARATOR) || ! is_file($file) || filesize($file) > $remaining) {
            continue;
        }
        $remaining -= filesize($file);
        $assets[$path] = base64_encode(file_get_contents($file));
    }
    echo 'SA_PAGE='.base64_encode(json_encode(compact('html', 'assets'), JSON_INVALID_UTF8_SUBSTITUTE))."\n";
    exit;
}

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
sa_require(! empty($admins), 'administrator');
wp_set_current_user((int) $admins[0]);
if ($phase === 'rollback') {
    $old = json_decode(file_get_contents($work.'/previous.json'), true);
    if (get_stylesheet() === $release && ! empty($old['theme'])) {
        switch_theme($old['theme']);
        update_option('show_on_front', $old['front']);
        sa_require(get_stylesheet() === $old['theme'], 'rollback');
        echo "SA_RESTORED\n";
    }
    exit;
}
sa_require(class_exists('WooCommerce') && current_user_can('switch_themes'), 'woocommerce');
if ($phase === 'install') {
    sa_require(! file_exists($target) && ! is_link($target), 'release_exists');
    $plugin = WP_PLUGIN_DIR.'/wordpress-importer/wordpress-importer.php';
    if (! is_file($plugin)) {
        require_once ABSPATH.'wp-admin/includes/plugin-install.php';
        require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
        $info = plugins_api('plugin_information', (object) ['slug' => 'wordpress-importer']);
        sa_require(! is_wp_error($info) && str_starts_with($info->download_link, 'https://downloads.wordpress.org/'), 'importer_download');
        $installer = new Plugin_Upgrader(new Automatic_Upgrader_Skin);
        sa_require($installer->install($info->download_link) === true, 'importer_install');
    }
    sa_require(is_file($plugin), 'importer');
    $zip = new ZipArchive;
    sa_require($zip->open($work.'/theme.zip') === true, 'theme_zip');
    $stage = $themes.'/.'.$release;
    sa_require(mkdir($stage, 0755), 'theme_dir');
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        sa_require((bool) preg_match('~^shop-agent-clone/[a-zA-Z0-9_./-]+$~D', $name) && ! str_contains($name, '..'), 'theme_path');
    }
    sa_require($zip->extractTo($stage) && is_file($stage.'/shop-agent-clone/style.css'), 'extract');
    $zip->close();
    sa_require(rename($stage.'/shop-agent-clone', $target), 'theme_move');
    rmdir($stage);
    wp_clean_themes_cache();
    sa_require(wp_get_theme($release)->exists() && ! wp_get_theme($release)->errors(), 'invalid_theme');
    $previous = ['theme' => get_stylesheet(), 'front' => get_option('show_on_front')];
    sa_require((bool) file_put_contents($work.'/previous.json', json_encode($previous)), 'backup');
    switch_theme($release);
    sa_require(get_stylesheet() === $release, 'switch');
    echo "SA_INSTALLED\n";
    exit;
}
sa_require(get_stylesheet() === $release && realpath($target) === realpath(get_stylesheet_directory()), 'theme_changed');
if ($phase === 'correct') {
    $css = file_get_contents($work.'/correction.css');
    sa_require(strlen($css) < 32000 && ! preg_match('~[<>\\\\]|url\s*\(|@import~i', $css), 'invalid_css');
    $path = $target.'/assets/css/responsive.css';
    sa_require(! is_link($path) && realpath($path) === realpath($target).DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'css'.DIRECTORY_SEPARATOR.'responsive.css', 'css_path');
    $new = file_get_contents($path)."\n".$css;
    sa_require(file_put_contents($path.'.tmp', $new) === strlen($new) && rename($path.'.tmp', $path), 'css_write');
    echo "SA_CORRECTED\n";
    exit;
}
sa_require($phase === 'import', 'phase');
require_once WP_PLUGIN_DIR.'/wordpress-importer/wordpress-importer.php';
sa_require(class_exists('WP_Import'), 'importer');
WC_Install::create_pages();
foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
    sa_require(wc_get_page_id($page) > 0 && get_post_status(wc_get_page_id($page)) === 'publish', 'woo_pages');
}
$inserted = [];
add_action('wp_import_insert_post', static function ($id) use (&$inserted) {
    sa_require(is_int($id) && $id > 0, 'post_insert');
    $inserted[] = $id;
});
add_filter('wp_import_posts', static function ($posts) {
    foreach ($posts as $i => &$post) {
        if ($post['post_type'] === 'page' && get_page_by_path($post['post_name'])) {
            unset($posts[$i]);
        } elseif ($post['post_type'] === 'product') {
            foreach ($post['postmeta'] ?? [] as $meta) {
                if ($meta['key'] === '_sku' && wc_get_product_id_by_sku($meta['value'])) {
                    unset($posts[$i]);

                    continue 2;
                }
            }
            // Never publish demo inventory on a real storefront.
            $post['status'] = 'draft';
            $post['post_status'] = 'draft';
        }
    }

    return $posts;
}, 5);
add_filter('wp_import_existing_post', static function ($existing, $post) {
    return in_array($post['post_type'], ['page', 'product'], true) ? 0 : $existing;
}, 20, 2);
$importer = new WP_Import;
$importer->fetch_attachments = false;
$importer->import($work.'/content.xml');
foreach ($inserted as $id) {
    if (get_post_type($id) === 'product') {
        sa_require(get_post_status($id) === 'draft', 'product_status');
        if (get_post_meta($id, '_sa_catalog_key', true)) {
            sa_require(get_post_meta($id, '_sa_catalog_imported', true) === 'yes', 'catalog');
        }
    }
}
update_option('show_on_front', 'posts');
echo "\nSA_IMPORTED=".count($inserted)."\n";

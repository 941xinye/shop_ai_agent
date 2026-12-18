<?php

namespace App\Agent\SiteClone;

use Symfony\Component\Process\Process;

final class StorefrontLayout
{
    public function measure(array $crawl, string $dir): array
    {
        if (config('site_clone.browser.mode') === 'off') {
            return [];
        }

        $pages = [];
        $css = [];
        foreach ($crawl['pages'] ?? [] as $page) {
            $type = $page['type'];
            if (! in_array($type, ['home', 'shop', 'category'], true) || isset($pages[$type])) {
                continue;
            }
            $file = $dir.'/'.$page['file'];
            if (is_file($file)) {
                $pages[$type] = ['type' => $type, 'url' => $page['url'], 'html' => file_get_contents($file)];
            }
        }
        if (isset($pages['shop'])) {
            unset($pages['category']);
        }
        if (! $pages) {
            return [];
        }
        foreach ($crawl['css'] ?? [] as $style) {
            if (is_file($dir.'/'.$style['file'])) {
                $css[$style['url']] = file_get_contents($dir.'/'.$style['file']);
            }
        }
        $process = new Process(['node', base_path('scripts/site-clone-layout.mjs')], base_path());
        $process->setTimeout(35);
        $process->setInput(json_encode([
            'pages' => array_values($pages), 'css' => $css, 'path' => config('site_clone.browser.path'),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $process->mustRun();

        return json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
    }

    public function content(array $layout, array $destinations): array
    {
        $desktop = $layout[1440] ?? [];
        $content = array_intersect_key($desktop['hero'] ?? [], array_flip(['title', 'description', 'action']));
        foreach (['header', 'footer'] as $region) {
            foreach ($desktop[$region]['links'] ?? [] as $link) {
                $url = rtrim($link['href'], '/');
                if (isset($destinations[$url])) {
                    $content[$region][$url] = ['label' => $link['label']] + $destinations[$url];
                }
            }
            $content[$region] = array_values($content[$region] ?? []);
        }

        return $content;
    }

    public function css(array $layout, array $images): string
    {
        if (! $layout) {
            return '';
        }
        $css = "\n.sa-header-inner,.sa-primary-nav ul,.sa-header-actions { flex-wrap:wrap }\n".
            ".sa-primary-nav,.sa-site-branding,.sa-footer-nav { min-width:0; overflow-wrap:anywhere }\n".
            ".sa-footer-nav ul { list-style:none; padding:0; margin:0 }\n".
            ".sa-hero-copy { overflow-wrap:anywhere }\n";
        foreach ([1440 => 'all', 768 => '(max-width: 1024px)', 375 => '(max-width: 600px)'] as $width => $media) {
            $view = $layout[$width] ?? [];
            $css .= "@media $media {\n";
            foreach (['header', 'footer'] as $name) {
                if (! isset($view[$name])) {
                    continue;
                }
                $bar = $view[$name];
                $selector = '.sa-site-'.$name;
                $css .= "$selector {".$this->colors($bar)."}\n";
                $link = $this->color($bar['linkColor'] ?? null);
                if ($link) {
                    $css .= "$selector a {color:$link}\n";
                }
                $gap = $this->px($bar['gap'] ?? null, 0, 64, 16);
                if ($name === 'header') {
                    $height = $this->px($bar['height'], 44, 180, 72);
                    $justify = in_array($bar['justify'], ['center', 'flex-end', 'space-between', 'space-around', 'space-evenly'], true) ? $bar['justify'] : 'flex-start';
                    $css .= ".sa-header-inner {min-height:$height} .sa-primary-nav {flex:1 1 auto} .sa-primary-nav ul {gap:$gap;justify-content:$justify}\n";
                } else {
                    $cols = max(1, min($width === 375 ? 2 : 6, (int) $bar['columns']));
                    $css .= ".sa-footer-inner {color:inherit} .sa-footer-nav ul,.sa-footer-widgets {display:grid;grid-template-columns:repeat($cols,minmax(0,1fr));gap:$gap}\n";
                }
            }
            if (isset($view['hero'])) {
                $hero = $view['hero'];
                $height = $this->px($hero['height'], 160, 860, 320);
                $size = $this->px($hero['size'], 22, $width === 375 ? 48 : 100, 40);
                $align = $this->align($hero);
                $justify = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end'][$align];
                $padding = $this->px($hero['height'] / 9, 16, 76, 32);
                $css .= '.sa-hero {'.$this->colors($hero);
                $image = $images[$hero['image']] ?? null;
                if ($image && preg_match('/^[\w.-]+\.(?:png|jpe?g|gif|webp)$/iD', $image)) {
                    $css .= "background-image:url('../images/$image');background-size:cover;background-position:center;";
                }
                $css .= "text-align:$align} .sa-hero-inner {min-height:$height;padding-block:$padding;display:flex;align-items:center;justify-content:$justify} .sa-hero h1 {font-size:$size;color:inherit} .sa-hero-actions {justify-content:$justify}\n";
            }
            $home = $view['grid'] ?? $view['shop'] ?? [];
            $css .= $this->grid('.sa-home-sections #featured .woocommerce ul.products', $home, $width);
            $css .= $this->grid('.woocommerce .sa-shop-layout ul.products', $view['shop'] ?? $home, $width);
            $css .= "}\n";
        }

        return $css;
    }

    private function grid(string $selector, array $grid, int $width): string
    {
        if (empty($grid['columns'])) {
            return '';
        }
        $cols = max(1, min((int) $grid['columns'], $width === 375 ? 3 : ($width === 768 ? 4 : 6)));
        $gap = $this->px($grid['gap'], 0, 64, 16);
        $rows = $this->px($grid['rowGap'], 0, 96, 16);
        $css = "$selector {grid-template-columns:repeat($cols,minmax(0,1fr));gap:$rows $gap}\n".
            "$selector::before,$selector::after {display:none}\n";
        if ($card = $grid['card'] ?? null) {
            $radius = $this->px($card['radius'], 0, 64, 0);
            $padding = $this->px($card['padding'], 0, $width === 375 ? 14 : 48, 0);
            $css .= "$selector li.product {width:auto;min-width:0;margin:0;overflow-wrap:anywhere;text-align:".$this->align($card).";padding:$padding;border-radius:$radius;".$this->colors($card)."}\n";
        }
        if (! empty($grid['ratio'])) {
            $ratio = round(max(0.4, min(2.5, $grid['ratio'])), 3);
            $css .= "$selector li.product img {aspect-ratio:$ratio}\n";
        }

        return $css;
    }

    private function align(array $box): string
    {
        return in_array($box['align'], ['right', 'center'], true) ? $box['align'] : 'left';
    }

    private function px(?float $value, int $min, int $max, int $fallback): string
    {
        return max($min, min($max, round($value ?? $fallback))).'px';
    }

    private function color(?string $color): ?string
    {
        return preg_match('/^rgba?\([\d,. ]+\)$/D', (string) $color) ? $color : null;
    }

    private function colors(array $box): string
    {
        $bg = $this->color($box['background']);
        $fg = $this->color($box['color']);

        return ($bg && $bg !== 'rgba(0, 0, 0, 0)' ? "background:$bg;" : '').($fg ? "color:$fg;" : '');
    }
}

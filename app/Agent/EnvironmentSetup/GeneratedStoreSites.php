<?php

namespace App\Agent\EnvironmentSetup;

use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Throwable;

/**
 * 维护“一键建站”在测试环境中自动生成的站点配置。
 *
 * 生成文件由 config/services.php 合并进 services.store.sites；
 * 正式环境站点不在此文件，需人工写入 config/services.php 的静态列表。
 */
class GeneratedStoreSites
{
    public function path(): string
    {
        $path = config('environment_setup.test.store_sites_path');

        return is_string($path) && $path !== ''
            ? $path
            : storage_path('app/environment-setup/store-sites.php');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $path = $this->path();

        if (! is_file($path)) {
            return [];
        }

        $sites = require $path;

        return is_array($sites)
            ? array_values(array_filter($sites, static fn ($site): bool => is_array($site)))
            : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        foreach ($this->all() as $site) {
            if ((string) ($site['name'] ?? '') === $name) {
                return $site;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUrl(string $url): ?array
    {
        $target = $this->normalizeUrl($url);

        if ($target === '') {
            return null;
        }

        foreach ($this->all() as $site) {
            if ($this->normalizeUrl((string) ($site['url'] ?? '')) === $target) {
                return $site;
            }
        }

        return null;
    }

    /**
     * 按站点名称写入或更新生成文件，并同步当前进程的运行时配置。
     *
     * @param  array<string, mixed>  $site
     */
    public function put(array $site): void
    {
        $sites = $this->all();
        $updated = false;

        foreach ($sites as $index => $existing) {
            if ((string) ($existing['name'] ?? '') === (string) ($site['name'] ?? '')) {
                $sites[$index] = $site;
                $updated = true;
            }
        }

        if (! $updated) {
            $sites[] = $site;
        }

        $this->write($sites);
        $this->refreshRuntimeConfig($site);
    }

    /**
     * 按站点名称移除生成配置，并同步当前进程的运行时配置。
     */
    public function forget(string $name): void
    {
        $sites = array_values(array_filter(
            $this->all(),
            static fn (array $site): bool => (string) ($site['name'] ?? '') !== $name,
        ));

        $this->write($sites);

        $remaining = array_values(array_filter(
            (array) config('services.store.sites', []),
            static fn ($site): bool => ! is_array($site) || (string) ($site['name'] ?? '') !== $name,
        ));
        config(['services.store.sites' => $remaining]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $sites
     */
    private function write(array $sites): void
    {
        $path = $this->path();
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('无法创建站点配置文件目录');
        }

        $content = "<?php\n\n// 由“一键建站”在测试环境中自动生成并维护，请勿手工编辑；正式环境站点请手动写入 config/services.php。\nreturn "
            .var_export(array_values($sites), true).";\n";
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (file_put_contents($temporary, $content, LOCK_EX) === false || ! rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('无法写入站点配置文件');
        }

        try {
            // 已有配置缓存时，新进程仍会读取旧站点列表。
            Artisan::call('config:clear');
        } catch (Throwable) {
            // 清除缓存失败不影响已经写入的站点配置。
        }
    }

    /**
     * @param  array<string, mixed>  $site
     */
    private function refreshRuntimeConfig(array $site): void
    {
        $sites = (array) config('services.store.sites', []);
        $updated = false;

        foreach ($sites as $index => $existing) {
            if (is_array($existing) && (string) ($existing['name'] ?? '') === (string) ($site['name'] ?? '')) {
                $sites[$index] = $site;
                $updated = true;
            }
        }

        if (! $updated) {
            $sites[] = $site;
        }

        config(['services.store.sites' => array_values($sites)]);
    }

    private function normalizeUrl(string $url): string
    {
        return rtrim(mb_strtolower(trim($url)), '/');
    }
}

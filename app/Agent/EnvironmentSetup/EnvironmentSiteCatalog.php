<?php

namespace App\Agent\EnvironmentSetup;

/**
 * 按环境列出本应用登记的站点配置。
 *
 * 测试环境以一键建站生成的站点文件为准；正式环境以 services.store.sites
 * 为准，并排除测试环境生成条目、mock 站点与指向测试主机的手工站点。
 */
class EnvironmentSiteCatalog
{
    public function __construct(private readonly GeneratedStoreSites $generated) {}

    /**
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    public function list(string $environment): array
    {
        $sites = $environment === 'test' ? $this->testSites() : $this->productionSites();

        return array_values(array_filter($sites, static fn (array $site): bool => $site['url'] !== ''));
    }

    /**
     * 按访问地址查找当前环境内的站点；地址忽略大小写与结尾斜杠。
     *
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    public function findByUrl(string $environment, string $url): array
    {
        $target = $this->normalizeUrl($url);

        if ($target === '') {
            return [];
        }

        return array_values(array_filter(
            $this->list($environment),
            fn (array $site): bool => $this->normalizeUrl($site['url']) === $target,
        ));
    }

    /**
     * 按站点标识查找当前环境内的站点；标识忽略大小写。
     *
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    public function findByName(string $environment, string $name): array
    {
        $target = mb_strtolower(trim($name));

        if ($target === '') {
            return [];
        }

        return array_values(array_filter(
            $this->list($environment),
            static fn (array $site): bool => mb_strtolower($site['name']) === $target,
        ));
    }

    /**
     * 删除一键建站生成的站点配置；正式环境静态配置不支持自动移除。
     */
    public function removeGenerated(string $name): bool
    {
        if ($this->generated->findByName($name) === null) {
            return false;
        }

        $this->generated->forget($name);

        return true;
    }

    /**
     * 静态配置中指向测试主机的站点，用于提示删除后仍残留的人工配置。
     *
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    public function staticTestSites(): array
    {
        $testHost = (string) config('environment_setup.test.host', '');

        if ($testHost === '') {
            return [];
        }

        $generatedNames = array_map(
            static fn (array $site): string => (string) ($site['name'] ?? ''),
            $this->generated->all(),
        );

        $sites = [];

        foreach ((array) config('services.store.sites', []) as $site) {
            if (! is_array($site) || (string) ($site['driver'] ?? '') === 'mock') {
                continue;
            }

            if (in_array((string) ($site['name'] ?? ''), $generatedNames, true)) {
                continue;
            }

            if ((string) ($site['ipaddr'] ?? '') !== $testHost) {
                continue;
            }

            $sites[] = $this->normalizeSite($site, 'config');
        }

        return $sites;
    }

    /**
     * 测试环境 = 一键建站生成的站点 + 静态配置中指向测试主机的站点。
     *
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    private function testSites(): array
    {
        $generated = array_map(fn (array $site): array => $this->normalizeSite($site, 'generated'), $this->generated->all());

        return array_merge($generated, $this->staticTestSites());
    }

    /**
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    private function productionSites(): array
    {
        $generatedNames = array_map(
            static fn (array $site): string => (string) ($site['name'] ?? ''),
            $this->generated->all(),
        );
        $testHost = (string) config('environment_setup.test.host', '');

        $sites = [];

        foreach ((array) config('services.store.sites', []) as $site) {
            if (! is_array($site)) {
                continue;
            }

            // 先归一化 driver 再判断 mock，避免缺省 driver 的条目被误当成正式站点
            $normalized = $this->normalizeSite($site, 'config');

            if ($normalized['driver'] === 'mock') {
                continue;
            }

            if (in_array($normalized['name'], $generatedNames, true)) {
                continue;
            }

            // 静态配置中指向测试主机的手工站点不属于正式环境。
            if ($testHost !== '' && (string) ($site['ipaddr'] ?? '') === $testHost) {
                continue;
            }

            $sites[] = $normalized;
        }

        return $sites;
    }

    /**
     * @param  array<string, mixed>  $site
     * @return array{name: string, label: string, url: string, driver: string, source: string}
     */
    private function normalizeSite(array $site, string $source): array
    {
        $name = (string) ($site['name'] ?? '');
        $url = (string) ($site['url'] ?? '');

        if ($url === '' && (string) ($site['domain'] ?? '') !== '') {
            $url = 'https://'.(string) $site['domain'].'/';
        }

        return [
            'name' => $name,
            'label' => (string) ($site['label'] ?? $name),
            'url' => $url,
            'driver' => (string) ($site['driver'] ?? 'mock'),
            'source' => $source,
        ];
    }

    private function normalizeUrl(string $url): string
    {
        return rtrim(mb_strtolower(trim($url)), '/');
    }
}

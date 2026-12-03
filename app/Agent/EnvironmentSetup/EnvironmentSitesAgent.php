<?php

namespace App\Agent\EnvironmentSetup;

use App\Agent\Integrations\FeishuClient;
use App\Jobs\DeleteEnvironmentSiteJob;
use Illuminate\Support\Facades\Cache;

/**
 * 目标环境站点管理：查询当前环境、列出环境站点、按访问地址或站点标识删除站点。
 *
 * 删除前必须通过站点商品接口确认无产品数据，并要求用户二次确认；
 * 确认后投递队列任务，在队列中复检并删除服务器站点与对应的生成配置。
 */
class EnvironmentSitesAgent
{
    public const CURRENT_PHRASE = '查询当前环境';

    public const LIST_PHRASE = '环境站点列表';

    public const DELETE_PREFIX = '删除站点 ';

    public const CONFIRM_PREFIX = '确认删除站点 ';

    private const PENDING_TTL_MINUTES = 5;

    public function __construct(
        private readonly FeishuClient $client,
        private readonly EnvironmentSiteCatalog $catalog,
        private readonly SiteProductInspector $inspector,
        private readonly SiteBuildAgent $siteBuild,
    ) {}

    public function handleText(string $sessionId, string $text, string $chatId, string $messageId, string $userId): bool
    {
        if ($text === self::CURRENT_PHRASE) {
            $this->replyCurrentEnvironment($sessionId, $messageId);

            return true;
        }

        if ($text === self::LIST_PHRASE) {
            $this->replySiteList($sessionId, $messageId);

            return true;
        }

        if (str_starts_with($text, self::CONFIRM_PREFIX)) {
            $this->confirmDelete($sessionId, trim(mb_substr($text, mb_strlen(self::CONFIRM_PREFIX))), $chatId, $messageId);

            return true;
        }

        if (str_starts_with($text, self::DELETE_PREFIX)) {
            $this->requestDelete($sessionId, trim(mb_substr($text, mb_strlen(self::DELETE_PREFIX))), $messageId);

            return true;
        }

        return false;
    }

    private function replyCurrentEnvironment(string $sessionId, string $messageId): void
    {
        $environment = $this->siteBuild->defaultEnvironment($sessionId);

        if ($environment === null) {
            $this->client->replyText($messageId, '当前尚未设置默认建站环境，请先输入「切换测试环境」或「切换正式环境」。');

            return;
        }

        $this->client->replyText($messageId, '当前默认建站环境：'.$this->environmentLabel($environment).'。');
    }

    private function replySiteList(string $sessionId, string $messageId): void
    {
        $environment = $this->siteBuild->defaultEnvironment($sessionId);

        if ($environment === null) {
            $this->client->replyText($messageId, '当前尚未设置默认建站环境，请先输入「切换测试环境」或「切换正式环境」。');

            return;
        }

        $label = $this->environmentLabel($environment);
        $sites = $this->catalog->list($environment);

        if ($sites === []) {
            $this->client->replyText($messageId, $label.'暂无站点配置。');

            return;
        }

        $lines = [sprintf('%s站点列表（共 %d 个）：', $label, count($sites))];

        foreach ($sites as $site) {
            $lines[] = sprintf('- %s（%s）：%s', $site['name'], $site['label'], $site['url']);
        }

        $this->client->replyText($messageId, implode("\n", $lines));
    }

    private function requestDelete(string $sessionId, string $rawUrl, string $messageId): void
    {
        $environment = $this->siteBuild->defaultEnvironment($sessionId);

        if ($environment === null) {
            $this->client->replyText($messageId, '请先切换默认建站环境：输入「切换测试环境」或「切换正式环境」，再删除该环境下的站点。');

            return;
        }

        if ($environment !== 'test') {
            $this->client->replyText($messageId, '正式环境站点需在服务器面板手动删除，当前不支持自动删除。');

            return;
        }

        if ($rawUrl === '') {
            $this->client->replyText($messageId, '用法：删除站点 <访问地址|站点标识>，例如「删除站点 http://woo-bt-new.test/」或「删除站点 newshop」。');

            return;
        }

        $matches = $this->resolveSites($environment, $rawUrl);

        if (count(array_unique(array_column($matches, 'url'))) > 1) {
            $this->client->replyText($messageId, '标识 '.$rawUrl.' 对应多个不同地址的站点，请改用访问地址删除。');

            return;
        }

        $generated = array_values(array_filter($matches, static fn (array $site): bool => $site['source'] === 'generated'));

        if ($generated === []) {
            $this->replyMissingSite($rawUrl, $messageId);

            return;
        }

        $site = $generated[0];
        $domain = $this->domainOf($site['url']);

        if ($domain === '') {
            $this->client->replyText($messageId, '站点地址无法解析出域名，已取消删除。');

            return;
        }

        // 同一地址的多条生成配置代表同一个服务器站点，删除时一并移除
        $sameUrlGenerated = array_values(array_filter(
            $this->catalog->findByUrl($environment, $site['url']),
            static fn (array $item): bool => $item['source'] === 'generated',
        ));

        $hasProducts = $this->inspector->hasProducts($site);

        if ($hasProducts === true) {
            $this->client->replyText($messageId, '站点 '.$rawUrl.' 仍有产品数据，不能删除。请先清空商品后再试。');

            return;
        }

        if ($hasProducts === null) {
            $this->client->replyText($messageId, '无法确认站点 '.$rawUrl.' 是否无产品数据（商品接口不可用），已取消删除。');

            return;
        }

        $names = array_values(array_unique(array_column($sameUrlGenerated, 'name')));

        Cache::put($this->pendingKey($sessionId, $environment, $site['url']), [
            'environment' => $environment,
            'names' => $names,
            'domain' => $domain,
            'url' => $site['url'],
        ], now()->addMinutes(self::PENDING_TTL_MINUTES));

        $message = sprintf(
            '已确认站点 %s 无产品数据。回复「%s%s」将在 %d 分钟内同时删除服务器站点与对应的 %d 个站点配置。',
            $rawUrl,
            self::CONFIRM_PREFIX,
            $rawUrl,
            self::PENDING_TTL_MINUTES,
            count($names),
        );

        // 同地址可能还有手工静态配置，无法自动改写 PHP 配置文件，必须显式提醒
        $staticSites = array_values(array_filter(
            $this->catalog->staticTestSites(),
            fn (array $item): bool => $this->sameUrl($item['url'], $site['url']),
        ));

        if ($staticSites !== []) {
            $namesText = implode('、', array_map(static fn (array $site): string => (string) $site['name'], $staticSites));
            $message .= ' 另有静态配置 '.$namesText.' 引用相同地址，删除后需人工移除该配置。';
        }

        $this->client->replyText($messageId, $message);
    }

    private function confirmDelete(string $sessionId, string $rawUrl, string $chatId, string $messageId): void
    {
        $environment = $this->siteBuild->defaultEnvironment($sessionId);

        if ($environment === null || $environment !== 'test') {
            $this->client->replyText($messageId, '删除确认已过期或当前环境不支持自动删除，请重新发起。');

            return;
        }

        $resolved = array_values(array_filter(
            $this->resolveSites($environment, $rawUrl),
            static fn (array $site): bool => $site['source'] === 'generated',
        ));

        if ($resolved === []) {
            $this->client->replyText($messageId, '删除确认已过期或不存在，请重新输入「删除站点 '.$rawUrl.'」。');

            return;
        }

        $pending = Cache::pull($this->pendingKey($sessionId, $environment, $resolved[0]['url']));

        if (! is_array($pending) || ($pending['environment'] ?? null) !== $environment) {
            $this->client->replyText($messageId, '删除确认已过期或不存在，请重新输入「删除站点 '.$rawUrl.'」。');

            return;
        }

        $matches = $this->catalog->findByUrl($environment, (string) $pending['url']);
        $currentNames = array_values(array_unique(array_column(
            array_filter($matches, static fn (array $site): bool => $site['source'] === 'generated'),
            'name',
        )));

        // 确认窗口内配置可能被重建，名称集合必须完全一致，避免误删或漏删
        $pendingNames = (array) $pending['names'];
        sort($pendingNames);
        sort($currentNames);

        if ($matches === [] || $pendingNames !== $currentNames) {
            $this->client->replyText($messageId, '站点配置已变化，已取消删除，请重新发起。');

            return;
        }

        DeleteEnvironmentSiteJob::dispatch(
            $chatId,
            (array) $pending['names'],
            (string) $pending['url'],
            (string) $pending['domain'],
            $rawUrl,
        );

        $this->client->replyText($messageId, '已开始删除站点 '.$rawUrl.'，完成后会发送结果。');
    }

    private function replyMissingSite(string $rawUrl, string $messageId): void
    {
        $target = mb_strtolower(trim($rawUrl));
        $staticMatches = array_values(array_filter(
            $this->catalog->staticTestSites(),
            fn (array $site): bool => $this->sameUrl($site['url'], $rawUrl) || mb_strtolower($site['name']) === $target,
        ));

        if ($staticMatches !== []) {
            $names = implode('、', array_map(static fn (array $site): string => (string) $site['name'], $staticMatches));
            $this->client->replyText($messageId, '地址或标识 '.$rawUrl.' 对应静态站点配置 '.$names.'，需人工编辑配置文件删除，当前不支持自动删除。');

            return;
        }

        $this->client->replyText($messageId, '当前测试环境未找到地址或标识为 '.$rawUrl.' 的站点。');
    }

    /**
     * 访问地址包含协议前缀时按地址匹配，否则按站点标识匹配。
     *
     * @return array<int, array{name: string, label: string, url: string, driver: string, source: string}>
     */
    private function resolveSites(string $environment, string $key): array
    {
        return str_contains($key, '://')
            ? $this->catalog->findByUrl($environment, $key)
            : $this->catalog->findByName($environment, $key);
    }

    private function environmentLabel(string $environment): string
    {
        return $environment === 'production' ? '正式环境' : '测试环境';
    }

    private function domainOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    private function sameUrl(string $left, string $right): bool
    {
        return rtrim(mb_strtolower(trim($left)), '/') === rtrim(mb_strtolower(trim($right)), '/');
    }

    private function pendingKey(string $sessionId, string $environment, string $url): string
    {
        return 'environment_site_delete:'.$sessionId.':'.$environment.':'.rtrim(mb_strtolower(trim($url)), '/');
    }
}

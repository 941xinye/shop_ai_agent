<?php

namespace App\Agent\SiteClone;

use App\Agent\EnvironmentSetup\EnvironmentSiteCatalog;
use App\Agent\EnvironmentSetup\ScriptExecutor;
use App\Models\SiteCloneRun;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

final class CloneDeployment
{
    public function __construct(private EnvironmentSiteCatalog $sites, private ScriptExecutor $scripts) {}

    public function target(SiteCloneRun $run): array
    {
        $matches = $this->sites->findByName($run->environment, $run->site_id);
        $url = rtrim($run->parameters['site_url'] ?? '', '/');
        if (count($matches) !== 1 || $matches[0]['driver'] !== 'woocommerce' || rtrim($matches[0]['url'], '/') !== $url
            || ! preg_match('~^https?://([a-z0-9][a-z0-9.-]+[a-z0-9])$~iD', $url, $m) || str_contains($url, '..')) {
            throw new SiteCloneException('目标站点信息不匹配，请重新发起仿站。');
        }
        $domain = $m[1];
        $ssh = match ($run->environment) {
            'test' => config('environment_setup.test'),
            'production' => config('site_clone.production_ssh', [])[$domain] ?? [],
            default => [],
        };
        foreach (['host', 'username', 'port', 'private_key_path', 'known_hosts_path'] as $field) {
            if (empty($ssh[$field])) {
                throw new SiteCloneException('该站点尚未配置宝塔 SSH 部署连接。');
            }
        }
        if ($run->environment === 'production' && ! in_array($run->user_id, (array) ($ssh['operators'] ?? []), true)) {
            throw new SiteCloneException('当前用户未获该正式站的部署权限。');
        }

        return compact('url', 'domain', 'ssh');
    }

    public function deploy(SiteCloneRun $run): array
    {
        $target = $this->target($run);
        $disk = Storage::disk('local');
        $zip = new ZipArchive;
        $prefix = 'site-clone-'.$run->uuid;
        $path = $disk->path('site-clone/'.$prefix.'.zip');
        if (! $run->artifact_expires_at?->isFuture() || $run->artifact_path !== 'site-clone/'.$prefix.'.zip'
            || ! is_file($path) || ! hash_equals($run->result['sha256'], hash_file('sha256', $path)) || $zip->open($path) !== true) {
            throw new SiteCloneException('素材包过期或校验失败，已停止部署。');
        }

        $files = [];
        foreach (['theme.zip' => 'theme/shop-agent-clone.zip', 'content.xml' => 'content.xml'] as $dest => $entry) {
            $data = $zip->getFromName($prefix.'/'.$entry);
            if (! $data) {
                throw new SiteCloneException('素材包缺少主题或内容文件。');
            }
            $files[$dest] = $data;
        }
        $zip->close();
        $output = $this->remote($target, $run, $files, false);
        unset($files);
        if (! preg_match('/^SA_IMPORTED=(\d+)/m', $output, $match)) {
            throw new SiteCloneException('导入结果未确认，请检查目标站。');
        }

        return ['url' => $target['url'], 'inserted' => (int) $match[1]];
    }

    public function snapshot(SiteCloneRun $run): array
    {
        $output = $this->remote($this->target($run), $run, [], false);
        if (! preg_match('/^SA_PAGE=([a-zA-Z0-9+\/=]+)/m', $output, $matches)) {
            throw new SiteCloneException('无法读取目标首页。');
        }

        return json_decode(base64_decode($matches[1], true), true, 16, JSON_THROW_ON_ERROR);
    }

    public function correct(SiteCloneRun $run, string $css): void
    {
        $output = $this->remote($this->target($run), $run, ['correction.css' => $css], true);
        if (! str_contains($output, 'SA_CORRECTED')) {
            throw new SiteCloneException('样式更新未确认。');
        }
    }

    private function remote(array $target, SiteCloneRun $run, array $files, bool $correct): string
    {
        $release = 'sa-'.str_replace('-', '', $run->uuid);
        if (! preg_match('/^sa-[a-f0-9]{32}$/D', $release)) {
            throw new SiteCloneException('任务编号无效。');
        }
        $script = <<<'SH'
set -euo pipefail
cd /www/wwwroot/{{domain}}
[[ "$(pwd -P)" == "/www/wwwroot/{{domain}}" && -f wp-load.php ]]
exec 9<wp-load.php
flock -n 9
work=$(mktemp -d)
trap 'rm -f "$work"/{deploy.php,theme.zip,content.xml,correction.css,previous.json}; rmdir "$work"' EXIT
run() { php -d memory_limit=512M "$work/deploy.php" "$1" '{{url}}' '{{release}}' </dev/null; }

SH;
        $script = strtr($script, ['{{domain}}' => $target['domain'], '{{url}}' => $target['url'], '{{release}}' => $release]);
        $script = str_replace("\r", '', $script)."\n";
        foreach (['deploy.php' => file_get_contents(resource_path('site-clone/deploy.php'))] + $files as $name => $contents) {
            $script .= 'base64 -d > "$work/'.$name.'" <<'."'PAYLOAD'\n".chunk_split(base64_encode($contents), 4096, "\n")."PAYLOAD\n";
            $script .= 'echo "'.hash('sha256', $contents).'  $work/'.$name.'" | sha256sum -c - >/dev/null'."\n";
        }
        if ($correct) {
            $script .= "run correct\n";
        } elseif (! $files) {
            $script .= "run snapshot\n";
        } else {
            $script .= <<<'SH'
if ! run install | grep -F SA_INSTALLED; then
    if [[ -s "$work/previous.json" ]]; then run rollback; fi
    exit 1
fi
if ! run import | grep '^SA_IMPORTED=' || ! run snapshot | grep '^SA_PAGE=' >/dev/null; then
    run rollback
    exit 1
fi
SH;
        }
        $result = $this->scripts->sshKeyFile($target['ssh'], $script."\n", 600, ['sudo', '-n', '-u', 'www', 'bash', '-s']);
        if (! $result['successful']) {
            preg_match('/SA_ERROR=([a-z_]+)/', $result['error'], $error);
            throw new SiteCloneException('目标站执行失败（'.($error[1] ?? 'SSH 或站点权限').'），请核对主题及已导入内容。');
        }

        return $result['output'];
    }
}

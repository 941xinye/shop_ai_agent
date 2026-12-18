<?php

namespace App\Agent\SiteClone;

use App\Models\SiteCloneRun;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use ZipArchive;

final class VisualReview
{
    public function review(SiteCloneRun $run, CloneDeployment $deployment): array
    {
        if (config('site_clone.browser.mode') === 'off') {
            throw new SiteCloneException('浏览器已禁用，未执行视觉验收。');
        }
        $root = Storage::disk('local')->path('site-clone/'.$run->uuid);
        $crawl = $run->parameters['crawl'];
        $home = collect($crawl['pages'])->firstWhere('type', 'home');
        if (! $home || ! is_file($root.'/work/'.$home['file'])) {
            throw new SiteCloneException('缺少源站首页快照。');
        }
        $source = ['url' => $home['url'], 'html' => file_get_contents($root.'/work/'.$home['file']), 'assets' => []];
        $remaining = 12 * 1024 * 1024;
        foreach ([...$crawl['css'], ...$crawl['images']] as $asset) {
            $file = $root.'/work/'.$asset['file'];
            if (is_file($file) && filesize($file) <= $remaining) {
                $remaining -= filesize($file);
                $source['assets'][$asset['url']] = base64_encode(file_get_contents($file));
            }
        }
        $dir = $root.'/review';
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $compare = static function (array $target, bool $verify) use ($run, $dir, $source): array {
            $target['local'] = true;
            $target['url'] = $run->parameters['site_url'];
            $process = new Process(['node', base_path('scripts/site-clone-review.mjs')], $dir);
            $process->setTimeout(120);
            $process->setInput(json_encode(['source' => $source, 'target' => $target, 'verify' => $verify, 'path' => config('site_clone.browser.path')], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            $process->mustRun();

            return json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        };
        $report = $compare($deployment->snapshot($run), false);
        $report['applied'] = false;
        if ($report['css'] !== '') {
            $deployment->correct($run, $report['css']);
            $updated = $deployment->snapshot($run);
            foreach ($compare($updated, true)['views'] as $index => $actual) {
                $actual['before'] = $report['views'][$index]['before'];
                $actual['review'] = $actual['review'] || $actual['after'] > $actual['before'];
                $report['views'][$index] = $actual;
            }
            foreach ($updated['assets'] as $path => $encoded) {
                if (str_ends_with($path, '/assets/css/responsive.css') && str_contains(base64_decode($encoded), $report['css'])) {
                    $report['applied'] = true;
                }
            }
        }
        $report['manual_review'] = in_array(true, array_column($report['views'], 'review'), true) || ($report['css'] !== '' && ! $report['applied']);
        $report['method'] = '首页首屏、商品网格或中部 460px、底部 260px 拼接。差异为 RGB 平均绝对误差百分比，超过 8%、区域缺失或横向溢出超过 1px 需人工复核。';
        $zip = new ZipArchive;
        if ($zip->open($root.'/review.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new SiteCloneException('无法写入视觉验收报告。');
        }
        foreach (glob($dir.'/*.png') as $file) {
            $zip->addFile($file, basename($file));
        }
        $zip->addFromString('review.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (! $zip->close()) {
            throw new SiteCloneException('视觉报告打包失败。');
        }

        return $report;
    }
}

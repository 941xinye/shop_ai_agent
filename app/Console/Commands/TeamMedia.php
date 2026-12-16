<?php

namespace App\Console\Commands;

use App\Agent\Integrations\StoreRegistry;
use App\Agent\Team\Compliance\ComplianceGuard;
use App\Agent\Team\Contracts\ProductBrief;
use App\Agent\Team\ListingChange;
use App\Agent\Team\MediaPlan;
use App\Agent\Team\PhotoRenderer;
use App\Agent\Team\ProductBatch;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TeamMedia extends Command
{
    protected $signature = 'team:media {task} {--photo=* : 本地实拍图，按镜头顺序提供 1 到 9 张} {--video : 同时生成无声 MP4}';

    protected $description = '从 GEO 任务生成九图、社媒文案、分镜与字幕，未提供照片时只生成策划文件';

    public function handle(ListingChange $change, StoreRegistry $stores, MediaPlan $planner, PhotoRenderer $renderer): int
    {
        $task = DB::table('team_tasks')->where(['task_no' => $this->argument('task'), 'status' => 'succeeded'])->first();
        $site = $task ? $stores->find($task->store_name) : null;
        $photos = $this->option('photo');
        $font = config('team.media_font');
        if (! $site || ! ProductBatch::matchesSite($task, $site) || ! preg_match('/^T[A-Z0-9]+$/D', $task->task_no)) {
            $this->error('任务或站点无效。');

            return self::FAILURE;
        }
        $disk = Storage::disk('team');
        $path = $task->task_no.'/media/'.Str::ulid();
        try {
            if (count($photos) > 9 || (! $photos && $this->option('video')) || ($photos && (! extension_loaded('gd') || ! $font || ! is_file($font)))) {
                throw new DomainException('渲染需要 GD、TEAM_MEDIA_FONT 字体和 1 至 9 张本地照片。');
            }
            $draft = $change->draft($task);
            $brief = ProductBrief::build($draft['product'], $site, [], $task->locale);
            ProductBrief::requireReady($brief);
            ComplianceGuard::verifyFacts($brief);
            $plan = $planner->build($brief);
            if (ComplianceGuard::scan($plan['voiceover']."\n".$plan['social'], $brief['forbidden_words'])['errors']) {
                throw new DomainException('素材文案未通过合规扫描。');
            }
            foreach (['storyboard.json' => json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
                'social.txt' => $plan['social'], 'voiceover.txt' => $plan['voiceover'], 'captions.srt' => $plan['subtitles']] as $file => $content) {
                if (! $disk->put("$path/$file", $content)) {
                    throw new DomainException('保存素材失败。');
                }
            }
            if ($photos) {
                foreach ($plan['shots'] as $i => $shot) {
                    $file = realpath($photos[$i % count($photos)]);
                    if (! $file || ! is_file($file)) {
                        throw new DomainException('未找到本地照片。');
                    }
                    $renderer->render($file, $disk->path($path), $shot, $font);
                }
                if ($this->option('video')) {
                    $renderer->video($disk->path($path));
                }
            }
        } catch (\Throwable $e) {
            $disk->deleteDirectory($path);
            $this->error($e instanceof DomainException ? $e->getMessage() : '生成失败，请检查磁盘、字体与 TEAM_FFMPEG。');

            return self::FAILURE;
        }
        $this->info('待人工复核，未发布。'.$disk->path($path));

        return self::SUCCESS;
    }
}

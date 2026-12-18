<?php

namespace App\Console\Commands;

use App\Models\SiteCloneRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * 清理过期的仿站产物与工作目录。
 */
class PruneSiteCloneArtifacts extends Command
{
    protected $signature = 'site-clone:prune';

    protected $description = '清理已过期的仿站 ZIP、工作目录与临时文件';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $root = rtrim($disk->path((string) config('site_clone.storage_path', 'site-clone')), '/\\');
        $removed = 0;

        SiteCloneRun::query()
            ->whereNotNull('artifact_path')
            ->whereNotNull('artifact_expires_at')
            ->where('artifact_expires_at', '<', now())
            ->whereNotIn('status', ['deploying', 'deploy_queued'])
            ->orderBy('id')
            ->each(function (SiteCloneRun $run) use ($disk, $root, &$removed): void {
                $relative = ltrim((string) $run->artifact_path, '/');

                if (str_starts_with($relative, 'site-clone/') && $disk->exists($relative)) {
                    $disk->delete($relative);
                }

                $this->deleteDirectory($root.'/'.(string) $run->uuid);
                $this->deleteDirectory($root.'/site-clone-'.$run->uuid);

                $run->forceFill(['artifact_path' => null])->save();
                $removed++;
            });

        $this->info('已清理 '.$removed.' 个过期仿站产物。');

        return self::SUCCESS;
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }

            @rmdir($dir);
        } catch (Throwable) {
            // 清理失败不影响其他产物。
        }
    }
}

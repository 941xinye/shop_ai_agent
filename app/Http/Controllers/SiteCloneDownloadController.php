<?php

namespace App\Http\Controllers;

use App\Models\SiteCloneRun;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 仿站产物下载：仅允许通过签名、HTTPS 链接获取未过期的私有 ZIP。
 */
class SiteCloneDownloadController extends Controller
{
    public function __invoke(SiteCloneRun $run): BinaryFileResponse
    {
        if ($run->status !== 'succeeded' || $run->artifact_path === null || $run->artifact_path === '') {
            abort(404, '仿站产物不存在');
        }

        if ($run->artifact_expires_at !== null && $run->artifact_expires_at->isPast()) {
            abort(410, '下载链接已过期');
        }

        $relative = ltrim((string) $run->artifact_path, '/');
        if (request()->boolean('review')) {
            abort_unless(isset($run->result['visual']), 404);
            $relative = 'site-clone/'.$run->uuid.'/review.zip';
        }

        if (! str_starts_with($relative, 'site-clone/')) {
            abort(404, '仿站产物不存在');
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($relative)) {
            abort(404, '仿站产物不存在');
        }

        $root = realpath($disk->path('site-clone'));
        $absolute = realpath($disk->path($relative));

        if ($root === false || $absolute === false || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR)) {
            abort(404, '仿站产物不存在');
        }

        return response()->download($absolute, basename($absolute), [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

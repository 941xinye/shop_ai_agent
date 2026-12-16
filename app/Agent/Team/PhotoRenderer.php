<?php

namespace App\Agent\Team;

use DomainException;
use Symfony\Component\Process\Process;

final class PhotoRenderer
{
    public function render(string $file, string $dir, array $shot, string $font): void
    {
        $info = @getimagesize($file);
        if (! $info || $info[0] * $info[1] > 16000000 || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) || filesize($file) > 16000000) {
            throw new DomainException('请提供不超过 16 MB、1600 万像素的本地 PNG 或 JPEG 实拍图。');
        }
        $source = @imagecreatefromstring(file_get_contents($file));
        if (! $source) {
            throw new DomainException('图片解码失败。');
        }
        $n = $shot['number'];
        $canvas = imagecreatetruecolor(1080, 1350);
        $dark = $n % 3 === 0;
        $ink = $dark ? 0xF7F6ED : 0x122E30;
        $accent = $dark ? 0xACECCE : 0x156956;
        imagefill($canvas, 0, 0, $dark ? 0x122E30 : 0xF7F6ED);
        imagefilledrectangle($canvas, 58, 60, 72, 98, $accent);
        imagettftext($canvas, 21, 0, 94, 92, $ink, $font, 'PRODUCT   /   FIELD NOTES');
        imagettftext($canvas, 21, 0, 900, 92, $ink, $font, "0$n   /   09");
        imagefilledrectangle($canvas, 58, 145, 1022, 987, 0xFFFFFF);
        // Detail frames use a central crop. Keep the full silhouette on other frames.
        if (in_array($n, [3, 7], true)) {
            $width = max(1, (int) ($info[0] * 0.6));
            $height = max(1, (int) ($info[1] * 0.6));
            $source = imagecrop($source, ['x' => intdiv($info[0] - $width, 2), 'y' => intdiv($info[1] - $height, 2), 'width' => $width, 'height' => $height]);
            $info = [$width, $height];
        }
        $scale = min(934 / $info[0], 812 / $info[1]);
        $w = (int) ($info[0] * $scale);
        $h = (int) ($info[1] * $scale);
        imagecopyresampled($canvas, $source, 540 - intdiv($w, 2), 566 - intdiv($h, 2), 0, 0, $w, $h, $info[0], $info[1]);
        for ($size = 39; $size >= 19; $size -= 2) {
            $lines = [''];
            foreach (mb_str_split($shot['caption']) as $char) {
                $i = count($lines) - 1;
                if (imagettfbbox($size, 0, $font, $lines[$i].$char)[2] > 940) {
                    $lines[] = $char;
                } else {
                    $lines[$i] .= $char;
                }
            }
            if (count($lines) <= 3) {
                break;
            }
        }
        if ($size < 19) {
            throw new DomainException('文案超出画面。');
        }
        foreach ($lines as $i => $line) {
            imagettftext($canvas, $size, 0, 58, 1090 + $i * 72, $ink, $font, trim($line));
        }
        imagefilledrectangle($canvas, 58, 1280, 58 + 107 * $n, 1286, $accent);
        if (! imagepng($canvas, sprintf('%s/%02d.png', $dir, $n))) {
            throw new DomainException('无法保存图片。');
        }
    }

    public function video(string $dir): void
    {
        $process = new Process([config('team.ffmpeg'), '-nostdin', '-loglevel', 'error', '-framerate', '1/3', '-start_number', '1', '-i', '%02d.png',
            '-vf', 'scale=720:900,pad=720:1280:0:190:color=0x122e30,fps=24,fade=in:d=0.4,fade=out:st=26.6:d=0.4,format=yuv420p',
            '-c:v', 'libx264', '-threads', '2', '-movflags', '+faststart', '-t', '27', 'social.mp4'], $dir);
        $process->setTimeout(120)->mustRun();
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Yüklenen videodan geometri-oturtma için TEK temiz kare çıkarır (ffmpeg).
 * ffmpeg yoksa / başarısızsa null döner (upload yine de başarılı olur; geometri karesi sonra alınır).
 */
class VideoFrame
{
    public function extract(string $videoPath, float $seek = 2.0): ?string
    {
        $rel = 'video-frames/'.Str::uuid()->toString().'.jpg';
        $out = Storage::disk('local')->path($rel);
        @mkdir(dirname($out), 0775, true);

        $proc = new Process([
            'ffmpeg', '-y', '-ss', (string) $seek, '-i', $videoPath,
            '-frames:v', '1', '-q:v', '2', $out,
        ]);
        try {
            $proc->setTimeout(60)->run();
        } catch (\Throwable $e) {
            return null;
        }

        return (is_file($out) && filesize($out) > 0) ? $rel : null;
    }
}

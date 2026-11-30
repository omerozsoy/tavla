<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Ham videoyu inceleme-oynatıcısı için web-optimize kopyaya çevirir (ffmpeg):
 * downscale (720p), H.264 (libx264 crf 28), faststart (progresif seek), ses atma.
 * Encoder yok / ffmpeg hata -> null (çağıran orijinali tutar). VideoFrame ile aynı mock'lanabilir desen.
 */
class VideoOptimizer
{
    /**
     * @param  string  $srcAbsPath  ham videonun mutlak yolu
     * @param  string  $destRel  'local' diskinde optimize kopyanın relatif yolu
     * @return string|null başarıda $destRel, aksi halde null
     */
    public function optimize(string $srcAbsPath, string $destRel): ?string
    {
        $outAbs = Storage::disk('local')->path($destRel);
        @mkdir(dirname($outAbs), 0775, true);

        $height = (int) config('video.optimize_height', 720);
        $args = [
            'ffmpeg', '-y', '-i', $srcAbsPath,
            '-vf', "scale=-2:{$height}",
            '-c:v', 'libx264', '-crf', '28', '-preset', 'fast',
            '-movflags', '+faststart',
        ];
        if (config('video.optimize_drop_audio', true)) {
            $args[] = '-an';
        }
        $args[] = $outAbs;

        try {
            (new Process($args))->setTimeout(900)->run();
        } catch (\Throwable $e) {
            return null;
        }

        return (is_file($outAbs) && filesize($outAbs) > 0) ? $destRel : null;
    }
}

<?php

namespace App\Support;

use App\Models\VideoJob;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Düzeltilmiş (etiketli) video job -> nokta-crop + label (point-reader eğitim seti).
 * Python pipeline'ı (scripts/video_build_crops.py) çağırır: video + .mat + geometri -> <outDir>/<job>/
 * crop PNG'leri + labels.csv. Çıktı recognition reader'ını (train_pointreader) besler.
 *
 * Mock'lanabilir instance servisi (test python ÇALIŞTIRMAZ; VideoTranscriber ile aynı desen).
 * Python YOK / hata / eksik girdi -> false döner (SAHTE yazma yok; çağıran trained_at işaretlemez).
 */
class VideoLabelExporter
{
    public function export(VideoJob $job, string $outDir): bool
    {
        $video = $job->optimized_path ?: $job->path;   // orijinal optimize sonrası silinir -> optimized tercih
        if (! $video || ! $job->mat_text || ! is_array($job->geometry) || $job->geometry === []) {
            return false; // eksik girdi -> etiket üretilemez
        }
        if (! Storage::disk('local')->exists($video)) {
            return false; // video dosyası yok (budanmış/sızıntı)
        }

        $jobDir = rtrim($outDir, '/\\').DIRECTORY_SEPARATOR.$job->id;
        File::ensureDirectoryExists($jobDir);
        $matPath = $jobDir.DIRECTORY_SEPARATOR.'match.mat';
        File::put($matPath, (string) $job->mat_text);

        $script = base_path('scripts/video_build_crops.py');
        $python = (string) config('video.python', 'python3');
        $proc = new Process(
            [$python, $script, Storage::disk('local')->path($video), $matPath, json_encode($job->geometry), $jobDir],
            null,
            ['YENIMODEL_PATH' => (string) config('video.yenimodel_path', '')],
        );
        $proc->setTimeout(1800)->run();

        return $proc->isSuccessful();
    }
}

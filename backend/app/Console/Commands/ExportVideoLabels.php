<?php

namespace App\Console\Commands;

use App\Models\VideoJob;
use App\Support\VideoLabelExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Düzeltilmiş (review_status='labeled') + henüz aktarılmamış (trained_at null) video job'larını
 * point-reader eğitim setine döker: her biri için video+geometri+.mat -> python build_crops ->
 * <dir>/<job>/ crop+label. Başarılıda trained_at=now() (resumable: sonraki koşu bunları atlar).
 * Python hata/eksik -> ATLA, trained_at yazma (SAHTE etiket yok). Foto ExportPhotoLabels ikizi.
 */
class ExportVideoLabels extends Command
{
    protected $signature = 'tavla:video-labels-export {--dir=}';

    protected $description = 'Düzeltilmiş video job\'larını nokta-crop eğitim setine dök (train-ready)';

    public function handle(VideoLabelExporter $exporter): int
    {
        $dir = $this->option('dir') ?: storage_path('app/video-training');
        File::ensureDirectoryExists($dir);

        $ok = 0;
        $skip = 0;
        VideoJob::trainReady()->cursor()->each(function (VideoJob $job) use ($exporter, $dir, &$ok, &$skip) {
            try {
                if ($exporter->export($job, $dir)) {
                    $job->update(['trained_at' => now()]);
                    $ok++;
                } else {
                    $this->warn("atlandı (export başarısız/eksik girdi): #{$job->id}");
                    $skip++;
                }
            } catch (\Throwable $e) {
                $this->warn("atlandı (#{$job->id}): ".mb_substr($e->getMessage(), 0, 200));
                $skip++;
            }
        });

        $this->info("$ok job crop'a aktarıldı, $skip atlandı -> $dir");

        return self::SUCCESS;
    }
}

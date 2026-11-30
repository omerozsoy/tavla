<?php

namespace App\Console\Commands;

use App\Models\VideoJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Eski terminal (READY/REVIEW) video işlerinin AĞIR dosyalarını (optimize video + kare) budar.
 * DB satırı + .mat + analiz + turns KORUNUR (editör "video süresi doldu" gösterir). In-flight
 * işlere (UPLOADED/FITTED/QUEUED/PROCESSING) dokunmaz. Scheduler'dan günlük çalışır.
 */
class VideoPrune extends Command
{
    protected $signature = 'tavla:video-prune';

    protected $description = 'Retention süresini aşmış terminal video işlerinin video/kare dosyalarını budar';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('video.retention_days', 30));
        $disk = Storage::disk('local');
        $pruned = 0;

        VideoJob::whereIn('status', [VideoJob::REVIEW, VideoJob::READY])
            ->where('created_at', '<', $cutoff)
            ->each(function (VideoJob $job) use ($disk, &$pruned) {
                $deleted = false;
                foreach (['optimized_path', 'frame_path'] as $col) {
                    $rel = $job->{$col};
                    if ($rel && $disk->exists($rel)) {
                        $disk->delete($rel);
                        $deleted = true;
                    }
                }
                if ($deleted) {
                    // Dosya yok artık -> yol kolonlarını temizle (media-url "video hazır değil" 404'ler).
                    $job->forceFill(['optimized_path' => null, 'frame_path' => null])->saveQuietly();
                    $pruned++;
                }
            });

        $this->info("video-prune: {$pruned} iş budandı (retention {$cutoff->toDateString()} öncesi).");

        return self::SUCCESS;
    }
}

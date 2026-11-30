<?php

namespace App\Jobs;

use App\Models\VideoJob;
use App\Support\MatFromLog;
use App\Support\VideoOptimizer;
use App\Support\VideoTranscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Video işleme: geometri + video -> Python pipeline (capture+reader+reconstruct) -> kompakt
 * turlar -> MatFromLog::build -> .mat -> status REVIEW (düzelt-döngüsü Task 7'de .mat'ı analiz eder).
 */
class ProcessVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Transkripsiyon hatası handle() içinde YUTULUP FAILED yazılır (retry tetiklemez) -> tries=1
    // dürüst: ağır video pipeline'ını sessizce iki kez koşturma. Geçici hatada yeniden deneme yolu =
    // kullanıcı FAILED işe geometriyi yeniden POST eder (controller::geometry FAILED'i kabul eder).
    public int $tries = 1;

    public int $timeout = 1800;   // uzun video işleme

    public function __construct(public int $videoJobId) {}

    public function handle(VideoTranscriber $transcriber, VideoOptimizer $optimizer): void
    {
        $job = VideoJob::find($this->videoJobId);
        if (! $job) {
            return;
        }
        // Idempotent: zaten .mat üretilmiş iş (REVIEW/READY) tekrar işlenmez.
        if (in_array($job->status, [VideoJob::REVIEW, VideoJob::READY], true)) {
            return;
        }

        $job->update(['status' => VideoJob::PROCESSING, 'progress' => 5, 'error' => null]);

        try {
            $turns = $transcriber->run(Storage::disk('local')->path($job->path), $job->geometry ?? []);
            $job->update(['progress' => 80]);

            $mat = MatFromLog::build($turns, [
                'matchLength' => (int) $job->match_length,
                'whiteName' => $job->winner ?: 'Beyaz',
                'blackName' => $job->loser ?: 'Siyah',
            ]);

            // turns = editörün düzenleyeceği kaynak (zaman damgalı); .mat bundan türetildi.
            $job->update(['turns' => $turns, 'mat_text' => $mat, 'status' => VideoJob::REVIEW, 'progress' => 100]);

            // Ham video (≤500MB) yalnız transkript içindi; inceleme oynatıcısı için 720p web-optimize
            // kopya üret. Optimize DOĞRULANINCA (yol döndü) ham orijinali buda; başarısızsa orijinal kalır.
            $opt = $optimizer->optimize(Storage::disk('local')->path($job->path), 'video-optimized/'.$job->id.'.mp4');
            if ($opt) {
                $job->update(['optimized_path' => $opt]);
                Storage::disk('local')->delete($job->path);
            }
        } catch (\Throwable $e) {
            // Worker exception'ı YUTULUR: iş FAILED işaretlenir, kuyruk retry'ı infra hatalarına bırakılır.
            $job->update(['status' => VideoJob::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }
    }
}

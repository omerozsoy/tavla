<?php

namespace Tests\Feature;

use App\Jobs\ProcessVideoJob;
use App\Models\User;
use App\Models\VideoJob;
use App\Support\VideoOptimizer;
use App\Support\VideoTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Transkript sonrası ham video 720p web-optimize kopyaya çevrilir; optimize DOĞRULANINCA orijinal
// budanır. Optimize başarısızsa (encoder yok) orijinal TUTULUR, iş FAILED olmaz.
class VideoOptimizeTest extends TestCase
{
    use RefreshDatabase;

    private function fakeTranscribe(): void
    {
        $this->mock(VideoTranscriber::class, function ($m) {
            $m->shouldReceive('run')->andReturn([['p' => 'W', 'd' => '31', 'm' => '8/5 6/5', 't' => 1.0]]);
        });
    }

    private function queuedJob(): VideoJob
    {
        $user = User::factory()->create();

        return VideoJob::create([
            'user_id' => $user->id, 'match_length' => 7, 'path' => 'video-analysis/x.mp4',
            'geometry' => ['top' => 50], 'status' => VideoJob::QUEUED,
        ]);
    }

    public function test_optimize_produces_file_and_prunes_original(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('video-analysis/x.mp4', 'ORIGINAL');
        $this->fakeTranscribe();
        $this->mock(VideoOptimizer::class, function ($m) {
            $m->shouldReceive('optimize')->once()->andReturnUsing(function ($src, $dest) {
                Storage::disk('local')->put($dest, 'OPTIMIZED');

                return $dest;
            });
        });

        $job = $this->queuedJob();
        (new ProcessVideoJob($job->id))->handle(app(VideoTranscriber::class), app(VideoOptimizer::class));

        $job->refresh();
        $this->assertSame(VideoJob::REVIEW, $job->status);
        $this->assertNotNull($job->optimized_path);
        Storage::disk('local')->assertExists($job->optimized_path);
        Storage::disk('local')->assertMissing('video-analysis/x.mp4'); // orijinal budandı
    }

    public function test_optimize_failure_keeps_original(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('video-analysis/x.mp4', 'ORIGINAL');
        $this->fakeTranscribe();
        $this->mock(VideoOptimizer::class, function ($m) {
            $m->shouldReceive('optimize')->andReturnNull(); // encoder yok / ffmpeg hata
        });

        $job = $this->queuedJob();
        (new ProcessVideoJob($job->id))->handle(app(VideoTranscriber::class), app(VideoOptimizer::class));

        $job->refresh();
        $this->assertSame(VideoJob::REVIEW, $job->status); // FAILED DEĞİL
        $this->assertNull($job->optimized_path);
        Storage::disk('local')->assertExists('video-analysis/x.mp4'); // orijinal KORUNDU
    }
}

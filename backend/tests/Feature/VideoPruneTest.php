<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// tavla:video-prune: terminal (READY/REVIEW) + retention-aşımı işlerin video dosyalarını siler;
// yeni ve in-flight işlere + tüm DB satırlarına dokunmaz.
class VideoPruneTest extends TestCase
{
    use RefreshDatabase;

    private function job(string $status, int $ageDays, string $optRel): VideoJob
    {
        Storage::disk('local')->put($optRel, 'VID');
        $user = User::factory()->create();
        $job = VideoJob::create([
            'user_id' => $user->id, 'match_length' => 7, 'path' => 'x.mp4',
            'optimized_path' => $optRel, 'status' => $status,
        ]);
        // created_at'i geçmişe çek (timestamps bypass).
        VideoJob::where('id', $job->id)->update(['created_at' => now()->subDays($ageDays)]);

        return $job;
    }

    public function test_prune_old_terminal_media_keeps_recent_and_inflight(): void
    {
        Storage::fake('local');
        config(['video.retention_days' => 30]);

        $oldReady = $this->job(VideoJob::READY, 40, 'video-optimized/old.mp4');
        $newReady = $this->job(VideoJob::READY, 1, 'video-optimized/new.mp4');
        $oldProcessing = $this->job(VideoJob::PROCESSING, 40, 'video-optimized/proc.mp4');

        $this->artisan('tavla:video-prune')->assertExitCode(0);

        Storage::disk('local')->assertMissing('video-optimized/old.mp4');   // eski terminal -> budandı
        Storage::disk('local')->assertExists('video-optimized/new.mp4');    // yeni -> korundu
        Storage::disk('local')->assertExists('video-optimized/proc.mp4');   // in-flight -> korundu

        // DB satırları DURUR (yalnız dosya budanır).
        $this->assertSame(3, VideoJob::whereIn('id', [$oldReady->id, $newReady->id, $oldProcessing->id])->count());
    }
}

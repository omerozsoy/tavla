<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use App\Support\VideoLabelExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Video eğitim döngüsü Faz-2: tavla:video-labels-export train-ready job'ları python crop'a aktarır.
// Başarılıda trained_at işaretler (resumable), hata'da ATLAR (SAHTE yazma yok), trainReady olmayanı es geçer.
class VideoExportLabelsTest extends TestCase
{
    use RefreshDatabase;

    private function labeledJob(): VideoJob
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();

        return VideoJob::create([
            'user_id' => $u->id, 'match_length' => 7, 'path' => 'x.mp4', 'optimized_path' => 'opt/x.mp4',
            'geometry' => ['top' => 1], 'mat_text' => ' 7 point match', 'status' => VideoJob::REVIEW,
            'review_status' => 'labeled',
        ]);
    }

    public function test_export_marks_trained_on_success(): void
    {
        $this->mock(VideoLabelExporter::class, fn ($m) => $m->shouldReceive('export')->once()->andReturn(true));
        $job = $this->labeledJob();

        $this->artisan('tavla:video-labels-export')->assertExitCode(0);

        $this->assertNotNull($job->refresh()->trained_at);
    }

    public function test_export_skips_on_failure(): void
    {
        $this->mock(VideoLabelExporter::class, fn ($m) => $m->shouldReceive('export')->andReturn(false));
        $job = $this->labeledJob();

        $this->artisan('tavla:video-labels-export')->assertExitCode(0);

        $this->assertNull($job->refresh()->trained_at); // SAHTE yazma yok
    }

    public function test_export_ignores_non_trainready(): void
    {
        // review_status yok -> trainReady dışı -> exporter HİÇ çağrılmaz
        $this->mock(VideoLabelExporter::class, fn ($m) => $m->shouldReceive('export')->never());
        $u = User::factory()->create();
        $job = VideoJob::create([
            'user_id' => $u->id, 'match_length' => 7, 'path' => 'x.mp4', 'mat_text' => ' 7 point match',
            'status' => VideoJob::REVIEW,
        ]);

        $this->artisan('tavla:video-labels-export')->assertExitCode(0);

        $this->assertNull($job->refresh()->trained_at);
    }
}

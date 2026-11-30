<?php

namespace Tests\Feature;

use App\Jobs\ProcessVideoJob;
use App\Models\User;
use App\Models\VideoJob;
use App\Support\VideoOptimizer;
use App\Support\VideoTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcessVideoJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Bu testler optimize'ı umursamaz; ffmpeg koşmasın -> null (orijinal korunur).
        $this->mock(VideoOptimizer::class, function ($m) {
            $m->shouldReceive('optimize')->andReturnNull();
        });
    }

    private function makeJob(array $over = []): VideoJob
    {
        $user = User::factory()->create();

        return VideoJob::create(array_merge([
            'user_id' => $user->id,
            'match_length' => 7,
            'winner' => 'Ali',
            'loser' => 'Veli',
            'path' => 'video-analysis/x.mp4',
            'geometry' => ['top' => 50, 'bot' => 670],
            'status' => VideoJob::QUEUED,
        ], $over));
    }

    public function test_transcribes_builds_mat_and_moves_to_review(): void
    {
        $turns = [
            ['p' => 'W', 'd' => '31', 'm' => '8/5 6/5'],
            ['p' => 'B', 'd' => '64', 'm' => '24/18 13/9'],
        ];
        $this->mock(VideoTranscriber::class, function ($m) use ($turns) {
            $m->shouldReceive('run')->once()->andReturn($turns);
        });

        $job = $this->makeJob();
        (new ProcessVideoJob($job->id))->handle(app(VideoTranscriber::class), app(VideoOptimizer::class));

        $job->refresh();
        $this->assertSame(VideoJob::REVIEW, $job->status);
        $this->assertNotEmpty($job->mat_text);
        $this->assertStringContainsString('point match', $job->mat_text); // .mat başlığı
    }

    public function test_transcriber_failure_sets_failed_and_swallows(): void
    {
        $this->mock(VideoTranscriber::class, function ($m) {
            $m->shouldReceive('run')->andThrow(new \RuntimeException('python patladı'));
        });

        $job = $this->makeJob();
        (new ProcessVideoJob($job->id))->handle(app(VideoTranscriber::class), app(VideoOptimizer::class)); // throw YUTULUR

        $job->refresh();
        $this->assertSame(VideoJob::FAILED, $job->status);
        $this->assertStringContainsString('python patladı', (string) $job->error);
    }

    public function test_already_finished_job_is_not_reprocessed(): void
    {
        $this->mock(VideoTranscriber::class, function ($m) {
            $m->shouldReceive('run')->never();
        });

        foreach ([VideoJob::REVIEW, VideoJob::READY] as $st) {
            $job = $this->makeJob(['status' => $st, 'mat_text' => 'ONCEKI']);
            (new ProcessVideoJob($job->id))->handle(app(VideoTranscriber::class), app(VideoOptimizer::class));
            $job->refresh();
            $this->assertSame($st, $job->status);
            $this->assertSame('ONCEKI', $job->mat_text);
        }
    }
}

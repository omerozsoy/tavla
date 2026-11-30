<?php

namespace Tests\Feature;

use App\Jobs\ProcessVideoJob;
use App\Models\User;
use App\Models\VideoJob;
use App\Support\VideoOptimizer;
use App\Support\VideoTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Transkriptin kaynak turları (zaman damgasıyla) job'da saklanır -> editör düzenleyecek veriyi
// + video-senkron zamanını alır.
class VideoTurnsStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_processing_stores_turns_with_timestamps(): void
    {
        $turns = [
            ['p' => 'W', 'd' => '31', 'm' => '8/5 6/5', 't' => 12.4],
            ['p' => 'B', 'd' => '64', 'm' => '24/18 13/9', 't' => 25.1],
        ];
        $this->mock(VideoTranscriber::class, function ($m) use ($turns) {
            $m->shouldReceive('run')->once()->andReturn($turns);
        });
        $this->mock(VideoOptimizer::class, function ($m) {
            $m->shouldReceive('optimize')->andReturnNull();
        });

        $user = User::factory()->create();
        $job = VideoJob::create([
            'user_id' => $user->id, 'match_length' => 7, 'path' => 'video-analysis/x.mp4',
            'geometry' => ['top' => 50], 'status' => VideoJob::QUEUED,
        ]);

        (new ProcessVideoJob($job->id))->handle(app(VideoTranscriber::class), app(VideoOptimizer::class));

        $job->refresh();
        $this->assertSame(VideoJob::REVIEW, $job->status);
        $this->assertIsArray($job->turns);
        $this->assertSame('8/5 6/5', $job->turns[0]['m']);
        $this->assertSame(12.4, $job->turns[0]['t']);
        $this->assertSame(25.1, $job->turns[1]['t']);
    }
}

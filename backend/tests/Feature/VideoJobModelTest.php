<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VideoJobModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_casts_and_defaults(): void
    {
        $user = User::factory()->create();
        $job = VideoJob::create([
            'user_id' => $user->id,
            'match_length' => 7,
            'path' => 'video-analysis/x.mp4',
            'geometry' => ['top' => 50, 'bot' => 670],
        ]);
        $job->refresh();

        $this->assertSame(0, $job->progress);
        $this->assertSame(VideoJob::UPLOADED, $job->status);
        $this->assertIsArray($job->geometry);
        $this->assertSame(670, $job->geometry['bot']);
        $this->assertTrue($job->user->is($user));
    }

    public function test_for_user_scope_filters_own(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        VideoJob::create(['user_id' => $a->id, 'match_length' => 7, 'path' => 'a.mp4']);
        VideoJob::create(['user_id' => $b->id, 'match_length' => 5, 'path' => 'b.mp4']);

        $this->assertSame(1, VideoJob::forUser($a)->count());
    }

    public function test_deleting_job_removes_stored_files(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('video-analysis/x.mp4', 'V');
        Storage::disk('local')->put('video-frames/x.jpg', 'J');

        $user = User::factory()->create();
        $job = VideoJob::create([
            'user_id' => $user->id, 'match_length' => 7,
            'path' => 'video-analysis/x.mp4', 'frame_path' => 'video-frames/x.jpg',
        ]);

        $job->delete();

        Storage::disk('local')->assertMissing('video-analysis/x.mp4');
        Storage::disk('local')->assertMissing('video-frames/x.jpg');
    }
}

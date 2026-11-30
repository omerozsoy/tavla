<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}

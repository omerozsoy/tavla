<?php

namespace Tests\Feature;

use App\Jobs\ProcessVideoJob;
use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VideoJobAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_saves_geometry_and_dispatches(): void
    {
        Queue::fake();
        $user = User::factory()->create(['is_admin' => true]);
        $job = VideoJob::create(['user_id' => $user->id, 'match_length' => 7, 'path' => 'x.mp4']);

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/geometry", ['geometry' => ['top' => 50, 'bot' => 670]])
            ->assertStatus(200);

        $job->refresh();
        $this->assertSame(VideoJob::QUEUED, $job->status);
        $this->assertSame(670, $job->geometry['bot']);
        Queue::assertPushed(ProcessVideoJob::class);
    }

    public function test_other_user_forbidden(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $job = VideoJob::create(['user_id' => $owner->id, 'match_length' => 7, 'path' => 'x.mp4']);

        $this->actingAs($other)->getJson("/api/video/{$job->id}")->assertStatus(403);
        $this->actingAs($other)->getJson("/api/video/{$job->id}/frame")->assertStatus(403);
        $this->actingAs($other)->postJson("/api/video/{$job->id}/geometry", ['geometry' => ['a' => 1]])->assertStatus(403);
    }

    public function test_index_only_own(): void
    {
        $a = User::factory()->create(['is_admin' => true]);
        $b = User::factory()->create(['is_admin' => true]);
        VideoJob::create(['user_id' => $a->id, 'match_length' => 7, 'path' => 'a.mp4']);
        VideoJob::create(['user_id' => $b->id, 'match_length' => 5, 'path' => 'b.mp4']);

        $this->actingAs($a)->getJson('/api/video')->assertStatus(200)->assertJsonCount(1, 'jobs');
    }

    public function test_geometry_rejected_when_already_in_flight(): void
    {
        Queue::fake();
        $user = User::factory()->create(['is_admin' => true]);
        $job = VideoJob::create(['user_id' => $user->id, 'match_length' => 7, 'path' => 'x.mp4', 'status' => VideoJob::QUEUED]);

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/geometry", ['geometry' => ['top' => 50]])
            ->assertStatus(409); // zaten kuyrukta/işleniyor -> çift-dispatch yok

        Queue::assertNotPushed(ProcessVideoJob::class);
    }

    public function test_geometry_allows_retry_from_failed(): void
    {
        Queue::fake();
        $user = User::factory()->create(['is_admin' => true]);
        $job = VideoJob::create(['user_id' => $user->id, 'match_length' => 7, 'path' => 'x.mp4', 'status' => VideoJob::FAILED]);

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/geometry", ['geometry' => ['top' => 50]])
            ->assertStatus(200);

        Queue::assertPushed(ProcessVideoJob::class); // FAILED -> yeniden denenebilir
    }
}

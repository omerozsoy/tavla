<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use App\Support\VideoFrame;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VideoUploadTest extends TestCase
{
    use RefreshDatabase;

    private function fakeFrame(): void
    {
        $this->mock(VideoFrame::class, function ($m) {
            $m->shouldReceive('extract')->andReturn('video-frames/fake.jpg');
        });
    }

    public function test_valid_upload_creates_job(): void
    {
        Storage::fake('local');
        $this->fakeFrame();
        $user = User::factory()->create(['is_admin' => true]);

        $res = $this->actingAs($user)->postJson('/api/video/upload', [
            'match_length' => 7,
            'title' => 'Test Maç',
            'video' => UploadedFile::fake()->create('m.mp4', 2000, 'video/mp4'),
        ]);

        $res->assertStatus(201)->assertJsonStructure(['id', 'status', 'frame_url']);
        $job = VideoJob::first();
        $this->assertSame(7, $job->match_length);
        $this->assertSame('Test Maç', $job->title);
        $this->assertSame('video-frames/fake.jpg', $job->frame_path);
        $this->assertSame($user->id, $job->user_id);
        $this->assertSame(VideoJob::UPLOADED, $job->status);
    }

    public function test_rejects_even_or_out_of_range_length(): void
    {
        Storage::fake('local');
        $this->fakeFrame();
        $user = User::factory()->create(['is_admin' => true]);

        foreach ([8, 0, 27] as $bad) {
            $this->actingAs($user)->postJson('/api/video/upload', [
                'match_length' => $bad,
                'video' => UploadedFile::fake()->create('m.mp4', 1000, 'video/mp4'),
            ])->assertStatus(422);
        }
    }

    public function test_rejects_missing_file_and_wrong_type(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $this->actingAs($user)->postJson('/api/video/upload', ['match_length' => 7])
            ->assertStatus(422);
        $this->actingAs($user)->postJson('/api/video/upload', [
            'match_length' => 7,
            'video' => UploadedFile::fake()->create('x.txt', 100, 'text/plain'),
        ])->assertStatus(422);
    }

    public function test_requires_auth(): void
    {
        $this->postJson('/api/video/upload', ['match_length' => 7])->assertStatus(401);
    }
}

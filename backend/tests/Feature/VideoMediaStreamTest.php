<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

// İnceleme oynatıcısı için optimize video: media-url (owner-auth) imzalı geçici URL üretir;
// media ucu imzalı (signed) + Range (seek) destekli servis eder.
class VideoMediaStreamTest extends TestCase
{
    use RefreshDatabase;

    private function jobWithVideo(User $owner, string $bytes = 'AAAA'): VideoJob
    {
        Storage::disk('local')->put('video-optimized/1.mp4', $bytes);

        return VideoJob::create([
            'user_id' => $owner->id, 'match_length' => 7, 'path' => 'x.mp4',
            'optimized_path' => 'video-optimized/1.mp4', 'status' => VideoJob::READY,
        ]);
    }

    public function test_media_url_requires_owner(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $job = $this->jobWithVideo($owner);

        $this->actingAs($other)->getJson("/api/video/{$job->id}/media-url")->assertStatus(403);
    }

    public function test_signed_media_serves_range(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['is_admin' => true]);
        $job = $this->jobWithVideo($owner, str_repeat('A', 500));

        $url = $this->actingAs($owner)->getJson("/api/video/{$job->id}/media-url")
            ->assertStatus(200)->json('url');
        $this->assertNotEmpty($url);

        $relative = Str::after($url, (string) config('app.url'));
        $this->get($relative, ['Range' => 'bytes=0-99'])
            ->assertStatus(206)
            ->assertHeader('content-range', 'bytes 0-99/500');
    }

    public function test_unsigned_media_rejected(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $job = $this->jobWithVideo($owner);

        $this->get("/api/video/{$job->id}/media")->assertStatus(403); // imza yok
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VideoAnalyzeFlowTest extends TestCase
{
    use RefreshDatabase;

    private function reviewJob(User $user, array $over = []): VideoJob
    {
        return VideoJob::create(array_merge([
            'user_id' => $user->id,
            'match_length' => 7,
            'winner' => 'Ali',
            'loser' => 'Veli',
            'path' => 'video-analysis/x.mp4',
            'status' => VideoJob::REVIEW,
            'mat_text' => " 7 point match\n\n Game 1\n ...",
        ], $over));
    }

    public function test_analyze_runs_gnubg_stores_hint_and_marks_ready(): void
    {
        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->once()
                ->andReturn(['entries' => [['notation' => '8/5 6/5', 'loss' => 0.12]]]);
        });

        $user = User::factory()->create(['is_admin' => true]);
        $job = $this->reviewJob($user);

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/analyze")
            ->assertStatus(200)
            ->assertJsonPath('status', VideoJob::READY);

        $job->refresh();
        $this->assertSame(VideoJob::READY, $job->status);
        $this->assertNotEmpty($job->analysis);
        $this->assertSame('8/5 6/5', $job->analysis['entries'][0]['notation']);
    }

    public function test_gnubg_unavailable_stays_review_no_fake(): void
    {
        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->andReturn(['ok' => false, 'error' => 'heavy-unavailable']);
        });

        $user = User::factory()->create(['is_admin' => true]);
        $job = $this->reviewJob($user);

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/analyze")
            ->assertStatus(503);

        $job->refresh();
        $this->assertSame(VideoJob::REVIEW, $job->status); // SAHTE analiz yazılmaz, geçici
        $this->assertNull($job->analysis);
    }

    public function test_correct_rebuilds_mat_bumps_version_and_reanalyzes(): void
    {
        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->once()
                ->andReturn(['entries' => [['notation' => '24/18 13/9', 'loss' => 0.0]]]);
        });

        $user = User::factory()->create(['is_admin' => true]);
        $job = $this->reviewJob($user, ['mat_text' => 'ESKI', 'status' => VideoJob::READY]);

        $turns = [
            ['p' => 'W', 'd' => '31', 'm' => '8/5 6/5'],
            ['p' => 'B', 'd' => '64', 'm' => '24/18 13/9'],
        ];

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/correct", ['turns' => $turns])
            ->assertStatus(200);

        $job->refresh();
        $this->assertNotSame('ESKI', $job->mat_text);
        $this->assertStringContainsString('point match', $job->mat_text);
        $this->assertSame(VideoJob::READY, $job->status); // yeniden analiz edildi
        $this->assertSame(2, $job->version);
        $this->assertNotEmpty($job->analysis);
    }

    public function test_ready_job_with_cached_analysis_skips_gnubg(): void
    {
        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->never(); // cached -> gnubg koşmaz
        });

        $user = User::factory()->create(['is_admin' => true]);
        $job = $this->reviewJob($user, [
            'status' => VideoJob::READY,
            'analysis' => ['entries' => [['notation' => '8/5 6/5']]],
        ]);

        $this->actingAs($user)
            ->postJson("/api/video/{$job->id}/analyze")
            ->assertStatus(200)
            ->assertJsonPath('status', VideoJob::READY);
    }

    public function test_analyze_does_not_touch_video_files(): void
    {
        // Video budama artık analyze'da DEĞİL -> ProcessVideoJob transkript sonrası optimize+budar.
        // analyze yalnız gnubg + READY; optimize kopyaya DOKUNMAZ.
        Storage::fake('local');
        Storage::disk('local')->put('video-optimized/9.mp4', 'OPTIMIZED');

        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->andReturn(['entries' => [['notation' => '8/5 6/5']]]);
        });

        $user = User::factory()->create(['is_admin' => true]);
        $job = $this->reviewJob($user, ['optimized_path' => 'video-optimized/9.mp4']);

        $this->actingAs($user)->postJson("/api/video/{$job->id}/analyze")->assertStatus(200);

        Storage::disk('local')->assertExists('video-optimized/9.mp4'); // optimize kopya KORUNUR
    }

    public function test_other_user_cannot_analyze_or_correct(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $job = $this->reviewJob($owner);

        $this->actingAs($other)->postJson("/api/video/{$job->id}/analyze")->assertStatus(403);
        $this->actingAs($other)->postJson("/api/video/{$job->id}/correct", ['turns' => []])->assertStatus(403);
    }
}

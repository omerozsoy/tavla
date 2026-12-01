<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Video eğitim döngüsü Faz-1: İncele düzeltmesi (correct) = eğitim etiketi -> review_status='labeled';
// trainReady scope yalnız etiketli + henüz eğitilmemiş (trained_at null) job'ları süzer.
class VideoEgitimLabelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save(); // video route'ları admin-gate'li
        return $u;
    }

    public function test_correct_marks_review_status_labeled(): void
    {
        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->andReturn(['entries' => []]);
        });
        $owner = $this->admin();
        $job = VideoJob::create([
            'user_id' => $owner->id, 'match_length' => 7, 'path' => 'x.mp4',
            'status' => VideoJob::REVIEW, 'mat_text' => ' 7 point match',
        ]);

        $this->actingAs($owner)
            ->postJson("/api/video/{$job->id}/correct", ['turns' => [['p' => 'W', 'd' => '31', 'm' => '8/5 6/5', 't' => 1.0]]])
            ->assertStatus(200);

        $this->assertSame('labeled', $job->refresh()->review_status);
    }

    public function test_train_ready_scope_filters(): void
    {
        $owner = $this->admin();
        $base = ['user_id' => $owner->id, 'match_length' => 7, 'path' => 'x.mp4', 'mat_text' => ' 7 point match', 'status' => VideoJob::REVIEW];
        $labeled = VideoJob::create($base + ['review_status' => 'labeled']);
        $trained = VideoJob::create($base + ['review_status' => 'labeled', 'trained_at' => now()]);
        $plain = VideoJob::create($base);

        $ids = VideoJob::trainReady()->pluck('id')->all();
        $this->assertContains($labeled->id, $ids);
        $this->assertNotContains($trained->id, $ids);
        $this->assertNotContains($plain->id, $ids);
    }
}

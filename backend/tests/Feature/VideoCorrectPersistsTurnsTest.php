<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VideoJob;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Düzelt-döngüsü: correct düzenlenen turları (zaman damgasıyla) SAKLAR -> reload'da edit'ler +
// video-senkron korunur (Faz 1'de correct yalnız .mat+analiz yazıyordu).
class VideoCorrectPersistsTurnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_correct_stores_edited_turns(): void
    {
        $this->mock(GnuBgClient::class, function ($m) {
            $m->shouldReceive('reviewMatch')->andReturn(['entries' => [['notation' => '8/5 6/5', 'loss' => 0.1]]]);
        });

        $owner = User::factory()->create();
        $owner->forceFill(['is_admin' => true])->save(); // video route'ları admin-gate'li (main'de)
        $job = VideoJob::create([
            'user_id' => $owner->id, 'match_length' => 7, 'path' => 'x.mp4',
            'status' => VideoJob::REVIEW, 'mat_text' => ' 7 point match',
        ]);

        $turns = [
            ['p' => 'W', 'd' => '31', 'm' => '8/5 6/5', 't' => 12.4],
            ['p' => 'B', 'd' => '64', 'm' => '24/18 13/9', 't' => 25.1],
        ];

        $this->actingAs($owner)
            ->postJson("/api/video/{$job->id}/correct", ['turns' => $turns])
            ->assertStatus(200);

        $job->refresh();
        $this->assertSame('8/5 6/5', $job->turns[0]['m']);
        $this->assertSame(12.4, $job->turns[0]['t']); // zaman damgası korunur
        $this->assertSame(25.1, $job->turns[1]['t']);
    }
}

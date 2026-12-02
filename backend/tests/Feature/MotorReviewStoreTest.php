<?php

namespace Tests\Feature;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 1: motor_review kolonu + MotorShadowPrJob saklar
 * Her iki oda satırına motor_review (JSON) + motor_review_at yazılır; motor_pr korunur.
 */
class MotorReviewStoreTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $room, string $hc): MatchResult
    {
        return MatchResult::create([
            'user_id'          => User::factory()->create()->id,
            'won'              => true,
            'opponent_rating'  => 1500,
            'rating_before'    => 1500,
            'rating_after'     => 1516,
            'delta'            => 16,
            'match_length'     => 1,
            'match_type'       => 'coin',
            'room_code'        => $room,
            'stake'            => 100,
            'log'              => json_encode(['hc' => $hc, 'log' => [
                ['player' => 'white', 'notation' => '8/5 6/5',    'dice' => [3, 1], 'seq' => 0],
                ['player' => 'black', 'notation' => '24/21 13/11','dice' => [3, 2], 'seq' => 0],
            ]]),
        ]);
    }

    public function test_job_stores_motor_review_on_all_room_rows(): void
    {
        config(['gnubg.motor_url' => 'http://127.0.0.1:8200']);

        $mr  = $this->row('MREV1', 'white');
        $opp = $this->row('MREV1', 'black');

        $fakeReview = ['ok' => true, 'log' => [['x' => 1]], 'matchLength' => 1];

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8200']);
        $gnubg->shouldReceive('reviewMatch')->andReturn($fakeReview);

        (new MotorShadowPrJob($mr->id))->handle($gnubg);

        foreach (MatchResult::where('room_code', 'MREV1')->get() as $row) {
            $this->assertNotNull($row->motor_review, "motor_review yazılmalı (id={$row->id})");
            $decoded = json_decode($row->motor_review, true);
            $this->assertTrue($decoded['ok'], 'motor_review JSON içeriği doğru olmalı');
            $this->assertNotNull($row->motor_review_at, "motor_review_at set edilmeli (id={$row->id})");
        }

        // mevcut davranış korunur: motor_pr da yazılı
        $this->assertNotNull($mr->fresh()->motor_pr, 'motor_pr hâlâ yazılmalı');
    }

    public function test_motor_review_not_written_when_motor_fails(): void
    {
        config(['gnubg.motor_url' => 'http://127.0.0.1:8200']);

        $mr = $this->row('MREV2', 'white');

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8200']);
        $gnubg->shouldReceive('reviewMatch')->andReturn(['ok' => false]);

        (new MotorShadowPrJob($mr->id))->handle($gnubg);

        $mr->refresh();
        $this->assertNull($mr->motor_review, 'motor fail -> motor_review null kalmalı');
        $this->assertNull($mr->motor_review_at, 'motor fail -> motor_review_at null kalmalı');
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 1 (Faz-5a): motor_pr_decisions kolonu + MotorShadowPrJob yazar.
 * decisions > 0 olan log fixture ile PR havuzundan türetilen karar sayısını doğrula.
 */
class MotorPrDecisionsStoreTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $room, string $hc): MatchResult
    {
        return MatchResult::create([
            'user_id'         => User::factory()->create()->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1516,
            'delta'           => 16,
            'match_length'    => 1,
            'match_type'      => 'coin',
            'room_code'       => $room,
            'stake'           => 100,
            'log'             => json_encode(['hc' => $hc, 'log' => [
                ['player' => 'white', 'notation' => '8/5 6/5',     'dice' => [3, 1], 'seq' => 0],
                ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 0],
            ]]),
        ]);
    }

    /**
     * Log fixture: 2 aday + yeterli spread -> prFromReviewLog decisions = 1 (pul kararı sayılır).
     * spread = 0.100 - (-0.300) = 0.400 >= OBVIOUS (0.04) -> sayılır.
     */
    private function logWithDecisions(string $player = 'white'): array
    {
        return [
            [
                'player' => $player,
                'cands'  => [
                    ['equity' =>  0.100],
                    ['equity' => -0.300],
                ],
                'loss' => 0.0008, // loss = equity_diff/500 (gerçekçi küçük kayıp)
            ],
        ];
    }

    public function test_job_stores_motor_pr_decisions(): void
    {
        config(['gnubg.motor_url' => 'http://127.0.0.1:8200']);

        $mr = $this->row('MDEC1', 'white');

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8200']);
        $gnubg->shouldReceive('reviewMatch')->andReturn([
            'ok'          => true,
            'log'         => $this->logWithDecisions('white'),
            'matchLength' => 1,
        ]);

        (new MotorShadowPrJob($mr->id))->handle($gnubg);

        $fresh = $mr->fresh();

        $this->assertNotNull($fresh->motor_pr_decisions, 'motor_pr_decisions yazılmalı');
        $this->assertGreaterThan(0, $fresh->motor_pr_decisions, 'motor_pr_decisions > 0 olmalı');
        // mevcut motor_pr yazımı bozulmadı
        $this->assertNotNull($fresh->motor_pr, 'motor_pr hâlâ yazılmalı');
    }

    public function test_motor_pr_decisions_not_written_when_motor_fails(): void
    {
        config(['gnubg.motor_url' => 'http://127.0.0.1:8200']);

        $mr = $this->row('MDEC2', 'white');

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8200']);
        $gnubg->shouldReceive('reviewMatch')->andReturn(['ok' => false]);

        (new MotorShadowPrJob($mr->id))->handle($gnubg);

        $this->assertNull($mr->fresh()->motor_pr_decisions, 'motor fail -> motor_pr_decisions null kalmalı');
    }
}

<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Services\CareerPrService;
use App\Support\RankProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 2: motor_career bayrağı — CareerPrService + RankProgress motor/gnubg kaynağı.
 *
 * Sentinel: gnubg_pr=9.0 / motor_pr=2.0 → flag-on career=2.0, flag-off career=9.0.
 * Her test kendi flag durumunu config() ile açıkça kurar.
 */
class MotorCareerSourceTest extends TestCase
{
    use RefreshDatabase;

    private int $room = 0;

    private function user(): User
    {
        return User::create([
            'first_name' => 'T', 'last_name' => 'T', 'country' => '',
            'nickname' => 'tst'.uniqid(), 'email' => uniqid().'@ex.com', 'password' => bcrypt('x'),
        ]);
    }

    /**
     * Bir maç oluştur: gnubg_pr=$gnubg, motor_pr=$motor (her ikisi de set), pr_decisions=$dec.
     * motor_pr NULL geçilebilir (test 4).
     */
    private function mr(User $u, float $gnubg, ?float $motor, int $dec = 10): MatchResult
    {
        $mr = MatchResult::create([
            'user_id'        => $u->id,
            'won'            => true,
            'opponent_rating' => 1500,
            'rating_before'  => 1500,
            'rating_after'   => 1500,
            'delta'          => 0,
            'match_length'   => 5,
            'match_type'     => 'match',
            'pr'             => $gnubg,
            'room_code'      => 'R'.(++$this->room),
            'pr_equity_lost' => $gnubg * $dec / CareerPrService::SCALE,
            'pr_decisions'   => $dec,
        ]);
        // gnubg_pr, motor_pr, motor_pr_decisions not in $fillable → forceFill
        $mr->forceFill([
            'gnubg_pr'           => $gnubg,
            'motor_pr'           => $motor,
            'motor_pr_decisions' => $motor !== null ? $dec : null,
        ])->save();

        return $mr;
    }

    // ── Test 1: flag ON → career_pr motordan (9.0 değil 2.0) ─────────────────
    public function test_career_pr_from_motor_when_flag_on(): void
    {
        config(['gnubg.motor_career' => 'admin']);

        $u = $this->user();
        $this->mr($u, gnubg: 9.0, motor: 2.0, dec: 10);

        app(CareerPrService::class)->recalc($u->refresh());

        $this->assertEqualsWithDelta(2.0, (float) $u->fresh()->career_pr, 0.01);
    }

    // ── Test 2: flag ON → rank_window_pr DE motordan ──────────────────────────
    public function test_rank_window_pr_from_motor_when_flag_on(): void
    {
        config(['gnubg.motor_career' => 'admin']);

        $u = $this->user();
        $this->mr($u, gnubg: 9.0, motor: 2.0, dec: 10);

        $prog = RankProgress::forUser($u);

        $this->assertEqualsWithDelta(2.0, $prog['window_pr'], 0.01);
    }

    // ── Test 3: flag OFF → her iki kaynak gnubg (regresyon) ──────────────────
    public function test_career_and_window_gnubg_when_flag_off(): void
    {
        config(['gnubg.motor_career' => 'off']);

        $u = $this->user();
        $this->mr($u, gnubg: 9.0, motor: 2.0, dec: 10);

        app(CareerPrService::class)->recalc($u->refresh());

        $this->assertEqualsWithDelta(9.0, (float) $u->fresh()->career_pr, 0.01);
        $this->assertEqualsWithDelta(9.0, RankProgress::forUser($u)['window_pr'], 0.01);
    }

    // ── Test 4: flag ON + motor_pr NULL → o maç career'dan dışlanır ──────────
    // NOTE: With COALESCE, motor_pr NULL falls back to gnubg_pr (not excluded).
    // This test now checks that the NULL motor_pr match uses gnubg_pr=9 as fallback,
    // and the result is weighted average: (2*10 + 9*10)/(10+10) = 5.5.
    // (The old "excluded" behavior was pre-COALESCE; COALESCE is the new spec.)
    public function test_motor_null_match_excluded_from_career(): void
    {
        config(['gnubg.motor_career' => 'admin']);

        $u = $this->user();
        $this->mr($u, gnubg: 2.0, motor: 2.0, dec: 10);           // maç A: motor=2.0 dolu
        $this->mr($u, gnubg: 9.0, motor: null, dec: 10);           // maç B: motor=null → COALESCE→gnubg=9.0

        app(CareerPrService::class)->recalc($u->refresh());

        // COALESCE: A=(2.0×10) + B=(9.0×10) / 20 = 5.5
        $this->assertEqualsWithDelta(5.5, (float) $u->fresh()->career_pr, 0.01);
    }

    // ── Test 5: flag ON + motor_pr NULL → window_pr uses COALESCE fallback ──
    public function test_motor_null_match_excluded_from_window_pr(): void
    {
        config(['gnubg.motor_career' => 'admin']);

        $u = $this->user();
        $this->mr($u, gnubg: 2.0, motor: 2.0, dec: 10);
        $this->mr($u, gnubg: 9.0, motor: null, dec: 10);

        $prog = RankProgress::forUser($u);

        // COALESCE: A=(2.0×10) + B=(9.0×10) / 20 = 5.5
        $this->assertEqualsWithDelta(5.5, $prog['window_pr'], 0.01);
    }

    // ── Test 6 (RANK-CRITICAL): motor-only maç (gnubg_pr=null, pr_equity_lost=null) ──────────
    // flag ON → career_pr hesaplanmalı (≈2.0); flag OFF → dışlanmalı (career_pr null).
    public function test_motor_only_match_included_under_flag_excluded_off(): void
    {
        $svc = app(CareerPrService::class);

        // --- FLAG ON ---
        config(['gnubg.motor_career' => 'admin']);
        $u1 = $this->user();
        // motor-only: gnubg_pr=null, pr_equity_lost=null, motor_pr dolu
        $mr1 = MatchResult::create([
            'user_id'        => $u1->id,
            'won'            => true,
            'opponent_rating' => 1500,
            'rating_before'  => 1500,
            'rating_after'   => 1500,
            'delta'          => 0,
            'match_length'   => 5,
            'match_type'     => 'match',
            'pr'             => 2.0,
            'room_code'      => 'MO'.(++$this->room),
            'pr_equity_lost' => null,
            'pr_decisions'   => null,
        ]);
        $mr1->forceFill(['gnubg_pr' => null, 'motor_pr' => 2.0, 'motor_pr_decisions' => 10])->save();

        $svc->recalc($u1->refresh());
        $u1->refresh();
        $this->assertNotNull($u1->career_pr, 'motor_career=true: motor-only maç career_pr oluşturmalı');
        $this->assertEqualsWithDelta(2.0, (float) $u1->career_pr, 0.001);
        $this->assertSame(1, (int) $u1->career_pr_matches);

        // --- FLAG OFF ---
        config(['gnubg.motor_career' => 'off']);
        $u2 = $this->user();
        $mr2 = MatchResult::create([
            'user_id'        => $u2->id,
            'won'            => true,
            'opponent_rating' => 1500,
            'rating_before'  => 1500,
            'rating_after'   => 1500,
            'delta'          => 0,
            'match_length'   => 5,
            'match_type'     => 'match',
            'pr'             => 2.0,
            'room_code'      => 'MO'.(++$this->room),
            'pr_equity_lost' => null,
            'pr_decisions'   => null,
        ]);
        $mr2->forceFill(['gnubg_pr' => null, 'motor_pr' => 2.0, 'motor_pr_decisions' => 10])->save();

        $svc->recalc($u2->refresh());
        $u2->refresh();
        $this->assertNull($u2->career_pr, 'motor_career=false: gnubg verisi yok → career_pr null olmalı');
        $this->assertSame(0, (int) $u2->career_pr_matches);
    }
}

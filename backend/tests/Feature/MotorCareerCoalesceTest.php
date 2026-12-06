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
 * Task 2: motor_career COALESCE(motor_pr, gnubg_pr) — per-match fallback.
 *
 * Senaryolar:
 *   1. off  → gnubg_pr (regresyon, bit-identical to old path).
 *   2. admin + mixed: match A motor_pr=2/dec=20, match B motor_pr=null gnubg_pr=8/dec=20
 *      → career = (2*20 + 8*20)/40 = 5.0.
 *   3. CRITICAL: admin + user has NO motor_pr at all → career == 'off' result bit-for-bit.
 */
class MotorCareerCoalesceTest extends TestCase
{
    use RefreshDatabase;

    private int $room = 0;

    private function user(): User
    {
        return User::create([
            'first_name' => 'T', 'last_name' => 'T', 'country' => '',
            'nickname'   => 'tc'.uniqid(), 'email' => uniqid().'@ex.com', 'password' => bcrypt('x'),
        ]);
    }

    /**
     * Create a MatchResult with both gnubg_pr and optional motor_pr.
     * dec must be >= AnalysisOrchestrator::MIN_PR_DECISIONS (=10).
     */
    private function mr(User $u, float $gnubg, ?float $motor, int $dec = 20): MatchResult
    {
        $mr = MatchResult::create([
            'user_id'         => $u->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1500,
            'delta'           => 0,
            'match_length'    => 5,
            'match_type'      => 'match',
            'pr'              => $gnubg,
            'room_code'       => 'RC'.(++$this->room),
            'pr_equity_lost'  => $gnubg * $dec / CareerPrService::SCALE,
            'pr_decisions'    => $dec,
        ]);
        $mr->forceFill([
            'gnubg_pr'           => $gnubg,
            'motor_pr'           => $motor,
            'motor_pr_decisions' => $motor !== null ? $dec : null,
        ])->save();

        return $mr;
    }

    /**
     * Create a review-only row: gnubg_pr=NULL, pr_equity_lost SET (eligible via OR).
     * This row is eligible via eligibleMatches() off-path OR condition but gnubg_pr is NULL.
     */
    private function mrReviewOnly(User $u, float $equityLost, int $dec = 20): MatchResult
    {
        $mr = MatchResult::create([
            'user_id'         => $u->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1500,
            'delta'           => 0,
            'match_length'    => 5,
            'match_type'      => 'match',
            'pr'              => null,
            'room_code'       => 'RC'.(++$this->room),
            'pr_equity_lost'  => $equityLost,
            'pr_decisions'    => $dec,
        ]);
        // gnubg_pr=NULL, motor_pr=NULL — review-only row eligible via pr_equity_lost
        $mr->forceFill([
            'gnubg_pr'           => null,
            'motor_pr'           => null,
            'motor_pr_decisions' => null,
        ])->save();

        return $mr;
    }

    // ── Test 1: off → gnubg career (regression) ──────────────────────────────
    public function test_off_career_uses_gnubg(): void
    {
        config(['gnubg.motor_career' => 'off']);

        $u = $this->user();
        $this->mr($u, gnubg: 6.0, motor: 2.0, dec: 20);

        app(CareerPrService::class)->recalc($u->refresh());

        $this->assertEqualsWithDelta(6.0, (float) $u->fresh()->career_pr, 0.001);
        $this->assertEqualsWithDelta(6.0, (float) RankProgress::forUser($u)['window_pr'], 0.001);
    }

    // ── Test 2: admin + mixed — COALESCE per-match ────────────────────────────
    // Match A: motor_pr=2 / motor_pr_decisions=20
    // Match B: motor_pr=null, gnubg_pr=8 / pr_decisions=20
    // Expected career = (2*20 + 8*20) / (20+20) = 5.0
    public function test_admin_career_coalesces_per_match(): void
    {
        config(['gnubg.motor_career' => 'admin']);

        $u = $this->user();
        $this->mr($u, gnubg: 2.0, motor: 2.0, dec: 20); // match A: motor_pr=2
        $this->mr($u, gnubg: 8.0, motor: null, dec: 20); // match B: motor_pr=null → falls back to gnubg_pr=8

        app(CareerPrService::class)->recalc($u->refresh());

        $this->assertEqualsWithDelta(5.0, (float) $u->fresh()->career_pr, 0.001,
            'COALESCE: motor A=2.0 + gnubg B=8.0 → (2*20+8*20)/40 = 5.0');
        $this->assertEqualsWithDelta(5.0, (float) RankProgress::forUser($u)['window_pr'], 0.001,
            'RankProgress must also coalesce per-match');
    }

    // ── Test 3 (CRITICAL): admin + user has NO motor_pr at all → bit-identical to 'off' ──
    // Non-admin invariant: a user whose matches all have motor_pr=null must get
    // exactly the same career_pr as if motor_career='off'.
    public function test_admin_no_motor_pr_equals_gnubg(): void
    {
        $u = $this->user();
        // matches with motor_pr=null (simulates non-admin user)
        $this->mr($u, gnubg: 7.0, motor: null, dec: 20);
        $this->mr($u, gnubg: 3.0, motor: null, dec: 20);
        // expected gnubg career = (7*20 + 3*20)/(20+20) = 5.0

        // compute with 'off'
        config(['gnubg.motor_career' => 'off']);
        app(CareerPrService::class)->recalc($u->refresh());
        $careerOff = (float) $u->fresh()->career_pr;
        $windowOff = (float) RankProgress::forUser($u)['window_pr'];

        // compute with 'admin'
        config(['gnubg.motor_career' => 'admin']);
        app(CareerPrService::class)->recalc($u->refresh());
        $careerAdmin = (float) $u->fresh()->career_pr;
        $windowAdmin = (float) RankProgress::forUser($u)['window_pr'];

        $this->assertEqualsWithDelta($careerOff, $careerAdmin, 0.0001,
            'Non-admin invariant: career_pr with admin=COALESCE must equal off=gnubg when motor_pr is always null');
        $this->assertEqualsWithDelta($windowOff, $windowAdmin, 0.0001,
            'Non-admin invariant: window_pr with admin=COALESCE must equal off=gnubg when motor_pr is always null');
        $this->assertEqualsWithDelta(5.0, $careerOff, 0.001);
    }

    // ── Test 4 (REGRESSION — off path dilution): review-only row (gnubg_pr=NULL, pr_equity_lost SET)
    // must be EXCLUDED from the Σ-sum on the off path.
    // Row A: gnubg_pr=4.0, pr_decisions=20 → should be the ONLY row in SUM.
    // Row B: gnubg_pr=NULL, pr_equity_lost set, pr_decisions=20 → eligible via OR but gnubg_pr IS NULL.
    // Expected: career_pr == 4.0, matches == 1 (not 2).
    // Without the guard: career_pr = SUM(NULL*20 + 4*20)/SUM(20+20) = 80/40 = 2.0 (DILUTED).
    public function test_off_review_only_row_excluded_from_sum(): void
    {
        config(['gnubg.motor_career' => 'off']);

        $u = $this->user();
        $this->mr($u, gnubg: 4.0, motor: null, dec: 20);                  // Row A: gnubg_pr=4.0
        $this->mrReviewOnly($u, equityLost: 4.0 * 20 / CareerPrService::SCALE, dec: 20); // Row B: gnubg_pr=NULL

        app(CareerPrService::class)->recalc($u->refresh());
        $fresh = $u->fresh();

        $this->assertEqualsWithDelta(4.0, (float) $fresh->career_pr, 0.001,
            'off: review-only row (gnubg_pr=NULL) must be excluded from SUM — career_pr must be 4.0 not 2.0');
        $this->assertSame(1, (int) $fresh->career_pr_matches,
            'off: only 1 match (the gnubg one) should count');
        $this->assertEqualsWithDelta(4.0, (float) RankProgress::forUser($u)['window_pr'], 0.001,
            'RankProgress off path must also exclude gnubg_pr=NULL rows');
    }

    // ── Test 5 (REGRESSION — admin path desync): admin + zero motor_pr user + review-only row.
    // Row A: gnubg_pr=4.0, motor_pr=NULL, pr_decisions=20 → COALESCE=4.0.
    // Row B: gnubg_pr=NULL, motor_pr=NULL, pr_equity_lost set → COALESCE IS NULL → must be excluded.
    // Expected: career_pr == 4.0 (admin == off; no desync).
    public function test_admin_review_only_row_excluded_from_sum(): void
    {
        $u = $this->user();
        $this->mr($u, gnubg: 4.0, motor: null, dec: 20);                  // Row A: COALESCE=gnubg=4.0
        $this->mrReviewOnly($u, equityLost: 4.0 * 20 / CareerPrService::SCALE, dec: 20); // Row B: COALESCE IS NULL

        config(['gnubg.motor_career' => 'off']);
        app(CareerPrService::class)->recalc($u->refresh());
        $careerOff = (float) $u->fresh()->career_pr;
        $matchesOff = (int) $u->fresh()->career_pr_matches;

        config(['gnubg.motor_career' => 'admin']);
        app(CareerPrService::class)->recalc($u->refresh());
        $careerAdmin = (float) $u->fresh()->career_pr;
        $matchesAdmin = (int) $u->fresh()->career_pr_matches;

        $this->assertEqualsWithDelta(4.0, $careerOff, 0.001,
            'off: review-only row excluded → career_pr=4.0');
        $this->assertEqualsWithDelta(4.0, $careerAdmin, 0.001,
            'admin: COALESCE IS NULL row excluded → career_pr=4.0 (no desync with off)');
        $this->assertSame($matchesOff, $matchesAdmin,
            'match count must be identical for off vs admin when motor_pr is always null');
        $this->assertEqualsWithDelta(4.0, (float) RankProgress::forUser($u)['window_pr'], 0.001,
            'RankProgress admin path must also exclude COALESCE-null rows');
    }
}

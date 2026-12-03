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
     * dec must be >= AnalysisOrchestrator::MIN_PR_DECISIONS (=6).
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
}

<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use App\Support\PrRatingBonus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 1 TDD: motor_rating string config + PrRatingBonus'ta COALESCE(motor_pr, gnubg_pr).
 *
 * Kritik değişmez: motor_rating='admin' + motor_pr NULL (non-admin satır) → gnubg_pr'a düşer
 * ve bonus YAZILIR (non-admin oyuncuların ×2 ödülü KESİLMEMELİ).
 */
class MotorRatingCoalesceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $nick, int $rating): User
    {
        $u = User::create([
            'first_name' => $nick, 'last_name' => 'T', 'country' => '',
            'nickname' => $nick, 'email' => $nick.'@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $u->forceFill(['rating' => $rating])->save();

        return $u;
    }

    /** Two-row room with both gnubg_pr and motor_pr settable. */
    private function room(
        string $code,
        User $w,
        User $l,
        int $delta,
        ?float $winnerGnubg,
        ?float $loserGnubg,
        ?float $winnerMotor = null,
        ?float $loserMotor = null,
    ): array {
        $rowW = MatchResult::create([
            'user_id' => $w->id, 'won' => true, 'rated' => true, 'room_code' => $code,
            'opponent_rating' => $l->rating, 'opponent_user_id' => $l->id,
            'rating_before' => $w->rating - $delta, 'rating_after' => $w->rating, 'delta' => $delta,
            'match_length' => 3, 'coins_after' => 0,
        ]);
        $rowL = MatchResult::create([
            'user_id' => $l->id, 'won' => false, 'rated' => true, 'room_code' => $code,
            'opponent_rating' => $w->rating, 'opponent_user_id' => $w->id,
            'rating_before' => $l->rating + $delta, 'rating_after' => $l->rating, 'delta' => -$delta,
            'match_length' => 3, 'coins_after' => 0,
        ]);
        MatchResult::where('id', $rowW->id)->update(['gnubg_pr' => $winnerGnubg, 'motor_pr' => $winnerMotor]);
        MatchResult::where('id', $rowL->id)->update(['gnubg_pr' => $loserGnubg, 'motor_pr' => $loserMotor]);

        return [$rowW->id, $rowL->id];
    }

    /**
     * motor_rating='off' → kaynak gnubg_pr; motor_pr dolu olsa da yok sayılır.
     * gnubg: winner=3 < loser=5 → uygun (bonus yazılır).
     * motor: winner=9 > loser=1 → motor kaynağı olsaydı UYGUN DEĞİLDİ (bonus YOK).
     * Ayırt edici senaryo: iki kaynak ZIT sonuç verir → 'off' hangi kaynağı kullandığını kanıtlar.
     */
    public function test_off_uses_gnubg_pr(): void
    {
        config(['gnubg.motor_rating' => 'off']);

        $w = $this->user('cw1', 1520);
        $l = $this->user('cl1', 1480);
        [$wid] = $this->room('CR1', $w, $l, 20,
            winnerGnubg: 3.0, loserGnubg: 5.0,   // gnubg: winner DAHA İYİ → uygun
            winnerMotor: 9.0, loserMotor: 1.0,    // motor: winner DAHA KÖTÜ → uygun DEĞİL
        );

        PrRatingBonus::apply('CR1');

        // gnubg kaynağı: 3<5 → uygun → bonus=20 (motor kaynağı olsaydı 9>1 → uygun değil → 0 olurdu)
        $this->assertSame(20, (int) MatchResult::find($wid)->pr_rating_bonus);
        $this->assertSame(1540, (int) $w->fresh()->rating);
    }

    /**
     * motor_rating='admin' + motor_pr dolu → motor_pr is source (not gnubg_pr).
     * winner gnubg_pr=5 > loser gnubg_pr=1 → gnubg would be INELIGIBLE.
     * winner motor_pr=1 < loser motor_pr=9 → motor is ELIGIBLE.
     * Result proves motor source was used (bonus granted despite gnubg ineligibility).
     */
    public function test_admin_with_motor_pr_uses_motor(): void
    {
        config(['gnubg.motor_rating' => 'admin']);

        $w = $this->user('cw2', 1520);
        $l = $this->user('cl2', 1480);
        [$wid] = $this->room('CR2', $w, $l, 20,
            winnerGnubg: 5.0, loserGnubg: 1.0,   // gnubg: winner WORSE → ineligible
            winnerMotor: 1.0, loserMotor: 9.0,    // motor: winner better → eligible
        );

        PrRatingBonus::apply('CR2');

        // motor source: 1<9 → eligible → bonus=20 (proves motor was used)
        $this->assertSame(20, (int) MatchResult::find($wid)->pr_rating_bonus);
        $this->assertSame(1540, (int) $w->fresh()->rating);
    }

    /**
     * KRITIK: motor_rating='admin' + motor_pr NULL (non-admin match) → COALESCE falls to gnubg_pr.
     * Bonus MUST still be computed — non-admin invariant: ×2 bonus is NOT cut.
     * winner motor_pr=null gnubg_pr=3 < loser motor_pr=null gnubg_pr=5 → eligible via gnubg fallback.
     */
    public function test_admin_with_null_motor_pr_falls_to_gnubg(): void
    {
        config(['gnubg.motor_rating' => 'admin']);

        $w = $this->user('cw3', 1520);
        $l = $this->user('cl3', 1480);
        [$wid] = $this->room('CR3', $w, $l, 20,
            winnerGnubg: 3.0, loserGnubg: 5.0,   // gnubg: winner better → eligible (fallback)
            winnerMotor: null, loserMotor: null,   // motor_pr NULL → COALESCE to gnubg
        );

        PrRatingBonus::apply('CR3');

        // COALESCE: motor_pr NULL → gnubg_pr 3<5 → eligible → bonus WRITTEN (not cut)
        $this->assertSame(20, (int) MatchResult::find($wid)->pr_rating_bonus);
        $this->assertSame(1540, (int) $w->fresh()->rating);
    }
}

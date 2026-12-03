<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use App\Support\PrRatingBonus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * motor_rating bayrağı: PrRatingBonus'un motor_pr kaynağına geçişi + MotorShadowPrJob tetiklemesi.
 * Bayrak off → byte-identical to current (gnubg_pr kaynak). Mevcut PrRatingBonusTest regresyonsuz kalır.
 */
class MotorRatingBonusTest extends TestCase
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

    /**
     * İki-satırlı online oda; hem gnubg_pr hem motor_pr ayrı ayrı set edilebilir.
     * Returns [winnerRowId, loserRowId].
     */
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
     * Bayrak ON: eligibility motor_pr'dan belirlenir.
     * winner motor_pr=2.0 < loser motor_pr=5.0 → ELIGIBLE (motor'a göre kazanan daha iyi).
     * winner gnubg_pr=9.0 > loser gnubg_pr=1.0 → gnubg'ye göre eligible DEĞİL.
     * Son maç (hasLater yok) → canlı bonus uygulanır.
     */
    public function test_bonus_uses_motor_pr_when_flag_on(): void
    {
        config(['gnubg.motor_rating' => 'admin']);

        $w = $this->user('mw1', 1520);
        $l = $this->user('ml1', 1480);
        [$wid] = $this->room('MR1', $w, $l, 20,
            winnerGnubg: 9.0, loserGnubg: 1.0,  // gnubg'ye göre ELIGIBLE DEĞİL
            winnerMotor: 2.0, loserMotor: 5.0,   // motor'a göre ELIGIBLE
        );

        PrRatingBonus::apply('MR1');

        // Motor'a göre eligible → bonus=delta=20
        $this->assertSame(20, (int) MatchResult::find($wid)->pr_rating_bonus);
        // Canlı rating +20 uygulandı
        $this->assertSame(1540, (int) $w->fresh()->rating);
    }

    /**
     * Bayrak OFF: gnubg_pr kaynağı (aynı kurulumda kazanan gnubg 9.0 > kaybeden 1.0 → bonus YOK).
     */
    public function test_bonus_uses_gnubg_pr_when_flag_off(): void
    {
        config(['gnubg.motor_rating' => 'off']);

        $w = $this->user('mw2', 1520);
        $l = $this->user('ml2', 1480);
        [$wid] = $this->room('MR2', $w, $l, 20,
            winnerGnubg: 9.0, loserGnubg: 1.0,  // gnubg'ye göre ELIGIBLE DEĞİL
            winnerMotor: 2.0, loserMotor: 5.0,   // motor'a göre eligible, ama bayrak off
        );

        PrRatingBonus::apply('MR2');

        // gnubg'ye göre eligible değil → bonus=0
        $this->assertSame(0, (int) MatchResult::find($wid)->pr_rating_bonus);
        // Canlı rating değişmedi
        $this->assertSame(1520, (int) $w->fresh()->rating);
    }

    /**
     * Bayrak ON + winner motor_pr NULL → COALESCE gnubg_pr'a düşer, bonus yazılır.
     * (Non-admin maç: motor_pr yok ama gnubg_pr var → ×2 bonus KESILMEZ.)
     * Önceki davranış (NULL bekleme) COALESCE ile değişti: gnubg fallback var.
     */
    public function test_coalesce_to_gnubg_when_motor_pr_null_under_flag(): void
    {
        config(['gnubg.motor_rating' => 'admin']);

        $w = $this->user('mw3', 1520);
        $l = $this->user('ml3', 1480);
        [$wid] = $this->room('MR3', $w, $l, 20,
            winnerGnubg: 2.0, loserGnubg: 5.0,  // gnubg dolu → COALESCE fallback
            winnerMotor: null, loserMotor: null,  // motor_pr NULL → gnubg'ye düşer
        );

        PrRatingBonus::apply('MR3');

        // COALESCE: motor_pr NULL → gnubg_pr 2<5 → eligible → bonus YAZILDI (kesilmedi)
        $this->assertSame(20, (int) MatchResult::find($wid)->pr_rating_bonus);
        $this->assertSame(1540, (int) $w->fresh()->rating);
    }

    /**
     * ATOMİK CLAIM yarış testi: pr_rating_bonus zaten set edilmişse (concurrent job önce claim etti)
     * ikinci apply() çağrısı users.rating'e DOKUNMAMALIDIR (çifte-bonus yarışı kapanır).
     * AnalyzeMatchSnowieJob + MotorShadowPrJob eş zamanlı çağırınca yalnız biri canlı rating'i artırır.
     */
    public function test_second_apply_after_claim_does_not_double_apply(): void
    {
        config(['gnubg.motor_rating' => 'admin']);

        $w = $this->user('mw5', 1520);
        $l = $this->user('ml5', 1480);
        [$wid] = $this->room('MR5', $w, $l, 20,
            winnerGnubg: 2.0, loserGnubg: 5.0,
            winnerMotor: 2.0, loserMotor: 5.0,
        );

        // Concurrent job zaten claim etti: pr_rating_bonus=20, rating 1540'a taşındı.
        MatchResult::where('id', $wid)->update(['pr_rating_bonus' => 20]);
        $w->forceFill(['rating' => 1540])->save();

        // İkinci job (ya da aynı job'ın yeniden tetiklenmesi) apply'ı çağırır.
        PrRatingBonus::apply('MR5');

        // Canlı rating DOKUNULMADI (1540'ta kalmalı, 1560 DEĞİL).
        $this->assertSame(1540, (int) $w->fresh()->rating);
        // pr_rating_bonus da değişmedi.
        $this->assertSame(20, (int) MatchResult::find($wid)->pr_rating_bonus);
    }

    /**
     * $hasLater guard bayrak ON'da korunur:
     * winner motor eligible, AMA winner'dan sonra puanlı maç var →
     * canlı rating DOKUNULMAZ, yalnız pr_rating_bonus işaretlenir (rozet).
     */
    public function test_haslater_guard_under_flag(): void
    {
        config(['gnubg.motor_rating' => 'admin']);

        $w = $this->user('mw4', 1510); // zincir sonu: sonraki maçtan gelen değer
        $l = $this->user('ml4', 1480);
        [$wid] = $this->room('MR4', $w, $l, 20,
            winnerGnubg: 9.0, loserGnubg: 1.0,
            winnerMotor: 2.0, loserMotor: 5.0,  // motor eligible
        );

        // Sonraki puanlı maç (winner bu maçtan SONRA ID'li bir maç oynadı → $hasLater=true)
        MatchResult::create([
            'user_id' => $w->id, 'won' => false, 'rated' => true, 'room_code' => 'MR4B',
            'opponent_rating' => 1480, 'opponent_user_id' => $l->id,
            'rating_before' => 1520, 'rating_after' => 1510, 'delta' => -10,
            'match_length' => 3, 'coins_after' => 0, 'gnubg_pr' => 6.0,
        ]);

        $origRating = (int) $w->fresh()->rating; // 1510

        PrRatingBonus::apply('MR4');

        // Canlı rating DOKUNULMADI (hasLater guard koruyor)
        $this->assertSame($origRating, (int) $w->fresh()->rating);
        // ×2 rozeti işaretlendi (bonus=delta=20, >0)
        $this->assertGreaterThan(0, (int) MatchResult::find($wid)->pr_rating_bonus);
    }
}

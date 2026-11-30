<?php

namespace Tests\Feature;

use App\Support\MatSerializer;
use RuntimeException;
use Tests\TestCase;

/**
 * MatSerializer DOĞRULAMA/DURDURMA kalkanı (ÖmerDOĞAN_NeuralAI .mat regresyonu 2026-09-13):
 *  - gamePointsWon = cubeValue × winMultiplier; İMKÂNSIZ puan (ör. 7-puanlık maçta küpsüz "8")
 *    ASLA yazılmaz -> [1,3] çarpana kırpılır.
 *  - XG (kullanıcı indirmesi): SON-OLMAYAN bir oyun sonuçsuzsa (previousGame.result=null) export
 *    DURUR (RuntimeException). gnubg (luck) yolu TOLERE eder (byte-identity + tarihsel davranış).
 */
class MatSerializerGuardTest extends TestCase
{
    /** Tek hamlelik basit bir oyun modeli (acts çiftlenmiş). */
    private function game(string $winner, int $points, int $cube = 1): array
    {
        return [
            'acts' => [['kind' => 'move', 'player' => 'white', 'dice' => [3, 1], 'notation' => '8/5 6/5']],
            'outcome' => ['winner' => $winner, 'points' => $points, 'cube' => $cube],
        ];
    }

    public function test_impossible_points_are_clamped_never_written(): void
    {
        // 7-puanlık maç, küp 1, points=8 (İMKÂNSIZ: cube×winType değil). Çarpan 8 -> 3'e kırpılır.
        $mat = MatSerializer::render([$this->game('white', 8, 1)], ['dialect' => 'xg', 'matchLength' => 7]);

        $this->assertStringNotContainsString('Wins 8 point', $mat);
        $this->assertStringContainsString('Wins 3 point', $mat); // max geçerli çarpan (backgammon)
    }

    public function test_valid_points_are_preserved(): void
    {
        // Küp 2 × gammon(2) = 4 -> geçerli, aynen yazılır.
        $mat = MatSerializer::render([$this->game('white', 4, 2)], ['dialect' => 'xg', 'matchLength' => 7]);
        $this->assertStringContainsString('Wins 4 point', $mat);
    }

    public function test_xg_halts_when_non_last_game_has_no_result(): void
    {
        $games = [
            ['acts' => [['kind' => 'move', 'player' => 'white', 'dice' => [3, 1], 'notation' => '8/5 6/5']], 'outcome' => null],
            $this->game('black', 1, 1),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Game 1 sonuçsuz/u');
        MatSerializer::render($games, ['dialect' => 'xg', 'matchLength' => 5]);
    }

    public function test_xg_last_game_null_result_is_tolerated(): void
    {
        // SON oyun sonuçsuz olabilir (maç henüz bitmemiş) -> hata YOK, sonuç satırı yazılmaz.
        $games = [
            $this->game('white', 1, 1),
            ['acts' => [['kind' => 'move', 'player' => 'black', 'dice' => [3, 1], 'notation' => '8/5 6/5']], 'outcome' => null],
        ];
        $mat = MatSerializer::render($games, ['dialect' => 'xg', 'matchLength' => 5]);

        $this->assertStringContainsString(' Game 2', $mat); // ikinci oyun yine yazılır
        $this->assertSame(1, substr_count($mat, 'Wins ')); // yalnız 1. oyunun sonucu
    }

    public function test_gnubg_tolerates_non_last_null_result(): void
    {
        // gnubg (luck) yolu ara oyunda sonuç bulamayabilir (analiz logu zorunlu hamleyi atlar);
        // ATMAZ, sessizce satırı geçer.
        $games = [
            ['acts' => [['kind' => 'move', 'player' => 'white', 'dice' => [3, 1], 'notation' => '8/5 6/5']], 'outcome' => null],
            $this->game('black', 1, 1),
        ];
        $mat = MatSerializer::render($games, ['dialect' => 'gnubg', 'matchLength' => 5]);
        $this->assertStringContainsString('Wins 1 point', $mat); // 2. oyun sonucu yazıldı, hata yok
    }

    // ===== Money-session (bahisli, canlı küp) — gnubg'ye "0 point match" ver, gammon say =====

    public function test_money_session_header_and_gammon_counted(): void
    {
        // Money: gammon (points=2, cube=1) SAYILIR + başlık "0 point match" (gnubg küpü canlı tutar).
        $mat = MatSerializer::render([$this->game('white', 2, 1)], ['dialect' => 'gnubg', 'matchLength' => 1, 'isMoney' => true]);
        $this->assertStringContainsString('0 point match', $mat);
        $this->assertStringContainsString('Wins 2 point', $mat); // gammon sayıldı (1'e KIRPILMADI)
    }

    public function test_one_point_match_strips_gammon_but_money_does_not(): void
    {
        // AYNI gammon ama money DEĞİL, 1-puanlık match: gammon SAYILMAZ -> "Wins 1 point".
        $mat = MatSerializer::render([$this->game('white', 2, 1)], ['dialect' => 'gnubg', 'matchLength' => 1]);
        $this->assertStringContainsString('1 point match', $mat);
        $this->assertStringNotContainsString('Wins 2 point', $mat);
    }

    public function test_money_has_no_match_end_marker(): void
    {
        // Money sınırsız -> xg "and the match" ASLA yazılmaz (skorla bitmez).
        $mat = MatSerializer::render([$this->game('white', 3, 1)], ['dialect' => 'xg', 'matchLength' => 1, 'isMoney' => true]);
        $this->assertStringContainsString('0 point match', $mat);
        $this->assertStringNotContainsString('and the match', $mat);
    }

    // ===== Bounded (N-puan) coin maçı: son-oyun MEŞRU overshoot'u money SANILMAMALI =====

    public function test_bounded_match_legit_overshoot_is_not_money(): void
    {
        // 5-puanlık maç. Oyun-başı skorları 0-0, 2-0, 4-0 (hepsi <5); SON oyun gammon/bg ile
        // hedefi MEŞRU aşar (4-0 -> 6-0). Çağıran maxScore(6)>matchLength(5) sezgisiyle isMoney=true
        // geçse DE games kanıtı bunu bounded gösterir -> "5 point match", "0 point match" DEĞİL.
        // (435002 maçı regresyonu: 5pt coin 2-7, .mat yanlışlıkla "0 point match" üretiyordu.)
        $games = [$this->game('white', 2, 1), $this->game('white', 2, 1), $this->game('white', 2, 1)];
        $mat = MatSerializer::render($games, ['dialect' => 'gnubg', 'matchLength' => 5, 'isMoney' => true]);
        $this->assertStringContainsString('5 point match', $mat);
        $this->assertStringNotContainsString('0 point match', $mat);
    }

    public function test_unbounded_money_session_stays_money(): void
    {
        // Gerçek money: match_length NOMİNAL (1), oyunlar hedefi AŞAN skorlarda başlar (0-0, 2-0...).
        // Oyun-başı 2 >= 1 -> bu sınırsız money oturumu; "0 point match" KORUNUR (MCX6B patlaması).
        $games = [$this->game('white', 2, 1), $this->game('white', 2, 1), $this->game('black', 2, 1)];
        $mat = MatSerializer::render($games, ['dialect' => 'gnubg', 'matchLength' => 1, 'isMoney' => true]);
        $this->assertStringContainsString('0 point match', $mat);
    }
}

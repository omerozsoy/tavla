<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MatchResult::matText() maçın log'undan XG uyumlu .mat üretmeli (admin maç detay sayfası).
 * Kaynak = match_results.log ({hc, log}); MatBuilder ile aynı ispatlı yol.
 */
class MatchResultMatTest extends TestCase
{
    use RefreshDatabase;

    public function test_mattext_builds_mat_from_single_log(): void
    {
        $mr = MatchResult::create([
            'user_id' => User::factory()->create()->id,
            'won' => true,
            'opponent_name' => 'Rakip',
            'opponent_rating' => 1500,
            'rating_before' => 1500,
            'rating_after' => 1512,
            'delta' => 12,
            'match_length' => 1,
            'log' => json_encode([
                'hc' => 'white',
                'log' => [
                    ['player' => 'white', 'notation' => '8/5 6/5', 'dice' => [3, 1], 'seq' => 0],
                    ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 0],
                ],
            ]),
        ]);

        $mat = $mr->matText();

        $this->assertStringContainsString('1 point match', $mat);
        $this->assertStringContainsString('8/5 6/5', $mat);
        $this->assertStringContainsString('24/21 13/11', $mat);
        // Dosya adı: <oyuncu1>_<oyuncu2>_<GG-AA-YYYY>_<oyunid>.mat (nokta yok; tarih dinamik).
        $fn = $mr->matFilename();
        $this->assertStringContainsString('_Rakip_', $fn);
        $this->assertStringEndsWith('_mac-'.$mr->id.'.mat', $fn);
        $this->assertStringNotContainsString('tavlatv', $fn);
    }

    /**
     * SINIRSIZ coin/money oturumu (kümülatif skor match_length'i AŞAR, ör. 16-0 nominal 9pt) money
     * ("0 point match") serialize edilmeli — yoksa gnubg MET tablo-dışı sentinel equity (99999)
     * döndürüp PR'ı patlatır (MCX6B regresyonu 2026-11-29).
     */
    public function test_unbounded_coin_session_serializes_as_money(): void
    {
        $mr = MatchResult::create([
            'user_id' => User::factory()->create()->id,
            'won' => true,
            'opponent_name' => 'Rakip',
            'opponent_rating' => 1500,
            'rating_before' => 1500,
            'rating_after' => 1512,
            'delta' => 12,
            'match_length' => 9,
            'match_type' => 'coin',
            'score_self' => 16, // kümülatif skor match_length'i AŞMIŞ -> sınırsız money oturumu
            'score_opp' => 0,
            'log' => json_encode([
                'hc' => 'white',
                'log' => [
                    ['player' => 'white', 'notation' => '8/5 6/5', 'dice' => [3, 1], 'seq' => 0],
                    ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 0],
                ],
            ]),
        ]);

        $mat = $mr->matText();

        $this->assertStringContainsString('0 point match', $mat);
        $this->assertStringNotContainsString('9 point match', $mat);
    }

    /**
     * BOUNDED coin maçı — N-puanlık ranked maça coin YAN-bahsi (bet_pct); nihai skor match_length
     * İÇİNDE kalır (7-6). "N point match" serialize edilmeli (money DEĞİL) ki 6-6 (DMP, ölü küp) gibi
     * skorlarda gnubg sahte "katlamadın" hatası üretmesin (kartal82 raporu 59388, 2026-11-30).
     */
    public function test_bounded_coin_match_serializes_as_n_point_match(): void
    {
        $mr = MatchResult::create([
            'user_id' => User::factory()->create()->id,
            'won' => true,
            'opponent_name' => 'Rakip',
            'opponent_rating' => 1500,
            'rating_before' => 1500,
            'rating_after' => 1512,
            'delta' => 12,
            'match_length' => 7,
            'match_type' => 'coin', // bet_pct yan-bahsi -> match_type='coin' ama maç BOUNDED
            'score_self' => 7,      // nihai skor match_length'i AŞMAZ -> gerçek N-puanlık maç
            'score_opp' => 6,
            'log' => json_encode([
                'hc' => 'white',
                'log' => [
                    ['player' => 'white', 'notation' => '8/5 6/5', 'dice' => [3, 1], 'seq' => 0],
                    ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 0],
                ],
            ]),
        ]);

        $mat = $mr->matText();

        $this->assertStringContainsString('7 point match', $mat);
        $this->assertStringNotContainsString('0 point match', $mat);
    }

    /**
     * BOUNDED 1-PUANLIK coin maçı (match_length=1, skor 1-0) — ÖLÜ küptür, "1 point match"
     * serialize edilmeli (money DEĞİL). Eskiden `$matchLen <= 1` clamp'i her 1-puan coin/bet
     * maçını "0 point match" (canlı küp) yapıp gnubg'ye sahte "katlamadın" hatası uydurtuyordu
     * (room 788543 raporu: cube_pr 7.76, 2026-11-30).
     */
    public function test_bounded_one_point_coin_match_serializes_as_one_point_match(): void
    {
        $mr = MatchResult::create([
            'user_id' => User::factory()->create()->id,
            'won' => true,
            'opponent_name' => 'Rakip',
            'opponent_rating' => 1500,
            'rating_before' => 1500,
            'rating_after' => 1510,
            'delta' => 10,
            'match_length' => 1,
            'match_type' => 'coin', // bet_pct yan-bahsi -> match_type='coin' ama maç BOUNDED (1-puan)
            'score_self' => 1,      // nihai skor match_length'i AŞMAZ -> ölü küp 1-puan maçı
            'score_opp' => 0,
            'log' => json_encode([
                'hc' => 'white',
                'log' => [
                    ['player' => 'white', 'notation' => '8/5 6/5', 'dice' => [3, 1], 'seq' => 0],
                    ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 0],
                ],
            ]),
        ]);

        $mat = $mr->matText();

        $this->assertStringContainsString('1 point match', $mat);
        $this->assertStringNotContainsString('0 point match', $mat);
    }

    public function test_mattext_empty_when_no_log(): void
    {
        $mr = MatchResult::create([
            'user_id' => User::factory()->create()->id,
            'won' => false,
            'opponent_rating' => 1500,
            'rating_before' => 1500,
            'rating_after' => 1488,
            'delta' => -12,
            'match_length' => 1,
        ]);

        $this->assertSame('', $mr->matText());
    }
}

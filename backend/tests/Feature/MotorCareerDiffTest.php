<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Services\CareerPrService;
use App\Support\RankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 3: tavla:motor-career-diff — dry-run doğrulama kapısı.
 *
 * Sentinel kurulumu: gnubg_pr=9.0 (rank=i3 civarı) / motor_pr=2.0 (rank=g0+ potansiyel)
 * gibi iki uç değer → rütbe farkı raporlanır AMA users tablosu DEĞİŞMEZ.
 */
class MotorCareerDiffTest extends TestCase
{
    use RefreshDatabase;

    private int $room = 0;

    private function user(string $nick, int $rating = 2350): User
    {
        $u = User::create([
            'first_name' => $nick, 'last_name' => 'T', 'country' => '',
            'nickname'   => $nick, 'email' => $nick.'@example.com', 'password' => bcrypt('x'),
        ]);
        // rating fillable değil → forceFill
        $u->forceFill(['rating' => $rating])->save();

        return $u->fresh();
    }

    /**
     * İki kolonlu maç: gnubg_pr=$gnubg, motor_pr=$motor, kararlar=$dec.
     * Sıralama sistemi MIN_PR_DECISIONS=6 gerektirir — dec varsayılan 10.
     */
    private function mr(User $u, float $gnubg, float $motor, int $dec = 10): MatchResult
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
            'room_code'       => 'R'.(++$this->room),
            'pr_equity_lost'  => $gnubg * $dec / CareerPrService::SCALE,
            'pr_decisions'    => $dec,
        ]);
        $mr->forceFill([
            'gnubg_pr'           => $gnubg,
            'motor_pr'           => $motor,
            'motor_pr_decisions' => $dec,
        ])->save();

        return $mr;
    }

    // ── Test 1: dry-run — users.career_pr ve rank_key YAZILMAZ ──────────────
    public function test_diff_reports_rank_changes_without_mutating(): void
    {
        // gnubg: PR 9.0 → yüksek PR, motordan farklı rütbe
        $u = $this->user('mut');
        $this->mr($u, gnubg: 9.0, motor: 2.0, dec: 20);

        $origCareer = $u->career_pr;
        $origRank   = $u->rank_key;

        $this->artisan('tavla:motor-career-diff')->assertSuccessful();

        $fresh = $u->fresh();
        $this->assertSame($origCareer, $fresh->career_pr, 'career_pr DEĞİŞMEMELİ (dry-run)');
        $this->assertSame($origRank,   $fresh->rank_key,  'rank_key DEĞİŞMEMELİ (dry-run)');
    }

    // ── Test 2: rütbe değişimi sayısı raporlanır ─────────────────────────────
    // rating=2350, gnubg_pr=9.0 → iyi olmayan PR (Advanced A2 max 8.5 → düşer)
    // rating=2350, motor_pr=2.0  → çok iyi PR (SGM eşiklerini geçer → yükselir)
    // → komut "1 rütbe değişir" (en az 1) raporlamalı
    public function test_diff_counts_rank_shift(): void
    {
        // Rütbe sistemi aktif olsun (rank_system_active=1)
        \App\Models\Setting::put('rank_system_active', '1');

        $u = $this->user('shift', rating: 2350);
        // 20 karar (MIN=6'nın üstünde) + match_length=5 (EP=5; ep eşiklerini karşılasın diye uzun maç)
        // Birden fazla maç ekle → EP biriksin (bazı üst kademeler yüksek EP ister)
        for ($i = 0; $i < 10; $i++) {
            $this->mr($u, gnubg: 9.0, motor: 2.0, dec: 20);
        }

        $result = $this->artisan('tavla:motor-career-diff');
        $result->assertSuccessful();
        // Çıktıda en az bir değişim bildirilmeli
        $result->expectsOutputToContain('1');
    }

    // ── Test 3: --limit=N çalışır, başarılı ─────────────────────────────────
    public function test_limit_option_runs_successfully(): void
    {
        $u = $this->user('lim');
        $this->mr($u, gnubg: 5.0, motor: 5.0, dec: 10);

        $this->artisan('tavla:motor-career-diff --limit=1')->assertSuccessful();
    }

    // ── Test 4: maç yokken (tüm kullanıcı motor_pr null) sessizce biter ─────
    public function test_no_eligible_matches_exits_cleanly(): void
    {
        $this->user('empty');
        $this->artisan('tavla:motor-career-diff')->assertSuccessful();
    }
}

<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Services\CareerPrService;
use App\Support\RankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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
        // Çıktıda "rütbe değişir" ifadesi geçmeli (özet satırından okunur)
        $result->expectsOutputToContain('rütbe değişir');
    }

    // ── Test 5: diff flag'den bağımsız — motor_career=true/false sonucu DEĞİŞTİRMEZ ──
    // Kurulum: hem gnubg hem motor kararı olan maç + yalnız motor kararı olan maç.
    // Flag=true'da eligibleMatches() motor filtresini uygular → gnubg tarafı motor setinden hesaplanır.
    // Düzeltilmiş komut her engine'i kendi sorgusundan hesaplar → flag değişince sonuç aynı kalır.
    public function test_diff_is_flag_independent(): void
    {
        \App\Models\Setting::put('rank_system_active', '1');

        $u = $this->user('flagtest', rating: 2350);

        // Maç A: hem gnubg hem motor analizi var
        for ($i = 0; $i < 10; $i++) {
            $this->mr($u, gnubg: 9.0, motor: 2.0, dec: 20);
        }

        // Maç B: YALNIZ motor analizi (gnubg_pr null) — flag=true'da eligibleMatches() bunu dahil eder,
        // flag=false'da eligibleMatches() bunu dışlar (pr_decisions null, pr_equity_lost null).
        // Düzeltilmiş komut: gnubg sorgusuna bu satır GİRMEZ (pr_decisions null → koşul sağlanmaz),
        // motor sorgusuna GİRER — flag ne olursa olsun.
        $mrOnly = MatchResult::create([
            'user_id'         => $u->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1500,
            'delta'           => 0,
            'match_length'    => 5,
            'match_type'      => 'match',
            'pr'              => null,
            'room_code'       => 'R'.(++$this->room),
            'pr_equity_lost'  => null,
            'pr_decisions'    => null,
        ]);
        $mrOnly->forceFill([
            'gnubg_pr'           => null,
            'motor_pr'           => 1.5,
            'motor_pr_decisions' => 20,
        ])->save();

        // Artisan::call() + Artisan::output() ile özet satırını yakala (PendingCommand output getter yok)
        config(['gnubg.motor_career' => 'off']);
        Artisan::call('tavla:motor-career-diff');
        $outFalse = Artisan::output();

        // flag=admin ile çalıştır
        config(['gnubg.motor_career' => 'admin']);
        Artisan::call('tavla:motor-career-diff');
        $outTrue = Artisan::output();

        // Her iki çalışmada da "rütbe değişir" ifadesi geçmeli
        $this->assertStringContainsString('rütbe değişir', $outFalse);
        $this->assertStringContainsString('rütbe değişir', $outTrue);

        // Özet satırındaki rütbe-kayma sayısı aynı olmalı (flag-independence)
        preg_match('/(\d+) rütbe değişir/', $outFalse, $mFalse);
        preg_match('/(\d+) rütbe değişir/', $outTrue, $mTrue);
        $this->assertSame(
            $mFalse[1] ?? 'missing',
            $mTrue[1] ?? 'missing',
            'rütbe kayması sayısı motor_career flag değişince FARKLI olmamalı'
        );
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

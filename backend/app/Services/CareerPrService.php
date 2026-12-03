<?php

namespace App\Services;

use App\Models\MatchResult;
use App\Models\Setting;
use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Support\PrPool;
use App\Support\RankService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Career PR (PR Sıralaması) — oyuncunun TÜM geçerli maçlarini TEK büyük analiz seti gibi
 * degerlendiren havuzlanmis PR. Match PR'larinin ortalamasi DEGILDIR:
 *
 *   career_pr = (Σ pr_equity_lost / Σ pr_decisions) × 1000
 *
 * SNOWIE/XG konvansiyonu: Aşama 1'den sonra maç pr_equity_lost = genel hata EMG, pr_decisions =
 * Snowie paydası (tüm hamle + küp kararı). gnubg "Snowie error rate" = err/dec × 1000 (XG-birebir).
 * Kariyer bunları doğrudan havuzlar -> maç Snowie'leriyle AYNI ölçek (karar-agirlikli). Dusuk daha iyi.
 * Dahil: gerçek (match_type!=ai) + insan/online (room_code dolu) + analiz edilmis (pr_decisions>=MIN).
 *
 * Performans: users tablosunda aggregate cache tutulur (career_pr, *_matches, *_decisions,
 * *_equity_lost). Yeni maç raporlaninca ilgili oyuncu icin recalc() (tek gruplu sorgu) çalisir;
 * leaderboard binlerce maçi baştan okumaz. recalcAll() ile toplu yeniden kurulabilir.
 */
class CareerPrService
{
    public const SCALE = 1000; // SNOWIE/XG ölçeği: err/dec × 1000 (gnubg "Snowie error rate" ile birebir).
    // (Aşama 2: 500 -> 1000. Maç PR'ları artık gnubg Snowie; kariyer de aynı ölçekte havuzlanır.)

    // Kariyer küp PR'ı yalnız bu kadar küp kararı birikince anlamlı (altında "—"/gizli).
    public const MIN_CAREER_CUBE_DECISIONS = 25;

    /** Career PR hesabina dahil maçlarin sorgusu (tek kaynak). */
    public function eligibleMatches(int $userId)
    {
        $motorCareer = config('gnubg.motor_career', 'off') !== 'off';

        return MatchResult::where('user_id', $userId)
            ->real()                          // yapay zeka (match_type='ai') HARIÇ
            ->whereNotNull('room_code')       // insan/online maç -> tüm bot (pvb) maçlari HARIÇ
            // MİN-KARAR KAPISI: COALESCE(motor_pr_decisions, pr_decisions) >= MIN.
            // motor_career=off → yalnız pr_decisions; motor_career!=off → COALESCE per-maç.
            ->when($motorCareer,
                fn ($q) => $q->whereRaw(
                    'COALESCE(motor_pr_decisions, pr_decisions) >= ?',
                    [AnalysisOrchestrator::MIN_PR_DECISIONS]
                ),
                fn ($q) => $q->where('pr_decisions', '>=', AnalysisOrchestrator::MIN_PR_DECISIONS)
            )
            // HAVUZ kariyer: motor_career!=off → COALESCE(motor_pr, gnubg_pr) NOT NULL.
            // motor_career=off → pr_equity_lost VEYA gnubg_pr (eski yol; değişmez).
            ->where(fn ($q) => $motorCareer
                ? $q->whereRaw('COALESCE(motor_pr, gnubg_pr) IS NOT NULL')
                : $q->whereNotNull('pr_equity_lost')->orWhereNotNull('gnubg_pr'))
            // PUANSIZ maçlar kariyer PR'a girmez.
            ->where('rated', true)
            // JETON (1 puanlık) maçlar girmez.
            ->where(fn ($q) => $q->whereNull('match_length')->orWhere('match_length', '!=', 1));
    }

    /** Bir oyuncunun aggregate Career PR degerlerini maçlarindan YENIDEN hesapla + kaydet. */
    public function recalc(User $user): void
    {
        // KARİYER PR = OTORİTER maç PR'ının KARAR-AĞIRLIKLI ortalaması:
        // Σ(pr × dec) / Σdec. motor_career!=off → per-maç COALESCE(motor_pr, gnubg_pr);
        // motor_career=off → gnubg_pr/pr_decisions (değişmez, eski yol).
        // KÜP kariyeri hep gnubg_cube_pr ağırlıklı (motor küp PR henüz üretilmiyor).
        // 'dec' MariaDB rezerve → alias 'decs'.
        $motorCareer = config('gnubg.motor_career', 'off') !== 'off';

        if ($motorCareer) {
            $prExpr  = 'COALESCE(motor_pr, gnubg_pr)';
            $decExpr = 'COALESCE(motor_pr_decisions, pr_decisions)';
        } else {
            $prExpr  = 'gnubg_pr';
            $decExpr = 'pr_decisions';
        }

        // Σ-guard: eligibleMatches uses an OR (pr_equity_lost OR gnubg_pr) on the off path,
        // so review-only rows (gnubg_pr=NULL, pr_equity_lost SET) pass the eligibility gate
        // but their gnubg_pr is NULL → SUM(NULL*dec)=0 inflates denominator, diluting career_pr.
        // Restore the guard so only rows whose ACTIVE PR source is non-null enter the sum.
        // ponytail: whereRaw vs ->whereNotNull — both are 1 clause; whereNotNull is cleaner for simple col.
        $sumQuery = $this->eligibleMatches($user->id);
        if ($motorCareer) {
            $sumQuery->whereRaw('COALESCE(motor_pr, gnubg_pr) IS NOT NULL');
        } else {
            $sumQuery->whereNotNull('gnubg_pr');
        }

        $agg = $sumQuery
            ->selectRaw(
                "COALESCE(SUM(({$prExpr}) * ({$decExpr})),0) as pr_wsum, "
                ."COALESCE(SUM({$decExpr}),0) as decs, COUNT(*) as m, "
                .'COALESCE(SUM(CASE WHEN gnubg_cube_pr IS NOT NULL THEN gnubg_cube_pr * cube_decisions ELSE 0 END),0) as cube_wsum, '
                .'COALESCE(SUM(CASE WHEN gnubg_cube_pr IS NOT NULL THEN cube_decisions ELSE 0 END),0) as cube_wtot, '
                .'COALESCE(SUM(cube_decisions),0) as cube_decs'
            )
            ->first();

        $prWsum = (float) ($agg->pr_wsum ?? 0);
        $poolDec = (int) ($agg->decs ?? 0); // pr_decisions toplamı (ağırlık)
        $m = (int) ($agg->m ?? 0);
        $cubeWsum = (float) ($agg->cube_wsum ?? 0);
        $cubeWtot = (int) ($agg->cube_wtot ?? 0);
        $cubeDec = (int) ($agg->cube_decs ?? 0);

        $pr = $poolDec > 0 ? $prWsum / $poolDec : null; // karar-ağırlıklı otoriter PR (kaynak: motor_career bayrağına bağlı motor_pr|gnubg_pr)
        $cubePr = ($cubeDec >= self::MIN_CAREER_CUBE_DECISIONS && $cubeWtot > 0) ? $cubeWsum / $cubeWtot : null;

        // $fillable kisitli -> forceFill (bkz filament-user-forcefill).
        $user->forceFill([
            'career_pr' => $pr, // YUVARLAMA YOK: UI 2dp gösterir ama sıralama tam hassasiyetle (tiebreak)
            'career_pr_matches' => $m,
            'career_pr_decisions' => $poolDec,
            'career_pr_equity_lost' => $pr !== null ? round($pr * $poolDec / self::SCALE, 4) : 0, // geri-türetilmiş (gösterim)
            'career_cube_pr' => $cubePr !== null ? round($cubePr, 2) : null,
            'career_cube_decisions' => $cubeDec,
            'career_cube_equity_lost' => $cubePr !== null ? round($cubePr * $cubeWtot / self::SCALE, 4) : 0,
        ])->save();

        // Yeni sistem AÇIKsa oyuncunun efektif rütbe önbelleğini (rank_key) tazele. KAPALIysa
        // RankService hızlıca null döner (ek sorgu yok). Analiz her tamamlandığında burada güncel kalır.
        RankService::refresh($user);
    }

    /** TÜM oyuncular icin yeniden kur (chunk -> production'da timeout/memory güvenli). Sayi döner. */
    public function recalcAll(int $chunk = 200): int
    {
        $count = 0;
        User::select(['id'])->chunkById($chunk, function ($users) use (&$count) {
            foreach ($users as $u) {
                $this->recalc($u);
                $count++;
            }
        });

        return $count;
    }

    /**
     * Eski analiz edilmis maçlarda eksik ham totalleri (pr_equity_lost/pr_decisions) log'dan doldur.
     * Yalniz log'u olan ama totali null olan satirlar. Döner: güncellenen satir sayisi.
     */
    public function backfillTotalsFromLog(int $chunk = 500): int
    {
        if (! Schema::hasColumn('match_results', 'pr_equity_lost')) {
            return 0;
        }
        $updated = 0;
        MatchResult::whereNull('pr_decisions')
            ->whereNotNull('log')
            ->select(['id', 'log', 'pr'])
            ->chunkById($chunk, function ($rows) use (&$updated) {
                foreach ($rows as $r) {
                    $t = PrPool::totalsFromLog($r->log);
                    if (! $t) {
                        continue;
                    }
                    $patch = [
                        'pr_equity_lost' => $t['loss'],
                        'pr_decisions' => $t['decisions'],
                    ];
                    if ($r->pr === null) {
                        $patch['pr'] = round(($t['loss'] / $t['decisions']) * self::SCALE, 2);
                    }
                    DB::table('match_results')->where('id', $r->id)->update($patch);
                    $updated++;
                }
            });

        return $updated;
    }

    /** PR Sıralamasi minimum esikleri (admin: Site Ayarlari). */
    public static function minMatches(): int
    {
        return Setting::int('pr_min_matches', 5);
    }

    public static function minDecisions(): int
    {
        return Setting::int('pr_min_decisions', 100);
    }
}

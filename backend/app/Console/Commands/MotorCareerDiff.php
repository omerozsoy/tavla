<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Services\CareerPrService;
use App\Support\RankDivisions;
use App\Support\RankService;
use Illuminate\Console\Command;

/**
 * DRY-RUN: her oyuncu için career/window PR'ı hem gnubg hem motor kolonlarından hesaplar,
 * rank_key'i her ikisiyle türetir, farkı raporlar. users tablosuna YAZILMAZ.
 *
 *   php artisan tavla:motor-career-diff [--limit=N]
 *
 * Çıktı: rütbe değiştiren oyuncu sayısı + |Δwindow_pr| ort/max.
 * --limit verilirse per-user tablo da basılır.
 */
class MotorCareerDiff extends Command
{
    protected $signature = 'tavla:motor-career-diff
                            {--limit= : Yalnızca ilk N kullanıcıyı işle (tablo da göster)}';

    protected $description = 'DRY-RUN: motor vs gnubg career window_pr + rütbe farkını raporlar — hiçbir şey yazmaz.';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?? 0);
        $showTable = $limit > 0;

        // Eşikler: her iki taraf için AYNI (yalnız pr farklı)
        $ratingMin = RankDivisions::thresholds();
        $prMax     = RankDivisions::prThresholds();
        $epMin     = RankDivisions::epThresholds();
        $rankActive = RankService::active();

        $svc = app(CareerPrService::class);
        $minDec = AnalysisOrchestrator::MIN_PR_DECISIONS;

        $processed  = 0;
        $rankShift  = 0;
        $absDeltas  = [];
        $tableRows  = [];

        User::query()
            ->where('is_system', false)
            ->select(['id', 'nickname', 'rating', 'career_pr', 'rank_key'])
            ->chunkById(200, function ($users) use (
                $svc, $minDec, $ratingMin, $prMax, $epMin, $rankActive,
                $limit, $showTable,
                &$processed, &$rankShift, &$absDeltas, &$tableRows
            ) {
                foreach ($users as $u) {
                    if ($limit > 0 && $processed >= $limit) {
                        return false;
                    }

                    // ── Her iki tarafı TEK sorguda hesapla ──────────────────
                    $rows = $svc->eligibleMatches($u->id)
                        ->whereNotNull('match_length')
                        ->get(['match_length', 'gnubg_pr', 'pr_decisions', 'motor_pr', 'motor_pr_decisions']);

                    // gnubg tarafı
                    $gWsum = 0.0;
                    $gWdec = 0;
                    $ep    = 0;
                    foreach ($rows as $r) {
                        $ep    += (int) $r->match_length;
                        $dec    = (int) $r->pr_decisions;
                        $pr     = $r->gnubg_pr;
                        if ($pr !== null && $dec >= $minDec) {
                            $gWsum += (float) $pr * $dec;
                            $gWdec += $dec;
                        }
                    }
                    $gWindowPr = $gWdec > 0 ? round($gWsum / $gWdec, 2) : null;

                    // motor tarafı (yalnız motor_pr dolu satırlar)
                    $mWsum = 0.0;
                    $mWdec = 0;
                    foreach ($rows as $r) {
                        $dec = (int) $r->motor_pr_decisions;
                        $pr  = $r->motor_pr;
                        if ($pr !== null && $dec >= $minDec) {
                            $mWsum += (float) $pr * $dec;
                            $mWdec += $dec;
                        }
                    }
                    $mWindowPr = $mWdec > 0 ? round($mWsum / $mWdec, 2) : null;

                    // ── Rütke türet (her iki taraf; eşikler AYNI) ───────────
                    $gRank = $rankActive
                        ? RankService::effectiveKeyFrom((int) ($u->rating ?? 1500), $gWindowPr, $ep, $ratingMin, $prMax, $epMin)
                        : null;
                    $mRank = $rankActive
                        ? RankService::effectiveKeyFrom((int) ($u->rating ?? 1500), $mWindowPr, $ep, $ratingMin, $prMax, $epMin)
                        : null;

                    $shifted = ($gRank !== $mRank);
                    if ($shifted) {
                        $rankShift++;
                    }

                    if ($gWindowPr !== null && $mWindowPr !== null) {
                        $absDeltas[] = abs($mWindowPr - $gWindowPr);
                    }

                    if ($showTable) {
                        $tableRows[] = [
                            $u->nickname ?? "#{$u->id}",
                            $gWindowPr !== null ? number_format($gWindowPr, 2) : '—',
                            $mWindowPr !== null ? number_format($mWindowPr, 2) : '—',
                            $gRank ?? 'n/a',
                            $mRank ?? 'n/a',
                            $shifted ? 'EVET' : '—',
                        ];
                    }

                    $processed++;
                }

                if ($limit > 0 && $processed >= $limit) {
                    return false;
                }
            });

        if ($showTable && ! empty($tableRows)) {
            $this->table(
                ['Oyuncu', 'gnubg_pr', 'motor_pr', 'gnubg_rank', 'motor_rank', 'Rütbe Kayması'],
                $tableRows
            );
        }

        $meanAbs = count($absDeltas) > 0 ? array_sum($absDeltas) / count($absDeltas) : 0.0;
        $maxAbs  = count($absDeltas) > 0 ? max($absDeltas) : 0.0;

        $this->line('');
        $this->info(sprintf(
            'Özet: %d oyuncu işlendi | %d rütbe değişir | ort |Δpr|=%.2f | max |Δpr|=%.2f',
            $processed,
            $rankShift,
            $meanAbs,
            $maxAbs,
        ));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\MatchResult;
use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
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

        $minDec = AnalysisOrchestrator::MIN_PR_DECISIONS;

        $processed  = 0;
        $rankShift  = 0;
        $absDeltas  = [];
        $tableRows  = [];

        User::query()
            ->where('is_system', false)
            ->select(['id', 'nickname', 'rating', 'career_pr', 'rank_key'])
            ->chunkById(200, function ($users) use (
                $minDec, $ratingMin, $prMax, $epMin, $rankActive,
                $limit, $showTable,
                &$processed, &$rankShift, &$absDeltas, &$tableRows
            ) {
                foreach ($users as $u) {
                    if ($limit > 0 && $processed >= $limit) {
                        return false;
                    }

                    // ── gnubg tarafı: BAYRAKTAN BAĞIMSIZ kendi uygunluk sorgsu ─
                    // eligibleMatches() KULLANILMAZ — o flag'e göre dal değiştirir.
                    $baseQuery = fn () => MatchResult::where('user_id', $u->id)
                        ->real()
                        ->whereNotNull('room_code')
                        ->where('rated', true)
                        ->where(fn ($q) => $q->whereNull('match_length')->orWhere('match_length', '!=', 1));

                    $gRows = $baseQuery()
                        ->where('pr_decisions', '>=', $minDec)
                        ->where(fn ($q) => $q->whereNotNull('pr_equity_lost')->orWhereNotNull('gnubg_pr'))
                        ->get(['match_length', 'gnubg_pr', 'pr_decisions']);

                    $gWsum = 0.0;
                    $gWdec = 0;
                    $gEp   = 0;
                    foreach ($gRows as $r) {
                        $gEp += (int) $r->match_length;
                        $dec  = (int) $r->pr_decisions;
                        $pr   = $r->gnubg_pr;
                        if ($pr !== null && $dec >= $minDec) {
                            $gWsum += (float) $pr * $dec;
                            $gWdec += $dec;
                        }
                    }
                    $gWindowPr = $gWdec > 0 ? round($gWsum / $gWdec, 2) : null;

                    // ── motor tarafı: BAYRAKTAN BAĞIMSIZ kendi uygunluk sorgusu ─
                    $mRows = $baseQuery()
                        ->where('motor_pr_decisions', '>=', $minDec)
                        ->whereNotNull('motor_pr')
                        ->get(['match_length', 'motor_pr', 'motor_pr_decisions']);

                    $mWsum = 0.0;
                    $mWdec = 0;
                    $mEp   = 0;
                    foreach ($mRows as $r) {
                        $mEp += (int) $r->match_length;
                        $dec  = (int) $r->motor_pr_decisions;
                        $pr   = $r->motor_pr;
                        if ($pr !== null && $dec >= $minDec) {
                            $mWsum += (float) $pr * $dec;
                            $mWdec += $dec;
                        }
                    }
                    $mWindowPr = $mWdec > 0 ? round($mWsum / $mWdec, 2) : null;

                    // ── Rütbe türet (her iki taraf; eşikler AYNI, EP kendi seti) ─
                    $gRank = $rankActive
                        ? RankService::effectiveKeyFrom((int) ($u->rating ?? 1500), $gWindowPr, $gEp, $ratingMin, $prMax, $epMin)
                        : null;
                    $mRank = $rankActive
                        ? RankService::effectiveKeyFrom((int) ($u->rating ?? 1500), $mWindowPr, $mEp, $ratingMin, $prMax, $epMin)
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

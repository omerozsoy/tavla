<?php

namespace App\Jobs;

use App\Models\MatchResult;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * SHADOW PR: Yeni TavlaTV motorunun PR'ını motor_* kolonlara yazar.
 * gnubg_pr / pr / gnubg_* / rating / career kolonlarına ASLA DOKUNULMAZ — ADD-ONLY.
 *
 * BEST-EFFORT (tries=1): motor down/başarısız -> sessizce vazgeç. AnalyzeMatchSnowieJob desenini
 * izler (room 2-satır, WithoutOverlapping, prFromReviewLog) AMA farklı kilit anahtarı (motor-shadow-room:)
 * kullanır — Snowie kilidiyle ÇAKIŞMAZ.
 */
class MotorShadowPrJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $matchResultId)
    {
        $this->onQueue('reviews');
    }

    public function middleware(): array
    {
        // AYRI kilit (Snowie'nin 'match-snowie-room:' ile ÇAKIŞMAZ).
        $room = MatchResult::where('id', $this->matchResultId)->value('room_code');
        $key = ! empty($room)
            ? 'motor-shadow-room:'.$room
            : 'motor-shadow:'.$this->matchResultId;

        return [
            (new WithoutOverlapping($key))->expireAfter(600)->dontRelease(),
        ];
    }

    public function handle(?GnuBgClient $gnubg = null): void
    {
        $gnubg = $gnubg ?? app(GnuBgClient::class);
        $bases = $gnubg->motorHeavyBases();
        if (empty($bases)) {
            return; // motor yapılandırılmamış
        }

        $mr = MatchResult::find($this->matchResultId);
        if (! $mr) {
            return;
        }

        try {
            $mat = $mr->matText();
        } catch (\Throwable $e) {
            Log::warning('motor-shadow mat-build hata (yok sayildi)', ['id' => $mr->id, 'err' => $e->getMessage()]);

            return;
        }

        if (trim((string) $mat) === '') {
            return;
        }

        $res = $gnubg->reviewMatch($mat, 2, null, null, 600, $bases);

        // Motor down / başarısız -> DOKUNMA (mevcut gnubg_pr korunur)
        if (! is_array($res) || empty($res['ok']) || empty($res['log'])) {
            return;
        }

        $log = $res['log'];
        $orchestrator = app(AnalysisOrchestrator::class);

        $rows = ! empty($mr->room_code)
            ? MatchResult::where('room_code', $mr->room_code)->get()
            : collect([$mr]);

        try {
            foreach ($rows as $row) {
                $hc = $row->analysisHc();
                if (! in_array($hc, ['white', 'black'], true)) {
                    continue;
                }

                $oppHc = $hc === 'white' ? 'black' : 'white';
                $self = $orchestrator->prFromReviewLog($log, $hc, (int) $mr->match_length, true);
                $opp = $orchestrator->prFromReviewLog($log, $oppHc, (int) $mr->match_length, true);

                $upd = [
                    'motor_pr' => $self['pr'],
                    'motor_checker_pr' => $self['checker_pr'],
                    'motor_cube_pr' => $self['cube_pr'],
                    'motor_opponent_pr' => $opp['pr'],
                    'motor_opponent_checker_pr' => $opp['checker_pr'],
                    'motor_opponent_cube_pr' => $opp['cube_pr'],
                    'motor_pr_at' => now(),
                ];

                // Task 1: motor_review önbelleği — gnubg_review'ün motor ikizi.
                if (Schema::hasColumn('match_results', 'motor_review')) {
                    $upd['motor_review']    = json_encode($res);
                    $upd['motor_review_at'] = now();
                }

                // Faz-5a Task 1: havuzlanmış karar sayısı (kariyer PR backfill için, Faz-5b tüketir).
                if (Schema::hasColumn('match_results', 'motor_pr_decisions')) {
                    $upd['motor_pr_decisions'] = $self['decisions'] ?? null;
                }

                MatchResult::where('id', $row->id)->update($upd);
            }
            // motor_rating bayrağı açıksa döngü bittikten SONRA (tüm satırlar yazıldı) bonus tetikle.
            // idempotency: AnalyzeMatchSnowieJob da apply() çağırır; pr_rating_bonus!==null guard absorbe eder.
            if (! empty($mr->room_code) && config('gnubg.motor_rating', 'off') !== 'off') {
                \App\Support\PrRatingBonus::apply((string) $mr->room_code);
            }
            Log::info('motor-shadow PR yazildi', ['id' => $mr->id, 'room' => $mr->room_code]);
        } catch (\Throwable $e) {
            Log::warning('motor-shadow PR yazimi hata (yok sayildi)', ['id' => $mr->id, 'err' => $e->getMessage()]);
        }
    }
}

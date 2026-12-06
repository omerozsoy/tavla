<?php

namespace App\Support;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Services\GnuBg\GnuBgClient;

/**
 * Motor-shadow dispatch gate.
 *
 * Kapı: motor_shadow=true + motorHeavyBases() boş değil (motor_url VEYA motor_heavy_urls dolu) + (admin_only=false VEYA maç admin içeriyor).
 * Additive: mevcut gnubg/Snowie dispatch'e DOKUNMAZ.
 */
class MotorShadow
{
    public static function dispatchIfEnabled(int $matchResultId): void
    {
        $mr = MatchResult::find($matchResultId);
        if (! $mr) {
            return;
        }

        // Motor-otoriter maçın PR'ı YALNIZ bu job'dan gelir (maç sonu ekranı bunu bekler) -> shadow
        // bayraklarından bağımsız HER ZAMAN koş.
        if (! $mr->motorAuthoritative()) {
            if (! config('gnubg.motor_shadow')) {
                return;
            }
            if (config('gnubg.motor_shadow_admin_only') && ! $mr->involvesAdmin()) {
                return;
            }
        }

        if (app(GnuBgClient::class)->motorHeavyBases() === []) {
            return;
        }

        MotorShadowPrJob::dispatch($matchResultId)->onConnection(config('queue.analysis_connection'));
    }
}

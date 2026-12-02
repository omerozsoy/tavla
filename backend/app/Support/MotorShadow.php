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
        if (! config('gnubg.motor_shadow') || app(GnuBgClient::class)->motorHeavyBases() === []) {
            return;
        }

        $mr = MatchResult::find($matchResultId);
        if (! $mr) {
            return;
        }

        if (config('gnubg.motor_shadow_admin_only') && ! $mr->involvesAdmin()) {
            return;
        }

        MotorShadowPrJob::dispatch($matchResultId)->onConnection(config('queue.analysis_connection'));
    }
}

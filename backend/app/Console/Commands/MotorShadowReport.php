<?php

namespace App\Console\Commands;

use App\Models\MatchResult;
use Illuminate\Console\Command;

/**
 * gnubg vs motor PR karşılaştırma raporu — cutover kararı girdisi.
 *
 *   php artisan tavla:motor-shadow-report
 */
class MotorShadowReport extends Command
{
    protected $signature = 'tavla:motor-shadow-report';

    protected $description = 'motor_pr ile gnubg_pr arasındaki farkı (Δ) raporlar — shadow cutover girdisi.';

    public function handle(): int
    {
        $rows = MatchResult::whereNotNull('motor_pr')
            ->whereNotNull('gnubg_pr')
            ->get(['id', 'room_code', 'gnubg_pr', 'motor_pr']);

        $count = $rows->count();

        if ($count === 0) {
            $this->info('motor_pr dolu maç bulunamadı (henüz shadow koşmadı).');

            return self::SUCCESS;
        }

        // Tablo: id | room_code | gnubg_pr | motor_pr | Δ
        $tableRows = $rows->map(fn ($r) => [
            $r->id,
            $r->room_code ?? '—',
            number_format((float) $r->gnubg_pr, 2),
            number_format((float) $r->motor_pr, 2),
            number_format((float) $r->motor_pr - (float) $r->gnubg_pr, 2),
        ])->all();

        $this->table(['id', 'room_code', 'gnubg_pr', 'motor_pr', 'Δ'], $tableRows);

        // Özet istatistikler
        $deltas = $rows->map(fn ($r) => (float) $r->motor_pr - (float) $r->gnubg_pr);
        $absDeltas = $deltas->map(fn ($d) => abs($d));
        $meanAbs = $absDeltas->avg();
        $maxAbs = $absDeltas->max();
        $meanGnubg = $rows->avg('gnubg_pr');
        $meanMotor = $rows->avg('motor_pr');

        $this->line('');
        $this->info(sprintf(
            'Özet: %d maç | ort |Δ|=%.2f | max |Δ|=%.2f | ort gnubg_pr=%.2f | ort motor_pr=%.2f',
            $count,
            $meanAbs,
            $maxAbs,
            $meanGnubg,
            $meanMotor,
        ));

        return self::SUCCESS;
    }
}

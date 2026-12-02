<?php

namespace App\Console\Commands;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Admin maçları için motor_review backfill: motor_review IS NULL olan admin maçlarına
 * MotorShadowPrJob dispatch eder. Resumable — yeniden çalıştırmak kalan null satırları seçer.
 *
 *   php artisan tavla:motor-review-backfill [--limit=N]
 */
class MotorReviewBackfill extends Command
{
    protected $signature = 'tavla:motor-review-backfill {--limit= : En fazla N maç dispatch et}';

    protected $description = 'Admin maçları için motor_review backfill (MotorShadowPrJob dispatch, resumable).';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?? 0);

        // Admin ID setini TEK sorguda çek (N+1 yok).
        $adminIds = User::where('is_admin', true)->pluck('id');

        if ($adminIds->isEmpty()) {
            $this->info('Admin kullanıcı yok; dispatch yapılmadı.');

            return self::SUCCESS;
        }

        $query = MatchResult::whereNull('motor_review')
            ->where(fn ($q) => $q
                ->whereIn('user_id', $adminIds)
                ->orWhereIn('opponent_user_id', $adminIds)
            );

        $dispatched = 0;

        $query->orderBy('id')->chunkById(200, function ($rows) use ($limit, &$dispatched) {
            foreach ($rows as $row) {
                if ($limit > 0 && $dispatched >= $limit) {
                    return false; // chunk döngüsünü durdur
                }

                MotorShadowPrJob::dispatch($row->id);
                $dispatched++;
            }

            if ($limit > 0 && $dispatched >= $limit) {
                return false; // sonraki chunk'ı getirme
            }
        });

        $this->info("$dispatched maç için MotorShadowPrJob dispatch edildi.");

        return self::SUCCESS;
    }
}

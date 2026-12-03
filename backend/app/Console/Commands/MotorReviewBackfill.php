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
    protected $signature = 'tavla:motor-review-backfill
                            {--all : Admin filtresi olmadan TÜM uygun maçlara backfill (reviews-bulk kuyruğu)}
                            {--limit= : En fazla N maç dispatch et}';

    protected $description = 'Motor_review backfill: varsayılan admin-only, --all tüm geçmiş (reviews-bulk, resumable).';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?? 0);

        if ($this->option('all')) {
            return $this->handleAll($limit);
        }

        return $this->handleAdminOnly($limit);
    }

    /** --all YOK: mevcut admin-filtreli yol (Faz-4a, değişmez). Cursor: motor_review IS NULL (--all'dan farklı: motor_pr IS NULL — kasıtlı, Faz-4a compat). */
    private function handleAdminOnly(int $limit): int
    {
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

    /**
     * --all: admin filtresi YOK — real() (NULL match_type dahil, ai hariç) + room_code dolu + motor_pr IS NULL.
     * Resumable: motor_pr IS NULL cursor.
     * reviews-bulk kuyruğu: canlı 'reviews'u BOĞMAZ.
     *
     * NOT: scopeReal() = whereNull('match_type') OR match_type!='ai' — CareerPrService::eligibleMatches ile
     * AYNI kapsam. Eski maçlarda match_type IS NULL (gerçek maç); `!= 'ai'` tek başına onları DIŞLAR
     * (SQL 3-değerli: NULL != 'ai' → UNKNOWN → satır atlanır). real() her ikisini de kapsar.
     */
    private function handleAll(int $limit): int
    {
        $query = MatchResult::real()
            ->whereNotNull('room_code')
            ->whereNull('motor_pr');

        $dispatched = 0;

        $query->orderBy('id')->chunkById(200, function ($rows) use ($limit, &$dispatched) {
            foreach ($rows as $row) {
                if ($limit > 0 && $dispatched >= $limit) {
                    return false;
                }

                MotorShadowPrJob::dispatch($row->id)->onQueue('reviews-bulk');
                $dispatched++;
            }

            if ($limit > 0 && $dispatched >= $limit) {
                return false;
            }
        });

        $this->info("$dispatched maç için MotorShadowPrJob dispatch edildi (reviews-bulk, --all).");

        return self::SUCCESS;
    }
}

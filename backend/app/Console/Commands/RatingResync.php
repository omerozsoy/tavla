<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Canlı users.rating'i EN SON puanlı maçın rating_after'ına GERİ OTURTUR (zincir = tek doğruluk).
 *
 * Kök-neden: PrRatingBonus async `$u->rating += $bonus` yapar. PR analizi backlog/heal ile GEÇ gelirse
 * (ör. 2026-11-30 13.5k reviews-bulk backfill'i), bonus oyuncunun o maçtan SONRA oynadığı maçlarca
 * taşınmış canlı rating'in üstüne eklenir -> canlı rating zincirin (son rated match_result.rating_after)
 * ÜSTÜNE ŞİŞER (TolgaGÜMÜŞOĞLU: 2491 kayıp sonrası 2537). Kod düzeltmesi (PrRatingBonus `$hasLater`
 * guard'ı) YENİ şişmeyi önler; bu komut GEÇMİŞ şişmeleri temizler.
 *
 * GÜVENLIK: drift DAİMA YUKARI yöndedir (bonus eklemeli). Bu yüzden komut YALNIZCA canlı rating >
 * zincir-sonu olan oyuncuları düzeltir (aşağı inmez) -> admin'in elle YÜKSELTTİĞİ veya tutarlı
 * oyuncuları EZMEZ. Puanlı maçı olmayan oyuncuya DOKUNMAZ. Varsayılan DRY; --apply ile yazar.
 *
 *   php artisan tavla:rating-resync                 # DRY: şişmiş oyuncuları listeler
 *   php artisan tavla:rating-resync --user=370      # tek oyuncu
 *   php artisan tavla:rating-resync --apply         # düzeltmeyi uygula
 */
class RatingResync extends Command
{
    protected $signature = 'tavla:rating-resync '
        .'{--user= : yalnızca bu user_id} '
        .'{--apply : değişiklikleri uygula (varsayılan: DRY, hiçbir şey yazmaz)}';

    protected $description = 'Şişmiş canlı rating\'i en son puanlı maçın rating_after\'ına geri oturtur (geç-bonus onarımı).';

    public function handle(): int
    {
        $userId = $this->option('user') ? (int) $this->option('user') : null;
        $apply = (bool) $this->option('apply');

        // Her oyuncunun EN SON puanlı (rated) maçının rating_after'ı = otoriter canlı rating.
        $latest = DB::table('match_results as m')
            ->join(DB::raw('(select user_id, max(id) as max_id from match_results where rated = 1 and user_id > 0 group by user_id) t'),
                fn ($j) => $j->on('m.id', '=', 't.max_id'))
            ->when($userId, fn ($q) => $q->where('m.user_id', $userId))
            ->whereNotNull('m.rating_after')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            // DRIFT yalnız YUKARI: canlı > zincir-sonu (geç-bonus şişmesi). Aşağı/eşit = dokunma.
            ->whereColumn('u.rating', '>', 'm.rating_after')
            ->orderByDesc(DB::raw('u.rating - m.rating_after'))
            ->get(['m.user_id', 'u.nickname', 'u.rating as live', 'm.rating_after as chain']);

        if ($latest->isEmpty()) {
            $this->info('Şişmiş rating bulunamadı (canlı == zincir).'.($userId ? " (user=$userId)" : ''));

            return self::SUCCESS;
        }

        $totalDrift = 0;
        foreach ($latest as $r) {
            $drift = (int) $r->live - (int) $r->chain;
            $totalDrift += $drift;
            $this->line(sprintf('user=%d %-20s canlı=%d -> zincir=%d (−%d)',
                $r->user_id, mb_substr((string) $r->nickname, 0, 20), $r->live, $r->chain, $drift));
        }
        $this->info(sprintf('%d oyuncu şişmiş, toplam drift=%d puan.', $latest->count(), $totalDrift));

        if (! $apply) {
            $this->warn('DRY-RUN: hiçbir şey yazılmadı. Uygulamak için --apply ekle.');

            return self::SUCCESS;
        }

        $fixed = 0;
        DB::transaction(function () use ($latest, &$fixed) {
            foreach ($latest as $r) {
                // Koşullu: yalnız hâlâ şişmişse (yarış emniyeti) ve tam o zincir değerine oturt.
                $n = DB::table('users')->where('id', $r->user_id)
                    ->where('rating', (int) $r->live)
                    ->update(['rating' => (int) $r->chain]);
                $fixed += $n;
            }
        });
        $this->info("Uygulandı: $fixed oyuncu rating'i zincire oturtuldu.");

        return self::SUCCESS;
    }
}

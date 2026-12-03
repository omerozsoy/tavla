<?php

namespace App\Support;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PR ×2 ÖDÜLÜ: online PUANLI maçta HEM maçı kazanan HEM de PR'ı rakibinden KESİNLİKLE düşük
 * (= daha iyi oynayan) oyuncu, kazandığı rating'in bir katı daha alır -> toplam ×2. Kaybeden
 * DEĞİŞMEZ (ödül mantığı, sıfır-toplam DEĞİL — kullanıcı direktifi 2026-11-13).
 *
 * Rating maç biter bitmez (reportRating) işlenir ama PR'lar async gelir (gnubg). İki oyuncunun da
 * otoriter PR'ını TEK geçişte AnalyzeMatchSnowieJob yazar -> bonus değerlendirmesi için TEK doğru yer
 * orasıdır (bu sınıfı oradan çağır). Idempotent: KAZANAN satırının pr_rating_bonus'u NULL ise bir kez
 * değerlendirir (0 = ödül yok, >0 = verildi); heal/backfill yeniden çağırsa bir daha dokunmaz.
 */
class PrRatingBonus
{
    public static function apply(string $roomCode): void
    {
        if ($roomCode === '' || ! Schema::hasColumn('match_results', 'pr_rating_bonus')) {
            return;
        }
        try {
            // motor_rating string config: 'off' = gnubg_pr kaynak; diğeri = COALESCE(motor_pr, gnubg_pr).
            $motorRating = config('gnubg.motor_rating', 'off') !== 'off';
            // COALESCE: motor_rating açık + motor_pr dolu → motor_pr; motor_pr NULL → gnubg_pr (non-admin fallback).
            $prOf = fn ($r) => $motorRating ? ($r->motor_pr ?? $r->gnubg_pr) : $r->gnubg_pr;

            // Yalnız iki-hesaplı online maç (pvb/misafir/tek satır -> rakip PR'ı adil kıyaslanamaz: ödül yok).
            $rows = MatchResult::where('room_code', $roomCode)
                ->where('user_id', '>', 0)
                ->get(['id', 'user_id', 'won', 'rated', 'delta', 'rating_after', 'gnubg_pr', 'motor_pr', 'pr_rating_bonus']);
            if ($rows->count() !== 2) {
                return;
            }
            $winner = $rows->firstWhere('won', true);
            $loser = $rows->firstWhere('won', false);
            if (! $winner || ! $loser) {
                return;
            }
            if ($winner->pr_rating_bonus !== null) {
                return; // zaten değerlendirildi (idempotent)
            }
            if ($prOf($winner) === null || $prOf($loser) === null) {
                return; // iki PR da hazır değil -> sonraki Snowie/motor denemesini bekle
            }

            $eligible = (bool) $winner->rated
                && (int) $winner->delta > 0
                && (float) $prOf($winner) < (float) $prOf($loser);

            $bonus = $eligible ? (int) $winner->delta : 0;

            // ATOMİK CLAIM: AnalyzeMatchSnowieJob + MotorShadowPrJob eş zamanlı çağırabilir.
            // whereNull(pr_rating_bonus)->update() DB seviyesinde serializer: yalnız 0 rows'tan
            // 1 rows'a geçen job devam eder; diğeri 0 döner ve çıkar (çifte-bonus yarışı kapanır).
            $claimed = MatchResult::where('id', $winner->id)
                ->whereNull('pr_rating_bonus')
                ->update(['pr_rating_bonus' => $bonus]);

            if ($claimed === 0) {
                return; // başka job zaten claim etti; rating'e dokunma
            }

            // Yalnız claim kazananı buraya ulaşır.
            if ($eligible && ($u = User::find($winner->user_id))) {
                // CANLI RATING'E YALNIZ GÜNCEL maça ekle. PR async gelir (gnubg); backlog/heal ile GEÇ
                // gelirse oyuncu o maçtan sonra başka maçlar oynamıştır -> canlı rating çoktan taşınmış.
                // `$u->rating += $bonus` o eski maçın ödülünü GÜNCEL (taşınmış) rating'in üstüne eklerse
                // canlı rating zincirin (son match_result.rating_after) ÜSTÜNE şişer (TolgaGÜMÜŞOĞLU:
                // 2491 kayıp sonrası 2537'ye çıktı — 2026-11-30 13.5k reviews-bulk backfill'i binlerce
                // eski galibiyete geç bonus uygulayınca). DEĞİŞMEZ: users.rating == EN SON puanlı maçın
                // rating_after'ı. O yüzden bonusu canlı rating'e yalnız bu maç oyuncunun en son puanlı
                // maçıysa uygula; değilse ×2 ödülünü (rozet + idempotency) kaydet ama canlı rating'e/
                // zincire dokunma (geç bonus zinciri bozamaz).
                $hasLater = MatchResult::where('user_id', $winner->user_id)
                    ->where('rated', true)
                    ->where('id', '>', $winner->id)
                    ->exists();

                if (! $hasLater) {
                    $u->rating = (int) $u->rating + $bonus;
                    $u->save();
                    // pr_rating_bonus claim'de zaten yazıldı; yalnız rating_after/delta güncelle.
                    MatchResult::where('id', $winner->id)->update([
                        'rating_after' => (int) $winner->rating_after + $bonus,
                        'delta' => (int) $winner->delta + $bonus,
                    ]);
                }
                // $hasLater=true: pr_rating_bonus claim'de işaretlendi (rozet); canlı zincire dokunma.

                Log::info('PR rating bonus verildi (x2)', [
                    'room' => $roomCode, 'user' => $winner->user_id, 'bonus' => $bonus,
                    'live_applied' => ! $hasLater,
                    'motor_rating' => config('gnubg.motor_rating', 'off'),
                    'winner_pr' => $prOf($winner), 'loser_pr' => $prOf($loser),
                ]);
            }
            // $eligible=false: claim zaten pr_rating_bonus=0 yazdı; başka yapacak şey yok.
        } catch (\Throwable $e) {
            Log::warning('PR rating bonus hata (yok sayildi)', ['room' => $roomCode, 'err' => $e->getMessage()]);
        }
    }
}

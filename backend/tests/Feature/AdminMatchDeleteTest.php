<?php

namespace Tests\Feature;

use App\Filament\Resources\MatchResultResource\Pages\ListMatchResults;
use App\Models\MatchResult;
use App\Models\User;
use App\Services\CareerPrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Admin "Sil" aksiyonu: maçı sil -> online maçın İKİ satırı (room_code eşli) da silinir +
 *  etkilenen İKİ oyuncunun kariyer PR'ı kalan maçlara göre yeniden hesaplanır. */
class AdminMatchDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $nick): User
    {
        return User::create([
            'first_name' => $nick, 'last_name' => 'T', 'country' => '',
            'nickname' => $nick, 'email' => $nick.'@e.com', 'password' => bcrypt('secret123'),
        ]);
    }

    private function mr(User $u, float $pr, int $dec, string $code): MatchResult
    {
        $mr = MatchResult::create([
            'user_id' => $u->id, 'won' => true,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'pr' => round($pr, 2),
            'room_code' => $code, 'pr_equity_lost' => $pr * $dec / CareerPrService::SCALE, 'pr_decisions' => $dec,
        ]);
        $mr->forceFill(['gnubg_pr' => $pr])->save();

        return $mr;
    }

    public function test_admin_delete_match_removes_both_rows_and_recalcs_pr(): void
    {
        $admin = $this->user('adm');
        $admin->forceFill(['is_admin' => true])->save();
        $svc = app(CareerPrService::class);

        $a = $this->user('pa');
        $b = $this->user('pb');
        $this->mr($a, 2.0, 100, 'KA'); // a'nın kalıcı maçı
        $this->mr($b, 2.0, 100, 'KB'); // b'nin kalıcı maçı
        // Silinecek online maç: aynı room_code iki satır (a önce oluşur -> küçük id = listede kanonik satır)
        $del = $this->mr($a, 8.0, 100, 'DUEL');
        $this->mr($b, 8.0, 100, 'DUEL');
        $svc->recalc($a->refresh());
        $svc->recalc($b->refresh());
        $this->assertEqualsWithDelta(5.0, $a->fresh()->career_pr, 0.0001); // (2·100 + 8·100)/200
        $this->assertEqualsWithDelta(5.0, $b->fresh()->career_pr, 0.0001);

        Livewire::actingAs($admin)->test(ListMatchResults::class)
            ->callTableAction('deleteMatch', $del);

        $this->assertSame(0, MatchResult::where('room_code', 'DUEL')->count()); // iki satır da silindi
        $this->assertEqualsWithDelta(2.0, $a->fresh()->career_pr, 0.0001); // 8'lik maç çıktı -> 2
        $this->assertEqualsWithDelta(2.0, $b->fresh()->career_pr, 0.0001);
        $this->assertSame(100, $a->fresh()->career_pr_decisions);
    }
}

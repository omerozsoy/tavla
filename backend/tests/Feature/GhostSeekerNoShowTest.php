<?php

namespace Tests\Feature;

use App\Http\Controllers\RoomController;
use App\Http\Controllers\TournamentController;
use App\Models\MatchMove;
use App\Models\Room;
use App\Models\User;
use App\Support\Backgammon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

// GHOST SEEKER no-show (matchmaking, oda 880250 / Gezgin): arayan (kaybeden) eşleşme ile oyun
// başlangıcı arasında kaybolur -> oyun fazına HİÇ girmez (son _seen, playing started_at'ten ÖNCE +
// 0 hamle). Rakip davete tıklayıp açılışı oynar -> presence-ABANDON ile sunucu rakibe HAKSIZ
// ranked+coin galibiyeti veriyordu. Artık no-contest. TURNUVA no-show'u (meşru forfeit) ETKİLENMEZ.
class GhostSeekerNoShowTest extends TestCase
{
    use RefreshDatabase;

    // Matchmaking playing-odası: p1 = arayan (ghost olacak, white), p2 = oynayan (black).
    private function room(string $code, float $now, float $p1Seen, array $extra = []): Room
    {
        $p1 = User::factory()->create();
        $p2 = User::factory()->create();
        $state = array_merge(Backgammon::initialState(), ['turn' => 'white', 'dice' => [], 'diceUsed' => []]);

        return Room::create(array_merge([
            'code' => $code,
            'p1_token' => 't1', 'p1_user_id' => $p1->id, 'p1_name' => 'Seeker',
            'p2_token' => 't2', 'p2_user_id' => $p2->id, 'p2_name' => 'Joiner',
            'status' => 'playing', 'mode' => 'ranked', 'time_control' => 'normal',
            'target' => 3, 'bet_pct' => 10, 'authoritative' => true, 'dice_authority' => true,
            'version' => 1, 'server_version' => 2, 'server_state' => $state,
            'server_match' => [
                'target' => 3, 'score' => ['white' => 0, 'black' => 0], 'gameNo' => 1,
                'done' => false, 'winner' => null,
                'cube' => ['value' => 1, 'owner' => null, 'pending' => null],
                'crawford' => false, 'crawfordDone' => false, 'opened' => true, 'turns' => 1,
            ],
            'dice_seed' => 's', 'dice_commit' => 'c', 'dice_client_seed' => 'cs', 'dice_roll_index' => 0,
            // turn_slot = p1 (white'ın sırası); p1 presence-gone -> maybeEnd ABANDON winner=p2.
            'clock' => [
                'mode' => 'normal', 'target' => 3, 'running' => true, 'turn_slot' => 'p1',
                'p1_bank' => 300.0, 'p2_bank' => 300.0, 'delay' => 10,
                'started_at' => $now - 50,
                'p1_seen' => $p1Seen,
                'p2_seen' => $now - 1,
                // presence-ABANDON zaten hesaplanmış (maybeEnd winner=p2); poll bunu applyClockEnd ile uygular.
                'end' => ['reason' => 'ABANDON', 'winner' => 'p2'],
            ],
        ], $extra));
    }

    // Oynayan (p2/black) açılışı oynadı -> match_moves'ta black satırı.
    private function blackOpening(Room $room): void
    {
        MatchMove::create([
            'room_id' => $room->id, 'room_code' => $room->code, 'game_no' => 1, 'seq' => 0, 'ord' => 0,
            'player' => 'black', 'kind' => 'move', 'dice' => [5, 4], 'notation' => '1/6 1/5',
        ]);
    }

    // applyClockEnd = tüm clock-end çağıranlarının geçtiği TEK paylaşılan finalize noktası (private).
    // presence-ABANDON (maybeEnd) zaten end'i ürettiği için burada doğrudan o finalize'ı uyguluyoruz.
    private function applyEnd(Room $room): void
    {
        $rc = app(RoomController::class);
        $m = new \ReflectionMethod($rc, 'applyClockEnd');
        $m->setAccessible(true);
        $m->invoke($rc, $room, $room->clock);
        $room->save(); // applyClockEnd in-memory günceller; çağıran kaydeder
    }

    // p1 oyun fazına HİÇ girmedi (p1_seen < started_at) + 0 hamle -> no-contest (kimse kazanmaz).
    public function test_ghost_seeker_noshow_is_no_contest(): void
    {
        $now = microtime(true);
        $room = $this->room('GHSK1', $now, $now - 400); // 400sn önce = started_at (now-50) ÖNCESİ
        $this->blackOpening($room);

        $this->applyEnd($room);

        $room->refresh();
        $this->assertSame('finished', $room->status);
        $this->assertNull($room->p1_result, 'ghost seeker no-show -> kimse kaybetmez');
        $this->assertNull($room->p2_result, 'ghost seeker no-show -> kimse kazanmaz (no-contest)');
    }

    // TURNUVA odası: aynı senaryo ama no-show meşru walkover -> rakip KAZANIR (guard dışlar).
    public function test_tournament_room_ghost_still_awards_win(): void
    {
        $now = microtime(true);
        $room = $this->room('GHSK2', $now, $now - 400);
        $this->blackOpening($room);
        Cache::put(TournamentController::roomTargetKey('GHSK2'), 3, now()->addDays(2));

        $this->applyEnd($room);

        $room->refresh();
        $this->assertSame('finished', $room->status);
        $this->assertSame('won', $room->p2_result, 'turnuva no-show -> meşru forfeit');
        $this->assertSame('lost', $room->p1_result);
    }

    // GERÇEK terk: p1 oyun fazına GİRDİ (bir white hamlesi oynadı) sonra kayboldu -> rakip KAZANIR.
    public function test_real_abandon_after_loser_played_still_awards_win(): void
    {
        $now = microtime(true);
        $room = $this->room('GHSK3', $now, $now - 400);
        $this->blackOpening($room);
        MatchMove::create([ // white (p1/loser) GERÇEKTEN oynadı -> colorPlayed(white)=true
            'room_id' => $room->id, 'room_code' => $room->code, 'game_no' => 1, 'seq' => 1, 'ord' => 1,
            'player' => 'white', 'kind' => 'move', 'dice' => [3, 1], 'notation' => '24/23 13/10',
        ]);

        $this->applyEnd($room);

        $room->refresh();
        $this->assertSame('finished', $room->status);
        $this->assertSame('won', $room->p2_result, 'gerçekten oynayıp terk eden -> rakip kazanır');
        $this->assertSame('lost', $room->p1_result);
    }
}

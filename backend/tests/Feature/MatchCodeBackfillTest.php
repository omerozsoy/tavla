<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\MatchMove;
use App\Models\MatchResult;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** tavla:matchcode-backfill — gecmis harf kodlarini benzersiz 6-haneli sayiya cevirir. */
class MatchCodeBackfillTest extends TestCase
{
    use RefreshDatabase;

    private int $uid;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->newUser();
    }

    private function newUser(): int
    {
        $n = 'u'.(++$this->seq);

        return User::create([
            'first_name' => $n, 'last_name' => 'T', 'country' => '',
            'nickname' => $n, 'email' => $n.'@e.com', 'password' => bcrypt('secret123'),
        ])->id;
    }

    // Unique (room_code, user_id) -> her satir ayri user. $uid verilmezse yeni user.
    private function mr(string $code, string $createdAt, ?int $uid = null): MatchResult
    {
        $mr = MatchResult::create([
            'user_id' => $uid ?? $this->newUser(), 'won' => true, 'opponent_rating' => 1500,
            'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'coin', 'room_code' => $code,
        ]);
        $mr->forceFill(['created_at' => $createdAt])->save();

        return $mr;
    }

    private function move(string $code, int $roomId, string $createdAt): void
    {
        MatchMove::create([
            'room_id' => $roomId, 'room_code' => $code, 'game_no' => 1, 'seq' => 0,
            'ord' => 0, 'player' => 'white', 'kind' => 'move', 'created_at' => $createdAt,
        ]);
    }

    public function test_splits_reused_code_into_two_matches(): void
    {
        // Mac A (eski, deleted oda room_id=111) + Mac B (yeni, room_id=222) AYNI kod 'MCX6B'.
        $this->mr('MCX6B', '2026-11-12 22:50:26');
        $this->mr('MCX6B', '2026-11-12 22:50:26');
        $this->move('MCX6B', 111, '2026-11-12 22:40:00');
        $this->mr('MCX6B', '2026-11-29 18:20:36');
        $this->mr('MCX6B', '2026-11-29 18:20:36');
        $this->move('MCX6B', 222, '2026-11-29 18:10:00');

        $this->artisan('tavla:matchcode-backfill')->assertExitCode(0);

        $rows = MatchResult::orderBy('created_at')->orderBy('id')->get();
        foreach ($rows as $r) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', $r->room_code);
        }
        $codeA = $rows[0]->room_code;
        $codeB = $rows[3]->room_code;
        $this->assertSame($codeA, $rows[1]->room_code); // A'nin iki satiri ayni
        $this->assertSame($codeB, $rows[2]->room_code); // B'nin iki satiri ayni
        $this->assertNotSame($codeA, $codeB);           // iki mac FARKLI kod
        // match_moves room_id ile dogru maca eslesti
        $this->assertSame($codeA, MatchMove::where('room_id', 111)->first()->room_code);
        $this->assertSame($codeB, MatchMove::where('room_id', 222)->first()->room_code);
    }

    public function test_updates_match_moves_rooms_commissions_lockstep(): void
    {
        $this->mr('ABCDE', '2026-11-20 10:00:00');
        $this->mr('ABCDE', '2026-11-20 10:00:00');
        $this->move('ABCDE', 333, '2026-11-20 09:50:00');
        DB::table('rooms')->insert([
            'id' => 333, 'code' => 'ABCDE', 'p1_token' => 't', 'p1_name' => 'A',
            'status' => 'finished', 'version' => 0,
        ]);
        Commission::create(['room_code' => 'ABCDE', 'winner_id' => $this->uid, 'loser_id' => $this->uid, 'stake' => 100, 'commission' => 10, 'pct' => 10]);

        $this->artisan('tavla:matchcode-backfill')->assertExitCode(0);

        $new = MatchResult::where('room_code', '!=', '')->first()->room_code;
        $this->assertMatchesRegularExpression('/^\d{6}$/', $new);
        $this->assertSame($new, MatchMove::where('room_id', 333)->first()->room_code);
        $this->assertSame($new, Room::find(333)->code);
        $this->assertSame($new, Commission::first()->room_code);
    }

    public function test_idempotent(): void
    {
        $this->mr('ZXCVB', '2026-11-20 10:00:00');
        $this->artisan('tavla:matchcode-backfill')->assertExitCode(0);
        $after1 = MatchResult::first()->room_code;
        $this->artisan('tavla:matchcode-backfill')->assertExitCode(0);
        $this->assertSame($after1, MatchResult::first()->room_code); // ikinci kosu degistirmez
    }

    public function test_excludes_tournament_and_null(): void
    {
        $this->mr('T42', '2026-11-20 10:00:00');
        $m = $this->mr('ABCDE', '2026-11-20 10:00:00');
        DB::table('match_results')->where('id', $m->id)->update(['room_code' => null]);

        $this->artisan('tavla:matchcode-backfill')->assertExitCode(0);

        $this->assertSame('T42', MatchResult::where('room_code', 'T42')->first()->room_code);
        $this->assertNull(MatchResult::find($m->id)->room_code);
    }

    public function test_skips_active_rooms(): void
    {
        $this->mr('LIVE1', '2026-11-20 10:00:00');
        DB::table('rooms')->insert([
            'code' => 'LIVE1', 'p1_token' => 't', 'p1_name' => 'A', 'status' => 'playing', 'version' => 0,
        ]);

        $this->artisan('tavla:matchcode-backfill')->assertExitCode(0);

        $this->assertSame('LIVE1', MatchResult::first()->room_code); // aktif oda dokunulmaz
    }
}

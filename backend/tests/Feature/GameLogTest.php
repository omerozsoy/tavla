<?php

namespace Tests\Feature;

use App\Models\GameLog;
use App\Models\MatchMove;
use App\Models\MatchResult;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Maç kaydı (hamle+zar): istemci slot-kolon yazımı, meta idempotency, online oda zenginleştirme,
// iki oyuncunun turlarının seq'e göre birleştirilmesi.
class GameLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_log_and_stores_own_slot_events(): void
    {
        $res = $this->postJson('/api/game-logs', [
            'uid' => 'ABC123',
            'slot' => 'p1',
            'mode' => 'pvb',
            'target' => 1,
            'p1_name' => 'Ömer',
            'p2_name' => 'Bilgisayar',
            'status' => 'playing',
            'events' => [
                ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '6-5', 'm' => '24/18 13/8'],
                ['g' => 1, 's' => 2, 'p' => 'W', 'd' => '3-1', 'm' => '8/5 6/5'],
            ],
        ]);
        $res->assertOk()->assertJson(['ok' => true]);

        $log = GameLog::where('uid', 'ABC123')->firstOrFail();
        $this->assertSame('pvb', $log->mode);
        $this->assertSame('Ömer', $log->p1_name);
        $this->assertCount(2, $log->p1_events);
        $this->assertNull($log->p2_events);
        $this->assertSame('playing', $log->status);
    }

    public function test_mat_endpoint_returns_canonical_mat_or_404(): void
    {
        // Bilinmeyen uid -> 404 (client yerel fallback'e düşer).
        $this->getJson('/api/game-logs/NOPE/mat')->assertStatus(404);

        // Kayıt oluştur -> endpoint kanonik .mat + dosya adı döndürür (TEK kaynak, stabil).
        $this->postJson('/api/game-logs', [
            'uid' => 'MATUID', 'slot' => 'p1', 'mode' => 'pvb', 'target' => 1,
            'p1_name' => 'Ömer', 'p2_name' => 'Bilgisayar', 'status' => 'finished', 'winner' => 'white',
            'events' => [
                ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '3-1', 'm' => '8/5 6/5'],
                ['g' => 1, 's' => 9, 'p' => 'W', 'o' => 9, 'k' => 'end', 'm' => 'Beyaz · Normal · 1p'],
            ],
        ])->assertOk();

        $res = $this->getJson('/api/game-logs/MATUID/mat')->assertOk();
        // Dosya adı: <oyuncu1>_<oyuncu2>_<GG-AA-YYYY>_<oyunid>.mat (tarih dinamik).
        $fn = $res->json('filename');
        $this->assertStringStartsWith('Ömer_Bilgisayar_', $fn);
        $this->assertStringEndsWith('_MATUID.mat', $fn);
        $this->assertStringNotContainsString('tavlatv', $fn);
        $mat = $res->json('mat');
        $this->assertStringContainsString('; [Match ID "MATUID"]', $mat); // stabil matchId = uid
        $this->assertStringContainsString('1 point match', $mat);
        $this->assertStringContainsString('Wins 1 point and the match', $mat);
    }

    public function test_two_players_write_separate_columns_and_merge_by_seq(): void
    {
        // p1 kendi turlarını (seq çift), p2 kendi turlarını (seq tek) yazar.
        $this->postJson('/api/game-logs', [
            'uid' => 'ROOM01', 'slot' => 'p1', 'mode' => 'online', 'target' => 3,
            'events' => [
                ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '6-5', 'm' => '24/18 13/8'],
                ['g' => 1, 's' => 2, 'p' => 'W', 'd' => '4-2', 'm' => '13/9 13/11'],
            ],
        ])->assertOk();

        $this->postJson('/api/game-logs', [
            'uid' => 'ROOM01', 'slot' => 'p2', 'mode' => 'online', 'target' => 3,
            'status' => 'finished', 'winner' => 'white', 'score' => ['white' => 3, 'black' => 1],
            'events' => [
                ['g' => 1, 's' => 1, 'p' => 'B', 'd' => '5-3', 'm' => '12/17 12/15'],
            ],
        ])->assertOk();

        $log = GameLog::where('uid', 'ROOM01')->firstOrFail();
        $merged = $log->mergedTurns();
        $this->assertCount(3, $merged);
        // seq sırası: 0(W), 1(B), 2(W)
        $this->assertSame(['W', 'B', 'W'], array_column($merged, 'p'));
        // Online client result fields are ignored; only the authoritative room
        // result can finalize a log.
        $this->assertSame('playing', $log->status);
        $this->assertNull($log->winner);
        $this->assertNull($log->score);
    }

    public function test_online_mode_enriches_from_room(): void
    {
        User::factory()->create(['id' => 5]);
        User::factory()->create(['id' => 9]);
        Room::create([
            'code' => 'RM999', 'p1_token' => 't1', 'p2_token' => 't2',
            'p1_name' => 'Alice', 'p2_name' => 'Bob',
            'p1_user_id' => 5, 'p2_user_id' => 9, 'status' => 'playing',
        ]);

        Sanctum::actingAs(User::findOrFail(5));
        $this->postJson('/api/game-logs', [
            'uid' => 'RM999', 'slot' => 'p1', 'mode' => 'online', 'target' => 1,
            'p1_name' => 'x', 'p2_name' => 'y',
            'events' => [['g' => 1, 's' => 0, 'p' => 'W', 'd' => '6-6', 'm' => 'bar/19']],
        ])->assertOk();

        $log = GameLog::where('uid', 'RM999')->firstOrFail();
        $this->assertSame('Alice', $log->p1_name);
        $this->assertSame('Bob', $log->p2_name);
        $this->assertSame(5, (int) $log->p1_user_id);
        $this->assertSame(9, (int) $log->p2_user_id);
    }

    // A-10: oda kayıtları istemcinin bildirdiği mode'a bakılmadan oda yetkisi ister.
    public function test_pvb_mode_cannot_bypass_room_access_for_live_match(): void
    {
        Room::create(['code' => 'LIVE1', 'p1_token' => 'w-tok', 'p2_token' => 'b-tok', 'p1_name' => 'W', 'p2_name' => 'B',
            'status' => 'playing', 'version' => 0]);
        $this->postJson('/api/game-logs', ['uid' => 'LIVE1', 'slot' => 'p1', 'mode' => 'online', 'token' => 'w-tok', 'target' => 1,
            'events' => [['g' => 1, 's' => 1, 'p' => 'W', 'd' => '31', 'm' => '8/5 6/5']]])->assertOk();
        // Kimliksiz saldırgan mode=pvb ile ezmeye çalışır.
        $this->postJson('/api/game-logs', ['uid' => 'LIVE1', 'slot' => 'p1', 'mode' => 'pvb', 'target' => 1, 'events' => [],
            'status' => 'finished', 'winner' => 'black', 'score' => ['white' => 0, 'black' => 9]])->assertStatus(403);
        $log = GameLog::where('uid', 'LIVE1')->first();
        $this->assertCount(1, $log->p1_events);
        $this->assertNotSame('black', $log->winner);
        $this->assertSame('online', $log->mode);
    }

    public function test_pvb_precreated_log_for_room_code_still_requires_access_on_export(): void
    {
        Room::create(['code' => 'LIVE2', 'p1_token' => 'w2', 'p2_token' => 'b2', 'p1_name' => 'W', 'p2_name' => 'B',
            'status' => 'playing', 'version' => 0]);
        // Saldırgan oda koduyla pvb kaydı önceden oluşturamaz (oda var -> online -> yetki).
        $this->postJson('/api/game-logs', ['uid' => 'LIVE2', 'slot' => 'p1', 'mode' => 'pvb', 'target' => 1, 'events' => []])->assertStatus(403);
        GameLog::create(['uid' => 'LIVE2', 'mode' => 'pvb', 'target' => 1, 'p1_events' => [['g' => 1, 's' => 1, 'p' => 'W', 'd' => '31', 'm' => '8/5 6/5']]]);
        $this->getJson('/api/game-logs/LIVE2/mat')->assertStatus(403);
    }

    public function test_rejects_invalid_uid(): void
    {
        $this->postJson('/api/game-logs', [
            'uid' => 'bad uid!', 'slot' => 'p1', 'mode' => 'pvb', 'target' => 1, 'events' => [],
        ])->assertStatus(422);
    }

    public function test_online_mat_export_requires_room_participant_when_room_exists(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $outsider = User::factory()->create();
        Room::create([
            'code' => 'MATROOM', 'p1_token' => 'p1-secret', 'p2_token' => 'p2-secret',
            'p1_user_id' => $owner->id, 'p2_user_id' => $other->id,
            'p1_name' => 'Owner', 'p2_name' => 'Other',
            'status' => 'finished', 'target' => 1,
        ]);
        GameLog::create(['uid' => 'MATROOM', 'mode' => 'online', 'target' => 1]);

        $this->getJson('/api/game-logs/MATROOM/mat')->assertForbidden();
        Sanctum::actingAs($owner);
        $this->getJson('/api/game-logs/MATROOM/mat', ['X-Room-Token' => 'p1-secret'])
            ->assertOk(); // authorized; fixture has no events but access is allowed
        Sanctum::actingAs($outsider);
        $this->getJson('/api/game-logs/MATROOM/mat', ['X-Room-Token' => 'wrong'])
            ->assertForbidden();
    }

    public function test_cube_and_end_events_order_and_dedupe(): void
    {
        // Aynı seq'te: kup(o=-3) < hamle(o=0) < bitiş(o=9). Bitiş iki kez yazılırsa tekilleşir.
        $this->postJson('/api/game-logs', [
            'uid' => 'CUBE01', 'slot' => 'p1', 'mode' => 'pvb', 'target' => 1,
            'events' => [
                ['g' => 1, 's' => 4, 'p' => 'W', 'd' => '', 'm' => 'Beyaz · Normal · 1p', 'o' => 9, 'k' => 'end'],
                ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '6-5', 'm' => '24/18 13/8', 'o' => 0],
                ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '', 'm' => 'Katla → 2', 'o' => -3, 'k' => 'cube'],
                // Bitiş olayının ikinci istemci kopyası (dedupe edilmeli)
                ['g' => 1, 's' => 4, 'p' => 'W', 'd' => '', 'm' => 'Beyaz · Normal · 1p', 'o' => 9, 'k' => 'end'],
            ],
        ])->assertOk();

        $merged = GameLog::where('uid', 'CUBE01')->firstOrFail()->mergedTurns();
        $this->assertCount(3, $merged); // 4 event -> bitiş tekilleşti
        $this->assertSame('cube', $merged[0]['k']);      // önce kup (o=-3)
        $this->assertSame('24/18 13/8', $merged[1]['m']); // sonra hamle (o=0)
        $this->assertSame('end', $merged[2]['k']);       // en son bitiş (o=9)
    }

    public function test_full_log_from_both_clients_dedupes_moves(): void
    {
        // Yeni davranış: her istemci RAKİBİN hamlelerini de kendi kolonuna yazar (tek flush =
        // tam .mat). İki kolon aynı turu içerse bile (g,s,o) ile tekilleşir -> çiftlenme YOK.
        $full = [
            ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '6-5', 'm' => '24/18 13/8', 'o' => 0],
            ['g' => 1, 's' => 1, 'p' => 'B', 'd' => '5-3', 'm' => '12/17 12/15', 'o' => 0],
            ['g' => 1, 's' => 2, 'p' => 'W', 'd' => '4-2', 'm' => '13/9 13/11', 'o' => 0],
        ];
        $this->postJson('/api/game-logs', [
            'uid' => 'FULL01', 'slot' => 'p1', 'mode' => 'online', 'target' => 3, 'events' => $full,
        ])->assertOk();
        $this->postJson('/api/game-logs', [
            'uid' => 'FULL01', 'slot' => 'p2', 'mode' => 'online', 'target' => 3, 'events' => $full,
        ])->assertOk();

        $merged = GameLog::where('uid', 'FULL01')->firstOrFail()->mergedTurns();
        $this->assertCount(3, $merged); // 6 ham -> 3 (tekilleşti)
        $this->assertSame(['W', 'B', 'W'], array_column($merged, 'p'));
        // İki renk de var -> kanonik .mat sunulur.
        $this->getJson('/api/game-logs/FULL01/mat')->assertOk();
    }

    public function test_mat_endpoint_404_on_half_recorded_online_match(): void
    {
        // Bir oyuncunun istemcisi kendi turlarını HİÇ yüklemediyse birleşik kayıt YARIM kalır
        // (bir renk hiç yok) -> kanonik .mat bozuk olur. Endpoint 404 ver ki istemci maçın
        // TAMAMINI gördüğü yerel yedeğe düşsün (iki oyuncu da tam .mat alsın).
        $this->postJson('/api/game-logs', [
            'uid' => 'HALF01', 'slot' => 'p2', 'mode' => 'online', 'target' => 3,
            'status' => 'finished', 'winner' => 'black',
            'events' => [
                ['g' => 1, 's' => 1, 'p' => 'B', 'd' => '5-3', 'm' => '12/17 12/15', 'o' => 0],
                ['g' => 1, 's' => 3, 'p' => 'B', 'd' => '6-1', 'm' => '24/18 18/17', 'o' => 0],
            ],
        ])->assertOk();

        $this->getJson('/api/game-logs/HALF01/mat')->assertStatus(404);
    }

    public function test_half_recorded_bot_match_exports_server_mat(): void
    {
        // Bot maçı: yalnız insan (beyaz) turlarını yükler; sunucu match_moves'ta maçın TAMAMI var.
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/game-logs', [
            'uid' => 'BOT01', 'slot' => 'p1', 'mode' => 'online', 'target' => 5,
            'status' => 'finished', 'winner' => 'white',
            'events' => [['g' => 1, 's' => 0, 'p' => 'W', 'd' => '3-1', 'm' => '8/5 6/5', 'o' => 0]],
        ])->assertOk();
        foreach ([
            ['seq' => 0, 'player' => 'white', 'kind' => 'move', 'dice' => [3, 1], 'notation' => '8/5 6/5'],
            ['seq' => 1, 'player' => 'black', 'kind' => 'move', 'dice' => [3, 2], 'notation' => '24/23 13/11'],
            ['seq' => 2, 'ord' => 9, 'player' => 'white', 'kind' => 'end', 'winner' => 'white', 'points' => 1, 'cube_value' => 1],
        ] as $r) {
            MatchMove::create(array_merge(['room_id' => 1, 'room_code' => 'BOT01', 'game_no' => 1, 'ord' => 0, 'pos' => ['points' => []]], $r));
        }
        MatchResult::create([
            'user_id' => $user->id, 'won' => true, 'opponent_rating' => 1000, 'rating_before' => 1000,
            'rating_after' => 1016, 'delta' => 16, 'room_code' => 'BOT01', 'match_length' => 5,
            'log' => json_encode(['hc' => 'white', 'log' => []]),
        ]);

        $mat = $this->getJson('/api/game-logs/BOT01/mat')->assertOk()->json('mat');
        $this->assertStringContainsString('31: 8/5 6/5', $mat);
        $this->assertStringContainsString('32: 24/23 13/11', $mat);   // botun hamlesi de var
    }

    public function test_mat_text_built_from_compact_turns(): void
    {
        $this->postJson('/api/game-logs', [
            'uid' => 'MAT001', 'slot' => 'p1', 'mode' => 'pvb', 'target' => 1,
            'p1_name' => 'Ömer', 'p2_name' => 'Bilgisayar',
            'status' => 'finished', 'winner' => 'white',
            'events' => [
                ['g' => 1, 's' => 0, 'p' => 'W', 'd' => '3-1', 'm' => '8/5 6/5'],
                ['g' => 1, 's' => 1, 'p' => 'B', 'd' => '4-2', 'm' => '24/20 13/11'],
                ['g' => 1, 's' => 9, 'p' => 'W', 'o' => 9, 'k' => 'end', 'm' => 'Beyaz · Normal · 1p'],
            ],
        ])->assertOk();

        $log = GameLog::where('uid', 'MAT001')->firstOrFail();
        $mat = $log->matText();

        $this->assertStringContainsString('; [Player 1 "Ömer"]', $mat);
        $this->assertStringContainsString('1 point match', $mat);
        $this->assertStringContainsString('8/5 6/5', $mat);
        $this->assertStringContainsString('24/20 13/11', $mat);
        $this->assertStringContainsString('Wins 1 point and the match', $mat);
        $fn = $log->matFilename();
        $this->assertStringStartsWith('Ömer_Bilgisayar_', $fn);
        $this->assertStringEndsWith('_MAT001.mat', $fn);
        $this->assertStringContainsString('_'.$log->created_at->format('d-m-Y').'_', $fn);
        // pvb -> bağlı sonuç kaydı yok.
        $this->assertTrue($log->relatedResults()->isEmpty());
    }

    public function test_prune_deletes_old_pvb_only(): void
    {
        $mk = function (string $uid, string $mode, int $daysAgo) {
            $g = GameLog::create(['uid' => $uid, 'mode' => $mode, 'target' => 1]);
            $g->created_at = now()->subDays($daysAgo);
            $g->save();
        };
        $mk('OLDPVB', 'pvb', 120);
        $mk('NEWPVB', 'pvb', 10);
        $mk('OLDONL', 'online', 120);

        $this->artisan('gamelogs:prune --days=90')->assertExitCode(0);

        $this->assertNull(GameLog::where('uid', 'OLDPVB')->first());   // eski pvb silindi
        $this->assertNotNull(GameLog::where('uid', 'NEWPVB')->first()); // yeni pvb kaldı
        $this->assertNotNull(GameLog::where('uid', 'OLDONL')->first()); // online korundu
    }
}

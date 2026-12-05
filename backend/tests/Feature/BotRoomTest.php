<?php

namespace Tests\Feature;

use App\Http\Controllers\RoomController;
use App\Models\Room;
use App\Models\User;
use App\Services\BotMoveService;
use App\Services\BotUnavailableException;
use App\Services\MatchClock;
use App\Support\Backgammon;
use App\Support\MatchBackstop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SUNUCU-OTORİTER BOT (PvB): bot maçı artık istemci motoru değil authoritative Room. p2 = sunucu
 * botu. Bu testler: oda kurulumu + insan hamlesinden sonra botun SENKRON oynaması + gnubg yokken
 * DURAKLAMA (insan hamlesi korunur) + güvenlik (p2 slotu HTTP'den oynatılamaz). gnubg/validator
 * Http::fake ile taklit edilir; BotMoveService sahte bağlanır (gnubg lokalde yok).
 */
class BotRoomTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Varsayılan: YZ ücreti kapalı -> mevcut testler (misafir/oynanış) etkilenmez.
        // Ücret davranışını ayrıca test eden metodlar bunu 10'a çeker.
        config()->set('game.bot_match_cost', 0);
    }

    /** E-postası doğrulanmış, coin'li insan olarak oturum aç (YZ ücreti için gerekli). */
    private function actingHuman(int $coins = 100): User
    {
        $u = User::create([
            'first_name' => 'İnsan', 'last_name' => 'T', 'country' => '',
            'nickname' => 'insan_'.Str::random(6), 'email' => Str::random(8).'@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $u->forceFill(['coins' => $coins, 'email_verified_at' => now()])->save();
        Sanctum::actingAs($u);

        return $u;
    }

    public function test_bot_match_charges_coins_for_logged_in_user(): void
    {
        config()->set('game.bot_match_cost', 10);
        $u = $this->actingHuman(100);

        $this->postJson('/api/bot/rooms', [
            'token' => 'human-tok', 'name' => 'İnsan', 'level' => 5, 'target' => 1,
        ])->assertOk();

        $this->assertSame(90, (int) $u->fresh()->coins); // 100 - 10
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $u->id, 'type' => 'bot_match_fee', 'amount' => -10,
        ]);
    }

    public function test_bot_match_blocks_guest_with_login_required(): void
    {
        config()->set('game.bot_match_cost', 10);

        $this->postJson('/api/bot/rooms', [
            'token' => 'human-tok', 'name' => 'Misafir', 'level' => 5, 'target' => 1,
        ])->assertStatus(401)->assertJsonPath('code', 'login_required');

        $this->assertDatabaseCount('rooms', 0); // oda kurulmadı
    }

    public function test_bot_match_blocks_insufficient_balance(): void
    {
        config()->set('game.bot_match_cost', 10);
        $u = $this->actingHuman(3); // 3 < 10

        $this->postJson('/api/bot/rooms', [
            'token' => 'human-tok', 'name' => 'İnsan', 'level' => 5, 'target' => 1,
        ])->assertStatus(402)->assertJsonPath('code', 'insufficient_coins');

        $this->assertSame(3, (int) $u->fresh()->coins); // hiç kesilmedi
        $this->assertDatabaseCount('rooms', 0);         // oda kurulmadı
    }

    private function command(string $code, string $token, string $uri, array $payload = []): TestResponse
    {
        $room = Room::where('code', $code)->first()->fresh();

        return $this->postJson($uri, array_merge([
            'token' => $token,
            'command_id' => (string) Str::uuid(),
            'expected_version' => (int) $room->server_version,
        ], $payload));
    }

    /** Belirli adımlar döndüren / istenirse fırlatan sahte bot. */
    private function fakeBot(array $steps = [], bool $throw = false): BotMoveService
    {
        $bot = new class extends BotMoveService
        {
            public array $ret = [];

            public bool $throw = false;

            /** @var (\Closure(array): void)|null motor çağrısı anında çalışır (kilit/bayatlık testleri) */
            public ?\Closure $hook = null;

            public function __construct() {} // gnubg/validator bağımlılığı yok (sahte)

            public function chooseSteps(array $state, array $sm, int $level, ?int $humanUserId = null): array
            {
                if ($this->hook) {
                    ($this->hook)($state);
                }
                if ($this->throw) {
                    throw new BotUnavailableException('test-unavailable');
                }

                return $this->ret;
            }
        };
        $bot->ret = $steps;
        $bot->throw = $throw;
        $this->app->instance(BotMoveService::class, $bot);

        return $bot;
    }

    /** Verilen renk sıradayken zarsız durum. */
    private function turnState(string $turn): array
    {
        $s = Backgammon::initialState();
        $s['turn'] = $turn;
        $s['dice'] = [];
        $s['diceUsed'] = [];

        return $s;
    }

    /** Siyah (bot) 15 taşı toplamış -> kazandı; sıra beyaza döndü. */
    private function blackWonState(): array
    {
        $s = Backgammon::initialState();
        $s['points'] = array_fill(0, 24, 0);
        // white 1 taş topladı -> normal (single) kazanç (gammon değil); black 15 -> kazandı.
        $s['off'] = ['white' => 1, 'black' => 15];
        $s['bar'] = ['white' => 0, 'black' => 0];
        $s['turn'] = 'white';
        $s['dice'] = [];
        $s['diceUsed'] = [];

        return $s;
    }

    /** Bot odası: p1=insan (beyaz), p2=bot (siyah), otoriter, açılış oynanmış, sıra + zar verilebilir. */
    private function botRoom(string $turn = 'white', array $dice = [3, 1]): Room
    {
        $state = Backgammon::initialState();
        $state['turn'] = $turn;
        $state['dice'] = $dice;
        $state['diceUsed'] = array_fill(0, count($dice), false);

        return Room::create([
            'code' => 'BOTAA',
            'p1_token' => 'human-tok',
            'p1_name' => 'İnsan',
            'p2_token' => 'secret-bot-token',
            'p2_name' => 'Seviye 10 · Neural AI',
            'status' => 'playing',
            'authoritative' => true,
            'dice_authority' => true,
            'bot' => true,
            'bot_level' => 10,
            'target' => 1,
            'version' => 0,
            'server_version' => 5,
            'server_state' => $state,
            'server_match' => [
                'target' => 1, 'score' => ['white' => 0, 'black' => 0], 'gameNo' => 1,
                'done' => false, 'winner' => null,
                'cube' => ['value' => 1, 'owner' => null, 'pending' => null],
                'crawford' => false, 'crawfordDone' => false, 'opened' => true, 'turns' => 1,
            ],
        ]);
    }

    public function test_create_bot_room_is_authoritative(): void
    {
        $res = $this->postJson('/api/bot/rooms', [
            'token' => 'human-tok', 'name' => 'İnsan', 'level' => 10, 'target' => 1,
        ])->assertOk();

        $res->assertJsonPath('slot', 'p1');
        $res->assertJsonPath('room.bot', true);
        $res->assertJsonPath('room.authoritative', true);
        $res->assertJsonPath('room.bot_level', 10);
        // Açılış oynanmadı (opened=false): istemcinin ilk serverRoll'unda roll() atar (online yolu).
        $this->assertSame(false, $res->json('room.server_match.opened'));

        $room = Room::first();
        $this->assertTrue($room->bot);
        $this->assertNotEmpty($room->p2_token);
        $this->assertNotSame('bot', $room->p2_token); // tahmin edilemez gizli token
        $this->assertStringContainsString('Neural AI', (string) $room->p2_name);
    }

    public function test_human_move_triggers_synchronous_bot_reply(): void
    {
        $this->fakeBot([['from' => 0, 'to' => 3, 'die' => 3]]); // botun (siyah) seçtiği tam-tur
        config()->set('validator.url', 'http://validator.test');

        // İnsan(beyaz) hamlesi -> siyah sırası; sonra bot hamlesi -> beyaz sırası.
        Http::fake(['validator.test/validate' => function ($request) {
            $turn = data_get($request->data(), 'state.turn');

            return Http::response(['valid' => true, 'state' => $this->turnState($turn === 'white' ? 'black' : 'white')]);
        }]);

        $this->botRoom('white', [3, 1]);

        $res = $this->command('BOTAA', 'human-tok', '/api/rooms/BOTAA/move', [
            'steps' => [['from' => 11, 'to' => 8, 'die' => 3]],
        ])->assertOk();

        // İnsan yanıtı KORUNUR (post-human: sıra black); bot turu ayrıca `bot[]`'te döner.
        $res->assertJsonPath('bot_status', 'played');
        $res->assertJsonPath('state.turn', 'black');       // insan hamlesi sonrası (bot henüz uygulanmadan)
        $res->assertJsonPath('bot.0.state.turn', 'white'); // botun turu -> sıra insana döndü
        $this->assertNotEmpty($res->json('bot.0.rollState')); // reconstruct için zar-atılmış tahta
        $this->assertNotEmpty($res->json('bot.0.dice'));

        $room = Room::where('code', 'BOTAA')->first();
        $this->assertSame('white', $room->server_state['turn']); // DB son durum: sıra insanda
        // Bot bir tur oynadı -> turns arttı (insan 1 + bot 1 = başlangıç 1'den >= 2).
        $this->assertGreaterThanOrEqual(2, (int) $room->server_match['turns']);
    }

    public function test_human_clock_gets_reveal_grace_after_bot_turn(): void
    {
        // KÖK FIX ("sıra bilgisayarda ama benim vaktim azalıyor", özellikle mobil): bot hamlesi
        // SUNUCUDA anında oynanıp sıra/saat aynı istekte insana (p1) döner; ama istemci botun
        // hamlesini reveal/animasyonla gösterip sonra oto-roll eder. graceHumanAfterBot bu reveal
        // süresini (BOT_REVEAL_GRACE) insanın segmentinin started_at'ını ileri iterek insana YAZMAZ.
        $this->fakeBot([['from' => 0, 'to' => 3, 'die' => 3]]);
        config()->set('validator.url', 'http://validator.test');
        Http::fake(['validator.test/validate' => function ($request) {
            $turn = data_get($request->data(), 'state.turn');

            return Http::response(['valid' => true, 'state' => $this->turnState($turn === 'white' ? 'black' : 'white')]);
        }]);

        $this->botRoom('white', [3, 1]);

        $this->command('BOTAA', 'human-tok', '/api/rooms/BOTAA/move', [
            'steps' => [['from' => 11, 'to' => 8, 'die' => 3]],
        ])->assertOk();

        $clock = Room::where('code', 'BOTAA')->first()->clock;
        $this->assertIsArray($clock);
        $this->assertSame('p1', $clock['turn_slot']); // bot oynadı -> sıra/saat insana (beyaz) döndü
        $this->assertTrue((bool) $clock['running']);

        // Mode'dan bağımsız: tam delay/banka değerlerini clock'tan oku.
        $fullDelay = (float) $clock['delay'];
        $fullBank = (float) $clock['p1_bank'];
        // Segment gerçek başlangıcı = started_at - grace (grace started_at'ı ileri itti).
        $segmentStart = (float) $clock['started_at'] - MatchClock::BOT_REVEAL_GRACE;

        // 1) started_at gerçekten ~grace kadar İLERİDE (reveal penceresi insana yazılmıyor).
        $this->assertGreaterThan(0.0, MatchClock::BOT_REVEAL_GRACE, 'grace anlamlı olmalı');

        // 2) Segment başlangıcından 2sn SONRA bile insanın delay sayacı TAM + bankası ERİMEMİŞ olmalı.
        $view2 = MatchClock::clientView($clock, $segmentStart + 2.0);
        $this->assertSame('white', $view2['active']); // sunucu sırayı insana verdi (bug'ın kaynağı)
        $this->assertEqualsWithDelta($fullDelay, $view2['delay'], 0.2, 'reveal-grace içinde delay düşmemeli');
        $this->assertEqualsWithDelta($fullBank, $view2['white'], 0.2, 'reveal-grace içinde insan bankası erimemeli');

        // 3) Grace bitince saat normal akmalı (kalıcı donma DEĞİL): grace+3sn'de delay belirgin düşük.
        $viewLater = MatchClock::clientView($clock, $segmentStart + MatchClock::BOT_REVEAL_GRACE + 3.0);
        $this->assertLessThan($fullDelay - 2.0, $viewLater['delay'], 'grace bitince delay normal akmalı');
    }

    public function test_bot_winning_move_finalizes_match(): void
    {
        $this->fakeBot([['from' => 5, 'to' => 'off', 'die' => 5]]); // botun kazanan hamlesi
        config()->set('validator.url', 'http://validator.test');

        // İnsan hamlesi -> siyah sırası; bot hamlesi -> SİYAH KAZANDI (off=15).
        Http::fake(['validator.test/validate' => function ($request) {
            $turn = data_get($request->data(), 'state.turn');

            return Http::response([
                'valid' => true,
                'state' => $turn === 'white' ? $this->turnState('black') : $this->blackWonState(),
            ]);
        }]);

        $this->botRoom('white', [3, 1]);

        $res = $this->command('BOTAA', 'human-tok', '/api/rooms/BOTAA/move', [
            'steps' => [['from' => 11, 'to' => 8, 'die' => 3]],
        ])->assertOk();

        // Üst düzey match_done = İNSAN hamlesi (kazanmadı=false); botun kazancı bot[0]'da.
        $res->assertJsonPath('bot.0.match_done', true);
        $res->assertJsonPath('bot.0.winner', 'black');

        $room = Room::where('code', 'BOTAA')->first();
        $this->assertTrue((bool) $room->server_match['done']);
        $this->assertSame('black', $room->server_match['winner']); // bot kazandı
        $this->assertSame(1, (int) $room->server_match['score']['black']); // 1-puanlık maç: single
    }

    public function test_gnubg_unavailable_pauses_but_preserves_human_move(): void
    {
        $this->fakeBot([], true); // gnubg yok -> chooseSteps fırlatır
        config()->set('validator.url', 'http://validator.test');
        // İnsan hamlesi -> siyah sırası (bu commit olur).
        Http::fake(['validator.test/validate' => Http::response(['valid' => true, 'state' => $this->turnState('black')])]);

        $this->botRoom('white', [3, 1]);

        $res = $this->command('BOTAA', 'human-tok', '/api/rooms/BOTAA/move', [
            'steps' => [['from' => 11, 'to' => 8, 'die' => 3]],
        ])->assertOk();

        // Bot duraklatıldı ama insan hamlesi KAYDEDİLDİ (sıra siyahta = bot bekliyor).
        $res->assertJsonPath('bot_status', 'unavailable');
        $res->assertJsonPath('state.turn', 'black'); // insan hamlesi uygulandı, bot bekliyor
        $this->assertSame([], $res->json('bot'));     // bot oynayamadı

        $room = Room::where('code', 'BOTAA')->first();
        $this->assertSame('black', $room->server_state['turn']); // insan hamlesi geri alınmadı
    }

    public function test_bot_slot_cannot_be_played_via_http(): void
    {
        config()->set('validator.url', 'http://validator.test');
        $this->botRoom('black', [3, 1]); // sıra botta

        // İstemci bot token'ıyla hamle etmeye çalışır -> 403 (bot yalnız sunucudan oynar).
        $this->postJson('/api/rooms/BOTAA/move', [
            'token' => 'secret-bot-token',
            'steps' => [['from' => 0, 'to' => 3, 'die' => 3]],
        ])->assertStatus(403);

        // Bot token'ıyla zar atmak da yasak.
        $this->postJson('/api/rooms/BOTAA/roll', ['token' => 'secret-bot-token'])->assertStatus(403);
    }

    public function test_bot_room_is_not_listed_in_live_matches(): void
    {
        // Bot maçı ÖZEL: Canlı Maçlar'da (spectate) görünmemeli.
        $this->postJson('/api/bot/rooms', [
            'token' => 'human-tok', 'name' => 'İnsan', 'level' => 5, 'target' => 1,
        ])->assertOk();
        $code = Room::first()->code;

        $res = $this->getJson('/api/live-matches')->assertOk();
        $codes = collect($res->json('matches') ?? $res->json('players') ?? [])->pluck('code')->all();
        $this->assertNotContains($code, $codes);
    }

    public function test_backstop_never_writes_rating_for_bot_room(): void
    {
        // Bot maçı terk/yenileme -> sunucu YEDEK satırı YAZMAMALI (haksız rating kaybı yok).
        $u = User::create([
            'first_name' => 'İnsan', 'last_name' => 'T', 'country' => '',
            'nickname' => 'insan', 'email' => 'insan@example.com', 'password' => bcrypt('secret123'),
        ]);
        $u->forceFill(['rating' => 1500])->save();

        $room = Room::create([
            'code' => 'BOTZZ',
            'p1_token' => 'human-tok', 'p1_name' => 'İnsan', 'p1_user_id' => $u->id,
            'p2_token' => 'secret-bot', 'p2_name' => 'Seviye 10 · Neural AI',
            'status' => 'playing', 'authoritative' => true, 'bot' => true, 'bot_level' => 10, 'target' => 1,
            'server_match' => [
                'target' => 1, 'score' => ['white' => 0, 'black' => 1], 'gameNo' => 2, 'done' => true,
                'winner' => 'black', 'cube' => ['value' => 1, 'owner' => null, 'pending' => null], 'opened' => true, 'turns' => 0,
            ],
        ]);

        $written = MatchBackstop::ensure($room->fresh());
        $this->assertSame(0, $written); // bot odası -> hiçbir satır yazılmaz
        $this->assertDatabaseMissing('match_results', ['room_code' => 'BOTZZ', 'user_id' => $u->id]);
        $this->assertSame(1500, (int) $u->fresh()->rating); // rating DEĞİŞMEDİ
    }

    private function activeBotRoom(string $code, int $uid, float $p1Seen): void
    {
        Room::create([
            'code' => $code,
            'p1_token' => 'human-tok', 'p1_name' => 'İnsan', 'p1_user_id' => $uid,
            'p2_token' => 'secret-bot', 'p2_name' => 'Seviye 7 · Neural AI',
            'status' => 'playing', 'authoritative' => true, 'bot' => true, 'bot_level' => 7, 'target' => 1,
            'server_state' => Backgammon::initialState(),
            'server_match' => [
                'target' => 1, 'score' => ['white' => 0, 'black' => 0], 'gameNo' => 1, 'done' => false,
                'winner' => null, 'cube' => ['value' => 1, 'owner' => null, 'pending' => null], 'opened' => true, 'turns' => 1,
            ],
            'clock' => ['p1_seen' => $p1Seen, 'segment' => 'p1'],
        ]);
    }

    public function test_active_bot_room_shown_in_my_active_rooms(): void
    {
        // AKTİF bot maçı (insan son ~birkaç sn görüldü) "Maça Dön" banner'ında GÖRÜNÜR (kullanıcı
        // direktifi 2026-11-05): insan aktif bot maçına dönebilsin.
        $u = User::create([
            'first_name' => 'İnsan', 'last_name' => 'T', 'country' => '',
            'nickname' => 'insan2', 'email' => 'insan2@example.com', 'password' => bcrypt('secret123'),
        ]);
        $this->activeBotRoom('BOTYY', $u->id, microtime(true) - 5); // taze -> aktif

        Sanctum::actingAs($u);
        $res = $this->getJson('/api/me/active-rooms')->assertOk();
        $row = collect($res->json('rooms'))->firstWhere('code', 'BOTYY');
        $this->assertNotNull($row, 'aktif bot maçı banner\'da görünmeli');
        $this->assertTrue($row['bot']);
        // Homepage poll'u bot odasının p1_seen'ini TAZELEMEZ (terk penceresi gerçek yokluğu ölçsün).
        $this->assertEqualsWithDelta(microtime(true) - 5, (float) (Room::where('code', 'BOTYY')->first()->clock['p1_seen']), 2.0);
    }

    public function test_fresh_bot_room_with_unstamped_clock_not_abandoned(): void
    {
        // KÖK BUG (PK6JZ): yeni kurulan bot maçı (clock henüz NULL -> p1_seen=0) açılış zarı
        // atılmadan önce homepage active-rooms sorgusu koşarsa "terk" sayılıp 0-1sn'de ABANDON ile
        // kapanıyordu. seen<=0 = "hiç görülmedi" (taze), "uzun süre önce görüldü" DEĞİL -> created_at
        // referansıyla genç oda KORUNUR.
        $u = User::create([
            'first_name' => 'İnsan', 'last_name' => 'T', 'country' => '',
            'nickname' => 'insan4', 'email' => 'insan4@example.com', 'password' => bcrypt('secret123'),
        ]);
        Room::create([
            'code' => 'BOTFR',
            'p1_token' => 'human-tok', 'p1_name' => 'İnsan', 'p1_user_id' => $u->id,
            'p2_token' => 'secret-bot', 'p2_name' => 'Seviye 7 · Neural AI',
            'status' => 'playing', 'authoritative' => true, 'bot' => true, 'bot_level' => 7, 'target' => 1,
            'server_state' => Backgammon::initialState(),
            // clock KASITLI YOK (NULL) -> taze oda, p1_seen hiç damgalanmadı.
        ]);

        Sanctum::actingAs($u);
        $res = $this->getJson('/api/me/active-rooms')->assertOk();
        $this->assertNotNull(collect($res->json('rooms'))->firstWhere('code', 'BOTFR'), 'taze bot maçı banner\'da görünmeli');
        $this->assertSame('playing', Room::where('code', 'BOTFR')->first()->status); // ABANDON YOK
    }

    public function test_abandoned_bot_room_finalized_and_excluded(): void
    {
        // TERK edilmiş bot maçı (insan > 2 dk görülmedi) banner'dan DÜŞER + no-contest kapatılır
        // (hayalet "Devam Eden Maç" + "Maça dön" siyah ekranı biter). Bot cezasız: sonuç yazılmaz.
        $u = User::create([
            'first_name' => 'İnsan', 'last_name' => 'T', 'country' => '',
            'nickname' => 'insan3', 'email' => 'insan3@example.com', 'password' => bcrypt('secret123'),
        ]);
        $this->activeBotRoom('BOTZZ', $u->id, microtime(true) - 130); // > BOT_ABANDON_S (120) -> terk

        Sanctum::actingAs($u);
        $res = $this->getJson('/api/me/active-rooms')->assertOk();
        $this->assertNull(collect($res->json('rooms'))->firstWhere('code', 'BOTZZ')); // banner'da yok
        $room = Room::where('code', 'BOTZZ')->first();
        $this->assertSame('finished', $room->status);      // kapatıldı
        $this->assertNull($room->p1_result);               // no-contest (ceza yok)
        $this->assertNull($room->p2_result);
    }

    /** target=3 (küp açık), sıra verilen renkte, açılış oynanmış (turns=1), küp ortada. */
    private function cubeRoom(string $turn = 'white'): Room
    {
        $state = Backgammon::initialState();
        $state['turn'] = $turn;
        $state['dice'] = [];
        $state['diceUsed'] = [];

        return Room::create([
            'code' => 'BOTCU',
            'p1_token' => 'human-tok', 'p1_name' => 'İnsan',
            'p2_token' => 'secret-bot', 'p2_name' => 'Seviye 10 · Neural AI',
            'status' => 'playing', 'authoritative' => true, 'dice_authority' => true,
            'bot' => true, 'bot_level' => 10, 'target' => 3, 'version' => 0, 'server_version' => 3,
            'server_state' => $state,
            'server_match' => [
                'target' => 3, 'score' => ['white' => 0, 'black' => 0], 'gameNo' => 1, 'done' => false,
                'winner' => null, 'cube' => ['value' => 1, 'owner' => null, 'pending' => null],
                'crawford' => false, 'crawfordDone' => false, 'opened' => true, 'turns' => 1,
            ],
        ]);
    }

    public function test_bot_cube_response_uses_gnubg_take(): void
    {
        config()->set('gnubg.url', 'http://gnubg.test');
        Http::fake(['gnubg.test/analyze' => Http::response(['cube' => ['proper' => 'Double, take']])]);
        $this->cubeRoom('white'); // sıra insanda -> insan küp teklif eder

        $res = $this->command('BOTCU', 'human-tok', '/api/rooms/BOTCU/cube/offer')->assertOk();
        $res->assertJsonPath('bot_cube', 'take');
        $res->assertJsonPath('match.cube.value', 2);
        $res->assertJsonPath('match.cube.owner', 'black');
        $res->assertJsonPath('match.cube.pending', null);

        // REGRESYON: bot 'take' dedikten sonra saat/tur İNSANA (p1) dönmeli. Yoksa turn_slot
        // 'p2'de (bot) kilitlenir -> insan poll'u onUpdate'te "yetkisiz" sayılıp saati ilerletemez
        // -> "bot almadı, saat durdu, bot bekliyor" DONMASI.
        $room = Room::where('code', 'BOTCU')->first();
        $this->assertSame('p1', $room->clock['turn_slot']);
    }

    public function test_bot_cube_response_uses_gnubg_drop(): void
    {
        config()->set('gnubg.url', 'http://gnubg.test');
        Http::fake(['gnubg.test/analyze' => Http::response(['cube' => ['proper' => 'Double, pass']])]);
        $this->cubeRoom('white');

        $res = $this->command('BOTCU', 'human-tok', '/api/rooms/BOTCU/cube/offer')->assertOk();
        $res->assertJsonPath('bot_cube', 'drop');
        $res->assertJsonPath('winner', 'white'); // bot pes -> insan mevcut küp değerinde (1) kazanır

        $room = Room::where('code', 'BOTCU')->first();
        $this->assertSame(1, (int) $room->server_match['score']['white']); // 1 puan (küp değeri)
    }

    public function test_bot_clock_self_heals_when_stuck_on_bot_slot(): void
    {
        // DONMA senaryosu: saat bota (p2) yaslanmış ama oyun sırası insanda (white), küp beklenmyor.
        // Eski davranışta insan p1 poll'u onUpdate'te "yetkisiz" sayılıp saati kurtaramaz -> kalıcı donma.
        $room = $this->cubeRoom('white');
        $room->clock = [
            'mode' => 'normal', 'target' => 3, 'delay' => 10,
            'p1_bank' => 180.0, 'p2_bank' => 180.0,
            'turn_slot' => 'p2', 'started_at' => microtime(true) - 100,
            'sig' => '1|0|black||1||0|0', 'running' => true, 'moved' => true, 'end' => null,
            'p1_seen' => microtime(true), 'p2_seen' => microtime(true) - 600, // bot 10dk "görülmedi"
        ];
        $room->save();

        app(RoomController::class)->tickClock($room->fresh(), 'p1');

        $room->refresh();
        $this->assertSame('p1', $room->clock['turn_slot']); // oyun sırasına (white) resync -> kilit açıldı
        $this->assertNull($room->clock['end']);             // bot present sayıldı -> SAHTE-ABANDON yok
    }

    public function test_bot_clock_self_heals_pending_bot_offer(): void
    {
        // BOT REDOUBLE: bot küp teklif etti (pending=black -> YANIT insanın) ama saat p2'de takıldı.
        // Self-heal turn_slot'u yanıtlayana (p1) resync etmeli, yoksa insan take/drop yapamaz + bot
        // kendi teklifi pending iken oynayamaz -> "bot takıldı oynamıyor" DONMASI.
        $room = $this->cubeRoom('black'); // sıra botta
        $sm = $room->server_match;
        $sm['cube'] = ['value' => 2, 'owner' => 'black', 'pending' => 'black'];
        $room->server_match = $sm;
        $room->clock = [
            'mode' => 'normal', 'target' => 3, 'delay' => 10,
            'p1_bank' => 180.0, 'p2_bank' => 180.0,
            'turn_slot' => 'p2', 'started_at' => microtime(true) - 50,
            'sig' => '26|0|black||2|black|0|0', 'running' => true, 'moved' => true, 'end' => null,
            'p1_seen' => microtime(true), 'p2_seen' => microtime(true),
        ];
        $room->save();

        app(RoomController::class)->tickClock($room->fresh(), 'p1');

        $room->refresh();
        $this->assertSame('p1', $room->clock['turn_slot']); // pending=black -> yanıt insanın -> p1
        $this->assertNull($room->clock['end']);
    }

    public function test_human_absence_does_not_forfeit_bot_match(): void
    {
        // C3X4Y KÖK FIX ("beni oyundan attı ve sonra geri aldı"): insan maçtayken istemcisi geçici
        // kopunca (sekme/ağ blip'i) sıra insanda (p1) iken p1_seen bayatlar; bot self-heal p2'yi
        // daima present tuttuğundan maybeEnd yalnız insanı "gone" sanıp TEK TARAFLI ABANDON yazıp
        // insanı bota karşı KAYBETTİRİYORDU. Bot gerçek rakip değil -> insan absent'ken forfeit YOK.
        $room = $this->cubeRoom('white'); // sıra insanda (p1/beyaz)
        $room->clock = [
            'mode' => 'normal', 'target' => 3, 'delay' => 10,
            'p1_bank' => 180.0, 'p2_bank' => 180.0,
            'turn_slot' => 'p1', 'started_at' => microtime(true) - 100,
            'sig' => '3|0|white||1||0|0', 'running' => true, 'moved' => true, 'end' => null,
            // insan 90sn poll etmedi (PRESENCE_TIMEOUT=60 aşıldı); bot başlangıçta present.
            'p1_seen' => microtime(true) - 90, 'p2_seen' => microtime(true),
        ];
        $room->save();

        // Poll insanı slot=null (blip) veya reaper ile tick'lesin: her iki yolda da forfeit OLMAMALI.
        app(RoomController::class)->tickClock($room->fresh(), null);

        $room->refresh();
        $this->assertNull($room->clock['end']);          // ABANDON/TIMEOUT/AFK YOK -> haksız kayıp yok
        $this->assertSame('playing', $room->status);     // oda açık kaldı -> dönünce devam (banner)
        $this->assertNull($room->p1_result);             // insana "lost" yazılmadı
    }

    public function test_human_absence_does_not_forfeit_bot_match_when_clock_stopped(): void
    {
        // XKV9H KÖK FIX: eski guard yalnız `running===true`i koruyordu. SAAT DURUYORKEN (açılış /
        // oyunlar-arası / ilk zarı beklerken) p1_seen 60sn bayatlayınca maybeEnd'in presence-ABANDON'u
        // (saat çalışmasa da geçerli) insanı bota karşı HÜKMEN kaybettiriyordu (oda 'finished' +
        // p1_result='lost' -> istemci Tek Oyun'a düşer). running=false iken de forfeit OLMAMALI.
        $room = $this->cubeRoom('white');
        $room->clock = [
            'mode' => 'normal', 'target' => 3, 'delay' => 10,
            'p1_bank' => 180.0, 'p2_bank' => 180.0,
            'turn_slot' => 'p1', 'started_at' => microtime(true) - 100,
            'sig' => '3|0|white||1||0|0', 'running' => false, 'moved' => true, 'end' => null,
            'p1_seen' => microtime(true) - 90, 'p2_seen' => microtime(true),
        ];
        $room->save();

        app(RoomController::class)->tickClock($room->fresh(), null);

        $room->refresh();
        $this->assertNull($room->clock['end']);          // saat dururken de ABANDON yok
        $this->assertSame('playing', $room->status);
        $this->assertNull($room->p1_result);
    }

    public function test_leave_does_not_forfeit_bot_match(): void
    {
        // KÖK FIX (ozkaraoglu588 L12 tekrarlı sahte kayıp): leave() sekme-kapama/gezinme sendBeacon'ı
        // bot maçında winner=other(p1)=p2 yazıp insanı ANINDA bota HÜKMEN kaybettiriyordu (tickClockCore
        // guard'ı bu yolu kapsamıyordu). Paylaşılan applyClockEnd guard'ı: bot ABANDON -> no-contest.
        $this->botRoom('white', [3, 1]); // oda kodu BOTAA (misafir/token yetkili)

        $this->postJson('/api/rooms/BOTAA/leave', ['token' => 'human-tok'])->assertOk();

        $room = Room::where('code', 'BOTAA')->first();
        $this->assertSame('finished', $room->status);
        $this->assertNull($room->p1_result);    // insana "lost" YAZILMADI (no-contest)
        $this->assertNull($room->p2_result);     // bota "won" YAZILMADI
        $this->assertDatabaseMissing('match_results', ['room_code' => 'BOTAA']);
    }

    public function test_bot_offers_double_via_gnubg(): void
    {
        config()->set('gnubg.url', 'http://gnubg.test');
        // gnubg 'Double, take' -> bot (sırası botta, zar atmadan) küp teklif eder.
        Http::fake(['gnubg.test/analyze' => Http::response(['cube' => ['proper' => 'Double, take']])]);
        $this->cubeRoom('black'); // sıra botta

        $res = $this->postJson('/api/rooms/BOTCU/bot', ['token' => 'human-tok'])->assertOk();
        $res->assertJsonPath('bot.0.cubeOffer', true);
        $res->assertJsonPath('bot.0.match.cube.pending', 'black');

        $room = Room::where('code', 'BOTCU')->first();
        $this->assertSame('black', $room->server_match['cube']['pending']); // teklif kaydedildi
    }

    public function test_botnudge_recovers_when_gnubg_returns(): void
    {
        config()->set('validator.url', 'http://validator.test');
        // Sıra botta, bot henüz oynamadı (gnubg önce yoktu) — şimdi geri geldi.
        $this->fakeBot([['from' => 0, 'to' => 3, 'die' => 3]]);
        Http::fake(['validator.test/validate' => Http::response(['valid' => true, 'state' => $this->turnState('white')])]);

        $this->botRoom('black', [3, 1]); // sıra botta, zar duruyor

        $res = $this->postJson('/api/rooms/BOTAA/bot', ['token' => 'human-tok'])->assertOk();
        $res->assertJsonPath('bot_status', 'played');
        $res->assertJsonPath('state.turn', 'white');       // güncel durum: bot oynadı, sıra insana
        $res->assertJsonPath('bot.0.state.turn', 'white');
    }

    // ---- MOTOR KİLİT DIŞINDA (L12 ~7sn analiz oda kilidini tutup 1205 Lock wait timeout yaratıyordu) ----

    public function test_bot_engine_runs_outside_room_lock(): void
    {
        $base = DB::transactionLevel(); // RefreshDatabase'in kendi tx'i (sıfır olmayabilir)
        $engineLevel = null;
        $validatorLevel = null;
        $bot = $this->fakeBot([['from' => 0, 'to' => 3, 'die' => 3]]);
        $bot->hook = function () use (&$engineLevel) {
            $engineLevel = DB::transactionLevel();
        };
        config()->set('validator.url', 'http://validator.test');
        Http::fake(['validator.test/validate' => function () use (&$validatorLevel) {
            $validatorLevel = DB::transactionLevel();

            return Http::response(['valid' => true, 'state' => $this->turnState('white')]);
        }]);
        $this->botRoom('black', [3, 1]);

        $this->postJson('/api/rooms/BOTAA/bot', ['token' => 'human-tok'])->assertOk()
            ->assertJsonPath('bot_status', 'played')
            ->assertJsonPath('bot.0.state.turn', 'white');

        $this->assertSame($base, $engineLevel, 'motor çağrısı açık transaction/oda kilidi içinde olmamalı');
        $this->assertSame($base, $validatorLevel, 'validator HTTP çağrısı da oda kilidi dışında olmalı');
    }

    public function test_stale_bot_decision_is_not_applied_after_resign(): void
    {
        $validatorCalls = 0;
        $bot = $this->fakeBot([['from' => 0, 'to' => 3, 'die' => 3]]);
        // Motor düşünürken insan pes etti (maç bitti) -> bayat karar UYGULANMAMALI.
        $bot->hook = function () {
            $room = Room::where('code', 'BOTAA')->first();
            $sm = $room->server_match;
            $sm['done'] = true;
            $sm['winner'] = 'black';
            $room->server_match = $sm;
            $room->server_version = (int) $room->server_version + 1;
            $room->save();
        };
        config()->set('validator.url', 'http://validator.test');
        Http::fake(['validator.test/validate' => function () use (&$validatorCalls) {
            $validatorCalls++;

            return Http::response(['valid' => true, 'state' => $this->turnState('white')]);
        }]);
        $this->botRoom('black', [3, 1]);

        $res = $this->postJson('/api/rooms/BOTAA/bot', ['token' => 'human-tok'])->assertOk();
        $this->assertSame([], $res->json('bot'));
        $this->assertSame(1, $validatorCalls); // kilitsiz doğrulandı ama sonuç faz C'de ATILDI

        $room = Room::where('code', 'BOTAA')->first();
        $this->assertSame('black', $room->server_state['turn']);      // bot hamlesi uygulanmadı
        $this->assertSame(1, (int) $room->server_match['turns']);
        $this->assertSame(6, (int) $room->server_version);            // yalnız "pes" bump'ı
    }

    public function test_stale_bot_decision_is_recomputed_and_dice_rolled_once(): void
    {
        $calls = 0;
        $seenDice = [];
        $bot = $this->fakeBot([['from' => 0, 'to' => 3, 'die' => 3]]);
        // İlk motor çağrısı sırasında oda değişir (başka aksiyon) -> karar atılır, yeniden hesaplanır.
        $bot->hook = function (array $state) use (&$calls, &$seenDice) {
            $calls++;
            $seenDice[] = $state['dice'];
            if ($calls === 1) {
                $room = Room::where('code', 'BOTAA')->first();
                $room->server_version = (int) $room->server_version + 1;
                $room->save();
            }
        };
        config()->set('validator.url', 'http://validator.test');
        Http::fake(['validator.test/validate' => Http::response(['valid' => true, 'state' => $this->turnState('white')])]);
        $this->botRoom('black', []); // sıra botta, ZAR YOK -> bot zar atacak

        $res = $this->postJson('/api/rooms/BOTAA/bot', ['token' => 'human-tok'])->assertOk();
        $res->assertJsonPath('bot_status', 'played');
        $this->assertCount(1, $res->json('bot'));
        $this->assertSame(2, $calls);

        $room = Room::where('code', 'BOTAA')->first();
        $this->assertSame(1, (int) $room->dice_roll_index);           // zar TEK kez atıldı
        $this->assertCount(1, $room->dice_rolls);
        $this->assertSame($seenDice[0], $seenDice[1]);                // önizleme deterministik
        $this->assertSame($room->dice_rolls[0]['dice'], $seenDice[1]); // motorun gördüğü = atılan zar
        $this->assertSame($seenDice[1], $res->json('bot.0.rollState.dice'));
        $this->assertSame('white', $room->server_state['turn']);
    }

    public function test_bot_cube_response_engine_runs_outside_lock_and_skips_stale(): void
    {
        $base = DB::transactionLevel();
        $gnubgLevel = null;
        config()->set('gnubg.url', 'http://gnubg.test');
        // gnubg düşünürken insan pes eder -> teklif artık beklemiyor; botun 'drop'u uygulanmamalı.
        Http::fake(['gnubg.test/analyze' => function () use (&$gnubgLevel) {
            $gnubgLevel = DB::transactionLevel();
            $room = Room::where('code', 'BOTCU')->first();
            $sm = $room->server_match;
            $sm['done'] = true;
            $sm['cube']['pending'] = null;
            $room->server_match = $sm;
            $room->server_version = (int) $room->server_version + 1;
            $room->save();

            return Http::response(['cube' => ['proper' => 'Double, pass']]);
        }]);
        $this->cubeRoom('white');

        $res = $this->command('BOTCU', 'human-tok', '/api/rooms/BOTCU/cube/offer')->assertOk();
        $this->assertSame($base, $gnubgLevel, 'küp kararı oda kilidi dışında alınmalı');
        $this->assertNull($res->json('bot_cube'));

        $room = Room::where('code', 'BOTCU')->first();
        $this->assertSame(0, (int) $room->server_match['score']['white']); // drop UYGULANMADI
        $this->assertSame(1, (int) $room->server_match['cube']['value']);
    }

    public function test_stale_bot_cube_response_is_recomputed(): void
    {
        $calls = 0;
        config()->set('gnubg.url', 'http://gnubg.test');
        // 1. gnubg yanıtı sırasında oda değişir (teklif hâlâ bekliyor) -> 'take' bayat, ATILMALI;
        // motor güncel görüntüyle yeniden sorulur, 2. yanıt ('drop') uygulanır (kör TAKE değil).
        Http::fake(['gnubg.test/analyze' => function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                $room = Room::where('code', 'BOTCU')->first();
                $room->server_version = (int) $room->server_version + 1;
                $room->save();

                return Http::response(['cube' => ['proper' => 'Double, take']]);
            }

            return Http::response(['cube' => ['proper' => 'Double, pass']]);
        }]);
        $this->cubeRoom('white');

        $res = $this->command('BOTCU', 'human-tok', '/api/rooms/BOTCU/cube/offer')->assertOk();
        $this->assertSame(2, $calls);
        $res->assertJsonPath('bot_cube', 'drop');

        $room = Room::where('code', 'BOTCU')->first();
        $this->assertSame(1, (int) $room->server_match['score']['white']);
        $this->assertSame(1, (int) $room->server_match['cube']['value']);
    }
}

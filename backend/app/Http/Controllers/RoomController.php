<?php

namespace App\Http\Controllers;

use App\Console\Commands\TourneyBots;
use App\Events\RoomUpdated;
use App\Jobs\SendPushJob;
use App\Jobs\WarmMatchAnalysisJob;
use App\Models\ChatReport;
use App\Models\Commission;
use App\Models\MatchMove;
use App\Models\MatchResult;
use App\Models\Notification;
use App\Models\Room;
use App\Models\RoomCommand;
use App\Models\Setting;
use App\Models\TeamMember;
use App\Models\Tournament;
use App\Models\User;
use App\Services\BotMoveService;
use App\Services\BotUnavailableException;
use App\Services\FairDiceService;
use App\Services\MatchClock;
use App\Services\MoveValidatorService;
use App\Services\WalletService;
use App\Support\AvatarStore;
use App\Support\Backgammon;
use App\Support\ChatModeration;
use App\Support\ForfeitLoss;
use App\Support\MatchFinalize;
use App\Support\MoveNotation;
use App\Support\RatingPolicy;
use App\Support\RoomAccess;
use App\Support\SeededOpening;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RoomController extends Controller
{
    // PARA OYUNU (Tek Oyun) KÜP: Tek Oyun = sabit bahis + tek oyun (target 1) ama küp CANLI.
    // Küp tavanı 16 (standart 64 değil). En kötü ödeme = stake × 16(küp) × 3(backgammon) = stake × 48.
    // Giriş şartı + escrow bu en kötü senaryoyu baştan rezerve eder -> küp kaçıncıya çıkarsa çıksın
    // kazanan TAM ödenir (per-double bakiye kontrolü gerekmez). Para oyunu = stake>0 && bet_pct==0 && target<=1.
    private const MONEY_CUBE_MAX = 16;

    private const MONEY_WORST_MULT = 48; // = MONEY_CUBE_MAX × 3 (backgammon)

    // Bitmiş-ama-kazanansız bahisli oda bu kadar dk ESKİYSE settleRoom onu HÜKÜMSÜZ (void) sayar:
    // kazanan kalıcı çözülemez (abort/çift-terk) -> transfer yok, rezerv bırak + settled=1. Canlı yeni
    // biten maç (server_match yazımı ~sn) bu eşiğin altında kalır -> yanlışlıkla void edilmez.
    private const VOID_GRACE_MIN = 60;

    // DÜELLO (sabit stake, duel=true) hızlı + anlık-sonuçlu olduğundan void grace'i kısa: yarım kalan
    // düello en geç bu kadar dk'da temizlenir (blok penceresi STALE_UNSETTLED_MIN=15 ile hizalı).
    private const VOID_GRACE_DUEL_MIN = 15;

    // POLL YAZIM THROTTLE (anlık yavaşlık / DB yük fix): her poll (~1.2sn) presence _seen için
    // ağır `rooms.clock` JSON'unu yazıyordu (eski 4sn -> turnuvada N oyuncu × ~0.25 yazım/sn).
    // _seen yalnız presence (terk) tespiti için gerekir; eşik MatchClock::PRESENCE_TIMEOUT (45sn).
    // 15sn'de bir yazmak 3× pay bırakır (terk tespiti etkilenmez) ve poll kaynaklı rooms yazımını
    // ~4× azaltır. Komut yolu (stampActed/driveAuthoritativeClock) _seen'i zaten anında tazeler.
    private const PRESENCE_WRITE_THROTTLE_S = 15.0;

    // HOST TERK EŞİĞİ (sn): davetli/arkadaş odasında p2 katılırken oda sahibinin (p1) son
    // aktivitesi (users.last_seen) bundan eski ise "ayrılmış" sayılır -> maç BAŞLAMAZ. Canlı host
    // global /ping (10sn) + enter() ile last_seen'i en çok ~20sn bayat tutar; 30sn pay bırakır
    // (canlı host yanlış-engellenmez) ve terk eden host'u maç başlamadan yakalar. Bkz enter() 58MJ7
    // kök fix. enter() TEK an'a bakar (host, kabulden hemen önce gittiyse maç yine başlayabilir);
    // runtime backstop (applyClockEnd no-contest) deliği tamamlar: davet/arkadaş odasında hiç
    // görünmemiş/oynamamış host hükmen kaybetse de galip RATING KAZANMAZ.
    private const HOST_PRESENCE_MAX_S = 30;

    // BOT ODASI TERK PENCERESİ (sn): bot maçı insanı hükmen kaybettirmez (bot gerçek rakip değil)
    // -> insan çıkınca oda sonsuza 'playing' kalır. Bu pencere boyunca (insanın son GERÇEK oyun
    // poll'u = clock p1_seen) banner'da "Devam Eden Maç" GÖSTERİLİR (insan DÖNEBİLİR); aşılırsa oda
    // no-contest kapatılır (ceza yok) -> hayalet + "Maça dön" siyah ekranı biter. Homepage poll'u
    // bot odasının _seen'ini TAZELEMEZ (pencere gerçek oyun yokluğunu ölçsün). Kullanıcı: 2 dk.
    private const BOT_ABANDON_S = 120;

    // MİNİMUM EFEKTİF BAHİS (coin). Tüm bahisli-maç giriş noktaları bunu uygular -> düşük bakiyenin
    // yüzdesi 0'a yuvarlanıp "bedava para maçı" açan açık kapanır. Admin MIN_STAKE env ile ezer.
    private function minStake(): int
    {
        return (int) config('game.min_stake', 10);
    }

    // Yüzde bahiste bir oyuncunun EFEKTİF bahsi = floor(kullanılabilir_bakiye × % / 100). settle
    // (pct_stake_snapshot) ile AYNI formül -> giriş kontrolü ile ödeme tutarı tutarlı kalır.
    private function pctStake(int $available, int $betPct): int
    {
        return (int) floor(max(0, $available) * $betPct / 100);
    }

    // Benzersiz 6-haneli sayisal oda/mac kodu (tek kaynak: Room::newCode).
    private function generateCode(): string
    {
        return Room::newCode();
    }

    /**
     * C1: Kullanıcının SONUÇLANMAMIŞ (settled=false) bir bahisli maçı (stake>0 veya bet_pct>0) var mı?
     * Yalnız 'playing' DEĞİL, 'finished-ama-settle-olmamış' da sayılır (KÖK FIX): oyun bitip settle
     * gecikirken (client-drop / backstop penceresi) kullanıcı İKİNCİ bir bahisli maça girip aynı
     * coin'leri iki maça stake'liyordu -> ilk maç settle olunca ikincisi "underwater" kalıp settlement
     * deadlock'una düşüyordu (yasar1729 vakası). Artık ilk bahisli maç settle olana dek yenisi açılamaz.
     * GÜVENLİ: settle-olmamış odalar backstop + kısmi-settle ile ~2dk'da kapanır -> blok KALICI değil.
     * STAKED FRIENDLY DAHİL (32f3d219e sonrası): davet %-bahis / düello GERÇEK coin taşır + artık settle
     * olur -> double-stake exploitini kapatmak için bunlar da SAYILIR (eski `mode != friendly` muafiyeti,
     * "coin taşımaz" varsayımı artık yanlış, KALDIRILDI). Bahissiz friendly zaten stake/bet_pct filtresiyle
     * elenir. bot (bot_match_fee peşin; settle yok) HARİÇ: yoksa kalıcı bloklar.
     * ⚠ 'finished' dalı ZAMAN SINIRLI: settle akışı taze (~dk), ama kazananı-belli-olmayan/terk edilmiş
     * ESKİ finished odalar hiç settle olmaz (server_winner NULL) -> settled=0 kalıcı. Zamansız sayarsak
     * o mezarlar katılımcılarını SONSUZA bloklar (124 kullanıcı vakası). Son STALE_UNSETTLED_MIN dk ile
     * sınırlı -> exploit penceresi (dk) tam kapsanır, ölü mezarlar bloklamaz.
     */
    private const STALE_UNSETTLED_MIN = 15;

    private function userInUnsettledStakedMatch(?int $uid, ?int $excludeRoomId = null): bool
    {
        if (! $uid) {
            return false;
        }

        return Room::where(function ($q) {
            // playing: aktif maç, her zaman sayılır. finished: yalnız settle HENÜZ akıştaysa (taze).
            $q->where('status', 'playing')
                ->orWhere(fn ($q2) => $q2->where('status', 'finished')
                    ->where('updated_at', '>=', now()->subMinutes(self::STALE_UNSETTLED_MIN)));
        })
            ->where('settled', false)
            ->where('bot', false)
            ->whereNotNull('p1_user_id')
            ->whereNotNull('p2_user_id')
            ->when($excludeRoomId, fn ($q) => $q->where('id', '!=', $excludeRoomId))
            ->where(function ($q) {
                $q->where('stake', '>', 0)->orWhere('bet_pct', '>', 0);
            })
            ->where(function ($q) use ($uid) {
                $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid);
            })
            ->exists();
    }

    /**
     * Kullanıcının BİTMİŞ ama settled=0 bahisli odalarını sunucuda hemen kapatmayı dener
     * (matches:backstop-settle'ın yaptığının aynısı; settleRoom idempotent + server-otoriter).
     * Best-effort: 409 (snapshot yok / bakiye yetersiz) yutulur -> oda pending kalır, guard bloklar.
     */
    private function settleFinishedStakedRooms(int $uid): bool
    {
        $rooms = Room::where('status', 'finished')
            ->where('settled', false)
            ->where(fn ($q) => $q->where('stake', '>', 0)->orWhere('bet_pct', '>', 0))
            ->where(fn ($q) => $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid))
            ->where('updated_at', '>=', now()->subMinutes(self::STALE_UNSETTLED_MIN))
            ->limit(5)
            ->get();
        foreach ($rooms as $room) {
            try {
                $this->settleRoom($room);
            } catch (\Throwable $e) {
                // pending -> cron tekrar dener; kullanıcıya guard mesajı döner.
            }
        }

        return $rooms->isNotEmpty();
    }

    /**
     * Kullanıcı ŞU AN oynanan (bahisli olsun olmasın) başka bir odada katılımcı mı?
     * "Aynı kullanıcı iki maçta" durumunu ve escrow'u atlayan kod-ile-katılma para-hilesini
     * engellemek için join()/enter() YENİ katılımcı dalında kullanılır. excludeRoomId = hedef oda
     * (kendi odasına yeni token'la yeniden bağlanan p1 bloklanmasın). uid null (misafir) -> false;
     * misafirin coin'i yok, hile riski yok.
     */
    private function userInAnyPlaying(?int $uid, ?int $excludeRoomId = null, bool $tournamentOnly = false): bool
    {
        if (! $uid) {
            return false;
        }

        $q = Room::where('status', 'playing')
            ->where('bot', false) // BOT maçı (stake=0, tek oyuncu) online-eşzamanlılık hilesini oluşturmaz
            ->when($excludeRoomId, fn ($q) => $q->where('id', '!=', $excludeRoomId))
            ->where(function ($q) use ($uid) {
                $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid);
            });
        if (! $tournamentOnly) {
            return $q->exists();
        }
        // TURNUVA ÖNCELİĞİ: turnuva odasına girişte YALNIZ başka bir turnuva odası (roomTargetKey
        // cache'li) engeller; casual maçlar engellemez (terk edilmiş sayılır). Oynanan oda sayısı
        // oyuncu başına küçüktür -> kod başına birkaç cache kontrolü ucuzdur.
        foreach ($q->pluck('code') as $playingCode) {
            if (Cache::has(TournamentController::roomTargetKey($playingCode))) {
                return true;
            }
        }

        return false;
    }

    // Kullanici bir maca BAGLANINCA (enter/join p2 ya da matchmaking eslesme) DIGER bekleyen
    // katilimlarini temizle: kendi mm_waiting havuz odalari + bekleyen davetleri (gelen/giden).
    // KÖK FIX "iki oyunda birden": havuzda beklerken (veya bekleyen davetle) baska bir daveti
    // kabul edince, eski havuz/davet aktif kalip ikinci oyuna cekiyordu. Committed oyuncu artik
    // baska havuzda/davette birakilmaz. exceptCode = yeni bagli olunan oda (dokunulmaz).
    // ponytail: enter/match commit'inden SONRA ayri sorgu -> genis pencereyi kapatir ama tam atomik
    // degil (es-anli match+accept sub-sn yarisinda userInAnyPlaying kalkani devreye girer).
    private function clearOtherPending(?int $userId, string $exceptCode): void
    {
        if (! $userId) {
            return;
        }
        Room::where('status', 'mm_waiting')
            ->where('p1_user_id', $userId)
            ->where('code', '!=', $exceptCode)
            ->delete();
        if (Schema::hasTable('game_invites')) {
            DB::table('game_invites')
                ->where('status', 'pending')
                ->where('room_code', '!=', $exceptCode)
                ->where(function ($q) use ($userId) {
                    $q->where('to_user_id', $userId)->orWhere('from_user_id', $userId);
                })
                ->update(['status' => 'expired', 'updated_at' => now()]);
        }
    }

    /**
     * Bu kullanıcının bu odaya GEÇERLİ (bekleyen/kabul edilmiş) bir daveti var mı? PUANLI davet odası
     * mode='ranked' olduğundan RoomAccess::requiresAccount true döner ve davetliyi "eşleşme akışını
     * kullan" ile haksız bloklar (o guard matchmaking HAVUZU için); gerçek davetlisi bu kontrolü atlar.
     * Para/escrow odası davetle kurulmaz (stake=0) -> bu bypass yalnız ücretsiz davet odalarını kapsar.
     */
    private function hasPendingInvite(string $code, ?int $userId): bool
    {
        if (! $userId || ! Schema::hasTable('game_invites')) {
            return false;
        }

        return DB::table('game_invites')
            ->where('room_code', $code)
            ->where('to_user_id', $userId)
            ->whereIn('status', ['pending', 'accepted'])
            ->where('created_at', '>', now()->subMinutes(10))
            ->exists();
    }

    /**
     * Bir odanın oyuncu başına REZERVE edilen escrow tutarı. Para oyununda (Tek Oyun: sabit bahis +
     * target 1, küp canlı) en kötü senaryo = stake × 48 (küp 16 × backgammon 3); diğer sabit-stake
     * maçlarda = stake. REZERV + BIRAKMA tüm yollarda AYNI tutarı kullanmalı (yoksa coins_reserved sızar).
     */
    private function escrowAmount(Room $room): int
    {
        $target = (int) (($room->server_match['target'] ?? null) ?? $room->target ?? 1);
        // DÜELLO: düz sabit stake (küp coine YANSIMAZ) -> ×1 rezerve. Para oyununda (Tek Oyun) ×48.
        $isDuel = (bool) ($room->duel ?? false);
        $isMoney = (int) $room->stake > 0 && (int) $room->bet_pct === 0 && $target <= 1 && ! $isDuel;

        return (int) $room->stake * ($isMoney ? self::MONEY_WORST_MULT : 1);
    }

    /**
     * ESCROW BIRAK: bu odanın rezerve edilmiş stake'ini iki oyuncudan serbest bırak. IDEMPOTENT
     * (escrowed true->false tek claim). Coin DÜŞMEZ/EKLENMEZ; yalnız coins_reserved azalır -> hiçbir
     * yol kaçsa bile coin KAYBOLMAZ (en fazla geçici kilitli). Settle sonrası + abort/cleanup öncesi çağrılır.
     */
    private function releaseEscrow(Room $room): void
    {
        if (! Schema::hasColumn('rooms', 'escrowed') || ! $room->escrowed) {
            return;
        }
        $stake = $this->escrowAmount($room); // para oyununda ×48 (rezervle AYNI tutar)
        DB::transaction(function () use ($room, $stake) {
            // Idempotent: yalnız ilk çağrı escrowed'u false yapıp rezervi bırakır.
            $claimed = Room::where('id', $room->id)->where('escrowed', true)->update(['escrowed' => false]);
            if (! $claimed || $stake <= 0) {
                return;
            }
            $uids = array_values(array_unique(array_filter([$room->p1_user_id, $room->p2_user_id])));
            sort($uids);
            foreach ($uids as $uid) {
                $u = User::lockForUpdate()->find($uid);
                if ($u) {
                    $u->coins_reserved = max(0, (int) ($u->coins_reserved ?? 0) - $stake);
                    $u->save();
                }
            }
        });
    }

    // Oda olustur
    public function create(Request $request)
    {
        $this->cleanupStale();
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:40'],
            'rating' => ['nullable', 'integer', 'min:100', 'max:4000'],
            'avatar' => ['nullable', 'string', 'max:300000'],
            'time_control' => ['nullable', 'string', 'in:casual,normal,speed'],
            // Arkadas odasi/davet: FriendGameSetup 3-25 sunar, davet (PresenceController) 1-25 kabul
            // eder. Eskiden burada 1-11 kaldigi icin 13+ davet "The selected target is invalid" ile
            // oda kuramiyordu. (Eslestirme havuzu 1-11'de kalir: create'in targets.* kurali ayri.)
            'target' => ['nullable', 'integer', 'min:1', 'max:25'],
            'unrated' => ['nullable', 'boolean'], // puansız arkadaş maçı
            'classic' => ['nullable', 'boolean'], // Klasik Tavla (küp yok + mars=2)
            // Yüzde bahis: potsuz maç YASAK (kullanıcı direktifi) -> gelmezse/0 ise min %10.
            // p2 join()'inde pct_stake_snapshot üretilir (enter ile aynı).
            'bet_pct' => ['nullable', 'integer', 'in:10,20,30,50,75,100'],
        ]);

        // MİNİMUM EFEKTİF BAHİS: davet odası potlu (min %10) -> host giriş yapmış olmalı ve
        // floor(bakiye×%/100) >= min_stake olmalı (yoksa snapshot 0'a düşer, oda bedava-para olur /
        // misafir host'ta rakip hiç katılamaz). Kesin tutar join/enter'da anlık snapshot'tan okunur.
        $inviteBetPct = (int) ($data['bet_pct'] ?? 10) ?: 10;
        if ($inviteBetPct > 0) {
            $host = $request->user('sanctum');
            $hostAvail = $host ? (int) (($host->coins ?? 0) - ($host->coins_reserved ?? 0)) : 0;
            if (! $host || $this->pctStake($hostAvail, $inviteBetPct) < $this->minStake()) {
                return $this->fail('Bahisli oda için en az '.$this->minStake().' coin değerinde bahis gerekir.', 422);
            }
        }

        $room = Room::create([
            'code' => $this->generateCode(),
            'p1_token' => $data['token'],
            'p1_user_id' => $request->user('sanctum')?->id, // avatar cerceve lookup
            'p1_name' => $data['name'],
            'p1_rating' => $data['rating'] ?? null,
            'p1_avatar' => AvatarStore::store($data['avatar'] ?? null), // base64 -> WebP URL (guest/eski istemci)
            'status' => 'waiting',
            'mode' => 'friendly', // davet kodlu ozel oda -> Dostluk maci
            'unrated' => (bool) ($data['unrated'] ?? false),
            'classic' => (bool) ($data['classic'] ?? false),
            'bet_pct' => (int) ($data['bet_pct'] ?? 10) ?: 10, // potsuz yok -> min %10
            'time_control' => MatchClock::normalizeMode($data['time_control'] ?? null),
            'target' => (int) ($data['target'] ?? 1),
            'version' => 0,
        ]);

        return response()->json(['room' => $room->toClient(), 'slot' => 'p1']);
    }

    // Bayat odalari temizle (cron gerekmez, erisimde firsatci calisir):
    // - mm_waiting: son yasam belirtisinden (owner poll heartbeat -> updated_at) 2 dk gecmis, eslesememis
    // - biten/terkedilmis odalar: 1 gunden eski
    private function cleanupStale(): void
    {
        try {
            $staleWaitingIds = Room::where('status', 'mm_waiting')
                ->whereNull('p2_token')
                ->where('updated_at', '<', now()->subMinutes(2)) // son yasam belirtisinden (show heartbeat) 2 dk
                ->pluck('id');
            if ($staleWaitingIds->isNotEmpty() && Schema::hasTable('active_money_match_claims')) {
                DB::table('active_money_match_claims')->whereIn('room_id', $staleWaitingIds)->delete();
            }
            Room::whereIn('id', $staleWaitingIds)->delete();
            // Terk edilmiş ÜCRETSİZ 'waiting' (friendly/özel) odalar (mm_waiting'den ayrı status):
            // rakip hiç girmemiş + stake'siz + 15 dk dokunulmamış -> sil (ekonomik oda ASLA).
            Room::reapAbandonedWaiting();
            // Eski (>1 gün) odalar. ESCROW: rezerve edilmiş (escrowed) varsa ÖNCE rezervi bırak
            // (terk edilmiş bahisli maçın coin'i kilitli kalmasın; idempotent). NOT: releaseEscrow
            // Eloquent update ile updated_at'i touch ediyor -> silinecek id'leri ÖNCE yakala, sonra
            // o id'lerle sil (aksi halde bırakılan oda "artık eski değil" olup delete'i kaçırırdı).
            // Economic rooms are retained until terminal settlement is confirmed. Deleting an
            // old escrowed or finished-unsettled room would destroy the payout/hold reference.
            Room::where('status', 'finished')
                ->where('settled', true)
                ->where('updated_at', '<', now()->subDay())
                ->delete();
            // ÖLÜ ODALI bekleyen davetleri temizle: odası artık 'waiting' değil (silinmiş/
            // başlamış/bitmiş) -> banner zaten göstermez (ping rooms-join) + respond joinable=false.
            // DB'de birikmesinler (ping 2dk penceresi ile cleanup 10dk arasındaki 'pending' cruft'ı
            // kapat). >2dk gate: davet-gönder anı "oda henüz kurulmadı" yarış penceresini KORU.
            DB::table('game_invites')
                ->where('status', 'pending')
                ->where('created_at', '<', now()->subMinutes(2))
                ->whereNotExists(function ($q) {
                    $q->from('rooms')
                        ->whereColumn('rooms.code', 'game_invites.room_code')
                        ->where('rooms.status', 'waiting');
                })
                ->update(['status' => 'expired', 'updated_at' => now()]);
            // Çok eski (>10dk) TÜM davetleri sil (hygiene backstop).
            DB::table('game_invites')
                ->where('created_at', '<', now()->subMinutes(10))
                ->delete();
        } catch (\Throwable $e) {
            // temizlik best-effort; hata olsa da akisi bozma ama sessizce yutma -> logla
            Log::warning('room.cleanupStale failed', ['err' => $e->getMessage()]);
        }
    }

    // Hizli eslesme: bekleyen biri varsa esle, yoksa havuza gir ve bekle.
    public function matchmaking(Request $request)
    {
        $authUser = $request->user('sanctum');
        if (! $authUser || $authUser->isBanned()) {
            return $this->fail('Eşleşme için aktif bir hesapla giriş yapmalısın.', $authUser ? 403 : 401);
        }
        $this->cleanupStale();
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:40'],
            'rating' => ['nullable', 'integer', 'min:100', 'max:4000'],
            'avatar' => ['nullable', 'string', 'max:300000'],
            'stake' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            // Tek Oyun: kabul edilen COKLU bahis (kesisen tutarla eslesir). Bos ise [stake]'e duser.
            'stakes' => ['nullable', 'array', 'max:20'],
            'stakes.*' => ['integer', 'min:0', 'max:1000000000'],
            // NOT: user_id ISTEMCIDEN alinmaz (guvenlik). Sanctum token'indan gelir; asagida
            // $authUser->id kullanilir. Bu yuzden burada validate/kabul EDILMEZ (olu parametre kaldirildi).
            // Seviye seçici: arayanın kabul ettiği rakip RATING aralığı. 0/yok = o yön serbest.
            'min_rating' => ['nullable', 'integer', 'min:0', 'max:4000'],
            'max_rating' => ['nullable', 'integer', 'min:0', 'max:4000'],
            'bet_pct' => ['nullable', 'integer', 'in:0,10,20,30,50,75,100'],
            'targets' => ['nullable', 'array'],
            'targets.*' => ['integer', 'in:1,3,5,7,9,11,13'],
            'time_control' => ['nullable', 'string', 'in:casual,normal,speed'],
            'classic' => ['nullable', 'boolean'], // Klasik Tavla (küp yok + mars=2): AYRI eşleşme havuzu
            // Oyun Arayanlar'dan HEDEFLI katilim: tiklanan arayanin user_id'si. Varsa YALNIZ o
            // oyuncunun bekleyen odasiyla eslesilir; bulunamazsa havuza DUSULMEZ (araya 3. sahis girmez).
            'opponent_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $stake = (int) ($data['stake'] ?? 0);
        // Kabul edilen bahisler (Tek Oyun coklu secim). Bos -> tek [stake]. Tekillestir + sirala.
        $stakes = array_values(array_unique(array_map('intval', $data['stakes'] ?? [])));
        sort($stakes);
        if (empty($stakes)) {
            $stakes = [$stake];
        }
        // Canlida migration henuz kosmadiysa 'stakes' kolonu olmayabilir -> ona YAZMA
        // (aksi halde SQLSTATE 42S22 "Unknown column 'stakes'" ile coker). Kolon yoksa
        // coklu secim tek temsile (en yuksek) duser; migrate --force sonrasi tam calisir.
        $hasStakesCol = Schema::hasColumn('rooms', 'stakes');
        // KLASIK TAVLA: ayrı eşleşme havuzu (klasik yalnız klasikle eşleşir). Kolon yoksa (migration
        // kosmadi) klasik oda zaten oluşamaz -> filtre atlanır (hata önlenir).
        $hasClassicCol = Schema::hasColumn('rooms', 'classic');
        $classic = (bool) ($data['classic'] ?? false);
        // BAĞIMSIZ Faz 1: bahisli (para) odalarda zarı sunucuya al. Kolon yoksa (migration
        // kosmadi) yazma -> SQLSTATE cokme onlenir; migrate --force sonrasi devreye girer.
        $hasDiceAuthCol = Schema::hasColumn('rooms', 'dice_authority');
        $minRating = (int) ($data['min_rating'] ?? 0);
        $maxRating = (int) ($data['max_rating'] ?? 0);
        // Canlida migration kosmadiysa kolon olmayabilir -> yazma/filtrelemede guard (stakes deseni).
        $hasOppCols = Schema::hasColumn('rooms', 'min_opp_rating');
        $betPct = (int) ($data['bet_pct'] ?? 0);
        // Oyun Arayanlar'dan HEDEFLI katilim: >0 ise aday havuzu TEK bu oyuncuya daraltilir
        // ve bulunamazsa havuza DUSULMEZ (asagida net hata) -> araya ucuncu sahis giremez.
        $opponentId = (int) ($data['opponent_id'] ?? 0);
        // Server-otoriter saat AYNI tempoyu gerektirir -> eslesme tempoyu da sart kosar.
        $timeControl = MatchClock::normalizeMode($data['time_control'] ?? null);
        // GUVENLIK: user_id ISTEMCIYE guvenilerek alinmaz. Dogrulanmis Sanctum token'indan
        // gelir (route auth middleware'i disinda olsa da bearer token gonderiliyor).
        // Aksi halde saldirgan baskasinin user_id'siyle bahis odasina girip settle'da onun
        // coin'ini riske atabilir/eritebilirdi. Giris yoksa userId null (yalnizca ucretsiz oyun).
        $userId = (int) $authUser->id;
        $data['name'] = $authUser->nickname;
        $data['rating'] = (int) ($authUser->rating ?? 1500);
        $data['avatar'] = $authUser->avatar;
        // Kabul edilen mac uzunluklari (kolay eslesme icin coklu). Bos -> tek oyun.
        $targets = array_values(array_unique(array_map('intval', $data['targets'] ?? [])));
        $targets = array_values(array_filter($targets, fn ($n) => in_array($n, [1, 3, 5, 7, 9, 11], true)));
        if (empty($targets)) {
            $targets = [1];
        }

        // Bahisli oyun (sabit stake VEYA % bahis): dogrulanmis giris + coin sart.
        // Coklu bahiste EN YUKSEK secilen tutari karsilayabilmeli (eslesme o tutarda olabilir).
        $maxStake = max($stakes);
        // POTSUZ MAÇ YASAK (kullanıcı direktifi): eşleşme havuzu insan-insandır (bot ayrı akış).
        // Hiç bahis yoksa (ne sabit stake ne % bahis) maç kurulamaz -> bedava maç engellenir.
        if ($maxStake === 0 && $betPct === 0) {
            return $this->fail('Potsuz maç kurulamaz; bir bahis oranı seç.', 422);
        }
        // PARA OYUNU (Tek Oyun: sabit bahis + target 1): küp CANLI -> en kötü (stake×48) baştan şart.
        $moneyMult = ($maxStake > 0 && $betPct === 0 && max($targets) <= 1) ? self::MONEY_WORST_MULT : 1;
        if ($maxStake > 0 || $betPct > 0) {
            if (! $authUser) {
                return $this->fail('Bahisli oyun için giriş yapmalısın.', 422);
            }
            // ANINDA İYİLEŞTİRME (C1 guard'ından ÖNCE, bakiye kontrolünden de ÖNCE): bitmiş ama
            // istemcisi settle'ı kaçırmış bahisli odayı sunucuda hemen kapat (canlı ölçüm: bahisli
            // maçların ~%25'i cron'u 2-4 dk bekliyordu -> oyuncu o arada "Henüz sonuçlanmamış bahisli
            // bir maçın var" alıyordu). Kazanan çözülemezse pending kalır, aşağıdaki guard yine bloklar.
            // Settle bakiyeyi değiştirir -> authUser tazelenir. Transaction DIŞINDA (kilit sırası güvenli).
            if ($this->settleFinishedStakedRooms($userId)) {
                $authUser = $authUser->fresh() ?? $authUser;
            }
            // KULLANILABİLİR bakiye = coins - coins_reserved (escrow). Rezerve edilmiş coin yeni
            // bahse sayılmaz (o an başka maçta kilitli). Para oyununda en kötü (×48) karşılanmalı.
            $avail = (int) (($authUser->coins ?? 0) - ($authUser->coins_reserved ?? 0));
            // MİNİMUM EFEKTİF BAHİS: sabit bahiste stake, yüzde bahiste floor(bakiye×%/100) >= min_stake.
            $effective = $betPct > 0 ? $this->pctStake($avail, $betPct) : $maxStake;
            if ($effective < $this->minStake()) {
                return $this->fail('Bahisli maç için en az '.$this->minStake().' coin değerinde bahis gerekir.', 422);
            }
            if ($avail < max($maxStake * $moneyMult, 1)) {
                return $this->fail('Yetersiz coin.', 422);
            }
            // C1: Henüz SONUÇLANMAMIŞ (oynanan VEYA bitmiş-ama-settle-olmamış) bahisli bir maçı varsa
            // yeni bahisli arama/eşleşme REDDEDİLİR -> aynı coin'leri iki maça stake'leyip underwater
            // deadlock oluşturan eşzamanlı bahisli maçlar kapanır (tek aktif bahisli maç; yasar1729 kökü).
            if ($this->userInUnsettledStakedMatch($userId)) {
                return $this->fail('Henüz sonuçlanmamış bahisli bir maçın var. Önce onun bitip hesaplanmasını bekle.', 422);
            }
        }

        // C2: OYNANAN (bahisli ya da ücretsiz) bir maçın varken yeni eşleşme arama REDDEDİLİR ->
        // "oynarken eşleşip ikinci oyuna düşme" kapanır. Kendi mm_waiting havuzun 'playing' DEĞİL
        // -> havuzu yeniden yoklama engellenmez; yalnız GERÇEKTEN süren maç engeller. (Davet/enter
        // yolu zaten userInAnyPlaying ile korunuyordu; matchmaking'in ücretsiz yolunda eksikti.)
        if ($this->userInAnyPlaying($userId)) {
            return $this->fail('Zaten devam eden bir maçın var. Önce onu bitir.', 409);
        }

        // Zaten havuzda bekleyen kendi odam (ayni kategori) varsa: bahis secimi AYNIysa don,
        // FARKLIysa eskiyi kaldir (orphan bekleyen oda kalmasin) -> yeni secimle yeniden aranir.
        $mine = Room::where('status', 'mm_waiting')
            ->where('p1_user_id', $userId)
            ->where('bet_pct', $betPct)
            ->where('time_control', $timeControl)
            ->when($hasClassicCol, fn ($q) => $q->where('classic', $classic))
            ->first();
        if ($mine) {
            $mineStakes = is_array($mine->stakes) ? array_values(array_map('intval', $mine->stakes)) : [(int) $mine->stake];
            sort($mineStakes);
            if ($mineStakes === $stakes) {
                // Aynı aramayı yeniden pollarken seviye aralığı DEĞİŞMİŞ olabilir ("Aralığı genişlet"
                // / "Tüm seviyelere aç") -> odayı iptal etmeden güncelle, sonra döndür.
                if ($hasOppCols) {
                    $newMin = $minRating > 0 ? $minRating : null;
                    $newMax = $maxRating > 0 ? $maxRating : null;
                    if ((int) $mine->min_opp_rating !== (int) $newMin || (int) $mine->max_opp_rating !== (int) $newMax) {
                        $mine->update(['min_opp_rating' => $newMin, 'max_opp_rating' => $newMax]);
                    }
                }

                return response()->json(['room' => $mine->toClient(), 'slot' => 'p1', 'matched' => false]);
            }

            return $this->fail('Zaten aktif bir eşleşme bekliyorsun. Önce onu iptal et.', 409);
        }

        // Ayni bahis/kategorili bekleyen adaylar; min puan filtresi (tek yonlu).
        // Uzunluk KESISIMI olan ilk (en eski) rakip secilir -> coklu secim = kolay eslesme.
        // ATOMIK: aday secimi (lockForUpdate) + rakibe yazma TEK transaction icinde olmali,
        // aksi halde kilit hemen birakilir ve iki es zamanli istek ayni bekleyen odayi
        // rakip secip ikisi de p2'ye yazabilir (cift eslesme / bahis tutarsizligi).
        $opponent = DB::transaction(function () use ($data, $stakes, $betPct, $minRating, $maxRating, $hasOppCols, $targets, $userId, $timeControl, $classic, $hasClassicCol, $opponentId) {
            $requester = User::lockForUpdate()->find($userId);
            if (! $requester || $requester->isBanned() || Room::userHasActiveMoneyMatch($userId)) {
                return null;
            }
            // Bahis KOLONUYLA filtrelemiyoruz: aday listesiyle KESISIM kontrol edilir (coklu secim).
            $q = Room::where('status', 'mm_waiting')
                ->where('bet_pct', $betPct)
                ->where('time_control', $timeControl) // yalnizca ayni tempo
                ->when($hasClassicCol, fn ($qq) => $qq->where('classic', $classic)) // Klasik<->Klasik ayrı havuz
                ->whereNotNull('p1_user_id')
                ->where('p1_user_id', '!=', $userId)
                ->when($opponentId > 0, fn ($qq) => $qq->where('p1_user_id', $opponentId)) // HEDEFLI: yalniz tiklanan arayan
                ->whereNull('p2_token');
            // Seviye seçici KARŞILIKLI: (a) adayın rating'i arayanın istediği [min,max] içinde;
            // (b) arayanın rating'i adayın kayıtlı [min_opp,max_opp] aralığında. null = o yön serbest.
            if ($minRating > 0) {
                $q->where('p1_rating', '>=', $minRating);
            }
            if ($maxRating > 0) {
                $q->where('p1_rating', '<=', $maxRating);
            }
            if ($hasOppCols) {
                $reqRating = (int) ($data['rating'] ?? 1500);
                $q->where(fn ($w) => $w->whereNull('min_opp_rating')->orWhere('min_opp_rating', '<=', $reqRating));
                $q->where(fn ($w) => $w->whereNull('max_opp_rating')->orWhere('max_opp_rating', '>=', $reqRating));
            }
            $candidates = $q->orderBy('created_at')->lockForUpdate()->get();

            foreach ($candidates as $cand) {
                // A banned/deleted waiting account cannot be admitted as an opponent.
                $host = User::find($cand->p1_user_id);
                if (! $host || $host->isBanned()) {
                    continue;
                }
                // The candidate row is locked above, so it cannot be admitted twice. A stale
                // second active room is still rejected; the host row is deliberately not locked
                // here to avoid cross-user lock inversion between two matching requests.
                if (Room::userHasActiveMoneyMatch((int) $cand->p1_user_id, (int) $cand->id)) {
                    continue;
                }
                // Uzunluk KESISIMI
                $candTargets = is_array($cand->targets) ? $cand->targets : [1];
                $commonTargets = array_values(array_intersect($candTargets, $targets));
                if (empty($commonTargets)) {
                    continue;
                }
                // Bahis KESISIMI (coklu secim): ortak tutarlardan EN YUKSEGI anlasilir.
                $candStakes = is_array($cand->stakes) ? array_map('intval', $cand->stakes) : [(int) $cand->stake];
                $commonStakes = array_values(array_intersect($candStakes, $stakes));
                if (empty($commonStakes)) {
                    continue;
                }
                $agreedStake = max($commonStakes);
                // PARA OYUNU (sabit bahis + target 1): küp canlı -> en kötü (stake×48) baştan şart.
                $candMoneyMult = ($agreedStake > 0 && $betPct === 0 && max($commonTargets) <= 1) ? self::MONEY_WORST_MULT : 1;
                $reserveAmt = $agreedStake * $candMoneyMult; // escrow + bakiye kontrolü bu tutarla
                // Bekleyen oyuncu anlasilan tutari (para oyununda en kötü ×48) HALA karsilayabiliyor mu?
                if ($agreedStake > 0 && $cand->p1_user_id) {
                    $candCoins = (int) (User::where('id', $cand->p1_user_id)->value('coins') ?? 0);
                    if ($candCoins < $reserveAmt) {
                        continue;
                    }
                }
                // C1: eşzamanlı bahisli maç YOK. Aday (p1) VEYA arayan (userId) henüz SONUÇLANMAMIŞ
                // (oynanan/bitmiş-settle-olmamış) bir bahisli maçtaysa bu eşleşmeyi atla (create-time
                // guard yarışına karşı transaction-içi).
                if (($agreedStake > 0 || $betPct > 0)
                    && ($this->userInUnsettledStakedMatch($cand->p1_user_id) || $this->userInUnsettledStakedMatch($userId))) {
                    continue;
                }
                // ESCROW (rezervasyon): SABİT bahis -> iki oyuncunun stake'ini REZERVE et (coins DÜŞMEZ).
                // Kullanılabilir bakiye (coins - coins_reserved) < stake ise eşleşme YAPMA (o an başka
                // yere ayrılmış olabilir). Atomik: tx içinde, deadlock için user'lar sıralı-id kilitli.
                // Böylece kaybeden stake'i maç sırasında harcayamaz -> settle her zaman TAM öder.
                if (($agreedStake > 0 || $betPct > 0) && $cand->p1_user_id && $userId) {
                    $uids = [(int) $cand->p1_user_id, (int) $userId];
                    sort($uids);
                    $lk = [];
                    foreach ($uids as $uid) {
                        $lk[$uid] = User::lockForUpdate()->find($uid);
                    }
                    $p1u = $lk[$cand->p1_user_id] ?? null;
                    $p2u = $lk[$userId] ?? null;
                    $avail = fn ($u) => (int) (($u->coins ?? 0) - ($u->coins_reserved ?? 0));
                    $p1Available = $p1u ? $avail($p1u) : 0;
                    $p2Available = $p2u ? $avail($p2u) : 0;
                    // MİNİMUM EFEKTİF BAHİS: sabit bahiste agreedStake, yüzde bahiste her iki oyuncunun
                    // floor(bakiye×%/100) değeri min_stake altındaysa eşleşme YOK (bedava-para açığı).
                    $minStake = $this->minStake();
                    if (! $p1u || ! $p2u
                        || ($agreedStake > 0 && ($agreedStake < $minStake || $p1Available < $reserveAmt || $p2Available < $reserveAmt))
                        || ($betPct > 0 && ($this->pctStake($p1Available, $betPct) < $minStake || $this->pctStake($p2Available, $betPct) < $minStake))) {
                        continue; // biri min bahsi/kullanılabilir bakiyeyi karşılayamıyor -> bu eşleşme yok
                    }
                    if ($agreedStake > 0 && Schema::hasColumn('users', 'coins_reserved')) {
                        // Para oyununda en kötü senaryo (stake×48) rezerve edilir -> küp kaça çıkarsa
                        // çıksın kazanan tam ödenir. settle AYNI tutarı bırakır (drift olmaz).
                        $p1u->coins_reserved = (int) ($p1u->coins_reserved ?? 0) + $reserveAmt;
                        $p2u->coins_reserved = (int) ($p2u->coins_reserved ?? 0) + $reserveAmt;
                        $p1u->save();
                        $p2u->save();
                        $cand->escrowed = true;
                    }
                    if ($betPct > 0) {
                        $cand->server_match = [
                            'pct_stake_snapshot' => [
                                (string) $cand->p1_user_id => (int) floor($p1Available * $betPct / 100),
                                (string) $userId => (int) floor($p2Available * $betPct / 100),
                            ],
                        ];
                    }
                }
                $cand->p2_token = $data['token'];
                $cand->p2_user_id = $userId;
                $cand->p2_name = $data['name'];
                $cand->p2_rating = $data['rating'] ?? null;
                $cand->p2_avatar = AvatarStore::store($data['avatar'] ?? null); // base64 -> WebP URL (poll gövdesi şişmesin)
                $cand->stake = $agreedStake;   // anlasilan sabit bahis (settle bunu kullanir)
                $cand->target = max($commonTargets); // ortak uzunluklardan en uzunu
                $cand->status = 'playing';
                // Eşleşme, bekleme durumundan oynanan duruma geçişte gerçek bir oda
                // değişikliğidir. Poll istemcisi mevcut sürümü gönderdiğinde bu geçiş
                // 204'e düşmemeli; aksi halde p1 rakibin bağlandığını hiç öğrenemez.
                $cand->version = (int) $cand->version + 1;
                // Faz 2: iki oyuncu da belli -> TAM otorite mi? (global staked VEYA test allow-list).
                // Öyleyse authoritative=true (Faz 1 dice_authority'nin YERİNE geçer).
                if (Schema::hasColumn('rooms', 'authoritative')
                    && $this->shouldAuthoritative($cand->p1_user_id, $userId, ($agreedStake > 0 || $betPct > 0))) {
                    $cand->authoritative = true;
                    $cand->dice_authority = false;
                    // Matchmaking yolu, enter() yolundan farklı olarak başlangıç tahtasını
                    // eşleşme anında kurmuyordu. Bu, iki istemcinin playing + authoritative
                    // fakat server_state=null görmesine ve UI'nin masaya girememesine yol açtı.
                    // enter() ile TAM simetri: server_match'i de tohumla (initServerMatch
                    // pct_stake_snapshot'ı KORUR). Yalnız server_state kurmak, yüzde-bahis
                    // maçında ilk roll'a dek server_match={pct-only, target YOK} bırakıp iki
                    // istemciye farklı maç uzunluğu + küp 409 penceresini açık bırakırdı.
                    if (! is_array($cand->server_match) || ! isset($cand->server_match['target'])) {
                        $cand->server_match = $this->initServerMatch($cand);
                    }
                    $cand->server_state ??= Backgammon::initialState();
                    $cand->server_version = (int) $cand->server_version + 1;
                }
                $hostClaimed = Room::claimActiveMoneySlot((int) $cand->p1_user_id, (int) $cand->id);
                if (! $hostClaimed || ! Room::claimActiveMoneySlot($userId, (int) $cand->id)) {
                    if ($hostClaimed) {
                        DB::table('active_money_match_claims')
                            ->where('room_id', $cand->id)
                            ->where('user_id', $cand->p1_user_id)
                            ->delete();
                    }

                    continue;
                }
                // HARD GARANTİ: genel maç koltuğu (bahisli+ücretsiz, iki oyuncu). Biri zaten başka
                // aktif maçtaysa atomik UNIQUE kilit reddeder -> para slot'unu + koltukları geri
                // bırak, bu adayı atla (iki oyunda birden KESİN imkansız).
                if (! Room::claimMatchSeat((int) $cand->p1_user_id, (int) $cand->id)
                    || ! Room::claimMatchSeat($userId, (int) $cand->id)) {
                    DB::table('active_money_match_claims')->where('room_id', $cand->id)->delete();
                    Room::releaseMatchSeats((int) $cand->id);

                    continue;
                }
                $cand->save();

                return $cand;
            }

            return null;
        });

        if ($opponent) {
            // İki oyuncu da artık BU maça bağlı -> başka havuz/davetlerini temizle (iki-oyun yarışı).
            $this->clearOtherPending($userId, $opponent->code);
            $this->clearOtherPending((int) $opponent->p1_user_id, $opponent->code);
            // Rakip hazir: havuzda bekleyen host (p1) uzaktaysa "eslesme bulundu" push'u.
            $this->pushToUser((int) $opponent->p1_user_id, 'Rakibin hazır', 'Eşleşme bulundu — maç başlıyor!', [
                'type' => 'match_ready', 'room' => $opponent->code,
            ]);

            return response()->json(['room' => $opponent->toClient(), 'slot' => 'p2', 'matched' => true]);
        }

        // HEDEFLI katilim (Oyun Arayanlar'da birine "eslesme" dedi) ama secilen oyuncu artik
        // bulunamadi (baska biriyle eslesti / aramadan cikti / kriter kesismiyor). HAVUZA DUSME
        // -> araya ucuncu sahis girmesin. Net hata; istemci ana sayfaya doner.
        if ($opponentId > 0) {
            return $this->fail('Seçtiğin oyuncu artık müsait değil (başka biriyle eşleşmiş ya da aramadan çıkmış olabilir).', 409);
        }

        // Kimse yok -> havuza gir (kabul edilen uzunluklar saklanir)
        $roomData = [
            'code' => $this->generateCode(),
            'p1_token' => $data['token'],
            'p1_user_id' => $userId,
            'p1_name' => $data['name'],
            'p1_rating' => $data['rating'] ?? null,
            'p1_avatar' => AvatarStore::store($data['avatar'] ?? null), // base64 -> WebP URL (poll gövdesi şişmesin)
            'status' => 'mm_waiting',
            // stakes kolonu VARSA: tek secimde sabit, coklu secimde placeholder 0 (eslesmede yazilir).
            // Kolon YOKSA (migration kosmadi): coklu secim tek temsile (en yuksek) duser.
            'stake' => $hasStakesCol
                ? (count($stakes) === 1 ? $stakes[0] : 0)
                : max($stakes),
            'bet_pct' => $betPct,
            'targets' => $targets,
            'target' => count($targets) === 1 ? $targets[0] : null,
            'mode' => 'ranked', // hizli eslesme -> Mac Oyunu
            'time_control' => $timeControl,
            'version' => 0,
        ];
        if ($hasStakesCol) {
            $roomData['stakes'] = $stakes;
        }
        if ($hasClassicCol) {
            $roomData['classic'] = $classic; // Klasik Tavla bayrağı (eşleşme havuzu + skor + rozet)
        }
        if ($hasOppCols) {
            // Seviye seçici: arayanın kabul ettiği rakip aralığı (0 = o yön serbest -> null).
            $roomData['min_opp_rating'] = $minRating > 0 ? $minRating : null;
            $roomData['max_opp_rating'] = $maxRating > 0 ? $maxRating : null;
        }
        // BAĞIMSIZ Faz 1 (staked): bekleyen oda zarı sunucudan (dice_authority, CANLIDA gölge).
        // Faz 2 TAM otorite (authoritative) kararı EŞLEŞME anında verilir (iki oyuncu da bilinince:
        // global staked VEYA test allow-list). Kolon yoksa yazma -> SQLSTATE çökme önlenir.
        if ($hasDiceAuthCol && config('dice.authority', true) && ($maxStake > 0 || $betPct > 0)) {
            $roomData['dice_authority'] = true;
        }
        // The user row is the serialization point for concurrent matchmaking requests.
        // The active-room check and insert must share this transaction; an application-level
        // pre-check alone allows two simultaneous requests to create two money rooms.
        $moneySearch = $maxStake > 0 || $betPct > 0;
        $room = DB::transaction(function () use ($roomData, $userId, $moneySearch) {
            $lockedUser = User::lockForUpdate()->find($userId);
            if (! $lockedUser || $lockedUser->isBanned()) {
                return null;
            }
            if ($moneySearch && Room::userHasActiveMoneyMatch($userId)) {
                return null;
            }

            $created = Room::create($roomData);
            if ($moneySearch && ! Room::claimActiveMoneySlot($userId, (int) $created->id)) {
                // Claim tablosu OTORİTE: slot gerçekten dolu (bekleyen/oynanan para maçı var).
                // userHasActiveMoneyMatch çok-stake placeholder-0 (stake=0) bekleyen odayı GÖRMEZ
                // -> ön-kontrol geçer ama claim reddeder. Bu 500 DEĞİL, normal 409: yeni odayı
                // geri al (tx içinde net-sıfır) ve "zaten aktif" 409 yoluna düş.
                $created->delete();

                return null;
            }

            return $created;
        });
        if (! $room) {
            return $this->fail('Zaten aktif bir para maçı veya eşleşme beklemesi var.', 409);
        }

        return response()->json(['room' => $room->toClient(), 'slot' => 'p1', 'matched' => false]);
    }

    // Bahisli online mac sonucu: coin transferi (oda basina bir kez, atomik).
    // GUVENLIK: istemcinin 'won' beyanina KORU KORUNE guvenilmez. Online oyunda
    // sunucu hamleleri dogrulamiyor ve 'state'i iki oyuncu da yazabildigi icin
    // (bkz. update()), state TEK BASINA sahte olabilir -> forge ile coin calinamaz.
    // Bu yuzden coin YALNIZCA iki oyuncunun birbirini tutan beyaninda (biri 'won'
    // digeri 'lost') tasinir. Tek tarafli/celiskili beyanda odeme yapilmaz (pending).
    public function settle(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'won' => ['required', 'boolean'],
        ]);
        $room = Room::where('code', $code)->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        $stake = (int) $room->stake;
        $betPct = (int) $room->bet_pct;
        // Yalnız GERÇEKTEN bahissiz maç (stake=0 && bet_pct=0) VEYA eksik oyuncu -> coin transferi YOK.
        // STAKED friendly (düello sabit stake VEYA %-bahisli DAVET odası — enter() "potsuz yok, min %10")
        // settleRoom'a delege edilmeli; mode='friendly' TEK başına atlama sebebi DEĞİL (bkz settleRoom kökü).
        if (($stake <= 0 && $betPct <= 0) || ! $room->p1_user_id || ! $room->p2_user_id) {
            return response()->json(['ok' => false]);
        }
        $callerSlot = $this->slotOf($room, $data['token'], $request);
        if ($callerSlot === null) {
            return $this->fail('Bu odada değilsin.', 403);
        }
        $callerId = $room->{$callerSlot.'_user_id'};

        // SUNUCU-OTORİTER ekonomik settlement çekirdeği settleRoom'da (token GEREKMEZ; kazanan
        // server_match'ten otoriter). HTTP ucu token/izin kontrolünü YAPTI -> çekirdeğe delege et.
        $out = $this->settleRoom($room);
        if ($out['skip'] ?? false) {
            return response()->json(['ok' => false]);
        }
        if ($out['pending'] ?? false) {
            $caller = User::find($callerId);

            return response()->json(['ok' => false, 'pending' => true, 'coins' => $caller?->coins ?? 0]);
        }
        if ($out['already'] ?? false) {
            $caller = User::find($callerId);

            return response()->json(['ok' => false, 'coins' => $caller?->coins ?? 0]);
        }
        $caller = User::find($callerId);

        return response()->json([
            'ok' => true,
            'coins' => $caller?->coins ?? 0,
            'stake' => $out['amount'],                            // kaybedenin ödediği (TAM stake)
            'won_amount' => $out['won_amount'] ?? $out['amount'], // kazananın aldığı (komisyon sonrası)
            'commission' => $out['commission'] ?? 0,              // platform payı (ledger'a yazıldı)
            'won' => ($out['winnerId'] ?? null) === $callerId,
        ]);
    }

    /**
     * SUNUCU-OTORİTER ekonomik settlement ÇEKİRDEĞİ (token GEREKMEZ; kazanan resolveWinnerSlot ile
     * otoriter belirlenir — forge edilemez). HTTP settle() (token/izin kontrolünden SONRA) ve
     * matches:backstop-settle cron'u (istemcisi settle çağırmadan biten orphan maçlar) BU metodu
     * çağırır. Böylece ekonomik kapanış artık yalnız istemciye bağlı DEĞİL.
     * Dönüş: ['skip'=>true] (bahissiz/arkadaş) | ['pending'=>true] (kazanan çözülmedi) |
     *        ['already'=>true] (zaten settled) |
     *        ['amount','commission','won_amount','winnerId','loserId'] (ödendi).
     * 409 HttpException FIRLATIR (snapshot yok / kaybeden bakiyesi < stake) -> settlement PENDING;
     * çağıran (HTTP -> 409, cron -> yakalar) tekrar dener.
     */
    public function settleRoom(Room $room): array
    {
        $code = $room->code;
        $stake = (int) $room->stake;
        $betPct = (int) $room->bet_pct;
        // Yalnız GERÇEKTEN bahissiz maç (stake=0 && bet_pct=0) VEYA eksik oyuncu -> coin transferi YOK.
        // KÖK FIX: STAKED friendly maçlar (düello sabit stake + %-bahisli DAVET odası; enter() :344
        // "davet kodlu özel oda -> potsuz yok, min %10") coini pctLockedCoins/escrow ile KİLİTLER,
        // ama eski `mode==='friendly'` skip'i settle'ı atlıyordu -> oda sonsuza settled=0 kalıp coini
        // KALICI kilitliyordu (orphan). CANBEY25 vakası: 32 bitmiş %-davet maçı -> 1772 coin kilitli ->
        // mağaza/turnuva "yetersiz coin". Artık stake/bet_pct>0 ise mode fark etmeksizin settle edilir
        // (düello istisnası genelleşti; her staked friendly maç kilidini açar).
        if (($stake <= 0 && $betPct <= 0) || ! $room->p1_user_id || ! $room->p2_user_id) {
            return ['skip' => true];
        }
        // Money settlement never trusts the client `won` field. The winner comes from the
        // verified authoritative match (resolveWinnerSlot); unresolved -> pending (no transfer).
        $winnerSlot = $this->resolveWinnerSlot($room->fresh());
        if ($winnerSlot === null) {
            // Kazanan HENÜZ çözülemedi. Oda bitmiş + yeterince ESKİ ise (server_match yazımı çoktan
            // bitmiştir, canlı settle yarışı değil) bu KALICI çözülemez bir maçtır: abort / çift-terk /
            // eksik otoriter sonuç. Transfer yapılamaz (kazanan yok) -> HÜKÜMSÜZ say (void): rezervi
            // bırak + settled=1 + koltukları aç. Böylece "finished + settled=0 + winner-null" mezarları
            // KAYNAĞINDA kapanır (yoksa sonsuza pending kalıp katılımcıyı C1 guard'ıyla bloklardı; 124
            // kullanıcı vakasının kökü). Canlı yeni biten maça DOKUNMAZ (VOID_GRACE_MIN grace).
            $voidGrace = ($room->duel ?? false) ? self::VOID_GRACE_DUEL_MIN : self::VOID_GRACE_MIN;
            if ($room->status === 'finished'
                && $room->updated_at
                && $room->updated_at->lt(now()->subMinutes($voidGrace))) {
                $this->releaseEscrow($room);
                $voided = DB::transaction(function () use ($room) {
                    $claimed = Room::where('id', $room->id)->where('settled', false)
                        ->update(['settled' => true, 'version' => DB::raw('version + 1')]);
                    if (! $claimed) {
                        return false;
                    }
                    if (Schema::hasTable('active_money_match_claims')) {
                        Room::releaseActiveMoneyClaims((int) $room->id);
                    }
                    Room::releaseMatchSeats((int) $room->id);

                    return true;
                });

                return $voided ? ['voided' => true] : ['already' => true];
            }

            return ['pending' => true];
        }
        $winnerId = $winnerSlot === 'p1' ? $room->p1_user_id : $room->p2_user_id;
        $loserId = $winnerSlot === 'p1' ? $room->p2_user_id : $room->p1_user_id;

        // ATOMIK: "settled" iddiasi + coin transferi TEK transaction, kullanicilar kilitli.
        // Ayni oyuncunun es zamanli birden fazla oda cozumunde net coin uretimi/kaybi engellenir.
        // ESCROW: sabit-stake maçında rezerv yapıldıysa settle transfer'iyle BİRLİKTE (atomik) bırak.
        $escrowed = Schema::hasColumn('rooms', 'escrowed') ? (bool) $room->escrowed : false;
        // KOMISYON (rake): kazanan stake × (1 − oran) alır; fark commissions ledger'ına yazılır.
        // Oran admin 'commission_pct' ayarından (varsayılan config; 0..90 kırpılır).
        $commissionPct = max(0, min(90, Setting::int('commission_pct', (int) config('game.commission_pct', 5))));
        $out = DB::transaction(function () use ($code, $winnerId, $loserId, $betPct, $stake, $escrowed, $commissionPct, $room) {
            // Yalnizca ilk cagri coin tasir (+ escrowed'u da bir kez false yap = rezerv bırakma claim'i)
            // MariaDB CHECK constraint requires a settled room to be terminal in the
            // same statement; never expose the invalid intermediate settled+playing state.
            $claimUpdate = [
                'settled' => true,
                'status' => 'finished',
                'version' => DB::raw('version + 1'),
            ];
            if ($escrowed) {
                $claimUpdate['escrowed'] = false;
            }
            $claimed = Room::where('code', $code)->where('settled', false)->update($claimUpdate);
            if (! $claimed) {
                return ['already' => true];
            }
            // Finalization is part of the same claim transaction as the wallet transfer.
            // A failed debit/credit rolls back both the economic claim and room finalization.
            if (Schema::hasTable('active_money_match_claims')) {
                Room::releaseActiveMoneyClaims((int) $room->id);
            }
            Room::releaseMatchSeats((int) $room->id); // genel maç koltuklarını bırak (iki oyuncu)
            // Deadlock'u onlemek icin deterministik kilit sirasi (id'ye gore)
            $ids = array_values(array_unique(array_filter([$winnerId, $loserId])));
            sort($ids);
            $locked = [];
            foreach ($ids as $uid) {
                $locked[$uid] = User::lockForUpdate()->find($uid);
            }
            $winner = $winnerId ? ($locked[$winnerId] ?? null) : null;
            $loser = $loserId ? ($locked[$loserId] ?? null) : null;

            // Transfer tutari: sabit stake, ya da matchmaking sirasinda kaydedilen % stake snapshot'i.
            // Settlement anindaki bakiyeden tekrar hesaplanmaz.
            if ($betPct > 0) {
                $snapshot = is_array($room->server_match['pct_stake_snapshot'] ?? null)
                    ? $room->server_match['pct_stake_snapshot'] : null;
                // NULL-SAFE (kök fix): snapshot yoksa OFFSET ERİŞME (PHP 8.2'de `null['id']` ->
                // E_WARNING -> Laravel ErrorException -> HTTP 500). Doğrudan pending 409 dön.
                // (Snapshot rematch'te betPct için kurulmadığından kaybolabiliyordu; artık kuruluyor.)
                if ($snapshot === null) {
                    throw new HttpException(
                        409, 'Percentage stake snapshot missing; settlement is pending.'
                    );
                }
                $wBet = $snapshot[(string) $winnerId] ?? null;
                $lBet = $snapshot[(string) $loserId] ?? null;
                if ((! is_int($wBet) && ! ctype_digit((string) $wBet))
                    || (! is_int($lBet) && ! ctype_digit((string) $lBet))) {
                    throw new HttpException(
                        409, 'Percentage stake snapshot missing; settlement is pending.'
                    );
                }
                $amount = max(0, min((int) $wBet, (int) $lBet));
            } else {
                $amount = $stake;
            }
            // PARA OYUNU (Tek Oyun): küp CANLI -> ödeme = stake × oyun puanı (= stake × küp × 1/2/3
            // gammon). Kazananın server_match skoru tek oyunun puanıdır (gamePoints×cube). Rezerv
            // (stake×48) bu en kötüyü baştan kapsadığından kazanan DAİMA tam alır.
            $smTarget = (int) (($room->server_match['target'] ?? null) ?? $room->target ?? 1);
            // DÜELLO: düz sabit stake (küp maç skorunu etkiler ama COİNİ etkilemez) -> isMoneyCube DEĞİL.
            // Transfer daima düz stake; escrow da ×1 (escrowAmount `! duel`). Böylece "sabit 25 coin" korunur.
            $isMoneyCube = $stake > 0 && $betPct === 0 && $smTarget <= 1 && ! (bool) ($room->duel ?? false);
            if ($isMoneyCube) {
                $sm = is_array($room->server_match) ? $room->server_match : [];
                $winColor = ((int) $winnerId === (int) $room->p1_user_id) ? 'white' : 'black';
                $pts = max(1, (int) ($sm['score'][$winColor] ?? 1));
                $amount = $stake * $pts;
            }
            // Para oyununda escrow bırakma tutarı = rezerve edilen EN KÖTÜ (stake×48); diğerinde stake.
            $relAmt = $isMoneyCube ? $stake * self::MONEY_WORST_MULT : $stake;
            // SABİT STAKE (betPct=0): stake×48 escrow baştan rezerve edilir -> kaybeden bakiyesi
            // DAİMA stake'i karşılar. Karşılamıyorsa anomali -> pending bırak (retry), kısmi ödeme YAPMA.
            // %-BAHİS (betPct>0): escrow YOK -> kaybeden bakiyesi, eşzamanlı maç drenajıyla stake'in
            // altına düşebilir (ör. %100 bahis kaybı). Bu KALICI bir durumdur; 409 pending'de tutmak
            // settlement'ı sonsuza dek kilitler (orphan pct-lock -> hesap deadlock). Bunun yerine
            // AŞAĞIDAKİ min()-kapsamıyla fiilen alınabilen kadar settle et (coin korunumlu, mint YOK).
            if ($loser && $betPct === 0 && (int) ($loser->coins ?? 0) < $amount) {
                throw new HttpException(
                    409, 'Loser balance is below the locked stake; settlement is pending.'
                );
            }
            // COIN KORUNUMU (güvenlik): kaybedenden fiilen alınabilen kadar düş (min stake, bakiye);
            // kazanana TAM O KADARINI ekle. Aksi halde kaybedenin bakiyesi stake'in altındaysa
            // (ör. eşzamanlı maçlarla drenaj) net coin BASILIR: kazanan tam stake alır, kaybeden
            // yalnız bakiyesini kaybeder. min() ile mint engellenir; transfer her zaman sıfır-toplam.
            $debit = $loser ? min($amount, max(0, (int) ($loser->coins ?? 0))) : $amount;
            // KOMISYON: kaybeden TAM $debit öder; kazanan $debit − komisyon alır; fark ledger'a.
            $commission = (int) floor($debit * $commissionPct / 100);
            $winnerGets = max(0, $debit - $commission);
            if ($loser) {
                // Rezervi ÖNCE bırak: debit `coins`i düşürünce CHECK (coins_reserved <= coins)
                // bozulmasın (kaybeden coins→0 iken reserved hâlâ stake ise 500 verirdi).
                if ($escrowed && $stake > 0) { // rezerv bırak (sabit-stake escrow; para oyununda ×48)
                    $loser->coins_reserved = max(0, (int) ($loser->coins_reserved ?? 0) - $relAmt);
                    $loser->save();
                }
                app(WalletService::class)->debit($loser, $debit, 'match_settlement_debit', Room::class, $room->id);
            }
            if ($winner) {
                app(WalletService::class)->credit($winner, $winnerGets, 'match_settlement_credit', Room::class, $room->id);
                if ($escrowed && $stake > 0) {
                    $winner->coins_reserved = max(0, (int) ($winner->coins_reserved ?? 0) - $relAmt);
                    $winner->save();
                }
            }
            if ($commission > 0) {
                Commission::create([
                    'room_code' => $code, 'winner_id' => $winnerId, 'loser_id' => $loserId,
                    'stake' => $debit, 'commission' => $commission, 'pct' => $commissionPct,
                ]);
            }

            return ['amount' => $debit, 'commission' => $commission, 'won_amount' => $winnerGets];
        });

        if ($out['already'] ?? false) {
            return ['already' => true];
        }

        return $out + ['winnerId' => $winnerId, 'loserId' => $loserId];
    }

    // Kazanan slot'u ('p1'|'p2') belirle, yoksa null.
    // Yalnizca KARSILIKLI MUTABAKAT guvenli: biri 'won' digeri 'lost' bildirmeli.
    // state client-yazilabilir oldugu icin hakem olarak KULLANILMAZ (forge korumasi).
    // Celiskili (ikisi de 'won') veya tek tarafli beyanda null -> odeme pending kalir.
    private function resolveWinnerSlot(Room $room): ?string
    {
        $staked = ((int) $room->stake) > 0 || ((int) $room->bet_pct) > 0;

        // SUNUCU-OTORİTER MAÇ (Faz 3): authoritative oda ise kazanan SUNUCUNUN hesabından
        // (server_match) gelir — istemci mutabakatına GEREK YOK, forge EDİLEMEZ. Maç bitmişse.
        if ($room->authoritative && is_array($room->server_match)) {
            $sm = $room->server_match;
            if (! empty($sm['done']) && ($sm['winner'] ?? null) === 'white') {
                return 'p1';
            }
            if (! empty($sm['done']) && ($sm['winner'] ?? null) === 'black') {
                return 'p2';
            }

            return null; // maç bitmedi -> ödeme yok
        }

        // PARA GÜVENLİĞİ (C1): BAHİSLİ maçta ASLA istemci mutabakatına (legacy) düşme — iki hesap
        // anlaşıp coin transferi yapamasın. Sunucu-otoriter sonuç yoksa ödeme PENDING kalır
        // (coin transferi YAPILMAZ; stuck > çalınmış). Bahisli odalar zaten authoritative kurulur
        // (shouldAuthoritative), bu yalnızca güvenlik ağı (server_match eksikse legacy'ye kaçma).
        if ($staked) {
            return null;
        }

        // Legacy (yalnız ÜCRETSİZ oda): iki-taraf mutabakatı (istemci beyanı).
        $r1 = $room->p1_result;
        $r2 = $room->p2_result;

        if ($r1 === 'won' && $r2 === 'lost') {
            return 'p1';
        }
        if ($r2 === 'won' && $r1 === 'lost') {
            return 'p2';
        }

        return null;
    }

    // Canli maclar: su an oynanan odalar (izlenebilir). Herkese acik.
    public function liveMatches(Request $request)
    {
        // Ekstra: KENDI macini izleme listesinde GORME. /live-matches herkese acik (auth
        // middleware'i yok) -> Bearer token'i sanctum guard'iyla ELDE et; giris yapmissa
        // kendisinin p1/p2 oldugu odalari listeden cikar. Aksi halde davet gonderip odadan
        // cikan kullanici kendi (kabul edilmis) macini burada gorup IZLEYICI olarak acardi;
        // devam eden mac banner'i (myActiveRooms) zaten "Maça Dön" ile oyuncu girisini sunar.
        $me = $request->user('sanctum');

        // Canlı Maçlar listesi TÜM bakanlar için AYNI (tek viewer-farkı "kendi maçını listede görme").
        // Home paneli bunu poll eder; 6sn önbellek tekrarlanan ana sorgu + User::whereIn premium lookup +
        // per-row tournament-tag cache okumasını keser. "Kendini hariç tut" önbellek SONRASI PHP'de
        // uygulanır -> liste viewer-bağımsız kalır (seekers ile aynı desen).
        $list = Cache::remember('live_matches:list', 6, function () {
            $rooms = Room::where('status', 'playing')
                // Kullanıcı direktifi: BOT hariç TÜM maçlar izlenebilir. Davet (friendly) maçları da
                // Canlı Maçlar'da listelenir (eski gizlilik filtresi kaldırıldı).
                ->where('bot', false) // BOT maçları özel: Canlı Maçlar'da listelenmez/izlenmez
                ->whereNotNull('p1_name')
                ->whereNotNull('p2_name')
                // Tahta durumu VAR: legacy `state` (istemci PUT) VEYA `server_state` (AUTHORITATIVE).
                // Otoriter modda istemci tam-state PUT etmez (App.tsx: authoritative -> updateRoom atlanir)
                // -> `state` NULL kalir. Sadece whereNotNull('state') derse tum otoriter maclar listeden
                // DUSER (ana sayfa "Canli Maclar" bombos). Ikisinden biri doluysa mac aktiftir.
                ->where(function ($q) {
                    $q->whereNotNull('state')->orWhereNotNull('server_state');
                })
                ->where('updated_at', '>', now()->subMinutes(3)) // sadece gercekten aktif maclar
                // SIRALAMA: maç boyunca DEĞİŞMEYEN alanlara göre -> liste izlerken kaymaz (eskiden
                // updated_at'e göreydi, her hamle sırayı değiştiriyordu). Önce yüksek stake (para maçı
                // başta), sonra oyuncuların toplam puanı (güçlü maç üstte), eşitlikte en yeni maç.
                ->orderByDesc('stake')
                ->orderByRaw('(COALESCE(p1_rating, 0) + COALESCE(p2_rating, 0)) DESC')
                ->orderByDesc('id')
                ->limit(30)
                ->get(array_merge(
                    ['code', 'p1_user_id', 'p2_user_id', 'p1_name', 'p1_rating', 'p1_avatar', 'p2_name', 'p2_rating', 'p2_avatar', 'stake', 'bet_pct', 'target', 'mode', 'server_match'],
                    Schema::hasColumn('rooms', 'classic') ? ['classic'] : [],
                    Schema::hasColumn('rooms', 'duel') ? ['duel'] : [],
                ));

            // Premium: iki oyuncunun user_id'lerinden TEK sorguyla plan lookup (süresi geçerli ücretli).
            $uids = $rooms->flatMap(fn ($r) => [$r->p1_user_id, $r->p2_user_id])->filter()->unique()->values();
            $premiumMap = $uids->isEmpty() ? [] : User::whereIn('id', $uids)->get(['id', 'plan', 'plan_until'])
                ->mapWithKeys(fn ($u) => [$u->id => $u->plan_active !== 'free'])->all();

            return $rooms->map(function ($r) use ($premiumMap) {
                // MAÇ SKORU (kaç kaç): server_match.score (p1=beyaz, p2=siyah). Otoriter tek kaynak.
                $sm = is_array($r->server_match) ? $r->server_match : null;
                $score = is_array($sm['score'] ?? null) ? $sm['score'] : null;
                // POT (kazananın alacağı coin): yüzde bahiste pct_stake_snapshot'ın iki oyuncu MIN'i
                // (her biri bu kadar riske eder, settle min'i transfer eder); sabit para oyununda stake;
                // potsuz eski maçta 0 (gösterilmez). settleRoom :786 ile aynı mantık.
                $snap = is_array($sm['pct_stake_snapshot'] ?? null) ? array_map('intval', array_values($sm['pct_stake_snapshot'])) : [];
                $pot = (int) $r->bet_pct > 0 && count($snap) >= 2 ? min($snap)
                    : ((int) $r->stake > 0 ? (int) $r->stake : 0);

                return [
                    'code' => $r->code,
                    'p1_id' => $r->p1_user_id !== null ? (int) $r->p1_user_id : null, // top-3 rozeti için
                    'p1_name' => $r->p1_name,
                    'p1_rating' => $r->p1_rating,
                    'p1_avatar' => $r->p1_avatar,
                    'p1_premium' => $premiumMap[$r->p1_user_id] ?? false,
                    'p1_score' => $score !== null ? (int) ($score['white'] ?? 0) : null,
                    'p2_id' => $r->p2_user_id !== null ? (int) $r->p2_user_id : null,
                    'p2_name' => $r->p2_name,
                    'p2_rating' => $r->p2_rating,
                    'p2_avatar' => $r->p2_avatar,
                    'p2_premium' => $premiumMap[$r->p2_user_id] ?? false,
                    'p2_score' => $score !== null ? (int) ($score['black'] ?? 0) : null,
                    'stake' => (int) $r->stake,
                    'bet_pct' => (int) $r->bet_pct,
                    'pot' => $pot, // kazananın alacağı coin (0 = potsuz eski maç, gösterilmez)
                    'target' => $r->target !== null ? (int) $r->target : null,
                    'classic' => (bool) ($r->classic ?? false), // Klasik Tavla rozeti (canlı maç listesi)
                    'duel' => (bool) ($r->duel ?? false), // Düello rozeti (canlı maç listesi)
                    // Etiket icin tip. TURNUVA: turnuva mac odasi mode=NULL kurulur (enter(), davetsiz) ve
                    // TournamentController::matchRoom oda koduna tur-uzunlugu cache anahtari yazar -> ikisi
                    // birden = turnuva maci. Yalniz NULL'a guvenilmez (davetsiz enter ile kurulan baska oda).
                    // Diger eski (null) kayitlar 'ranked' varsayilir.
                    'mode' => $r->mode ?: (Cache::has(TournamentController::roomTargetKey($r->code)) ? 'tournament' : 'ranked'),
                ];
            });
        });

        // "Kendini hariç tut": önbellekli liste viewer-bağımsız; kendi (p1/p2) olduğun odaları PHP'de
        // ele (misafir maçları NULL -> etkilenmez). Devam Eden Maç banner'ı (myActiveRooms) zaten
        // "Maça Dön" ile oyuncu girişini sunar; izleyici olarak kendi maçını görme.
        if ($me) {
            $list = collect($list)->reject(fn ($m) => ($m['p1_id'] ?? null) === $me->id || ($m['p2_id'] ?? null) === $me->id)->values();
        }

        return response()->json(['matches' => $list]);
    }

    // Cevrimici oyuncular: son 70sn icinde ping'lemis (last_seen) kullanicilar.
    // Ana sayfa "Cevrimici Oyuncular" paneli icin. Herkese acik (izleme gibi).
    public function onlinePlayers()
    {
        // Yanit kullaniciya ozel DEGIL (herkese ayni liste) -> online_ids gibi ~10sn global
        // cache. Indeksli bile olsa yuksek eszamanli izleyicide sorgu sayisini dusurur;
        // in_game tazeligi 10sn gecikir (durum noktalari tolere eder). TTL yeterli, forget yok.
        $payload = Cache::remember('online_players_v1', 10, function () {
            // presence_status kolonu HENUZ migrate edilmemis olabilir (canli sunucuda migrate
            // kosmadan): kolon yoksa filtreyi/select'i uygulama -> endpoint 500 vermez, herkes
            // 'available' sayilir. Migrate kosunca durum filtresi devreye girer.
            $hasStatus = Schema::hasColumn('users', 'presence_status');

            $cols = ['id', 'first_name', 'nickname', 'avatar', 'avatar_frame', 'country', 'rating', 'plan', 'plan_until', 'is_admin', 'is_support'];
            if ($hasStatus) {
                $cols[] = 'presence_status';
            }

            $query = User::whereNotNull('last_seen')
                ->where('is_system', false) // resmi/sistem hesabı ("Tavla TV Yönetim") çevrimiçi listesinde çıkmasın
                ->notDeleted()
                ->where('last_seen', '>', now()->subSeconds(70));
            if ($hasStatus) {
                // "Çevrimdışı Görün" (offline) + "Hayalet" (ghost, yönetici) listede GÖRÜNMEZ.
                // Eski/NULL kayitlar (durum secmemis) 'available' sayilir -> gorunur.
                $query->where(function ($q) {
                    $q->whereNull('presence_status')->orWhereNotIn('presence_status', ['offline', 'ghost']);
                });
            }
            // Sıralama: önce YÖNETİCİLER, sonra YARDIMCILAR (destek), sonra puana (rating) göre.
            // Rol sahipleri (yönetici/yardımcı) KENDİ grubunda EN ESKİ üye en üstte (hesap yaşı = id
            // artan); yeni atanan en alta. Normal oyuncular puana göre (azalan).
            $hasSupport = Schema::hasColumn('users', 'is_support');
            $query->orderByDesc('is_admin');
            if ($hasSupport) {
                $query->orderByDesc('is_support');
                $query->orderByRaw('CASE WHEN is_admin = 1 OR is_support = 1 THEN id END ASC');
            } else {
                $query->orderByRaw('CASE WHEN is_admin = 1 THEN id END ASC');
            }
            $users = $query->orderByDesc('rating')
                ->limit(100) // 10'ar sayfalanir (ana sayfa paneli)
                ->get($cols);

            // AKTİF MAÇTA MI: p1/p2 olduğu 'playing' bir oda varsa (BOT dahil — YZ maçı da sayılır).
            // Bu oyuncularda "Oyna" (davet) butonu gizlenir (zaten oyunda). Tek sorgu, id kümesi.
            $userIds = $users->pluck('id');
            $inGameSet = [];
            if ($userIds->isNotEmpty()) {
                Room::where('status', 'playing')
                    ->where('updated_at', '>', now()->subMinutes(5))
                    ->where(function ($q) use ($userIds) {
                        $q->whereIn('p1_user_id', $userIds)->orWhereIn('p2_user_id', $userIds);
                    })
                    ->get(['p1_user_id', 'p2_user_id'])
                    ->each(function ($r) use (&$inGameSet) {
                        if ($r->p1_user_id) {
                            $inGameSet[(int) $r->p1_user_id] = true;
                        }
                        if ($r->p2_user_id) {
                            $inGameSet[(int) $r->p2_user_id] = true;
                        }
                    });
            }

            // Takımı olanlar: düello YALNIZ takımlılar arası (galibiyet takım puanına da sayılır) ->
            // frontend düello listesini bununla filtreler + swords düğmesini yalnız takımlılara gösterir.
            // Tek sorgu (team_members tablosu yoksa guard -> boş küme).
            $teamSet = [];
            if ($userIds->isNotEmpty() && Schema::hasTable('team_members')) {
                $teamSet = TeamMember::whereIn('user_id', $userIds)
                    ->pluck('user_id')->map(fn ($x) => (int) $x)->flip()->all();
            }

            $list = $users->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->nickname ?: $u->first_name ?: 'Oyuncu',
                'avatar' => $u->avatar,
                'frame' => $u->avatar_frame,
                'country' => $u->country,
                'rating' => $u->rating ?? 1500,
                'premium' => $u->plan_active !== 'free', // süresi geçerli ücretli plan -> taç
                'is_admin' => (bool) $u->is_admin, // yönetici -> isim yanı kırmızı kalkan
                'is_support' => (bool) $u->is_support, // destek -> isim yanı krem kalkan
                'status' => $hasStatus ? ($u->presence_status ?: 'available') : 'available', // durum noktasi rengi
                'in_game' => isset($inGameSet[(int) $u->id]), // aktif maçta -> "Oyna" butonu gizlenir
                'has_team' => isset($teamSet[(int) $u->id]), // takımı var mı -> düello uygunluğu
            ])->values()->all();

            return ['players' => $list, 'count' => count($list)];
        });

        return response()->json($payload);
    }

    // Oyun Arayanlar: (1) hizli eslesme havuzunda (mm_waiting) AKTIF arayanlar + (2) oynamaya
    // MUSAIT cevrimici oyuncular (durum Musait/Hazir, oyunda degil). Ana sayfa paneli; herkese
    // acik (Canli Maclar / Cevrimici gibi). Kendini gorme. Her satir 'kind' ile ayrilir.
    public function seekers(Request $request)
    {
        $me = $request->user('sanctum');

        // 'stakes' kolonu canlida migrate kosmadan olmayabilir (bkz. matchmaking) -> guard.
        $hasStakes = Schema::hasColumn('rooms', 'stakes');
        $hasClassic = Schema::hasColumn('rooms', 'classic');
        $hasOppCols = Schema::hasColumn('rooms', 'min_opp_rating');
        $cols = ['code', 'p1_user_id', 'p1_name', 'p1_rating', 'p1_avatar', 'stake', 'bet_pct', 'target', 'targets', 'time_control', 'created_at'];
        if ($hasStakes) {
            $cols[] = 'stakes';
        }
        if ($hasClassic) {
            $cols[] = 'classic';
        }
        if ($hasOppCols) {
            $cols[] = 'min_opp_rating';
            $cols[] = 'max_opp_rating';
        }

        // Oyun Arayanlar listesi TÜM bakanlar için AYNI (risk arayanın kendi bakiyesine bağlı, bakanın
        // DEĞİL). Tek viewer-farkı "beni hariç tut" -> onu önbellek SONRASI PHP'de uygula. Home paneli
        // bunu ~3sn'de bir poll eder; 5sn önbellek 1000 oyuncuda tekrarlanan sorgu+User::whereIn'i keser.
        $seeking = Cache::remember('seekers:list', 5, function () use ($cols) {
            $rooms = Room::where('status', 'mm_waiting')
                ->whereNotNull('p1_user_id')
                ->where('updated_at', '>', now()->subMinutes(2)) // cleanupStale esigiyle ayni: canli (heartbeat) aramalar
                ->orderBy('created_at') // sira adaleti: en eski arama once
                ->limit(100)
                ->get($cols);

            // Bayrak/cerceve/premium icin tek sorguyla User lookup (onlinePlayers deseni).
            $uids = $rooms->pluck('p1_user_id')->filter()->unique()->values();
            $userMap = $uids->isEmpty()
                ? collect()
                : User::whereIn('id', $uids)->get(['id', 'country', 'avatar_frame', 'plan', 'plan_until', 'coins', 'coins_reserved'])->keyBy('id');

            return $rooms->map(function ($r) use ($userMap) {
                $u = $userMap->get($r->p1_user_id);
                $targets = is_array($r->targets) ? array_values(array_map('intval', $r->targets)) : [(int) ($r->target ?? 1)];
                $stakes = is_array($r->stakes) ? array_values(array_map('intval', $r->stakes)) : [(int) $r->stake];
                // Oyun Arayanlar POT: arayanın riske ettiği GERÇEK tutar. %-bahis -> arayanın
                // kullanılabilir bakiyesinin bet_pct'si (settle snapshot ile aynı formül: floor,
                // coins-reserved). Sabit bahis -> stake (çoklu seçimde en yüksek). İstemci bunu
                // KENDİ riskiyle min'ler -> gerçek pot (bkz. Room.php min(snapshot)).
                $seekerAvail = $u ? max(0, (int) ($u->coins ?? 0) - (int) ($u->coins_reserved ?? 0)) : 0;
                $maxStake = $stakes ? max($stakes) : (int) $r->stake;
                $risk = (int) $r->bet_pct > 0 ? (int) floor($seekerAvail * (int) $r->bet_pct / 100) : $maxStake;

                return [
                    'kind' => 'seeking', // havuzda aktif arayan -> "eslesme"ye tiklanabilir
                    'id' => (int) $r->p1_user_id,
                    'name' => $r->p1_name,
                    'rating' => $r->p1_rating,
                    'avatar' => $r->p1_avatar,
                    'frame' => $u?->avatar_frame,
                    'country' => $u?->country,
                    'premium' => $u ? $u->plan_active !== 'free' : false,
                    'targets' => $targets ?: [1],
                    'stake' => (int) $r->stake,
                    'stakes' => $stakes,
                    'bet_pct' => (int) $r->bet_pct,
                    'risk' => $risk, // arayanın riske ettiği tutar (istemci kendi riskiyle min'ler = gerçek pot)
                    'classic' => (bool) ($r->classic ?? false), // Klasik Tavla: rozet + "eşleş" aynı moda katar
                    'time_control' => $r->time_control ?: 'normal', // eslesme tempoyu da sart kosar
                    // Seviye seçici: arayanın kabul ettiği rakip aralığı (null = sınır yok). Kart bunu
                    // "X ile Y arasında oynamak istiyor" olarak gösterir + bakanın uygunluğunu belirler.
                    'min_opp_rating' => $r->min_opp_rating !== null ? (int) $r->min_opp_rating : null,
                    'max_opp_rating' => $r->max_opp_rating !== null ? (int) $r->max_opp_rating : null,
                    'since' => optional($r->created_at)->toIso8601String(),
                ];
            });
        });

        // YALNIZCA aktif arayanlar (havuzda "eslesme" bekleyen). "Oyuna Hazir" (presence_status
        // ='ready') oyuncular bu listede GOSTERILMEZ — onlar Cevrimici Oyuncular panelinden davet
        // edilir, Oyun Arayanlar kuyrugu degildir. Önbellek SONRASI "beni hariç tut" (viewer-farkı).
        $all = collect($seeking)->when($me, fn ($c) => $c->reject(fn ($s) => (int) ($s['id'] ?? 0) === (int) $me->id))->values();

        return response()->json(['seekers' => $all->values(), 'count' => $all->count()]);
    }

    // IZLEYICI MAÇ ÖZETI: biten bir odanın "Maç Özeti" verisi (oyuncuların gördüğü AYNI tablo).
    // Herkese açık (showRoom/watch gibi) -> izleyici de görebilir. Ağır review satırda
    // önbelleklenir. authPr + luck iki oyuncunun match_results satırlarından renge (hc) göre
    // eşlenir. Hazır değilse {ready:false} (gnubg geçici); motor eksik/bozuksa TERMINAL
    // {ready:true, engine:'motor', motorError:'...'} döner (poll durur, hata görünür).
    public function roomSummary(Request $request, string $code)
    {
        $rows = MatchResult::where('room_code', $code)->latest('id')->get();
        if ($rows->isEmpty()) {
            return response()->json(['ready' => false]);
        }

        // FIX 1: motor otoriter mi? Tek nokta — $src seçimi + authPr yolu AYNI gate'i kullanır.
        // $rows->first() motorAuthoritative() çağırabilmek için yeterli (tüm satırlar aynı maça ait).
        $motorAuth = $rows->first()->motorAuthoritative();

        // FIX 1: $src — otoriter kaynaktaki dolu satırı tercih et; yoksa ilk satır.
        // Review TEK KEZ hesaplanır, DB'de önbelleklenir -> herkes (oyuncu+izleyici) AYNI sonucu alır.
        if ($motorAuth) {
            $src = $rows->first(fn ($r) => ! empty($r->motor_review)) ?? $rows->first();
        } else {
            $src = $rows->first(fn ($r) => ! empty($r->gnubg_review)) ?? $rows->first();
        }

        // NAZİK "HENÜZ HAZIR DEĞİL" (503 KALKANI): gnubg yolu için — geçici erişilemezlikte
        // ready:false dön; izleyici poll'u (3sn) nazikçe tekrar dener. Motor yolunda bu catch
        // gene de korur ama motor exception fırlatmaz (null/corrupt yolu).
        try {
            $review = $src->authoritativeReview(2);
        } catch (\Throwable $e) {
            return response()->json(['ready' => false]);
        }

        // FIX 2: motor eksik/bozuk → TERMINAL yanıt (ready:true, poll durur, hata GÖRÜNÜR).
        // gnubg geçici hata → ready:false (poll devam eder — eski davranış korunur).
        if (empty($review['ok'])) {
            if (($review['engine'] ?? '') === 'motor') {
                // Motor-only test duruşu: sessizce gnubg'ye DÜŞME, hata görünsün.
                return response()->json([
                    'ready'      => true,
                    'engine'     => 'motor',
                    'motorError' => $review['error'] ?? 'motor-review-missing',
                ]);
            }
            return response()->json(['ready' => false, 'error' => $review['error'] ?? null]);
        }

        // FIX 3: authPr — motor otoriter ise motor_* alanları oku, değilse gnubg_*.
        // authPr + luck: her oyuncunun KENDI satırından, rengine (hc) göre white/black'e yerleştir.
        $authPr = ['white' => null, 'black' => null];
        $luck = ['white' => null, 'black' => null];
        foreach ($rows as $r) {
            $hc = $r->analysisHc();
            if (! in_array($hc, ['white', 'black'], true)) {
                continue;
            }
            if ($motorAuth) {
                $authPr[$hc] = [
                    'pr'      => $r->motor_pr,
                    'checker' => $r->motor_checker_pr,
                    'cube'    => $r->motor_cube_pr,
                ];
            } else {
                $authPr[$hc] = [
                    'pr'      => $r->gnubg_pr,
                    'checker' => $r->gnubg_checker_pr,
                    'cube'    => $r->gnubg_cube_pr,
                ];
            }
            $luck[$hc] = [
                'mwc'    => $r->luck_mwc,
                'cost'   => $r->luck_emg,
                'jokers' => $r->luck_jokers,
            ];
        }

        // İLERLEME ÇUBUĞU (izleyici): PR'ı HENÜZ gelmemiş her satır için gerçek per-pozisyon
        // done/total'ı Cache'ten oku; iki taraf da hesaplanıyorsa en yavaşı (min pct) göster.
        // Motor modunda motor_pr null = analiz bitmemiş; gnubg modunda gnubg_pr null.
        $progressPct = null;
        foreach ($rows as $r) {
            $prReady = $motorAuth ? ($r->motor_pr !== null) : ($r->gnubg_pr !== null);
            if ($prReady) {
                continue; // bu taraf hazır
            }
            $prog = Cache::get('pr:progress:'.$r->id);
            if (is_array($prog) && (int) ($prog['total'] ?? 0) > 0) {
                $pd = max(0, (int) ($prog['done'] ?? 0));
                $pt = (int) $prog['total'];
                $pct = (int) floor(min(100, $pd * 100 / $pt));
                $progressPct = $progressPct === null ? $pct : min($progressPct, $pct);
            }
        }

        return response()->json([
            'ready'       => true,
            'log'         => $review['log'] ?? [],
            'names'       => $review['names'] ?? null,
            'matchLength' => $review['matchLength'] ?? null,
            'luck'        => $luck,
            'authPr'      => $authPr,
            'progress'    => $progressPct, // int %% | null (PR hazır değilken gerçek analiz oranı)
            'engine'      => $review['engine'] ?? 'gnubg', // 'motor' | 'gnubg' (Task 6 rozeti için)
        ]);
    }

    // Site geneli ONLINE DURUM NOKTASI icin: cevrimici (last_seen < 70sn + 'offline' DEGIL,
    // sistem hesaplari HARIC) TUM kullanici id'leri. Frontend PresenceProvider bunu ceker,
    // PlayerIdentity isim basindaki yesil/kirmizi noktayi buna gore cizer. Kisa cache (10sn):
    // cok istemci sik cekse de DB'yi yormaz; durum noktasi icin ~gercek-zamanli yeterli.
    public function onlineIds()
    {
        $ids = Cache::remember('online_ids_v1', 10, function () {
            $hasStatus = Schema::hasColumn('users', 'presence_status');
            $q = User::whereNotNull('last_seen')
                ->where('is_system', false)
                ->where('last_seen', '>', now()->subSeconds(70));
            if ($hasStatus) {
                $q->where(function ($x) {
                    $x->whereNull('presence_status')->orWhereNotIn('presence_status', ['offline', 'ghost']);
                });
            }

            return $q->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        });

        return response()->json(['ids' => $ids]);
    }

    // Giris yapan kullanicinin DEVAM EDEN (playing) online maclari -> geri donebilsin.
    public function myActiveRooms(Request $request)
    {
        $me = $request->user();
        if (! $me) {
            return response()->json(['rooms' => []]);
        }
        $rooms = Room::where('status', 'playing')
            // BOT maçları da banner'da GÖSTERİLİR (kullanıcı direktifi 2026-11-05): insan aktif bir bot
            // maçına "Maça dön" ile dönebilsin. Terk edilen bot odası (insan >2dk görülmedi) aşağıdaki
            // reject döngüsünde no-contest kapatılır -> hayalet/siyah-ekran olmaz. (Eskiden bot hepten
            // hariçti -> aktif maça dönülemiyor + terk edilen oda sonsuza 'playing' kalıp hayalet oluyordu.)
            ->where(function ($q) use ($me) {
                $q->where('p1_user_id', $me->id)->orWhere('p2_user_id', $me->id);
            })
            // Terminal sinyali alan odalar "devam eden" DEGILDIR: status henuz 'finished'e
            // donmemis olsa bile (settle pending / client status gonderemedi) bir bitis isareti
            // varsa banner'da gosterme -> "maci bitti ama hala devam eden mac gozukuyor" fix.
            ->whereNull('end_reason')       // resign/timeout/abandon etiketlenmis
            ->whereNull('p1_result')        // taraflardan biri mac sonucu beyan etmis (won/lost)
            ->whereNull('p2_result')
            // Yalnizca GERCEKTEN canli maclar: son 1 dk icinde guncellenmis (terk/timeout eleme)
            ->where('updated_at', '>', now()->subMinutes(1))
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        // HAYALETI ANINDA TEMIZLE: banner'a bakan kisi zaten ANA SAYFADA; bu sorgu ana sayfa
        // acilisinda calisir. Aday odalardan GERCEKTEN olmus/olu olanlari (sonuc BELLI veya
        // IKISI DE terk) burada an-be-an finalize et -> banner cron/presence beklemeden, ana
        // sayfaya iner inmez dusar. TEK-taraf terk BURADA islenmez (banner "Maça dön" icin;
        // kullanici donebilsin diye KENDI sorgusu onu forfeit etmesin -> o, rakibin poll'u/
        // presence 48sn ile islenir). Olu odalar listeden de cikarilir.
        $rooms = $rooms->reject(function ($r) {
            // BOT ODASI: insan (p1) son GERÇEK oyun poll'u (clock p1_seen) > BOT_ABANDON_S ise TERK ->
            // no-contest kapat (bot cezasız, coin/rating yok), banner'dan düş. Aksi halde (pencere içinde)
            // banner'da KALSIN -> "Maça dön" ile dönülebilir. updated_at bot clock tick'iyle taze tutulduğu
            // için güvenilmez; p1_seen insanın gerçek varlığını gösterir (homepage poll'u bot'ta tazelemez).
            if ($r->bot) {
                $clock = is_array($r->clock) ? $r->clock : [];
                $seen = (float) ($clock['p1_seen'] ?? 0);
                // p1_seen HENÜZ damgalanmadıysa (taze oda, clock NULL) "hiç görülmedi" demek,
                // "uzun süre önce görüldü" DEĞİL. Referansı odanın created_at'ine düşür -> yeni
                // kurulan bot maçı (ilk oyun poll'u p1_seen'i yazmadan önce bu sorgu koşarsa)
                // açılış zarından ÖNCE ABANDON ile kapanmasın (PK6JZ: 0-1sn'de finished bug'ı).
                $ref = $seen > 0 ? $seen : (float) optional($r->created_at)->timestamp;
                if ($ref <= 0 || (microtime(true) - $ref) > self::BOT_ABANDON_S) {
                    $r->status = 'finished';
                    $r->end_reason = $r->end_reason ?? 'ABANDON';
                    $r->version = (int) $r->version + 1;
                    $r->save();

                    return true;
                }

                return false; // aktif bot maçı -> banner'da göster (dönülebilir)
            }
            $reason = $this->deadRoomReason($r);
            if ($reason === null) {
                return false; // canli / tek-taraf -> banner'da kalsin
            }
            $this->finalizeDead($r, $reason);

            return true;
        })->values();

        // LOBI PRESENCE TAZELEME (terk-kaybi kok fix, #V2RDM): kullanici ana sayfada bu sorguyu
        // ~10sn'de bir atar. Reload sonrasi odaya elle "Maca don"la girene kadar oda poll'u
        // BASLAMAZ ve presence damgasi (_seen) tazelenmez -> 45sn'de haksiz ABANDON (oyuncunun
        // OYUN saati doluyken). Sitede (lobide) oldugu KANITLI oyuncunun _seen'ini burada da
        // tazele; donus penceresinde "terk etti" sayilmasin. Yalniz DAMGA vurulur, saat
        // TICK'lenmez (tickClock gibi finalize ETMEZ): donmeye calistigi maci kapatmayalim.
        // Sira-bazli AFK/TIMEOUT started_at'tan bagimsiz isler; bu yalniz "gercekten gitti mi".
        $nowSeen = microtime(true);
        foreach ($rooms as $r) {
            // BOT odasının _seen'ini homepage poll'u TAZELEMEZ: terk penceresi (BOT_ABANDON_S) insanın
            // GERÇEK oyun yokluğunu ölçsün. Aksi halde lobide beklerken p1_seen tazelenir, pencere hiç
            // dolmaz ve terk edilen bot maçı banner'da sonsuza kalır.
            if ($r->bot) {
                continue;
            }
            $clock = $r->clock;
            if (! is_array($clock) || empty($clock) || ! empty($clock['end'])) {
                continue;
            }
            $slot = ((int) $r->p1_user_id === (int) $me->id) ? 'p1' : 'p2';
            $prev = (float) ($clock[$slot.'_seen'] ?? 0);
            if ($nowSeen - $prev >= 4.0) { // en fazla ~4sn'de bir yaz (gereksiz DB yazma yok)
                $r->clock = MatchClock::seen($clock, $slot, $nowSeen);
                $r->save();
            }
        }

        // TURNUVA ODA HARITASI: oda kodu -> {tid, match}. Suren turnuvalarin bracket'inden
        // kurulur. Istemci rejoin'de bunu tournMatchRef'e yazar -> (1) sonuc raporu (bracket
        // ilerler), (2) no-show walkover, (3) "maç hazır" guard calisir. Aksi halde generic
        // rejoin isaretci koymadan girip kendi macini "başka oyun" sanıp confirmLeave ile
        // HÜKMEN terke suruklúyordu (mass-forfeit kok nedeni).
        $tournByCode = [];
        foreach (Tournament::where('status', 'running')->get(['id', 'bracket']) as $tr) {
            foreach (($tr->bracket ?? []) as $round) {
                foreach ($round as $m) {
                    if (! empty($m['room'])) {
                        $tournByCode[$m['room']] = ['tid' => $tr->id, 'match' => $m['key']];
                    }
                }
            }
        }

        // Rakip premium: rakip user_id'lerinden TEK sorguyla plan lookup.
        $oppIds = $rooms->map(fn ($r) => (int) $r->p1_user_id === (int) $me->id ? $r->p2_user_id : $r->p1_user_id)
            ->filter()->unique()->values();
        $premiumMap = $oppIds->isEmpty() ? [] : User::whereIn('id', $oppIds)->get(['id', 'plan', 'plan_until'])
            ->mapWithKeys(fn ($u) => [$u->id => $u->plan_active !== 'free'])->all();
        // Rakip ülke kodu (resume/rejoin'de isim yanı minik bayrak); sync de p1/p2_country döndürür.
        $countryMap = $oppIds->isEmpty() ? [] : User::whereIn('id', $oppIds)->get(['id', 'country'])
            ->mapWithKeys(fn ($u) => [$u->id => $u->country])->all();

        $list = $rooms->map(function ($r) use ($me, $premiumMap, $countryMap, $tournByCode) {
            $mine = ((int) $r->p1_user_id === (int) $me->id) ? 'p1' : 'p2';
            $oppId = $mine === 'p1' ? $r->p2_user_id : $r->p1_user_id;
            $score = $r->state['match']['score'] ?? null;
            $tinfo = $tournByCode[$r->code] ?? null;

            return [
                'code' => $r->code,
                'slot' => $mine,
                'opp_name' => $mine === 'p1' ? $r->p2_name : $r->p1_name,
                'opp_rating' => $mine === 'p1' ? $r->p2_rating : $r->p1_rating,
                'opp_avatar' => $mine === 'p1' ? $r->p2_avatar : $r->p1_avatar,
                'opp_country' => isset($countryMap[$oppId]) ? $countryMap[$oppId] : null,
                'opp_premium' => $premiumMap[$oppId] ?? false,
                'target' => $r->target,
                'score' => $score,
                // SUNUCU-OTORİTER BOT: istemci rejoin'de yerel motoru DEĞİL sunucu akışını kursun.
                'bot' => (bool) $r->bot,
                'bot_level' => $r->bot_level !== null ? (int) $r->bot_level : null,
                // TURNUVA MACI MI: oda koduna tur-uzunlugu cache anahtari yazilmissa turnuva odasidir
                // (matchRoom). Istemci bu odalari oto-resume/banner'dan HARIC tutar -> turnuva maci
                // girisi YALNIZ TournMatchReady akisindan (o tournMatchRef'i set eder). Generic
                // rejoinRoom turnuva odasini isaretci koymadan acinca "maç hazır" penceresi kendi
                // maçını "başka oyun" sanıp confirmLeave ile hükmen terke suruklúyordu (mass-forfeit).
                'tournament' => $tinfo !== null,
                'tid' => $tinfo['tid'] ?? null,
                'tmatch' => $tinfo['match'] ?? null,
                'opp_id' => $oppId !== null ? (int) $oppId : null,
            ];
        })->filter(function ($m) {
            // Hedefe ulasilmis (mac bitmis) odalari listeleme -> "devam eden" degil
            $s = $m['score'];
            $t = (int) ($m['target'] ?? 0);
            if (! $s || $t <= 0) {
                return true;
            }
            $mx = max((int) ($s['white'] ?? 0), (int) ($s['black'] ?? 0));

            return $mx < $t;
        })->values();

        return response()->json(['rooms' => $list]);
    }

    /**
     * Oda GERÇEKTEN bitti/ölü mü? 'decided' (sonuç belli: skor hedefte / tek-oyun / authoritative
     * done) | 'abandon' (İKİSİ DE terk: her iki _seen damgası da PRESENCE_TIMEOUT+GRACE'i geçti) |
     * null (canlı YA DA tek-taraf terk -> banner kalsın, kullanıcı dönebilir). TEK-taraf terk
     * BİLEREK null döner: banner sahibinin kendi sorgusu onu forfeit etmesin (o, rakibin poll'u /
     * presence ile işlenir). Yalnız hayalet banner'ı hızlı düşürmek için "kesin ölü" durumları.
     */
    private function deadRoomReason(Room $room): ?string
    {
        if ($this->decidedWinnerColor($room) !== null) {
            return 'decided';
        }
        $clock = is_array($room->clock) ? $room->clock : [];
        $p1s = $clock['p1_seen'] ?? null;
        $p2s = $clock['p2_seen'] ?? null;
        // Biri hiç damgalanmadıysa "ikisi de terk" diyemeyiz (yüklenmedi mi/terk mi ayrılamaz).
        if ($p1s === null || $p2s === null) {
            return null;
        }
        $now = microtime(true);
        $limit = MatchClock::PRESENCE_TIMEOUT + MatchClock::GRACE;
        if (($now - (float) $p1s) > $limit && ($now - (float) $p2s) > $limit) {
            return 'abandon';
        }

        return null;
    }

    /**
     * Ölü odayı finalize et (banner bir daha göstermesin). 'decided' -> gerçek kazananı yaz
     * (puan satırını backstop idempotent tamamlar; ForfeitLoss ÇAĞRILMAZ). 'abandon' -> no-contest
     * (puan/coin YOK). version++ -> izleyicinin sürüm-kapılı poll'u da 'finished'i yakalar.
     */
    private function finalizeDead(Room $room, string $reason): void
    {
        if ($room->status === 'finished') {
            return;
        }
        if ($reason === 'decided') {
            $color = $this->decidedWinnerColor($room);
            $winnerSlot = $color === 'white' ? 'p1' : 'p2';
            if ($room->p1_result === null) {
                $room->p1_result = $winnerSlot === 'p1' ? 'won' : 'lost';
            }
            if ($room->p2_result === null) {
                $room->p2_result = $winnerSlot === 'p2' ? 'won' : 'lost';
            }
            if ($room->end_reason === null) {
                $room->end_reason = 'NORMAL_WIN';
            }
        } elseif ($room->end_reason === null) {
            $room->end_reason = 'ABANDON';
        }
        $room->status = 'finished';
        $room->version = (int) $room->version + 1;
        $room->save();
        // SUNUCU-OTORİTER ANINDA SONLANDIRMA: terk/timeout/decided biten maçta da HER İKİ satırı aç
        // + PR/şans analizini match_moves'tan hemen tetikle (raporsuz oyuncu da saniyeler içinde dolar).
        if ($reason === 'decided') {
            MatchFinalize::run($room->fresh() ?? $room);
        }
        // EKONOMİK KAPANIŞ (orphan önleme): bahisli maç terminal olunca settle'ı yalnız istemciye
        // BIRAKMA — sunucuda ANINDA dene. Idempotent (settled=false claim); kazanan çözülemezse
        // pending kalır + zamanlanmış matches:backstop-settle süpürür. Akışı asla kırma (best-effort).
        if (((int) $room->stake) > 0 || ((int) $room->bet_pct) > 0) {
            try {
                $this->settleRoom($room->fresh() ?? $room);
            } catch (\Throwable $e) {
                // snapshot yok / kaybeden bakiyesi < stake -> PENDING; cron tekrar dener.
            }
        }
    }

    // Hizli eslesmeyi iptal et (havuzdaki bekleyen odami sil)
    public function matchmakingCancel(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:64']]);
        $user = $request->user('sanctum');
        if (! $user || $user->isBanned()) {
            return $this->fail('Aktif bir hesapla giriş yapmalısın.', $user ? 403 : 401);
        }
        Room::where('status', 'mm_waiting')
            ->where('p1_user_id', $user->id)
            ->whereNull('p2_token')
            ->delete();
        if (Schema::hasTable('active_money_match_claims')) {
            DB::table('active_money_match_claims')->where('user_id', $user->id)->delete();
        }

        return $this->ok();
    }

    // Odaya katil (kod ile)
    public function join(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:40'],
            'rating' => ['nullable', 'integer', 'min:100', 'max:4000'],
            'avatar' => ['nullable', 'string', 'max:300000'],
        ]);
        $authUser = $request->user('sanctum');
        if ($authUser) {
            $data['name'] = $authUser->nickname ?: trim(($authUser->first_name ?? '').' '.($authUser->last_name ?? ''));
            $data['rating'] = (int) ($authUser->rating ?? 1500);
            $data['avatar'] = $authUser->avatar;
        }

        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }

        $slot = $this->slotOf($room, $data['token'], $request);
        if ($slot === null) {
            // requiresAccount (bet_pct>0/stake>0/ranked) normalde kod ile rastgele katılımı engeller.
            // İSTİSNA: kod-paylaşımlı ÖZEL arkadaş odası (mode='friendly') artık potlu (min %10) kuruluyor
            // -> kodu paylaşan arkadaşın HESAPLI rakibi kodla girebilmeli. Misafir (authUser null) yine
            // giremez; snapshot + coin ön-kontrolü (aşağıda) iki tarafı da hesaba bağlar.
            $friendlyCodeJoin = $room->mode === 'friendly' && $authUser;
            if (! $friendlyCodeJoin && ! $this->hasPendingInvite($room->code, $authUser?->id) && RoomAccess::requiresAccount($room)) {
                return $this->fail('Bu maça katılamazsın; sadece izleyebilirsin.', 403);
            }
            if ($this->tournamentSeatDenied($room->code, $authUser?->id)) {
                return $this->fail('Bu turnuva maçında değilsin.', 403);
            }
            if ($room->status !== 'waiting' || $room->bot) {
                return $this->fail('Bu odaya yeni oyuncu alınamaz.', 409);
            }
            // Yeni katilimci
            if ($room->p2_token) {
                return $this->fail('Oda dolu.', 409);
            }
            // EŞZAMANLILIK KALKANI: zaten başka bir maçta oynayan hesap ikinci bir odaya
            // katılamaz (aynı kullanıcı iki maçta + escrow'u atlayan bahisli-oda para-hilesi).
            // Hedef oda hariç tutulur -> kendi odasına yeni token'la yeniden bağlanma bloklanmaz.
            $joinUserId = $authUser?->id;
            if ($this->userInAnyPlaying($joinUserId, $room->id)) {
                return $this->fail('Zaten devam eden bir maçın var. Önce onu bitir.', 409);
            }
            // YÜZDE BAHİS ÖN-KONTROL (enter() ile aynı): potlu kod-paylaşımlı oda -> iki oyuncunun da
            // en az 1 kullanılabilir coin'i olmalı. Kesin tutar snapshot'ta anlık okunur.
            $joinBetPct = (int) ($room->bet_pct ?? 0);
            if ($joinBetPct > 0) {
                $jHost = $room->p1_user_id ? User::find($room->p1_user_id) : null;
                $jP2 = $joinUserId ? User::find($joinUserId) : null;
                $jAvail = fn ($u) => (int) (($u->coins ?? 0) - ($u->coins_reserved ?? 0));
                $jMin = $this->minStake();
                if (! $jHost || ! $jP2
                    || $this->pctStake($jAvail($jHost), $joinBetPct) < $jMin
                    || $this->pctStake($jAvail($jP2), $joinBetPct) < $jMin) {
                    return $this->fail('Bahisli maç için iki oyuncunun da en az '.$jMin.' coin değerinde bahsi olmalı.', 422);
                }
            }
            // HARD GARANTİ: iki oyuncu için ATOMİK maç koltuğu (DB UNIQUE) — enter() ile AYNI.
            $joinHostId = (int) ($room->p1_user_id ?? 0);
            if (! Room::claimMatchSeat((int) $joinUserId, $room->id)) {
                return $this->fail('Zaten devam eden bir maçın var. Önce onu bitir.', 409);
            }
            if ($joinHostId && ! Room::claimMatchSeat($joinHostId, $room->id)) {
                Room::releaseUserMatchSeat((int) $joinUserId, $room->id);

                return $this->fail('Rakip zaten başka bir maçta.', 409);
            }
            // A-15: ikinci koltuk ATOMİK sahiplenilir (enter() ile aynı koşullu-UPDATE deseni). Eskiden
            // oku-kontrol-yaz idi: iki eşzamanlı join ikisi de "boş" görüp sırayla p2'yi eziyordu
            // (ilk katılan oyuncu sessizce koltuğunu kaybediyordu). 0 satır -> başkası kaptı -> 409.
            $claimed = Room::where('id', $room->id)->where('status', 'waiting')->whereNull('p2_token')
                ->update([
                    'p2_token' => $data['token'],
                    'p2_user_id' => $joinUserId,
                    'p2_name' => $data['name'],
                    'p2_rating' => $data['rating'] ?? null,
                    'p2_avatar' => AvatarStore::store($data['avatar'] ?? null), // base64 -> WebP URL (poll gövdesi şişmesin)
                    'status' => 'playing',
                    'updated_at' => now(),
                ]);
            if (! $claimed) {
                Room::releaseUserMatchSeat((int) $joinUserId, $room->id); // odayı alamadım -> kendi koltuğumu bırak

                return $this->fail('Oda dolu.', 409);
            }
            $room->refresh();
            // Bu maça bağlandım -> bekleyen eşleşme havuzum + diğer davetlerim iptal (iki-oyun yarışı).
            $this->clearOtherPending($joinUserId, $room->code);
            // YÜZDE BAHİS SNAPSHOT (enter() ile aynı): kod-paylaşımlı potlu maçta pct_stake_snapshot üret.
            if ($joinBetPct > 0) {
                $this->seedPctStakeSnapshot($room, (int) $room->p1_user_id, (int) $joinUserId, $joinBetPct);
            }
            // Rakip hazir: odayi kurup bekleyen host (p1) uzaktaysa "rakibin geldi" push'u.
            $this->pushToUser((int) $room->p1_user_id, 'Rakibin hazır', ($room->p2_name ?: 'Rakibin').' maça katıldı — başlıyor!', [
                'type' => 'match_ready', 'room' => $room->code,
            ]);
            // Faz 2: kod-tabanlı oda (arkadaş/turnuva) da global otorite açıkken sunucu-otoriter
            // olsun — matchmake ile AYNI. İki oyuncu da belli olduğundan shouldAuthoritative karar
            // verir; staked=false (bu odalar stake=0) ama global SERVER_AUTHORITATIVE açıksa
            // authoritative=true. Böylece arkadaş + turnuva maçlarında da zar/hamle/skor sunucuda.
            if (Schema::hasColumn('rooms', 'authoritative')
                && $this->shouldAuthoritative($room->p1_user_id, $room->p2_user_id, $joinBetPct > 0)) {
                $room->authoritative = true;
                $room->dice_authority = false;
            }
            // MAVI EKRAN KÖK FIX (enter() ile AYNI): otoriter oda açılış tahtasını hemen seed et ki
            // otoriter istemci ilk roll'a kadar boş/mavi ekranda kalmasın. Idempotent.
            if ($room->authoritative && $room->server_state === null) {
                $room->server_match = $this->initServerMatch($room);
                $room->server_state = Backgammon::initialState();
                $room->server_version = 0;
            }
            $room->save();
            $slot = 'p2';
        }

        return response()->json(['room' => $room->toClient(), 'slot' => $slot]);
    }

    // Belirli bir kodla odaya gir: yoksa olustur (p1), varsa katil (p2).
    // Turnuva maclari icin: iki oyuncu ayni kodu kullanip ayni odada bulusur.
    /**
     * Turnuva maç odasında YENİ koltuk yalnız tablodaki iki oyuncuya verilir (A-05). Oda kodları
     * GET /tournaments/{id} ile herkese açık; eskiden herhangi biri boş koltuğa oturup maçı
     * kilitleyebiliyordu (gerçek oyuncu "Oda dolu", no-show red, rapor 409).
     */
    private function tournamentSeatDenied(string $code, ?int $userId): bool
    {
        $allowed = Cache::get(TournamentController::roomPlayersKey($code));
        if (! is_array($allowed) || $allowed === []) {
            return false; // turnuva odası değil (veya kayıt yok) -> normal kurallar
        }

        return ! $userId || ! in_array($userId, array_map('intval', $allowed), true);
    }

    public function enter(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:40'],
            'rating' => ['nullable', 'integer', 'min:100', 'max:4000'],
            'avatar' => ['nullable', 'string', 'max:300000'],
            'time_control' => ['nullable', 'string', 'in:casual,normal,speed'],
            // Davet/turnuva maç uzunluğu (Tek Oyun=1 / Maç). Oda İLK KEZ burada kurulursa
            // server_match init'i bu target'ı kullanır; verilmezse davetten (aşağıda) alınır.
            // Arkadas odasi/davet: FriendGameSetup 3-25 sunar, davet (PresenceController) 1-25 kabul
            // eder. Eskiden burada 1-11 kaldigi icin 13+ davet "The selected target is invalid" ile
            // oda kuramiyordu. (Eslestirme havuzu 1-11'de kalir: create'in targets.* kurali ayri.)
            'target' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);
        $authUser = $request->user('sanctum');
        if ($authUser) {
            $data['name'] = $authUser->nickname ?: trim(($authUser->first_name ?? '').' '.($authUser->last_name ?? ''));
            $data['rating'] = (int) ($authUser->rating ?? 1500);
            $data['avatar'] = $authUser->avatar;
            // Odaya girmek = aktivite: last_seen'i tazele (ping gibi 15sn throttle). Böylece oda
            // SAHİBİ odayı kurar kurmaz "canlı" olur ve HOST TERK KALKANI (aşağıda) yeni kurulan
            // odayı yanlışlıkla "sahip ayrılmış" sanmaz; sahip gidince ping durar, last_seen bayatlar.
            if (! $authUser->last_seen || strtotime((string) $authUser->last_seen) < now()->getTimestamp() - 15) {
                $authUser->last_seen = now();
                $authUser->save();
            }
        }
        $code = strtoupper($code);

        // DAVET AYARLARI: oda bu istekte İLK KEZ kurulacaksa (davet EDEN = p1) maç uzunluğunu
        // ve saati davetin kendisinden (game_invites) al. Aksi halde target odaya HİÇ işlenmez,
        // rooms.target NULL kalır ve initServerMatch 1'e düşer -> "arkadaşla 5'lik seçtik ama
        // 1'lik maç başladı". Gelen açık 'target' önceliklidir; yoksa davet, o da yoksa 1.
        $invite = DB::table('game_invites')->where('room_code', $code)->orderByDesc('id')->first();
        $createAttrs = [
            'p1_token' => $data['token'],
            'p1_user_id' => $authUser?->id,
            'p1_name' => $data['name'],
            'p1_rating' => $data['rating'] ?? null,
            'p1_avatar' => AvatarStore::store($data['avatar'] ?? null), // base64 -> WebP URL (poll gövdesi şişmesin)
            'status' => 'waiting',
            'time_control' => MatchClock::normalizeMode($data['time_control'] ?? ($invite->time_control ?? null)),
            // Turnuva maci: uzunluk sunucuda (matchRoom cache'e yazar; tur/yari final/final) ->
            // istemcinin gonderdigi degere guvenilmez.
            'target' => (int) (Cache::get(TournamentController::roomTargetKey($code)) ?? $data['target'] ?? $invite->target ?? 1),
            'version' => 0,
        ];
        // Davetle kurulan oda = arkadaşlık maçı (create() ile aynı). Böylece show() özel-maç
        // gizliliğini (katılımcı olmayan seyredemez) uygular. Turnuva/rematch enter'ında davet
        // yoktur -> mode dokunulmaz (mevcut davranış korunur).
        if ($invite) {
            // Davet PUANLI mı: davet eden puansız SEÇMEDİYSE (unrated=false) oda 'ranked' olur -> isRanked
            // puanlı sayar (friendly mode gate'ini aşar). Yalnız Çevrimiçi Oyuncular play tuşu unrated=false
            // gönderir (2026-11-01-b direktifi); arkadaş listesi/Oyun Arayanlar/menü daveti hâlâ unrated=true
            // -> 'friendly' (puansız). UYARI: puanlı davet rakip-seçtiği için rating farming'e açıktır
            // (bilinçli kabul; sunucu online-play tuşu ile arkadaş davetini AYIRT EDEMEZ, tek sinyal unrated).
            $inviteUnrated = (bool) ($invite->unrated ?? true);
            $createAttrs['mode'] = $inviteUnrated ? 'friendly' : 'ranked';
            // Puansız bayrağı davetten (davet eden seçti). Oda zaten varsa firstOrCreate dokunmaz.
            $createAttrs['unrated'] = $inviteUnrated;
            // KLASIK TAVLA bayrağı da davetten gelir (davet eden klasik seçtiyse oda klasik olur).
            if (Schema::hasColumn('rooms', 'classic')) {
                $createAttrs['classic'] = (bool) ($invite->classic ?? false);
            }
            // YÜZDE BAHİS: davet eden pot seçti (min %10). p2 enter()'ında snapshot + coin kontrolü
            // yapılır (matchmaking para-yolu ile aynı). Potsuz davet maçı YASAK (kullanıcı direktifi).
            $createAttrs['bet_pct'] = (int) ($invite->bet_pct ?? 0);
            // BIREYSEL DUELLO: davet düello ise oda duel=true + puansız (unrated zaten davetten geldi).
            // Normal arkadaş maçı davranışı DEĞİŞMEZ (duel yoksa/false kolon default 0).
            // Düello SABİT STAKE ile oynanır (potsuz DEĞİL): bet_pct=0 (düz stake), stake=duel_stake.
            // Escrow/settle düelloyu DÜZ tutar (küp çarpanı yok) — escrowAmount + isMoneyCube'de `! duel` guard'ı.
            if (Schema::hasColumn('rooms', 'duel') && ! empty($invite->duel)) {
                $createAttrs['duel'] = true;
                $createAttrs['unrated'] = true;
                $createAttrs['mode'] = 'friendly';
                $createAttrs['bet_pct'] = 0; // düz stake (yüzde değil)
                $createAttrs['stake'] = (int) config('game.duel_stake', 25);
            }
        } elseif (! Cache::has(TournamentController::roomTargetKey($code))) {
            // Davetsiz + turnuva dışı: rastgele kodla kurulan özel oda = arkadaşlık maçı (A-04).
            // Eskiden mode NULL kalıyor ve RatingPolicy NULL'u "dereceli, limitsiz" sayıyordu ->
            // iki hesap yeni kodlarla sınırsız puan kasabiliyordu. friendly -> 24 saatlik aynı-rakip limiti.
            $createAttrs['mode'] = 'friendly';
        }

        // Turnuva turunun elle girilen suresi (dk -> sn): matchRoom cache'e yazar.
        $tournMinutes = Cache::get(TournamentController::roomClockKey($code));
        if ($tournMinutes && Schema::hasColumn('rooms', 'clock_bank')) {
            $createAttrs['clock_bank'] = (int) $tournMinutes * 60;
        }
        // TURNUVA/LİG kalıcı rating bayrağı: roomTargetKey cache'i TAZE iken (oda ilk açılıyor) kolona
        // yaz -> settlement sabit-±delta'yı cache TTL'inden bağımsız okur (2-gün sınırı asimetrisi kapanır,
        // RatingPolicy::isTournament). Lig de aynı cache'i yazar -> otomatik kapsanır.
        if (Schema::hasColumn('rooms', 'flat_rating') && Cache::has(TournamentController::roomTargetKey($code))) {
            $createAttrs['flat_rating'] = true;
        }

        if ($this->tournamentSeatDenied($code, $authUser?->id)) {
            $existing = Room::where('code', $code)->first();
            if (! $existing || $this->slotOf($existing, $data['token'], $request) === null) {
                return $this->fail('Bu turnuva maçında değilsin.', 403);
            }
        }
        // firstOrCreate SELECT→INSERT (atomik DEĞİL): iki oyuncu aynı turnuva/rövanş koduyla aynı
        // anda enter edince ikisi de INSERT edip rooms.code unique'ine 1062 ile çarpıp 500 verirdi
        // (tur-başı yarışı; watch upsert fix'iyle aynı sınıf). Yakalayıp tekrar oku (GameLog deseni).
        try {
            $room = Room::firstOrCreate(['code' => $code], $createAttrs);
        } catch (QueryException $e) {
            $room = Room::where('code', $code)->firstOrFail();
        }

        $slot = $this->slotOf($room, $data['token'], $request);
        if ($slot === null) {
            if (! $this->hasPendingInvite($room->code, $authUser?->id) && RoomAccess::requiresAccount($room)) {
                return $this->fail('Bu maça katılamazsın; sadece izleyebilirsin.', 403);
            }
            if ($room->status !== 'waiting' || $room->bot) {
                return $this->fail('Bu odaya yeni oyuncu alınamaz.', 409);
            }
            if ($room->p2_token) {
                return $this->fail('Oda dolu.', 409);
            }
            // EŞZAMANLILIK KALKANI: zaten başka bir maçta oynayan hesap ikinci bir odaya
            // katılamaz (join() ile aynı; hedef oda hariç -> kendi odasına yeniden bağlanma serbest).
            // TURNUVA ÖNCELİĞİ (kullanıcı direktifi): turnuva maçı committed + süre-kritik (gelmezsen
            // hükmen) -> casual maçtayken turnuva turu gelince giriş ENGELLENMEZ; casual maç terk edilmiş
            // sayılır (presence/abandon ile rakibine çözülür). AMA iki TURNUVA maçı aynı anda yine engellenir
            // ($tournamentOnly: yalnız başka bir turnuva odası bloklar). Casual girişte davranış değişmez.
            $enterUserId = $authUser?->id;
            $isTournamentRoom = Cache::has(TournamentController::roomTargetKey($code));
            if ($this->userInAnyPlaying($enterUserId, $room->id, $isTournamentRoom)) {
                return $this->fail($isTournamentRoom
                    ? 'Başka bir turnuva maçın sürüyor. Önce onu bitir, sonra bu maça gir.'
                    : 'Zaten devam eden bir maçın var. Önce onu bitir.', 409);
            }
            // HOST TERK KALKANI (58MJ7 kök fix): davet eden / oda sahibi (p1) odayı kurup AYRILDIYSA
            // (browser kapatma -> /leave ve cancelInvite çağrılmaz, davet 2dk askıda kalır), kabul eden
            // p2 bu HAYALET odaya girip maçı başlatıyordu; MrOkay tek açılış hamlesini oynuyor, sıra
            // gelmeyen host'a geçiyor ve host NO-SHOW forfeit (MatchClock :427) ile hükmen kaybedip
            // RATING veriyordu -> p2 bedava rating farm'ı. Maçı BAŞLATMADAN host'un canlı olduğunu
            // users.last_seen (her /ping 10sn + enter'da tazelenir) ile doğrula. Bayatsa (HOST gitmiş)
            // maça SOKMA, bekleyen daveti 'expired' yap (banner geri gelmesin), p2'yi dostça uyar.
            // Turnuva HARİÇ (kendi no-show akışı var). Host kendi odasına reconnect ederse slot!=null
            // -> bu dala hiç girmez; eşleşme (matchmake) ve bot yolu da bu p2-claim dalını kullanmaz.
            $hostId = (int) ($room->p1_user_id ?? 0);
            $isTournamentRoom = Cache::has(TournamentController::roomTargetKey($code));
            if ($hostId && $enterUserId !== $hostId && ! $isTournamentRoom) {
                $host = User::find($hostId);
                // last_seen YOKSA (hiç aktivite damgası) "gitti mi / hiç gelmedi mi" ayrılamaz ->
                // presence ATLA (izin ver), codebase presence felsefesiyle tutarlı. Üretimde gerçek
                // host odayı enter() ile kurarken last_seen damgalanır (+ app ping) -> daima dolu;
                // yalnız GERÇEKTEN görünüp sonra bayatlayan host bloklanır (sentetik null host değil).
                $hostSeen = $host?->last_seen;
                if ($hostSeen && strtotime((string) $hostSeen) < now()->getTimestamp() - self::HOST_PRESENCE_MAX_S) {
                    DB::table('game_invites')->where('room_code', $room->code)
                        ->where('status', 'pending')->update(['status' => 'expired', 'updated_at' => now()]);

                    return $this->fail('Davet eden oyundan ayrıldı. Tekrar davet iste.', 409);
                }
            }
            // YÜZDE BAHİS ÖN-KONTROL: bu oda potlu (davet/play min %10) ise iki oyuncunun da en az
            // 1 kullanılabilir coin'i olmalı (matchmaking :491-494 ile aynı). Yetmezse maça HİÇ sokma
            // (snapshot 0 / tek-taraflı pot anlamsız). Kesin tutar snapshot'ta anlık okunur.
            $enterBetPct = (int) ($room->bet_pct ?? 0);
            if ($enterBetPct > 0) {
                $hostUser = $room->p1_user_id ? User::find($room->p1_user_id) : null;
                $p2User = $enterUserId ? User::find($enterUserId) : null;
                $avail = fn ($u) => (int) (($u->coins ?? 0) - ($u->coins_reserved ?? 0));
                $eMin = $this->minStake();
                if (! $hostUser || ! $p2User
                    || $this->pctStake($avail($hostUser), $enterBetPct) < $eMin
                    || $this->pctStake($avail($p2User), $enterBetPct) < $eMin) {
                    return $this->fail('Bahisli maç için iki oyuncunun da en az '.$eMin.' coin değerinde bahsi olmalı.', 422);
                }
            }
            // DÜELLO SABİT STAKE ÖN-KONTROL: iki oyuncunun da en az stake kadar KULLANILABİLİR
            // (coins − coins_reserved) bakiyesi olmalı. Yetmezse maça HİÇ sokma (tek-taraflı escrow
            // anlamsız). Gerçek rezerve seat-claim sonrası (aşağıda). claimMatchSeat tek-aktif-maç
            // garantisi -> bu pencerede başka maç bakiyeyi drene edemez (rezerve güvenli).
            $enterIsDuel = Schema::hasColumn('rooms', 'duel') && (bool) ($room->duel ?? false);
            $enterStake = (int) ($room->stake ?? 0);
            if ($enterIsDuel && $enterStake > 0) {
                $hostUser = $room->p1_user_id ? User::find($room->p1_user_id) : null;
                $p2User = $enterUserId ? User::find($enterUserId) : null;
                $availD = fn ($u) => (int) (($u->coins ?? 0) - ($u->coins_reserved ?? 0));
                if (! $hostUser || ! $p2User || $availD($hostUser) < $enterStake || $availD($p2User) < $enterStake) {
                    return $this->fail('Düello için iki oyuncunun da yeterli coin\'i olmalı.', 422);
                }
            }
            // C1 (davet/özel-oda yolu): matchmaking'deki (:500-519) eşzamanlı-çift-bahis kalkanının
            // karşılığı. enter() şimdiye dek yalnız claimMatchSeat'e (koltuk maç BİTİNCE bırakılır)
            // güveniyordu -> "bitmiş-ama-henüz-settle-olmamış" (~2-4dk) bahisli maç penceresinde oyuncu
            // İKİNCİ bir bahisli özel maça girip aynı (settle-olmamış, dolayısıyla hâlâ yüksek) bakiyeden
            // tekrar %-stake snapshot'ı alıyordu (serkankara vakası: 13029'dan iki kez 6514 -> ~%100
            // riske; 6515'in %50'si = 3257 olmalıydı). HEM host (p1) HEM giren (p2) için: önce biten
            // bahisli odaları hemen settle etmeyi dene (bakiye tazelenir -> seedPctStakeSnapshot doğru
            // hesaplar); hâlâ sonuçlanmamışı olan taraf varsa maça SOKMA. stake=0 turnuva/arkadaş
            // odaları etkilenmez (kapı bet_pct/stake>0). STALE_UNSETTLED_MIN penceresiyle sınırlı ->
            // eski terk-mezar odalar kalıcı bloklamaz (matchmaking ile aynı semantik).
            if ($enterBetPct > 0 || $enterStake > 0) {
                foreach (array_values(array_unique(array_filter([(int) $room->p1_user_id, (int) $enterUserId]))) as $stakedUid) {
                    $this->settleFinishedStakedRooms($stakedUid);
                }
                if ($this->userInUnsettledStakedMatch((int) $room->p1_user_id, $room->id)
                    || $this->userInUnsettledStakedMatch((int) $enterUserId, $room->id)) {
                    return $this->fail('Henüz sonuçlanmamış bahisli bir maçın var. Önce onun bitip hesaplanmasını bekle.', 422);
                }
            }
            // HARD GARANTİ: iki oyuncu için ATOMİK maç koltuğu (DB UNIQUE). userInAnyPlaying yarışı
            // kaçırsa bile (sub-sn eşzamanlı match+accept) bu kesin engeller. p2 kapmadan ÖNCE kilitle;
            // oda kapılamazsa (başkası aldı) kendi koltuğumu geri bırak (host'unki kazananındır).
            $hostId = (int) ($room->p1_user_id ?? 0);
            if (! Room::claimMatchSeat((int) $enterUserId, $room->id)) {
                return $this->fail('Zaten devam eden bir maçın var. Önce onu bitir.', 409);
            }
            if ($hostId && ! Room::claimMatchSeat($hostId, $room->id)) {
                Room::releaseUserMatchSeat((int) $enterUserId, $room->id);

                return $this->fail('Rakip zaten başka bir maçta.', 409);
            }
            // Faz 2: kod-tabanlı oda (arkadaş/turnuva) da global otorite açıkken sunucu-otoriter
            // olsun — matchmake ile AYNI. İki oyuncu da belli olduğundan shouldAuthoritative karar
            // verir; staked=false (bu odalar stake=0) ama global SERVER_AUTHORITATIVE açıksa
            // authoritative=true. Böylece arkadaş + turnuva maçlarında da zar/hamle/skor sunucuda.
            $upd = [
                'p2_token' => $data['token'],
                'p2_user_id' => $enterUserId,
                'p2_name' => $data['name'],
                'p2_rating' => $data['rating'] ?? null,
                'p2_avatar' => AvatarStore::store($data['avatar'] ?? null), // base64 -> WebP URL (poll gövdesi şişmesin)
                'status' => 'playing',
            ];
            if (Schema::hasColumn('rooms', 'authoritative')
                && $this->shouldAuthoritative($room->p1_user_id, $enterUserId, $enterBetPct > 0)) {
                $upd['authoritative'] = true;
                $upd['dice_authority'] = false;
            }
            // ATOMİK p2 KLAKANI (çift-kabul/çift-tık yarışı): p2 slotunu YALNIZ hâlâ boş + oda
            // 'waiting' iken kap. İki eşzamanlı enter -> yalnız biri satır günceller; diğeri
            // 0 satır -> "Oda dolu" 409. lockForUpdate YOK (room_commands deadlock'u [[eszamanli-roll-deadlock]]
            // gibi kilit tuzağına düşmesin) -> koşullu UPDATE yeterli.
            $claimed = Room::where('id', $room->id)
                ->where('status', 'waiting')
                ->where(function ($q) {
                    $q->whereNull('p2_token')->orWhere('p2_token', '');
                })
                ->update($upd);
            if ($claimed === 0) {
                Room::releaseUserMatchSeat((int) $enterUserId, $room->id); // odayı alamadım -> kendi koltuğumu bırak

                return $this->fail('Oda dolu.', 409);
            }
            $room->refresh();
            // Bu maça bağlandım -> bekleyen eşleşme havuzum + diğer davetlerim iptal (iki-oyun yarışı).
            $this->clearOtherPending($enterUserId, $code);
            $slot = 'p2';
            // YÜZDE BAHİS SNAPSHOT: davet/play potlu maçında iki oyuncunun anlık kullanılabilir
            // bakiyesinin %'sini pct_stake_snapshot'a yaz (matchmaking :505 ile AYNI formül). settle
            // bunu kullanır; yoksa 409 PENDING'e düşer. initServerMatch (aşağıda) snapshot'ı KORUR.
            if ($enterBetPct > 0) {
                $this->seedPctStakeSnapshot($room, (int) $room->p1_user_id, (int) $enterUserId, $enterBetPct);
            }
            // DÜELLO SABİT STAKE ESCROW: iki oyuncudan da DÜZ stake rezerve et (küp çarpanı YOK ->
            // escrowAmount `! duel` ile ×1). settle + releaseEscrow AYNI tutarı bırakır (drift yok).
            // Bakiye ön-kontrolü yukarıda; claimMatchSeat tek-aktif-maç garantisi -> rezerve güvenli.
            if ($enterIsDuel && $enterStake > 0 && Schema::hasColumn('users', 'coins_reserved')) {
                DB::transaction(function () use ($room, $enterUserId, $enterStake) {
                    $uids = array_values(array_unique(array_filter([(int) $room->p1_user_id, (int) $enterUserId])));
                    sort($uids); // deterministik kilit sırası (deadlock önleme, settle ile aynı desen)
                    foreach ($uids as $uid) {
                        $u = User::lockForUpdate()->find($uid);
                        if ($u) {
                            $u->coins_reserved = (int) ($u->coins_reserved ?? 0) + $enterStake;
                            $u->save();
                        }
                    }
                    if (Schema::hasColumn('rooms', 'escrowed')) {
                        Room::where('id', $room->id)->update(['escrowed' => true]);
                    }
                });
                $room->refresh();
            }
            // MAVI EKRAN KÖK FIX (turnuva/arkadaş "çekmiyor/giremedi"): otoriter oda AÇILIŞ tahtasını
            // SEED et. Matchmaking/bot yolu zaten server_state=initialState() ile kurar; enter() yolu
            // (turnuva + davet) authoritative=true yapıp tahtayı HİÇ kurmuyordu -> otoriter istemci
            // server_state gelene (ilk roll) kadar BOŞ/mavi ekranda kalıyor, rakip bekleyip terk edince
            // hayalet galibiyet/no-contest doğuruyordu. roll() pre-seed'li state'i zaten tolere eder
            // (bot odaları birebir böyle). Idempotent: yalnız henüz kurulmadıysa.
            if ($room->authoritative && $room->server_state === null) {
                $room->server_match = $this->initServerMatch($room);
                $room->server_state = Backgammon::initialState();
                $room->server_version = 0;
                $room->save();
            }
        }

        return response()->json(['room' => $room->toClient(), 'slot' => $slot]);
    }

    /**
     * Yüzde-bahis (bet_pct) maçında pct_stake_snapshot'ı üret: iki oyuncunun ANLIK kullanılabilir
     * bakiyesinin (coins - coins_reserved) bet_pct %'si. settle (settleRoom :786) bunu okur; kazanan
     * min(iki bahis) alır. Davet/play yolu (enter) için; matchmaking kendi inline snapshot'ını yazar
     * (:505, AYNI formül). lockForUpdate ile eşzamanlı bakiye okuma tutarlı. server_match'e merge eder
     * (initServerMatch snapshot'ı korur). ponytail: ortak helper yalnız enter'da; matchmaking inline
     * çalışıyor, para-yolunu bozmamak için birleştirme ertelendi.
     */
    private function seedPctStakeSnapshot(Room $room, int $p1Id, int $p2Id, int $betPct): void
    {
        DB::transaction(function () use ($room, $p1Id, $p2Id, $betPct) {
            $p1 = User::lockForUpdate()->find($p1Id);
            $p2 = User::lockForUpdate()->find($p2Id);
            $avail = fn ($u) => (int) max(0, ($u->coins ?? 0) - ($u->coins_reserved ?? 0));
            $sm = is_array($room->server_match) ? $room->server_match : [];
            $sm['pct_stake_snapshot'] = [
                (string) $p1Id => (int) floor(($p1 ? $avail($p1) : 0) * $betPct / 100),
                (string) $p2Id => (int) floor(($p2 ? $avail($p2) : 0) * $betPct / 100),
            ];
            $room->server_match = $sm;
            $room->save();
        });
    }

    // Oda durumunu getir (polling). ?since=version verilirse degismediyse 204.
    public function show(Request $request, string $code)
    {
        TourneyBots::kick(); // turnuva test botlari (bot turnuvasi yoksa no-op)
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        // Poll aninda saati ilerlet + kayip (TIMEOUT/AFK_TIMEOUT/ABANDON) kosulunu uygula.
        // Token verilirse poll edenin VARLIK (presence) damgasi tazelenir -> terk tespiti.
        // (state degismeden; kayip olursa applyClockEnd version'i artirir.)
        $token = (string) $request->header('X-Room-Token', $request->query('token', ''));
        $slot = $this->slotOf($room, $token, $request);
        // Kullanıcı direktifi: BOT hariç tüm maçlar izlenebilir. Bot maçları özel akıştır
        // (izleyiciye açık değil); diğer tüm maçlar (davet dahil) katılımcı olmayanlarca izlenebilir.
        if ($room->bot && $slot === null) {
            return $this->fail('Bot maçları izlenemez.', 403);
        }
        // ADİL ZAR v2: oyuncu commit'i gördükten sonra kendi tohumunu poll ile yollar (?cs=hex).
        // Kilitsiz okuma -> koşullu (atomik) UPDATE: zar atılmışsa / araya başka yazım girdiyse no-op.
        if ($slot !== null && $request->query('cs') !== null) {
            $this->contributeClientSeedAtomic($room, $slot, $request->query('cs'));
        }
        $this->tickClock($room, $slot);

        // MM_WAITING HEARTBEAT: arayanin kendi poll'u (slot p1) odayi "canli" tutar. cleanupStale +
        // seekers created_at YERINE updated_at'e bakar -> sekmesi acik aktif arayan havuzda/listede
        // kalir; sekme kapaninca poll durur, updated_at donar, 2 dk sonra temizlenir (terk tespiti).
        // Yazim amplifikasyonu: yalnizca 30sn'de bir tazele (2 dk pencere icinde bol pay).
        if ($room->status === 'mm_waiting' && $slot === 'p1'
            && $room->updated_at && $room->updated_at->lt(now()->subSeconds(30))) {
            Room::where('id', $room->id)->update(['updated_at' => now()]);
        }

        // DAVET REDDİ: hedefli davetle açılmış ve hâlâ rakip bekleyen odada davet eden (p1) poll'unda
        // reddi öğrenir. Eskiden respond() yalnız game_invites.status='declined' yazıyordu; bekleyen
        // oda değişmediği için show() 204 dönüyor, davet eden "{ad} bekleniyor"da sonsuza dek kalıyordu.
        // 204 kısayolundan ÖNCE: bekleyen odada saat çalışmaz -> aksi halde bayrak hiç ulaşmaz.
        if ($slot === 'p1' && $room->status === 'waiting' && ! $room->p2_token) {
            $declined = DB::table('game_invites')
                ->where('room_code', $room->code)
                ->where('status', 'declined')
                ->exists();
            if ($declined) {
                $payload = $room->toClient();
                $payload['invite_declined'] = true;

                return response()->json(['room' => $payload]);
            }
        }

        $since = (int) $request->query('since', -1);
        // KÖK FIX (KAYBEDEN KİLİDİ #29ZZT): "değişti mi" kıyası, istemcinin `since` olarak
        // GÖNDERDİĞİ sayaçla AYNI sayaca bakmalı. Otoriter oda istemcisi `since`=server_version
        // (appliedServerVersionRef) gönderir; legacy `version` ise otoriter akışta ARTMAZ (legacy
        // PUT sync kaldırıldı) -> legacy `version` ile kıyaslamak DAİMA unchanged=true verir ve
        // maç bitince (saat DURUNCA) 204 döner: kazananın bitiren hamlesi + server_match.done
        // KAYBEDENE HİÇ ulaşmaz, kaybeden aktif tahtada kilitli kalır. Otoriterde server_version
        // ile kıyasla; legacy odada eski davranış (version) korunur.
        $authoritative = (bool) $room->authoritative;
        $effectiveVersion = $authoritative ? (int) $room->server_version : (int) $room->version;
        $unchanged = $since >= 0 && $effectiveVersion <= $since;
        $clock = $this->clockView($room);
        $clockRunning = $clock && ! empty($clock['running']);

        // Degismediyse VE saat calismiyorsa 204. Saat calisiyorsa (sira/AFK geri sayimi
        // akiyor) her poll'de guncel saat gonderilmeli -> 204 verme, ama buyuk state
        // blob'unu tekrar gondermemek icin state=null (client yalniz clock okur).
        if ($unchanged && ! $clockRunning) {
            return response()->noContent();
        }
        $payload = $room->toClient();
        if ($unchanged) {
            // Delta: değişmediyse büyük tahta blob'unu tekrar taşıma (legacy `state` ve otoriter
            // `server_state` ikisi de). İstemci sürüm ilerlemediği için zaten yeniden uygulamaz;
            // saat için poll devam eder. Sürüm ilerleyince (hamle/maç-sonu) tam state yollanır.
            $payload['state'] = null;
            $payload['server_state'] = null;
        }
        $payload['clock'] = $clock;

        return response()->json(['room' => $payload]);
    }

    /**
     * RÖVANŞ: biten odada "ayni ayarlarla yeniden" teklifi. Her oyuncu bir kez cevap verir
     * (accept=true istiyorum / false reddediyorum). IKI taraf da 'yes' derse sunucu AYNI
     * ayarlarla (uzunluk, bahis, bet_pct, mod, tempo) YENI oda acar; kodu iki tarafa da
     * show() ile ulasir, istemciler o odaya girer. Biten oda yeniden kullanilamaz
     * (settle onu 'finished' + 'settled' isaretler) -> rovans daima yeni odadir.
     */
    public function rematch(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'accept' => ['required', 'boolean'],
        ]);
        if (! Schema::hasColumn('rooms', 'rematch_p1')) {
            return $this->fail('Rövanş bu sunucuda kapalı.', 503);
        }
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        $slot = $this->slotOf($room, $data['token'], $request);
        if ($slot === null) {
            return $this->fail('Bu odada değilsin.', 403);
        }
        if (! $room->p1_token || ! $room->p2_token) {
            return $this->fail('Rakip yok.', 409);
        }
        if ($room->status !== 'finished') {
            return $this->fail('Rövanş yalnız tamamlanmış maçtan sonra açılabilir.', 409);
        }
        $moneyRoom = RoomAccess::requiresAccount($room);
        if ($moneyRoom && ! $room->settled) {
            return $this->fail('Önce mevcut maçın settlement işlemi tamamlanmalı.', 409);
        }

        // RÖVANŞ CEVABI = oda değişikliği: server_version'ı BUMP et. Aksi halde maç bitince (saat
        // durunca) show() 204 döner ve karşı taraf rövanş isteğini/cevabını POLL ile HİÇ görmezdi.
        // A-16: cevap oda satırı KİLİTLİ yazılır. Eskiden iki taraf aynı anda kabul edince ikisi de
        // bayat version+1 yazıyor (bir bump kayboluyor -> sürüm-kapılı poll cevabı kaçırıyordu) ve
        // karar bayat kopyadan veriliyordu. Karar her zaman kilit sonrası taze satırdan.
        $room = DB::transaction(function () use ($room, $slot, $data) {
            $locked = Room::where('id', $room->id)->lockForUpdate()->first();
            $locked->{'rematch_'.$slot} = $data['accept'] ? 'yes' : 'no';
            $locked->server_version = (int) $locked->server_version + 1;
            $locked->version = (int) $locked->version + 1;
            $locked->save();

            return $locked;
        });

        // Iki taraf da kabul -> yeni odayi TEK kez ac (yaris: lockForUpdate + kod bir kez yazilir).
        if ($room->rematch_p1 === 'yes' && $room->rematch_p2 === 'yes' && ! $room->rematch_code) {
            $stake = (int) $room->stake;
            $betPct = (int) $room->bet_pct;
            // Oyunculardan biri (çoğunlukla teklifi yollayıp ana sayfaya dönen taraf) başka bir aktif
            // maçtaysa rövanş AÇILMAZ: açılsaydı yeni oda 'playing'+saat-çalışır başlar, o oyuncu orada
            // olmadığı için saati biter ve hiç girmediği maçı hükmen kaybederdi. Para maçı değil, HER
            // maç için kontrol et (eski kod yalnız bahisli odayı sayıyordu -> serbest rövanşta forfeit).
            if (Room::userHasOtherActiveMatch((int) $room->p1_user_id, (int) $room->id)
                || Room::userHasOtherActiveMatch((int) $room->p2_user_id, (int) $room->id)) {
                $room->{'rematch_'.$slot} = null;
                $room->server_version = (int) $room->server_version + 1;
                $room->version = (int) $room->version + 1;
                $room->save();

                return $this->fail('Oyunculardan biri başka bir maçta.', 409);
            }
            try {
                $newCode = $this->openRematchRoom($room);
            } catch (\RuntimeException $e) {
                // Bahis karsilanamiyor -> teklifi geri al ki taraflar "bekliyor"da asili kalmasin.
                $room->rematch_p1 = null;
                $room->rematch_p2 = null;
                $room->server_version = (int) $room->server_version + 1;
                $room->version = (int) $room->version + 1;
                $room->save();

                return $this->fail($e->getMessage(), 422);
            }
            $room->rematch_code = $newCode;
        }

        return response()->json([
            'ok' => true,
            'rematch' => [
                'p1' => $room->rematch_p1,
                'p2' => $room->rematch_p2,
                'code' => $room->rematch_code,
            ],
        ]);
    }

    /**
     * Rovans odasini ayni ayarlarla ac (atomik). Slotlar KORUNUR (p1/p2 ayni oyuncu) -> istemci
     * renk/slot mantigini degistirmeden devam eder. Sabit bahiste ESCROW yeniden kurulur:
     * kullanilabilir bakiye (coins - coins_reserved) yetmiyorsa oda ACILMAZ (RuntimeException).
     */
    private function openRematchRoom(Room $old): string
    {
        return DB::transaction(function () use ($old) {
            $locked = Room::where('id', $old->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'finished') {
                throw new \RuntimeException('Rövanş yalnız tamamlanmış maçtan sonra açılabilir.');
            }
            if (RoomAccess::requiresAccount($locked) && ! $locked->settled) {
                throw new \RuntimeException('Önce mevcut maçın settlement işlemi tamamlanmalı.');
            }
            if ($locked->rematch_code) {
                return $locked->rematch_code; // rakip cagrisi zaten acti
            }
            $participantIds = array_values(array_unique(array_filter([
                (int) $locked->p1_user_id, (int) $locked->p2_user_id,
            ])));
            if (count($participantIds) !== 2) {
                throw new \RuntimeException('Rövanş için iki doğrulanmış oyuncu gerekir.');
            }
            sort($participantIds);
            foreach ($participantIds as $uid) {
                $participant = User::lockForUpdate()->find($uid);
                if (! $participant || $participant->isBanned()) {
                    throw new \RuntimeException('Rövanş için iki aktif hesap gerekir.');
                }
                if (Room::userHasOtherActiveMatch($uid, (int) $locked->id)) {
                    throw new \RuntimeException('Oyunculardan biri başka bir maçta — rövanş açılamadı.');
                }
            }
            $stake = (int) $locked->stake;
            $escrowed = false;
            // ESCROW: sabit bahis -> iki oyuncunun stake'ini yeniden rezerve et (matchmaking ile ayni
            // kural). Deadlock'a karsi user'lar sirali-id kilitlenir.
            if ($stake > 0 && Schema::hasColumn('users', 'coins_reserved')
                && $locked->p1_user_id && $locked->p2_user_id) {
                // Para oyununda en kötü (stake×48) rezerve edilir (matchmaking/settle ile AYNI tutar).
                $reserveAmt = $this->escrowAmount($locked);
                $uids = [(int) $locked->p1_user_id, (int) $locked->p2_user_id];
                sort($uids);
                $lk = [];
                foreach ($uids as $uid) {
                    $lk[$uid] = User::lockForUpdate()->find($uid);
                }
                $p1u = $lk[$locked->p1_user_id] ?? null;
                $p2u = $lk[$locked->p2_user_id] ?? null;
                $avail = fn ($u) => (int) (($u->coins ?? 0) - ($u->coins_reserved ?? 0));
                if (! $p1u || ! $p2u || $avail($p1u) < $reserveAmt || $avail($p2u) < $reserveAmt) {
                    throw new \RuntimeException('Bahis için yeterli bakiye yok.');
                }
                $p1u->coins_reserved = (int) ($p1u->coins_reserved ?? 0) + $reserveAmt;
                $p2u->coins_reserved = (int) ($p2u->coins_reserved ?? 0) + $reserveAmt;
                $p1u->save();
                $p2u->save();
                $escrowed = true;
            }

            // YÜZDE BAHİS (bet_pct) RÖVANŞI: matchmaking gibi pct_stake_snapshot HESAPLA. Eski kod
            // yalnız bet_pct'yi kopyalayıp snapshot'ı ATLIYORDU -> yeni oda snapshot'sız kuruluyor,
            // maç bitince settle `null['id']` ile PHP 8.2'de 500 (Internal Server Error) veriyordu
            // (#8DZT4). Snapshot'ı YENİ oda server_match'ine yaz; ilk roll initServerMatch KORUR.
            $rematchBetPct = (int) $locked->bet_pct;
            $pctSnapshot = null;
            if ($rematchBetPct > 0 && $locked->p1_user_id && $locked->p2_user_id) {
                $uids = [(int) $locked->p1_user_id, (int) $locked->p2_user_id];
                sort($uids);
                $lk = [];
                foreach ($uids as $uid) {
                    $lk[$uid] = User::lockForUpdate()->find($uid);
                }
                $p1u = $lk[$locked->p1_user_id] ?? null;
                $p2u = $lk[$locked->p2_user_id] ?? null;
                $avail = fn ($u) => (int) (($u->coins ?? 0) - ($u->coins_reserved ?? 0));
                $rMin = $this->minStake();
                if (! $p1u || ! $p2u
                    || $this->pctStake($avail($p1u), $rematchBetPct) < $rMin
                    || $this->pctStake($avail($p2u), $rematchBetPct) < $rMin) {
                    throw new \RuntimeException('Yüzde bahis rövanşı için en az '.$rMin.' coin değerinde bahis gerekir.');
                }
                $pctSnapshot = [
                    (string) $locked->p1_user_id => (int) floor($avail($p1u) * $rematchBetPct / 100),
                    (string) $locked->p2_user_id => (int) floor($avail($p2u) * $rematchBetPct / 100),
                ];
            }

            $fields = [
                'code' => $this->generateCode(),
                'p1_token' => $locked->p1_token,
                'p1_user_id' => $locked->p1_user_id,
                'p1_name' => $locked->p1_name,
                'p1_rating' => $locked->p1_rating,
                'p1_avatar' => $locked->p1_avatar,
                'p2_token' => $locked->p2_token,
                'p2_user_id' => $locked->p2_user_id,
                'p2_name' => $locked->p2_name,
                'p2_rating' => $locked->p2_rating,
                'p2_avatar' => $locked->p2_avatar,
                'status' => 'playing', // iki oyuncu da oturmus -> beklemeye gerek yok
                'stake' => $stake,
                'bet_pct' => (int) $locked->bet_pct,
                'target' => $locked->target,
                'targets' => $locked->targets,
                'mode' => $locked->mode,
                'unrated' => (bool) $locked->unrated, // puansız maçın rövanşı da puansız
                'time_control' => $locked->time_control,
                'version' => 0,
            ];
            if (Schema::hasColumn('rooms', 'stakes')) {
                $fields['stakes'] = $locked->stakes;
            }
            if (Schema::hasColumn('rooms', 'escrowed')) {
                $fields['escrowed'] = $escrowed;
            }
            // Otorite bayraklari aynen tasinir (zar/hamle kaynagi degismesin).
            if (Schema::hasColumn('rooms', 'authoritative')) {
                $fields['authoritative'] = (bool) $locked->authoritative;
            }
            if (Schema::hasColumn('rooms', 'dice_authority')) {
                $fields['dice_authority'] = (bool) $locked->dice_authority;
            }
            // Yüzde bahis snapshot'ı YENİ oda server_match'ine tohumla (matchmaking ile aynı biçim).
            if ($pctSnapshot !== null) {
                $fields['server_match'] = ['pct_stake_snapshot' => $pctSnapshot];
            }
            $newRoom = Room::create($fields); // yeni tohum/commit Room::creating ile kurulurken uretilir (provably-fair taze)
            if (RoomAccess::requiresAccount($locked)) {
                foreach ($participantIds as $uid) {
                    if (! Room::claimActiveMoneySlot($uid, (int) $newRoom->id)) {
                        throw new \RuntimeException('RÃ¶vanÅŸ iÃ§in aktif para maÃ§Ä± claim edilemedi.');
                    }
                }
            }

            $locked->rematch_code = $fields['code'];
            // Eski oda kapanir: rovans YENI odada oynanir (Canli Maclar'da olu oda gorunmesin,
            // C1 bahis guardi eski odayi 'oynaniyor' saymasin).
            $locked->status = 'finished';
            // RÖVANŞ KODU yazıldı: server_version'ı BUMP et ki İKİ tarafın poll'u da (204'e
            // takılmadan) yeni oda kodunu alıp maça girsin.
            $locked->server_version = (int) $locked->server_version + 1;
            $locked->version = (int) $locked->version + 1;
            $locked->save();

            return $fields['code'];
        });
    }

    // Oyuncu maci TERK eder -> TERK EDEN KAYBEDER (rakip kazanir). Anlik forfeit.
    // Sekme kapama/gezinme sirasinda cagrilir (sendBeacon); presence 60sn'yi beklemeden
    // sonucu netlestirir. Yalniz CANLI (playing, bitmemis) macta anlamli.
    public function leave(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            // TURNUVA MACINA GECIS: istemci bu maci NO-CONTEST (kazanan/kaybeden YOK, puan/coin degismez,
            // stake iade) kapatmak ister. Yalniz SUNUCU dogrularsa onurlanir (oyuncunun gercekten hazir
            // bir turnuva maci varsa) -> kaybeden oyuncu para macindan cezasiz kacamaz.
            'tournament' => ['nullable', 'boolean'],
        ]);

        // A-14: oda satırı KİLİTLİ okunur -> eşzamanlı hamle/pes/poll ile terk kararı yarışmaz
        // (bayat kopya save() edilip bir hamlenin/kazananın üzerine yazılmaz).
        return DB::transaction(function () use ($data, $code, $request) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $room) {
                return response()->json(['ok' => true]);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }
            // BEKLEYEN ODA (rakip henüz yok): sahibi ayrılınca oda kapanır ve bu odaya ait bekleyen
            // davetler düşer. Eskiden no-op'tu: davetli, sahibi gitmiş odayı kabul edip giriyor, maç
            // başlayınca sahip "terk" ile (puan kaybederek) yeniliyordu. (matchmakingCancel ile aynı desen.)
            if ($room->status === 'waiting' && $slot === 'p1' && ! $room->p2_token) {
                if (Schema::hasTable('game_invites')) {
                    DB::table('game_invites')->where('room_code', $room->code)->where('status', 'pending')
                        ->update(['status' => 'expired', 'updated_at' => now()]);
                }
                $room->delete();

                return response()->json(['ok' => true, 'clock' => null]);
            }
            $clock = is_array($room->clock) ? $room->clock : [];
            $ended = ! empty($clock['end']) || $room->status === 'finished';
            // KORUMA: maç ODA DURUMUNDA (oynanışta) zaten sonuçlandıysa (kazanan belli) geç gelen
            // terk sinyali sonucu EZMESIN. Aksi halde KAZANAN sekmeyi kapatınca winner=other(leaver)
            // ile kazanan ters çevriliyor, kazanan "terk edip kaybetti" gibi yazılıyordu (DrBakır bug'ı).
            $decided = $this->decidedWinnerColor($room) !== null;
            if ($room->status === 'playing' && ! $ended && ! $decided) {
                $wantsTourn = $request->boolean('tournament');
                // KÖK FIX (R7G8Q / ardasahan2004, 2026-11-24): leave(tournament=true) YALNIZCA "başka
                // casual maçtan turnuva maçıma geç -> mevcut maçı no-contest kapat" amaçlıdır. Bayat
                // tournMatchRef'li oto-geçiş efekti (App.tsx tournNotices) oyuncuyu KENDİ canlı turnuva
                // maçına "geç" dedirtince bırakılan oda ZATEN turnuva odası oluyor -> no-contest
                // doğrulanamıyor ve ESKİDEN winner=rakip forfeit yazılıp oyuncu kendi maçından 0-3
                // ELENİYORDU ("oyun devam ederken lobiye attı"). Turnuva odasında leave(tournament)
                // ASLA forfeit DEĞİL -> NO-OP: oyuncu oynamaya devam etsin (gerçek terk zaten
                // presence/stall süpürmesiyle grace'li ele alınır).
                // Oda-turnuva tespiti iki katmanlı: önce ucuz cache (roomTargetKey, 2 gün TTL),
                // cache düşmüşse (bellek baskısı) bracket DB'den doğrula -> koruma cache'e bağımlı
                // değil. && kısa-devre: bracket taraması YALNIZ tournament=true + cache-miss'te çalışır
                // (casual sekme-kapama leave'inde HİÇ çalışmaz).
                if ($wantsTourn
                    && (Cache::has(TournamentController::roomTargetKey($room->code))
                        || $this->isLiveTournamentRoomFor($request->user()?->id, $room->code))) {
                    return response()->json(['ok' => true, 'clock' => $this->clockView($room)]);
                }
                // NO-CONTEST (turnuva maçına geçiş): oyuncu başka bir (turnuva dışı) maçtayken turnuva
                // maçına çekiliyor -> mevcut maç kazananSIZ kapanır. Sunucu, oyuncunun GERÇEKTEN hazır bir
                // turnuva maçı olduğunu doğrular; aksi halde normal ABANDON (rakip kazanır).
                // (Buraya geldiysek oda turnuva odası DEĞİL -> eski `! Cache::has(...)` guard'ı korunur.)
                $noContest = $wantsTourn && $this->hasReadyTournamentMatch($request->user()?->id);
                $clock['end'] = ['reason' => 'ABANDON', 'winner' => $noContest ? null : MatchClock::other($slot)];
                $this->applyClockEnd($room, $clock);
                $room->clock = $clock;
                $room->save();
            }

            return response()->json(['ok' => true, 'clock' => $this->clockView($room)]);
        });
    }

    /** Bu oda, oyuncunun ŞU AN oynanan (kazananı belirsiz) bir turnuva maçının odası mı? leave()
     *  forfeit-koruması bunu roomTargetKey cache'ine EK olarak kullanır: cache düşse bile (bellek
     *  baskısı / 2 gün sonrası) turnuva oyuncusu kendi canlı maçından leave ile ELENMESİN. */
    private function isLiveTournamentRoomFor(?int $userId, string $code): bool
    {
        if (! $userId) {
            return false;
        }
        foreach (Tournament::where('status', 'running')->get(['id', 'bracket']) as $tr) {
            foreach (($tr->bracket ?? []) as $round) {
                foreach ($round as $m) {
                    if (($m['room'] ?? null) === $code && empty($m['winner'])
                        && (($m['p1']['id'] ?? null) === $userId || ($m['p2']['id'] ?? null) === $userId)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** Oyuncunun ŞU AN oynanmayı bekleyen (kazananı belirsiz) bir turnuva maçı var mı? No-contest
     *  terk yetkisini SUNUCU bununla doğrular (client flag'ine güvenilmez). */
    private function hasReadyTournamentMatch(?int $userId): bool
    {
        if (! $userId) {
            return false;
        }
        foreach (Tournament::where('status', 'running')->get(['id', 'bracket']) as $tr) {
            foreach (($tr->bracket ?? []) as $round) {
                foreach ($round as $m) {
                    if (empty($m['winner']) && ! empty($m['p1']['id']) && ! empty($m['p2']['id'])
                        && ($m['p1']['id'] === $userId || $m['p2']['id'] === $userId)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    // Oyun durumunu guncelle (hamle). Sadece odadaki oyuncular.
    public function update(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'state' => ['required', 'array'],
            'status' => ['nullable', 'string', 'in:playing,finished'],
        ]);

        return DB::transaction(function () use ($data, $code, $request) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $room) {
                return $this->fail('Oda bulunamadı.', 404);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }

            if (! $room->acceptsLegacyState()) {
                return $this->fail('Bu odanın oyun durumu yalnız sunucu aksiyonlarıyla değiştirilebilir.', 409);
            }

            // ---- BAĞIMSIZ Faz 1: sunucu-otoriter ZAR eşleşmesi (dice_authority odalar) ----
            // İstemcinin OYNADIĞI zar (state.turnStart.dice) SUNUCUNUN verdiği açık elle eşleşmeli;
            // aksi halde istemci kendi zarını enjekte etmiş -> REDDET (zar değeri seçme hilesi kapanır).
            // Tur rengi değişince açık el tüketilmiş sayılır (sıradaki roll yeni el üretir).
            if ($room->dice_authority && ! $room->authoritative) {
                $prev = is_array($room->state) ? $room->state : null;
                $newDiceKey = $this->diceBaseKey($data['state']['turnStart']['dice'] ?? null);

                if ($newDiceKey !== null) {
                    $issued = (int) $room->dice_roll_index;
                    $consumed = (int) $room->dice_consumed;
                    $rolls = is_array($room->dice_rolls) ? $room->dice_rolls : [];
                    $openKey = ($issued > $consumed && ! empty($rolls))
                        ? $this->diceBaseKey($rolls[count($rolls) - 1]['dice'] ?? null)
                        : null;

                    // AÇILIŞ MUAFİYETİ: her oyunun ilk eli serverRoll'dan GELMEZ; oda kodu + oyun no'dan
                    // DETERMINISTIK üretilir (iki istemci aynı). Sunucu aynı değeri yeniden hesaplar
                    // (SeededOpening = JS `seededOpening` byte-exact portu) ve o eli MUAF tutar.
                    // gameNo = maça dek toplam puan (state.match.score) — istemci ile aynı formül.
                    $score = $data['state']['match']['score'] ?? null;
                    $gameNo = is_array($score)
                        ? (int) ($score['white'] ?? 0) + (int) ($score['black'] ?? 0)
                        : 0;
                    $openingKey = $this->diceBaseKey(SeededOpening::dice($room->code, $gameNo));

                    $mismatch = ($newDiceKey !== $openKey && $newDiceKey !== $openingKey);
                    if ($mismatch) {
                        if (config('dice.enforce', false)) {
                            // ENFORCE: istemci zarı sunucununkiyle uyuşmuyor -> reddet (hile kapanır).
                            return $this->fail('Zar sunucudan alınmalı (geçersiz zar).', 422, ['reason' => 'dice-forgery']);
                        }
                        // SHADOW: reddetme ama LOGLA -> canlıda enforce açmadan önce yanlış-red
                        // (meşru oyunu kıracak edge-case) var mı gör. Beklenen: hiç log olmamalı.
                        Log::warning('dice.shadow-mismatch', [
                            'room' => $room->code, 'slot' => $slot, 'played' => $newDiceKey,
                            'open' => $openKey, 'opening' => $openingKey, 'gameNo' => $gameNo,
                        ]);
                    }
                }

                // Tüketim: tur rengi değiştiyse açık el(ler) tüketildi -> consumed = issued.
                $prevTurn = $prev['turnStart']['turn'] ?? null;
                $newTurn = $data['state']['turnStart']['turn'] ?? null;
                if ($prevTurn !== null && $newTurn !== null && $prevTurn !== $newTurn) {
                    $room->dice_consumed = (int) $room->dice_roll_index;
                }
            }

            $room->state = $data['state'];
            $room->version = $room->version + 1;
            // ---- Sunucu-otoriter saat + AFK ----
            $now = microtime(true);
            $clock = is_array($room->clock) ? $room->clock : [];
            if (empty($clock)) {
                // Ilk gercek guncelleme: state.match.target biliniyorsa saati kur.
                $target = (int) ($data['state']['match']['target'] ?? $room->target ?? 0);
                if ($target > 0) {
                    $clock = MatchClock::init($room->time_control, $target, $now, $room->clock_bank ? (int) $room->clock_bank : null);
                }
            }
            if (! empty($clock)) {
                // $slot = istegi yapanin slotu -> sira DEVRINI yalniz sira sahibi tetikleyebilir.
                $clock = MatchClock::onUpdate($clock, $data['state'], $slot, $now);
                $clock = MatchClock::seen($clock, $slot, $now); // hamle yapan present
                if (! empty($clock['end'])) {
                    $this->applyClockEnd($room, $clock);
                } else {
                    $this->tagNormalEnd($room, $data['state']);
                }
                $room->clock = $clock;
            } else {
                $this->tagNormalEnd($room, $data['state']);
            }

            // Client status is intent/legacy metadata only. A room becomes finished
            // here only when the server can derive a terminal winner from the canonical
            // state (or when applyClockEnd already finalized a server timeout).
            if ($room->status !== 'finished' && $this->decidedWinnerColor($room) !== null) {
                $winnerColor = $this->decidedWinnerColor($room);
                $winnerSlot = $winnerColor === 'white' ? 'p1' : 'p2';
                $room->status = 'finished';
                $room->p1_result = $room->p1_result ?? ($winnerSlot === 'p1' ? 'won' : 'lost');
                $room->p2_result = $room->p2_result ?? ($winnerSlot === 'p2' ? 'won' : 'lost');
                $room->end_reason = $room->end_reason ?? 'NORMAL_WIN';
            }

            $room->save();

            return response()->json([
                'version' => $room->version,
                'status' => $room->status,
                'clock' => $this->clockView($room),
            ]);
        });
    }

    // Saati poll aninda ilerlet: kayip kosulu olustuysa maci sonlandir (idempotent).
    // $slot verilirse poll edenin VARLIK damgasi (throttle ile) tazelenir -> terk tespiti.
    //
    // A-14 (KİLİT): poll kilitsiz okur; yazma gerekirse (presence/bot-heal/kayıp) oda satırı
    // lockForUpdate ile TAZE okunup hesap kilit altında YENİDEN yapılır. Eskiden bayat kopya
    // save() ediliyordu -> eşzamanlı bir hamlenin clock/server_match yazımı ezilebiliyordu.
    // Yazma gerekmeyen (çoğunluk) poll'lar kilit almaz.
    public function tickClock(Room $room, ?string $slot = null): void
    {
        $probe = clone $room;
        if (! $this->tickClockCore($probe, $slot, microtime(true), false)['changed']) {
            return;
        }
        $ended = false;
        DB::transaction(function () use ($room, $slot, &$ended) {
            $fresh = Room::where('id', $room->id)->lockForUpdate()->first();
            if (! $fresh) {
                return;
            }
            $r = $this->tickClockCore($fresh, $slot, microtime(true), true);
            if ($r['changed']) {
                $fresh->save();
            }
            $ended = $r['ended'];
            $room->setRawAttributes($fresh->getAttributes(), true);
        });
        // TIMEOUT/AFK/TERK bir "hamle" değildir -> normalde yalnız poll'da yakalanır. Push çağında
        // (yedek poll yavaş) bitişi RAKİBE ANINDA yayınla: iki taraftan hangisi önce poll edip bitişi
        // yakalarsa diğerine hemen ulaşır -> "kazandım ama ekran beklemede kaldı" olmaz (dormant no-op).
        if ($ended) {
            $this->broadcastRoom($room->code);
        }
    }

    /**
     * tickClock hesabı: $room'u BELLEKTE değiştirir (kaydetmez). $apply=false -> yan etkisiz
     * "yazma gerekir mi" yoklaması (applyClockEnd çağrılmaz). Dönüş: changed/ended.
     *
     * @return array{changed: bool, ended: bool}
     */
    private function tickClockCore(Room $room, ?string $slot, float $now, bool $apply): array
    {
        $none = ['changed' => false, 'ended' => false];
        $clock = $room->clock;
        if (! is_array($clock) || empty($clock)) {
            return $none;
        }
        if (! empty($clock['end'])) {
            return $none;
        }
        // MAC BITTI -> saat DURUR. Aksi halde kazanan ilan edildikten sonra da her poll'da
        // tick isliyor ve istemci sonuc ekraninin ARKASINDA akan bir sayac gosteriyordu.
        $sm = is_array($room->server_match) ? $room->server_match : null;
        if ($room->status === 'finished' || ($sm && ! empty($sm['done']))) {
            return $none;
        }
        $changed = false;
        // Varlik damgasi: en fazla PRESENCE_WRITE_THROTTLE_S'de bir yaz (poll ~1.2sn; gereksiz
        // ağır rooms.clock JSON yazmasını kes -> turnuva DB yükü düşer, terk tespiti etkilenmez).
        if ($slot !== null) {
            $prev = (float) ($clock[$slot.'_seen'] ?? 0);
            if ($now - $prev >= self::PRESENCE_WRITE_THROTTLE_S) {
                $clock = MatchClock::seen($clock, $slot, $now);
                $changed = true;
            }
        }
        // ── BOT MAÇI SAAT SELF-HEAL (yüzlerce "bot küpte/turda dondu" şikayetinin KÖK çözümü) ──
        // Bot SUNUCU-taraflı oynar, ASLA poll etmez -> iki kronik arıza:
        //  (a) p2_seen hiç tazelenmez -> presence bot'u "terk etti" sanar -> SAHTE-ABANDON (insan
        //      forfeit'le kazanır/kaybeder).
        //  (b) Saat bir kez bota (p2) yaslanınca (herhangi bir aksiyon dalı saati sürmeyi atlarsa:
        //      bot küp take/drop, senkron bot turu, vb.) turn_slot p2'de KİLİTLENİR. İnsanın (p1)
        //      poll'u onUpdate'te "yetkisiz" (requester p1 != current p2) sayılıp saati İLERLETEMEZ
        //      -> KALICI DONMA (istemci "rakip yanıtı bekleniyor"da asılı kalır).
        // Çözüm bir sonraki poll'da KENDİLİĞİNDEN kurtarır, hangi dal saati atlamış olursa olsun:
        //   (1) botu her zaman "present" say (bot asla terk etmez);
        //   (2) küp yanıtı BEKLENMİYORSA saat sahibini OYUN SIRASINA göre yeniden senkronla.
        if ($room->bot && empty($clock['end'])) {
            if ($now - (float) ($clock['p2_seen'] ?? 0) >= self::PRESENCE_WRITE_THROTTLE_S) {
                $clock = MatchClock::seen($clock, 'p2', $now);
                $changed = true;
            }
            $ss = is_array($room->server_state) ? $room->server_state : [];
            $pending = is_array($sm) ? ($sm['cube']['pending'] ?? null) : null;
            // İSTENEN slot = MatchClock::turnSlotFromState mantığı. KÜP TEKLİFİ beklerken aktif taraf
            // YANITLAYANDIR (white teklif -> p2 karar; black teklif -> p1 karar); teklif yoksa oyun
            // sırası. ESKİ sürüm yalnız pending===null'ı ele alıyordu -> BOT REDOUBLE teklifinde
            // (pending=black, saat p2'de takılı) insan yanıt saatini alamıyor/kilit açılmıyordu.
            if ($pending === 'white') {
                $want = 'p2';
            } elseif ($pending === 'black') {
                $want = 'p1';
            } else {
                $want = (($ss['turn'] ?? 'white') === 'black') ? 'p2' : 'p1';
            }
            if (($clock['turn_slot'] ?? null) !== $want) {
                // Saat gerçek sıra sahibiyle çelişiyor -> yeni segment aç (kilidi kır). started_at now:
                // yanlış geçmiş süre yazılmaz; taraf roll/karar verince zaten now'a sıfırlanır.
                $clock['turn_slot'] = $want;
                $clock['started_at'] = $now;
                $clock['running'] = true;
                $changed = true;
            }
        }
        // BOT SAATİ ASLA DOLMASIN (bot-unavailable haksız forfeit kökü): bir bot senkron + ANINDA
        // oynar -> "süre" kaybetmez. Sırası botta (p2) iken saat işliyorsa, bu YALNIZCA sunucu botun
        // hamlesini üretemediği (gnubg/validator anlık doygunluk/hiccup) içindir; süre kaybı DEĞİL.
        // Segment başını now'a iterek bot bankasını DONDUR -> timeout forfeit olmaz; gnubg boşalınca
        // bot oynar, maç sürer. (İnsan turunda saat normal işler; graceHumanAfterBot ayrı ele alır.)
        if ($room->bot && ($clock['turn_slot'] ?? null) === 'p2' && ! empty($clock['running']) && empty($clock['end'])) {
            $clock['started_at'] = $now;
            $room->clock = $clock;

            return ['changed' => true, 'ended' => false];
        }
        // İNSAN ABSENT -> BOT MAÇINDA KAYBETMEZ (C3X4Y kök fix: "beni oyundan attı ve geri aldı").
        // Bot GERÇEK rakip değil; insanın istemcisi geçici kopunca (sekme arka plan / ağ blip'i /
        // "oyundan atılma") beklettiği kimse yok -> presence-ABANDON (45sn) VEYA AFK/TIMEOUT ile
        // forfeit HAKSIZ. İnsan (p1) GERÇEKTEN gitmişse (p1_seen PRESENCE_TIMEOUT'tan bayat) saati
        // DONDUR ve tick'i ATLA -> end hiç yazılmaz, oda 'playing' kalır (banner/myActiveRooms ile
        // dönünce kaldığı yerden devam). KÖK: bot self-heal (yukarıda) p2'yi daima "present" tutar;
        // böylece maybeEnd'de yalnız p1 "gone" sayılıp insan bota karşı tek taraflı ABANDON yiyordu.
        // Present (poll eden) insanda p1_seen taze (en çok ~PRESENCE_WRITE_THROTTLE_S=15sn) -> bu dal
        // TETİKLENMEZ, idle insana AFK/TIMEOUT normal işler.
        // XKV9H KÖK FIX: eski koşul `turn_slot==='p1' && running` idi -> SAAT DURUYORKEN (açılış /
        // oyunlar-arası / ilk zarı/küpü beklerken, running=false) koruma ATLANIYOR, maybeEnd'in
        // presence-ABANDON'u (saat çalışmasa da geçerli) insanı bota karşı HÜKMEN kaybettiriyordu
        // (oda 45sn'de 'finished' + p1_result='lost' -> istemci returnToOrigin ile Tek Oyun'a düşer).
        // Düzeltme: bot maçında p1 bayatladığında running/turn fark etmeksizin tick'i atla. p1_seen
        // null (hiç poll etmemiş) ise maybeEnd zaten presence-ABANDON yazmaz -> o dalı tick'e bırak.
        // Sömürü yok: bot maçında stake backstop'ça atlanır; gerçekten dönmeyen oda reapStaleRoom ile
        // NO-CONTEST (puan/coin/kayıp YOK) kapanır.
        if ($room->bot && empty($clock['end'])
            && ($clock['p1_seen'] ?? null) !== null
            && ($now - (float) $clock['p1_seen']) > MatchClock::PRESENCE_TIMEOUT) {
            if (! empty($clock['running'])) {
                $clock['started_at'] = $now; // saati dondur (yalnız işliyorsa anlamlı)
            }
            $room->clock = $clock;

            return ['changed' => true, 'ended' => false];
        }
        $ticked = MatchClock::tick($clock, $now);
        $ended = false;
        if (! empty($ticked['end'])) {
            $clock = $ticked;
            if ($apply) {
                $this->applyClockEnd($room, $clock);
            }
            $changed = true;
            $ended = true;
        }
        if ($changed) {
            $room->clock = $clock;
        }

        return ['changed' => $changed, 'ended' => $ended];
    }

    /**
     * ZAMANLANMIS SÜPÜRME: kimsenin poll etmediği (updated_at BAYAT) 'playing' odaları finalize
     * eder -> oda bir gün 'playing'de asılı kalmaz, hayalet "Devam Eden Maç" + izleyici DONMASI
     * üretmez. Poll yolundakiyle AYNI mantık (MatchClock presence/timeout); ek olarak _seen
     * damgası hiç oluşmamış (never-polled) ya da sonucu belli olup finalize edilmemiş odalar için
     * yedek. Çağıran YALNIZ bayat (canlı olmayan) odaları vermeli -> canlı maçı yanlışlıkla
     * bitirmez (canlı maç ~1.5sn'de bir poll eder, updated_at hiç bayatlamaz). Değişiklik -> true.
     */
    public function reapStaleRoom(Room $room): bool
    {
        if ($room->status !== 'playing') {
            return false;
        }
        // 1) presence/saat/AFK: ikisi-de-terk (no-contest) / biri-terk / timeout -> applyClockEnd.
        $this->tickClock($room, null);
        if ($room->status === 'finished') {
            return true;
        }
        // 2) Sonuç BELLİ (hedefe ulaşılmış skor / tek-oyun) ama istemci finalize edememiş ->
        //    'finished' işaretle + karşılıklı sonuç yaz. Puan satırlarını backstop (idempotent)
        //    tamamlar; burada ForfeitLoss ÇAĞIRMA (normal galibiyet, terk değil).
        $color = $this->decidedWinnerColor($room);
        if ($color !== null) {
            $winnerSlot = $color === 'white' ? 'p1' : 'p2';
            if ($room->p1_result === null) {
                $room->p1_result = $winnerSlot === 'p1' ? 'won' : 'lost';
            }
            if ($room->p2_result === null) {
                $room->p2_result = $winnerSlot === 'p2' ? 'won' : 'lost';
            }
            if ($room->end_reason === null) {
                $room->end_reason = 'NORMAL_WIN';
            }
            $room->status = 'finished';
            $room->version = $room->version + 1;
            $room->save();

            return true;
        }
        // 3) Sonuçsuz + uzun süredir bayat (never-polled dahil): no-contest ABANDON ile bitir
        //    (puan/coin YOK). Çağıran yalnız updated_at bayat odaları verir -> canlı maç değil.
        $room->status = 'finished';
        if ($room->end_reason === null) {
            $room->end_reason = 'ABANDON';
        }
        $room->version = $room->version + 1;
        $room->save();
        // ESCROW: sonuçsuz bayat oda -> rezerve edilen stake'i iki oyuncuya geri bırak (aksi halde
        // coins_reserved kilitli kalırdı). Idempotent + yalnız escrowed odalarda etkili.
        $this->releaseEscrow($room);

        return true;
    }

    /**
     * AUTHORITATIVE saat: legacy update() çağrılmadığı için saati server_state/server_match'ten
     * SÜR. İlk çağrıda init; her aksiyonda (roll/move/cube/resign) segment ilerler. turnsPlayed
     * yerine server_version (monotonik) -> imza her aksiyonda değişir; onUpdate delay+bankayı
     * doğru işler. Kayıp olursa applyClockEnd (server_match forfeit). $room->clock set edilir
     * (çağıran KAYDEDER). AFK/presence/timeout MatchClock ile aynı (legacy ile ortak motor).
     */
    private function driveAuthoritativeClock(Room $room, string $slot, float $now): void
    {
        $clock = is_array($room->clock) ? $room->clock : [];
        if (empty($clock)) {
            $target = (int) (($room->server_match['target'] ?? null) ?? $room->target ?? 1);
            $clock = MatchClock::init($room->time_control, max(1, $target), $now, $room->clock_bank ? (int) $room->clock_bank : null);
        }
        $ss = is_array($room->server_state) ? $room->server_state : [];
        $sm = is_array($room->server_match) ? $room->server_match : [];
        $winner = $ss ? Backgammon::winner($ss) : null;
        $clockState = [
            'turnStart' => ['turn' => $ss['turn'] ?? 'white'],
            'played' => [],
            'turnsPlayed' => (int) $room->server_version, // monotonik: her aksiyonda imza değişir
            'starter' => '',
            'match' => ['cube' => $sm['cube'] ?? ['value' => 1, 'owner' => null]],
            'cubePending' => $sm['cube']['pending'] ?? null,
            'gameEnd' => $winner ? ['winner' => $winner] : null,
            'matchOver' => ! empty($sm['done']),
        ];
        // FORGE-KALKANI BYPASS (null requester): authoritative state SUNUCU-hesaplıdır — her komut
        // (roll/move/cube) server_state'i mutasyondan ÖNCE sıra-sahipliğini doğrular, istemci forge
        // EDEMEZ. onUpdate'in "yalnız mevcut sıra sahibi saati ilerletebilir" guard'ı (requester===
        // current) burada GEREKSİZ ve ZARARLIDIR: yeni-oyun açılışını "ilk çağıran" tetikler (SIRA
        // KONTROLÜ YOK) ve çağıran bir önceki oyunun turn_slot'undan FARKLIYSA guard geçişi yetkisiz
        // sayıp turn_slot'u ESKİ oyuncuda DONDURUYORDU -> started_at eski kalıp AFK/süre SIRASI OLMAYAN
        // oyuncuyu yakıyordu (GAHQZ: ramazan açılış 6-5'i beklerken abuzerkadayıf backgammon'la hükmen
        // kaybetti). null -> her meşru authoritative geçiş yetkili; turn_slot daima tahtanın turn'üne
        // senkronlanır. Legacy PUT yolu (update(), ~2487) $slot'u KORUR -> client-authored state için
        // forge kalkanı aynen durur (bkz. test_non_owner_update_does_not_reset_afk).
        $clock = MatchClock::onUpdate($clock, $clockState, null, $now);
        $clock = MatchClock::seen($clock, $slot, $now);
        if (! empty($clock['end'])) {
            $this->applyClockEnd($room, $clock);
        }
        $room->clock = $clock;
    }

    /**
     * BOT REVEAL GRACE: bot turu sürüldükten SONRA çağrılır. Sıra/saat insana (p1) döndüyse ve saat
     * çalışıyorsa, yeni segmentin started_at'ını MatchClock::BOT_REVEAL_GRACE kadar İLERİ iter.
     * Böylece istemcinin botun hamlesini reveal/animasyonla gösterdiği (sonra oto-roll ettiği) süre
     * insanın bankasından İŞLEMEZ ("sıra botta ama benim sürem azalıyor" kök fix). İnsan roll/karar
     * verince started_at zaten gerçek now'a sıfırlanır -> sömürüye kapalı; kayıp bitmişse dokunmaz.
     */
    private function graceHumanAfterBot(Room $room): void
    {
        $clock = is_array($room->clock) ? $room->clock : [];
        if (($clock['turn_slot'] ?? null) === 'p1' && empty($clock['end']) && ! empty($clock['running'])) {
            $clock['started_at'] = (float) ($clock['started_at'] ?? microtime(true)) + MatchClock::BOT_REVEAL_GRACE;
            $room->clock = $clock;
        }
    }

    /**
     * IN-FLIGHT VARIS DAMGASI ("Gonderiliyor..." haksiz AFK/terk KOKU — yuzlerce turnuva sikayeti):
     * bir oyun komutu (hamle/zar/kup/pes) AGIR islenmeden ONCE, komutu gonderen oyuncunun _acted
     * (+ _seen) damgasini KISA, ayri bir tx'te DB'ye yazar. Boylece komut yavas validate/lock/retry'de
     * takilsa bile RAKIBIN rutin poll'u (kilitsiz tickClock) o oyuncuyu "hareketsiz" sanip haksiz
     * AFK/TIMEOUT ilan edemez: MatchClock::maybeEnd _acted'i in-flight kalkani olarak kullanir
     * (deadline'lari poll 'now'u yerine son komut VARISina gore olcer). Idempotent: retry'ler
     * damgayi tazeler, komutun kendisi command_id ile tekil uygulanir. En iyi caba: hata komutu
     * BLOKLAMAZ (damga yazilamazsa akis normal devam eder, en kotu halde eski davranis).
     */
    private function stampActed(string $code, string $token, Request $request): void
    {
        try {
            DB::transaction(function () use ($code, $token, $request) {
                $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
                if (! $room) {
                    return;
                }
                $clock = is_array($room->clock) ? $room->clock : null;
                if (! is_array($clock) || empty($clock) || ! empty($clock['end'])) {
                    return; // saat yok / zaten bitti -> damgaya gerek yok
                }
                $slot = $this->slotOf($room, $token, $request);
                if ($slot === null || ($room->bot && $slot === 'p2')) {
                    return; // odada degil / bot slotu -> damgalama
                }
                $now = microtime(true);
                $clock[$slot.'_acted'] = $now; // in-flight AFK/timeout kalkani
                $clock[$slot.'_seen'] = $now;  // presence (terk) de tazelensin
                $room->clock = $clock;
                $room->save();
            });
        } catch (\Throwable $e) {
            // yut: damga en iyi caba, komut akisini asla bozmaz
        }
    }

    /**
     * GERÇEK-ZAMANLI PUSH (polling -> push, "A" adımı): oda değiştiğinde (hamle/zar/küp/pes/saat)
     * istemcilere ANINDA yayınla -> rakip 1.2sn poll beklemez. Payload = show() 'room' yanıtının
     * AYNISI (toClient + clock) -> istemci mevcut poll-uygulama mantığını değiştirmeden kullanır.
     *
     * GÜVENLİ / DORMANT: BROADCAST_CONNECTION ayarlı değilse (varsayılan 'null') event no-op'tur.
     * Bot odaları YAYINLANMAZ (tek-insan; bot hamlesi zaten move yanıtında döner). Herhangi bir
     * yayın hatası (Reverb kapalı/düşük) try/catch ile YUTULUR -> oyun akışı ASLA bozulmaz
     * (yavaş poll yedeği zaten güncel durumu getirir). Çağıran taze oda kodunu verir; burada
     * yeniden okunur ki commit SONRASI (tutarlı) durum yayınlansın.
     */
    private function broadcastRoom(string $code): void
    {
        try {
            $room = Room::where('code', strtoupper($code))->first();
            if (! $room || $room->bot) {
                return; // oda yok / bot odası -> yayınlama
            }
            $payload = array_merge($room->toClient(), ['clock' => $this->clockView($room)]);
            event(new RoomUpdated($room->code, $payload));
        } catch (\Throwable $e) {
            // yut: push en iyi çaba; mutasyon/istek akışını asla bozmaz (poll yedeği var)
        }
    }

    /**
     * GERÇEK-ZAMANLI PUSH YAPILANDIRMASI (public): istemci Reverb'e bağlanmak için app KEY'ini +
     * push'un açık olup olmadığını buradan ÇALIŞMA ANINDA çeker (build'e gömülmez -> key değişse
     * rebuild gerekmez, panelden/.env'den aç-kapa yapılabilir). SECRET ASLA dönmez (yalnız public
     * key; Pusher protokolünde key zaten istemcide görünür). enabled=false iken istemci Echo'yu HİÇ
     * kurmaz -> saf poll davranışı (dormant). Host/port/scheme istemci tarafında window.location'dan
     * türetilir (aynı alan adı, 443/wss) -> ayrı env'e gerek yok.
     */
    public function realtimeConfig()
    {
        return response()->json([
            'enabled' => config('broadcasting.default') === 'reverb',
            'key' => (string) config('broadcasting.connections.reverb.key', ''),
            // Admin-tetikli güncelleme sinyali: panelden "Güncelleme Bildir"e basınca artar.
            // İstemci (autoUpdate) boot'taki değeri baz alır; artınca güncelleme banner'ı gösterir.
            'updateNonce' => Setting::int('update_nonce', 0),
            // Lig sayfası logoları (admin panel: Ayarlar > Site Ayarları > Lig Logoları). Boşsa gömülü
            // statik varsayılan. Değer uploads diskine göre yol -> tam URL (/uploads/...) döndürülür.
            'superLigLogo' => ($sl = Setting::get('super_lig_logo', '')) !== '' ? '/uploads/'.ltrim($sl, '/') : '/super-lig-logo.png',
            'takimlarLigiLogo' => ($tl = Setting::get('takimlar_ligi_logo', '')) !== '' ? '/uploads/'.ltrim($tl, '/') : '/takimlar-ligi-logo.png',
        ]);
    }

    // Istemciye donen canli saat goruntusu (beyaz/siyah/delay/aktif/AFK/kayip) veya null.
    private function clockView(Room $room): ?array
    {
        $clock = $room->clock;
        if (! is_array($clock) || empty($clock)) {
            return null;
        }

        return MatchClock::clientView($clock, microtime(true));
    }

    /**
     * Maç ODA DURUMUNDA (oynanışta) zaten sonuçlandı mı? Sonuçlandıysa kazananın rengini
     * ('white'|'black') döndürür, yoksa null. Geç gelen terk/timeout sinyali BUNU EZMEMELİ
     * (kazananı ters çevirmesin). Öncelik: authoritative server_match -> maç skoru (hedef) ->
     * tek-oyun gameEnd.winner. p{slot}_result KULLANILMAZ (onu forfeit'in kendisi set eder ->
     * yalnızca GERÇEK oynanış sonucuna bakılır).
     */
    private function decidedWinnerColor(Room $room): ?string
    {
        if ($room->authoritative && is_array($room->server_match)) {
            $sm = $room->server_match;
            if (! empty($sm['done']) && in_array($sm['winner'] ?? null, ['white', 'black'], true)) {
                return $sm['winner'];
            }

            return null; // authoritative ama bitmemiş -> karar yok
        }
        $state = is_array($room->state) ? $room->state : [];
        $match = is_array($state['match'] ?? null) ? $state['match'] : [];
        $score = is_array($match['score'] ?? null) ? $match['score'] : null;
        $target = (int) ($room->target ?? ($match['target'] ?? 1));
        if ($score !== null && isset($score['white'], $score['black']) && $target > 0) {
            $w = (int) $score['white'];
            $b = (int) $score['black'];
            if ($w !== $b && ($w >= $target || $b >= $target)) {
                return $w > $b ? 'white' : 'black';
            }
        }
        $ge = is_array($state['gameEnd'] ?? null) ? $state['gameEnd'] : null;
        if ($target <= 1 && $ge !== null && in_array($ge['winner'] ?? null, ['white', 'black'], true)) {
            return $ge['winner'];
        }

        return null;
    }

    // Saat kaybini (TIMEOUT/AFK_TIMEOUT) mac sonucuna yansit: forfeit + karsilikli sonuc + end_reason.
    // Saat sahiplik-korumali oldugu icin sunucunun belirledigi kazanan guvenlidir (forge-korumasi).
    private function applyClockEnd(Room $room, array $clock): void
    {
        $end = $clock['end'];
        $winnerSlot = $end['winner']; // 'p1'|'p2'
        $reason = $end['reason'];     // TIMEOUT|AFK_TIMEOUT|ABANDON|ADMIN_KICK
        // FORCE (yalnız ADMIN_KICK): yönetici kararı kesindir -> adil-oyun kalkanlarını (ghost-win
        // no-contest indirimi) ATLA. Böylece rakip hiç hamle yapmamış olsa bile ATILAN kesin kaybeder
        // ("atılan kişi puan kaybeder" sözünü harfiyen tutar). Bot/decidedColor korumaları aynen kalır.
        $force = ! empty($end['force']);
        // KORUMA: maç oynanışta zaten sonuçlandıysa geç timeout/AFK sinyali kazananı TERS
        // çeviremez -> GERÇEK kazananı kullan (ForfeitLoss yanlış kaybedeni yazmasın). Karar yoksa
        // (henüz bitmemiş meşru timeout) saatin belirlediği kazanan geçerli kalır.
        $decidedColor = $this->decidedWinnerColor($room);
        if ($decidedColor !== null) {
            $winnerSlot = $decidedColor === 'white' ? 'p1' : 'p2';
        }
        // BOT MAÇINDA TERK/ABANDON = KAYIP DEĞİL (C3X4Y/XKV9H + leave() beacon KÖK FIX): bot gerçek
        // rakip değil, bekleyen kimse yok -> insanın terki/kopması onu bota karşı HÜKMEN kaybettirmesin.
        // fc1292c0 yalnız tickClockCore'u (presence poll/reaper) korumuştu; leave() (sekme-kapama
        // sendBeacon -> winner=other(slot) ANINDA, ~45sn beklemeden) + legacy update + driveAuthoritative
        // yolları KORUNMUYORDU (ozkaraoglu588 L12'de dakikalar içinde defalarca sahte kayıp, değişken
        // süreli = leave imzası). PAYLAŞILAN finalize'da (tek guard, tüm çağrı yerleri) ABANDON'u
        // no-contest'e indir: winner=null -> puan/coin/rating/ForfeitLoss YOK, oda 'finished' + escrow
        // iade. decidedColor !== null (tahtada GERÇEK kazanıldı) ise GİRMEZ -> meşru bot galibiyeti kalır.
        // TIMEOUT/AFK (reason != ABANDON, insan tahtadayken) bu dala girmez.
        if ($room->bot && $reason === 'ABANDON' && $decidedColor === null) {
            $winnerSlot = null;
        }
        // GHOST-WIN KALKANI (turnuva "çekmedi/giremedi" + PR 0.00 KÖK FIX): forfeit (terk/timeout/AFK)
        // ile "kazanan" ilan edilen taraf maçta HİÇ gerçek aksiyon yapmadıysa (match_moves'ta o renge
        // ait hamle/küp satırı YOK) ama KAYBEDEN oynadıysa -> kazanan aslında tahtayı hiç
        // yükleyememiş/oynamamış demektir; rakibin kopması/terki onu haksız şampiyon yapmasın
        // (Caner ÇELİK 3-0, PR 0.00 vakası: Omer oynadı+terk etti, hiç yüklenmeyen Caner kazandı).
        // -> NO-CONTEST'e indir (puan/coin/rating YOK, ForfeitLoss YOK). decidedWinnerColor (gerçek
        // skor hedefte) varsa buraya GİRMEZ. SÖMÜRÜ YOK: hamleler sunucu-otoriter (match_moves),
        // rakibin 0-hamlesini zorlayamazsın; "1 hamle yap-kaç" da no-contest olur (kimse kazanmaz).
        if (! $force && $winnerSlot !== null && $decidedColor === null && MatchMove::existsForRoom($room->code)) {
            $wColor = $winnerSlot === 'p1' ? 'white' : 'black';
            $lColor = $winnerSlot === 'p1' ? 'black' : 'white';
            // "Oynadı" = hamle/küp aksiyonu VEYA bir oyun kazanmış olmak. Küp-drop/pes ile kazanılan
            // oyunda kazananın 'move' satırı yoktur ama 'end' galibiyeti gerçek katılım kanıtıdır
            // (R9QRA: black 0-3 öndeyken white terk etti -> kazanç haksız yere void ediliyordu).
            if (! MatchMove::colorPlayed($room->code, $wColor)
                && ! MatchMove::colorWonGame($room->code, $wColor)
                && MatchMove::colorPlayed($room->code, $lColor)) {
                $winnerSlot = null;
            }
        }
        // HOST TERK NO-CONTEST (58MJ7 runtime backstop): DAVET/arkadaş odasında forfeit ile "kazanan"
        // ilan edilen taraf oynamış olsa BİLE, KAYBEDEN (forfeit edilen host) maça HİÇ bağlanmadıysa
        // (clock _seen damgası YOK = tek poll bile atmadı) bu ADİL bir galibiyet DEĞİL -> no-contest
        // (rating/coin YOK). enter() host-canlılık gate'i TEK an'a bakar; host kabulden hemen önce
        // gidip hiç bağlanmazsa maç yine başlayabiliyor, p2 tek açılış hamlesiyle bedava rating
        // farm'ı yapıyordu (ghost-win shield yukarıda yalnız KAZANANIN oynamadığı durumu yakalar;
        // burada kazanan oynadı, KAYBEDEN hiç gelmedi). Yalnız DAVET odaları (game_invites satırı;
        // forfeit ~2-3dk'da olur, hygiene-sil 10dk -> satır settlement anında VAR); MATCHMAKING
        // no-show forfeit kuralı (QT5XF) DOKUNULMAZ (havuzda bekleyen rakip hak eder). _seen ileri-only
        // + her poll'da yazılır -> gerçekten bağlanmış kaybeden ETKİLENMEZ (yalnız hiç-bağlanmayan
        // no-contest'e döner). Bot/decided/force yukarıda zaten ayrışır.
        if (! $force && $winnerSlot !== null && $decidedColor === null && $reason === 'ABANDON') {
            $loserSlot = $winnerSlot === 'p1' ? 'p2' : 'p1';
            $loserNeverSeen = ($clock[$loserSlot.'_seen'] ?? null) === null;
            if ($loserNeverSeen
                && Schema::hasTable('game_invites')
                && DB::table('game_invites')->where('room_code', $room->code)->exists()) {
                $winnerSlot = null;
            }
        }
        // GHOST-SEEKER / NO-SHOW KALKANI (matchmaking QT5XF boşluğu KÖK FIX — oda 880250/Gezgin):
        // AUTORİTER odada (shouldAuthoritative=true -> üretimdeki TÜM gerçek maçlar) forfeit-ABANDON
        // ile "kaybeden" ilan edilen taraf maçta HİÇ hamle/oyun yapmadıysa (match_moves'ta o renk
        // YOK) gerçek bir maç olmamıştır: arayan eşleşme ile oyun-başlangıcı arasında kaybolan
        // hayalet seeker. Rakibin tek açılış hamlesi onu haksız ranked+coin galibi YAPMASIN ->
        // no-contest (puan/coin/rating YOK, escrow iade). TURNUVA HARİÇ (no-show meşru walkover;
        // Cache roomTargetKey). Davet odaları/bot/decided/force yukarıda ayrıştı. match_moves
        // sunucu-otoriter -> segment-reset/started_at kırılganlığına girmez; SÖMÜRÜ YOK (rakibin
        // 0-hamlesini zorlayamazsın; gerçekten oynayıp terk eden colorPlayed ile korunur).
        if (! $force && $winnerSlot !== null && $decidedColor === null && $reason === 'ABANDON'
            && $room->authoritative && ! $room->bot
            && ! Cache::has(TournamentController::roomTargetKey($room->code))) {
            $loserColor = $winnerSlot === 'p1' ? 'black' : 'white';
            if (! MatchMove::colorPlayed($room->code, $loserColor)
                && ! MatchMove::colorWonGame($room->code, $loserColor)) {
                $winnerSlot = null;
            }
        }
        // NO-CONTEST: iki taraf da terk etmis + sonuc BELLI DEGIL (winner=null) -> kimse
        // kazanmaz/kaybetmez (puan/coin YOK, ForfeitLoss YOK). Yalnizca odayi 'finished'
        // isaretle ki hayalet "Devam Eden Maç" + izleyici donmasi bitsin. version'i ARTIR ki
        // izleyicinin surum-kapili poll'u 'finished'i yakalasin.
        if ($winnerSlot === null) {
            // ESCROW: sonuç yok (kimse kazanmadı) -> rezerve edilen stake'i İKİ oyuncuya da geri
            // bırak. settle() yalnız KAZANANLI maçta rezervi bırakıyordu; no-contest'te coins_reserved
            // sonsuza kilitli kalıp kullanılabilir bakiyeyi düşürüyordu. Idempotent + yalnız escrowed'da.
            $this->releaseEscrow($room);
            $room->status = 'finished';
            if ($room->end_reason === null) {
                $room->end_reason = $reason ?? 'ABANDON';
            }
            $room->version = $room->version + 1;
            // STAKED no-contest -> ANINDA VOID. Kazanan KESİN yok (bu otoriter finalize anı; decidedColor
            // null olduğundan settleRoom::resolveWinnerSlot de null döner -> meşru settle engellenmez).
            // settled=0 bırakmak katılımcıları C1 guard'ıyla (userInUnsettledStakedMatch) 15dk
            // "sonuçlanmamış bahisli maçın var" ile bloklar; settleRoom'un void'i VOID_GRACE_MIN
            // (normal 60dk / düello 15dk) bekler. Burada transfer YOK (kazanan yok), yalnız kilidi aç:
            // settled=1 + koltuk/claim bırak -> blok ~0'a iner, backstop bir daha dokunmaz.
            // status zaten 'finished' (terminal) + settled=1 tek save'de yazılır -> CHECK constraint OK.
            if (((int) $room->stake > 0 || (int) $room->bet_pct > 0) && ! $room->settled) {
                $room->settled = true;
                if (Schema::hasTable('active_money_match_claims')) {
                    Room::releaseActiveMoneyClaims((int) $room->id);
                }
                Room::releaseMatchSeats((int) $room->id);
            }

            return;
        }
        $winnerColor = $winnerSlot === 'p1' ? 'white' : 'black';

        // AUTHORITATIVE (Faz 2): timeout/AFK forfeit'i server_match'e YANSIT (RoomResult/settle
        // authoritative iken burayı okur). Kazanan hedefe ulaşır -> maç biter. Küp değeriyle.
        if ($room->authoritative) {
            $sm = is_array($room->server_match) ? $room->server_match : $this->initServerMatch($room);
            if (empty($sm['done'])) {
                // ZAR ATILDI AMA OYNANMADAN TIMEOUT/TERK: kaybeden (sıra sahibi) zarını atıp hamle
                // yapmadan süresi bitti/terk etti -> atılan zarı .mat'e yaz (pes ile aynı gerekçe;
                // done set edilmeden ÖNCE, bu blok yalnız ilk-karar poll'unda çalışır -> idempotent).
                $this->recordPendingRoll($room, $winnerColor === 'white' ? 'black' : 'white');
                $target = (int) ($sm['target'] ?? $room->target ?? 1);
                $cubeVal = (int) ($sm['cube']['value'] ?? 1);
                // A-12: terk/timeout/AFK = pes ile AYNI değer (SAF KONUM 1/2/3 × küp). Eskiden yalnız
                // küp değeri yazılıyordu -> para maçında (stake × skor) gammon/backgammon'da olan
                // oyuncu masayı terk ederek kaybını 1×'e indirebiliyordu.
                $gp = is_array($room->server_state) ? Backgammon::resignationValue($room->server_state, $winnerColor, (bool) $room->classic) : 1;
                $gamePts = max(1, $cubeVal) * $gp;
                // .mat SONUÇ SATIRI (terk/timeout/AFK): bu yolda applyGameResult ÇAĞRILMADIĞINDAN
                // match_moves'a 'end' satırı HİÇ yazılmıyordu -> buildMat son oyunun outcome'ını null
                // bırakıp .mat'i SONUÇ SATIRSIZ (yarım oyun) üretiyordu; XG böyle dosyayı "hata"/yanlış
                // sonuç gösterir (resign butonu applyGameResult'tan geçtiği için SORUNSUZDU — açık olan
                // yalnız terk/timeout). gnubg native .mat pes'i de düz "Wins N point" ile yazar (ayrı
                // "Resigns" anahtarı YOKTUR) -> aynı 'end' satırını yazıp oyunu sonuçlandırırız. Per-OYUN
                // puanı (cube×konum-değeri) yazılır; maç-skoru hedefe sıçratma (max target) aşağıda kalır.
                $this->recordAction($room, [
                    'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => 9,
                    'player' => $winnerColor, 'kind' => 'end', 'winner' => $winnerColor,
                    'points' => $gamePts, 'cube_value' => max(1, $cubeVal), 'mctx' => $this->moveMctx($room),
                ]);
                $sm['score'][$winnerColor] = max($target, (int) ($sm['score'][$winnerColor] ?? 0) + $gamePts);
                $sm['done'] = true;
                $sm['winner'] = $winnerColor;
                $sm['cube']['pending'] = null;
                $room->server_match = $sm;
                $room->server_winner = $winnerColor;
                $room->server_version = (int) $room->server_version + 1;
            }
        }

        $state = is_array($room->state) ? $room->state : [];
        if (empty($state['gameEnd'])) {
            $match = is_array($state['match'] ?? null) ? $state['match'] : [];
            $target = (int) ($room->target ?? ($match['target'] ?? 1));
            $score = is_array($match['score'] ?? null) ? $match['score'] : ['white' => 0, 'black' => 0];
            $cubeVal = (int) ($match['cube']['value'] ?? 1);
            // Forfeit: kazanan hedefe ulassin (mac-basi kayip; mevcut lokal timeout ile ayni mantik).
            $score[$winnerColor] = max($target, (int) ($score[$winnerColor] ?? 0) + max(1, $cubeVal));
            if (! empty($match)) {
                $match['score'] = $score;
                $state['match'] = $match;
            }
            $state['gameEnd'] = [
                'winner' => $winnerColor,
                'points' => $cubeVal,
                'mult' => 1,
                'dropped' => false,
                'timeout' => true,
            ];
            $room->state = $state;
            $room->version = $room->version + 1;
        }
        if ($room->p1_result === null) {
            $room->p1_result = $winnerSlot === 'p1' ? 'won' : 'lost';
        }
        if ($room->p2_result === null) {
            $room->p2_result = $winnerSlot === 'p2' ? 'won' : 'lost';
        }
        $room->status = 'finished';
        if ($room->end_reason === null) {
            $room->end_reason = $reason;
        }

        // TERK EDEN KAYBEDER (sunucu-otoriter kayit): kaybedenin match_results satirini SUNUCUDA
        // yaz -> istemci raporlamasa (sekme kapali) bile sicile yansisin. Yalniz bot (PvB) maci
        // haric -> insan sekmeyi kapatinca HAKSIZ rating kaybi olmaz. PUANLI: eslesme + turnuva.
        // CASUAL (arkadas daveti/kilic, mode='friendly'): satir yazilir ama rating/istatistik
        // DEGISMEZ (puan kaybi yok) -> $ranked=false. Idempotent.
        if (! $room->bot) {
            $loserSlot = $winnerSlot === 'p1' ? 'p2' : 'p1';
            $loserId = (int) ($loserSlot === 'p1' ? $room->p1_user_id : $room->p2_user_id);
            $winnerId = (int) ($winnerSlot === 'p1' ? $room->p1_user_id : $room->p2_user_id);
            $oppRating = (int) ($winnerSlot === 'p1' ? $room->p1_rating : $room->p2_rating);
            $winnerName = $winnerSlot === 'p1' ? $room->p1_name : $room->p2_name;
            $matchType = ((int) $room->stake > 0 || (int) $room->bet_pct > 0) ? 'coin' : 'match';
            // PUANLI mı: TEK kaynak RatingPolicy (friendly artık puanlı; aynı-rakiple 24h limiti kaybeden için de).
            $ranked = RatingPolicy::isRanked($room, $loserId, $winnerId);
            ForfeitLoss::record(
                $room->code, $loserId, $oppRating, (int) $room->target, $matchType, $winnerName,
                $ranked, $winnerId,
            );
        }
    }

    // YÖNETİCİ: izlenen CANLI maçta bir oyuncuyu HÜKMEN attırır -> atılan kaybeder (puan kaybı),
    // rakip normal forfeit gibi KAZANIR. 'admin' middleware (EnsureAdmin) girişte is_admin doğrular;
    // burada ayrıca maç/oyuncu geçerliliği + yarış (zaten bitmiş) kontrol edilir. applyClockEnd tek
    // nokta: server_match forfeit + kaybedenin match_results satırı (rating/coin settle) + oda finished.
    public function adminForfeit(Request $request, string $code): JsonResponse
    {
        $data = $request->validate([
            'loser_user_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $room = Room::where('code', $code)->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        if ($room->bot) {
            return $this->fail('Bot maçında bu işlem yapılamaz.', 422);
        }
        if ($room->status === 'finished') {
            return $this->fail('Maç zaten bitmiş.', 409);
        }
        $loserId = (int) $data['loser_user_id'];
        $p1 = (int) $room->p1_user_id;
        $p2 = (int) $room->p2_user_id;
        if ($p1 <= 0 || $p2 <= 0) {
            return $this->fail('Maçta iki insan oyuncu yok.', 422);
        }
        if ($loserId !== $p1 && $loserId !== $p2) {
            return $this->fail('Bu oyuncu bu maçta değil.', 422);
        }
        $loserSlot = $loserId === $p1 ? 'p1' : 'p2';
        $winnerSlot = MatchClock::other($loserSlot);

        // Clock'u yükle (yoksa kur) ve otoriter bitişi işaretle. force=true -> adil-oyun kalkanları
        // atlanır (atılan kesin kaybeder). applyClockEnd tüm sonucu uygular.
        $clock = is_array($room->clock) ? $room->clock : [];
        if (empty($clock)) {
            $clock = MatchClock::init(
                $room->time_control, max(1, (int) $room->target), microtime(true),
                $room->clock_bank ? (int) $room->clock_bank : null,
            );
        }
        if (empty($clock['end'])) {
            $clock['end'] = ['reason' => 'ADMIN_KICK', 'winner' => $winnerSlot, 'force' => true];
        }
        $this->applyClockEnd($room, $clock);
        $room->clock = $clock;
        $room->save();

        // Atılan oyuncuya bildirim (+ push). İsteğe bağlı sebep metni.
        $reason = trim((string) ($data['reason'] ?? ''));
        $body = $reason !== ''
            ? 'Bir yönetici tarafından maçtan çıkarıldınız ve maçı kaybettiniz. Sebep: '.$reason
            : 'Bir yönetici tarafından maçtan çıkarıldınız ve maçı kaybettiniz.';
        Notification::notify($loserId, 'Maçtan çıkarıldınız', $body, 'alert');

        return $this->ok([
            'winner' => $winnerSlot === 'p1' ? 'white' : 'black',
            'loser_user_id' => $loserId,
        ]);
    }

    // Normal galibiyet/terk icin end_reason etiketle (yalnizca mac gercekten bittiyse).
    private function tagNormalEnd(Room $room, array $state): void
    {
        if ($room->end_reason !== null) {
            return;
        }
        $ge = $state['gameEnd'] ?? null;
        if (! is_array($ge)) {
            return;
        }
        $target = (int) ($room->target ?? ($state['match']['target'] ?? 0));
        $score = $state['match']['score'] ?? null;
        $decided = $target > 0 && is_array($score)
            && max((int) ($score['white'] ?? 0), (int) ($score['black'] ?? 0)) >= $target;
        if (! $decided) {
            return; // tek oyun bitti ama mac suruyor
        }
        if (! empty($ge['resigned'])) {
            $room->end_reason = 'RESIGN';
        } elseif (! empty($ge['timeout'])) {
            $room->end_reason = 'TIMEOUT';
        } else {
            $room->end_reason = 'NORMAL_WIN';
        }
    }

    // Sohbet mesaji gonder (odadaki oyuncular). Son 50 mesaj tutulur.
    public function chat(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'text' => ['required', 'string', 'max:280'],
        ]);

        // MİSAFİR SOHBET EDEMEZ: yalnızca giriş yapmış kullanıcı mesaj gönderebilir.
        if (! $request->user('sanctum')) {
            return $this->fail('Sohbet için giriş yapmalısın.', 401);
        }

        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        $user = $request->user('sanctum');
        $slot = $this->slotOf($room, $data['token'], $request);
        // SADECE YÖNETİCİ/DESTEK: izlediği maça (oyuncu değilken) yazabilir. Diğer izleyiciler YAZAMAZ.
        $isAdminSender = false;
        if ($slot === null) {
            if ($user->is_admin || $user->is_support) {
                $isAdminSender = true;
            } else {
                return $this->fail('Bu odada değilsin.', 403);
            }
        }

        // SOHBET KAPALI: oyunculardan biri kapattiysa iki taraf da yazamaz (yalniz yonetici/destek
        // izlerken yazabilir). Kapatan slot chat_off_by'da; istemci de kutuyu gizler, bu sunucu kalkani.
        if ($slot !== null && $room->chat_off_by !== null) {
            return response()->json(['error' => 'chat_off', 'chat_off_by' => $room->chat_off_by], 403);
        }

        $messages = $room->messages ?? [];
        $warning = null;
        if ($isAdminSender) {
            // Yönetici/destek mesajı: küfür süzgeci/yasağına TABİ DEĞİL. İsim ÖNÜNDE rol kalkanı için
            // uid + role taşınır (istemci RoleBadge çizer). Oyunculara + izleyicilere görünür.
            $messages[] = [
                'slot' => 'admin',
                'name' => $user->nickname,
                'text' => trim($data['text']),
                'id' => (string) round(microtime(true) * 1000).'-admin',
                'uid' => (int) $user->id,
                'role' => $user->is_admin ? 'admin' : 'support',
            ];
        } else {
            // KÜFÜR YAPTIRIMI (yalnız oyuncu): yasak aktifse engelle; değilse süz + artan yasak uygula.
            if (($left = ChatModeration::mutedSeconds($user)) !== null) {
                return response()->json(['error' => 'muted', 'muted_seconds' => $left, 'level' => (int) $user->chat_offenses], 403);
            }
            [$text, $hit, $word] = ChatModeration::filter(trim($data['text']), $user);
            $warning = $hit ? ChatModeration::penalize($user, $word) : null;

            $name = $slot === 'p1' ? $room->p1_name : $room->p2_name;
            $messages[] = [
                'slot' => $slot,
                'name' => $name,
                'text' => $text,
                'id' => (string) round(microtime(true) * 1000).'-'.$slot,
            ];
            // Küfür yakalandıysa SOHBETE sistem mesajı düş (rakip + izleyiciler adaleti görür).
            if ($warning) {
                $labelTr = ['24h' => '24 saat', '1w' => '1 hafta', '1mo' => '1 ay', '1y' => '1 yıl'][$warning['label']] ?? null;
                $sysText = ($warning['warning_only'] || ! $labelTr)
                    ? "⚠️ {$name} uygunsuz dil kullandı ve uyarıldı."
                    : "⚠️ {$name} uygunsuz dil kullandığı için {$labelTr} konuşma yasağı aldı.";
                $messages[] = [
                    'slot' => 'sys',
                    'name' => 'TavlaTV',
                    'text' => $sysText,
                    'id' => (string) round(microtime(true) * 1000).'-sys',
                ];
            }
        }
        // Son 50 mesaji tut
        if (count($messages) > 50) {
            $messages = array_slice($messages, -50);
        }
        $room->messages = $messages;
        $room->save();

        return response()->json(['messages' => $messages, 'warning' => $warning]);
    }

    // SOHBETI AC/KAPA (oyun menusu "Sohbeti Kapat"): bir oyuncu kapatinca iki taraf da yazamaz.
    // chat_off_by = kapatan slot. Geri acmayi YALNIZ kapatan slot yapabilir (digeri acamaz).
    public function chatToggle(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'off' => ['required', 'boolean'],
        ]);
        if (! $request->user('sanctum')) {
            return $this->fail('Giris yapmalisin.', 401);
        }
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadi.', 404);
        }
        $slot = $this->slotOf($room, $data['token'], $request);
        if ($slot === null) {
            return $this->fail('Bu odada degilsin.', 403);
        }
        if ($data['off']) {
            // Kapat: zaten kapaliysa (digeri kapattiysa) dokunma, degilse benim slot'uma yaz.
            if ($room->chat_off_by === null) {
                $room->chat_off_by = $slot;
                $room->save();
            }
        } else {
            // Ac: yalniz kapatan slot geri acabilir.
            if ($room->chat_off_by === $slot) {
                $room->chat_off_by = null;
                $room->save();
            }
        }

        return response()->json(['chat_off_by' => $room->chat_off_by]);
    }

    // KÜFÜR / SOHBET ŞİKAYETİ: oyuncu sohbetteki "Şikayet Et" butonuna basınca o anki SON 10 sohbet
    // satırını (tarafları belirterek) yönetime kaydeder. Metni İSTEMCİDEN ALMAZ -> odanın SUNUCUDAKİ
    // sohbet kaydından (room->messages) çeker (forge/çarpıtma yok). Spam kalkanı: aynı oyuncu aynı
    // odayı 2 dk içinde tekrar şikayet edemez. Panelde "Küfür Şikayetleri" sayfasında incelenir.
    public function reportChat(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
        ]);
        $user = $request->user('sanctum');
        if (! $user) {
            return $this->fail('Şikayet için giriş yapmalısın.', 401);
        }
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        $slot = $this->slotOf($room, $data['token'], $request);
        if ($slot === null) {
            return $this->fail('Bu odada değilsin.', 403);
        }
        if (! Schema::hasTable('chat_reports')) {
            return response()->json(['ok' => true]); // migration beklemede -> sessiz ok (istemci kırılmaz)
        }
        // Spam kalkanı: aynı kullanıcı + aynı oda 2 dk içinde tek şikayet.
        $recent = ChatReport::where('room_code', strtoupper($code))
            ->where('reporter_user_id', $user->id)
            ->where('created_at', '>', now()->subMinutes(2))
            ->exists();
        if ($recent) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }
        $messages = is_array($room->messages) ? $room->messages : [];
        // Son 10 satır (oyuncu + sistem), yalnız slot/name/text sadeleştirilir.
        $last10 = array_values(array_map(
            fn ($m) => [
                'slot' => (string) ($m['slot'] ?? ''),
                'name' => (string) ($m['name'] ?? ''),
                'text' => (string) ($m['text'] ?? ''),
            ],
            array_slice($messages, -10),
        ));
        ChatReport::create([
            'room_code' => strtoupper($code),
            'reporter_user_id' => $user->id,
            'reporter_name' => $slot === 'p1' ? $room->p1_name : $room->p2_name,
            'reporter_slot' => $slot,
            'reported_name' => $slot === 'p1' ? $room->p2_name : $room->p1_name,
            'p1_name' => $room->p1_name,
            'p2_name' => $room->p2_name,
            'messages' => $last10,
            'status' => 'new',
        ]);

        return response()->json(['ok' => true]);
    }

    // "Şikayetlerim": oyuncunun gönderdiği küfür/sohbet şikayetleri + yönetim sonucu. Profil sayfasında
    // listelenir -> oyuncu kendi şikayetini ve işleme alınıp alınmadığını (durum) görür. admin_note DAHİLİ
    // kalır (panele özel) -> burada DÖNMEZ. En yeni 50 kayıt.
    public function myChatReports(Request $request)
    {
        $user = $request->user();
        if (! Schema::hasTable('chat_reports')) {
            return response()->json(['reports' => []]);
        }
        $rows = ChatReport::where('reporter_user_id', $user->id)
            ->orderByDesc('created_at')->limit(50)->get();
        $reports = $rows->map(fn ($r) => [
            'id' => $r->id,
            'reported_name' => $r->reported_name,
            'room_code' => $r->room_code,
            'messages' => is_array($r->messages) ? $r->messages : [],
            'status' => $r->status,
            'created_at' => optional($r->created_at)->toIso8601String(),
        ]);

        return response()->json(['reports' => $reports]);
    }

    // Canlı maç İZLEME presence (spectator heartbeat). İzleyici her ~5sn'de bir çağırır; kayıt
    // upsert edilir, bayat (>15sn) izleyiciler temizlenir. OYUNCU (slot sahibi) izleyici SAYILMAZ.
    // Güncel izleyici listesi (isim + avatar/çerçeve) ve sayısını döner. Herkese açık.
    public function watch(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:60'],
            'leave' => ['nullable', 'boolean'],
        ]);
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return $this->fail('Oda bulunamadı.', 404);
        }
        // BOT hariç tüm maçlar izlenebilir (bot maçları izleyiciye kapalı).
        if ($room->bot && $this->slotOf($room, $data['token'], $request) === null) {
            return $this->fail('Bot maçları izlenemez.', 403);
        }
        // Migration henüz koşmadıysa (tablo yok) sessizce boş dön -> istemci kırılmaz.
        if (! Schema::hasTable('room_viewers')) {
            return response()->json(['viewers' => [], 'count' => 0]);
        }
        $codeU = strtoupper($code);
        $now = microtime(true);

        if (! empty($data['leave'])) {
            // Sekme kapanışı (best-effort): kaydı hemen sil.
            DB::table('room_viewers')->where('room_code', $codeU)->where('token', $data['token'])->delete();
        } elseif ($this->slotOf($room, $data['token'], $request) === null) {
            // Oyuncu değil -> izleyici olarak kaydet/tazele (upsert).
            $user = $request->user('sanctum');
            // HAYALET: yönetici hayalet modundaysa izleyici olarak KAYDEDİLMEZ -> izleyici
            // listesinde/sayısında HİÇ görünmez (görünmez izler). Maçı normal izlemeye devam eder.
            $ghost = $user && $user->is_admin && $user->presence_status === 'ghost';
            if (! $ghost) {
                $name = $user?->nickname ?: ($user?->first_name ?: (($data['name'] ?? '') ?: 'Misafir'));
                // ATOMİK upsert (INSERT ... ON DUPLICATE KEY UPDATE): updateOrInsert SELECT→INSERT
                // olduğundan atomik DEĞİL; aynı (room_code, token) iki eşzamanlı watch'ta (çift sekme
                // aynı token / 5sn heartbeat çakışması / retry) ikisi de INSERT edip room_code_token
                // unique'ine 1062 ile çarpıp 500 veriyordu (Y38VR/myyldzr). upsert tek atomik komut.
                DB::table('room_viewers')->upsert(
                    [['room_code' => $codeU, 'token' => $data['token'], 'user_id' => $user?->id,
                        'name' => mb_substr((string) $name, 0, 60), 'last_seen' => $now, 'updated_at' => now()]],
                    ['room_code', 'token'],
                    ['user_id', 'name', 'last_seen', 'updated_at'],
                );
            }
        }

        // Bayat izleyicileri (>15sn görünmeyen) temizle.
        DB::table('room_viewers')->where('room_code', $codeU)->where('last_seen', '<', $now - 15)->delete();

        $rows = DB::table('room_viewers')->where('room_code', $codeU)->orderByDesc('last_seen')->limit(100)->get();
        $uids = $rows->pluck('user_id')->filter()->unique()->values()->all();
        $users = $uids ? User::whereIn('id', $uids)->get(['id', 'avatar', 'avatar_frame'])->keyBy('id') : collect();
        $viewers = $rows->map(fn ($v) => [
            'name' => $v->name,
            'id' => $v->user_id, // isim yaninda rol kalkani (RoleBadge) icin; misafir=null
            'avatar' => ($v->user_id && isset($users[$v->user_id])) ? $users[$v->user_id]->avatar : null,
            'frame' => ($v->user_id && isset($users[$v->user_id])) ? $users[$v->user_id]->avatar_frame : null,
        ])->values();

        return response()->json(['viewers' => $viewers, 'count' => $viewers->count()]);
    }

    // ============ SUNUCU-OTORİTER ZAR + HAMLE (para maçı güvenliği Faz 2b) ============
    // p1 = white, p2 = black.
    private function slotColor(string $slot): string
    {
        return $slot === 'p1' ? 'white' : 'black';
    }

    // Oyun push'u: uzaktaki (last_seen eski/hic) kullaniciya gonder. $onlyIfAway=false -> her zaman.
    // FCM yapilandirilmamissa SendPushJob/PushSender SESSIZCE no-op -> oyun akisi ASLA etkilenmez.
    private function pushToUser(?int $userId, string $title, string $body, array $data, bool $onlyIfAway = true): void
    {
        if (! $userId) {
            return;
        }
        // TUM govde try/catch: away-check sorgusu da dahil hicbir hata cagirana (move/join/
        // matchmaking yanitina) sizmasin -> "push oyun akisini ASLA etkilemez" garantisi.
        try {
            if ($onlyIfAway) {
                // Aktif (son 60sn icinde ping'lemis) oyuncu ekranda zaten gorur -> push gereksiz.
                $active = User::where('id', $userId)
                    ->whereNotNull('last_seen')
                    ->where('last_seen', '>', now()->subSeconds(60))
                    ->exists();
                if ($active) {
                    return;
                }
            }
            SendPushJob::dispatch($userId, $title, $body, $data);
        } catch (\Throwable $e) {
            // push dagitimi oyunu bozmasin
        }
    }

    // Hamleden sonra sira KARSI tarafa gectiyse ve o oyuncu uzaktaysa "sira sende" push'u.
    // Sira devredilince onda KALIR (rakip oynayamaz) -> tur basina en fazla tek push, spam yok.
    // EKSTRA SORGU YOK (hot-path): kimlik move() oncesi yuklu $pre odasindan (user id/bot hamlede
    // degismez), yeni sira ise $resp (tx yaniti) 'state.turn'dan okunur -> buyuk server_state JSON'u
    // yeniden CEKILMEZ. TUM govde try/catch: bildirim yan-etkisi hamle yanitini ASLA bozmasin.
    private function maybePushYourTurn(?Room $room, ?string $moverSlot, ?array $resp): void
    {
        try {
            if (! $room || ! $resp || $moverSlot === null) {
                return;
            }
            // Bu hamle oyunu/maci bitirdi -> "sira sende" anlamsiz.
            if (! empty($resp['winner']) || ! empty($resp['match_done'])) {
                return;
            }
            if ($room->bot || ! $room->p1_user_id || ! $room->p2_user_id) {
                return; // iki kayitli kullanici sart (bot/misafire push yok)
            }
            $turn = is_array($resp['state'] ?? null) ? ($resp['state']['turn'] ?? null) : null;
            if (! $turn || $turn === $this->slotColor($moverSlot)) {
                return; // sira devretmedi (el suruyor) -> push yok
            }
            $targetUserId = $turn === 'white' ? (int) $room->p1_user_id : (int) $room->p2_user_id;
            $this->pushToUser($targetUserId, 'Sıra sende', 'Rakibin hamlesini yaptı — sıra sende.', [
                'type' => 'your_turn', 'room' => $room->code,
            ]);
        } catch (\Throwable $e) {
            // bildirim yan-etkisi oyunu bozmasin
        }
    }

    /**
     * BAĞIMSIZ Faz 1 zarı: sunucu commit-reveal zarı verir; server_state TUTMAZ (hamle/tahta
     * legacy). Aynı anda TEK açık (tüketilmemiş) el -> idempotent + zar peek-ahead engeli.
     * Yeni el ancak önceki tüketilince (update()'te tur rengi değişince consumed++) verilir.
     */
    private function rollStandalone(Room $room, string $slot, array $data, FairDiceService $dice)
    {
        // Lazy init: gizli tohum + taahhüt (ilk roll). dice_roll_index=VERİLEN, dice_consumed=TÜKETİLEN.
        if (empty($room->dice_seed)) {
            $room->dice_seed = $dice->newSeed();
            $room->dice_commit = $dice->commit($room->dice_seed);
            $room->dice_client_seed = substr((string) ($data['client_seed'] ?? ''), 0, 40);
            $room->dice_roll_index = 0;
            $room->dice_consumed = 0;
            $room->dice_rolls = [];
        }

        $issued = (int) $room->dice_roll_index;
        $consumed = (int) $room->dice_consumed;
        $rolls = is_array($room->dice_rolls) ? $room->dice_rolls : [];

        // Açık el varsa AYNISINI döndür (idempotent): tekrar zar isteyip "daha iyi" değer
        // seçilemez; ileri el peek EDİLEMEZ (sıradaki el ancak tüketimden sonra üretilir).
        if ($issued > $consumed && ! empty($rolls)) {
            $last = $rolls[count($rolls) - 1];

            return response()->json([
                'index' => (int) ($last['index'] ?? $consumed),
                'dice' => $last['dice'],
                'commit' => $room->dice_commit,
                'version' => (int) $room->version,
                'reused' => true,
            ]);
        }

        // Yeni el üret (deterministik, sunucu-otoriter). Çift ise 4 hane (istemci beklentisi).
        $index = $consumed;
        [$d1, $d2] = $dice->roll($room->dice_seed, (string) $room->dice_client_seed, $index);
        $out = $d1 === $d2 ? [$d1, $d1, $d1, $d1] : [$d1, $d2];

        $rolls[] = ['index' => $index, 'slot' => $slot, 'dice' => $out];
        $room->dice_rolls = $rolls;
        $room->dice_roll_index = $index + 1;
        $room->save();

        return response()->json([
            'index' => $index,
            'dice' => $out,
            'commit' => $room->dice_commit,
            'version' => (int) $room->version,
            'reused' => false,
        ]);
    }

    /**
     * Zar dizisini karşılaştırılabilir "temel çift" anahtarına indirger:
     * çift (4 hane [d,d,d,d]) -> "d-d"; normal (2 hane) -> küçük-büyük "a-b".
     * Boş/geçersiz -> null (oynanan el yok). Tur içi tekrar PUT'larda kararlı (turnStart.dice sabit).
     */
    private function diceBaseKey($dice): ?string
    {
        if (! is_array($dice) || count($dice) === 0) {
            return null;
        }
        $vals = array_values(array_map('intval', $dice));
        // Hepsi eşit (çift): 4 hane [d,d,d,d] veya beklenmedik biçim -> d-d.
        if (count(array_unique($vals)) === 1) {
            return $vals[0].'-'.$vals[0];
        }
        sort($vals);

        return $vals[0].'-'.$vals[count($vals) - 1];
    }

    // Sunucu-otoriter maç durumunu (skor 0-0) kur. target: odanın maç uzunluğu (yoksa 1).
    // SIRA-DEĞİL zar isteği: 409 yerine GÜNCEL otoriter durumu 200 ile dön. Tur-geçişi anında
    // (istemcinin yerel turu bir an bayatken) auto-roll yarışı KONSOLDA "POST /roll 409 (Conflict)"
    // spam üretiyordu; oyun sessizce resync ile toparlasa da kullanıcı hata sanıyordu. Bu yanıt zar
    // VERMEZ (güvenlik aynı: sıra sahibi değilsen el alamazsın), yalnız mevcut server_state/match'i
    // yansıtır -> istemci (doRollAuthoritative not_turn dalı) sessizce uygular, 409 kalmaz.
    private function notTurnSync(Room $room): JsonResponse
    {
        return response()->json([
            'not_turn' => true,
            'state' => $room->server_state,
            'match' => $room->server_match,
            'version' => (int) $room->server_version,
        ]);
    }

    private function initServerMatch(Room $room): array
    {
        $match = [
            'target' => (int) ($room->target ?? 1),
            'score' => ['white' => 0, 'black' => 0],
            'gameNo' => 1,
            'done' => false,
            'winner' => null,
            // Faz 2 KÜP: value=küp değeri, owner=küpü elinde tutan (null=ortada), pending=teklif
            // eden renk (yanıt bekleniyor) veya null. Her yeni oyunda ortaya döner.
            'cube' => ['value' => 1, 'owner' => null, 'pending' => null],
            // CRAWFORD: crawford=bu oyun Crawford oyunu (çift YASAK); crawfordDone=Crawford oyunu
            // oynandı (sonrası çift serbest). Bir oyuncu ilk kez (target-1)'e ulaşınca SONRAKİ oyun.
            'crawford' => false,
            'crawfordDone' => false,
            // opened=bu oyunun AÇILIŞ eli atıldı mı (başlayan belirlendi). Yeni oyunda false.
            'opened' => false,
            // turns=bu OYUNDA tamamlanan tur sayısı. KÜP HAKKI buna bağlı: açılış eli
            // oynanmadan (turns=0) küp teklif edilemez. İstemci turnsPlayed'i BURADAN alır
            // (otoriter modda yerel sayaç artmaz). Her yeni oyunda 0'a döner.
            'turns' => 0,
        ];
        // Matchmaking stores the percentage stake snapshot before the first action.
        // Preserve it when the authoritative game state is initialized.
        if (is_array($room->server_match) && isset($room->server_match['pct_stake_snapshot'])) {
            $match['pct_stake_snapshot'] = $room->server_match['pct_stake_snapshot'];
        }

        return $match;
    }

    /**
     * SUNUCU-OTORİTER HAMLE KAYDI (match_moves): her doğrulanan hamle/küp/oyun-sonu append edilir.
     * .mat/luck/PR bu TEK GERÇEK kaynaktan kurulur (istemci logu YOK -> reload/disconnect'te veri
     * kaybı = "olmayan hamle"/yarım oyun/sonuçsuz maç KÖKTEN biter). Çağıran zaman-hassas alanları
     * (game_no/seq/pos/mctx) DOĞRU ANDA yakalayıp geçirir. Best-effort: kayıt patlarsa oyun akışı
     * BOZULMAZ (log'la geç; otorite server_state'te, .mat türetilebilir kalır).
     */
    private function recordAction(Room $room, array $fields): void
    {
        if (! Schema::hasTable('match_moves')) {
            return;
        }
        try {
            MatchMove::create(array_merge([
                'room_id' => $room->id,
                'room_code' => $room->code,
                'ord' => 0,
                'cube_value' => 1,
                'created_at' => now(),
            ], $fields));
        } catch (\Throwable $e) {
            Log::warning('match_moves kayıt hatası', [
                'room' => $room->code, 'kind' => $fields['kind'] ?? '?', 'err' => $e->getMessage(),
            ]);
        }

        // #4 "düdükte hazır": gerçek bir hamle kaydedildiyse, o ana kadarki kararları ARKA PLANDA
        // gnubg önbelleğine ısıt ('warm' şeridi — DEDİKE worker, backfill starve ETMEZ). Maç bitince PR
        // job aynı pozisyonları ister -> cache hit -> PR ~anında. Yalnız PR otoriterken (prod); best-effort
        // (dispatch patlarsa oyun akışı bozulmaz). WithoutOverlapping hamle-başına yığılmayı önler.
        // ÖNEMLİ: 'bulk' DEĞİL 'warm' -> backfill worker'ları --queue=reviews-bulk,bulk ile warm'i KATI
        // ÖNCELİKLE arkaya atıyordu (backfill açıkken warm kuyrukta beklerdi). Dedike tavla-warm-queue@
        // worker'ı yalnız 'warm' işler -> canlı ısıtma backfill'den bağımsız. (gnubg havuzu da ayrı: A fix.)
        // THROTTLE (oda başına ~12sn'de 1 dispatch): warm artık reviewMatch ısıtıyor (soğuk ilk geçiş
        // ~14sn, ağır havuz). HER hamlede dispatch edilirse çok-maçta 6 warm worker'ı aşıp 'warm' kuyruğu
        // ŞİŞER (released WithoutOverlapping retry churn'ü + cold-herd). Cache::add atomik kapısı: oda için
        // 12sn'de yalnız 1 kez geçer -> kuyruk sabit kalır, ağır havuz yükü düşer. Maç-sonu review'in soğuk
        // kalan "tail"i yalnız son ~12sn'lik hamleler (birkaç pozisyon = ucuz); cache ısınması korunur.
        // ponytail: 12sn global lock-benzeri throttle; match-end tail büyürse süreyi kısalt.
        if (($fields['kind'] ?? null) === 'move'
            && (string) config('gnubg.pr_mode', 'off') === 'authoritative'
            && (bool) config('gnubg.analysis_cache', true)
            && Cache::add('warm:gate:'.$room->code, 1, 12)) {
            try {
                WarmMatchAnalysisJob::dispatch($room->code)->onConnection(config('queue.analysis_connection'))->onQueue('warm');
            } catch (\Throwable $e) {
                Log::debug('warm dispatch hata (bastırıldı)', ['room' => $room->code, 'err' => $e->getMessage()]);
            }
        }
    }

    /**
     * ZAR ATILDI AMA OYNANMADAN oyun bitişi (pes / timeout / terk): sıra sahibi zarını atıp (ör.
     * 6-2) HAMLE YAPMADAN oyunu kapatırsa, atılan zar match_moves'a HİÇ yazılmıyordu (yalnız
     * server_state'te). Sonuç: .mat/gnubg/XG kaybı zar-ÖNCESİ "Roll or Double" kararında sanar ->
     * hâlâ kazanma şansı olan konumu bıraktın diye AĞIR ceza. Zarı boş-notasyonlu 'move' satırı
     * olarak yaz ("62:") -> analiz kaybı zar-SONRASI (gerçek/umutsuz) konumda değerlendirir.
     * Yalnız $ownerColor sıra sahibiyken + atılmış zar varken kaydeder; aksi halde no-op.
     */
    private function recordPendingRoll(Room $room, string $ownerColor): void
    {
        $st = is_array($room->server_state) ? $room->server_state : [];
        if (($st['turn'] ?? null) !== $ownerColor || empty($st['dice'])) {
            return;
        }
        $sm = is_array($room->server_match) ? $room->server_match : [];
        $this->recordAction($room, [
            'game_no' => (int) ($sm['gameNo'] ?? 1),
            'seq' => (int) ($sm['turns'] ?? 0),
            'ord' => 0, 'player' => $ownerColor, 'kind' => 'move',
            'dice' => array_values($st['dice']),
            'steps' => [], 'notation' => '',
            'pos' => $st, 'mctx' => $this->moveMctx($room),
            'cube_value' => (int) $this->cubeOf($room)['value'],
        ]);
    }

    /** Eylem anındaki maç bağlamı (PR match-aware eval için): skor/küp/crawford/matchLen. */
    private function moveMctx(Room $room): array
    {
        $sm = is_array($room->server_match) ? $room->server_match : [];
        $cube = $this->cubeOf($room);

        return [
            'score' => $sm['score'] ?? ['white' => 0, 'black' => 0],
            'cube' => (int) $cube['value'],
            'cubeOwner' => $cube['owner'] ?? null,
            'crawford' => (bool) ($sm['crawford'] ?? false),
            'matchLen' => (int) ($sm['target'] ?? $room->target ?? 1),
        ];
    }

    /** server_match.cube (yoksa varsayılan: 1/ortada). */
    private function cubeOf(Room $room): array
    {
        $c = (is_array($room->server_match) ? $room->server_match : [])['cube'] ?? [];

        return [
            'value' => (int) ($c['value'] ?? 1),
            'owner' => $c['owner'] ?? null,
            'pending' => $c['pending'] ?? null,
        ];
    }

    /**
     * MERKEZİ KÜP KURAL KONTROLÜ (sunucu-otoriter): $color oyuncusu ŞU AN küpü teklif
     * edebilir mi? Sonuç ['allowed'=>bool, 'reason'=>?string]. Frontend engine/match.ts
     * `cubeAvailability` ile AYNI kural kümesi; buton ile enforce tek kaynaktan.
     *
     * reason kodları (net neden):
     *  INVALID_MATCH_STATE   - oda/durum/maç yok ya da otoriter değil
     *  GAME_FINISHED         - maç bitti
     *  CRAWFORD_GAME         - Crawford oyunu (çift yasak)
     *  ONE_POINT_MATCH       - 1 puanlık maç: kup hiç kullanılmaz
     *  NOT_PLAYERS_TURN      - sıra sende değil
     *  DICE_ALREADY_ROLLED   - zar atıldı (küp yalnız zar atmadan önce)
     *  OPENING_NOT_PLAYED    - açılış eli oynanmadı (turns=0)
     *  DOUBLE_ALREADY_PENDING- bekleyen bir küp teklifi var
     *  CUBE_AT_MAX           - küp 64 tavanda (daha fazla katlanamaz)
     *  NOT_CUBE_OWNER        - küp rakibin elinde
     *  DEAD_CUBE             - ölü küp: katlamak teklif edene puan kazandırmaz
     */
    private function cubeAvailability(Room $room, string $color): array
    {
        $deny = fn (string $reason) => ['allowed' => false, 'reason' => $reason];

        if (! $room->authoritative) {
            return $deny('INVALID_MATCH_STATE');
        }
        $state = is_array($room->server_state) ? $room->server_state : null;
        $sm = is_array($room->server_match) ? $room->server_match : null;
        if (! $state || ! $sm) {
            return $deny('INVALID_MATCH_STATE');
        }
        if (! empty($sm['done'])) {
            return $deny('GAME_FINISHED');
        }
        // KLASIK TAVLA: bu modda küp HİÇ yok -> her zaman reddet (frontend cubeAvailability ile birebir).
        if ((bool) $room->classic) {
            return $deny('CLASSIC_NO_CUBE');
        }
        if (! empty($sm['crawford'])) {
            return $deny('CRAWFORD_GAME');
        }
        // SAVUNMA: server_match['target'] eksik/bozuksa oda uzunluğuna düş (asla 1'e sabitleme ->
        // aksi halde çok-puanlı maç yanlışlıkla "tek puanlık" sayılıp küp reddedilirdi).
        $target = (int) ($sm['target'] ?? $room->target ?? 1);
        // PARA OYUNU (Tek Oyun: sabit bahis + target 1): küp CANLI (coin stake×küp×gammon ile ölçeklenir).
        // 1-puanlık maç kuralı (küp ölü) yalnız BAHİSSİZ/puan maçları içindir; para oyununda atlanır.
        $isMoney = (int) $room->stake > 0 && (int) $room->bet_pct === 0 && $target <= 1;
        if ($target <= 1 && ! $isMoney) {
            // 1 puanlık (bahissiz) maç: tek oyun maçı bitirir -> küp anlamsız (gerçek tavla kuralı).
            return $deny('ONE_POINT_MATCH');
        }
        if (($state['turn'] ?? 'white') !== $color) {
            return $deny('NOT_PLAYERS_TURN');
        }
        if (! empty($state['dice'])) {
            // Küp yalnızca sıra sahibinin zar ATMADAN önceki hakkıdır.
            return $deny('DICE_ALREADY_ROLLED');
        }
        if ((int) ($sm['turns'] ?? 0) < 1) {
            // Açılış eli oynanmadan küp teklif edilemez (turnsPlayed>0 şartı, frontend ile aynı).
            return $deny('OPENING_NOT_PLAYED');
        }
        $cube = $this->cubeOf($room);
        if ($cube['pending'] !== null) {
            return $deny('DOUBLE_ALREADY_PENDING');
        }
        // Küp tavanı: para oyununda 16 (en kötü stake×48 rezervi bu tavana göre), diğerlerinde 64.
        $cubeMax = $isMoney ? self::MONEY_CUBE_MAX : 64;
        if ($cube['value'] >= $cubeMax) {
            return $deny('CUBE_AT_MAX');
        }
        if ($cube['owner'] !== null && $cube['owner'] !== $color) {
            return $deny('NOT_CUBE_OWNER');
        }
        // ÖLÜ KÜP (yalnız puan maçı): küpün değeri maçı bitirmeye yetiyorsa katlamak anlamsız.
        // Para oyununda hedef yok (tek oyun) -> ölü küp YOK, küp hep canlı.
        if (! $isMoney) {
            $need = $target - (int) ($sm['score'][$color] ?? 0);
            if ($cube['value'] >= $need) {
                return $deny('DEAD_CUBE');
            }
        }

        return ['allowed' => true, 'reason' => null];
    }

    /** cubeAvailability reason kodu -> kullanıcıya gösterilecek Türkçe mesaj. */
    private function cubeDenyMessage(?string $reason): string
    {
        return match ($reason) {
            'GAME_FINISHED' => 'Oyun aktif değil.',
            'CRAWFORD_GAME' => 'Crawford oyununda küp kullanılamaz.',
            'ONE_POINT_MATCH' => 'Tek puanlık maçta küp kullanılmaz.',
            'NOT_PLAYERS_TURN' => 'Sıra sende değil.',
            'DICE_ALREADY_ROLLED' => 'Zar atıldıktan sonra küp teklif edilemez.',
            'OPENING_NOT_PLAYED' => 'Açılış eli oynanmadan küp teklif edilemez.',
            'DOUBLE_ALREADY_PENDING' => 'Zaten bekleyen bir küp teklifi var.',
            'CUBE_AT_MAX' => 'Küp en yüksek değerde (64) — daha fazla katlanamaz.',
            'NOT_CUBE_OWNER' => 'Küp rakibin elinde — teklif edemezsin.',
            'DEAD_CUBE' => 'Bu skorda küpü yükseltmenin maça etkisi yok (ölü küp).',
            'CLASSIC_NO_CUBE' => 'Klasik Tavla modunda küp kullanılmaz.',
            default => 'Küp teklif edilemez.',
        };
    }

    /**
     * OYUN sonucunu maça yaz: kazananın skoruna $points ekle, gameNo++, küpü ortaya döndür,
     * maç bitti mi (target) belirle. Bitmediyse server_state'i YENİ oyuna sıfırla; bittiyse
     * dokunma (çağıran son tahtayı korur). matchDone döner. move()/drop/resign ORTAK kullanır.
     */
    private function applyGameResult(Room $room, string $winner, int $points): bool
    {
        $sm = is_array($room->server_match) ? $room->server_match : $this->initServerMatch($room);
        // SUNUCU-OTORİTER 'end' kaydı: her oyun bitişi (bear-off/drop/resign/timeout hepsi buradan
        // geçer) match_moves'a yazılır -> .mat/luck her oyunda sonuç bulur (yarım-oyun sınırı YOK).
        // MUTASYONDAN ÖNCE: game_no/turns/cube henüz sıfırlanmadan yakala.
        $this->recordAction($room, [
            'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => 9,
            'player' => $winner, 'kind' => 'end', 'winner' => $winner, 'points' => $points,
            'cube_value' => (int) ($sm['cube']['value'] ?? 1), 'mctx' => $this->moveMctx($room),
        ]);
        $wasCrawford = ! empty($sm['crawford']);
        $prevTurns = (int) ($sm['turns'] ?? 0); // done olursa opened/turns'ü geri yazmak için (aşağıda)
        $sm['score'][$winner] = (int) ($sm['score'][$winner] ?? 0) + $points;
        $sm['gameNo'] = (int) ($sm['gameNo'] ?? 1) + 1;
        $sm['cube'] = ['value' => 1, 'owner' => null, 'pending' => null]; // yeni oyun: küp ortada
        $sm['opened'] = false; // sonraki oyun yeni açılış eli ister
        $sm['turns'] = 0; // yeni oyun: tur sayacı sıfır -> açılış elinden önce küp yok
        $target = (int) ($sm['target'] ?? 1);
        $done = (int) $sm['score'][$winner] >= $target;
        if ($done) {
            $sm['done'] = true;
            $sm['winner'] = $winner;
            $room->server_winner = $winner;
            // server_state son tahtada kalır (çağıran ayarlar).
            // KÖK FIX (#PXFLJ kaybeden kilidi): maç BİTTİĞİNDE yukarıda "sonraki oyun" için
            // yazılan opened=false / turns=0'ı GERİ AL. done=true + opened=false ÇELİŞKİLİ bir
            // durumdur: kaybeden istemci bunu "yeni oyun açılışı" sanıp maç-sonunu göstermeyebilir
            // (openingStateFromMatch done'ı önce okur ama başka kod yolları opened=false'a takılır).
            // Biten oyun ZATEN açılmıştı -> opened=true kalmalı; turns son tur sayısında kalır.
            $sm['opened'] = true;
            $sm['turns'] = max(1, $prevTurns);
        } else {
            // CRAWFORD geçişi: Crawford oyunu YENİ bittiyse -> sonrası serbest (crawfordDone).
            // Değilse ve biri ilk kez (target-1)'e ulaştıysa -> SONRAKİ oyun Crawford (çift yasak).
            if (! empty($sm['crawfordDone'])) {
                $sm['crawford'] = false;
            } elseif ($wasCrawford) {
                $sm['crawford'] = false;
                $sm['crawfordDone'] = true;
            } elseif (max((int) $sm['score']['white'], (int) $sm['score']['black']) === $target - 1) {
                $sm['crawford'] = true;
            }
            $room->server_state = Backgammon::initialState(); // sonraki oyun temiz tahta
        }
        $room->server_match = $sm;

        return $done;
    }

    private function otherColor(string $color): string
    {
        return $color === 'white' ? 'black' : 'white';
    }

    /**
     * Faz 2 TAM otorite bu eşleşmede açılsın mı? İki karar yolu:
     *  - TEST allow-list: iki oyuncu da `game.authoritative_users` listesinde (staked olmasa bile)
     *    -> 2-hesapla güvenli staging (global kapalıyken yalnız bu çift etkilenir).
     *  - GLOBAL: `game.server_authoritative` açık -> TÜM maçlar (bahisli + ücretsiz/arkadaşlık).
     *    (Kullanıcı direktifi: herkes test etsin. Bahis koşulu kaldırıldı.)
     */
    private function shouldAuthoritative(?int $u1, ?int $u2, bool $staked): bool
    {
        // DİREKTİF (kullanıcı): TÜM MAÇLAR OTORİTER. Otoriter-olmayan maç YOK.
        // Env/config'e BAĞIMLI DEĞİL: canlı .env yanlışlıkla SERVER_AUTHORITATIVE=false olsa
        // bile burada koşulsuz true dönerek "limbo oda" (ne otoriter server_state ne legacy PUT
        // -> PUT 409, senkron imkânsız) sınıfını KÖKTEN kapatır. Bahisli/allow-list zaten true'ydu;
        // artık arkadaş/free maçlar da her zaman otoriter (server_state + serverRoll/serverMove).
        // ($u1/$u2/$staked parametreleri imza uyumu için korunur.)
        unset($u1, $u2, $staked);

        return true;
    }

    /**
     * Sunucu-otoriter ZAR: sıradaki oyuncu bir el zar ister. Zar SUNUCUDA (commit-reveal)
     * üretilir; istemci SEÇEMEZ. RE-ROLL ENGELİ: zar ancak server_state.dice BOŞKEN verilir;
     * bir kez verilince geçerli bir hamle tüketene kadar yeni zar VERİLMEZ (aynısı döner).
     */
    /**
     * ADİL ZAR v2: `slot` oyuncusunun tohumunu clientSeed'e ekler (satır KİLİTLİYKEN çağrılır).
     * Yalnız ilk zar atılmadan (dice_rolls boş) ve o slot henüz katkı vermemişse; aksi halde no-op.
     * Bot slotu (sunucu) katkı vermez — HTTP'den p2 zaten reddedilir.
     */
    private function contributeClientSeed(Room $room, string $slot, mixed $seed): bool
    {
        if (! empty($room->dice_rolls) || ($room->bot && $slot === 'p2')) {
            return false;
        }
        $next = FairDiceService::withPlayerSeed((string) $room->dice_client_seed, $slot, $seed);
        if ($next === null) {
            return false;
        }
        $room->dice_client_seed = $next;

        return true;
    }

    /**
     * ADİL ZAR v2: PvP'de maçın ilk açılışı rakibin tohumunu beklemeli mi? (satır KİLİTLİYKEN)
     * Yalnız: bot değil, tohum henüz donmamış (dice_rolls boş), v2, RAKİP slotun parçası boş ve
     * bu odada ilk açılış isteğinden beri game.fair_dice_seed_wait_ms dolmamış. Çağıranın kendi parçası boşsa
     * (tohum yollamadı) onu beklemek anlamsız -> yalnız rakibe bakılır.
     */
    private function awaitingOpponentSeed(Room $room, string $slot): bool
    {
        $cs = (string) $room->dice_client_seed;
        if ($room->bot || ! empty($room->dice_rolls) || FairDiceService::versionOf($cs) !== 2) {
            return false;
        }
        [$p1, $p2] = explode('.', $cs, 2);
        $waitMs = (int) config('game.fair_dice_seed_wait_ms', 5000);
        if ($waitMs <= 0 || ($slot === 'p1' ? $p2 : $p1) !== '') {
            return false;
        }
        $nowMs = now()->getTimestampMs();
        $key = 'fair-dice:seed-wait:'.$room->id;
        Cache::add($key, $nowMs, 600); // ilk açılış isteğinin anı (sonrakiler üzerine yazmaz)
        $since = (int) Cache::get($key, $nowMs);

        return $nowMs - $since < $waitMs;
    }

    /** contributeClientSeed'in kilitsiz (poll) eşi: koşullu UPDATE ile yarışsız. */
    private function contributeClientSeedAtomic(Room $room, string $slot, mixed $seed): void
    {
        $old = (string) $room->dice_client_seed;
        if (! $this->contributeClientSeed($room, $slot, $seed)) {
            return;
        }
        // Okuduğumuzdan beri clientSeed değiştiyse veya herhangi bir zar verildiyse (açılış
        // server_version'ı, bağımsız zar dice_roll_index'i artırır) yazma -> donmuş tohum bozulmaz.
        $ok = Room::where('id', $room->id)
            ->where('dice_client_seed', $old)
            ->where('server_version', (int) $room->server_version)
            ->where('dice_roll_index', (int) $room->dice_roll_index)
            ->update(['dice_client_seed' => $room->dice_client_seed]);
        if ($ok) {
            $room->syncOriginalAttribute('dice_client_seed');
        } else {
            $room->dice_client_seed = $old; // yarışı kaybetti: sonraki poll tekrar dener
            $room->syncOriginalAttribute('dice_client_seed');
        }
    }

    public function roll(Request $request, string $code, FairDiceService $dice)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'client_seed' => ['nullable', 'string', 'max:40'],
            'command_id' => ['nullable', 'uuid'],
            'expected_version' => ['nullable', 'integer', 'min:0'],
        ]);

        // ZAR GEÇ GELİYOR teşhisi (duvar-saati): "hemen Zar At'a bastım, 30sn sonra zar geldi"
        // kökünü ölç. tReq = FPM isteği aldı (REQUEST_TIME_FLOAT); t0 = handler girişi. Aradaki fark
        // + lock-wait + toplam süre, sunucu-tarafı stall'ı (kilit çekişmesi / FPM doygunluğu) açığa çıkarır.
        $tReq = (float) ($request->server('REQUEST_TIME_FLOAT') ?: microtime(true));
        $t0 = microtime(true);
        $this->stampActed($code, $data['token'], $request); // in-flight AFK/terk kalkani (bkz stampActed)
        $tStamp = microtime(true);
        $lockWaitMs = null;

        $resp = DB::transaction(function () use ($data, $code, $dice, $request, &$lockWaitMs) {
            $tBeforeLock = microtime(true);
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            $lockWaitMs = (int) round((microtime(true) - $tBeforeLock) * 1000); // ana tx lock bekleme
            if (! $room) {
                return $this->fail('Oda bulunamadı.', 404);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }
            if (! $room->acceptsGameActions()) {
                return $this->fail('Oyun aktif değil.', 409);
            }
            // GÜVENLİK: bot odasında p2 (bot) zar ATAMAZ HTTP ile (botu yalnız sunucu sürer).
            if ($room->bot && $slot === 'p2') {
                return $this->fail('Bot slotu istemciden oynatılamaz.', 403);
            }
            // YENİ TUR = eski canlı önizleme geçersiz. `room.live` yalnız yeni POST üzerine yazıldığı
            // için tur değişince ESKİ turun adımlarını (ör. bardan giriş) taşımaya devam ederdi; zar
            // atan istemci onu güncel tahtaya HAYALET oynatırdı. Zar başında temizle (sunucu-tarafı
            // sertleştirme; istemci de live.seq!==turnsPlayed ile eler). Bu save eden tüm dalları kapsar.
            $room->live = null;

            // AÇILIŞ FAZI (KÖK FIX #ZKH4D): açılış eli oynanmadan (turns=0) İKİ istemci de version=0'da
            // /roll atar (adil açılış: başlayanı belirlemek için ikisi de zar ister). İlk gelen roll
            // açılışı kurup server_version'ı artırınca, ikincinin expected_version'ı bir GERİ kalır ve
            // staleCommand 409 "Oyun durumu güncellendi" döndürürdü -> MAÇ BAŞINDA konsol 409 + gereksiz
            // resync (yaşanan bug). Açılış roll'u IDEMPOTENT (opening/reused-opening idempotent döner),
            // o yüzden bu fazda staleCommand'ı ATLA. Mid-oyun (turns>=1) staleCommand AYNEN çalışır.
            $smForStale = is_array($room->server_match) ? $room->server_match : null;
            $openingPhase = ! $smForStale || (int) ($smForStale['turns'] ?? 0) === 0;
            if (! $openingPhase && ($stale = $this->staleCommand($room, $data)) !== null) {
                return $stale;
            }

            // Every authoritative roll, including the opening roll, must have
            // a replay receipt before any state branch can return 200.
            if (($command = $this->claimAuthoritativeCommand($room, $data, $slot, 'roll')) !== null) {
                return $command;
            }

            // ADİL ZAR v2: çağıranın tohumu (henüz vermediyse) açılıştan ÖNCE eklenir. Satır kilitli
            // (lockForUpdate) -> doğrudan atama; açılış/zar dalı kaydeder. Donmuşsa (zar atılmış) no-op.
            $this->contributeClientSeed($room, $slot, $data['client_seed'] ?? null);

            // ---- BAĞIMSIZ Faz 1: yalnız ZAR sunucudan (hamle/tahta/küp LEGACY kalır) ----
            // authoritative TAM yol DEĞİL: sunucu server_state tutmaz; sadece commit-reveal zarı
            // verir, update() eşleşmeyi zorlar. Tek açık el (idempotent + peek-ahead engeli).
            if ($room->dice_authority && ! $room->authoritative) {
                return $this->rollStandalone($room, $slot, $data, $dice);
            }

            // Lazy init: otoriter durum + tohum/taahhüt + maç skoru (ilk roll).
            $state = is_array($room->server_state) ? $room->server_state : null;
            if (! $state) {
                $state = Backgammon::initialState();
            }
            // Lazy init / NORMALİZASYON: server_match matchmaking'de pct_stake_snapshot ile ÖN
            // tohumlanmış olabilir (yüzde bahis maçı). O durumda is_array=true olduğundan ESKİ kod
            // init'i ATLIYOR -> 'target'/'score'/'cube' HİÇ yazılmıyordu. Sonuç: küp teklifi "Tek
            // puanlık maçta küp kullanılamaz" (409) verir ve iki istemci FARKLI maç uzunluğu gösterir
            // (server_match.target null -> herkes kendi placeholder'ında kalır). 'target' yoksa
            // initServerMatch'i çağır (pct_stake_snapshot'ı KORUR).
            if (! is_array($room->server_match) || ! isset($room->server_match['target'])) {
                $room->server_match = $this->initServerMatch($room);
            }
            if (empty($room->dice_seed)) {
                $room->dice_seed = $dice->newSeed();
                $room->dice_commit = $dice->commit($room->dice_seed);
                $room->dice_client_seed = substr((string) ($data['client_seed'] ?? ''), 0, 40);
                $room->dice_roll_index = 0;
                $room->dice_rolls = [];
            }

            // ---- AÇILIŞ ELİ (Adım C): oyunun ilk eli ADİL açılış — iki oyuncu 1'er zar, YÜKSEK
            // başlar (asla çift, asla berabere). SUNUCUDA deterministik (seed + gameNo). Başlayan
            // belli olmadığı için SIRA KONTROLÜ YOK (ilk çağıran tetikler; diğerine poll ile gelir).
            $sm = is_array($room->server_match) ? $room->server_match : $this->initServerMatch($room);
            // ADİL ZAR v2: maçın İLK açılışı tohumu dondurur. PvP'de ilk çağıran açılışı hemen
            // atarsa rakibin tohumu çoğu zaman henüz gelmemiş olur (canlı ölçüm: ~%34 maçta bir
            // taraf boş). Rakibin tohumu yoksa kısa süre bekle: çağıranın tohumu KAYDEDİLİR,
            // rakibin /roll'u (kendi tohumunu taşır) gelince açılış birleşik tohumla atılır.
            // Süre dolarsa eksik parça boş kalarak açılış yapılır (kopuk rakip maçı kilitlemez).
            if (empty($sm['opened']) && $this->awaitingOpponentSeed($room, $slot)) {
                $room->save(); // çağıranın tohum katkısı (contributeClientSeed) + live=null

                // reused=true: eski istemciler de bu yanıtı sessizce geçer; açılış effect'i
                // 2.5sn'de yeniden dener (poll da açılışı getirir).
                return response()->json([
                    'dice' => [],
                    'commit' => $room->dice_commit,
                    'version' => (int) $room->server_version,
                    'reused' => true,
                    'waiting_seed' => true,
                ]);
            }
            if (empty($sm['opened'])) {
                $gameNo = (int) ($sm['gameNo'] ?? 1);
                // 'single' HMAC alanı (normal 'roll' alanından ayrı). v2: (oyun, deneme) ayrı alan ->
                // üst üste beraberlikler bir sonraki oyunun açılışına taşmaz (bkz FairDiceService).
                $cs = (string) $room->dice_client_seed;
                $wDie = $dice->openingDie($room->dice_seed, $cs, $gameNo, 0);
                $bDie = $dice->openingDie($room->dice_seed, $cs, $gameNo, 1);
                for ($k = 2; $wDie === $bDie; $k++) { // berabere olamaz -> farklı çıkana kadar
                    $bDie = $dice->openingDie($room->dice_seed, $cs, $gameNo, $k);
                }
                $starter = $wDie > $bDie ? 'white' : 'black';
                $state['turn'] = $starter;
                $state['dice'] = [max($wDie, $bDie), min($wDie, $bDie)]; // başlayan bu çifti oynar
                $state['diceUsed'] = [false, false];
                $sm['opened'] = true;

                $rolls = is_array($room->dice_rolls) ? $room->dice_rolls : [];
                $rolls[] = ['opening' => $gameNo, 'white' => $wDie, 'black' => $bDie, 'starter' => $starter];
                $room->dice_rolls = $rolls;
                $room->server_state = $state;
                $room->server_match = $sm;
                $room->server_version = (int) $room->server_version + 1;
                $this->driveAuthoritativeClock($room, $slot, microtime(true)); // açılış -> saati başlat
                $room->save();

                return response()->json([
                    'dice' => $state['dice'],
                    'starter' => $starter,
                    'opening' => true,
                    'commit' => $room->dice_commit,
                    'client_seed' => $room->frozenClientSeed(), // donmuş tohum: tarayıcı kendi parçasını hemen kontrol eder
                    'version' => (int) $room->server_version,
                    'reused' => false,
                ]);
            }

            // AÇILIŞ ZATEN YAPILDI ama HENÜZ OYNANMADI (turns=0 + zar duruyor): İKİNCİ çağırana
            // da açılışı AYNEN döndür (starter + zar). Aksi halde açılış yarışını kaybeden taraf
            // 409/reused alıp poll'a kalıyordu; poll'un TEK bir apply'ı kaçırması (sürüm
            // muhasebesi/istisna/yarış) o istemciyi "Açılış zarı atılıyor…" ekranında KALICI
            // olarak kilitliyordu (yaşanan canlı bug). Zar ÜRETİLMEZ -> idempotent ve adil.
            // GÜVENLİK: yalnız TAHTA HENÜZ BAŞLANGIÇ KONUMUNDAYKEN (hiçbir taş oynanmamış).
            // 'turns' alanı olmayan ESKİ odalarda (?? 0) bu dal oyun ortasında tetiklenip
            // istemciye taze tahta kurdurabilirdi -> konum kaybı. Konum kontrolü bunu keser.
            $fresh = Backgammon::initialState()['points'];
            if ((int) ($sm['turns'] ?? 0) === 0 && ! empty($state['dice'])
                && ($state['points'] ?? null) === $fresh) {
                return response()->json([
                    'dice' => $state['dice'],
                    'starter' => $state['turn'] ?? 'white',
                    'opening' => true,
                    'commit' => $room->dice_commit,
                    'client_seed' => $room->frozenClientSeed(), // donmuş tohum: tarayıcı kendi parçasını hemen kontrol eder
                    'version' => (int) $room->server_version,
                    'reused' => true,
                ]);
            }

            // Sıra kontrolü: yalnız sıra sahibi zar atabilir.
            if (! empty($state['dice'])) {
                // A normal turn may reuse an issued roll only by the player
                // whose turn owns that dice set. Keep opening-roll reuse
                // above, but reject out-of-turn normal-roll reads.
                if (($state['turn'] ?? 'white') !== $this->slotColor($slot)) {
                    return $this->notTurnSync($room);
                }

                return response()->json([
                    'dice' => $state['dice'],
                    'commit' => $room->dice_commit,
                    'version' => (int) $room->server_version,
                    'reused' => true,
                ]);
            }
            if (($state['turn'] ?? 'white') !== $this->slotColor($slot)) {
                return $this->notTurnSync($room);
            }
            // Bekleyen küp teklifi varsa zar ATILAMAZ (önce take/drop yanıtı gelmeli).
            if ($this->cubeOf($room)['pending'] !== null) {
                return $this->fail('Önce küp teklifine yanıt ver.', 409);
            }

            // RE-ROLL ENGELİ: zar zaten verilmişse (dice dolu) aynısını döndür (idempotent).
            // Yeni el üret (deterministik, sunucu-otoriter). Çift ise 4 hamle.
            $index = (int) $room->dice_roll_index;
            [$d1, $d2] = $dice->roll($room->dice_seed, (string) $room->dice_client_seed, $index);
            $roll = $d1 === $d2 ? [$d1, $d1, $d1, $d1] : [$d1, $d2];
            $state['dice'] = $roll;
            $state['diceUsed'] = array_fill(0, count($roll), false);

            $rolls = is_array($room->dice_rolls) ? $room->dice_rolls : [];
            $rolls[] = ['index' => $index, 'slot' => $slot, 'dice' => $roll, 'at' => round(microtime(true), 3)]; // sunucu duvar-saati (zar-geç teşhisi)
            $room->dice_rolls = $rolls;
            $room->dice_roll_index = $index + 1;
            $room->server_state = $state;
            $room->server_version = (int) $room->server_version + 1;
            $this->driveAuthoritativeClock($room, $slot, microtime(true)); // zar -> segment/delay
            $room->save();

            return response()->json([
                'dice' => $roll,
                'commit' => $room->dice_commit,
                'version' => (int) $room->server_version,
                'reused' => false,
            ]);
        }, 5); // deadlock-retry: eşzamanlı room_commands yarışında InnoDB victim'i şeffaf tekrar dene

        // YAVAŞ ZAR ölçümü: sunucu-tarafı >=2sn sürdüyse logla. total_ms küçükse (sunucu hızlı) ama
        // oyuncu yine 30sn beklediyse darboğaz FPM kuyruğu (worker doygunluğu) / ağ'dır — PHP'den
        // görünmez; FPM slowlog/pool'a bakılır. lock_wait_ms yüksekse DB satır-kilidi çekişmesi.
        $totalMs = (int) round((microtime(true) - $tReq) * 1000);
        if ($totalMs >= 2000) {
            Log::warning('roll.slow', [
                'room' => strtoupper($code),
                'total_ms' => $totalMs,                               // FPM pickup -> yanıt
                'pre_php_ms' => (int) round(($t0 - $tReq) * 1000),    // FPM pickup -> handler girişi (routing/mw)
                'stamp_ms' => (int) round(($tStamp - $t0) * 1000),    // stampActed (kendi lockForUpdate'i)
                'lock_wait_ms' => $lockWaitMs,                        // ana tx lockForUpdate bekleme
            ]);
        }

        $this->markAuthoritativeCommandResult($code, $data, $resp);
        $this->broadcastRoom($code); // gerçek-zamanlı push (dormant: BROADCAST_CONNECTION=null iken no-op)

        // BOT ODASI: AÇILIŞ eli botu başlatıcı yaptıysa (starter=black) botu senkron oynat.
        // Normal (insan kendi zarını attı) durumda sıra insanda kalır -> maybeDriveBot no-op.
        return $this->maybeDriveBot(strtoupper($code), $resp);
    }

    /**
     * Sunucu-otoriter HAMLE: istemci tüm tahtayı değil, önerdiği tam-tur step dizisini gönderir.
     * Sunucu, Node validator (TS motoru) ile YASALLIĞI doğrular; yasadışıysa REDDEDER.
     * FAIL-CLOSED: validator erişilemez + config required ise hamle reddedilir.
     */
    public function move(Request $request, string $code, MoveValidatorService $validator)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'steps' => ['present', 'array'],
            'steps.*.from' => ['required'],
            'steps.*.to' => ['required'],
            'steps.*.die' => ['required', 'integer', 'min:1', 'max:6'],
            'command_id' => ['nullable', 'uuid'],
            'expected_version' => ['nullable', 'integer', 'min:0'],
            // İKİNCİ-EKRAN sinyali: bu turda pencere gizlendi/odak kaybedildi mi (motor uygulamasına
            // geçiş şüphesi). Yok = raporlamayan/eski istemci -> null. Bkz CheatScan::focusSignal.
            'blurred' => ['nullable', 'boolean'],
        ]);

        // IN-FLIGHT KALKANI: AGIR validate/lock ONCESI "oynuyorum" damgasini yaz -> hamle yolda
        // takilsa (yavas validator/FPM) bile rakibin poll'u beni AFK/terk ilan edemez. Bkz stampActed.
        $this->stampActed($code, $data['token'], $request);

        // ---- FAZ 1: KİLİTSİZ doğrulama (yavaş HTTP; rooms row-lock + DB bağlantısı TUTULMAZ) ----
        // Node validator /validate saf + stateless (validateTurn; DB'ye dokunmaz) -> lock DIŞINDA
        // çağrılabilir. Böylece tıkalı/yavaş validator artık FPM worker + DB bağlantısı + rooms
        // satır kilidini HTTP round-trip boyunca tutup poll/zar/diğer odaları DONDURMAZ
        // ([[turnuva-akicilik-validator-darbogazi]] cascade). Aşağıdaki KISA tx sürüm değişmediyse
        // bu sonucu uygular; araya komut girip server_version oynadıysa tx İÇİNDE yeniden doğrular
        // (nadir yarış — güvenli fallback). Burada HİÇBİR hata döndürülmez: tüm otoriter guard'lar
        // ve yanıtlar tek kaynak olarak kilitli tx'e aittir.
        $preResult = null;
        $preExpectedVer = null;
        try {
            $pre = Room::where('code', strtoupper($code))->first();
            if ($pre && $pre->acceptsGameActions()) {
                $preSlot = $this->slotOf($pre, $data['token'], $request);
                $preSt = is_array($pre->server_state) ? $pre->server_state : null;
                $verOk = array_key_exists('expected_version', $data) && $data['expected_version'] !== null
                    && (int) $data['expected_version'] === (int) $pre->server_version;
                if ($preSlot !== null && ! ($pre->bot && $preSlot === 'p2') && $preSt && ! empty($preSt['dice']) && $verOk
                    && ($preSt['turn'] ?? 'white') === $this->slotColor($preSlot)
                    && $this->cubeOf($pre)['pending'] === null) {
                    $preExpectedVer = (int) $pre->server_version;
                    $preResult = $validator->validate($preSt, array_values($data['steps']));
                }
            }
        } catch (\Throwable $e) {
            $preResult = null; // teşhis dışı hata: kilit altındaki doğrulamaya düş
        }

        $resp = DB::transaction(function () use ($data, $code, $validator, $request, $preResult, $preExpectedVer) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $room) {
                return $this->fail('Oda bulunamadı.', 404);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }
            if (! $room->acceptsGameActions()) {
                return $this->fail('Oyun aktif değil.', 409);
            }
            if (($stale = $this->staleCommand($room, $data)) !== null) {
                return $stale;
            }
            // GÜVENLİK: bot odasında p2 (bot) slotu HTTP ile OYNAYAMAZ — botu yalnız sunucu (driveBot)
            // sürer. İstemci bot token'ını bilmez (toClient token dönmez) ama derinlemesine savunma.
            if ($room->bot && $slot === 'p2') {
                return $this->fail('Bot slotu istemciden oynatılamaz.', 403);
            }
            $state = is_array($room->server_state) ? $room->server_state : null;
            if (! $state) {
                return $this->fail('Oyun durumu yok — önce zar at.', 409);
            }
            // Sıra kontrolü + zar atılmış olmalı.
            if (($state['turn'] ?? 'white') !== $this->slotColor($slot)) {
                return $this->fail('Sıra sende değil.', 409);
            }
            // Bekleyen küp teklifi varsa önce yanıtlanmalı (hamle edilemez).
            if ($this->cubeOf($room)['pending'] !== null) {
                return $this->fail('Önce küp teklifine yanıt ver.', 409);
            }
            if (empty($state['dice'])) {
                // İdempotency: istemci, önceki hamlenin cevabı gelmeden aynı turu
                // tekrar gönderirse ilk hamle zarları zaten tüketmiş olabilir.
                // Bu isteği yeniden uygulama; mevcut otoriter durumu başarıyla
                // döndürerek istemcinin senkronize olmasını sağla.
                return response()->json([
                    'state' => $room->server_state,
                    'version' => (int) $room->server_version,
                    'winner' => null,
                    'match' => $room->server_match,
                    'match_done' => (bool) (($room->server_match['done'] ?? false)),
                    'ignored' => true,
                ]);
            }

            // Node validator ile doğrula (TS motoru = tek gerçek). FAZ 1'de KİLİTSİZ hesaplandıysa
            // ve server_version o an ile AYNIYSA (araya komut girmedi) onu yeniden kullan -> kilit
            // içinde HTTP YOK. Aksi halde (nadir yarış) burada kilit altında yeniden doğrula.
            $result = ($preResult !== null && (int) $room->server_version === $preExpectedVer)
                ? $preResult
                : $validator->validate($state, array_values($data['steps']));

            if (! empty($result['unreachable'])) {
                // FAIL-CLOSED: doğrulama yapılamadıysa hamleyi reddet (güvenli taraf).
                if (config('validator.required', true)) {
                    // GÖZLEMLENEBİLİRLİK: otoriter mod canlıda; validator erişilemezse gerçek
                    // oyuncu hamleleri reddediliyor demektir. tavla:auth-health bunu sayar.
                    Log::warning('authoritative.move-rejected', [
                        'reason' => 'validator-unreachable', 'room' => $room->code, 'slot' => $slot,
                    ]);

                    return $this->fail('Doğrulama servisi kullanılamıyor, hamle reddedildi.', 503);
                }
            }
            if (empty($result['valid']) || empty($result['state'])) {
                // GÖZLEMLENEBİLİRLİK: validator ayakta ama hamleyi geçersiz buldu -> istemci
                // desync'i VEYA validator↔motor uyumsuzluğu sinyali (canlı otoriter modda önemli).
                Log::warning('authoritative.move-rejected', [
                    'reason' => $result['reason'] ?? 'invalid', 'room' => $room->code, 'slot' => $slot,
                ]);

                return $this->fail('Geçersiz hamle.', 422, ['reason' => $result['reason'] ?? 'invalid']);
            }

            // Otoriter durumu güncelle (validator uyguladı + sırayı devretti).
            if (($command = $this->claimAuthoritativeCommand($room, $data, $slot, 'move')) !== null) {
                return $command;
            }
            $new = $result['state'];
            $winner = Backgammon::winner($new);

            // SUNUCU-OTORİTER HAMLE KAYDI (tur sayacı ARTMADAN önce -> seq = bu turun indeksi;
            // pos = hamle ÖNCESİ tahta). İstemci logundan bağımsız tek gerçek kaynak.
            $moverColor = $this->slotColor($slot);
            $this->recordAction($room, [
                'game_no' => (int) (($room->server_match['gameNo'] ?? 1)),
                'seq' => (int) (($room->server_match['turns'] ?? 0)),
                'ord' => 0, 'player' => $moverColor, 'kind' => 'move',
                'dice' => array_values($state['dice'] ?? []),
                'steps' => array_values($data['steps']),
                'notation' => MoveNotation::render(array_values($data['steps']), $moverColor),
                'pos' => $state, 'mctx' => $this->moveMctx($room),
                'cube_value' => (int) $this->cubeOf($room)['value'],
                // İkinci-ekran sinyali (istemci raporlar). Yoksa null (raporlamayan/eski istemci).
                'blurred' => $request->has('blurred') ? $request->boolean('blurred') : null,
            ]);

            // TUR SAYACI: geçerli hamle sırayı devretti -> bu oyunda bir tur daha tamamlandı.
            // İstemci küp hakkını (ilk elden sonra) ve otomatik-zar kararını BUNDAN okur;
            // otoriter modda yerel sayaç artmadığı için sunucu saymazsa küp HİÇ açılmaz.
            // (applyGameResult oyun bitince 0'a döndürür -> yeni oyunda yine açılış eli şartı.)
            $smTurn = is_array($room->server_match) ? $room->server_match : $this->initServerMatch($room);
            $smTurn['turns'] = (int) ($smTurn['turns'] ?? 0) + 1;
            // RAKİP ZAR GÖSTERİMİ (bug: "sıra rakipteyken attığı zarı göremedim"): son hamlenin zarını
            // OTORİTER payload'a koy -> alıcı istemci poll/push ara durumu (zar atıldı-ama-oynanmadı)
            // kaçırsa bile sırası açılınca rakibin ne attığını görür. v = benzersiz hamle kimliği
            // (server_version+1) -> istemci bir kez gösterir, her poll'de tekrarlamaz. Cosmetic.
            $smTurn['lastMove'] = [
                'color' => $moverColor,
                'dice' => array_values($state['dice'] ?? []),
                'v' => (int) $room->server_version + 1,
            ];
            $room->server_match = $smTurn;

            // ---- SUNUCU-OTORİTER MAÇ SKORU + KÜP (Faz 2/3) ----
            // Oyun bittiyse (15 taş) puanı SUNUCU hesaplar: gammon/backgammon (1/2/3) × KÜP değeri.
            // Maç bitmediyse applyGameResult otomatik YENİ OYUN kurar. İstemci skoru forge EDEMEZ.
            $matchDone = false;
            if ($winner) {
                $cubeVal = $this->cubeOf($room)['value'];
                $pts = Backgammon::gamePoints($new, $winner, (bool) $room->classic) * $cubeVal;
                $room->server_state = $new; // son tahta (maç biterse korunur; bitmezse applyGameResult ezer)
                $matchDone = $this->applyGameResult($room, $winner, $pts);
                if ($matchDone) {
                    // RoomResult::verified güvenlik kontrolü için server_match.done ile
                    // oda status'ü birlikte terminal olmalı. Önceden AI/tek oyununda
                    // skor kapanıyor ama status=playing kaldığı için rating/report 409 dönüyordu.
                    $room->status = 'finished';
                    $room->end_reason = $room->end_reason ?? 'NORMAL_WIN';
                    $winnerSlot = $winner === 'white' ? 'p1' : 'p2';
                    $room->p1_result = $room->p1_result ?? ($winnerSlot === 'p1' ? 'won' : 'lost');
                    $room->p2_result = $room->p2_result ?? ($winnerSlot === 'p2' ? 'won' : 'lost');
                }
            } else {
                $room->server_state = $new;
            }
            // Hamle tamamlandı, sıra devredildi -> biten turun canlı önizlemesi artık geçersiz; temizle
            // (yeni mover kendi live'ını POST edene kadar ESKİ adımlar hayalet oynatılmasın).
            $room->live = null;
            $room->server_version = (int) $room->server_version + 1;
            $this->driveAuthoritativeClock($room, $slot, microtime(true)); // hamle -> tur devri saate
            $room->save();

            return response()->json([
                'state' => $room->server_state,
                'version' => (int) $room->server_version,
                'winner' => $winner,             // OYUN kazananı (renk) — bittiyse
                'match' => $room->server_match,  // otoriter maç skoru
                'match_done' => $matchDone,
            ]);
        }, 5); // deadlock-retry (bkz roll)

        // BOT ODASI: insan hamlesi KAYDEDİLDİ (yukarıdaki tx commit). Sıra bota geçtiyse botu
        // SENKRON oynat (AYRI tx -> gnubg yoksa insan hamlesi geri ALINMAZ, sadece duraklar).
        $this->markAuthoritativeCommandResult($code, $data, $resp);
        $this->broadcastRoom($code); // gerçek-zamanlı push (dormant: BROADCAST_CONNECTION=null iken no-op)
        // Uzaktaki rakibe "sıra sende": EKSTRA sorgu yok -> $pre (hamle öncesi yüklü oda, kimlik
        // değişmez) + $resp (yeni sıra). slotOf $pre üzerinde bellek-içi (sorgusuz). $pre pre-check
        // sorgusu patladıysa null olabilir -> maybePushYourTurn güvenle atlar.
        $preRoom = $pre ?? null;
        $this->maybePushYourTurn(
            $preRoom,
            $preRoom ? $this->slotOf($preRoom, $data['token'], $request) : null,
            $resp instanceof JsonResponse ? $resp->getData(true) : null,
        );

        return $this->maybeDriveBot(strtoupper($code), $resp);
    }

    /**
     * KÜP TEKLİFİ (Faz 2): sıra sahibi, zar ATMADAN önce küpü ikiye katlamayı teklif eder.
     * Kurallar SUNUCUDA: sıra sende + zar boş + bekleyen teklif yok + maç bitmemiş +
     * küp ortada VEYA senin elinde. Kabul edilince pending=teklif eden; rakip take/drop verir.
     */
    public function cubeOffer(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'command_id' => ['nullable', 'uuid'],
            'expected_version' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->stampActed($code, $data['token'], $request); // in-flight AFK/terk kalkani (bkz stampActed)

        $resp = DB::transaction(function () use ($data, $code, $request) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $room) {
                return $this->fail('Oda bulunamadı.', 404);
            }
            if (! $room->authoritative) {
                return $this->fail('Bu oda sunucu-otoriter değil.', 409);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }
            // GÜVENLİK: bot odasında p2 (bot) slotu HTTP ile küp TEKLİF EDEMEZ — botu yalnız sunucu
            // sürer (move/roll/cubeRespond/resign ile aynı derinlemesine-savunma guard'ı).
            if ($room->bot && $slot === 'p2') {
                return $this->fail('Bot slotu istemciden oynatılamaz.', 403);
            }
            if (! $room->acceptsGameActions()) {
                return $this->fail('Oyun aktif değil.', 409);
            }
            if (($stale = $this->staleCommand($room, $data)) !== null) {
                return $stale;
            }
            if (($command = $this->claimAuthoritativeCommand($room, $data, $slot, 'cube_offer')) !== null) {
                return $command;
            }
            $color = $this->slotColor($slot);
            // MERKEZİ KURAL KONTROLÜ: tüm küp kuralları (sıra/Crawford/zar/açılış/sahiplik/64/
            // ölü-küp/1-puanlık maç) tek kaynaktan. Yasak istemci isteği net reason ile reddedilir.
            $avail = $this->cubeAvailability($room, $color);
            if (! $avail['allowed']) {
                return $this->fail($this->cubeDenyMessage($avail['reason']), 409, ['reason' => $avail['reason']]);
            }
            $sm = is_array($room->server_match) ? $room->server_match : null;
            $cube = $this->cubeOf($room);
            $sm['cube'] = ['value' => $cube['value'], 'owner' => $cube['owner'], 'pending' => $color];
            $room->server_match = $sm;
            // SUNUCU-OTORİTER küp KAYDI: teklif (double).
            $this->recordAction($room, [
                'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => -3,
                'player' => $color, 'kind' => 'double', 'pos' => $room->server_state,
                'cube_value' => (int) $cube['value'], 'mctx' => $this->moveMctx($room),
            ]);
            $room->server_version = (int) $room->server_version + 1;
            // Teklif anini saate isle: teklif edenin harcadigi sure bankasindan dusulur,
            // yeni segment YANITLAYANIN uzerinde baslar (bkz. MatchClock::turnSlotFromState).
            $this->driveAuthoritativeClock($room, $slot, microtime(true));
            $room->save();

            // BOT ODASI: insan (p1) teklif etti -> bot HEMEN yanıtlar (bekleyen teklif bırakmaz).
            // Teklif burada commit edilir; gnubg kararı KİLİT DIŞINDA alınıp botRespondToOffer'da
            // kısa kilitle uygulanır (motor L12 ~7sn -> kilitte bekleyen istekler 1205 alıyordu).
            if ($room->bot && $slot === 'p1') {
                return [
                    'key' => $this->botDecisionKey($room->fresh()), // DB'den okunmuş haliyle (faz C ile aynı)
                    'state' => is_array($room->server_state) ? $room->server_state : [], 'sm' => $sm,
                    'level' => (int) ($room->bot_level ?? 10), 'uid' => $room->p1_user_id,
                ];
            }

            return response()->json(['match' => $room->server_match, 'version' => (int) $room->server_version]);
        }, 5); // deadlock-retry (bkz roll)
        if (is_array($resp)) {
            $resp = $this->botRespondToOffer($code, $resp);
        }

        $this->markAuthoritativeCommandResult($code, $data, $resp);
        $this->broadcastRoom($code); // gerçek-zamanlı push (dormant: BROADCAST_CONNECTION=null iken no-op)

        return $resp;
    }

    /**
     * Bot odasında insanın küp teklifine botun yanıtı. KARARI gnubg VERİR (take/drop); gnubg yoksa
     * güvenli TAKE. Motor çağrısı oda kilidi DIŞINDA; uygulama kısa kilitte, görüntü anahtarı
     * doğrulanarak. Sonuç poll ile senkronlanır (frontend cube handler zaten poll'a güvenir).
     *
     * @param  array{key:string,state:array,sm:array,level:int,uid:?int}  $snap  teklif commit'i anındaki görüntü
     */
    private function botRespondToOffer(string $code, array $snap): JsonResponse
    {
        for ($attempt = 0; ; $attempt++) {
            $decision = 'take';
            try {
                $decision = app(BotMoveService::class)->chooseCube($snap['state'], $snap['sm'], 'respond', $snap['level'], $snap['uid']);
            } catch (\Throwable $e) {
                $decision = 'take';
            }

            $out = $this->applyBotOfferResponse($code, $snap, $decision, $attempt >= 2);
            if ($out instanceof JsonResponse) {
                return $out;
            }
            $snap = $out; // oda değişti, teklif hâlâ bekliyor -> güncel görüntüyle kilit dışında yeniden sor
        }
    }

    /**
     * botRespondToOffer'ın kısa-kilit uygulama fazı. Görüntü bayatsa ve $forceTake=false ise UYGULAMAZ,
     * yeni görüntüyü (array) döner. ponytail: 2 yeniden sorgudan sonra hâlâ değişiyorsa gnubg-yok
     * yedeğiyle aynı güvenli TAKE (teklif ORPHAN kalmasın).
     */
    private function applyBotOfferResponse(string $code, array $snap, string $decision, bool $forceTake): JsonResponse|array
    {
        return DB::transaction(function () use ($code, $snap, $decision, $forceTake) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            $sm = $room && is_array($room->server_match) ? $room->server_match : null;
            if (! $room || ! $sm || ! empty($sm['done']) || ($sm['cube']['pending'] ?? null) !== 'white') {
                // Teklif artık beklemiyor (pes/süre/başka yanıt) -> bayat kararı UYGULAMA; güncel durumu dön.
                return response()->json(['match' => $room?->server_match, 'version' => (int) $room?->server_version]);
            }
            $key = $this->botDecisionKey($room);
            if (! hash_equals($snap['key'], $key)) {
                if (! $forceTake) {
                    return [
                        'key' => $key,
                        'state' => is_array($room->server_state) ? $room->server_state : [], 'sm' => $sm,
                        'level' => (int) ($room->bot_level ?? 10), 'uid' => $room->p1_user_id,
                    ];
                }
                $decision = 'take';
            }
            $cube = $this->cubeOf($room);

            if ($decision === 'drop') {
                // Bot PES: teklif eden insan (white) MEVCUT küp değerinde oyunu kazanır.
                $sm['cube']['pending'] = null;
                $room->server_match = $sm;
                $this->recordAction($room, [
                    'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => -2,
                    'player' => 'black', 'kind' => 'drop', 'pos' => $room->server_state,
                    'cube_value' => (int) $cube['value'], 'mctx' => $this->moveMctx($room),
                ]);
                $matchDone = $this->applyGameResult($room, 'white', (int) $cube['value']);
                if ($matchDone) {
                    $this->markDropFinished($room, 'white');
                }
                $room->server_version = (int) $room->server_version + 1;
                // SAAT: teklif beklerken saat/tur bottaydı (p2, yanıtlayan). Bot karar verdi ->
                // segmenti kapat, yeni oyun/oda-sonu durumuna göre saati yeniden sür (cubeRespond
                // drop dalıyla simetrik). Yoksa turn_slot 'p2'de KİLİTLENİR.
                $this->driveAuthoritativeClock($room, 'p2', microtime(true));
                $this->graceHumanAfterBot($room);
                $room->save();

                return response()->json([
                    'match' => $room->server_match, 'version' => (int) $room->server_version,
                    'bot_cube' => 'drop', 'winner' => 'white', 'match_done' => $matchDone,
                ]);
            }

            // TAKE: ikiye katla, küp bota (black) geçer, teklif temizlenir. Sıra insanda (zarını atar).
            $this->recordAction($room, [
                'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => -2,
                'player' => 'black', 'kind' => 'take', 'pos' => $room->server_state,
                'cube_value' => (int) $cube['value'], 'mctx' => $this->moveMctx($room),
            ]);
            $sm['cube'] = ['value' => $cube['value'] * 2, 'owner' => 'black', 'pending' => null];
            $room->server_match = $sm;
            $room->server_version = (int) $room->server_version + 1;
            // SAAT: teklif beklerken saat/tur bottaydı (p2, yanıtlayan). Bot 'take' dedi -> teklif
            // çözüldü, sıra insana (p1, zarını atar) döner. Segmenti p2 için kapat -> turn_slot p1'e
            // geçsin (cubeRespond take dalıyla simetrik). Bu satır OLMADAN turn_slot 'p2'de KİLİTLENİR:
            // insan p1 poll'u onUpdate'te "yetkisiz" (requester!=current) sayılıp saati ilerletemez
            // -> "bot almadı, saat durdu, bot bekliyor" DONMASI. graceHumanAfterBot reveal süresini yazmaz.
            $this->driveAuthoritativeClock($room, 'p2', microtime(true));
            $this->graceHumanAfterBot($room);
            $room->save();

            return response()->json([
                'match' => $room->server_match, 'version' => (int) $room->server_version, 'bot_cube' => 'take',
            ]);
        }, 5); // deadlock-retry (bkz roll)
    }

    /**
     * KÜP YANITI (Faz 2): teklifin rakibi take (ikiye katla + küp bana geçsin, oyun sürer)
     * ya da drop (pes et) der. drop → teklif eden oyunu MEVCUT küp değerinde kazanır (gammon YOK).
     */
    /**
     * Kup reddiyle (drop) MAC bittiyse oda da terminal olmali (move()'daki NORMAL_WIN ile ayni).
     * Eskiden yalniz server_match.done yaziliyordu, status 'playing' kaliyordu -> turnuva report /
     * rating hasVerifiedServerResult=false ile 409; oda ancak reaper (>=3 dk) ile kapaniyordu.
     */
    private function markDropFinished(Room $room, string $winnerColor): void
    {
        $room->status = 'finished';
        $room->end_reason = $room->end_reason ?? 'NORMAL_WIN';
        $winnerSlot = $winnerColor === 'white' ? 'p1' : 'p2';
        $room->p1_result = $room->p1_result ?? ($winnerSlot === 'p1' ? 'won' : 'lost');
        $room->p2_result = $room->p2_result ?? ($winnerSlot === 'p2' ? 'won' : 'lost');
    }

    public function cubeRespond(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'action' => ['required', 'string', 'in:take,drop'],
            'command_id' => ['nullable', 'uuid'],
            'expected_version' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->stampActed($code, $data['token'], $request); // in-flight AFK/terk kalkani (bkz stampActed)

        $resp = DB::transaction(function () use ($data, $code, $request) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $room) {
                return $this->fail('Oda bulunamadı.', 404);
            }
            if (! $room->authoritative) {
                return $this->fail('Bu oda sunucu-otoriter değil.', 409);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }
            if (! $room->acceptsGameActions()) {
                return $this->fail('Oyun aktif değil.', 409);
            }
            if (($stale = $this->staleCommand($room, $data)) !== null) {
                return $stale;
            }
            if (($command = $this->claimAuthoritativeCommand($room, $data, $slot, 'cube_respond')) !== null) {
                return $command;
            }
            if ($room->bot && $slot === 'p2') {
                return $this->fail('Bot slotu istemciden oynatılamaz.', 403);
            }
            $color = $this->slotColor($slot);
            $cube = $this->cubeOf($room);
            $offerer = $cube['pending'];
            if ($offerer === null) {
                // BEKLEYEN TEKLİF YOK (yarış: teklif zaten çözüldü / çift-tıklama / bayat cubePending):
                // 409 YERİNE güncel durumu 200 not_turn ile dön -> istemci sessizce senkronlar, konsolda
                // "POST /cube/respond 409" spam OLMAZ. Küp değişmez (idempotent, güvenlik aynı).
                return $this->notTurnSync($room);
            }
            // Yalnız teklifin RAKİBİ yanıtlayabilir (teklif eden kendi teklifini yanıtlayamaz).
            if ($color !== $this->otherColor($offerer)) {
                return $this->fail('Bu teklifi yanıtlayamazsın.', 403);
            }

            $sm = is_array($room->server_match) ? $room->server_match : $this->initServerMatch($room);

            if ($data['action'] === 'take') {
                // İkiye katla, küp yanıtlayanın (take eden) eline geçer, teklif temizlenir.
                $this->recordAction($room, [
                    'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => -2,
                    'player' => $color, 'kind' => 'take', 'pos' => $room->server_state,
                    'cube_value' => (int) $cube['value'], 'mctx' => $this->moveMctx($room),
                ]);
                $sm['cube'] = ['value' => $cube['value'] * 2, 'owner' => $color, 'pending' => null];
                $room->server_match = $sm;
                $room->server_version = (int) $room->server_version + 1;
                // Karar suresi yanitlayanin bankasindan dusulur; sira yine teklif edende
                // (zarini atacak) -> segment ona gecer.
                $this->driveAuthoritativeClock($room, $slot, microtime(true));
                $room->save();

                return response()->json([
                    'match' => $room->server_match, 'action' => 'take',
                    'version' => (int) $room->server_version, 'match_done' => false,
                ]);
            }

            // drop: teklif eden MEVCUT küp değerinde oyunu kazanır (gammon/backgammon çarpanı YOK).
            $this->recordAction($room, [
                'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => -2,
                'player' => $color, 'kind' => 'drop', 'pos' => $room->server_state,
                'cube_value' => (int) $cube['value'], 'mctx' => $this->moveMctx($room),
            ]);
            $sm['cube']['pending'] = null; // teklifi temizle (applyGameResult zaten küpü sıfırlar)
            $room->server_match = $sm;
            $matchDone = $this->applyGameResult($room, $offerer, $cube['value']);
            if ($matchDone) {
                $this->markDropFinished($room, $offerer);
            }
            $room->server_version = (int) $room->server_version + 1;
            $this->driveAuthoritativeClock($room, $slot, microtime(true)); // karar suresi + oyun sonu
            $room->save();

            return response()->json([
                // state DÖNER (resign ile AYNI kök fix): drop eden oyuncu KENDİ turunda (zar atılmış)
                // olduğu için poll'un shouldApplyServerState mid-move kalkanı senkronu bloklar -> drop
                // sonrası YENİ OYUN (opened=false) ya da MAÇ-SONU durumu HİÇ gelmez ve oyuncu ESKİ
                // tahtada KİLİTLİ kalır (vaka S8SR7: botun küpünü düşürdü, oyun 2 hiç başlamadı).
                // İstemci (handleDrop) bu state'i DOĞRUDAN uygular; poll'a muhtaç kalmaz.
                'state' => $room->server_state,
                'match' => $room->server_match, 'action' => 'drop', 'winner' => $offerer,
                'version' => (int) $room->server_version, 'match_done' => $matchDone,
            ]);
        }, 5); // deadlock-retry (bkz roll)

        // BOT ODASI: insan botun küp teklifini TAKE ettiyse sıra hâlâ botta (zarını atacak) ->
        // botu senkron oynat; bot[] yanıta eklenir (frontend handleTake uygular). DROP'ta maç bitti
        // (turn insana döndü / done) -> maybeDriveBot no-op.
        $this->markAuthoritativeCommandResult($code, $data, $resp);
        $this->broadcastRoom($code); // gerçek-zamanlı push (dormant: BROADCAST_CONNECTION=null iken no-op)

        return $this->maybeDriveBot(strtoupper($code), $resp);
    }

    /**
     * RESIGN (Faz 2): oyuncu oyunu terk eder → RAKİP oyunu MEVCUT küp değerinde kazanır.
     * (v1: tek puan × küp; gammon/backgammon resign türü YOK.) applyGameResult maç bitişini yönetir.
     */
    public function resign(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            // Pes türü: SINGLE(×1)/GAMMON(×2)/BACKGAMMON(×3). Yoksa geriye-uyum: single.
            'resign_type' => ['nullable', 'in:single,gammon,backgammon'],
            'command_id' => ['nullable', 'uuid'],
            'expected_version' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->stampActed($code, $data['token'], $request); // in-flight AFK/terk kalkani (bkz stampActed)

        $resp = DB::transaction(function () use ($data, $code, $request) {
            $room = Room::where('code', strtoupper($code))->lockForUpdate()->first();
            if (! $room) {
                return $this->fail('Oda bulunamadı.', 404);
            }
            if (! $room->authoritative) {
                return $this->fail('Bu oda sunucu-otoriter değil.', 409);
            }
            $slot = $this->slotOf($room, $data['token'], $request);
            if ($slot === null) {
                return $this->fail('Bu odada değilsin.', 403);
            }
            if (! $room->acceptsGameActions()) {
                return $this->fail('Oyun aktif değil.', 409);
            }
            if (($stale = $this->staleCommand($room, $data)) !== null) {
                return $stale;
            }
            if ($room->bot && $slot === 'p2') {
                return $this->fail('Bot slotu istemciden oynatılamaz.', 403);
            }
            if (($command = $this->claimAuthoritativeCommand($room, $data, $slot, 'resign')) !== null) {
                return $command;
            }
            $sm = is_array($room->server_match) ? $room->server_match : null;
            if (! $sm || ! empty($sm['done'])) {
                return $this->fail('Oyun aktif değil.', 409);
            }
            $winner = $this->otherColor($this->slotColor($slot));
            // SİSTEM-belirlenen pes değeri (kullanıcı kuralı): tür/puanı OYUN DURUMU belirler, istemci
            // DEĞİL (Backgammon::resignationValue). SAF KONUM: pes eden o an ne kaybediyorsa onu
            // kaybeder (rakip evinde taş -> backgammon 3, hiç toplamadı -> gammon 2, topladı -> 1).
            // pointsWon = değer × küp.
            $state = is_array($room->server_state) ? $room->server_state : Backgammon::initialState();
            $value = Backgammon::resignationValue($state, $winner, (bool) $room->classic); // 1/2/3 (klasik: 2 tavan)
            $points = $value * (int) $this->cubeOf($room)['value'];
            // ZAR ATILDI AMA OYNANMADAN PES: atılan zarı .mat'e yaz (bkz. recordPendingRoll).
            $this->recordPendingRoll($room, $this->slotColor($slot));
            $matchDone = $this->applyGameResult($room, $winner, $points);
            if ($matchDone) {
                // MOVE yoluyla AYNI terminal kapanış: server_match.done ile oda status'ü birlikte
                // terminal olmalı, yoksa status=playing kalır -> rating/report 409 + frontend
                // safety-net effect'i (room.status==='finished') tetiklenmez. Pes = RESIGN_LOSS.
                $room->status = 'finished';
                $room->end_reason = $room->end_reason ?? 'RESIGN_LOSS';
                $winnerSlot = $winner === 'white' ? 'p1' : 'p2';
                $room->p1_result = $room->p1_result ?? ($winnerSlot === 'p1' ? 'won' : 'lost');
                $room->p2_result = $room->p2_result ?? ($winnerSlot === 'p2' ? 'won' : 'lost');
            }
            $room->server_version = (int) $room->server_version + 1;
            $this->driveAuthoritativeClock($room, $slot, microtime(true)); // maç bitti -> saati durdur
            $room->save();

            return response()->json([
                // state DÖNER: istemci pes yanıtını DOĞRUDAN uygular (applyServerBoard) — poll'un
                // mid-move kalkanına takılmadan. Aksi halde pes eden oyuncu KENDİ turunda (zar atılmış)
                // olduğu için shouldApplyServerState false döner ve sonuç/yeni-oyun durumu HİÇ gelmez
                // ("pes ettim, sayfa olduğu yerde kaldı" bug'ı).
                'state' => $room->server_state,
                'match' => $room->server_match, 'winner' => $winner,
                'version' => (int) $room->server_version, 'match_done' => $matchDone,
            ]);
        }, 5); // deadlock-retry (bkz roll)

        $this->markAuthoritativeCommandResult($code, $data, $resp);
        $this->broadcastRoom($code); // gerçek-zamanlı push (dormant: BROADCAST_CONNECTION=null iken no-op)

        return $resp;
    }

    // ============================================================================================
    // SUNUCU-OTORİTER BOT (PvB)
    // Bot maçı artık istemci-tarafı motor (ONNX) DEĞİL, gerçek authoritative Room. p2 = sunucu botu.
    // Zar + tahta + skor + küp SUNUCUDA; bot hamlesi gnubg ile SUNUCUDA seçilir. İstemci yalnız
    // kendi ACTION'ını (roll/move/cube/resign) yollar; iki sekme/pencere aynı TEK state'i izler
    // (çünkü otorite sunucudadır) — "aynı maç iki pencerede farklı state" bug'ı KÖKTEN kapanır.
    // ============================================================================================

    /**
     * BOT MAÇI BAŞLAT: sunucu-otoriter bir oda kurar (p2 = bot), açılış elini sunucuda atar,
     * Açılış (ve bot başlatıcıysa ilk bot turu) istemcinin ilk serverRoll'unda roll() içinde atılır
     * (online açılış yolu AYNEN). Misafir de oynayabilir (rating login ister).
     */
    public function createBotRoom(Request $request)
    {
        $this->cleanupStale();
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:40'],
            'rating' => ['nullable', 'integer', 'min:100', 'max:4000'],
            'avatar' => ['nullable', 'string', 'max:300000'],
            'time_control' => ['nullable', 'string', 'in:casual,normal,speed'],
            'target' => ['nullable', 'integer', 'min:1', 'max:25'],
            // Level 1-10 mevcut; 11 (Grandmaster/3-ply) + 12 (Ultimate/adaptive 3->4). 11/12 feature
            // flag'lerle kapatılabilir -> kapalıysa aşağıda 10'a kırpılır (bot yine oynar).
            'level' => ['required', 'integer', 'min:1', 'max:12'],
            'client_seed' => ['nullable', 'string', 'max:40'],
            'classic' => ['nullable', 'boolean'], // Klasik Tavla'da bota karşı (küp yok + mars=2)
        ]);

        // YAPAY ZEKA ÜCRETİ: bota karşı oynamak coin'e tabidir (admin ayarı 'bot_match_cost', vars. 10).
        // Misafir oynayamaz (giriş şart); ücret oda kurulduktan SONRA peşin kesilir (iade yok).
        $player = $request->user('sanctum');
        $botCost = max(0, Setting::int('bot_match_cost', (int) config('game.bot_match_cost', 10)));
        if ($botCost > 0) {
            if (! $player) {
                return response()->json([
                    'message' => 'Yapay zekâya karşı oynamak için giriş yapmalısınız.',
                    'code' => 'login_required',
                ], 401);
            }
            // Peşin bakiye kontrolü (hızlı ret); asıl otoriter guard aşağıdaki debit'tir.
            if (app(WalletService::class)->spendable($player) < $botCost) {
                return response()->json([
                    'message' => 'Yapay zekâya karşı oynamak için en az '.$botCost.' coin gerekir.',
                    'code' => 'insufficient_coins', 'cost' => $botCost,
                ], 402);
            }
        }

        $code = $this->generateCode();
        $level = (int) $data['level'];
        // FEATURE FLAG kırpması: istenen derin seviye kapalıysa en yüksek AÇIK seviyeye düşür.
        if ($level >= 12 && ! config('gnubg.level12_enabled', true)) {
            $level = config('gnubg.level11_enabled', true) ? 11 : 10;
        }
        if ($level >= 11 && ! config('gnubg.level11_enabled', true)) {
            $level = 10;
        }
        // PREMIUM KURALI: Seviye 11 (Grandmaster) ve 12 (Ultimate) yalnız Premium üyelere açık.
        // Kırpmadan SONRA kontrol -> feature-flag ile zaten 10'a düşen istek premium gerektirmez.
        // Misafir/normal üye 11/12 isterse 403 'premium_required' -> istemci üyelik ekranına yönlendirir.
        if ($level >= 11) {
            $botUser = $request->user('sanctum');
            if (! $botUser || $botUser->plan_active === 'free') {
                return response()->json([
                    'message' => 'Seviye 11 ve 12 yalnız Premium üyelere açıktır.',
                    'code' => 'premium_required',
                ], 403);
            }
        }
        $room = Room::create([
            'code' => $code,
            'p1_token' => $data['token'],
            'p1_user_id' => $request->user('sanctum')?->id,
            'p1_name' => $data['name'],
            'p1_rating' => $data['rating'] ?? null,
            'p1_avatar' => AvatarStore::store($data['avatar'] ?? null), // base64 -> WebP URL
            // Bot slotu: TAHMİN EDİLEMEZ gizli token (toClient token döndürmez) -> istemci bot
            // slotunu impersonate edemez. Ayrıca roll/move/cube/resign'da p2 slotu HTTP'den reddedilir.
            'p2_token' => bin2hex(random_bytes(24)),
            'p2_user_id' => null,
            'p2_name' => 'Seviye '.$level.' · Neural AI',
            'p2_rating' => null,
            'status' => 'playing',
            'mode' => 'friendly',
            'classic' => (bool) ($data['classic'] ?? false),
            'time_control' => MatchClock::normalizeMode($data['time_control'] ?? null),
            'target' => (int) ($data['target'] ?? 1),
            'authoritative' => true,
            'dice_authority' => true,
            'bot' => true,
            'bot_level' => $level,
            'version' => 0,
            'server_version' => 0,
        ]);

        // Otoriter maç + tahta (AÇILIŞ eli oynanmadı: opened=false). Açılış, istemcinin ilk
        // serverRoll'unda roll() içinde atılır (online açılış yolu AYNEN kullanılır); açılış botu
        // başlatıcı yaparsa roll()'daki maybeDriveBot botu oynar. Böylece tek bir açılış kod yolu var.
        // ADİL ZAR v2: oda kurulurken gelen tohum KABUL EDİLMEZ — sunucu tohumu aynı istekte
        // üretildiği için sunucu ona göre seçebilirdi. İnsanın tohumu commit'i gördükten sonra
        // ilk serverRoll ile gelir (roll() -> contributeClientSeed). Yalnız eski (v1) odaya uyum:
        if (($data['client_seed'] ?? null) && FairDiceService::versionOf((string) $room->dice_client_seed) === 1) {
            $room->dice_client_seed = substr((string) $data['client_seed'], 0, 40);
        }
        $room->server_match = $this->initServerMatch($room);
        $room->server_state = Backgammon::initialState();
        $room->save();

        // Ücreti oda kurulduktan SONRA kes (room referanslı + idempotent). Eşzamanlı drenaj debit'i
        // düşürürse (spendable guard) odayı iptal edip 402 dön — bedava maç sızıntısı olmaz.
        if ($botCost > 0 && $player) {
            try {
                app(WalletService::class)->debit($player, $botCost, 'bot_match_fee', Room::class, $room->id);
            } catch (\Throwable $e) {
                $room->delete();

                return response()->json([
                    'message' => 'Yapay zekâya karşı oynamak için en az '.$botCost.' coin gerekir.',
                    'code' => 'insufficient_coins', 'cost' => $botCost,
                ], 402);
            }
        }

        return response()->json(['room' => $room->toClient(), 'slot' => 'p1']);
    }

    /**
     * BOT DÜRTME (kurtarma ucu): sıra botta ama senkron sürüş gnubg yokluğunda duraklamışsa,
     * istemci bunu çağırıp botu tekrar denetir. Sıra insandaysa/maç bittiyse no-op (idempotent).
     */
    public function botNudge(Request $request, string $code)
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:64']]);
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room || ! $room->bot) {
            return $this->fail('Bot odası bulunamadı.', 404);
        }
        // Yalnız odanın insan oyuncusu (p1) dürtebilir.
        if ($this->slotOf($room, $data['token'], $request) !== 'p1') {
            return $this->fail('Bu odada değilsin.', 403);
        }

        return $this->maybeDriveBot(strtoupper($code), null);
    }

    /**
     * İnsan action'ından SONRA çağrılır: sıra bota (black) geçtiyse botu SENKRON oynatır ve
     * güncel otoriter durumu döndürür. Değilse (sıra insanda / bot değil / maç bitti) $resp'i
     * olduğu gibi geçirir. gnubg yoksa insan hamlesi KORUNUR; bot_status='unavailable' döner
     * (istemci "Rakip düşünüyor…" gösterip botNudge ile tekrar dener).
     *
     * @param  JsonResponse|null  $resp  insan action yanıtı (yoksa botNudge)
     */
    private function maybeDriveBot(string $code, $resp)
    {
        $room = Room::where('code', $code)->first();
        // Bot odası değil / yok -> insan yanıtını aynen geçir (online maçlarda SIFIR etki).
        if (! $room || ! $room->bot) {
            return $resp ?? $this->fail('Oda bulunamadı.', 404);
        }
        // İnsan action'ı başarısızsa (4xx/5xx) botu sürme; hatayı aynen döndür.
        if ($resp !== null && ($resp->status() < 200 || $resp->status() >= 300)) {
            return $resp;
        }

        $sm = is_array($room->server_match) ? $room->server_match : [];
        $state = is_array($room->server_state) ? $room->server_state : [];
        $needsBot = empty($sm['done']) && ($state['turn'] ?? 'white') === 'black';

        $turns = [];
        $botStatus = 'idle';
        $botReason = null;
        if ($needsBot) {
            try {
                $turns = $this->driveBot($code);
                $botStatus = 'played';
            } catch (BotUnavailableException $e) {
                // gnubg yok -> insan hamlesi (ayrı tx) KORUNUR; bot beklemede. İstemci botNudge/poll ile tekrar dener.
                $botStatus = 'unavailable';
                $botReason = $e->getMessage();
            }
        }

        // move()/roll() sonrası: İNSAN yanıtını (post-human durumu) AYNEN koru, botun turlarını EKLE.
        // İstemci önce kendi hamlesini (state), sonra bot turlarını (bot[]) uygular.
        if ($resp !== null) {
            $data = $resp->getData(true);
            $data['bot'] = $turns;
            $data['bot_status'] = $botStatus;
            if ($botReason !== null) {
                $data['bot_reason'] = $botReason;
            }

            return response()->json($data, $resp->status());
        }

        // botNudge (bağımsız kurtarma): güncel otoriter durum + botun turları.
        $fresh = Room::where('code', $code)->first();

        return response()->json([
            'state' => $fresh->server_state,
            'version' => (int) $fresh->server_version,
            'winner' => $fresh->server_winner,
            'match' => $fresh->server_match,
            'match_done' => ! empty($fresh->server_match['done']),
            'bot' => $turns,
            'bot_status' => $botStatus,
            'bot_reason' => $botReason,
        ]);
    }

    /**
     * BOTU OYNAT (senkron çekirdek): sıra botta (black) ve maç sürerken; her turda
     *   (zar yoksa) sunucu zarı at -> gnubg ile hamle seç -> validator ile uygula -> skor/versiyon.
     * Sıra insana dönünce / yeni oyun açılışı gerektiğinde / maç bitince durur. Motor kararı oda
     * kilidi DIŞINDA hesaplanır; uygulama kısa lockForUpdate tx'inde görüntü-anahtarı (botDecisionKey)
     * doğrulanarak yapılır: iki eşzamanlı sürüş aynı hamleyi iki kez uygulayamaz. gnubg/validator karar
     * üretemezse BotUnavailableException (o turun tx'i rollback -> insan hamlesi ayrı tx'te korunur).
     *
     * DÖNÜŞ: oynanan bot turlarının listesi (normalde 1). Her tur istemcinin botun hamlesini
     * BİREBİR canlandırıp loglayabilmesi için TAM bilgi taşır:
     *   ['rollState'=>zar-atılmış-tahta(bot dice dolu), 'dice'=>[..], 'steps'=>[..],
     *    'state'=>hamle-sonrası-tahta, 'version'=>int, 'match'=>server_match,
     *    'winner'=>?renk, 'match_done'=>bool]
     * (rollState reconstructOppMove için ZORUNLU: senkron sürüşte poll ara "zar atıldı" durumunu
     * göremez; istemci prev olarak bunu kullanıp botun hamlesini tek anlamlı çözer.)
     */
    private function driveBot(string $code): array
    {
        $code = strtoupper($code);
        $dice = app(FairDiceService::class);
        $validator = app(MoveValidatorService::class);
        $bot = app(BotMoveService::class);

        // MOTOR ANALİZİ KİLİT DIŞINDA: yeni motor L12'de ~7sn sürebilir. Eskiden chooseSteps/chooseCube
        // oda satırı lockForUpdate altında çalışıyordu -> aynı odaya gelen poll/roll/resign/move kilitte
        // bekleyip MySQL 1205 "Lock wait timeout" ile 500 alıyordu (insan pes bile edemiyordu). Artık her
        // tur 3 faz: A) kısa kilit: koşullar + anlık görüntü (zar ATILMAZ, deterministik önizleme),
        // B) kilitsiz: motor kararı, C) kısa kilit: görüntü AYNEN duruyorsa uygula (zar BURADA tek kez
        // atılır); değiştiyse (pes/süre/başka sürüş) karar ATILIR, sınırlı sayıda yeniden hesaplanır.
        $turns = [];
        $staleRetries = 0;
        for ($guard = 0; $guard < 100; $guard++) { // sonsuz döngü kalkanı (normalde 1 iterasyon)
            // FAZ A — kısa kilit: oynama koşulları + kararın dayandığı anlık görüntü.
            $snap = DB::transaction(function () use ($code, $dice) {
                $room = Room::where('code', $code)->lockForUpdate()->first();
                if (! $room || ! $room->bot) {
                    return null;
                }
                $state = is_array($room->server_state) ? $room->server_state : null;
                $sm = is_array($room->server_match) ? $room->server_match : null;
                if (! $state || ! $sm || ! empty($sm['done'])) {
                    return null; // maç bitti / durum yok
                }
                if (($state['turn'] ?? 'white') !== 'black') {
                    return null; // sıra insanda (veya yeni oyun açılışı insan roll'una kaldı)
                }
                // KÜP KARARI BEKLİYOR -> bot OYNAMAZ (kritik). pending=black: bot KENDİ teklifini
                // insanın take/drop yanıtına bekletir; pending=white: insan teklif etti (yanıt
                // cube/offer bot dalında senkron verilir). Bu guard OLMADAN driveBot aşağıda
                // cubeAvailability=false (pending!=null) görüp zar atardı -> bekleyen teklif ORPHAN
                // kalır + tahta bozulur ("bot kendi küp teklifi dururken oynadı/takıldı"). Karar
                // çözülünce (cube/respond ya da cube/offer) maybeDriveBot yeniden çağrılır.
                if (($sm['cube']['pending'] ?? null) !== null) {
                    return null;
                }
                $askCube = empty($state['dice']) && $this->cubeAvailability($room, 'black')['allowed'];
                // Zar yoksa botun atacağı zar deterministik (seed+index) -> ÖNİZLE, ATMA. Gerçek atış
                // faz C'de kilit altında botRoll ile (aynı zar) -> yeniden denemede zar iki kez atılmaz.
                $rollState = $state;
                if (empty($state['dice'])) {
                    $roll = $this->nextBotDice($room, $dice);
                    if ($room->isDirty()) {
                        $room->save(); // ilk kez üretilen dice_seed kalıcı olsun (görüntü anahtarına girer)
                    }
                    $rollState['dice'] = $roll;
                    $rollState['diceUsed'] = array_fill(0, count($roll), false);
                }

                return [
                    'key' => $this->botDecisionKey($room),
                    'state' => $state, 'sm' => $sm, 'rollState' => $rollState, 'askCube' => $askCube,
                    'level' => (int) ($room->bot_level ?? 10), 'uid' => $room->p1_user_id,
                ];
            });
            if ($snap === null) {
                break;
            }

            // FAZ B — KİLİTSİZ motor kararı.
            // KÜP (gnubg): zar ATMADAN önce bot katlamayı düşünür. Kurallar cubeAvailability'de
            // (sıra/açılış/sahiplik/64/ölü-küp/Crawford/1-puan). gnubg 'double' derse teklif et,
            // sıra insana geçmeden DUR -> insan take/drop yanıtı bekle (frontend cubePending UI).
            $cubeDecision = 'no-double';
            if ($snap['askCube']) {
                try {
                    $cubeDecision = $bot->chooseCube($snap['state'], $snap['sm'], 'offer', $snap['level'], $snap['uid']);
                } catch (\Throwable $e) {
                    $cubeDecision = 'no-double';
                }
            }
            // gnubg ile tam-tur seç (boş = pas/dance). Karar üretilemezse fırlatır (BotUnavailable ->
            // çağıran 'unavailable'; zar atılmadığı için durum aynen kalır, nudge aynı zarla tekrar dener).
            $steps = $cubeDecision === 'double'
                ? []
                : $bot->chooseSteps($snap['rollState'], $snap['sm'], $snap['level'], $snap['uid']);

            // Botun seçimini de validator DOĞRULAR (bot bile "istemci" gibi denetlenir) — KİLİT DIŞINDA,
            // görüntü tahtası (rollState = faz C'de atılacak zarla dolu tur-başı) üzerinde. Faz C anahtar
            // eşleşmesi durumun AYNEN aynı olduğunu garanti eder -> sonuç orada da geçerli.
            $result = null;
            if ($cubeDecision !== 'double') {
                $result = $validator->validate($snap['rollState'], array_values($steps));
                if (! empty($result['unreachable'])) {
                    throw new BotUnavailableException('validator-unreachable');
                }
                if (empty($result['valid']) || empty($result['state'])) {
                    // Bot yasadışı seçti (olmamalı) -> güvenli taraf: duraklat (zar atılmadı, durum aynen).
                    throw new BotUnavailableException('bot-move-invalid');
                }
            }

            // FAZ C — kısa kilit: görüntü hâlâ güncelse uygula.
            $out = DB::transaction(function () use ($code, $dice, $snap, $cubeDecision, $steps, $result) {
                $room = Room::where('code', $code)->lockForUpdate()->first();
                if (! $room || ! $room->bot) {
                    return ['stop' => true];
                }
                if (! hash_equals($snap['key'], $this->botDecisionKey($room))) {
                    return ['stale' => true]; // karar bayat (pes/süre/başka sürüş) -> UYGULAMA
                }
                $state = $snap['state'];
                $sm = $snap['sm'];

                if ($cubeDecision === 'double') {
                    $sm['cube']['pending'] = 'black';
                    $room->server_match = $sm;
                    $this->recordAction($room, [
                        'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0), 'ord' => -3,
                        'player' => 'black', 'kind' => 'double', 'pos' => $state,
                        'cube_value' => (int) $this->cubeOf($room)['value'], 'mctx' => $this->moveMctx($room),
                    ]);
                    $room->server_version = (int) $room->server_version + 1;
                    // SAAT: bot küp teklif etti -> take/drop karar sırası (ve saat) insana geçsin.
                    $this->driveAuthoritativeClock($room, 'p2', microtime(true));
                    $this->graceHumanAfterBot($room); // reveal süresini insana yazma
                    $room->save();

                    return ['stop' => true, 'turn' => [
                        'rollState' => $state, // zar YOK -> applyBotTurn hamle reconstruct etmez
                        'dice' => [],
                        'steps' => [],
                        'state' => $state,     // tahta değişmedi
                        'version' => (int) $room->server_version,
                        'match' => $room->server_match, // pending=black -> frontend cubePending gösterir
                        'winner' => null,
                        'match_done' => false,
                        'cubeOffer' => true,
                    ]]; // insanın take/drop yanıtını bekle
                }

                // Zar yoksa bot zar atar (sunucu-otoriter; açılış zaten dolu gelir). Görüntü anahtarı
                // (seed+index+state) değişmediği için atılan zar faz A önizlemesiyle AYNI olmalı.
                if (empty($state['dice'])) {
                    $this->botRoll($room, $dice);
                    $state = $room->server_state;
                    if (($state['dice'] ?? null) !== ($snap['rollState']['dice'] ?? null)) {
                        throw new BotUnavailableException('bot-dice-mismatch'); // olmamalı; rollback
                    }
                }
                $rollState = $state; // istemci reconstruct'ı için: bot dice DOLU tur-başı tahtası

                $new = $result['state']; // faz B'de kilitsiz doğrulandı (anahtar eşleşti -> aynı durum)
                $winner = Backgammon::winner($new);
                // SUNUCU-OTORİTER BOT HAMLE KAYDI (tur sayacı ARTMADAN; pos = tur-başı zar-dolu tahta).
                $this->recordAction($room, [
                    'game_no' => (int) ($sm['gameNo'] ?? 1), 'seq' => (int) ($sm['turns'] ?? 0),
                    'ord' => 0, 'player' => 'black', 'kind' => 'move',
                    'dice' => array_values($rollState['dice'] ?? []),
                    'steps' => array_values($steps),
                    'notation' => MoveNotation::render(array_values($steps), 'black'),
                    'pos' => $rollState, 'mctx' => $this->moveMctx($room),
                    'cube_value' => (int) $this->cubeOf($room)['value'],
                ]);
                $sm['turns'] = (int) ($sm['turns'] ?? 0) + 1;
                $room->server_match = $sm;
                $matchDone = false;
                if ($winner) {
                    $cubeVal = $this->cubeOf($room)['value'];
                    $pts = Backgammon::gamePoints($new, $winner, (bool) $room->classic) * $cubeVal;
                    $room->server_state = $new; // son tahta (maç biterse korunur)
                    $matchDone = $this->applyGameResult($room, $winner, $pts);
                } else {
                    $room->server_state = $new;
                }
                $room->live = null;
                $room->server_version = (int) $room->server_version + 1;
                // SAAT (KÖK FIX): botun turu bitti -> saati bot (p2) segmentiyle ilerlet ki SIRA + SAAT
                // İNSANA geçsin. Yoksa saatin turn_slot'u insan move'unun bıraktığı 'p2'de KALIR ve
                // tahtada sıra insandayken BOT'un saati erirdi ("sıra bende ama bottan süre düşüyor").
                // İnsan roll/move/cube'da olduğu gibi bot turu da saati sürmeli (simetri).
                $this->driveAuthoritativeClock($room, 'p2', microtime(true));
                $this->graceHumanAfterBot($room); // reveal süresini insana yazma (mobil "sürem azaldı" fix)
                $room->save();

                return ['turn' => [
                    'rollState' => $rollState,
                    'dice' => array_values(array_slice($rollState['dice'] ?? [], 0, 2)),
                    'steps' => array_values($steps),
                    'state' => $room->server_state,
                    'version' => (int) $room->server_version,
                    'match' => $room->server_match,
                    'winner' => $winner,
                    'match_done' => $matchDone,
                ]];
            });

            if (! empty($out['stale'])) {
                // ponytail: bayat karar en fazla 2 kez yeniden hesaplanır; sürekli değişen oda = başka
                // bir sürücü/aksiyon aktif -> bu sürüş bırakır (eski kilitli akışta da bekleyip sırayı
                // insanda bulup [] dönerdi). İnsan/nudge sonraki çağrıda yeniden dener.
                if (++$staleRetries > 2) {
                    break;
                }

                continue;
            }
            if (isset($out['turn'])) {
                $turns[] = $out['turn'];
            }
            if (! empty($out['stop'])) {
                break;
            }
            // Döngü tekrar: sıra genelde insana döndü -> faz A'da durur. Bir sonraki oyun açılışı
            // (applyGameResult -> opened=false, turn=white) insanın roll'una kalır.
        }

        return $turns;
    }

    /**
     * Bot kararının dayandığı oda görüntüsünün anahtarı (faz A ↔ faz C karşılaştırması). Tahta/maç/
     * versiyon/zar tohumu-indeksi/seviye değiştiyse kilitsiz hesaplanan karar bayattır. Saat (clock)
     * ve live BİLİNÇLİ dışarıda: poll'lar onları yazar ama karar onlara bağlı değil.
     */
    private function botDecisionKey(Room $room): string
    {
        return hash('sha256', (string) json_encode([
            (int) $room->server_version, $room->server_state, $room->server_match,
            (int) $room->dice_roll_index, (string) $room->dice_seed, (string) $room->dice_client_seed,
            (int) ($room->bot_level ?? 10), $room->p1_user_id, (bool) $room->bot,
        ]));
    }

    /** Botun sıradaki zarı (deterministik seed+index; ATMAZ). Seed yoksa üretir (çağıran kaydeder). */
    private function nextBotDice(Room $room, FairDiceService $dice): array
    {
        if (empty($room->dice_seed)) {
            $room->dice_seed = $dice->newSeed();
            $room->dice_commit = $dice->commit($room->dice_seed);
            $room->dice_client_seed = (string) $room->dice_client_seed;
            $room->dice_roll_index = 0;
            $room->dice_rolls = [];
        }
        [$d1, $d2] = $dice->roll($room->dice_seed, (string) $room->dice_client_seed, (int) $room->dice_roll_index);

        return $d1 === $d2 ? [$d1, $d1, $d1, $d1] : [$d1, $d2];
    }

    /** Bot için sunucu-otoriter zar at (roll() otoriter dalının bot eşi; açılış DEĞİL). */
    private function botRoll(Room $room, FairDiceService $dice): void
    {
        $roll = $this->nextBotDice($room, $dice);
        $state = is_array($room->server_state) ? $room->server_state : Backgammon::initialState();
        $index = (int) $room->dice_roll_index;
        $state['dice'] = $roll;
        $state['diceUsed'] = array_fill(0, count($roll), false);

        $rolls = is_array($room->dice_rolls) ? $room->dice_rolls : [];
        $rolls[] = ['index' => $index, 'slot' => 'p2', 'dice' => $roll];
        $room->dice_rolls = $rolls;
        $room->dice_roll_index = $index + 1;
        $room->server_state = $state;
        $room->server_version = (int) $room->server_version + 1;
        $room->save();
    }

    /**
     * CANLI hamle önizlemesi (cosmetic, OTORİTE DEĞİL): sıradaki oyuncunun o an oynadığı/geri
     * aldığı adımları odaya yazar -> rakip poll'da okuyup adım adım animasyonla görür. server_state
     * ve version'a DOKUNMAZ (poll clock çalışırken zaten `live`'ı taşır); yasallık/skor buradan
     * ETKİLENMEZ. Hızlı + sık çağrılır (her adım/geri-alma). Kayıp/hile riski yok (yalnız görsel).
     */
    public function live(Request $request, string $code)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'steps' => ['present', 'array'],
            'steps.*.from' => ['required'],
            'steps.*.to' => ['required'],
            'steps.*.die' => ['nullable', 'integer', 'min:1', 'max:6'],
            'turn' => ['nullable', 'in:white,black'],
            'seq' => ['nullable', 'integer', 'min:0'],
        ]);
        $room = Room::where('code', strtoupper($code))->first();
        if (! $room) {
            return response()->json(['ok' => false], 404);
        }
        $slot = $this->slotOf($room, $data['token'], $request);
        if ($slot === null) {
            return response()->json(['ok' => false], 403);
        }
        // Yalnız cosmetic önizleme; version BUMP ETME (poll clock akarken `live`'ı zaten döndürür).
        $room->live = [
            'slot' => $slot,
            'steps' => array_values($data['steps']),
            'turn' => $data['turn'] ?? null,
            'seq' => (int) ($data['seq'] ?? 0),
        ];
        $room->save();

        return response()->json(['ok' => true]);
    }

    /**
     * GEÇİCİ TEŞHİS: backend, Node validator'a ulaşıp bilinen-yasal bir hamleyi doğrulatabiliyor
     * mu? Secret/URL AÇMAZ; yalnız durum döner. valid=true -> bağlantı TAMAM (sorun başka yerde).
     * url_set=false -> VALIDATOR_URL okunmuyor (config cache / .env). unreachable=true -> erişemiyor
     * (secret 401 / IP / URL). Sorun çözülünce bu uç + rota KALDIRILMALI.
     */
    public function validatorCheck(MoveValidatorService $validator)
    {
        $s = Backgammon::initialState();
        $s['dice'] = [3, 1];
        $s['diceUsed'] = [false, false];
        $r = $validator->validate($s, [
            ['from' => 5, 'to' => 2, 'die' => 3],
            ['from' => 2, 'to' => 1, 'die' => 1],
        ]);

        return response()->json([
            'url_set' => config('validator.url') !== '',
            'required' => (bool) config('validator.required'),
            'valid' => (bool) ($r['valid'] ?? false),
            'reason' => $r['reason'] ?? null,
            'unreachable' => (bool) ($r['unreachable'] ?? false),
        ]);
    }

    private function slotOf(Room $room, string $token, Request $request): ?string
    {
        return RoomAccess::slot($room, $request->user('sanctum'), $token);
    }

    /**
     * Claim an authoritative command once per room. The room row is already locked by
     * the caller transaction, so the unique receipt is also the replay serialization point.
     */
    private function claimAuthoritativeCommand(Room $room, array $data, string $slot, string $action): ?Response
    {
        if (! $room->authoritative) {
            return null;
        }
        $commandId = $data['command_id'] ?? null;
        if (! $commandId) {
            return $this->fail('Komut kimliÄŸi gerekli; isteÄŸi yeniden oluÅŸtur.', 428, [
                'reason' => 'command-id-required',
            ]);
        }
        if (! Schema::hasTable('room_commands')) {
            return $this->fail('Komut replay korumasÄ± hazÄ±r deÄŸil.', 503, [
                'reason' => 'command-store-unavailable',
            ]);
        }

        $payload = $data;
        unset($payload['command_id']);
        // The optimistic version envelope may legitimately be refreshed on a
        // network retry; command identity is the action payload itself.
        unset($payload['expected_version']);
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // NOT: lockForUpdate KASITLI KALDIRILDI. Oda satırı çağıran handler'da zaten
        // lockForUpdate ile kilitli -> AYNI odaya ait komutlar zaten seri işlenir; buradaki
        // ek satır kilidi gereksizdi. Var-olmayan (room_id,command_id) satırına FOR UPDATE
        // InnoDB'de GAP/next-key kilidi alır; eşzamanlı FARKLI odalar (ardışık id'ler) örtüşen
        // gap'lerde DEADLOCK olup /roll (ve move/küp/resign) 500 "Server Error" veriyordu
        // (eşzamanlı açılış maçlarında ~%60 — bot hata avı ile doğrulandı). Düz consistent-read +
        // benzersiz (room_id,command_id) indeksi + oda kilidi yeterli; ayrıca transaction'lar
        // deadlock-retry ile sarılı (DB::transaction attempts).
        $existing = RoomCommand::where('room_id', $room->id)
            ->where('command_id', $commandId)
            ->first();
        if ($existing) {
            if (! hash_equals((string) $existing->payload_hash, $hash)) {
                return $this->fail('AynÄ± komut kimliÄŸi farklÄ± iÃ§erikle kullanÄ±lamaz.', 409, [
                    'reason' => 'command-payload-mismatch',
                ]);
            }

            if ($existing->response_json !== null) {
                $replayed = json_decode((string) $existing->response_json, true);
                if (is_array($replayed)) {
                    return response()->json($replayed, (int) ($existing->response_status ?: 200));
                }
            }

            return $this->fail('Bu komut daha Ã¶nce iÅŸlendi.', 409, [
                'reason' => 'command-replayed',
                'version' => (int) $room->server_version,
            ]);
        }

        RoomCommand::create([
            'room_id' => $room->id,
            'command_id' => $commandId,
            'action' => $action,
            'actor_user_id' => $room->{$slot.'_user_id'},
            'actor_slot' => $slot,
            'payload_hash' => $hash,
            'expected_version' => $data['expected_version'] ?? null,
        ]);

        return null;
    }

    /**
     * Persist the canonical state version reached by a successfully claimed
     * command. This is intentionally best-effort after the state transaction:
     * failure here must never roll back a committed game action, and retries
     * still remain rejected by the unique command receipt.
     */
    private function markAuthoritativeCommandResult(string $code, array $data, $response): void
    {
        try {
            $commandId = $data['command_id'] ?? null;
            if (! $commandId || ! Schema::hasTable('room_commands')) {
                return;
            }

            $payload = method_exists($response, 'getData') ? $response->getData(true) : null;
            $version = is_array($payload) && isset($payload['version']) ? (int) $payload['version'] : null;
            if ($version === null) {
                return;
            }

            $roomId = Room::where('code', strtoupper($code))->value('id');
            if (! $roomId) {
                return;
            }

            $receipt = RoomCommand::where('room_id', $roomId)
                ->where('command_id', $commandId)
                ->whereNull('result_version')
                ->first();
            if (! $receipt) {
                return;
            }

            $receipt->result_version = $version;
            if (is_array($payload)) {
                $receipt->response_json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $receipt->response_status = method_exists($response, 'getStatusCode')
                    ? (int) $response->getStatusCode()
                    : 200;
            }
            $receipt->save();
        } catch (\Throwable $e) {
            // The authoritative state transaction has already committed. A
            // receipt bookkeeping outage must not turn a successful move into
            // a client-visible 500 or roll back the game action.
            Log::warning('room-command-result-receipt-failed', [
                'room' => strtoupper($code),
                'command_id' => $data['command_id'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Daha önce işlenmiş bir komutun (aynı room + command_id) makbuzu varsa onun yanıtını döndür;
     * aynı kimlik FARKLI içerikle geldiyse 409 command-payload-mismatch. Makbuz yoksa null.
     * claimAuthoritativeCommand'dan farkı: YENİ makbuz OLUŞTURMAZ (salt-okur).
     */
    private function replayedCommand(Room $room, array $data): ?Response
    {
        $commandId = $data['command_id'] ?? null;
        if (! $room->authoritative || ! $commandId || ! Schema::hasTable('room_commands')) {
            return null;
        }
        $existing = RoomCommand::where('room_id', $room->id)->where('command_id', $commandId)->first();
        if (! $existing) {
            return null;
        }
        $payload = $data;
        unset($payload['command_id'], $payload['expected_version']);
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! hash_equals((string) $existing->payload_hash, $hash)) {
            return $this->fail('Aynı komut kimliği farklı içerikle kullanılamaz.', 409, [
                'reason' => 'command-payload-mismatch',
            ]);
        }
        if ($existing->response_json !== null) {
            $replayed = json_decode((string) $existing->response_json, true);
            if (is_array($replayed)) {
                return response()->json($replayed, (int) ($existing->response_status ?: 200));
            }
        }

        return $this->fail('Bu komut daha önce işlendi.', 409, [
            'reason' => 'command-replayed',
            'version' => (int) $room->server_version,
        ]);
    }

    /**
     * Reject stale commands. Full server-authoritative rooms require the version envelope;
     * omitting it would leave an old/manual client outside the concurrency protocol.
     */
    private function staleCommand(Room $room, array $data): ?Response
    {
        if (! array_key_exists('expected_version', $data) || $data['expected_version'] === null) {
            if ($room->authoritative) {
                return $this->fail('Oyun sürümü gerekli; önce odayı senkronize et.', 428, [
                    'reason' => 'expected-version-required',
                    'version' => (int) $room->server_version,
                ]);
            }

            return null;
        }

        $actual = $room->authoritative ? (int) $room->server_version : (int) $room->version;
        if ((int) $data['expected_version'] !== $actual) {
            // AĞ YENİDEN DENEMESİ: başarılı bir komutun BİREBİR tekrarı (aynı command_id) artık eski
            // expected_version taşır. Sürüm kapısı makbuz kontrolünden ÖNCE çalıştığı için replay
            // yolu hiç çalışmıyor, istemci kendi kabul edilmiş hamlesine 409 stale alıyordu (yanıt
            // ağda kaybolunca "hamlem gitti mi?" belirsizliği). Makbuz varsa onu yanıtla; YENİ makbuz
            // açılmaz -> sürüm kapısı yeni komutlar için aynen geçerli.
            if (($replay = $this->replayedCommand($room, $data)) !== null) {
                return $replay;
            }

            return $this->fail('Oyun durumu güncellendi; önce yeniden senkronize ol.', 409, [
                'reason' => 'stale-version', 'version' => $actual,
            ]);
        }

        return null;
    }
}

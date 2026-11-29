<?php

namespace App\Models;

use App\Services\FairDiceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class Room extends Model
{
    protected $fillable = [
        'code',
        'p1_token',
        'p1_user_id',
        'p1_name',
        'p1_rating',
        'p1_avatar',
        'p2_token',
        'p2_user_id',
        'p2_name',
        'p2_rating',
        'p2_avatar',
        'state',
        'messages',
        // Sohbet kapatma: hangi slot ('p1'/'p2') kapattiysa o; null = sohbet acik. Biri
        // kapatinca iki taraf da yazamaz; yalniz kapatan slot geri acabilir.
        'chat_off_by',
        'version',
        'status',
        'stake',
        'stakes',
        'bet_pct',
        'target',
        'targets',
        // Seviye seçici: arayanın kabul ettiği rakip RATING aralığı (null = sınır yok).
        'min_opp_rating',
        'max_opp_rating',
        'mode',
        // PUANSIZ arkadaş maçı: rating yok + PR kariyer/sıralamaya işlenmez (bkz RatingPolicy).
        'unrated',
        // BIREYSEL DUELLO: puansız (unrated) ÜSTÜNE eklenen bayrak. Bitince DuelService düello
        // galibiyeti yazar (rating'e dokunmadan). Normal arkadaş maçı duel=false.
        'duel',
        // KLASIK TAVLA: küp YOK + mars sabit 2 (backgammon-3 yok). Diğer tüm kurallar normal maçla aynı.
        'classic',
        'time_control',
        'clock_bank', // oyuncu basina ana sure (sn); turnuva turunun elle girilen suresi (NULL = mod varsayilani)
        'clock',
        'end_reason',
        'settled',
        'escrowed', // rezervasyon escrow: bu odanın stake'i coins_reserved'a rezerve edildi mi
        'p1_result',
        'p2_result',
        // Sunucu-otoriter zar (commit-reveal) — Faz 1. dice_seed GİZLİ (toClient'a girmez).
        'dice_seed',
        'dice_commit',
        'dice_client_seed',
        'dice_roll_index',
        'dice_rolls',
        // Sunucu-otoriter oyun durumu — Faz 2b.
        'server_state',
        'server_version',
        'server_winner',
        'server_match',
        'authoritative',
        // SUNUCU-OTORİTER BOT (PvB): bot=bu oda bir bot maçı (p2 = sunucu botu); bot_level=zorluk 1-10.
        'bot',
        'bot_level',
        // BAĞIMSIZ Faz 1: yalnız zar sunucudan (hamle/tahta legacy). authoritative'den AYRI.
        'dice_authority',
        'dice_consumed',
        // CANLI hamle önizlemesi (cosmetic): sıradaki oyuncunun oynadığı/geri aldığı adımlar ->
        // rakip adım adım animasyonla görür. Otorite DEĞİL (roll/move/update ayrı).
        'live',
        // RÖVANŞ: biten odada iki taraf da isterse sunucu ayni ayarlarla yeni oda acar.
        'rematch_p1',
        'rematch_p2',
        'rematch_code',
    ];

    /**
     * Benzersiz 6-haneli sayisal oda/mac kodu. Ardisik DEGIL (tahmin edilebilir kod ->
     * davet hijack riski). ASLA geri donusturulmez: hem rooms.code hem match_results.room_code'a
     * karsi benzersiz (eski oda budanip kod serbest kalsa bile gecmis maci cakistirmaz).
     */
    public static function newCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (static::where('code', $code)->exists()
            || MatchResult::where('room_code', $code)->exists());

        return $code;
    }

    /**
     * Kullanıcı ŞU AN OYNANAN bir % (bet_pct) bahisli maçta mı? %-maçlar escrow'suz (settle-time
     * modeli) olduğundan, bu maç sürerken coin harcaması (mağaza/turnuva) KİLİTLENİR -> kaybeden
     * bakiyesini eritip settle'ı eksik ödetemez.
     */
    public static function userInPctStakedPlaying(?int $uid): bool
    {
        if (! $uid) {
            return false;
        }

        return static::where('status', 'playing')
            ->where('bet_pct', '>', 0)
            ->where(function ($q) use ($uid) {
                $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid);
            })
            ->exists();
    }

    /**
     * %-bahis (bet_pct) maçlarında EMANET yok; ödeme maç sonunda `settle` ile yapılır. Kullanıcının
     * SONUÇLANMAMIŞ %-maçlarındaki bahis tutarı (pct_stake_snapshot) kilitli sayılır: harcanabilir
     * bakiyeden düşülür ki kaybeden, settle'dan önce coin'lerini harcayıp ödemeyi kalıcı 409'a
     * (kazanan hiç ödeme almaz) düşüremesin (denetim A-03). Oynanan maçlar + kazananı belli ama henüz
     * settle edilmemiş maçlar sayılır; kazananı belirsiz (no-contest) / 30 günden eski maçlar sayılmaz
     * (kalıcı kilit olmasın).
     */
    public static function pctLockedCoins(?int $uid): int
    {
        if (! $uid) {
            return 0;
        }
        $rooms = static::where('bet_pct', '>', 0)
            ->where('settled', false)
            ->whereIn('status', ['playing', 'finished'])
            ->where('updated_at', '>', now()->subDays(30))
            ->where(function ($q) use ($uid) {
                $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid);
            })
            ->get(['id', 'status', 'server_match', 'clock']);
        $sum = 0;
        foreach ($rooms as $r) {
            $sm = is_array($r->server_match) ? $r->server_match : [];
            if ($r->status === 'finished') {
                $decided = ! empty($sm['winner']) || ! empty(($r->clock['end']['winner'] ?? null));
                if (! $decided) {
                    continue;
                }
            }
            $snap = is_array($sm['pct_stake_snapshot'] ?? null) ? $sm['pct_stake_snapshot'] : [];
            $mine = max(0, (int) ($snap[(string) $uid] ?? 0));
            if ($mine <= 0) {
                continue;
            }
            // RİSKTEKİ tutar = min(kendi stake, rakip stake): %-bahiste transfer min(iki stake)'tir
            // (settle() ile BİREBİR). Kendi TAM stake'ini kilitlemek aşırı-rezerv -> asimetrik maçta
            // (zengin vs fakir) orantısız kilit; kullanıcı kaybetse bile en fazla min()'i öder.
            $oppStakes = [];
            foreach ($snap as $k => $v) {
                if ((string) $k !== (string) $uid) {
                    $oppStakes[] = max(0, (int) $v);
                }
            }
            $sum += $oppStakes ? min($mine, min($oppStakes)) : $mine;
        }

        return $sum;
    }

    /**
     * A money/ranked room reserves a user's single active-game slot, including matchmaking wait.
     * The caller must hold the user row lock when this is used for admission decisions.
     */
    public static function userHasActiveMoneyMatch(?int $uid, ?int $excludeRoomId = null): bool
    {
        if (! $uid) {
            return false;
        }

        $query = static::whereIn('status', ['mm_waiting', 'playing'])
            ->where(function ($q) use ($uid) {
                $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid);
            });
        if ($excludeRoomId !== null) {
            $query->whereKeyNot($excludeRoomId);
        }
        $query->where(function ($q) {
            // Only rooms with an actual economic stake reserve the single
            // money-game slot. A zero-stake ranked/friendly match must
            // remain available while another money match is active.
            $q->where('stake', '>', 0)
                ->orWhere('bet_pct', '>', 0);
            if (Schema::hasColumn('rooms', 'escrowed')) {
                $q->orWhere('escrowed', true);
            }
        });

        return $query->exists();
    }

    /**
     * Any OTHER live match (matchmaking-wait or playing) this user already sits in, regardless of
     * stake. Used to stop a rematch from opening a clock-running room against a player who has
     * wandered into another game while the offer was pending — otherwise the new room starts
     * 'playing', the absent player's clock drains, and they forfeit a match they never joined.
     * The caller must hold the user row lock when used for an admission decision.
     */
    public static function userHasOtherActiveMatch(?int $uid, ?int $excludeRoomId = null): bool
    {
        if (! $uid) {
            return false;
        }

        $query = static::whereIn('status', ['mm_waiting', 'playing'])
            ->where(function ($q) use ($uid) {
                $q->where('p1_user_id', $uid)->orWhere('p2_user_id', $uid);
            });
        if ($excludeRoomId !== null) {
            $query->whereKeyNot($excludeRoomId);
        }

        return $query->exists();
    }

    /**
     * Claim the user's single economic room slot. The unique user constraint is the
     * database serialization point; application pre-checks are only an optimization.
     */
    public static function claimActiveMoneySlot(int $userId, int $roomId): bool
    {
        if (! Schema::hasTable('active_money_match_claims')) {
            throw new ServiceUnavailableHttpException(
                null,
                'Money match claim storage is not ready.'
            );
        }
        $existingRoom = DB::table('active_money_match_claims')
            ->where('user_id', $userId)->value('room_id');
        if ($existingRoom !== null) {
            if ((int) $existingRoom === $roomId) {
                return true;
            }
            // BAYAT CLAIM: işaret ettiği oda artık aktif (mm_waiting/playing) para maçı değilse
            // slot fiilen boştur. settle()/release atlanarak biten (terk/timeout/no-contest) odalar
            // claim satırını sızdırıp kullanıcıyı sonsuza dek matchmaking'de 500'e sokuyordu
            // (rooms ile claims tablosu diverjansı). Bayatı temizle, yeni odayı claim et.
            $stillActive = static::whereKey($existingRoom)
                ->whereIn('status', ['mm_waiting', 'playing'])
                ->exists();
            if ($stillActive) {
                return false;
            }
            DB::table('active_money_match_claims')
                ->where('user_id', $userId)->where('room_id', $existingRoom)->delete();
        }
        try {
            DB::table('active_money_match_claims')->insert([
                'user_id' => $userId,
                'room_id' => $roomId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                return false;
            }
            throw $e;
        }
    }

    public static function releaseActiveMoneyClaims(int $roomId): void
    {
        DB::table('active_money_match_claims')->where('room_id', $roomId)->delete();
    }

    // "İki oyunda birden" HARD GARANTİ: kullanıcı için atomik maç koltuğu kilitle. user_id UNIQUE
    // -> ikinci bir maça INSERT veritabanı seviyesinde reddedilir. TRUE = koltuk bu kullanıcınındır
    // (bu oda), FALSE = zaten BAŞKA aktif maçta. active_money_match_claims ile AYNI self-healing:
    // işaret ettiği oda artık mm_waiting/playing değilse (terk/timeout/bitiş settle'sız) bayat
    // koltuk temizlenir -> kullanıcı sonsuza dek kilitli kalmaz. Tablo yoksa (migration beklemede)
    // TRUE döner (eski davranış; engelleme yapmaz -> deploy sırası güvenli).
    public static function claimMatchSeat(int $userId, int $roomId): bool
    {
        if ($userId <= 0 || ! Schema::hasTable('active_match_seats')) {
            return true;
        }
        $existing = DB::table('active_match_seats')->where('user_id', $userId)->value('room_id');
        if ($existing !== null) {
            if ((int) $existing === $roomId) {
                return true; // idempotent (aynı oda, ikinci çağrı / aynı maça iki slot)
            }
            $stillActive = static::whereKey($existing)
                ->whereIn('status', ['mm_waiting', 'playing'])
                ->exists();
            if ($stillActive) {
                return false; // gerçekten başka aktif maçta
            }
            DB::table('active_match_seats')
                ->where('user_id', $userId)->where('room_id', $existing)->delete();
        }
        try {
            DB::table('active_match_seats')->insert([
                'user_id' => $userId,
                'room_id' => $roomId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                return false; // eşzamanlı claim koltuğu kaptı (UNIQUE ihlali)
            }
            throw $e;
        }
    }

    // Bir odanın maç koltuklarını bırak (iki oyuncu). Maç bitince (settle) çağrılır; kaçırılan
    // yollar claimMatchSeat self-healing + room cascadeOnDelete ile kendiliğinden temizlenir.
    public static function releaseMatchSeats(int $roomId): void
    {
        if (Schema::hasTable('active_match_seats')) {
            DB::table('active_match_seats')->where('room_id', $roomId)->delete();
        }
    }

    // Tek kullanıcının bu odadaki koltuğunu bırak (p2 kapma yarışını kaybedince geri alma).
    public static function releaseUserMatchSeat(int $userId, int $roomId): void
    {
        if (Schema::hasTable('active_match_seats')) {
            DB::table('active_match_seats')
                ->where('user_id', $userId)->where('room_id', $roomId)->delete();
        }
    }

    /**
     * Terk edilmiş ÜCRETSİZ 'waiting' (friendly/özel) odaları siler: rakip HİÇ girmemiş
     * (p2_token null) + stake'siz (stake=0 && bet_pct=0 -> escrow/coin riski YOK) + $staleMin
     * dakikadır dokunulmamış (aktif bekleyen oda show heartbeat'iyle updated_at'i taze tutar;
     * yalnızca yaratanın da bıraktığı ölü odalar bayatlar). Ekonomik oda (stake/escrow) ASLA
     * silinmez. mm_waiting AYRI temizlenir (cleanupStale). Batch'li: tek dev DELETE yerine
     * $limit'lik turlar -> canlı DB'de uzun satır kilidi olmaz.
     *
     * @return int silinen oda sayısı
     */
    public static function reapAbandonedWaiting(int $staleMin = 15, int $limit = 500): int
    {
        $cutoff = now()->subMinutes(max(1, $staleMin));
        $deleted = 0;
        do {
            $n = static::query()
                ->where('status', 'waiting')
                ->whereNull('p2_token')   // rakip odaya hiç girmemiş
                ->where('stake', 0)       // ekonomik guard: stake'siz
                ->where('bet_pct', 0)     // ekonomik guard: yüzde-bahissiz -> escrow/coin yok
                ->where('updated_at', '<', $cutoff)
                ->limit($limit)
                ->delete();
            $deleted += $n;
        } while ($n === $limit);

        return $deleted;
    }

    /**
     * ADİL ZAR v2: sunucu tohumu + taahhüt (commit) oda OLUŞTURULURKEN üretilir — hiçbir oyuncu
     * tohumu gelmeden ÖNCE. Böylece sunucu kendi tohumunu oyuncu tohumlarına göre seçemez.
     * clientSeed "." (iki oyuncu parçası boş) başlar; oyuncular commit'i gördükten sonra katkı verir
     * (RoomController::contributeClientSeed). Tek paylaşılan nokta: tüm oda kurma yolları buradan geçer.
     */
    protected static function booted(): void
    {
        static::creating(function (Room $room) {
            if (empty($room->dice_seed)) {
                $dice = new FairDiceService;
                $room->dice_seed = $dice->newSeed();
                $room->dice_commit = $dice->commit($room->dice_seed);
                $room->dice_client_seed = FairDiceService::emptyV2ClientSeed();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'state' => 'array',
            'messages' => 'array',
            'targets' => 'array',
            'stakes' => 'array',
            'clock' => 'array',
            'dice_rolls' => 'array',
            'server_state' => 'array',
            'server_match' => 'array',
            'authoritative' => 'boolean',
            'dice_authority' => 'boolean',
            'bot' => 'boolean',
            'unrated' => 'boolean',
            'duel' => 'boolean',
            'classic' => 'boolean',
            'bot_level' => 'integer',
            'live' => 'array',
        ];
    }

    public function acceptsLegacyState(): bool
    {
        return ! $this->authoritative && ! $this->bot
            && (bool) config('game.legacy_state_allowed', false)
            && (int) $this->stake === 0 && (int) $this->bet_pct === 0
            && $this->mode === 'friendly' && $this->status === 'playing'
            && $this->server_match === null && $this->server_state === null;
    }

    /** v2 odada ilk zar atıldıysa (tohum dondu) clientSeed'i, aksi halde null. */
    public function frozenClientSeed(): ?string
    {
        $cs = (string) $this->dice_client_seed;
        if (empty($this->dice_rolls) || ! str_contains($cs, '.')) {
            return null;
        }

        return $cs;
    }

    public function hasVerifiedServerResult(): bool
    {
        $match = $this->server_match;

        return (bool) $this->authoritative && $this->status === 'finished'
            && is_array($match) && ($match['done'] ?? false) === true
            && in_array($match['winner'] ?? null, ['white', 'black'], true);
    }

    public function acceptsGameActions(): bool
    {
        return $this->status === 'playing' && ! ($this->server_match['done'] ?? false);
    }

    // Istemciye donen guvenli gorunum (token'lar gizli)
    public function toClient(): array
    {
        // Iki oyuncunun cerceve/premium/ulke gorunum alanlari NADIR degisir ama toClient HER donen
        // poll'da (saat calisirken 204 yok) cagrilir -> eskiden her poll'da User::whereIn (1 SELECT).
        // Kullanici basina 10sn onbellek: sicak poll'da 0 DB sorgusu. Alanlar gorunumlik (frame/premium/
        // ulke); <=10sn bayatlik kozmetik (premium/frame mac-ortasi nadiren degisir). Per-user anahtar ->
        // ayni oyuncu birden cok oda/izleyicide paylasir. Ham plan/plan_until istemciye GITMEZ.
        $uinfo = fn ($uid) => $uid
            ? Cache::remember("room_user:{$uid}", 10, function () use ($uid) {
                $u = User::find($uid, ['id', 'avatar_frame', 'plan', 'plan_until', 'country']);

                return $u ? ['frame' => $u->avatar_frame, 'country' => $u->country, 'premium' => $u->plan_active !== 'free'] : null;
            })
            : null;
        $u1 = $uinfo($this->p1_user_id);
        $u2 = $uinfo($this->p2_user_id);
        $clientServerMatch = $this->server_match;
        // OYNANAN POT: yüzde-bahis (bet_pct) maçta gerçek tutar = iki oyuncunun snapshot
        // bahsinin KÜÇÜĞÜ (küçük limit belirler; settle de min alır). Sabit-stake'te = stake.
        // Ham snapshot gizli kalır (altta siliniyor); yalnız bu türetilmiş sayı istemciye gider.
        $pot = (int) $this->stake;
        $snapshot = is_array($this->server_match['pct_stake_snapshot'] ?? null)
            ? array_map('intval', array_values($this->server_match['pct_stake_snapshot'])) : null;
        if ((int) $this->bet_pct > 0 && $snapshot && count($snapshot) >= 2) {
            $pot = max(0, min($snapshot));
        }
        if (is_array($clientServerMatch)) {
            unset($clientServerMatch['pct_stake_snapshot']);
        }

        return [
            'code' => $this->code,
            'p1_name' => $this->p1_name,
            'p1_rating' => $this->p1_rating,
            'p1_avatar' => $this->p1_avatar,
            'p1_frame' => $u1['frame'] ?? null,
            'p1_country' => $u1['country'] ?? null,
            'p1_premium' => (bool) ($u1['premium'] ?? false),
            // Oyun-içi/izleme: avatara tıklayınca herkese açık profili aç (misafirde null).
            'p1_user_id' => $this->p1_user_id,
            'p2_name' => $this->p2_name,
            'p2_rating' => $this->p2_rating,
            'p2_avatar' => $this->p2_avatar,
            'p2_frame' => $u2['frame'] ?? null,
            'p2_country' => $u2['country'] ?? null,
            'p2_premium' => (bool) ($u2['premium'] ?? false),
            'p2_user_id' => $this->p2_user_id,
            'state' => $this->state,
            'messages' => $this->messages ?? [],
            'chat_off_by' => $this->chat_off_by, // 'p1'/'p2' = sohbeti kapatan; null = acik
            'version' => $this->version,
            'status' => $this->status,
            'stake' => (int) $this->stake,
            'bet_pct' => (int) $this->bet_pct,
            'pot' => $pot, // oynanan gerçek tutar (yüzde maçta min snapshot, sabitte = stake)
            'target' => $this->target !== null ? (int) $this->target : null,
            'clock_bank' => $this->clock_bank !== null ? (int) $this->clock_bank : null, // ozel saat (sn)
            // Sunucu-otoriter mod (Faz 2c). false ise istemci eski akisi kullanir (degisiklik yok).
            'authoritative' => (bool) $this->authoritative,
            // SUNUCU-OTORİTER BOT: istemci bunu görünce yerel motoru kullanmaz; roll/move'u sunucuya
            // yollar, botun cevabı server_state'ten gelir. bot_level = zorluk (HUD + rating için).
            'bot' => (bool) $this->bot,
            'unrated' => (bool) $this->unrated, // puansız arkadaş maçı (HUD/sonuç notu)
            'duel' => (bool) $this->duel, // bireysel düello (HUD/sonuç rozeti)
            'classic' => (bool) $this->classic, // Klasik Tavla (küp yok + mars=2) — HUD/rozet/kural için
            'bot_level' => $this->bot_level !== null ? (int) $this->bot_level : null,
            'server_state' => $this->server_state, // otoriter tahta (yalniz authoritative iken dolu)
            'server_version' => (int) $this->server_version,
            'server_winner' => $this->server_winner,
            'server_match' => $clientServerMatch, // otoriter maç skoru {target,score,gameNo,done,winner}
            'dice_commit' => $this->dice_commit, // provably-fair taahhut (dice_seed GIZLI kalir)
            // BAĞIMSIZ Faz 1: bu odada zar sunucudan alınır (istemci serverRoll kullanır).
            'dice_authority' => (bool) $this->dice_authority,
            // Canlı hamle önizlemesi (cosmetic): {slot, steps, turn, seq}. Rakip adım adım animasyon.
            'live' => $this->live,
            // REVEAL: maç bitince (yalnız o zaman) tohumu ve el logunu aç -> iki taraf da
            // commit'i ve tüm zarları provably-fair doğrular. Oyun sürerken dice_seed GİZLİ.
            'dice_seed' => $this->hasVerifiedServerResult() ? $this->dice_seed : null,
            'dice_rolls' => $this->hasVerifiedServerResult() ? ($this->dice_rolls ?? []) : null,
            // clientSeed de REVEAL ile açılır: Zar Kontrol zarları (serverSeed+clientSeed+index)
            // yeniden üretip birebir doğrulayabilsin (maç sürerken gizli tutmaya gerek yok ama
            // tutarlılık için aynı kapıdan).
            'dice_client_seed' => $this->hasVerifiedServerResult() ? (string) $this->dice_client_seed : null,
            // ADİL ZAR v2: DONMUŞ clientSeed ("<p1>.<p2>") ilk zardan (açılış) itibaren HER İKİ tarayıcıya
            // gider. Gizli bir şey yok (serverSeed hâlâ gizli); amaç: sunucu "tohum zamanında gelmedi"
            // diye bir oyuncunun parçasını dışarıda bırakırsa o tarayıcı bunu MAÇ BİTMEDEN, açılışta görür
            // ve uyarır. Böylece sunucu parçalı/parçasız diziler arasında sessizce seçim yapamaz.
            'dice_client_seed_frozen' => $this->frozenClientSeed(),
            // Oda modu (ranked/friendly): rovans sonrasi istemci puanli/puansiz ayrimini korur.
            'mode' => $this->mode,
            // RÖVANŞ durumu: p1/p2 cevaplari (null|yes|no) + anlasma saglandiysa YENI oda kodu.
            // Kolonlar yoksa (migration kosmadi) hepsi null gelir -> istemci rovansi gostermez.
            'rematch' => [
                'p1' => $this->rematch_p1,
                'p2' => $this->rematch_p2,
                'code' => $this->rematch_code,
            ],
        ];
    }
}

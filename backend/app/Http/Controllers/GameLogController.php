<?php

namespace App\Http\Controllers;

use App\Models\GameLog;
use App\Models\MatchResult;
use App\Models\Room;
use App\Support\RoomAccess;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * OYNANAN TÜM maçların hamle+zar kaydını alır (denetim/replay). Oyun tarayıcıda çalıştığı
 * için kayıt istemciden gelir: her istemci KENDİ turlarını kendi slot kolonuna yazar
 * (p1_events/p2_events, her kolon tek yazar). Meta (isim/mod/uzunluk) ilk çağrıda set edilir;
 * online maçta oda bilgisiyle zenginleştirilir. Online slot ve sonuç server/oda yetkisiyle
 * belirlenir; pvb/local kayıtlar misafir uyumluluğu için istemci sonuçlarını kabul edebilir.
 *
 * Açık uç: throttle + boyut sınırlarıyla korunur (bkz. routes/api.php). Kimlik doğrulama
 * gerekmez (misafir pvb oynayabilir). Online kayıt için oda koltuğu hesap veya guest token ile
 * doğrulanır; client'ın gönderdiği slot/winner/score/status ekonomik sonuç sayılmaz.
 */
class GameLogController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'uid' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'slot' => ['required', Rule::in(['p1', 'p2'])],
            'mode' => ['required', Rule::in(['pvb', 'online', 'local'])],
            'token' => ['nullable', 'string', 'max:128'],
            'target' => ['required', 'integer', 'min:1', 'max:25'],
            'p1_name' => ['nullable', 'string', 'max:40'],
            'p2_name' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::in(['playing', 'finished'])],
            'winner' => ['nullable', Rule::in(['white', 'black'])],
            'score' => ['nullable', 'array'],
            'score.white' => ['nullable', 'integer', 'min:0', 'max:255'],
            'score.black' => ['nullable', 'integer', 'min:0', 'max:255'],
            'events' => ['present', 'array', 'max:4000'],
            'events.*.g' => ['required', 'integer', 'min:1', 'max:255'],
            'events.*.s' => ['required', 'integer', 'min:0', 'max:65535'],
            'events.*.p' => ['required', Rule::in(['W', 'B'])],
            'events.*.d' => ['nullable', 'string', 'max:16'],
            'events.*.m' => ['nullable', 'string', 'max:64'],
            'events.*.o' => ['nullable', 'integer', 'min:-16', 'max:16'], // aynı seq'te ikincil sıra
            'events.*.k' => ['nullable', Rule::in(['cube', 'end'])],       // kup / oyun sonu
        ]);

        $uid = $data['uid'];

        // Meta yalnız ilk oluşturmada yazılır (idempotent). Yarışta unique kısıtı korur.
        $meta = [
            'mode' => $data['mode'],
            'target' => $data['target'],
            'p1_name' => $data['p1_name'] ?? null,
            'p2_name' => $data['p2_name'] ?? null,
        ];

        // Online kayıtlar yalnızca ilgili odanın yetkili oyuncusundan kabul edilir.
        // Slot ve sonuç metadatası client'tan gelmez; oda/server state'inden türetilir.
        // A-10: kayıt bir ODAYA aitse istemcinin bildirdiği `mode`'a bakılmaz. Eskiden mode=pvb/local
        // gönderilince oda yetkisi atlanıyor; kimliksiz biri canlı maçın olaylarını, kazananını ve skorunu
        // (replay, .mat, şans analizi) ezebiliyordu. (Odası artık olmayan eski kayıtlarda davranış
        // aynı kalır: istemcinin kuyruğa aldığı gecikmeli yüklemeler kaybolmasın.)
        $room = Room::where('code', $uid)->first();
        if ($room) {
            $data['mode'] = 'online';
            $meta['mode'] = 'online';
        }
        if ($data['mode'] === 'online') {
            if ($room) {
                $actor = $request->user('sanctum');
                $guestToken = (string) ($data['token'] ?? $request->header('X-Room-Token', ''));
                $authorizedSlot = RoomAccess::slot($room, $actor, $guestToken);
                if ($authorizedSlot === null) {
                    return response()->json(['message' => 'Bu maç kaydına yazma yetkiniz yok'], 403);
                }
                $data['slot'] = $authorizedSlot;
                $meta['p1_name'] = $room->p1_name ?: null;
                $meta['p2_name'] = $room->p2_name ?: null;
                $meta['p1_user_id'] = $room->p1_user_id;
                $meta['p2_user_id'] = $room->p2_user_id;
            }
        }

        try {
            $log = GameLog::firstOrCreate(['uid' => $uid], $meta);
        } catch (QueryException $e) {
            // Eşzamanlı oluşturma yarışı: kayıt oluştu, tekrar oku.
            $log = GameLog::where('uid', $uid)->firstOrFail();
        }

        // Yalnız bu istemcinin slot kolonunu yaz (tek yazar -> güvenli üzerine yazma).
        $col = $data['slot'] === 'p1' ? 'p1_events' : 'p2_events';
        $log->{$col} = $data['events'];

        // Online sonuç client payload'ından okunmaz. Yalnız doğrulanmış server_match
        // tamamlandıysa replay metadata'sına yansıtılır; pvb/local kayıtları geriye dönük
        // olarak kendi yerel sonuçlarını yazmaya devam edebilir.
        if ($data['mode'] === 'online') {
            $match = $room?->server_match;
            if ($room && $room->hasVerifiedServerResult()) {
                $log->status = 'finished';
                $log->winner = $match['winner'];
                if (is_array($match['score'] ?? null)) {
                    $log->score = $match['score'];
                }
            }
        } else {
            if (($data['status'] ?? null) === 'finished') {
                $log->status = 'finished';
            }
            if (! empty($data['winner'])) {
                $log->winner = $data['winner'];
            }
            if (! empty($data['score'])) {
                $log->score = $data['score'];
            }
        }

        $log->save();

        return response()->json(['ok' => true]);
    }

    /**
     * KANONİK XG .mat: bu maçın (uid) TEK OTORİTER kaynaktan (merged game_logs -> MatFromLog)
     * üretilmiş .mat metni. Client "Dışa Aktar" bunu indirir -> AYNI maç DAİMA AYNI .mat
     * (deterministik: stabil matchId=uid + created_at, iki oyuncunun küpü birleşik, kanonik zar).
     * Kayıt yoksa (henüz flush edilmemiş) 404 -> client yerel buildMatXg'e düşer.
     */
    public function mat(Request $request, string $uid)
    {
        $log = GameLog::where('uid', $uid)->first();
        if (! $log) {
            return response()->json(['message' => 'Kayıt bulunamadı'], 404);
        }

        // Online replay mevcut oda ile eşleşiyorsa yalnızca katılımcı/guest room token
        // export edebilsin. PvB/local ve arşivlenmiş (artık odası olmayan) eski kayıtlar
        // geriye dönük export sözleşmesini korur.
        // A-10: oda varsa kaydın (istemcinin ilk yazdığı) mode'una bakılmadan yetki zorunlu.
        $room = Room::where('code', $uid)->first();
        if ($log->mode === 'online' || $room) {
            if ($room) {
                $actor = $request->user('sanctum');
                $guestToken = (string) ($request->header('X-Room-Token') ?? '');
                if (RoomAccess::slot($room, $actor, $guestToken) === null) {
                    return response()->json(['message' => 'Bu maç kaydını dışa aktarma yetkiniz yok'], 403);
                }
            }
        }

        // YARIM KAYIT KORUMASI: online maçta bir oyuncunun istemcisi kendi turlarını hiç
        // yükleyemediyse (tek-yazar kolon boş kaldı) birleşik .mat'te o rengin sütunu BOMBOŞ
        // olur -> XG geçersiz sayar. Böyle yarım kaydı KANONİK diye sunmak yerine 404 ver;
        // istemci maçın tamamını gördüğü YEREL yedeğe düşsün (iki oyuncu da TAM .mat alır).
        if ($log->mode === 'online') {
            $w = 0;
            $b = 0;
            foreach ($log->mergedTurns() as $t) {
                if (($t['k'] ?? null) === 'end') {
                    continue; // sonuç satırı tek renkli sayılmaz
                }
                if (($t['p'] ?? '') === 'W') {
                    $w++;
                } elseif (($t['p'] ?? '') === 'B') {
                    $b++;
                }
            }
            if (($w === 0) !== ($b === 0)) { // tam biri 0, diğeri > 0 -> yarım kayıt
                // BOT maçında bot turlarını hiçbir istemci yüklemez -> kayıt HER ZAMAN yarım ve
                // istemci yerel buildMatXg'e düşüyordu (XG "invalid moves", room 117939). Sunucu
                // hamle kaydı (match_moves -> MatchResult::matText, Maç Analizleri ile aynı) varsa onu ver.
                $mr = MatchResult::where('room_code', $uid)->latest('id')->first();
                $mat = $mr ? rescue(fn () => $mr->matText(), '', false) : '';
                if (trim($mat) !== '') {
                    return response()->json(['mat' => $mat, 'filename' => $mr->matFilename()]);
                }

                return response()->json(['message' => 'Kayıt eksik'], 404);
            }
        }

        // matText, sonuçsuz bir ARA oyun bulursa (previousGame.result=null) BOZUK .mat sunmak yerine
        // RuntimeException fırlatır (bkz. MatSerializer). Kanonik kaynak bunu üretemiyorsa 422 ver;
        // istemci yerel yedeğe düşer (o da imkânsız değer yazmaz -> kullanıcı sessiz bozuk dosya almaz).
        try {
            $mat = $log->matText();
        } catch (\RuntimeException $e) {
            Log::warning('Canonical MAT export rejected inconsistent game log', [
                'uid' => $uid,
                'log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Kayıt tutarsız.'], 422);
        }

        return response()->json([
            'mat' => $mat,
            'filename' => $log->matFilename(),
        ]);
    }
}

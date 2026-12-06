<?php

namespace App\Jobs;

use App\Models\GameLog;
use App\Models\MatchResult;
use App\Services\GnuBg\GnuBgClient;
use App\Support\MatBuilder;
use App\Support\MatFromLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tavlai Luck V1 (KALICI): online maçın NATIVE gnubg luck'ını ARKA PLANDA (queue) hesaplar. Her
 * istemci KENDİ kısmi matchLog'unu gönderir (rakip hamleleri eksik olabilir) -> tek istemci .mat'i
 * güvenilmez ("biri 0" bug'ı). ÇÖZÜM: İKİ oyuncunun stored logunu BİRLEŞTİR (MatBuilder — her
 * oyuncunun KENDİ renginin hamleleri kendi logunda TAM) -> TAM .mat -> gnubg iki oyuncuya da GERÇEK
 * luck verir. Sonuç luck_mwc/emg (MWC% = display). Yalnız İKİ oyuncu da raporlayınca çalışır
 * (rakip yoksa döner; rakip raporlayınca job yeniden tetiklenir + iki satırı da yazar).
 */
class AnalyzeMatchLuckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 200;

    /** Motor-otoriter maçta motor heavy tabanları (null = gnubg). */
    private ?array $motorBases = null;

    public function __construct(public int $matchResultId) {}

    /** Aynı match_result luck analizinin iki worker'da paralel çalışmasını engelle. */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('match-luck:'.$this->matchResultId))
                ->expireAfter(360)
                ->dontRelease(),
        ];
    }

    public function handle(GnuBgClient $gnubg): void
    {
        // KALICI ÇÖZÜM ("queue'da habire başarısız iş" derdi): Şans (luck) analizi KRİTİK DEĞİL
        // (bozuk/eksik-sonuçlu log, gnubg down, .mat export durması, vb.). Bu iş ASLA failed_jobs'a
        // düşmemeli. Her Throwable'ı BURADA yut -> satırı "kullanılamaz" işaretle (tekrar kuyruğa
        // girse bile aynı hatayı üretmez) -> sessizce çık. Böylece failed-job alarmı luck yüzünden
        // bir daha çalmaz. (PR işi = AnalyzeMatchPrJob ayrıdır; onun retry'ı korunur.)
        try {
            $this->run($gnubg);
        } catch (\Throwable $e) {
            try {
                $mr = MatchResult::find($this->matchResultId);
                if ($mr) {
                    $this->markUnavailable($mr, 'exception:'.class_basename($e));
                }
            } catch (\Throwable) {
                // markUnavailable bile patlarsa (DB down) yut: yine de failed_jobs'a düşme.
            }
            Log::warning('AnalyzeMatchLuckJob bastırıldı (failed_jobs önlendi)', [
                'id' => $this->matchResultId,
                'err' => $e->getMessage(),
            ]);
        }
    }

    private function run(GnuBgClient $gnubg): void
    {
        if (! Schema::hasColumn('match_results', 'luck_mwc')) {
            return; // migration yoksa sessiz geç
        }
        $mr = MatchResult::find($this->matchResultId);
        if (! $mr) {
            return;
        }
        // Motor-otoriter maç: şans da YENİ MOTORDAN (aynı /matchluck sözleşmesi), gnubg'ye düşmez.
        $this->motorBases = $mr->motorAuthoritative() ? ($gnubg->motorHeavyBases() ?: null) : null;
        // Bozuk tarihsel loglar tekrar kuyruğa alınsa bile aynı hatayı üretmesin.
        if ($mr->luck_method === 'TAVLAI_LUCK_UNAVAILABLE') {
            return;
        }
        // ADIM 4 (HAKEM=gnubg): pvb (room_code YOK) -> tek log iki rengi de içerir; doğrudan .mat kur.
        if (empty($mr->room_code)) {
            $this->handlePvb($gnubg, $mr);

            return;
        }
        // LOG'SUZ SATIR (ForfeitLoss / MatchBackstop yedek): kendi client log'u yok ama hamleler
        // SUNUCUDA (match_moves). Rengi rakip satırından türet (analysisHc), .mat'i SUNUCUDAN kur,
        // self+opp şansını bu satıra self-contained yaz. Böylece rapor göndermeyen kaybeden de şans alır.
        if (empty($mr->log) && \App\Models\MatchMove::existsForRoom($mr->room_code)) {
            $hc = $mr->analysisHc();
            if (in_array($hc, ['white', 'black'], true)) {
                $mat = \App\Models\MatchMove::buildMat($mr->room_code, [
                    'matchLength' => max(1, (int) ($mr->match_length ?? 1)),
                    'whiteName' => 'White', 'blackName' => 'Black',
                ]);
                if (trim($mat) !== '') {
                    $this->writeLuckFromMat($gnubg, $mr, $hc, $mat);

                    return;
                }
            }
        }
        $oppRow = MatchResult::where('room_code', $mr->room_code)
            ->where('user_id', '!=', $mr->user_id)->latest('id')->first();
        if (! $oppRow) {
            // RAKİP HİÇ RAPORLAMADI (sekme kapandı/ağ) -> match_results birleştirmesi yapılamaz.
            // KÖK ÇÖZÜM: şansı game_logs'tan hesapla — hamleler maç boyunca CANLI (p1_events[beyaz]
            // + p2_events[siyah]) sunucuya yazılır, maç-sonu raporuna BAĞIMLI DEĞİLDİR. Böylece
            // rakip raporlamasa bile İKİ oyuncunun da şansı (self + opponent) hesaplanır ve
            // raporlayanın satırına self-contained yazılır (luck_* + opponent_luck_*).
            $this->handleOnlineFromGameLog($gnubg, $mr);

            return;
        }
        // DEDUP: iki oyuncu da aynı anda raporlarsa her iki job da tam gnubg analizini çalıştırır
        // (pahalı, çift). İki satır da ZATEN yazılıysa atla -> tek queue worker sıralı işlediği için
        // ikinci job bunu görür, çift analiz olmaz. (Yazımlar idempotent olduğundan yarış zararsız.)
        if ($mr->luck_mwc !== null && $oppRow->luck_mwc !== null) {
            return;
        }

        $mine = json_decode((string) $mr->log, true);
        $theirs = json_decode((string) $oppRow->log, true);
        if (! is_array($mine) || ! is_array($theirs)) {
            return;
        }
        $myHc = $mine['hc'] ?? null;
        $theirHc = $theirs['hc'] ?? null;
        if (! in_array($myHc, ['white', 'black'], true) || ! in_array($theirHc, ['white', 'black'], true) || $myHc === $theirHc) {
            return; // renkler belirsiz/aynı -> güvenli çık
        }

        // Beyaz-logu ve siyah-logu belirle (her oyuncunun KENDİ renginin hamleleri kendi logunda tam).
        [$whiteLog, $blackLog] = $myHc === 'white'
            ? [$mine['log'] ?? [], $theirs['log'] ?? []]
            : [$theirs['log'] ?? [], $mine['log'] ?? []];
        [$whiteRow, $blackRow] = $myHc === 'white' ? [$mr, $oppRow] : [$oppRow, $mr];

        $merged = MatBuilder::mergeLogs(is_array($whiteLog) ? $whiteLog : [], is_array($blackLog) ? $blackLog : []);
        if (count($merged) < 2) {
            return;
        }
        $matchLen = max(1, (int) ($mr->match_length ?? 1));
        try {
            // SUNUCU-OTORİTER kaynak (yeni maçlar): match_moves varsa .mat ORADAN (istemci logu YOK).
            $mat = \App\Models\MatchMove::existsForRoom($mr->room_code)
                ? \App\Models\MatchMove::buildMat($mr->room_code, ['matchLength' => $matchLen, 'whiteName' => 'White', 'blackName' => 'Black'])
                : MatBuilder::build($merged, $matchLen, 'White', 'Black');
        } catch (\RuntimeException $e) {
            $this->markUnavailable($mr, 'merged');

            return;
        }

        $res = $gnubg->matchluck($mat, false, $this->motorBases);
        $luck = is_array($res) ? ($res['luck'] ?? null) : null;
        if (! is_array($luck) || ! isset($luck['p0'], $luck['p1'])) {
            Log::warning('gnubg luck (merged): parse yok', ['id' => $mr->id, 'mat_len' => strlen($mat)]);

            return;
        }
        $white = $luck['p0']; // .mat sol sütun = white
        $black = $luck['p1'];

        // emg TAM 0 = hesaplanamadı (birleştirilmiş .mat'te bile eksikse ciddi) -> yazma + logla.
        $suspicious = fn ($l) => ! isset($l['emg_total']) || abs((float) $l['emg_total']) < 1e-9;
        if ($suspicious($white) || $suspicious($black)) {
            Log::warning('gnubg luck (merged) ŞÜPHELİ 0 — birleştirmeye rağmen eksik', [
                'id' => $mr->id, 'p0' => $white, 'p1' => $black,
                'merged_count' => count($merged), 'mat_head' => substr($mat, 0, 1800),
                'stats' => substr((string) ($res['statistics_match'] ?? ''), 0, 1200),
            ]);
        }

        // Birleştirilmiş .mat AUTHORITATIVE (tam) -> iki satırı da (yalnız gerçek değerle) yaz/ez.
        // SELF (write) + RAKİP (writeOpponent) İKİSİNİ de yaz: matchGnubgPr ucu rakip şansını satırın KENDİ
        // opponent_luck_mwc kolonundan okur (kardeş satırdan DEĞİL). Cross-fill yoksa İKİ oyuncu da
        // raporlayınca (merged path) opp NULL kalır -> sonuç ekranı şansı "—" gösterir. Tek-raporlu
        // writeLuckFromMat/handlePvb zaten writeOpponent yapar; merged yol bunu atlıyordu (kök neden).
        if (! $suspicious($white)) {
            $this->write($whiteRow->id, $white);
            if (! $suspicious($black)) {
                $this->writeOpponent($whiteRow->id, $black); // beyaz satırın rakibi = siyah şansı
            }
        }
        if (! $suspicious($black)) {
            $this->write($blackRow->id, $black);
            if (! $suspicious($white)) {
                $this->writeOpponent($blackRow->id, $white); // siyah satırın rakibi = beyaz şansı
            }
        }

        Log::info('gnubg luck V1 (merged)', [
            'room' => $mr->room_code, 'merged' => count($merged),
            'white_mwc' => $white['mwc_total'] ?? null, 'black_mwc' => $black['mwc_total'] ?? null,
        ]);
    }

    /**
     * pvb (AI) maçı: tek log İKİ rengin de hamlelerini içerir (insan + bot recordPR'a yazar) ->
     * doğrudan .mat kur (matText ile aynı yol), gnubg matchluck ile p0(beyaz)+p1(siyah) native luck.
     * İnsanın luck_mwc'si + botun opponent_luck_mwc'si yazılır -> sonuç ekranı + Maç Analizleri gnubg şans.
     */
    private function handlePvb(GnuBgClient $gnubg, MatchResult $mr): void
    {
        if ($mr->luck_mwc !== null && ($mr->opponent_luck_mwc ?? null) !== null) {
            return; // zaten dolu (idempotent)
        }
        $decoded = json_decode((string) $mr->log, true);
        if (! is_array($decoded)) {
            return;
        }
        $hc = $decoded['hc'] ?? 'white';
        $log = is_array($decoded['log'] ?? null) ? $decoded['log'] : [];
        if (count($log) < 2) {
            return;
        }
        $matchLen = max(1, (int) ($mr->match_length ?? 1));
        try {
            $mat = MatBuilder::build($log, $matchLen, 'White', 'Black');
        } catch (\RuntimeException $e) {
            $this->markUnavailable($mr, 'pvb');

            return;
        }
        if ($mat === '') {
            return;
        }
        $res = $gnubg->matchluck($mat, false, $this->motorBases);
        $luck = is_array($res) ? ($res['luck'] ?? null) : null;
        if (! is_array($luck) || ! isset($luck['p0'], $luck['p1'])) {
            Log::warning('gnubg luck (pvb): parse yok', ['id' => $mr->id, 'mat_len' => strlen($mat)]);

            return;
        }
        // .mat sol sütun = white (p0). pvb'de insan genelde beyaz; yine de hc'ye göre self/opp ata.
        [$selfLuck, $oppLuck] = $hc === 'black' ? [$luck['p1'], $luck['p0']] : [$luck['p0'], $luck['p1']];
        $suspicious = fn ($l) => ! is_array($l) || ! isset($l['emg_total']) || abs((float) $l['emg_total']) < 1e-9;
        if (! $suspicious($selfLuck)) {
            $this->write($mr->id, $selfLuck); // insanın gnubg luck_mwc'si
        }
        if (! $suspicious($oppLuck) && Schema::hasColumn('match_results', 'opponent_luck_mwc') && isset($oppLuck['mwc_total'])) {
            $oppUpd = ['opponent_luck_mwc' => round((float) $oppLuck['mwc_total'], 3)];
            if (Schema::hasColumn('match_results', 'opponent_luck_emg') && isset($oppLuck['emg_total'])) {
                $oppUpd['opponent_luck_emg'] = round((float) $oppLuck['emg_total'], 4);
            }
            if (Schema::hasColumn('match_results', 'opponent_luck_jokers') && isset($oppLuck['jokers'])) {
                $oppUpd['opponent_luck_jokers'] = (int) $oppLuck['jokers'];
            }
            MatchResult::where('id', $mr->id)->update($oppUpd);
        }
        Log::info('gnubg luck V1 (pvb)', ['id' => $mr->id, 'self_mwc' => $selfLuck['mwc_total'] ?? null, 'opp_mwc' => $oppLuck['mwc_total'] ?? null]);
    }

    /**
     * ONLINE + rakip raporlamadı: şansı game_logs'tan (canlı, iki oyuncunun hamleleri) hesapla.
     * game_logs.uid = ONLINE maçta oda kodu (=room_code). p1_events=beyaz, p2_events=siyah (slot
     * konvansiyonu). MatFromLog::buildFromEvents TAM .mat kurar -> gnubg matchluck p0(beyaz)/p1(siyah).
     * Raporlayanın (mr) rengine göre self/opp ayrılır ve mr satırına self-contained yazılır:
     * luck_* (self) + opponent_luck_* (rakip). Böylece rakip satırı OLMASA da Maç Özeti iki oyuncuyu
     * da gösterir. (Kolonlar 2026_09_11 + 2026_09_17 migrasyonlarında mevcut.)
     */
    private function handleOnlineFromGameLog(GnuBgClient $gnubg, MatchResult $mr): void
    {
        // Raporlayanın rengi (hc) kendi logundan gelir; yoksa renk belirlenemez -> çık.
        $decoded = json_decode((string) $mr->log, true);
        $hc = is_array($decoded) ? ($decoded['hc'] ?? null) : null;
        if (! in_array($hc, ['white', 'black'], true)) {
            return;
        }
        // SUNUCU-OTORİTER: match_moves varsa .mat TAM -> game_logs (istemci-toplanır) GEREKMEZ.
        if (\App\Models\MatchMove::existsForRoom($mr->room_code)) {
            $mat = \App\Models\MatchMove::buildMat($mr->room_code, [
                'matchLength' => max(1, (int) ($mr->match_length ?? 1)), 'whiteName' => 'White', 'blackName' => 'Black',
            ]);
            if (trim($mat) !== '') {
                $this->writeLuckFromMat($gnubg, $mr, $hc, $mat);

                return;
            }
        }
        $gl = GameLog::where('uid', $mr->room_code)->first();
        if (! $gl) {
            return; // canlı hamle kaydı yok (eski maç / hiç yazılmamış) -> çık
        }
        $p1 = is_array($gl->p1_events) ? $gl->p1_events : []; // beyaz
        $p2 = is_array($gl->p2_events) ? $gl->p2_events : []; // siyah
        if (count($p1) + count($p2) < 2) {
            return;
        }
        // BOZUK/EKSİK TARİHSEL KAYIT KARANTİNASI: game_logs TEK TARAFLI ise (bir renk için HİÇBİR
        // olay yok — ör. eski seq-reset fantom oyunları, rakip slotunun hiç yazılmadığı kayıtlar)
        // İKİ oyunculu luck hesaplanamaz. gnubg 'gnubg' lehçesinde sonuçsuz ara oyunu TOLERE ettiği
        // için (540caa32) bu bozuk girdi bile "geçerli görünen" bir .mat üretir; gnubg'yi boşuna
        // çağırıp null bırakmak (kayıt kuyruğa tekrar girince aynı hatayı üretir) yerine kaydı
        // karantinaya al. Meşru maçlarda İKİ renk de olay yazar (bitiren hamle 'end' olarak gelse
        // bile o renk mevcuttur; rakip raporlamasa da hamleleri diğer slota reconstruct edilir)
        // -> bu durumlar ETKİLENMEZ. NOT: olay TÜRÜ (hamle/end/cube) DEĞİL, rengin VARLIĞI kriterdir.
        $hasColor = function (string $color) use ($p1, $p2): bool {
            foreach (array_merge($p1, $p2) as $e) {
                if (($e['p'] ?? null) === $color) {
                    return true;
                }
            }

            return false;
        };
        if (! $hasColor('W') || ! $hasColor('B')) {
            $this->markUnavailable($mr, 'game_logs:one-sided');

            return;
        }
        $matchLen = max(1, (int) ($mr->match_length ?? 1));
        try {
            // KÖK FIX (cli/queue 500 "MAT export durduruldu ... sonuçsuz"): bu yol GNUBG-NATIVE luck
            // (Tavlai Luck V1) kaynağıdır -> 'gnubg' lehçesi kullanılmalı. 'xg' (varsayılan) sonuçsuz
            // ARA oyunda LOUD fail eder (yalnız XG indirme sözleşmesi için); gnubg lehçesi bunu TOLERE
            // eder (bitiren-hamle analiz logunda atlanmış olabilir) VE gnubg'nin beklediği native formattır.
            $mat = MatFromLog::buildFromEvents($p1, $p2, [
                'whiteName' => 'White', 'blackName' => 'Black', 'matchLength' => $matchLen,
                'dialect' => 'gnubg',
            ]);
        } catch (\RuntimeException $e) {
            $this->markUnavailable($mr, 'game_logs');

            return;
        }
        $this->writeLuckFromMat($gnubg, $mr, $hc, $mat);
    }

    /**
     * .mat'i gnubg matchluck ile skorla + self/opp şansını raporlayanın satırına self-contained yaz.
     * SUNUCU-OTORİTER (match_moves) ve game_logs fallback yolları ORTAK kullanır (tek kaynak).
     */
    private function writeLuckFromMat(GnuBgClient $gnubg, MatchResult $mr, ?string $hc, string $mat): void
    {
        if ($mat === '' || ! in_array($hc, ['white', 'black'], true)) {
            return;
        }
        $res = $gnubg->matchluck($mat, false, $this->motorBases);
        $luck = is_array($res) ? ($res['luck'] ?? null) : null;
        if (! is_array($luck) || ! isset($luck['p0'], $luck['p1'])) {
            Log::warning('gnubg luck: parse yok', ['id' => $mr->id, 'room' => $mr->room_code, 'mat_len' => strlen($mat)]);

            return;
        }
        $white = $luck['p0'];
        $black = $luck['p1'];
        $suspicious = fn ($l) => ! is_array($l) || ! isset($l['emg_total']) || abs((float) $l['emg_total']) < 1e-9;
        if ($suspicious($white) || $suspicious($black)) {
            Log::warning('gnubg luck ŞÜPHELİ 0', ['id' => $mr->id, 'room' => $mr->room_code]);

            return;
        }
        // Raporlayanın rengine göre self/opp ata; mr satırına self-contained yaz.
        [$selfLuck, $oppLuck] = $hc === 'white' ? [$white, $black] : [$black, $white];
        $this->write($mr->id, $selfLuck);
        $this->writeOpponent($mr->id, $oppLuck);
        // SUNUCU İKİ OYUNCUYU DA YAZAR (kullanıcı direktifi): .mat her iki rengin TAM hamlesini içerir ->
        // white+black luck İKİSİ DE otoriter hesaplandı. KARDEŞ satırı (aynı oda, diğer oyuncu) da doldur
        // ki hangi istemci ne zaman raporlarsa raporlasın İKİ satır da dolu olsun ("bir satır boş" yarışı
        // biter). Kardeşin self'i = BİZİM opp rengimiz; kardeşin opponent'ı = BİZİM self. Yazımlar
        // idempotent (update) -> iki job da koşsa zararsız. mr'nin kendi satırı ustte zaten yazildi.
        if (! empty($mr->room_code)) {
            $sibling = MatchResult::where('room_code', $mr->room_code)
                ->where('user_id', '!=', $mr->user_id)
                ->latest('id')->first();
            if ($sibling) {
                $this->write($sibling->id, $oppLuck);          // kardeşin KENDİ şansı (diğer renk)
                $this->writeOpponent($sibling->id, $selfLuck);  // kardeşin rakibi = bu satır
            }
        }
        Log::info('gnubg luck V1', [
            'room' => $mr->room_code, 'hc' => $hc,
            'self_mwc' => $selfLuck['mwc_total'] ?? null, 'opp_mwc' => $oppLuck['mwc_total'] ?? null,
        ]);
    }

    /** Rakip şansını (opponent_luck_*) satıra yaz — yalnız var olan kolonlara (fillable gerekmez). */
    private function writeOpponent(int $rowId, array $luck): void
    {
        $upd = [];
        if (Schema::hasColumn('match_results', 'opponent_luck_mwc') && isset($luck['mwc_total'])) {
            $upd['opponent_luck_mwc'] = round((float) $luck['mwc_total'], 3);
        }
        if (Schema::hasColumn('match_results', 'opponent_luck_emg') && isset($luck['emg_total'])) {
            $upd['opponent_luck_emg'] = round((float) $luck['emg_total'], 4);
        }
        if (Schema::hasColumn('match_results', 'opponent_luck_jokers') && isset($luck['jokers'])) {
            $upd['opponent_luck_jokers'] = (int) $luck['jokers'];
        }
        if ($upd) {
            MatchResult::where('id', $rowId)->update($upd);
        }
    }

    /** Bozuk tarihsel MAT kaydını karantinaya al; queue retry aynı kaydı tekrar patlatmasın. */
    private function markUnavailable(MatchResult $mr, string $source): void
    {
        MatchResult::whereKey($mr->id)->update(['luck_method' => 'TAVLAI_LUCK_UNAVAILABLE']);
        Log::warning('gnubg luck skipped: malformed historical log', [
            'id' => $mr->id,
            'room' => $mr->room_code,
            'source' => $source,
        ]);
    }

    /** Query-builder update (fillable gerekmez); yalnız var olan kolonlara yaz. */
    private function write(int $rowId, array $luck): void
    {
        $upd = ['luck_method' => 'TAVLAI_LUCK_V1'];
        if (isset($luck['mwc_total'])) {
            $upd['luck_mwc'] = round((float) $luck['mwc_total'], 3);
        }
        if (isset($luck['emg_total'])) {
            $upd['luck_emg'] = round((float) $luck['emg_total'], 4);
        }
        // Joker sayısı (gnubg service güncelse gelir; kolon+veri varsa yaz).
        if (Schema::hasColumn('match_results', 'luck_jokers') && isset($luck['jokers'])) {
            $upd['luck_jokers'] = (int) $luck['jokers'];
        }
        MatchResult::where('id', $rowId)->update($upd);
    }
}

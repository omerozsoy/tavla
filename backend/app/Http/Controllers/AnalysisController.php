<?php

namespace App\Http\Controllers;

use App\Services\GnuBg\GnuBgClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pozisyon Analizi ekranı (frontend PositionAnalyzer) için GNU Backgammon motoru.
 *
 * Tarayıcıdaki wildbg sinir ağına EK olarak, kullanıcı "GNU" motorunu seçince bu uç çağrılır:
 * yapısal konumu gnubg servisine gönderir, gnubg'nin hint/evaluate sonucunu frontend'in beklediği
 * ORTAK biçime çevirir (probs = 6'lı DIŞLAYAN [wn,wg,wb,ln,lg,lb]; wildbg ile birebir aynı ki
 * mevcut kazanma%/gammon/bg + küp gösterimi ikisinde de aynı çalışsın).
 *
 * gnubg 5'li KÜMÜLATIF (win, winGammon, winBackgammon, loseGammon, loseBackgammon) verir;
 * probs6() bunu dışlayan 6'lıya çevirir (loseAny = 1 - win).
 */
class AnalysisController extends Controller
{
    public function __construct(private GnuBgClient $gnubg) {}

    public function position(Request $request): JsonResponse
    {
        $data = $request->validate([
            'points' => 'required|array|size:24',
            'points.*' => 'required|integer|min:-15|max:15',
            'bar' => 'array',
            'bar.white' => 'integer|min:0|max:15',
            'bar.black' => 'integer|min:0|max:15',
            'turn' => 'required|in:white,black',
            'dice' => 'array',
            'dice.*' => 'integer|min:1|max:6',
            'cube' => 'array',
            'cube.value' => 'integer',
            'cube.owner' => 'nullable|in:white,black',
            'score' => 'array',
            'score.white' => 'integer|min:0',
            'score.black' => 'integer|min:0',
            'matchLength' => 'integer|min:0|max:99',
            'plies' => 'integer|min:0|max:3',
        ]);

        // Yalnız geçerli zarlar (1-6). İki zar -> hamle analizi; aksi -> pozisyon/küp analizi.
        $dice = array_values(array_filter(
            array_map('intval', $data['dice'] ?? []),
            fn ($d) => $d >= 1 && $d <= 6,
        ));

        $structured = [
            'points' => array_map('intval', $data['points']),
            'bar' => $data['bar'] ?? ['white' => 0, 'black' => 0],
            'turn' => $data['turn'],
            'dice' => $dice,
            'matchLength' => (int) ($data['matchLength'] ?? 0),
            'plies' => (int) ($data['plies'] ?? 2),
        ];
        if (! empty($data['cube'])) {
            $structured['cube'] = $data['cube'];
        }
        if (! empty($data['score'])) {
            $structured['score'] = $data['score'];
        }

        $res = $this->gnubg->analyze($structured);
        if ($res === null) {
            return $this->fail('gnubg-unavailable', 503);
        }

        // ZARLI -> aday hamleler (equity'ye göre sıralı; gnubg cubeful/EMG equity).
        if (count($dice) >= 2 && isset($res['result']['hint']) && is_array($res['result']['hint'])) {
            $moves = [];
            foreach ($res['result']['hint'] as $c) {
                if (! is_array($c)) {
                    continue;
                }
                $moves[] = [
                    'notation' => (string) ($c['move'] ?? ''),
                    'equity' => (float) ($c['equity'] ?? 0),
                    'probs' => $this->probs6($c['details']['probs'] ?? null),
                ];
            }

            return response()->json([
                'engine' => 'tavlatv',
                'gnubgid' => $res['gnubgid'] ?? null,
                'moves' => $moves,
            ]);
        }

        // ZARSIZ -> pozisyon değerlendirmesi (kazanma%/gammon/bg) + gnubg küp analizi (ham).
        return response()->json([
            'engine' => 'tavlatv',
            'gnubgid' => $res['gnubgid'] ?? null,
            'probs' => $this->probs6($res['evaluate'] ?? null),
            'cube' => $res['cube'] ?? null,
        ]);
    }

    /**
     * Mat Analiz sayfası: kullanıcının yüklediği .mat dosyasını gnubg ile TAM analiz eder.
     * Frontend .mat metnini POST eder; gnubg import mat + analyse match + istatistik döndürür.
     */
    public function matchAnalysis(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mat' => 'required|string|min:8|max:500000', // ~500KB üst sınır (uzun maç .mat'i)
            'plies' => 'integer|min:0|max:3',
        ]);

        // Kaba .mat doğrulaması: "N point match" veya "Game" başlığı içermeli (rastgele metin değil).
        if (! preg_match('/point\s+match/i', $data['mat']) && ! preg_match('/\bGame\s+1\b/i', $data['mat'])) {
            return $this->fail('invalid-mat', 422);
        }

        $res = $this->gnubg->analyzeMatch($data['mat'], (int) ($data['plies'] ?? 2));
        if (! is_array($res) || empty($res['ok'])) {
            \Illuminate\Support\Facades\Log::warning('gnubg mat analiz basarisiz', ['res' => is_array($res) ? array_intersect_key($res, array_flip(['error', 'import_err', 'exception'])) : null]);
            return response()->json([
                'ok' => false, 'error' => 'analyze-failed',
                'message' => $this->engineFailMessage($res),
                // A-27: iç gnubg istisna/import metni istemciye DÖNMEZ (yalnız hata kodu); ayrıntı logda.
                'detail' => is_array($res) ? ($res['error'] ?? null) : null,
            ], 503);
        }

        return response()->json($res);
    }

    /** Analiz motoru başarısız sonucundan kullanıcıya anlamlı Türkçe mesaj üret (marka gizli). */
    private function engineFailMessage(mixed $res): string
    {
        if (! is_array($res)) {
            return 'Analiz motoruna ulaşılamadı.';
        }
        $status = $res['http_status'] ?? null;
        if ($status === 404 || $status === 503) {
            return 'Analiz motoru şu an hazır değil (güncelleniyor olabilir). Lütfen birazdan tekrar deneyin.';
        }
        $err = (string) ($res['error'] ?? '');
        $map = [
            'import-failed' => '.mat dosyası içe aktarılamadı (biçim/uyumluluk sorunu).',
            'empty-mat' => 'Boş .mat dosyası.',
            'match-struct' => 'Maç yapısı okunamadı.',
            'no-moves-extracted' => 'Maçtan hamleler çıkarılamadı. Farklı bir .mat dosyası deneyin.',
        ];
        if (isset($map[$err])) {
            return $map[$err];
        }
        if ($status) {
            return 'Analiz motoru hatası (HTTP '.$status.').';
        }

        return 'Analiz başarısız oldu.';
    }

    /**
     * Mat Analiz FAZ 2: yüklenen .mat maçını HAMLE-HAMLE analiz eder (görüntüleyici).
     * Frontend .mat metnini POST eder; gnubg her hamleyi analiz edip LogEntry[] döndürür.
     */
    public function matchReview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mat' => 'required|string|min:8|max:500000',
            'plies' => 'integer|min:0|max:3',
            'progress_key' => 'nullable|string|max:64', // gercek % ilerleme icin istemci anahtari
        ]);
        if (! preg_match('/point\s+match/i', $data['mat']) && ! preg_match('/\bGame\s+1\b/i', $data['mat'])) {
            return $this->fail('invalid-mat', 422);
        }

        // Path-traversal kalkanı: anahtarı alnum/_/- ile sınırla (gnubg de aynı sanitize'ı yapar).
        $pk = isset($data['progress_key']) ? preg_replace('/[^A-Za-z0-9_-]/', '', $data['progress_key']) : '';
        // YENİ MOTOR: motor otoriter bayrağı admin'i kapsıyorsa (admin|all) Mat Analiz TAMAMEN motordan —
        // review + şans + PR; gnubg'ye hiç gidilmez/düşülmez (MatchResult::motorAuthoritative ile aynı kapı).
        $mode = config('gnubg.motor_authoritative');
        $motor = ($mode === 'all' || ($mode === 'admin' && $request->user()?->is_admin))
            ? $this->gnubg->motorHeavyBases() : [];
        $res = $this->gnubg->reviewMatch($data['mat'], (int) ($data['plies'] ?? 2), $pk !== '' ? $pk : null, null, 600, $motor ?: null);
        if (! is_array($res) || empty($res['ok'])) {
            \Illuminate\Support\Facades\Log::warning('gnubg mat analiz basarisiz', ['res' => is_array($res) ? array_intersect_key($res, array_flip(['error', 'import_err', 'exception'])) : null]);
            return response()->json([
                'ok' => false, 'error' => 'review-failed',
                'message' => $this->engineFailMessage($res),
                // A-27: iç gnubg istisna/import metni istemciye DÖNMEZ (yalnız hata kodu); ayrıntı logda.
                'detail' => is_array($res) ? ($res['error'] ?? null) : null,
            ], 503);
        }

        // MAÇ ÖZETİ ŞANSI: AYNI yüklenen .mat'e AYRI bir gnubg matchluck geçişi (dosya ÜRETİLMEZ,
        // yalnız okunur) -> per-oyuncu Luck (Equity=emg) + MWC% + Joker. Ağır değil (analyse match);
        // BAŞARISIZSA review'ı BOZMA (luck yok -> Maç Özeti'nde '—'). p0=beyaz (sol sütun), p1=siyah.
        try {
            $lk = $this->gnubg->matchluck($data['mat'], false, $motor ?: null);
            $luck = is_array($lk) ? ($lk['luck'] ?? null) : null;
            if (is_array($luck) && isset($luck['p0'], $luck['p1'])) {
                $norm = fn ($p) => [
                    'mwc' => isset($p['mwc_total']) ? round((float) $p['mwc_total'], 3) : null,
                    'cost' => isset($p['emg_total']) ? round((float) $p['emg_total'], 4) : null,
                    'jokers' => isset($p['jokers']) && $p['jokers'] !== null ? (int) $p['jokers'] : null,
                ];
                $res['luck'] = ['p0' => $norm($luck['p0']), 'p1' => $norm($luck['p1'])];
            }
        } catch (\Throwable $e) {
            // luck opsiyonel -> yoksay (Maç Özeti Şans/Equity/Joker '—' gösterir)
        }

        // OTORİTER PR (XG Snowie): review log'dan PR TÜRETME match-play'de ~6x şişiyor (bkz 7669:
        // bizim 327 vs gnubg 51.4 vs XG 56). gnubg'nin KENDİ "Snowie error rate"ini AYRI /analyzematch
        // ile al -> frontend bunu authPr yapıp gösterir (yüklenen .mat de stored maçlarla aynı ölçek).
        // BEST-EFFORT: başarısızsa review bozulmaz (frontend log'dan türetmeye düşer). p0=beyaz, p1=siyah.
        $ml = preg_match('/(\d+) point match/i', (string) $data['mat'], $lm) ? (int) $lm[1] : 0;
        if ($motor) {
            // Motor: PR motorun kendi log'undan (maç-sonu motor_pr ile AYNI formül, engineCube) — Snowie yok.
            $orch = app(\App\Services\Analysis\AnalysisOrchestrator::class);
            $res['snowie'] = [
                'p0' => $orch->prFromReviewLog($res['log'] ?? [], 'white', $ml, true),
                'p1' => $orch->prFromReviewLog($res['log'] ?? [], 'black', $ml, true),
            ];

            return response()->json($res);
        }
        try {
            $am = $this->gnubg->analyzeMatch($data['mat'], (int) ($data['plies'] ?? 2));
            $snow = app(\App\Services\Analysis\GnubgSnowieService::class)
                ->snowieFromAnalyze($am, \App\Services\Analysis\AnalysisOrchestrator::MIN_CUBE_DECISIONS, $ml);
            if (is_array($snow)) {
                $res['snowie'] = ['p0' => $snow[0] ?? null, 'p1' => $snow[1] ?? null];
            }
        } catch (\Throwable $e) {
            // snowie opsiyonel -> yoksay
        }

        return response()->json($res);
    }

    /**
     * Mat Analiz GERÇEK İLERLEME: review tek bloklu bir çağrı olduğundan frontend ayrı poll eder.
     * gnubg analiz sürerken /dev/shm/tavla-review/{key}.json'a {done,total} yazar; burada onu okur.
     * gnubg çağrısı YOK -> poll ağır havuzu/kilidi bloklamaz. Dosya yoksa (başlamadı/bitti) 0/0 döner.
     */
    public function matchReviewProgress(string $key): JsonResponse
    {
        $k = preg_replace('/[^A-Za-z0-9_-]/', '', $key);
        if ($k === '' || strlen($k) > 64) {
            return response()->json(['done' => 0, 'total' => 0]);
        }
        $path = '/dev/shm/tavla-review/'.$k.'.json';
        if (! is_file($path)) {
            return response()->json(['done' => 0, 'total' => 0]);
        }
        $raw = @file_get_contents($path);
        $j = $raw ? json_decode($raw, true) : null;
        if (! is_array($j)) {
            return response()->json(['done' => 0, 'total' => 0]);
        }

        return response()->json([
            'done' => max(0, (int) ($j['done'] ?? 0)),
            'total' => max(0, (int) ($j['total'] ?? 0)),
        ]);
    }

    /**
     * gnubg 5'li KÜMÜLATIF (W, WG, WB, LG, LB) -> frontend 6'lı DIŞLAYAN [wn, wg, wb, ln, lg, lb].
     * equityFrom() (src/engine/encoding.ts) ve gösterim bu dışlayan biçimi bekler.
     */
    private function probs6(mixed $p): ?array
    {
        if (! is_array($p) || count($p) < 5) {
            return null;
        }
        $w = (float) $p[0];   // P(kazan, herhangi)
        $wg = (float) $p[1];  // P(kazan >= gammon)
        $wb = (float) $p[2];  // P(kazan backgammon)
        $lg = (float) $p[3];  // P(kaybet >= gammon)
        $lb = (float) $p[4];  // P(kaybet backgammon)
        $loseAny = max(0.0, 1.0 - $w);

        return [
            max(0.0, $w - $wg),        // kazan tekli
            max(0.0, $wg - $wb),       // kazan gammon (tam)
            max(0.0, $wb),             // kazan backgammon
            max(0.0, $loseAny - $lg),  // kaybet tekli
            max(0.0, $lg - $lb),       // kaybet gammon (tam)
            max(0.0, $lb),             // kaybet backgammon
        ];
    }
}

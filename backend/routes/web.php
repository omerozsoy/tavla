<?php

use App\Http\Controllers\PanelController;
use App\Http\Controllers\PhotoAnalysisController;
use App\Http\Controllers\ShopierController;
use App\Http\Controllers\VerificationController;
use App\Models\MenuItem;
use App\Support\Brand;
use App\Support\SeoMeta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;

// Filament SSO: React uygulamasindaki "Yonetici" butonu Sanctum token'i ile buraya
// gelir; token gecerli ve admin ise web oturumu acilir ve Filament paneline yonlenir.
Route::get('/admin/enter', static fn () => response()->json(['message' => 'POST required'], 405)
    ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']));
Route::post('/admin/enter', function (Request $request) {
    $safeRedirect = static fn (string $path) => redirect($path)->withHeaders([
        'Cache-Control' => 'no-store',
        'Referrer-Policy' => 'no-referrer',
    ]);
    $rawToken = (string) $request->input('token', '');
    $pat = PersonalAccessToken::findToken($rawToken);
    // findToken() yalnız hash eşleşmesini doğrular; normal Sanctum guard gibi expiry de kontrol et.
    if ($pat?->expires_at && $pat->expires_at->isPast()) {
        $pat = null;
    }
    $user = $pat?->tokenable;
    if ($user && $user->is_admin && ! $user->isBanned()) {
        // URL'deki PAT bir kez web oturumuna dönüştürülebilsin; API tokenı silinmez.
        // Cache::add atomik olduğundan aynı URL'nin eşzamanlı tekrarları yalnızca biriyle yarışır.
        if (! Cache::add('admin-sso-used:'.$pat->id, true, now()->addMinutes(5))) {
            return $safeRedirect('/admin/login');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return $safeRedirect('/admin');
    }

    return $safeRedirect('/admin/login');
})->middleware('throttle:10,1,admin-sso');

// E-posta dogrulama linki (imzali URL). Dogrular ve SPA'ya yonlendirir.
Route::get('/email/verify/{id}/{hash}', [VerificationController::class, 'verifyEmail'])
    ->middleware('signed')
    ->name('verification.verify');

// Coklu-domain SEO: robots.txt + sitemap.xml HOST'a gore. tavlatv.com bunlari STATIK dosyadan
// sunar (Apache once dosyayi verir; seo:sitemap komutu curated sitemap.xml'i yazar). gammontv.com
// ise .htaccess ile bu rotalara yonlendirilir -> kendi origin'iyle robots + dinamik sitemap.
Route::get('/robots.txt', function (Request $request) {
    $b = Brand::fromHost($request->getHost());
    // KANONİK host www'SUZ (SEO): robots Sitemap satırı yönlendiren (www 301) adresi değil hedefi göstersin.
    $origin = rtrim((string) preg_replace('~://www\.~', '://', (string) ($b['origin'] ?? '')), '/');

    return response("User-agent: *\nAllow: /\nDisallow: /api/\n\nSitemap: {$origin}/sitemap.xml\n", 200, [
        'Content-Type' => 'text/plain; charset=UTF-8',
    ]);
});
Route::get('/sitemap.xml', function (Request $request) {
    $b = Brand::fromHost($request->getHost());

    return response(SeoMeta::sitemapXml((string) $b['key']), 200, [
        'Content-Type' => 'application/xml; charset=UTF-8',
    ]);
});
// Android App Links doğrulaması: APK (com.tavlatv.app), www.tavlatv.com/auth/google/app-return
// bağlantısını ÜSTLENEBİLSİN diye (Google OAuth code akışı sistem tarayıcısından app'e DÖNER).
// SHA-256 = Play App Signing + doğrulanmış yükleme anahtarları (Play Console > App signing / Android
// developer verification). HTTP 200, redirect'siz, application/json ŞART (Android böyle doğrular).
Route::get('/.well-known/assetlinks.json', function () {
    return response()->json([
        [
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => 'com.tavlatv.app',
                'sha256_cert_fingerprints' => [
                    'E9:CF:EC:14:59:3F:20:36:7B:D8:17:9D:6A:85:C3:87:57:58:6A:C8:1A:79:88:58:F0:A1:E5:48:78:5A:F7:87',
                    '32:87:50:51:5A:2F:2E:67:EE:63:D2:D1:62:AE:30:09:E6:75:20:A5:D7:70:63:41:5B:BF:43:87:4C:48:77:1E',
                    '71:23:EA:E7:3A:E0:82:CC:83:0A:D9:F9:11:F2:A7:27:F8:7D:92:03:F9:52:B9:B1:9E:F3:F9:E1:CA:AC:89:3B',
                ],
            ],
        ],
    ]);
});
// Google OAuth DÖNÜŞ rotası SPA'da (App.tsx) işlenir -> code takas + giriş. Route::fallback allowlist'inde
// 'auth' OLMADIĞINDAN bu yol markalı 404 dönüyordu (React hiç yüklenmiyor). Burada AÇIK route ile SPA
// index.html'i (no-cache) servis et ki React boot olup code'u yakalasın.
Route::get('/auth/google/app-return', function () {
    $index = public_path('index.html');
    abort_unless(is_file($index), 404);

    return response((string) file_get_contents($index), 200, [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
    ]);
});
// PWA service worker — NO-STORE ile servis. Üretim Forge/nginx'e taşındığından .htaccess (eski
// Apache no-store kuralı) OKUNMUYOR; nginx static /sw.js'i header'sız verince Cloudflare 4 saat
// cache'liyor -> yeni SW cihazlara geç ulaşıyordu. İçerik public/sw.js ile AYNI; URL farklı ki
// static dosya nginx'te route'u GÖLGELEMESİN (try_files statik dosyayı önce verir) -> böylece
// Laravel'in no-store header'ı geçerli olur, CF cache'lemez. Eski /sw.js statik kalır (geriye dönük).
Route::get('/service-worker.js', function () {
    $path = public_path('sw.js');
    abort_unless(is_file($path), 404);

    return response((string) file_get_contents($path), 200, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate',
        'Service-Worker-Allowed' => '/',
    ]);
});

// ---- Yonetim paneli (ayri backend sayfasi, Blade) ----
Route::prefix('panel')->group(function () {
    Route::get('/login', [PanelController::class, 'showLogin']);
    // A-06: kaba kuvvete karşı IP hız sınırı (+ controller'da hesap bazlı kilit).
    Route::post('/login', [PanelController::class, 'login'])->middleware('throttle:5,1');
    Route::get('/enter', static fn () => response()->json(['message' => 'POST required'], 405)
        ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']));
    Route::post('/enter', [PanelController::class, 'enter'])
        ->middleware('throttle:10,1,admin-sso'); // token ile sifresiz giris (siteden)
    Route::post('/logout', [PanelController::class, 'logout']);

    Route::middleware('admin')->group(function () {
        Route::get('/', fn () => redirect('/panel/users'));
        Route::get('/users', [PanelController::class, 'users']);
        Route::post('/users/{user}', [PanelController::class, 'userUpdate']);
        Route::get('/tournaments', [PanelController::class, 'tournaments']);
        Route::post('/tournaments', [PanelController::class, 'tournamentCreate']);
        Route::post('/tournaments/{tournament}/finish', [PanelController::class, 'tournamentFinish']);
        Route::post('/tournaments/{tournament}/delete', [PanelController::class, 'tournamentDelete']);
        Route::get('/content', [PanelController::class, 'contents']);
        Route::post('/content', [PanelController::class, 'contentSave']);
        Route::post('/content/{content}/delete', [PanelController::class, 'contentDelete']);
        Route::get('/notifications', [PanelController::class, 'notifications']);
        Route::post('/notifications', [PanelController::class, 'notificationSend']);
        Route::get('/mail', [PanelController::class, 'mail']);
        Route::post('/mail', [PanelController::class, 'mailTest']);
    });
});

// Foto düzeltme SPA görseli: imzalı URL (AdminPhotoAnalysisController::show üretir, 30dk). <img> Bearer
// gönderemez → 'signed' middleware (imza=yetki; URL yalnız admin-gate'li show'dan gelir).
Route::get('/admin/photo-analyses/{photoAnalysis}/image', [PhotoAnalysisController::class, 'adminImage'])
    ->middleware('signed')->name('admin.photo-analysis.image');

// ---- Odeme donus sayfasi ----
// Kullanici donus sayfasi: ?ok=1/0. Gercek fulfillment admin onayinda (kart/havale PENDING).
Route::get('/pay/result', fn (Request $r) => view('pay.result', [
    'ok' => (string) $r->query('ok') === '1',
    'msg' => '',
    'okMsg' => (string) $r->query('ok') === '1' ? 'Ödemen alındı; birkaç saniye içinde hesabına işlenir.' : '',
]))->name('pay.result');

// Shopier hosted ödeme: kullanıcı tarayıcısı buraya yönlenir -> imzalı form auto-submit ile Shopier'e.
// (Callback POST'u CSRF'siz olması için api.php'de /api/pay/shopier/callback.)
Route::get('/pay/shopier/{order}', [ShopierController::class, 'redirect'])
    ->where('order', '[A-Za-z0-9]+')
    ->name('pay.shopier');

// Paycell 3DS tarayıcı dönüşü. Gerçek tahsilat server-to-server /api/pay/paycell/callback + settle ile;
// bu uç yalnız kullanıcıya sonuç sayfası gösterir (SPA /pay/status/{order} pollar). ⚠ VERIFY: PaycellController.
Route::match(['get', 'post'], '/pay/paycell/return', [\App\Http\Controllers\PaycellController::class, 'paymentReturn'])
    ->name('pay.paycell.return');

// TavlaTV Süper Lig: lig URL'i /turkiye-online-tavla-ligi -> /tavlatv-super-lig oldu.
// Eski URL'leri 301 ile yeniye yonlendir (SEO equity transferi; alt yol = sezon dahil).
Route::permanentRedirect('/turkiye-online-tavla-ligi', '/tavlatv-super-lig');
Route::get('/turkiye-online-tavla-ligi/{rest}', fn (string $rest) => redirect('/tavlatv-super-lig/'.$rest, 301))
    ->where('rest', '.*');

// SPA: API disindaki tum yollar React uygulamasini (public/index.html) servis eder.
// Statik dosyalar (assets/, models/) web sunucusu tarafindan dogrudan sunulur.
// SEO soft-404: BILINMEYEN yollar index.html'i yine servis eder (SPA acilir) ama HTTP 404
// statusuyle -> "her yol 200 doner" (soft 404) sorunu kapanir. Allowlist = src/App.tsx
// applyFromPath() switch'indeki ILK segmentler + hukuki slug'lar. YENI ust-duzey rota
// eklerken buraya da eklenmeli (aksi halde o sayfa 404 doner).
Route::fallback(function (Request $request) {
    $path = trim($request->path(), '/'); // kok icin ''
    $first = $path === '' ? '' : explode('/', $path)[0];

    // /api/* eslesmedi (yanlis uc/yontem) -> HTML degil JSON 404 (soft-404 API'ye sizmasin).
    if ($path === 'api' || str_starts_with($path, 'api/')) {
        return response()->json(['message' => 'Not Found'], 404);
    }

    // Uzantili (dosya-benzeri) istek fallback'e dustuyse gercek dosya yok demektir (var olsa
    // web sunucusu servis ederdi) -> index.html HTML'i DONME, duz 404. (/indexnow.txt, /key.txt,
    // silinmis /assets/*.js chunk istekleri...)
    if ($first !== '' && str_contains(basename($path), '.')) {
        return response('Not Found', 404);
    }

    // Gecerli SPA ilk-segmentleri (src/App.tsx applyFromPath switch'i ile senkron tutulmali).
    static $valid = [
        'online-tavla', 'tavla-oyna', 'backgammon',
        'tavla-turnuvasi-organizasyonu', 'kurumsal-tavla-turnuvasi',
        'belediye-tavla-turnuvasi', 'avm-tavla-turnuvasi', 'iletisim', 'destek',
        'tek-oyun', 'yeni-oyun', 'yz-ile-oyna', 'yapay-zeka', 'arkadasinla-oyna', 'maca-davet', 'duello',
        'klasik-tavla', 'klasik-yapay-zeka', 'klasik-arkadasinla-oyna',
        'tavlatv-super-lig', 'takimlar-ligi',
        'online-turnuvalar', 'turnuvalar', 'turnuva-yonetimi', 'lider-tablosu', 'rutbeler', 'arkadaslar', 'mesajlar',
        'sans-carki', 'zar-slotu', 'bahane-makinesi', 'kiz-tavlasi',
        'turnuva-takvimi', 'kulupler', 'kulup-rehberi', 'makaleler', 'haberler', 'blog', 'tavla-magazin',
        'urunler', 'hizmetler', 'nasil-oynanir', 'tavla-rehberi', 'turnuva-kurallari', 'sikca-sorulan-sorular', 'dersler', 'tavla-egitimi', 'soru-maratonu', 'gunun-pozisyonu', 'dogru-hamle-mi', 'zamana-karsi', 'kup-karari', 'tek-can', 'canli-turnuva-sistemi', 'bulmaca',
        'foto-analiz', 'foto-duzelt', 'pozisyon-analizi', 'mat-analiz', 'basarimlar', 'hata-gunlugu', 'mac-analizleri', 'mac-analizleri-detay',
        'oyun-onizleme', 'cerceve-anim', 'adillik',
        'uyelik', 'magaza', 'pul-tasarimlari', 'siparislerim', 'sepet', 'teslimat-bilgileri', 'odeme', 'kart-odeme', 'cerceveler',
        'istatistiklerim', 'profil', 'profil-duzenle', 'ayarlar', 'tahta-ayarlari',
        'giris', 'sifremi-unuttum',
        'bilgi', 'izle',
        'kvkk', 'gizlilik-politikasi', 'cerez-politikasi', 'kullanim-kosullari',
        'uyelik-sozlesmesi', 'iptal-ve-iade', 'teslimat', 'mesafeli-satis-sozlesmesi', 'sifre-sifirla',
        // backend eslesen rotalar (normalde fallback'e dusmez; guvenlik icin allowlist'te)
        'admin', 'panel', 'pay', 'email',
    ];
    // DINAMIK allowlist: admin "Sol Menü"den eklenen (href'li) öğelerin iç rota ilk-segmentleri
    // -> yeni özel sayfa ekleyince web.php'yi ELLE düzenlemeye gerek yok, refresh'te 404 olmaz.
    // 60sn cache + MenuItem kaydında forget (anında güncellenir). DB hatasında güvenli boş liste.
    $dynamic = [];
    try {
        $dynamic = Cache::remember('spa_menu_route_segs', 60, fn () => MenuItem::query()
            ->whereNotNull('href')
            ->pluck('href')
            ->map(function ($h) {
                $h = trim((string) $h);
                if ($h === '' || ! str_starts_with($h, '/')) {
                    return null; // dış link (https) SPA rotası değil
                }

                return explode('/', ltrim($h, '/'))[0] ?: null;
            })
            ->filter()
            ->unique()
            ->values()
            ->all());
    } catch (Throwable $e) {
        $dynamic = [];
    }
    $known = ($first === '' || in_array($first, $valid, true) || in_array($first, $dynamic, true))
        && SeoMeta::knownDynamicPath($path);

    // BILINMEYEN yol -> SPA kabugu (ana sayfa meta'si) yerine MARKALI 404 sayfasi.
    // Eskiden 404 statusuyle index.html donuyordu; govde ana sayfa meta'siydi (robots
    // index,follow + canonical '/') = soft-404 sinyali + kullanici bos/yanlis sayfa
    // goruyordu. Artik gercek 404 + noindex + geri baglantili markali sayfa (errors/404).
    if (! $known) {
        return response()->view('errors.404', [], 404)->withHeaders([
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    $index = public_path('index.html');
    if (file_exists($index)) {
        // Per-route SEO: SPA statik kabugu her rotada AYNI canonical/title/description +
        // <noscript> H1 tasiyordu -> Google ic sayfalari "ana sayfa kopyasi" sayip
        // indekslemiyordu; JS'siz tarayicilar ayni bos kabugu goruyordu. SeoMeta, yola
        // gore bu etiketleri per-route degerlerle degistirir (slug bilinmiyorsa no-op).
        // response()->file yerine string donuyoruz (icerigi degistirdigimiz icin).
        $html = SeoMeta::inject($request->path(), (string) file_get_contents($index), $request->getHost());

        // index.html ASLA cache'lenmemeli: her deploy asset hash'lerini degistirir ve
        // eskileri silinir. Tarayici bayat index.html tutarsa silinmis chunk'lara istek
        // atar -> ChunkLoadError -> "sayfa acilmiyor/refresh edilemiyor". Hash'li /assets
        // ise icerik-adresli oldugundan uzun cache'te kalir (web sunucusu/htaccess).
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    return response(
        'Frontend build not found. Build React and copy dist/* into backend/public/.',
        200
    );
});

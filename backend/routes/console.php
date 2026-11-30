<?php

use App\Models\Room;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Bayat oda/davet temizligi: RoomController'daki firsatci cleanupStale() yalnizca
// trafik oldukca calisir; bu zamanlanmis is trafik olmasa da birikimi onler.
// NOT: Sunucuda "* * * * * php artisan schedule:run" cron'u (Plesk Zamanlanmis Gorevler)
// tanimli OLMALI; yoksa bu is calismaz (firsatci temizlik yine de devam eder).
Schedule::call(function () {
    Room::where('status', 'mm_waiting')
        ->whereNull('p2_token')
        ->where('created_at', '<', now()->subMinutes(2))
        ->delete();
    // Terk edilmiş ÜCRETSİZ 'waiting' (friendly/özel) odalar: rakip hiç girmemiş + stake'siz +
    // 15 dk dokunulmamış. mm_waiting'den AYRI status; eskiden hiç temizlenmiyordu (~8000 birikmişti).
    Room::reapAbandonedWaiting();
    // Never delete a playing, escrowed, or finished-unsettled room. Economic rooms are
    // retained until the settlement claim is complete so payout/hold recovery remains possible.
    Room::where('status', 'finished')
        ->where('settled', true)
        ->where('updated_at', '<', now()->subDay())
        ->delete();
    DB::table('game_invites')->where('created_at', '<', now()->subMinutes(10))->delete();
})->everyFiveMinutes()->name('cleanup-stale-rooms')->withoutOverlapping(10);

// Maç kaydı budama: yüksek hacimli pvb (bota karşı) kayıtları game_logs tablosunu
// şişirmesin -> 90 günden eski pvb maçlarını her gün sil. Online/yerel maçlar korunur.
Schedule::command('gamelogs:prune --days=90')
    ->daily()
    ->name('prune-game-logs')
    ->withoutOverlapping(10);

// VİDEO DOSYA BUDAMA: eski (retention, vars. 30g) terminal video işlerinin ağır dosyalarını
// (optimize video + kare) sil -> disk şişmesin. DB satırı + .mat + analiz + turns KORUNUR
// (editör "video süresi doldu" gösterir). In-flight işlere dokunmaz. Idempotent.
Schedule::command('tavla:video-prune')
    ->dailyAt('04:40')
    ->name('prune-video-files')
    ->withoutOverlapping(10);

// room_commands budama: idempotency/versiyon defteri yalnız CANLI oyunda gerekir; maç bitince
// ölü ağırlıktır (211k satıra kadar şişip DB sıcak setini büyütmüştü). Bitmiş+2 günden eski
// odaların komutlarını her gün sil (aktif odalar korunur; analizi ETKİLEMEZ -> match_moves ayrı).
Schedule::command('tavla:prune-room-commands --days=2')
    ->dailyAt('04:20')
    ->name('prune-room-commands')
    ->withoutOverlapping(10);

// 3 günden fazla "Bekliyor" (pending) kalan ödeme kayıtlarını her gün sil (onaylanmayan havale/kart
// ölü kayıt -> /admin/payments birikmesin). 'paid' ASLA silinmez.
Schedule::command('payments:prune-pending --days=3')
    ->dailyAt('04:25')
    ->name('prune-pending-payments')
    ->withoutOverlapping(10);

// Günlük liderlik "reign" sayacı: o anki #1'in reign_days'ini 1 artır + rozet değerlendir
// (Taht=7, Hanedan=30 TOPLAM gün). Gün başında bir kez; Setting reign_tick_date çift-sayımı önler.
Schedule::command('tavla:reign-tick')
    ->dailyAt('00:10')
    ->name('reign-tick')
    ->withoutOverlapping(10);

// Yayındaki haber/makale URL'lerini sitemap'e ekle; taslak/silinmiş içerik otomatik çıkar.
// SAATLİK (günlük değil): commit'li public/sitemap.xml yalnız curated statik URL TABANIdır
// (DB-bağımlı /haberler, /makaleler URL'leri çürümesin diye repoya KONMAZ). Her deploy canlı
// dosyayı bu tabana geri ezer → saatlik koşu, deploy sonrası sitemap'i en geç 1 saatte yeniden
// doldurur (günlükte ~24 saate kadar bayat kalabiliyordu). Ucuz: tek Content sorgusu + dosya yazımı.
Schedule::command('seo:sitemap')
    ->hourly()
    ->name('seo-sitemap')
    ->withoutOverlapping(10);

// MOTOR-YARDIMI (HİLE) TARAMASI: maç PR geçmişinde engine-assist imzası taşıyan hesapları işaretle
// (admin "Şüpheli Maçlar" sayfasına + Shield audit olayına). Read-only tespit; ban elle incelenir.
// Gece, PR backfill/analiz yoğunluğundan sonra. Kaynak kalıcı (match_results) → her gün tüm tarih.
Schedule::command('security:cheat-scan --flag')
    ->dailyAt('05:10')
    ->name('cheat-scan')
    ->withoutOverlapping(10);

// KÜFÜRLÜ TAKMA AD NÖBETÇİSİ: admin "Küfürlü Takmaisim" sayfasından uyarı gönderip son tarih verdiği
// hesapları süpürür. Süre dolup takma ad hâlâ uygunsuzsa hesabı kapatır (AccountClosure); takma adını
// düzeltenlerin uyarısını temizler. Idempotent -> saatte bir yeterli (son-tarih çözünürlüğü ~1 saat).
Schedule::command('tavla:nickname-enforce')
    ->hourly()
    ->name('nickname-enforce')
    ->withoutOverlapping(10);

// MAKALE/HABER OKUNMASI ORGANİK ARTIŞ: yayındaki makale+haber okunma sayaçları zamanla
// kendiliğinden büyüsün (yalnız gerçek detay-açılışına bağlı kalmasın). Saatte bir, yaşa göre
// azalan küçük rastgele adımlar (taze yazı hızlı, eskiler yavaş plato). Kullanıcı direktifi.
Schedule::command('contents:bump-views')
    ->hourly()
    ->name('bump-content-views')
    ->withoutOverlapping(10);

// SUNUCU-OTORİTER YEDEK: tamamlanmış online maçlarda istemcisi raporlayamamış (sekme kapandı/
// ağ/başka cihaz) oyuncuların match_results satırını sunucuda tamamla -> maç HER İKİ oyuncunun
// "Maç Analizleri" listesinde çıksın. 2 dk grace (canlı istemcinin zengin satırı önce yazsın).
Schedule::command('matches:backstop-finished')
    ->everyTwoMinutes() // yedek ağ: anında finalize (reportRating/finalizeDead) kaçarsa yakalar
    ->name('backstop-finished-matches')
    ->withoutOverlapping(10);

// SUNUCU-OTORİTER EKONOMİK SETTLEMENT YEDEĞİ: bahisli (stake/%-bahis) maç bitince coin transferi +
// settled=1 + kilit açma YALNIZ istemcinin settle çağrısına bağlıydı -> istemci düşerse oda sonsuza
// dek settled=0 kalıp oyuncunun coinini KALICI kilitliyordu (orphan). Bu süpürme bitmiş+settled=0
// bahisli odaları sunucudan settleRoom() ile kapatır (idempotent; kazanansız/bakiyesiz -> pending).
Schedule::command('matches:backstop-settle')
    ->everyTwoMinutes() // finalizeDead anında dener; bu ağ istemci-drop sonrası normal-bitişleri yakalar
    ->name('backstop-settle-matches')
    ->withoutOverlapping(10);

// BAYAT "playing" ODA SÜPÜRME: kimsenin poll etmediği (oyuncu+izleyici yok) yarım kalan/terk
// edilmiş online odaları 'finished' işaretle -> "Devam Eden Maç" hayaleti + izleyici DONMASI
// bir gün beklemeden temizlensin. 3 dk grace: canlı maç ~1.5sn'de bir poll eder -> asla değmez.
Schedule::command('matches:reap-stale')
    ->everyFiveMinutes()
    ->name('reap-stale-rooms')
    ->withoutOverlapping(10);

// BOT MAÇI SAATİNİ İLERLET: bot maçında rakip (bot) HİÇ poll etmez -> tek insan sekmeyi arka
// plana alınca saati soracak kimse kalmaz ve süre bitse de timeout ilan edilmez (donuk "playing").
// Dakikada bir oynanan bot odalarını tick'le -> süre/AFK/terk bittiyse sunucu kendiliğinden
// finalize etsin (insan geri dönmese/sekmeyi kapatsa bile). Süre bitmediğinde idempotent (maliyetsiz).
Schedule::command('matches:tick-bots')
    ->everyMinute()
    ->name('tick-bot-clocks')
    ->withoutOverlapping(10);

// ÇALIŞAN TÜM SERVİSLERİ izle: dakikada bir kontrol; düşerse OTOMATİK yeniden başlat, kalıcıysa
// admin e-posta + WhatsApp (CallMeBot, ayarlıysa) uyarısı. Validator + gnubg + queue + veritabanı.
// (validator:watch komutu --test için duruyor ama zamanlama buraya birleşti -> çift-uyarı yok.)
Schedule::command('services:watch')
    ->everyMinute()
    ->name('services-watch')
    ->withoutOverlapping(10);

// TURNUVA BAKIM NABZI: süren turnuvalarda hükmen/no-show/ölü-dal çözümü HTTP poll'una (GET
// /tournaments) bağlı kalmadan dakikada bir koşsun. İki oyuncu da sekmeyi kapatıp kimse poll
// etmezse stall eden maç sonsuza dek "kazanansız" takılıyordu (tahtadaki 60sn no-show istemci
// çağrısının sunucu-tarafı yedeği). Idempotent -> değişiklik yoksa maliyetsiz.
Schedule::command('tournaments:tick')
    ->everyMinute()
    ->name('tournaments-tick')
    ->withoutOverlapping(10);

// TÜRKİYE ONLINE TAVLA LİGİ nöbetçisi (§9/§14/§4): oda sonucu yakala, 15dk hükmen, eleme ilerlet,
// 24s/1s hatırlatma. Idempotent + tekrar-çalıştırılabilir (league_notifications defteri mükerrer engel).
Schedule::command('league:tick')
    ->everyMinute()
    ->name('league-tick')
    ->withoutOverlapping(10);

// SHOPIER YEDEK FULFILLMENT: Shopier webhook teslimatı güvenilmez (ödeme başarılı olsa da webhook
// hiç gelmeyebilir -> ödeme PENDING kalır, coin yatmaz). Dakikada bir ödenmiş siparişleri çekip
// eşleşen pending Payment'ı settle et (idempotent; webhook de gelirse çift coin yok). Shopier
// kapalıysa (PAT boş) komut hemen döner, maliyetsiz.
Schedule::command('shopier:reconcile')
    ->everyMinute()
    ->name('shopier-reconcile')
    ->withoutOverlapping(10);

// TAKIMLAR LİGİ günlük bakımı (§5/§10): Premium 7g yenileme süresi süpürme, kurucu 60g inaktiflik devri,
// biten sezonun ödül dağıtımı (düello puanı sıralaması; idempotent — mükerrer kupa/rozet/coin yok).
Schedule::command('teamleague:maintenance')
    ->dailyAt('00:30')
    ->name('teamleague-maintenance')
    ->withoutOverlapping(10);

// PERİYODİK TURNUVA KURUCU: her gece tam 00:00'da, bugüne denk gelen aktif periyodik turnuva
// şablonlarından birer turnuva kurar (admin -> "Periyodik Turnuva" menüsü). Kurulan turnuva gün
// boyu "kayıt açık" kalır; şablonun start_time saatinde mevcut autoStartDue() ile otomatik başlar.
// Idempotent (last_created_on günlük damga): aynı gün ikinci çalıştırma / retry yeniden kurmaz.
Schedule::command('tournaments:create-scheduled')
    ->dailyAt('00:00')
    ->name('create-scheduled-tournaments')
    ->withoutOverlapping(10);

// OTOMATİK TURNUVA ARŞİVİ: 3 günden eski (oluşturulma) turnuvaları her gece arşivle — admin
// "3 Günden Eskileri Arşivle" düğmesinin otomatiği. Sadece admin listesinde gizler (silmez,
// sitedeki 'active' yayın durumunu ETKİLEMEZ). Idempotent: zaten arşivli olana dokunmaz.
Schedule::call(function () {
    DB::table('tournaments')
        ->whereNull('archived_at')
        ->where('created_at', '<', now()->subDays(3))
        ->update(['archived_at' => now()]);
})->dailyAt('03:30')->name('archive-old-tournaments')->withoutOverlapping(10);

// CRON NABZI (izleyiciyi izler): schedule:run GERÇEKTEN çalışıyor mu? Her dakika cache'e zaman
// damgası yaz. Admin "Servis Durumu" panelindeki "Zamanlayıcı (cron)" lambası bunu okur; bayatsa
// (>~2.5dk) cron DURMUŞ demektir -> services:watch dahil TÜM izleme/otomatik-restart/alarm sessizce
// ölmüş olur. Bu tek satır o kör noktayı görünür kılar (bugünkü gnubg çökmesinde alarm gelmemesi gibi).
Schedule::call(function () {
    Cache::put('ops:cron:heartbeat', time(), now()->addHours(6));
})->everyMinute()->name('ops-cron-heartbeat');

// SINIRLI + ALARMLI otomatik yeniden deneme (failed_jobs). Kör "queue:retry all" cron'u kalıcı
// bozuk işi sonsuza döndürür; bu komut imza başına en fazla N kez dener (varsayılan 3), sınırı
// aşanı DENEMEZ + bir kez admin'e alarm verir + panelde bırakır (gerçek bug gizlenmez, döngü yok).
// Geçici hatalar (gnubg kısa süre down, DB blip) böylece sessizce düzelir. 15 dk'da bir yeterli.
Schedule::command('jobs:auto-retry')
    ->everyFifteenMinutes()
    ->name('auto-retry-failed-jobs')
    ->withoutOverlapping(10);

// gnubg PR SELF-HEAL (kalıcı "—" kalkanı): gnubg servisi KISA süre down/yavaş/restart iken analiz
// edilen maçlar KALICI "—" ile yaralanıyordu (job o an analyze()=null alıp evaluated=0 -> hiçbir kolon
// yazmadan "tamamlandı" -> bir daha çalışmaz). Job artık gnubg down iken FIRLATIR (retry) + reachable-
// ama-boş'ta gnubg_pr_at mezar taşı koyar; bu komut gnubg'ye HİÇ ulaşılamamış (gnubg_pr_at NULL) son
// maçları gnubg dönünce yeniden kuyruğa alır -> PR dolar. gnubg down iken kendini erteler (boşa iş yok).
Schedule::command('tavla:gnubg-pr-heal')
    ->everyFiveMinutes()
    ->name('gnubg-pr-heal')
    ->withoutOverlapping(10);

// GEÇMİŞ maçların Analiz review'ini BOŞ ZAMANDA önden önbelleğe al (backfill). ADANMIŞ worker
// (tavla-review-queue, 'reviews' kuyruğu) işlediği için canlı PR/luck ile YARIŞMAZ -> dispatch hızını
// worker drenaj hızına (~15/5dk ≈ 180/saat, tek worker ~20sn/review) eşitliyoruz: 1172 maç ≈ ~6-7 saat.
// gnubg down iken erteler; mezar taşı (gnubg_review_at) sayesinde imleç ilerler (döngü yok). Dispatch
// ≈ drenaj olduğundan kuyrukta re-dispatch edilebilir birikim oluşmaz (mükerrer minimum; job zaten atlar).
Schedule::command('tavla:review-warmup --limit=15 --days=7')
    ->everyFiveMinutes()
    ->name('review-warmup')
    ->withoutOverlapping(10);

// KÜP PR BACKFILL (skor-farkında rescore) — CRON KALDIRILDI 2026-10-20: tek seferlik görev TAMAMLANDI
// (5736/5736 küp maçı rescore edildi, KALAN=0, cutoff 2026-10-18). everyFiveMinutes() cron'u artık
// yalnız boşa tetik (her tur "hepsi tamam" no-op) idi -> kaldırıldı. Komut (`tavla:cube-pr-rescore`)
// ELLE çalıştırmak için duruyor; eski maç çıkarsa `--before <iso>` ile tek seferlik yeniden koşulur.

// Wallet reconciliation is intentionally read-only; run manually or schedule after the
// wallet ledger migration is deployed. It never repairs balances automatically.

// TURNUVA TEST BOTLARI (tavla:tourney-bots): botlarin katildigi acik/suren turnuvalari her dakika
// ~55sn oynatir (SSH olmadan uzun sure calisan `run` yerine). Bot turnuvasi yoksa aninda cikar.
// runInBackground: diger zamanlanmis isleri bloklamasin; withoutOverlapping: ust uste binmesin.
Schedule::command('tavla:tourney-bots tick --seconds=55')
    ->everyMinute()
    ->name('tourney-bots-tick')
    ->withoutOverlapping(3)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/tourney-bots.log'));

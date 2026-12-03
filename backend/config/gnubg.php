<?php

// GNU Backgammon analiz servisi (gnubg-service) baglantisi. Servis 127.0.0.1'de, yalniz-ic;
// GNUBG_SECRET systemd unit ile AYNI olmali. Bkz gnubg-service/README.md.
return [
    'url' => env('GNUBG_URL', 'http://127.0.0.1:8092'),
    'secret' => env('GNUBG_SECRET', ''),
    'timeout' => (int) env('GNUBG_TIMEOUT', 20),

    // FAILOVER (kalıcı "—" kalkanı): /analyze için YEDEK instance listesi (virgülle ayrılmış). PR
    // (AnalysisOrchestrator) + canlı bot (BotMoveService) analyze()'ı buradan yedekli çağırır: birincil
    // (url) down/yavaş/restart ise SIRAYLA yedeğe düşer -> PR bir daha boş kalmaz. İKİNCİ gnubg
    // instance'ı (or. :8093 heavy unit) çalıştırıp GNUBG_URL_BACKUP=http://127.0.0.1:8093 ver -> "iki
    // PR sistemi". Boşsa TEK instance (geriye dönük uyum). MoveValidatorService.url_backup ile aynı desen.
    'url_backup' => env('GNUBG_URL_BACKUP', ''),

    // Instance→systemd birim adları (bases SIRASIYLA hizalı: birincil + yedekler). Admin "Servis
    // Durumu" paneli her instance'ı AYRI lamba gösterir + "Yeniden Başlat" doğru birimi hedefler;
    // services:watch her instance'ı ayrı izleyip düşeni kendi birimiyle restart eder. Örn 4 instance:
    // GNUBG_UNITS=gnubg-analysis,gnubg-analysis-heavy,gnubg-analysis-3,gnubg-analysis-4
    // Boşsa yalnız birincil 'gnubg-analysis' bilinir (yedekler için restart SSH komutu gösterilir).
    'units' => env('GNUBG_UNITS', 'gnubg-analysis'),

    // ARKA PLAN (PR/heal) analiz havuzu — CANLI oyundan İZOLASYON. Maç sırasında botun hamlesi ön plan
    // havuzundan (url + url_backup) hesaplanır; PR/heal (AnalyzeMatchPrJob -> AnalysisOrchestrator) ise
    // BU havuzdan -> ağır PR analizi canlı botu MEŞGUL ETMEZ ("onayla" takılmaz). Örn 8092/8093 canlı,
    // 8094/8095 PR/heal: GNUBG_ANALYSIS_URLS=http://127.0.0.1:8094,http://127.0.0.1:8095
    // Boşsa izolasyon yok (PR ön planı kullanır = geriye dönük). Her havuz diğerine failover yapar.
    'analysis_urls' => env('GNUBG_ANALYSIS_URLS', ''),

    // POZİSYON ANALİZ ÖNBELLEĞİ (#4 "düdükte hazır"): her /analyze sonucu pozisyon içeriğine göre
    // önbelleğe alınır -> maç sırasında WarmMatchAnalysisJob önden ısıtırsa maç-sonu PR anında gelir.
    // Dönen değer gnubg'nin AYNISI (PR matematiği değişmez). Sorun olursa 0 ile kapat.
    'analysis_cache' => (bool) env('GNUBG_ANALYSIS_CACHE', true),

    // Servis dosyası (systemd birimi bunu çalıştırır). Admin "Servis Durumu" paneli gnubg KIRMIZI
    // iken bunu inceleyip "symlink kırık / dosya yok" teşhisi verir (bugün yaşanan tavlai->tavlatv
    // symlink sorunu gibi). www-data /opt'u okuyabilir (drwxr-xr-x). Yol farklıysa env ile ayarla.
    'service_file' => env('GNUBG_SERVICE_FILE', '/opt/gnubg-service/gnubg_service.py'),

    // GNU-only PR modu: off | shadow | authoritative.
    //  off           -> hiçbir şey (varsayılan; güvenli).
    //  shadow        -> maç bitince arka planda (queue) gnubg PR hesapla + match_results.gnubg_pr'a
    //                   yaz + client PR ile logla. GÖSTERİLEN/otoriter PR DEĞİŞMEZ.
    //  authoritative -> (ileride) gnubg PR resmi PR olur.
    'pr_mode' => env('GNUBG_PR_MODE', 'off'),

    // AĞIR ANALİZ (reviewmatch/analyzematch/matchluck/selfplay) için AYRI gnubg instance URL'i.
    // BOŞSA (varsayılan) GnuBgClient runtime'da `url`e düşer -> TEK instance (geriye dönük uyum;
    // testler de gnubg.url override'ına uyar). GNUBG_HEAVY_URL=http://127.0.0.1:8093 verilince ağır
    // işler AYRI instance'a gider -> canlı bot (8092) bloklanmaz. Bkz gnubg-service/README.md.
    'heavy_url' => env('GNUBG_HEAVY_URL'),

    // AĞIR ANALİZ HAVUZU (çoğul): dedike heavy instance listesi, virgülle ayrılmış (or. 8098,8099).
    // reviewMatch/analyzeMatch/matchluck bu havuzu YÜK-DENGELİ (shuffle) + failover kullanır -> biri
    // düşse/restart olsa VE eşzamanlı iki review gelse bile Mat Analiz çalışır (heavy artık SPOF değil).
    // Boşsa tekil `heavy_url`e (o da boşsa `url`e) düşer -> geriye dönük uyum. Tüm dedike heavy düşerse
    // SON ÇARE arka plan havuzuna (analysis_urls) failover eder. Diagnostik uçlar (selfplay/cubetest/
    // rollouttest/lucktest) tekil `heavy_url`de kalır (idari; havuz gerekmez).
    'heavy_urls' => env('GNUBG_HEAVY_URLS', ''),

    // --- BOT SEVİYE SİSTEMİ (feature flag'ler; deploy'suz kapatma) ------------------------------
    // Level 11 (TavlaTV Grandmaster, 3-ply) ve Level 12 (TavlaTV Ultimate, adaptive 3->4-ply).
    // Kapalıysa istenen seviye 10'a kırpılır (bot yine oynar, sadece 2-ply). Sorun çıkarsa env ile
    // anında kapat + FPM restart.
    'level11_enabled' => (bool) env('GNUBG_LEVEL11_ENABLED', true),
    'level12_enabled' => (bool) env('GNUBG_LEVEL12_ENABLED', true),

    // Level 12 adaptive: 4-ply'a yükseltme eşiği (top-2 equity farkı < eşik -> yakın karar -> derinleş)
    // + toplam bot karar süresi sert duvarı (sn; dolarsa 3-ply sonucu kullanılır) + escalate ply.
    'level12_4ply_threshold' => (float) env('GNUBG_LEVEL12_4PLY_THRESHOLD', 0.040),
    'level12_max_seconds' => (float) env('GNUBG_LEVEL12_MAX_SECONDS', 10),
    'level12_escalate_plies' => (int) env('GNUBG_LEVEL12_ESCALATE_PLIES', 4),

    // Level 11/12 move-filter preset adı (python _MOVEFILTERS: 'normal' | 'large').
    'deep_movefilter' => env('GNUBG_DEEP_MOVEFILTER', 'large'),

    // --- MOTOR AUTHORITATIVE (Faz 4a/4b) ----------------------------------------------------
    // 'off'   = eski davranış (gnubg gösterilir).
    // 'admin' = admin maçlarda analiz YALNIZ motordan gelir; motor_review yoksa hata yüzer (gnubg'ye DÜŞMEZ).
    // 'all'   = HER maçta (herkese, Faz-4b) motor otoriter; motor-only, gnubg fallback YOK.
    'motor_authoritative' => env('GNUBG_MOTOR_AUTHORITATIVE', 'off'),

    // --- MOTOR RATING (Faz 5a) ---------------------------------------------------------------
    // 'off'   → eski davranış: PrRatingBonus ×2 ödülü yalnız gnubg_pr'ı okur.
    // 'admin' → motor_pr dolu ise COALESCE(motor_pr, gnubg_pr) kaynak olur; motor_pr NULL ise
    //           gnubg_pr'a düşer (non-admin fallback — ×2 ödülü KESİLMEZ).
    // 'all'   → COALESCE her maç için etkin (Faz-5b).
    // ÖNKOŞUL: motor_shadow=true + motor_shadow_admin_only=false (motor_pr birikmelidir).
    // Geri al: 'off' → bir sonraki değerlendirme gnubg_pr'a döner; var olan pr_rating_bonus'lar
    //          idempotency ile korunur.
    'motor_rating' => env('GNUBG_MOTOR_RATING', 'off'),

    // --- MOTOR CAREER (Faz 5b / Task-2 COALESCE) --------------------------------------------
    // 'off'   → eski davranış: career_pr + rank_window_pr yalnız gnubg_pr/pr_decisions okur.
    // 'admin' → COALESCE(motor_pr, gnubg_pr) per-maç; motor_pr NULL ise gnubg_pr'a düşer
    //           (non-admin fallback — career/rank KESİLMEZ). motor_shadow_admin_only=true iken
    //           motor_pr yalnız admin maçlarında bulunur → non-admin maçlar otomatik gnubg'den sayılır.
    // 'all'   → COALESCE her maç için (Faz-5b geniş).
    // Okuyucular `!== 'off'` ile kontrol eder: (bool)'off'===true BUG'ı YOKTUR.
    // Geri al: 'off' → bir sonraki recalc gnubg kaynaklarına döner; rank hemen düzelir.
    'motor_career' => env('GNUBG_MOTOR_CAREER', 'off'),

    // --- MOTOR SHADOW (Faz 3) ----------------------------------------------------------------
    // Yeni TavlaTV motorunun PR'ını gnubg ile paralel (shadow) hesapla; gösterilen PR DEĞIŞMEZ.
    // motor_shadow=true + motorHeavyBases() boş değil (motor_url VEYA motor_heavy_urls dolu) -> kapı; motor_shadow_admin_only=true ise yalnız admin maçları.
    'motor_url' => env('GNUBG_MOTOR_URL', ''),
    'motor_shadow' => (bool) env('GNUBG_MOTOR_SHADOW', false),
    'motor_shadow_admin_only' => (bool) env('GNUBG_MOTOR_SHADOW_ADMIN_ONLY', true),

    // --- MOTOR HAVUZ (A2) --------------------------------------------------------------------
    // Faz-3'ten (tekil motor_url) A2'ye (instance havuzu) geçiş; hepsi varsayılan ''.
    // motor_url_backup: ön plan yedekleri (virgüllü); motor_url ile birlikte foregroundBases.
    'motor_url_backup' => env('GNUBG_MOTOR_URL_BACKUP', ''),
    // motor_analysis_urls: arka plan (PR/analiz) havuzu (virgüllü); motorBackgroundBases.
    'motor_analysis_urls' => env('GNUBG_MOTOR_ANALYSIS_URLS', ''),
    // motor_heavy_urls: ağır analiz havuzu (virgüllü); motorHeavyBases; boşsa motor_url'e düşer.
    'motor_heavy_urls' => env('GNUBG_MOTOR_HEAVY_URLS', ''),
    // motor_units: systemd/supervisor birim adları (virgüllü); motorUnitNames.
    'motor_units' => env('GNUBG_MOTOR_UNITS', ''),

    // --- MOTOR BOT (Faz 6) -------------------------------------------------------------------
    // 'off'   → eski davranış (gnubg). 'admin' → yalnız insanı is_admin=true olan bot maçları
    // motora gider (admin-scoped test). 'all' → her bot maçı motora gider (herkese açık).
    // Motor havuzu down → null (sessiz gnubg fallback ASLA).
    'motor_bot' => env('GNUBG_MOTOR_BOT', 'off'),
];

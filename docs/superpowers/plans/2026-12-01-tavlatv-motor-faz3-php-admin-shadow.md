# TavlaTVMotor PHP Entegrasyon — Faz-3 (Admin-only Shadow) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Admin oyuncunun maçlarında, motor'un (8200) PR'ını gnubg'ninkinin YANINA (shadow, ek kolonlar) hesaplayıp depolamak ve karşılaştırma göstermek — kimsenin mevcut PR'ını DEĞİŞTİRMEDEN.

**Architecture:** Motor zaten gnubg-service sözleşmesini konuşuyor (Faz-1/2). Bu faz PHP tarafında SALT-EKLEYİCİ: yeni `motor_*` kolonları + bir `MotorShadowPrJob` (admin maçı için motorun `/reviewmatch`'ini çağırıp `AnalysisOrchestrator::prFromReviewLog` ile motor-EMG PR'ı çıkarır, `motor_*`'a yazar). `gnubg_pr`/`pr`/gösterilen hiçbir şey değişmez. "Yayına alma" (motor'u otoriter yapma / herkese açma) AYRI Faz-4'tür.

**Tech Stack:** Laravel 12, PHP 8.4, `php artisan test` (sqlite :memory:), Filament admin, queue `reviews` (database driver).

**Spec:** `docs/superpowers/specs/2026-12-01-tavlatv-motor-entegrasyon-design.md` (§6.2 PR=motor-EMG via reviewMatch, §6.4 kademeli, admin-only)

## Global Constraints

- **SALT-EKLEYİCİ / SIFIR-RİSK:** Bu faz `gnubg_pr`, `pr`, `gnubg_*`, gösterilen PR, rating, kariyer — HİÇBİRİNİ değiştirmez. Yalnız yeni `motor_*` kolonlarını yazar. Non-admin kullanıcılar ve mevcut davranış BİREBİR aynı kalır.
- **Motor PR kaynağı = motor-EMG:** `GnuBgClient::reviewMatch($mat, baseOverride=motor_url)` → log → `AnalysisOrchestrator::prFromReviewLog($log, $color)` (XG formülü, çöp-kalkanları dahil). Motor `/analyzematch`'te `statistics_match` YOK → Snowie yolu KULLANILMAZ.
- **Admin-gate:** yalnız admin maçları (self veya rakip `users.is_admin`). `GNUBG_MOTOR_SHADOW_ADMIN_ONLY=true` (varsayılan). Kapalıysa tüm maçlar (ileride).
- **Best-effort:** motor down/başarısız → sessizce çık (failed_jobs'a düşme, `$tries=1`), mevcut değerlere dokunma. `bootstrap/app.php` alarm guard'ı: bu job'u da muaf tut (Snowie gibi).
- **Kuyruk izolasyonu:** `reviews` kuyruğu (Snowie ile aynı), AMA ayrı `WithoutOverlapping` anahtarı (`motor-shadow-room:{code}`) — Snowie kilidiyle ÇAKIŞMAZ, ikisi paralel koşar.
- **Reuse:** `$mr->matText()` (gnubg ile AYNI .mat), `$mr->analysisHc()` (renk), `AnalysisOrchestrator::prFromReviewLog` — var olanları kullan, kopyalama.
- **Motor URL:** `config('gnubg.motor_url')` = `GNUBG_MOTOR_URL` (prod `http://127.0.0.1:8200`). Boşsa motor shadow KAPALI (geriye dönük).

## Review Focus

- **Motor down / boş yanıt:** `MotorShadowPrJob` sessizce çıkmalı (motor_* yazılmaz, gnubg_pr'a DOKUNULMAZ, alarm YOK). → Task 4 testi: reviewMatch null → job no-op, gnubg_pr değişmez.
- **Non-admin maç + admin_only=true:** motor job DISPATCH EDİLMEMELİ. → Task 5 testi: non-admin maç → dispatch yok; admin maç → dispatch var.
- **Motor log çöp/uyumsuz:** `prFromReviewLog` çöp-kalkanı (OBVIOUS/CHK_LOSS_MAX/CUBE_EQ_SANE) zaten var; absürt motor_pr yazılmamalı. → Task 4 testi: aşırı loss'lu log → motor_pr makul/null.
- **Oda 2-satır tutarlılığı:** room_code'lu maçta İKİ satıra renk-eşlemeli motor_pr (Snowie deseni). → Task 4 testi: iki satır doğru renkle yazılır.
- **reviewMatch baseOverride sızıntısı:** baseOverride verilince SADECE o base denenmeli (gnubg havuzuna düşmemeli — yoksa motor sanıp gnubg'ye gider). → Task 2 testi: override'da yalnız motor URL çağrılır.

---

## Dosya Yapısı

- `backend/config/gnubg.php` — `motor_url`, `motor_shadow`, `motor_shadow_admin_only` (modify).
- `backend/database/migrations/2026_12_01_..._add_motor_pr_to_match_results.php` — motor_* kolonlar (create).
- `backend/app/Services/GnuBg/GnuBgClient.php` — `reviewMatch`/`tryHeavy` `?string $baseOverride` (modify).
- `backend/app/Models/MatchResult.php` — `involvesAdmin(): bool` (modify).
- `backend/app/Jobs/MotorShadowPrJob.php` — shadow motor-EMG PR job (create).
- `backend/app/Http/Controllers/AuthController.php` + `app/Support/MatchFinalize.php` — dispatch gate (modify).
- `backend/app/Console/Commands/MotorShadowReport.php` — gnubg vs motor karşılaştırma raporu (create).
- `backend/app/Filament/Resources/MatchResultResource.php` — motor_* kolon gösterimi (modify).
- Testler: `backend/tests/Feature/MotorShadow*Test.php`.

---

### Task 1: Config + migration (motor_* kolonlar + config anahtarları)

**Files:**
- Modify: `backend/config/gnubg.php`
- Create: `backend/database/migrations/2026_12_01_120000_add_motor_pr_to_match_results.php`
- Test: `backend/tests/Feature/MotorShadowMigrationTest.php`

**Interfaces:**
- Produces: config `gnubg.motor_url` (env `GNUBG_MOTOR_URL`, default `''`), `gnubg.motor_shadow` (env `GNUBG_MOTOR_SHADOW`, bool default false), `gnubg.motor_shadow_admin_only` (env, bool default true). Kolonlar: `motor_pr`, `motor_checker_pr`, `motor_cube_pr`, `motor_opponent_pr`, `motor_opponent_checker_pr`, `motor_opponent_cube_pr` (decimal nullable), `motor_pr_at` (timestamp nullable) — hepsi `match_results`.

- [ ] **Step 1: Write the failing test** — migrate sonrası `Schema::hasColumn('match_results','motor_pr')` vb. 7 kolon true; `config('gnubg.motor_shadow_admin_only')===true`, `motor_shadow===false`, `motor_url===''` varsayılan.
- [ ] **Step 2: Run** `php artisan test --filter=MotorShadowMigrationTest` → FAIL.
- [ ] **Step 3: Implement** migration (nullable kolonlar, gnubg_pr ile aynı tip) + config 3 anahtar.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-shadow): config + motor_pr columns`

---

### Task 2: `GnuBgClient::reviewMatch` base override (motor'a yönlendir)

**Files:**
- Modify: `backend/app/Services/GnuBg/GnuBgClient.php`
- Test: `backend/tests/Feature/GnuBgReviewBaseOverrideTest.php`

**Interfaces:**
- Produces: `reviewMatch(string $mat, int $plies=2, ?string $progressKey=null, ?string $affinity=null, int $timeout=600, ?string $baseOverride=null): ?array` — `baseOverride` doluysa `tryHeavy`'ye tek-elemanlı havuz (`[baseOverride]`) geçer; gnubg heavy havuzuna DÜŞMEZ. `tryHeavy(string $path, array $payload, int $timeout, ?string $affinity=null, ?array $basesOverride=null)`.

- [ ] **Step 1: Write the failing test** — `Http::fake()` ile `reviewMatch($mat, 2, null, null, 600, 'http://127.0.0.1:8200')` çağrısı YALNIZ `http://127.0.0.1:8200/reviewmatch`'e POST atmalı (gnubg url'ine HİÇ). Override YOKKEN eski davranış (heavyBases) korunur.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** — `tryHeavy`'ye `?array $basesOverride=null` ekle: doluysa `$bases=$basesOverride` (heavyBases çağırma, affinity yok sayılır). `reviewMatch` `baseOverride!==null` ise `tryHeavy(..., [$baseOverride])`.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-shadow): reviewMatch baseOverride for motor routing`

---

### Task 3: Admin-maç gate (`MatchResult::involvesAdmin`)

**Files:**
- Modify: `backend/app/Models/MatchResult.php`
- Test: `backend/tests/Feature/MatchResultInvolvesAdminTest.php`

**Interfaces:**
- Produces: `involvesAdmin(): bool` — `user_id` VEYA `opponent_user_id`'ye karşılık gelen `users.is_admin` true ise true. `opponent_user_id` null ise yalnız `user_id`'ye bakar. (Tek `whereIn('id',[...])->where('is_admin',true)->exists()` sorgusu.)

- [ ] **Step 1: Write the failing test** — admin user'lı maç → true; iki non-admin → false; opponent_user_id null + admin owner → true; opponent admin + owner değil → true.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** `involvesAdmin()` (array_filter ids + `User::whereIn('id',$ids)->where('is_admin',true)->exists()`).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-shadow): MatchResult::involvesAdmin gate`

---

### Task 4: `MotorShadowPrJob` (motor-EMG PR → motor_* kolonlar)

**Files:**
- Create: `backend/app/Jobs/MotorShadowPrJob.php`
- Test: `backend/tests/Feature/MotorShadowPrJobTest.php`

**Interfaces:**
- Consumes: Task 1 kolonlar, Task 2 `reviewMatch(..baseOverride)`, `MatchResult::matText()`, `MatchResult::analysisHc()`, `AnalysisOrchestrator::prFromReviewLog($log,$color)`.
- Produces: `MotorShadowPrJob` (`__construct(int $matchResultId)`, `onQueue('reviews')`, `$tries=1`, `$timeout=300`, `WithoutOverlapping('motor-shadow-room:{code}')->dontRelease()`). `handle(?GnuBgClient $gnubg=null)`: motor_url boşsa çık; `$mat=matText()` boşsa çık; `reviewMatch($mat,2,null,null,600,motor_url)` null/`ok=false` ise çık (DOKUNMA); `$log=$res['log']`; oda satırları için (room_code varsa 2, yoksa 1) her satırın `analysisHc()` rengiyle `prFromReviewLog($log,$color)` → `motor_pr`/`motor_checker_pr`/`motor_cube_pr` (+ rakip renginden `motor_opponent_*`) + `motor_pr_at=now()`. **gnubg_pr/pr/gnubg_* ASLA yazılmaz.**

- [ ] **Step 1: Write the failing test** — `Http::fake` motor reviewMatch log'u (bilinen cands+loss+cube) döndürür; job sonrası `motor_pr` beklenen prFromReviewLog değerine eşit, `motor_pr_at` dolu, **`gnubg_pr` DEĞİŞMEDİ** (önceki değer korundu). Ayrı test: reviewMatch null → motor_pr null kalır + gnubg_pr korunur (no-op). Ayrı test: room_code'lu 2 satır renk-eşlemeli yazılır.
- [ ] **Step 2: Run** `php artisan test --filter=MotorShadowPrJobTest` → FAIL.
- [ ] **Step 3: Implement** `MotorShadowPrJob` (AnalyzeMatchSnowieJob desenini izle AMA yalnız motor_* yaz; prFromReviewLog kullan; motor_url=`config('gnubg.motor_url')`).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-shadow): MotorShadowPrJob (motor-EMG PR, additive)`

---

### Task 5: Dispatch gate (admin maçta + shadow açıkken dispatch)

**Files:**
- Create: `backend/app/Support/MotorShadow.php` (dispatch helper)
- Modify: `backend/app/Http/Controllers/AuthController.php` (Snowie dispatch yanı), `backend/app/Support/MatchFinalize.php` (Snowie dispatch yanı)
- Test: `backend/tests/Feature/MotorShadowDispatchTest.php`

**Interfaces:**
- Consumes: Task 3 `involvesAdmin`, Task 4 `MotorShadowPrJob`.
- Produces: `MotorShadow::dispatchIfEnabled(int $matchResultId): void` — `config('gnubg.motor_shadow')` false VEYA `motor_url` boş → no-op; `motor_shadow_admin_only` && !`$mr->involvesAdmin()` → no-op; aksi `MotorShadowPrJob::dispatch($matchResultId)`.

- [ ] **Step 1: Write the failing test** — `Queue::fake()`; motor_shadow=true + admin maç → `MotorShadowPrJob` pushed; non-admin maç → pushed DEĞİL; motor_shadow=false → pushed değil; motor_url boş → pushed değil.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** `MotorShadow::dispatchIfEnabled` + çağrısını AuthController maç-sonu Snowie dispatch bloğuna ve `MatchFinalize::run` döngüsüne ekle (Snowie dispatch'in hemen yanına, aynı guard altında).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-shadow): dispatch gate (admin-only)`

---

### Task 6: Karşılaştırma gösterimi (admin panel kolon + rapor komutu)

**Files:**
- Modify: `backend/app/Filament/Resources/MatchResultResource.php`
- Create: `backend/app/Console/Commands/MotorShadowReport.php`
- Test: `backend/tests/Feature/MotorShadowReportTest.php`

**Interfaces:**
- Consumes: Task 1 motor_* kolonlar.
- Produces: Filament MatchResult tablosunda `motor_pr` (+ gnubg_pr yanında, toggleable) kolonu. `tavla:motor-shadow-report` komutu: motor_pr DOLU admin maçlarını listeler — `gnubg_pr | motor_pr | Δ` + özet (N maç, ortalama |Δ|, max |Δ|, korelasyon). Shadow'un ne kadar yakın/uzak olduğunu gösterir (cutover kararı girdisi).

- [ ] **Step 1: Write the failing test** — motor_pr + gnubg_pr dolu birkaç MatchResult; `artisan('tavla:motor-shadow-report')` çıktısı satır sayısı + ortalama Δ içerir; Filament resource `motor_pr` kolonu tanımlı (resource column listesinde).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** Filament kolon (toggleable, default gizli) + `MotorShadowReport` komutu (whereNotNull motor_pr, gnubg_pr; Δ=motor_pr-gnubg_pr; tablo + istatistik).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-shadow): admin compare column + report command`

---

## Deploy / etkinleştirme (plan dışı, kullanıcı kontrolünde)
- Kod merge + `dist` DEĞİŞMEZ (backend-only); push → QD deploy (kullanıcı). Migration deploy'da koşar.
- Etkinleştir: `backend/.env` → `GNUBG_MOTOR_URL=http://127.0.0.1:8200`, `GNUBG_MOTOR_SHADOW=true` (admin_only varsayılan true) → `config:cache` + `queue:restart`. Kapatmak: `GNUBG_MOTOR_SHADOW=false`.
- Doğrula: bir admin maçı oyna → `motor_pr` dolar; `php artisan tavla:motor-shadow-report` ile gnubg vs motor karşılaştır.

## Kapsam dışı (Faz-4+)
- Motor'u admin maçlarında OTORİTER yapma (admin'in GÖRDÜĞÜ pr = motor_pr) — tek gösterim-flip'i.
- Herkese açma (admin_only=false) + instance havuzu büyütme.
- Otoriter PR'ı tüm sistemde motor-EMG'ye alma + geçmiş backfill + gnubg söküm (§6.1/§6.4).
- Canlı bot'un motora geçişi (ayrı; latency kabul edilirse).

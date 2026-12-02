# TavlaTVMotor instance havuzu (A2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Motor'u gnubg'nin 3-yönlü instance-havuzu desenine çevir (foreground/background/heavy, ~24 instance) — canlıyı FLİP ETMEDEN, Faz-4b/5 "herkese açma"nın ön-koşulu olarak.

**Architecture:** Motor adaptörü gnubg sözleşmesini konuşur → aynı `GnuBgClient` motor URL'lerini "ikinci backend" gibi havuz-yönetir. PHP tarafı `motor_*` config havuzları + `motor*Bases()` metotları (gnubg `*Bases()` ikizleri, paylaşımlı CSV-parse helper). `reviewMatch` baseOverride'ı dizi (havuz) kabul eder; Faz-3 shadow çağrısı tek `motor_url` yerine `motorHeavyBases()` havuzunu (shuffle+failover) kullanır. Sunucu tarafı: provision script N explicit supervisor program bloğu üretir.

**Tech Stack:** Laravel 12 (PHP 8.4), `GnuBgClient` (Http pool), supervisor (bash provision), pytest-yok (PHP `php artisan test`, sqlite :memory:).

**Spec:** `docs/superpowers/specs/2026-12-02-tavlatv-motor-instance-havuzu-design.md`

## Global Constraints

- **ADD-ONLY / geriye dönük:** tüm `motor_*` config boş varsayılan. Boşken sistem Faz-3 öncesi gibi davranır; hiçbir mevcut PR/gnubg_pr/rating/gösterim değişmez.
- **Faz-3 bit-bit uyumu:** `motor_url` set + `motor_heavy_urls` boş → `motorHeavyBases()` = `[motor_url]` → tek-instance, Faz-3 ile AYNI sonuç.
- **SPOF yok:** motor havuzunda bir instance down → failover (`tryHeavy` zaten DOWN instance'ı atlar).
- **Secret güvenliği:** `GNUBG_SECRET` koda/log'a gömülmez; provision'da `%` veya `"` içeren secret → fail-closed (exit, mevcut guard korunur).
- **Port bloğu:** motor 8200 bazlı (8200-8223 varsayılan 24). gnubg 8092-8122'ye dokunulmaz.
- **DRY:** gnubg ve motor base metotları ortak CSV-parse helper'ı paylaşır; gnubg davranışı refactor sonrası AYNI (mevcut testler guard).

## Review Focus

- **motor_url set + heavy boş (Faz-3 geçişi):** `motorHeavyBases()` `[motor_url]` dönmeli, shadow PR Faz-3 ile birebir aynı. → Task 1 + Task 3 testleri.
- **Havuzda bir instance DOWN:** `reviewMatch(pool)` down olanı atlayıp ayakta olana failover etmeli (SPOF yok). → Task 2 testi (`tryHeavy` dizi override ile failover).
- **Tüm motor config boş:** `motorHeavyBases()` `[]` → dispatch gate + job no-op (best-effort, SAHTE 0 PR yazma). → Task 1 + Task 3 testleri.
- **gnubg havuz regresyonu:** CSV-parse helper'a refactor sonrası `foregroundBases/backgroundBases/heavyBases` eski sonucu vermeli. → Task 1 testi (mevcut gnubg testleri de yeşil kalmalı).
- **Provision bozuk secret:** `%`/`"` içeren secret → conf üretimi exit (supervisor `environment=` bozulmasın). → Task 4 testi.

---

### Task 1: Motor havuz config + GnuBgClient motor base metotları

**Files:**
- Modify: `backend/config/gnubg.php` (motor bölümü ~80-84 satır)
- Modify: `backend/app/Services/GnuBg/GnuBgClient.php` (yeni private `parseCsvBases` + 4 motor metodu; mevcut `foregroundBases/backgroundBases/heavyBases` helper'a refactor)
- Test: `backend/tests/Feature/MotorPoolBasesTest.php`

**Interfaces:**
- Produces:
  - config anahtarları: `gnubg.motor_url_backup`, `gnubg.motor_analysis_urls`, `gnubg.motor_heavy_urls`, `gnubg.motor_units` (env: `GNUBG_MOTOR_URL_BACKUP`, `GNUBG_MOTOR_ANALYSIS_URLS`, `GNUBG_MOTOR_HEAVY_URLS`, `GNUBG_MOTOR_UNITS`; hepsi `''` varsayılan).
  - `GnuBgClient::motorForegroundBases(): array` — `[motor_url]` + `motor_url_backup` (rtrim, boşlar atılı).
  - `GnuBgClient::motorBackgroundBases(): array` — `motor_analysis_urls` CSV.
  - `GnuBgClient::motorHeavyBases(?string $affinity = null): array` — `motor_heavy_urls` CSV havuzu; boşsa `motor_url` set ise `[motor_url]` yoksa `[]`; >1 ise affinity(crc32 home) veya shuffle; sonra `motorBackgroundBases()` son-çare eklenir (unique). HEPSİ boşsa `[]`.
  - `GnuBgClient::motorUnitNames(): array` — `motor_units` CSV (trim, url-değil).
  - `GnuBgClient::parseCsvBases(?string $csv): array` (private) — `explode(',')` → trim → rtrim('/') → boşları at.

- [ ] **Step 1: Write the failing test** `backend/tests/Feature/MotorPoolBasesTest.php`

```php
// motorHeavyBases: hepsi boş -> [] (guard)
public function test_motor_heavy_bases_empty_when_unconfigured(): void {
    config(['gnubg.motor_url' => '', 'gnubg.motor_heavy_urls' => '', 'gnubg.motor_analysis_urls' => '']);
    $this->assertSame([], app(GnuBgClient::class)->motorHeavyBases());
}
// Faz-3 uyumu: motor_url set + heavy bos -> [motor_url]
public function test_motor_heavy_bases_falls_back_to_motor_url(): void {
    config(['gnubg.motor_url' => 'http://127.0.0.1:8200', 'gnubg.motor_heavy_urls' => '', 'gnubg.motor_analysis_urls' => '']);
    $this->assertSame(['http://127.0.0.1:8200'], app(GnuBgClient::class)->motorHeavyBases());
}
// havuz + background son-care
public function test_motor_heavy_bases_pool_plus_background(): void {
    config([
        'gnubg.motor_heavy_urls' => 'http://127.0.0.1:8216,http://127.0.0.1:8217',
        'gnubg.motor_analysis_urls' => 'http://127.0.0.1:8204',
    ]);
    $bases = app(GnuBgClient::class)->motorHeavyBases();
    sort($bases);
    $this->assertSame(['http://127.0.0.1:8204','http://127.0.0.1:8216','http://127.0.0.1:8217'], $bases);
}
// foreground + background + units
public function test_motor_foreground_background_units(): void {
    config([
        'gnubg.motor_url' => 'http://127.0.0.1:8200/', 'gnubg.motor_url_backup' => 'http://127.0.0.1:8201',
        'gnubg.motor_analysis_urls' => 'http://127.0.0.1:8204,http://127.0.0.1:8205',
        'gnubg.motor_units' => 'tavlatv-motor-8200,tavlatv-motor-8201',
    ]);
    $c = app(GnuBgClient::class);
    $this->assertSame(['http://127.0.0.1:8200','http://127.0.0.1:8201'], $c->motorForegroundBases());
    $this->assertSame(['http://127.0.0.1:8204','http://127.0.0.1:8205'], $c->motorBackgroundBases());
    $this->assertSame(['tavlatv-motor-8200','tavlatv-motor-8201'], $c->motorUnitNames());
}
// REGRESYON: gnubg heavyBases refactor sonrasi degismez
public function test_gnubg_heavy_bases_unchanged(): void {
    config(['gnubg.heavy_urls' => 'http://127.0.0.1:8098,http://127.0.0.1:8099', 'gnubg.analysis_urls' => '']);
    $bases = app(GnuBgClient::class)->heavyBases();
    sort($bases);
    $this->assertSame(['http://127.0.0.1:8098','http://127.0.0.1:8099'], $bases);
}
```

- [ ] **Step 2: Run** `cd backend && php artisan test --filter=MotorPoolBasesTest` → FAIL (motor* metotları yok).

- [ ] **Step 3: config/gnubg.php**'e 4 anahtar ekle (mevcut `motor_url` satırının yanına), hepsi `env(..., '')`.

- [ ] **Step 4: GnuBgClient**'e `parseCsvBases` private helper ekle; `backgroundBases`/`foregroundBases`(backup kısmı)/`heavyBases`(pool parse kısmı) bu helper'a refactor (davranış aynı); 4 motor metodunu ekle. `motorHeavyBases` `heavyBases` mantığını izler AMA boş→`motor_url`→`[]` (gnubg'deki `?: url` zorunlu-fallback YOK).

- [ ] **Step 5: Run** `php artisan test --filter=MotorPoolBasesTest` → PASS. Ayrıca mevcut gnubg havuz testleri: `php artisan test --filter=GnuBg` → PASS (regresyon yok).

- [ ] **Step 6: Commit** `feat(motor-pool): config motor_* havuzlari + GnuBgClient motor*Bases metotlari`

---

### Task 2: reviewMatch baseOverride dizi (havuz) kabul etsin

**Files:**
- Modify: `backend/app/Services/GnuBg/GnuBgClient.php:552-568` (`reviewMatch` imzası + `$override` kurulumu)
- Test: `backend/tests/Feature/GnuBgReviewBaseOverrideTest.php` (mevcut; dizi senaryosu EKLE)

**Interfaces:**
- Consumes: `tryHeavy($path,$payload,$timeout,$affinity,?array $basesOverride)` (Task-öncesi mevcut).
- Produces: `reviewMatch(string $mat, int $plies = 2, ?string $progressKey = null, ?string $affinity = null, int $timeout = 600, string|array|null $baseOverride = null)` — dizi verilirse DOĞRUDAN bases listesi (failover), string eskisi gibi `[string]`, null → gnubg heavy.

- [ ] **Step 1: Write the failing test** (mevcut dosyaya ekle)

```php
// dizi override: TÜM havuz tryHeavy'ye gider, ilki down ise ikinciye failover
public function test_review_match_array_override_fails_over(): void {
    Http::fake([
        '127.0.0.1:8216/*' => Http::response(null, 500),           // down
        '127.0.0.1:8217/*' => Http::response(['ok' => true, 'log' => []], 200),
    ]);
    $res = app(GnuBgClient::class)->reviewMatch('mat', 2, null, null, 600,
        ['http://127.0.0.1:8216', 'http://127.0.0.1:8217']);
    $this->assertTrue($res['ok']);
    Http::assertSent(fn ($r) => str_contains($r->url(), '8217'));
}
```

- [ ] **Step 2: Run** `php artisan test --filter=GnuBgReviewBaseOverride` → FAIL (dizi `[$baseOverride]` içine sarılıp tek `Array` string'i olur / tip hatası).

- [ ] **Step 3:** `reviewMatch` imzasını `string|array|null $baseOverride`'a çevir; `$override = is_array($baseOverride) ? array_values(array_filter($baseOverride)) : ($baseOverride !== null && $baseOverride !== '' ? [$baseOverride] : null);`

- [ ] **Step 4: Run** `php artisan test --filter=GnuBgReviewBaseOverride` → PASS (dizi + mevcut string senaryoları).

- [ ] **Step 5: Commit** `feat(motor-pool): reviewMatch baseOverride dizi (havuz) kabul etsin`

---

### Task 3: MotorShadow gate + MotorShadowPrJob havuzu kullansın

**Files:**
- Modify: `backend/app/Support/MotorShadow.php:18` (gate: `motor_url===''` → `motorHeavyBases()===[]`)
- Modify: `backend/app/Jobs/MotorShadowPrJob.php:52-55,74` (guard + reviewMatch çağrısı havuz dizisi)
- Test: `backend/tests/Feature/MotorShadowDispatchTest.php` + `MotorShadowPrJobTest.php` (mevcut; havuz senaryoları ekle)

**Interfaces:**
- Consumes: `GnuBgClient::motorHeavyBases()` (Task 1), `reviewMatch(..., array $baseOverride)` (Task 2).

- [ ] **Step 1: Write the failing tests**

```php
// MotorShadowDispatchTest: motor_heavy_urls set + motor_url BOS -> yine dispatch (Faz-4 gecisi)
public function test_dispatches_with_heavy_pool_only(): void {
    config(['gnubg.motor_shadow' => true, 'gnubg.motor_shadow_admin_only' => false,
            'gnubg.motor_url' => '', 'gnubg.motor_heavy_urls' => 'http://127.0.0.1:8216']);
    Queue::fake();
    MotorShadow::dispatchIfEnabled($mr->id);   // mevcut testteki kurulum deseniyle
    Queue::assertPushed(MotorShadowPrJob::class);
}
// tum motor config bos -> dispatch YOK (mevcut davranis korunur)
public function test_no_dispatch_when_all_empty(): void {
    config(['gnubg.motor_shadow' => true, 'gnubg.motor_url' => '', 'gnubg.motor_heavy_urls' => '', 'gnubg.motor_analysis_urls' => '']);
    Queue::fake();
    MotorShadow::maybeDispatch($mr->id);
    Queue::assertNotPushed(MotorShadowPrJob::class);
}
```
```php
// MotorShadowPrJobTest: job reviewMatch'i HAVUZ dizisiyle cagirir; motor_url-only -> [motor_url] (Faz-3)
public function test_job_calls_reviewmatch_with_pool(): void {
    config(['gnubg.motor_url' => 'http://127.0.0.1:8200', 'gnubg.motor_heavy_urls' => 'http://127.0.0.1:8216,http://127.0.0.1:8217']);
    $gnubg = $this->mock(GnuBgClient::class);
    $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8216','http://127.0.0.1:8217']);
    $gnubg->shouldReceive('reviewMatch')->withArgs(fn ($mat,$p,$pk,$aff,$to,$base) => is_array($base) && in_array('http://127.0.0.1:8216',$base,true))->andReturn(['ok'=>true,'log'=>[]]);
    (new MotorShadowPrJob($mr->id))->handle($gnubg);  // mevcut testteki MatchResult kurulumuyla
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorShadow` → yeni testler FAIL.

- [ ] **Step 3:** `MotorShadow::maybeDispatch` gate'ini `config('gnubg.motor_shadow')` + `app(GnuBgClient::class)->motorHeavyBases() !== []`'e çevir (admin_only kontrolü AYNI kalır). `MotorShadowPrJob::handle`: `$gnubg = $gnubg ?? app(...)`, `$bases = $gnubg->motorHeavyBases(); if (empty($bases)) return;`, çağrı `$gnubg->reviewMatch($mat,2,null,null,600,$bases)`.

- [ ] **Step 4: Run** `php artisan test --filter=MotorShadow` → PASS (yeni + mevcut; Faz-3 motor_url-only senaryoları korunur).

- [ ] **Step 5: Commit** `feat(motor-pool): shadow gate+job motorHeavyBases havuzunu kullansin`

---

### Task 4: Provision script N-instance 3-havuz conf üretsin

**Files:**
- Modify: `deploy/provision-tavlatv-motor.sh` (step 5 conf üretimi: statik dosya+awk → in-script loop)
- Test: `deploy/tests/test_motor_conf_gen.sh` (yeni, bash; `EMIT_ONLY=1` dry-run çıktısını grep'ler)

**Interfaces:**
- Produces: `EMIT_ONLY=1` env'inde script conf'u STDOUT'a yazıp çıkar (sudo/supervisorctl YOK). Env: `MOTOR_FG_N`(4), `MOTOR_BG_N`(12), `MOTOR_HEAVY_N`(8), `MOTOR_BASE`(8200). Portlar bitişik: fg `BASE..BASE+FG_N-1`, bg sonraki `BG_N`, heavy sonraki `HEAVY_N`. Her port için `[program:tavlatv-motor-<port>]` + `[group:tavlatv-motor]` `programs=` listesi.

- [ ] **Step 1: Write the failing test** `deploy/tests/test_motor_conf_gen.sh`

```bash
#!/bin/bash
set -e
OUT=$(EMIT_ONLY=1 MOTOR_FG_N=2 MOTOR_BG_N=3 MOTOR_HEAVY_N=1 MOTOR_BASE=8200 \
      GNUBG_SECRET_OVERRIDE=testsecret bash deploy/provision-tavlatv-motor.sh)
# 6 program blogu, portlar 8200-8205
[ "$(echo "$OUT" | grep -c '^\[program:tavlatv-motor-')" = "6" ] || { echo FAIL blok sayisi; exit 1; }
echo "$OUT" | grep -q '\[program:tavlatv-motor-8205\]' || { echo FAIL port 8205; exit 1; }
echo "$OUT" | grep -q 'TAVLATV_MOTOR_PORT="8200"' || { echo FAIL port env; exit 1; }
echo "$OUT" | grep -q 'PYTHONIOENCODING="utf-8"' || { echo FAIL pyio; exit 1; }
echo "$OUT" | grep -q 'programs=tavlatv-motor-8200,.*tavlatv-motor-8205' || { echo FAIL group; exit 1; }
# fail-closed: bozuk secret
if EMIT_ONLY=1 MOTOR_FG_N=1 MOTOR_BG_N=0 MOTOR_HEAVY_N=0 GNUBG_SECRET_OVERRIDE='bad%secret' bash deploy/provision-tavlatv-motor.sh 2>/dev/null; then
  echo FAIL bozuk secret kabul edildi; exit 1; fi
echo PASS
```
(Not: `GNUBG_SECRET_OVERRIDE` test-kancası — script secret'i normalde `.env`'den okur; `EMIT_ONLY` modunda bu env verilirse onu kullanır, böylece sunucusuz test edilir.)

- [ ] **Step 2: Run** `bash deploy/tests/test_motor_conf_gen.sh` → FAIL (script tek-port, EMIT_ONLY yok).

- [ ] **Step 3:** `provision-tavlatv-motor.sh` step 5'i yeniden yaz: secret al (`.env` veya `EMIT_ONLY`'de `GNUBG_SECRET_OVERRIDE`) → `%`/`"` fail-closed guard (mevcut) → port listesini N'lerden üret → her port için program bloğu + group `programs=` satırı yaz → `EMIT_ONLY=1` ise STDOUT'a yazıp exit, değilse mevcut `sudo cp` + reread/update/restart. Secret substitution awk-ENVIRON deseni (mevcut) her bloğa.

- [ ] **Step 4: Run** `bash deploy/tests/test_motor_conf_gen.sh` → PASS.

- [ ] **Step 5: Commit** `feat(motor-pool): provision N-instance 3-havuz supervisor conf uretir`

---

## Aktivasyon (kod DEĞİL — sunucu adımı, deploy sonrası KULLANICI/elle)

Kod merge+deploy olduktan sonra motor havuzu şu adımlarla açılır (A2 kapsamı DIŞI, Faz-4b tetiği):
1. Sunucuda: `MOTOR_FG_N=4 MOTOR_BG_N=12 MOTOR_HEAVY_N=8 bash provision-tavlatv-motor.sh` → 24 instance RUNNING (8200-8223), her port `/health` 200.
2. `backend/.env`: `GNUBG_MOTOR_ANALYSIS_URLS=http://127.0.0.1:8204,...,8215`, `GNUBG_MOTOR_HEAVY_URLS=http://127.0.0.1:8216,...,8223`, `GNUBG_MOTOR_UNITS=tavlatv-motor-8200,...` → `config:cache` + `queue:restart` + php-fpm restart.
3. Doğrula: eşzamanlı 3 reviewmatch'in seri değil paralel koştuğu (throughput ölçümü tek-instance vs havuz).

## Kapsam dışı (not — ayrı küçük iş)

- **ServiceStatus Filament motor-lambaları + `services:watch` motor izleme:** `motorUnitNames()` verisi Task 1'de hazır; widget/komut entegrasyonu throughput'tan bağımsız → A2'ye dahil DEĞİL, istenirse ayrı mini-plan.
- **foreground havuzu (canlı bot):** instance'lar koşar ama `motor_url` dışında kullanılmaz (Faz-6 bot-to-motor'a kadar BOŞ).

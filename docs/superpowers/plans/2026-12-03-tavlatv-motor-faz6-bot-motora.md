# TavlaTVMotor Faz-6 — canlı bot'u motora (gnubg-fallback YOK) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Canlı bot rakibin hamle + küp kararları `gnubg.motor_bot` bayrağı açıkken TavlaTVMotor havuzuna (gnubg fallback'i OLMADAN) gitsin; bayrak kapalıyken bit-bit mevcut gnubg davranışı kalsın.

**Architecture:** Adaptör deseni — motor gnubg `/analyze` sözleşmesini birebir konuşur. Yeni `GnuBgClient::analyzeBot()` bayrağa göre motor havuzu (`motorForegroundBases()`) ya da gnubg `analyze()`'e yönlendirir. `BotMoveService`'in 3 analyze çağrısı bu metoda geçer; çevredeki parse/null-işleme mantığı değişmez.

**Tech Stack:** Laravel 12, PHP 8.4, `Illuminate\Support\Facades\Http` (+ `Http::fake` testlerde), PHPUnit/`php artisan test` (sqlite :memory:).

**Spec:** `docs/superpowers/specs/2026-12-03-tavlatv-motor-faz6-bot-motora-design.md`

## Global Constraints

- **Worktree MAIN'den (319cb8a60) açılır.** Ana checkout `motor-perf-movefilter` dalında — A2 (`motorForegroundBases`/`motor_url_backup`) + 4a/5a/5b İMPLEMENTASYONU yalnız main'de. Yanlış daldan açılan worktree'de `analyzeBot`'un dayandığı metotlar bulunmaz.
- Bayrak KAPALI (default) → mevcut davranış BİT-BİT korunur (gnubg); hiçbir regresyon.
- Bayrak AÇIK → bot analyze'ı YALNIZ motor foreground havuzunu (`motorForegroundBases()`) vurur; gnubg bazı ve motor background (PR/heal) havuzu LİSTEYE GİRMEZ. gnubg'ye SESSİZ FALLBACK YASAK.
- Motor sözleşmesi gnubg ile birebir → BotMoveService parse/eşleştirme/null-işleme POLİTİKASI değişmez (yalnız PR kaynağı değişir).
- `php artisan test` sqlite :memory:; dış ağ YOK → tüm analyze testleri `Http::fake` ile.
- Türkçe kod yorumları (mevcut dosya üslubu).

## Review Focus

- Bayrak açık + motor havuzu tümü down → bot gnubg'ye SESSİZCE düşmemeli → hamle yolunda null→`BotUnavailableException`, gnubg base HİÇ çağrılmadı. (Task 2 testi: motor fake 500 + `Http::assertNotSent` gnubg base.)
- Bayrak kapalı → analyzeBot `analyze()` ile bit-bit aynı (gnubg bazları, mevcut davranış). (Task 1 regresyon testi.)
- Küp (162/249) null → mevcut güvenli-varsayılan KORUNUR (Faz-6 yalnız pool'u swap eder, null-politikasını değil). (Task 2 testi: motor cube null → istisna DEĞİL, mevcut akış.)
- Motor havuzu yapılandırılmamış (`motor_url=''`) + bayrak açık → `motorForegroundBases()` `[]` → null → `Log::warning('bot.motor-no-bases')` + BotUnavailable; sessiz gnubg YOK. (Task 1 testi: boş config + flag on → `[]`, uyarı.)
- Motor background (PR/heal) havuzu canlı bota karışmamalı → analyzeBot YALNIZ foreground. (Task 1 testi: `motor_analysis_urls` set edilse bile çağrılmaz.)

---

### Task 1: `GnuBgClient::analyzeBot` + `gnubg.motor_bot` bayrağı

**Files:**
- Modify: `backend/config/gnubg.php` (motor flag bloğuna `motor_bot` ekle)
- Modify: `backend/app/Services/GnuBg/GnuBgClient.php` (yeni `analyzeBot()`, `analyze()`'in ~288. satırdaki yanına)
- Test: `backend/tests/Feature/MotorBotAnalyzeTest.php` (yeni)

**Interfaces:**
- Consumes: `motorForegroundBases(): array` (main:100), `analyze(array $position): ?array` (main:288), `tryAnalyze(array $bases, array $position): ?array` (main, private).
- Produces: `public function analyzeBot(array $position): ?array` — BotMoveService (Task 2) bunu çağırır.

- [ ] **Step 1: Config — `motor_bot` bayrağı**

`backend/config/gnubg.php` motor bloğuna ekle:
```php
'motor_bot' => (bool) env('GNUBG_MOTOR_BOT', false),
```

- [ ] **Step 2: Failing test dosyası**

`backend/tests/Feature/MotorBotAnalyzeTest.php` oluştur. Testler (`Http::fake` + `config()->set` ile):

```php
// flag off → gnubg havuzu (analyze() ile aynı yol)
public function test_flag_off_uses_gnubg_pool(): void
{
    config()->set('gnubg.motor_bot', false);
    config()->set('gnubg.url', 'http://127.0.0.1:8092');
    config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');
    Http::fake([
        '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [['move' => '8/5 6/5']]]]),
        '127.0.0.1:8200/analyze' => Http::response('motor should not be called', 500),
    ]);
    $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [3, 1]]);
    $this->assertSame('8/5 6/5', $res['result']['hint'][0]['move']);
    Http::assertSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
}

// flag on → YALNIZ motor; gnubg HİÇ çağrılmaz
public function test_flag_on_uses_motor_only_no_gnubg(): void
{
    config()->set('gnubg.motor_bot', true);
    config()->set('gnubg.url', 'http://127.0.0.1:8092');
    config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');
    config()->set('gnubg.motor_analysis_urls', 'http://127.0.0.1:8204'); // PR havuzu — karışmamalı
    Http::fake([
        '127.0.0.1:8200/analyze' => Http::response(['result' => ['hint' => [['move' => '24/18 13/11']]]]),
        '*' => Http::response('unexpected', 500),
    ]);
    $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [6, 2]]);
    $this->assertSame('24/18 13/11', $res['result']['hint'][0]['move']);
    Http::assertSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '8204')); // background havuzu değil
}

// flag on + motor down → null (gnubg'ye düşmez)
public function test_flag_on_motor_down_returns_null_no_gnubg_fallback(): void
{
    config()->set('gnubg.motor_bot', true);
    config()->set('gnubg.url', 'http://127.0.0.1:8092');
    config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');
    Http::fake([
        '127.0.0.1:8200/analyze' => Http::response('down', 500),
        '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [['move' => 'x']]]]),
    ]);
    $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [1, 1]]);
    $this->assertNull($res);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
}

// flag on + motor yapılandırılmamış → null + uyarı
public function test_flag_on_empty_motor_pool_returns_null_with_warning(): void
{
    config()->set('gnubg.motor_bot', true);
    config()->set('gnubg.motor_url', '');
    config()->set('gnubg.motor_url_backup', '');
    Log::spy();
    Http::fake(['*' => Http::response('x', 500)]);
    $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [2, 2]]);
    $this->assertNull($res);
    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains((string) $m, 'bot.motor-no-bases'))->once();
}
```
Gerekli `use`: `App\Services\GnuBg\GnuBgClient`, `Illuminate\Support\Facades\Http`, `Illuminate\Support\Facades\Log`.

- [ ] **Step 3: Testleri çalıştır — FAIL (analyzeBot yok)**

Run: `cd backend && php artisan test --filter=MotorBotAnalyzeTest`
Expected: FAIL — `Call to undefined method ...::analyzeBot()`.

- [ ] **Step 4: `analyzeBot()` implement et**

`GnuBgClient.php` içinde `analyze()`'in hemen ardına ekle. Mantık:
- `if (! config('gnubg.motor_bot')) return $this->analyze($position);` (gnubg yolu, bit-bit).
- Açıkken: `$fg = $this->motorForegroundBases();`
  - `if ($fg === []) { Log::warning('bot.motor-no-bases', [...]); return null; }`
  - `if (count($fg) > 1) shuffle($fg);`
  - `return $this->tryAnalyze($fg, $position);` (YALNIZ motor foreground; background/gnubg YOK).
- `Log` facade import (dosyada muhtemelen zaten var — yoksa ekle).

- [ ] **Step 5: Testleri çalıştır — PASS**

Run: `cd backend && php artisan test --filter=MotorBotAnalyzeTest`
Expected: PASS (4 test).

- [ ] **Step 6: Commit**

```bash
git add backend/config/gnubg.php backend/app/Services/GnuBg/GnuBgClient.php backend/tests/Feature/MotorBotAnalyzeTest.php
git commit -m "feat(motor-faz6): GnuBgClient::analyzeBot — motor-only bot havuzu (gnubg fallback YOK) + motor_bot bayrağı"
```

---

### Task 2: `BotMoveService` 3 analyze çağrısı → `analyzeBot`

**Files:**
- Modify: `backend/app/Services/BotMoveService.php` (satır ~76, ~162, ~249: `$this->gnubg->analyze(` → `$this->gnubg->analyzeBot(`)
- Test: `backend/tests/Feature/BotMoveServiceMotorTest.php` (yeni) — mevcut `BotMoveServiceTest` deseni örnek alınır

**Interfaces:**
- Consumes: `GnuBgClient::analyzeBot(array $position): ?array` (Task 1).

- [ ] **Step 1: Failing test**

`backend/tests/Feature/BotMoveServiceMotorTest.php` oluştur. Mevcut `tests/Feature/BotMoveServiceTest.php`'yi referans al (state/sm kurulumu, validator). Testler:

```php
// flag on → bot motor havuzundan hamle seçer (motor hint'i kullanılır)
public function test_flag_on_bot_uses_motor_pool(): void
// config motor_bot=true + motor_url=8200; Http::fake 8200/analyze → geçerli hint;
// chooseSteps(...) boş olmayan adım döner; Http::assertSent 8200, assertNotSent 8092.

// flag on + motor down → hamle yolunda BotUnavailableException (gnubg'ye düşmez)
public function test_flag_on_motor_down_throws_bot_unavailable(): void
// 8200/analyze → 500; chooseSteps birden fazla legal move olan state'te → expectException(BotUnavailableException::class);
// Http::assertNotSent 8092.

// flag off → mevcut gnubg davranışı (regresyon; 8092 çağrılır)
public function test_flag_off_bot_uses_gnubg(): void
// motor_bot=false; 8092/analyze → hint; chooseSteps adım döner; Http::assertSent 8092.
```
Gerekli `use`: `App\Exceptions\BotUnavailableException` (mevcut sınıf), `Http`, `GnuBgClient` ya da `BotMoveService` app() ile.
Not: Tek legal move olan state gnubg'yi atlar (satır 57-59) → testlerde BİRDEN FAZLA legal move olan state kur (açılış 3-1 gibi).

- [ ] **Step 2: Testleri çalıştır — FAIL**

Run: `cd backend && php artisan test --filter=BotMoveServiceMotorTest`
Expected: FAIL — bot hâlâ `analyze()` (gnubg) çağırıyor → flag-on testinde 8092 vurulur / motor 8200 vurulmaz.

- [ ] **Step 3: 3 çağrıyı değiştir**

`BotMoveService.php` içinde `$this->gnubg->analyze(` geçen 3 yeri (chooseSteps ~76, bestLegalByGnubg ~162, cube metodu ~249) `$this->gnubg->analyzeBot(` yap. **Çevredeki hiçbir mantık değişmez** (null→BotUnavailable hamle yolunda; null→güvenli-varsayılan küp yolunda — Ç1 korunur). `grep -n '\->gnubg->analyze(' app/Services/BotMoveService.php` ile TAM 3 eşleşme doğrula (analyzeBackground/analyzeBot DEĞİL).

- [ ] **Step 4: Testleri çalıştır — PASS**

Run: `cd backend && php artisan test --filter=BotMoveServiceMotorTest`
Expected: PASS.

- [ ] **Step 5: Regresyon — mevcut bot testleri**

Run: `cd backend && php artisan test --filter=BotMoveServiceTest`
Expected: PASS (flag default false → bit-bit gnubg; mevcut testler değişmeden yeşil).

- [ ] **Step 6: Commit**

```bash
git add backend/app/Services/BotMoveService.php backend/tests/Feature/BotMoveServiceMotorTest.php
git commit -m "feat(motor-faz6): BotMoveService 3 analyze cagrisi -> analyzeBot (bot motora, bayrakli)"
```

---

### Task 3: admin-scoping — bayrak `off|admin|all` + `useMotor` resolver

**Amaç:** motor-bot'u admin-only test edilebilir yap (kullanıcı "test first, sonra herkes" kuralı). `motor_bot` bool→`off|admin|all`; `admin`→yalnız insanı `is_admin` olan bot maçı motora.

**Files:**
- Modify: `backend/config/gnubg.php` (`motor_bot` → string `off|admin|all`, default `off`)
- Modify: `backend/app/Services/GnuBg/GnuBgClient.php` (`analyzeBot` imzası → `(array, bool $useMotor)`, saf router; config-okuması KALKAR)
- Modify: `backend/app/Services/BotMoveService.php` (private `useMotor(?int)` resolver; `chooseSteps`/`chooseCube` `?int $humanUserId`; 3 analyzeBot çağrısı `$useMotor` geçer)
- Modify: `backend/app/Http/Controllers/RoomController.php` (5457 chooseSteps, 4867 + 5416 chooseCube → `$room->p1_user_id` geç)
- Modify: `backend/app/Console/Commands/TourneyBots.php` (543 chooseSteps → `null` geç)
- Test: `backend/tests/Feature/MotorBotAnalyzeTest.php` (analyzeBot bool router'a göre güncelle) + yeni `backend/tests/Feature/MotorBotAdminScopeTest.php`

**Interfaces:**
- `GnuBgClient::analyzeBot(array $position, bool $useMotor): ?array` — `!$useMotor`→`$this->analyze()` (gnubg); aksi→motor foreground (`motorForegroundBases()`, shuffle, boş→`Log::warning('bot.motor-no-bases')`+null, `tryAnalyze`). gnubg fallback YOK.
- `BotMoveService::chooseSteps(array $state, array $sm, int $level, ?int $humanUserId = null)` + `chooseCube(..., ?int $humanUserId = null)` (mevcut imzaya trailing param — çağıranlar güncellenir).
- private `BotMoveService::useMotor(?int $humanUserId): bool` — `off`→false; `all`→true; `admin`→`$humanUserId && User::whereKey($humanUserId)->where('is_admin',true)->exists()`.

- [ ] **Step 1: Failing testler**

`MotorBotAdminScopeTest` (Http::fake + config()->set + User factory):
```php
// admin mode + human is_admin → motor (8200), gnubg(8092) vurulmaz
public function test_admin_mode_admin_human_uses_motor(): void
// config motor_bot='admin'; $admin=User::factory()->create(['is_admin'=>true]); bot room p1=$admin;
// chooseSteps(..., $admin->id) → Http::assertSent 8200, assertNotSent 8092.

// admin mode + human NON-admin → gnubg (motor ASLA)
public function test_admin_mode_regular_human_uses_gnubg(): void
// $u=User::factory()->create(['is_admin'=>false]); chooseSteps(..., $u->id)
// → Http::assertSent 8092, assertNotSent 8200.  [KRİTİK invariant]

// all mode → motor (humanId null olsa bile)
public function test_all_mode_uses_motor_even_without_human(): void
// motor_bot='all'; chooseSteps(..., null) → 8200, assertNotSent 8092.

// off mode → gnubg (admin human olsa bile)
public function test_off_mode_uses_gnubg(): void
// motor_bot='off'; admin human → 8092, assertNotSent 8200.

// admin mode + humanId null (turnuva) → gnubg
public function test_admin_mode_no_human_uses_gnubg(): void
// motor_bot='admin'; chooseSteps(..., null) → 8092, assertNotSent 8200.
```
`MotorBotAnalyzeTest` güncelle: artık `analyzeBot($pos, true)` / `analyzeBot($pos, false)` (config okumaz). flag-off→`false`→gnubg; flag-on→`true`→motor; `true`+boş-havuz→null+warning; `true`+motor-down→null (gnubg yok). (Mevcut 4 testin config-kurulumu → bool argümana çevrilir.)

- [ ] **Step 2: Run — FAIL**

Run: `cd backend && php artisan test --filter=MotorBotAdminScopeTest` → FAIL (useMotor yok / analyzeBot tek-arg).

- [ ] **Step 3: Implement**

1. config: `'motor_bot' => env('GNUBG_MOTOR_BOT', 'off')` (string).
2. `analyzeBot(array $position, bool $useMotor)`: başta `if (! $useMotor) return $this->analyze($position);` — gerisi mevcut motor-dalı (motorForegroundBases + boş→warning+null + tryAnalyze). Config-okuması SİLİNİR.
3. `BotMoveService`: private `useMotor(?int $humanUserId): bool` (yukarıdaki mantık; `App\Models\User`). `chooseSteps`/`chooseCube` imzasına `?int $humanUserId = null`; metod başında `$useMotor = $this->useMotor($humanUserId);` hesapla; 3 `$this->gnubg->analyzeBot($pos)` → `analyzeBot($pos, $useMotor)`.
4. RoomController 5457/4867/5416: çağrılara `$room->p1_user_id` ekle. TourneyBots 543: `null` ekle (default; açıkça yaz).

- [ ] **Step 4: Run — PASS**

Run: `cd backend && php artisan test --filter=MotorBotAdminScopeTest` ve `--filter=MotorBotAnalyzeTest` → PASS.

- [ ] **Step 5: Regresyon**

Run: `cd backend && php artisan test --filter=BotMoveServiceTest` ve `--filter=BotMoveServiceMotorTest`
Expected: PASS. BotMoveServiceMotorTest (Task 2) `chooseSteps` çağrıları `$humanUserId` olmadan (default null) — `motor_bot='all'`/`'admin'` kurgularına göre güncellenmesi gerekebilir (flag artık string). Gerekirse o testlerin config'ini `'all'`'a çevir (humanId'siz motor için).

- [ ] **Step 6: Commit**

```bash
git add backend/config/gnubg.php backend/app/Services/GnuBg/GnuBgClient.php backend/app/Services/BotMoveService.php backend/app/Http/Controllers/RoomController.php backend/app/Console/Commands/TourneyBots.php backend/tests/Feature/MotorBotAnalyzeTest.php backend/tests/Feature/MotorBotAdminScopeTest.php
git commit -m "feat(motor-faz6): bot motor-bayragi off|admin|all — admin-scoped test (herkes YALNIZ kullanici onayiyla)"
```

---

## Operasyonel (kod değil — aktivasyon, kullanıcı yapar)

- Test öncesi motor foreground havuzu 8201-8203 ayağa (şu an yalnız 8200): `deploy/provision-tavlatv-motor.sh` N-instance. Tek maç testi için 8200 tek başına yeter; çok-maç yüküne çıkmadan havuzu tamamla.
- Aktivasyon: `.env` `GNUBG_MOTOR_BOT=true` + `GNUBG_MOTOR_URL`/`GNUBG_MOTOR_URL_BACKUP` dolu → `php artisan config:cache` → bota karşı oyna. Geri al: `=false` + `config:cache`.

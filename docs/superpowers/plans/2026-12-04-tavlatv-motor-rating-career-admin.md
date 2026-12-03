# Rating ×2 + career/rank admin-scoped (COALESCE) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task.

**Goal:** `motor_rating`/`motor_career` açıkken rating ×2 bonusu + kariyer PR/rütbe her maç için `motor_pr ?? gnubg_pr` (COALESCE) kullansın — admin maçları motor, non-admin maçları gnubg (sıfır regresyon).

**Architecture:** motor_shadow admin-only olduğundan motor_pr yalnız admin maçlarında var → COALESCE(motor_pr, gnubg_pr) match-level admin kapsamını DATA ile sağlar. Bayraklar bool→`off|admin|all` string; okuyucular `!== 'off'`.

**Tech Stack:** Laravel 12, PHP 8.4, Eloquent/Query Builder (`DB::raw`/`selectRaw` COALESCE), PHPUnit sqlite :memory:.

**Spec:** `docs/superpowers/specs/2026-12-04-tavlatv-motor-rating-career-admin-design.md`

## Global Constraints

- **Worktree `motor-rating-career-admin` (main 4bfb91dc9'dan).**
- **non-admin invariant:** motor_pr'ı null olan satırlar BİREBİR gnubg (COALESCE fallback) → non-admin rating/career DEĞİŞMEZ.
- Bayrak `off` (default) → bit-bit mevcut gnubg davranışı.
- Hiçbir okuyucu `config('gnubg.motor_rating')` truthy kullanmaz ('off' string truthy) → hepsi `!== 'off'`.
- COALESCE sqlite + mysql standart.
- Türkçe yorumlar.

## Review Focus

- motor_rating='admin' + bir maçın motor_pr'ı null → o maç bonusu **gnubg_pr'dan** hesaplanır (non-admin bonus kesilmez). (Task 1 testi.)
- motor_career='admin' + kullanıcının hiç motor_pr'ı yok → career/rank **bit-bit gnubg**. (Task 2 testi.)
- off → bit-bit gnubg (iki görev regresyon testi).
- motor_pr'lı + gnubg_pr'lı maçlar karışık Σ → COALESCE per-satır doğru (Task 2 testi: 2 maç, biri motor biri gnubg).
- MotorShadowPrJob: 'off'→çağırmaz, 'admin'→çağırır (string truthy fix). (Task 1 testi.)

---

### Task 1: config + PrRatingBonus COALESCE + MotorShadowPrJob tetik

**Files:**
- Modify: `backend/config/gnubg.php` (`motor_rating`, `motor_career` → string `env(...,'off')`)
- Modify: `backend/app/Support/PrRatingBonus.php` (coalesced PR)
- Modify: `backend/app/Jobs/MotorShadowPrJob.php:126` (`!== 'off'`)
- Test: `backend/tests/Feature/MotorRatingCoalesceTest.php` (yeni)

**Interfaces:**
- Produces: config `gnubg.motor_rating`/`gnubg.motor_career` artık string (`'off'|'admin'|'all'`). Task 2 motor_career okur.

- [ ] **Step 1: config string'e çevir**
```php
'motor_rating' => env('GNUBG_MOTOR_RATING', 'off'),
'motor_career' => env('GNUBG_MOTOR_CAREER', 'off'),
```
(Önceki `(bool) env(...)` kaldır.)

- [ ] **Step 2: Failing test** `MotorRatingCoalesceTest` (RefreshDatabase + MatchResult factory/insert). Senaryolar:
```php
// off → gnubg_pr (motor_pr dolu olsa bile kullanılmaz)
public function test_off_uses_gnubg_pr(): void
// motor_rating='off'; room 2 satır winner gnubg_pr=3 motor_pr=1, loser gnubg_pr=5 motor_pr=9;
// PrRatingBonus::apply(room); eligibility winner_pr<loser_pr → gnubg bazlı (3<5 eligible) hesaplanır.

// admin + motor_pr dolu → motor_pr kullanılır
public function test_admin_with_motor_pr_uses_motor(): void
// motor_rating='admin'; winner gnubg_pr=5 motor_pr=1, loser gnubg_pr=1 motor_pr=9;
// COALESCE→motor: winner 1 < loser 9 → eligible (gnubg olsaydı 5<1 değil → ineligible). Sonuç motor'u kanıtlar.

// KRİTİK: admin + motor_pr NULL (non-admin maçı) → gnubg_pr, bonus YİNE hesaplanır
public function test_admin_with_null_motor_pr_falls_to_gnubg(): void
// motor_rating='admin'; winner motor_pr=null gnubg_pr=3, loser motor_pr=null gnubg_pr=5;
// COALESCE→gnubg: 3<5 → eligible, bonus yazılır (non-admin invariant: bonus KESİLMEZ).
```
Not: PrRatingBonus eligibility + bonus akışını mevcut `PrRatingBonus` testinden (varsa) örnekle; winner `rated=true`, `delta>0`, `pr_rating_bonus=null` kur ki bonus yolu çalışsın.

- [ ] **Step 3: Run — FAIL** `php artisan test --filter=MotorRatingCoalesceTest`

- [ ] **Step 4: Implement**
- PrRatingBonus::apply: `$motorRating = config('gnubg.motor_rating','off') !== 'off';` + closure `$prOf = fn($r) => $motorRating ? ($r->motor_pr ?? $r->gnubg_pr) : $r->gnubg_pr;`. 3 okuma (`$winner->{$prCol}` vb.) → `$prOf($winner)`/`$prOf($loser)`. null-check: `if ($prOf($winner) === null || $prOf($loser) === null) return;`. Satır-select'e `motor_pr` ekle (zaten gnubg_pr seçili). no-fake-0 return'ü COALESCE null'a göre (gnubg de null ise).
- MotorShadowPrJob:126 `config('gnubg.motor_rating')` → `config('gnubg.motor_rating','off') !== 'off'`.

- [ ] **Step 5: Run — PASS** + regresyon: `php artisan test --filter=PrRatingBonus` (varsa mevcut testler yeşil).

- [ ] **Step 6: Commit** `feat(motor-rating): rating ×2 bonusu COALESCE(motor_pr,gnubg_pr) — admin match-level, non-admin gnubg fallback`

---

### Task 2: CareerPrService + RankProgress COALESCE

**Files:**
- Modify: `backend/app/Services/CareerPrService.php` (recalc + eligibleMatches)
- Modify: `backend/app/Support/RankProgress.php` (forUser)
- Test: `backend/tests/Feature/MotorCareerCoalesceTest.php` (yeni)

**Interfaces:**
- Consumes: config `gnubg.motor_career` string (Task 1).

- [ ] **Step 1: Failing test** `MotorCareerCoalesceTest` (RefreshDatabase). Senaryolar:
```php
// off → gnubg_pr türevi (regresyon)
public function test_off_career_uses_gnubg(): void

// admin + karışık: maç A motor_pr=2/dec=20, maç B motor_pr=null gnubg_pr=8/pr_decisions=20
// → COALESCE: A motor(2), B gnubg(8) → career = (2*20+8*20)/40 = 5.0
public function test_admin_career_coalesces_per_match(): void

// KRİTİK: admin + kullanıcının HİÇ motor_pr'ı yok → career == off (gnubg) ile AYNI (non-admin invariant)
public function test_admin_no_motor_pr_equals_gnubg(): void
```
RankProgress için paralel test (rank_window_pr aynı COALESCE verir).

- [ ] **Step 2: Run — FAIL**

- [ ] **Step 3: Implement**
- CareerPrService recalc + eligibleMatches: `$motorCareer = config('gnubg.motor_career','off') !== 'off';`
  - `$motorCareer` iken `selectRaw`/`DB::raw`: PR=`COALESCE(motor_pr, gnubg_pr)`, dec=`COALESCE(motor_pr_decisions, pr_decisions)`; eligibility `(motor_pr IS NOT NULL OR gnubg_pr IS NOT NULL)` + `COALESCE(motor_pr_decisions,pr_decisions) >= MIN_PR_DECISIONS`.
  - `$motorCareer` false iken mevcut gnubg (DEĞİŞMEZ).
- RankProgress::forUser: aynı COALESCE (`$motorCareer` iken).

- [ ] **Step 4: Run — PASS** + regresyon: `php artisan test --filter=CareerPr` ve `--filter=RankProgress` (mevcut testler yeşil).

- [ ] **Step 5: Commit** `feat(motor-career): career PR + rank COALESCE(motor_pr,gnubg_pr) — admin match-level, non-admin gnubg`

---

## Operasyonel (aktivasyon, kullanıcı/Claude)
- `.env`: `GNUBG_MOTOR_RATING=admin` + `GNUBG_MOTOR_CAREER=admin` → `config:cache` + `queue:restart` + php-fpm restart.
- Sonra `careerpr:rebuild` + `rank:refresh` (mevcut career'ı COALESCE ile yeniden türet).
- Geri al: `=off` + aynı adımlar.
- ⚠ Forward-only: geçmiş admin maçları motor_pr'sız → COALESCE ile gnubg'den sayılır; admin yeni oynadıkça motor_pr birikir.

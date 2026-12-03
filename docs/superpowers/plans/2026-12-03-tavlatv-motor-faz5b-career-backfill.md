# TavlaTVMotor Faz-5b — career/rank motora + geçmiş backfill Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. ⚠ Worktree MAIN'den açılmalı (Faz-5a = motor_pr_decisions + MotorShadowPrJob yazımı main'de).

**Goal:** career PR + rank_key'i (rütbe) bir bayrak arkasında motor_pr/motor_pr_decisions'tan türet + geçmiş tüm uygun maçları motorla backfill'le; güvenlik-önce (Δ-doğrulama kapısı, reversible). Rating zincir-replay / base Elo / ×2-geçmiş DOKUNULMAZ.

**Architecture:** İKİ servis career/rank'ı aynı `Σ(pr×decisions)/Σ` formülüyle AYRI yollarda hesaplar — `CareerPrService::recalc` (→users.career_pr) + `RankProgress::forUser` (→rank_window_pr→rank_key). Her ikisi `gnubg.motor_career` açıkken `motor_pr`/`motor_pr_decisions` okur (resolver). Geçmiş motor datası `MotorReviewBackfill --all` (admin filtresi kalkar, dedike bulk kuyruk) ile dolar. `motor-career-diff` komutu commit ÖNCESİ dağılım/rütbe-kayması raporlar (go/no-go). Reversible: flag off → recalc gnubg.

**Tech Stack:** Laravel 12 (PHP 8.4, `php artisan test` sqlite :memory:).

**Spec:** `docs/superpowers/specs/2026-12-03-tavlatv-motor-faz5b-career-backfill-design.md`

## Global Constraints

- **Yalnız (X) career/rank recompute.** Rating zincir-replay / geçmiş ×2 yeniden-türetme / base Elo (win-loss) DOKUNULMAZ.
- **Bayrak `gnubg.motor_career`** = `env('GNUBG_MOTOR_CAREER', false)` (bool). Default false → career/rank gnubg_pr türevli BİT-BİT (mevcut).
- **İKİ servis motorlanır:** `CareerPrService` (career_pr) VE `RankProgress::forUser` (rank_window_pr→rank_key). Biri unutulursa rütbe/profil tutarsız olur.
- **Motor kaynağı tutarlı:** flag açıkken `$prCol=motor_pr`, `$decCol=motor_pr_decisions`; `whereNotNull($prCol)` + eligibility `$decCol >= MIN_PR_DECISIONS`. Karışık gnubg-gate YOK.
- **No-fake / çöp-kalkanı:** bozuk `.mat` → motor reviewMatch çöp → prFromReviewLog kalkanları → motor_pr null → career/rank'tan DIŞLANIR (gnubg gibi). Sahte PR yazılmaz.
- **Backfill dedike kuyruk** (canlı 'reviews' DEĞİL — starvation); resumable (motor_pr IS NULL cursor); eligible-only (`match_type!=ai` + room_code dolu).
- **Reversible:** flag off → `careerpr:rebuild`+`rank:refresh` → gnubg. motor_pr/review kolonları kalır.

## Review Focus

- **Bozuk/eksik .mat geçmiş maçı** → motor_pr null → career/rank'tan dışlanır (zehir yok). → Task 2 testi (motor_pr null maç career'a katılmaz).
- **career-flag backfill BİTMEDEN açılır** → yalnız motor_pr'u olan maçlardan hesaplar (düşük kapsam GÖRÜNÜR, sessiz-yanlış değil). → Task 2 testi (kısmi motor_pr → yalnız onlar).
- **Backfill canlı 'reviews' kuyruğunu aç bırakır** → dedike bulk kuyruk. → Task 1 testi (onQueue bulk).
- **motor-career-diff users.career_pr/rank_window_pr MUTATE eder** → dry-run ihlali. → Task 3 testi (DB değişmez).
- **flag off** → career_pr + rank_window_pr gnubg_pr türevli bit-bit (reversibility/regresyon). → Task 2 testi.
- **RankProgress unutulur (yalnız CareerPrService motorlanır)** → rütbe gnubg kalır, profil motor → tutarsız. → Task 2 testi (rank_window_pr DE motor).

---

### Task 1: Backfill `--all` (tüm geçmiş, dedike kuyruk)

**Files:**
- Modify: `backend/app/Console/Commands/MotorReviewBackfill.php` (`--all` bayrağı: admin filtresi yerine tüm uygun; bulk kuyruk)
- Test: `backend/tests/Feature/MotorReviewBackfillAllTest.php`

**Interfaces:**
- Consumes: `MotorShadowPrJob` (Faz-5a: motor_review+motor_pr+motor_pr_decisions yazar).
- Produces: `tavla:motor-review-backfill --all {--limit=}` — admin filtresi OLMADAN, `match_type!=ai` + room_code dolu + `motor_pr IS NULL` maçlara `MotorShadowPrJob::dispatch($id)->onQueue('<bulk>')`. Resumable, chunkById.

- [ ] **Step 1: Write the failing test** `MotorReviewBackfillAllTest`

```php
public function test_all_flag_dispatches_for_non_admin_eligible_missing_motor_pr(): void {
    Queue::fake();
    // reg (non-admin) online maç motor_pr null -> dispatch; admin maç motor_pr null -> dispatch;
    // ai maç -> ETMEZ; motor_pr dolu -> ETMEZ.
    $this->artisan('tavla:motor-review-backfill --all');
    Queue::assertPushed(MotorShadowPrJob::class, 2); // reg + admin, ai/dolu hariç
}
public function test_all_dispatches_to_bulk_queue_not_live_reviews(): void {
    Queue::fake();
    $this->artisan('tavla:motor-review-backfill --all');
    Queue::assertPushed(MotorShadowPrJob::class, fn ($job) => $job->queue !== 'reviews'); // dedike kuyruk
}
// --all YOKKEN mevcut admin-only davranış korunur (Faz-4a regresyon)
public function test_without_all_flag_keeps_admin_only(): void { /* yalnız admin dispatch */ }
```

- [ ] **Step 2: Run** `cd backend && php artisan test --filter=MotorReviewBackfillAllTest` → FAIL (--all yok).
- [ ] **Step 3:** `MotorReviewBackfill`'e `--all` option. `--all` ise sorgu: `match_type != 'ai'` + `whereNotNull('room_code')` + `whereNull('motor_pr')` (admin-id filtresi YOK). Dispatch `MotorShadowPrJob::dispatch($id)->onQueue('<bulk>')` — bulk kuyruk adını mevcut backfill komut desenine göre seç (reviews-bulk/bulk, canlı 'reviews'tan izole). chunkById + `--limit`. `--all` yoksa mevcut admin-filtreli yol.
- [ ] **Step 4: Run** `php artisan test --filter="MotorReviewBackfillAllTest|MotorReviewBackfill"` → PASS (yeni + Faz-4a mevcut).
- [ ] **Step 5: Commit** `feat(motor-faz5b): backfill --all (tum gecmis, dedike kuyruk)`

---

### Task 2: `motor_career` bayrağı + CareerPrService + RankProgress motor kaynağı

**Files:**
- Modify: `backend/config/gnubg.php` (`motor_career` anahtarı)
- Modify: `backend/app/Services/CareerPrService.php` (`recalc` + `eligibleMatches` $prCol/$decCol)
- Modify: `backend/app/Support/RankProgress.php` (`forUser` $prCol/$decCol)
- Test: `backend/tests/Feature/MotorCareerSourceTest.php`

**Interfaces:**
- Consumes: `motor_pr`/`motor_pr_decisions` (Faz-5a), `config('gnubg.motor_career')`.
- Produces: config `gnubg.motor_career` (bool). CareerPrService + RankProgress flag açıkken motor kolonlarından hesaplar. `MIN_PR_DECISIONS` sabiti aynı.

- [ ] **Step 1: Write the failing test** `MotorCareerSourceTest`

```php
// flag on: career_pr motor_pr'dan (gnubg_pr'dan farklı sentinel ile kanıtla)
public function test_career_pr_from_motor_when_flag_on(): void {
    config(['gnubg.motor_career' => true]);
    // user'a 1 maç: gnubg_pr=9.0/pr_decisions=10, motor_pr=2.0/motor_pr_decisions=10
    app(CareerPrService::class)->recalc($user);
    $this->assertEqualsWithDelta(2.0, (float) $user->fresh()->career_pr, 0.01); // motor, 9.0 değil
}
// flag on: rank_window_pr DE motor (RankProgress)
public function test_rank_window_pr_from_motor_when_flag_on(): void {
    config(['gnubg.motor_career' => true]);
    $prog = RankProgress::forUser($user); // aynı maç
    $this->assertEqualsWithDelta(2.0, $prog['window_pr'], 0.01); // motor
}
// flag off: gnubg (regresyon)
public function test_career_and_window_gnubg_when_flag_off(): void {
    config(['gnubg.motor_career' => false]);
    app(CareerPrService::class)->recalc($user);
    $this->assertEqualsWithDelta(9.0, (float) $user->fresh()->career_pr, 0.01);
    $this->assertEqualsWithDelta(9.0, RankProgress::forUser($user)['window_pr'], 0.01);
}
// flag on + motor_pr null maç → career'dan DIŞLANIR (zehir yok)
public function test_motor_null_match_excluded_from_career(): void {
    config(['gnubg.motor_career' => true]);
    // maç A: motor_pr=2.0; maç B: motor_pr=null (gnubg_pr=9.0 dolu)
    app(CareerPrService::class)->recalc($user);
    $this->assertEqualsWithDelta(2.0, (float) $user->fresh()->career_pr, 0.01); // yalnız A
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorCareerSourceTest` → FAIL (hep gnubg_pr).
- [ ] **Step 3:**
  - config'e `'motor_career' => env('GNUBG_MOTOR_CAREER', false)`.
  - `CareerPrService`: `recalc` + `eligibleMatches`'te `$prCol = config('gnubg.motor_career') ? 'motor_pr' : 'gnubg_pr'`, `$decCol = config(...) ? 'motor_pr_decisions' : 'pr_decisions'`; `whereNotNull($prCol)` + Σ(`$prCol`×`$decCol`)/Σ`$decCol` + eligibility `$decCol >= MIN_PR_DECISIONS`.
  - `RankProgress::forUser`: AYNI $prCol/$decCol değişimi (`whereNotNull($prCol)`, Σ formülü).
- [ ] **Step 4: Run** `php artisan test --filter="MotorCareerSourceTest|CareerPr|RankProgress|Rank"` → PASS (yeni + mevcut career/rank testleri flag-off'ta regresyonsuz).
- [ ] **Step 5: Commit** `feat(motor-faz5b): motor_career bayragi + CareerPrService + RankProgress motor kaynagi`

---

### Task 3: `tavla:motor-career-diff` doğrulama kapısı (dry-run)

**Files:**
- Create: `backend/app/Console/Commands/MotorCareerDiff.php`
- Test: `backend/tests/Feature/MotorCareerDiffTest.php`

**Interfaces:**
- Consumes: CareerPrService/RankProgress hesap mantığı (motor + gnubg, Task 2), `RankService::effectiveKeyFrom`.
- Produces: `tavla:motor-career-diff {--limit=}` — her oyuncu için career/window PR'ı HEM motor HEM gnubg kolonlarından hesaplar (YAZMADAN), rank_key'i her ikisiyle türetir; raporlar: rütbe değiştiren oyuncu sayısı, |Δwindow_pr| ort/max. users tablosunu DEĞİŞTİRMEZ.

- [ ] **Step 1: Write the failing test** `MotorCareerDiffTest`

```php
public function test_diff_reports_rank_changes_without_mutating(): void {
    // user: gnubg window_pr -> rank X, motor window_pr -> rank Y (farklı eşik)
    $origCareer = $user->career_pr; $origRank = $user->rank_key;
    $this->artisan('tavla:motor-career-diff')->assertSuccessful();
    // DB DEĞİŞMEDİ (dry-run)
    $this->assertSame($origCareer, $user->fresh()->career_pr);
    $this->assertSame($origRank, $user->fresh()->rank_key);
}
public function test_diff_counts_rank_shift(): void {
    // motor window_pr bir eşiği geçirip rütbe değiştirecek bir user -> çıktıda "1 rütbe değişir"
    $this->artisan('tavla:motor-career-diff')->expectsOutputToContain('1'); // en az 1 değişim
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorCareerDiffTest` → FAIL (komut yok).
- [ ] **Step 3:** Komutu yaz: her user (chunkById, `--limit`) için window_pr'ı iki kez hesapla — bir kez gnubg kolonlarından, bir kez motor kolonlarından (Task 2'nin formülünü config'e BAKMADAN iki kez uygula; RankProgress mantığını bağımsız çağır veya iki geçici hesap). `RankService::effectiveKeyFrom` ile iki rank_key türet. users'a YAZMA. Sayaç + özet (değişen sayısı, Δ ort/max) + `--limit` tablo. Mevcut `*:report`/diff komut desenini izle.
- [ ] **Step 4: Run** `php artisan test --filter=MotorCareerDiffTest` → PASS.
- [ ] **Step 5: Commit** `feat(motor-faz5b): tavla:motor-career-diff dogrulama kapisi (dry-run)`

---

## Aktivasyon (kod DEĞİL — KULLANICI, SIRA ZORUNLU)

1. `tavla:motor-review-backfill --all` (tüm motor_pr-null uygun maçlar dolana dek; resumable, dedike kuyruk, A2 havuzu). Tamamlanmayı doğrula (motor_pr-null uygun maç ~0).
2. `tavla:motor-career-diff` → dağılım + rütbe-kayması raporu → KARAR (go/no-go; eşik recalibrasyonu gerekir mi).
3. Go ise: `GNUBG_MOTOR_CAREER=true` → config:cache → `careerpr:rebuild` (recalcAll motor) → `rank:refresh` (refreshAll motor).
4. Doğrula: profil Kariyer PR + rütbe motor'dan.  Geri al: `GNUBG_MOTOR_CAREER=false` → config:cache → `careerpr:rebuild` → `rank:refresh` (gnubg'ye döner).

## Kapsam dışı
- Rating zincir-replay / geçmiş ×2 yeniden-türetme (en-risk; kullanıcı kapsam dışı dedi; belki hiç).
- Rütbe eşiği recalibrasyonu (diff raporu gerektirirse AYRI; RatingSettings Filament'ten elle).

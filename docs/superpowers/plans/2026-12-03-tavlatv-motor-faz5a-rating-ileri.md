# TavlaTVMotor Faz-5a — rating-ileri (×2 bonus motor + decisions) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Yeni (online, puanlı) maçlarda ×2 PR-bonusunu bir bayrak arkasında `motor_pr`'dan hesaplat + motor shadow'a `motor_pr_decisions` yazdır (Faz-5b career backfill verisi). career PR/rank_key + temel Elo DOKUNULMAZ.

**Architecture:** `PrRatingBonus::apply` şu an `gnubg_pr`'ı okur; `gnubg.motor_rating` bayrağı açıkken `motor_pr`'ı okur (tek yerel `$prCol` resolver; `$hasLater` guard + idempotency + bonus matematiği aynı). motor_pr'ı ayrı `MotorShadowPrJob` yazdığından, bayrak açıkken o job motor_pr yazdıktan SONRA `PrRatingBonus::apply`'ı tetikler (idempotency çift-çağrıyı emer). No-fake-0: motor_pr null → bonus yazılmaz, bekler.

**Tech Stack:** Laravel 12 (PHP 8.4, `php artisan test` sqlite :memory:).

**Spec:** `docs/superpowers/specs/2026-12-03-tavlatv-motor-faz5a-rating-ileri-design.md`

## Global Constraints

- **Yalnız ×2 bonus + decisions plumbing.** career PR / rank_key / RankService / temel Elo (reportRating win-loss) DOKUNULMAZ (Faz-5b / değişmez).
- **Bayrak `gnubg.motor_rating`** = `env('GNUBG_MOTOR_RATING', false)` (bool). Default false → mevcut davranış BİT-BİT (gnubg_pr'dan bonus).
- **No-fake-0:** bayrak açık + `motor_pr === null` → ×2 bonus YAZILMAZ (`pr_rating_bonus` null kalır = değerlendirilmedi; bekler). SAHTE 0 yok.
- **`$hasLater` drift-guard KORUNUR** (geç bonus canlı rating zincirini şişirmez — 2026-11-30 scar); `rated`/`delta>0`/idempotency (`pr_rating_bonus!==null`) mantığı değişmez. YALNIZ PR kaynağı gnubg_pr→motor_pr değişir.
- **ADD-ONLY:** `motor_pr_decisions` nullable yeni kolon.

## Review Focus

- **Bayrak on + motor_pr null** (motor analizi gelmemiş) → ×2 bonus YAZILMAZ, motor_pr gelince tekrar değerlendirilir (pr_rating_bonus null kalmalı, 0 DEĞİL). → Task 2 testi.
- **`$hasLater` guard bayrak on'da** → geç motor bonusu canlı rating'e/zincire dokunmaz, yalnız işaretler. → Task 2 testi.
- **Bayrak off** → ×2 bonusu gnubg_pr'dan; mevcut PrRatingBonus testleri bit-bit yeşil (regresyon). → Task 2 testi.
- **Çift tetik** (AnalyzeMatchSnowieJob + MotorShadowPrJob ikisi de PrRatingBonus::apply çağırır) → idempotency tek ödül verir. → Task 2 testi.
- **career PR bu planda gnubg** → motor_pr_decisions YAZILSA DA CareerPrService onu kullanmaz (5a); career testi değişmez. → Task 1: career'e dokunmadığını doğrula (yeni career testi YOK, mevcut yeşil).

---

### Task 1: `motor_pr_decisions` kolonu + MotorShadowPrJob yazar

**Files:**
- Create: `backend/database/migrations/2026_12_03_000001_add_motor_pr_decisions_to_match_results.php`
- Modify: `backend/app/Jobs/MotorShadowPrJob.php` (room-satır döngüsündeki `$upd` dizisine ekle)
- Test: `backend/tests/Feature/MotorPrDecisionsStoreTest.php`

**Interfaces:**
- Consumes: `AnalysisOrchestrator::prFromReviewLog(...)` dönüşündeki `'decisions'` (havuzlanmış, mevcut).
- Produces: `match_results.motor_pr_decisions` (unsignedInteger nullable). MotorShadowPrJob her room satırına `motor_pr_decisions = $self['decisions']` yazar (mevcut motor_pr yazımının yanına, aynı döngü).

- [ ] **Step 1: Write the failing test** `MotorPrDecisionsStoreTest`

```php
public function test_job_stores_motor_pr_decisions(): void {
    config(['gnubg.motor_url' => 'http://127.0.0.1:8200']);
    $gnubg = $this->mock(GnuBgClient::class);
    $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8200']);
    // reviewMatch log -> prFromReviewLog decisions>0 üretecek bir log; en basiti: orchestrator'ı
    // gerçek bırakıp log'da 2+ aday checker kararı ver (decisions>=1). (MotorShadowPrJobTest desenini izle.)
    $gnubg->shouldReceive('reviewMatch')->andReturn(['ok' => true, 'log' => $logWithDecisions, 'matchLength' => 1]);
    (new MotorShadowPrJob($mr->id))->handle($gnubg);
    $this->assertNotNull($mr->fresh()->motor_pr_decisions);
    $this->assertGreaterThan(0, $mr->fresh()->motor_pr_decisions);
    // mevcut motor_pr korunur
    $this->assertNotNull($mr->fresh()->motor_pr);
}
```
(Log fixture: mevcut `MotorShadowPrJobTest`/`MotorReviewStoreTest`'teki prFromReviewLog'u decisions üreten log deseninden al; sahte log yeterli — `player`+`cands`(2+)+`loss` olan bir checker entry.)

- [ ] **Step 2: Run** `cd backend && php artisan test --filter=MotorPrDecisionsStoreTest` → FAIL (kolon/yazım yok).
- [ ] **Step 3:** Migration (`gnubg_review` migration ikizi: `$table->unsignedInteger('motor_pr_decisions')->nullable()` + down dropColumn). MotorShadowPrJob döngüsünde `$upd`'ye `'motor_pr_decisions' => $self['decisions'] ?? null` ekle (`Schema::hasColumn` guard; `$self` = `prFromReviewLog($log,$hc)`).
- [ ] **Step 4: Run** `php artisan test --filter="MotorPrDecisionsStoreTest|MotorShadow|MotorReview"` → PASS (yeni + mevcut shadow/review testleri).
- [ ] **Step 5: Commit** `feat(motor-faz5a): motor_pr_decisions kolonu + MotorShadowPrJob yazar`

---

### Task 2: `motor_rating` bayrağı + PrRatingBonus motor_pr kaynağı + motor tetiği

**Files:**
- Modify: `backend/config/gnubg.php` (yeni `motor_rating` anahtarı)
- Modify: `backend/app/Support/PrRatingBonus.php` (`$prCol` resolver; select'e motor_pr)
- Modify: `backend/app/Jobs/MotorShadowPrJob.php` (bayrak açıkken döngü-SONRASI `PrRatingBonus::apply($room)` çağrısı)
- Test: `backend/tests/Feature/MotorRatingBonusTest.php`

**Interfaces:**
- Consumes: `motor_pr` (Faz-3), `motor_pr_decisions` (Task 1 — doğrudan değil, PrRatingBonus yalnız motor_pr okur), `config('gnubg.motor_rating')`.
- Produces: config `gnubg.motor_rating` (bool, default false). `PrRatingBonus::apply` bayrak açıkken `motor_pr` okur.

- [ ] **Step 1: Write the failing test** `MotorRatingBonusTest`

```php
// bayrak on: eligibility motor_pr'dan (winner motor_pr < loser motor_pr → ×2 bonus)
public function test_bonus_uses_motor_pr_when_flag_on(): void {
    config(['gnubg.motor_rating' => true]);
    // room 2 satır: winner (won, rated, delta>0, motor_pr=2.0, gnubg_pr=9.0), loser (motor_pr=5.0, gnubg_pr=1.0)
    // gnubg_pr'a göre winner(9)>loser(1) → ELIGIBLE DEĞİL; motor_pr'a göre winner(2)<loser(5) → ELIGIBLE.
    // Son maç (hasLater yok) → canlı bonus uygulanır.
    PrRatingBonus::apply($room);
    $this->assertSame((int)$winnerDelta, $winner->fresh()->pr_rating_bonus); // motor'a göre bonus verildi
}
// bayrak off: gnubg_pr'dan (yukarıdaki kurulumda winner gnubg 9>loser 1 → bonus YOK)
public function test_bonus_uses_gnubg_pr_when_flag_off(): void {
    config(['gnubg.motor_rating' => false]);
    PrRatingBonus::apply($room);
    $this->assertSame(0, $winner->fresh()->pr_rating_bonus); // gnubg'ye göre eligible değil
}
// bayrak on + winner motor_pr NULL → bonus YAZILMAZ (pr_rating_bonus null kalır, 0 DEĞİL)
public function test_no_bonus_when_motor_pr_null_under_flag(): void {
    config(['gnubg.motor_rating' => true]);
    // winner motor_pr=null, gnubg_pr dolu
    PrRatingBonus::apply($room);
    $this->assertNull($winner->fresh()->pr_rating_bonus); // değerlendirilmedi, bekler
}
// $hasLater guard bayrak on'da: sonraki puanlı maç varsa canlı rating'e DOKUNMAZ, yalnız işaretler
public function test_haslater_guard_under_flag(): void {
    config(['gnubg.motor_rating' => true]);
    // winner eligible (motor), ama winner'dan sonra rated maç var
    $origRating = $u->rating;
    PrRatingBonus::apply($room);
    $this->assertSame($origRating, $u->fresh()->rating);     // canlı rating dokunulmadı
    $this->assertGreaterThan(0, $winner->fresh()->pr_rating_bonus); // ödül işaretlendi (rozet)
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorRatingBonusTest` → FAIL (motor_rating yok, hep gnubg_pr).
- [ ] **Step 3:**
  - config'e `'motor_rating' => env('GNUBG_MOTOR_RATING', false)` ekle.
  - `PrRatingBonus::apply`: select listesine `motor_pr` ekle; başta `$prCol = config('gnubg.motor_rating') ? 'motor_pr' : 'gnubg_pr';`; 3 okuma noktasında (hazırlık null-check, eligibility `winner < loser`, log) `$winner->{$prCol}` / `$loser->{$prCol}` kullan. Geri kalan (hasLater/rated/delta/bonus/idempotency) AYNI.
  - MotorShadowPrJob: room-satır döngüsü BİTTİKTEN SONRA, `if (config('gnubg.motor_rating'))` ise `app(PrRatingBonus::class)` yerine statik `\App\Support\PrRatingBonus::apply((string) $mr->room_code)` çağır (oda başına bir kez; idempotency Snowie-çağrısıyla çakışmaz).
- [ ] **Step 4: Run** `php artisan test --filter="MotorRatingBonusTest|PrRatingBonus|MotorShadow"` → PASS (yeni + mevcut PrRatingBonus/shadow testleri regresyonsuz).
- [ ] **Step 5: Commit** `feat(motor-faz5a): motor_rating bayragi + PrRatingBonus motor_pr + motor tetigi`

---

## Aktivasyon (kod DEĞİL — KULLANICI, SIRA ÖNEMLİ)

⚠ `motor_rating` açmadan ÖNEKOŞUL (yoksa motor_pr akmaz → ×2 bonus hiç gelmez, güvenli ama sessiz):
1. `GNUBG_MOTOR_SHADOW_ADMIN_ONLY=false` (shadow herkese → motor_pr + motor_pr_decisions birikir; A2 havuzu aktif).
2. İdeali Faz-4b `GNUBG_MOTOR_AUTHORITATIVE=all` da açık (yoksa kullanıcı gnubg PR görür ama bonus motordan = tutarsız).
3. `GNUBG_MOTOR_RATING=true` → config:cache + queue:restart. Geri al: `=false` (sonraki değerlendirme gnubg_pr'a döner).

## Kapsam dışı (sonraki)
- **Faz-5b:** career PR + rank_key motora + geçmiş motor_pr/motor_pr_decisions backfill + rating/rütbe zincir-replay (yüksek risk, dry-run+doğrulama). motor_pr_decisions (Task 1) onun girdisi.
- checker/cube ayrı motor decisions kolonları (5b cube-career gerekirse).

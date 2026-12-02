# TavlaTVMotor Faz-4a — admin maçlarında otoriter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admin maçlarında (involvesAdmin) motor'un tam analizini (PR sayısı + hamle-hamle inceleme) bir bayrağın arkasında GÖSTERİMDE otoriter yap; rating/career DOKUNULMAZ.

**Architecture:** motor adaptörü gnubg-şekilli review döndürdüğü için saklanan `motor_review`, `gnubg_review`'in drop-in ikizi. `MatchResult`'ta tek resolver (`motorAuthoritative()` + `authoritativeReview()`): admin maçı + bayrak + motor verisi varsa motor, yoksa gnubg (graceful). Review tüketicileri + PR montajı + sonuç ekranı resolver'dan geçer; yanıta `engine` alanı → frontend "TavlaTVMotor" rozeti. Mevcut admin maçları için resumable backfill.

**Tech Stack:** Laravel 12 (PHP 8.4, `php artisan test` sqlite :memory:), React 19/TS (vitest `npm test`, dist `backend/public`'e commit'lenir).

**Spec:** `docs/superpowers/specs/2026-12-02-tavlatv-motor-faz4a-cutover-design.md`

## Global Constraints

- **ADD-ONLY / geriye dönük:** yeni kolonlar nullable; bayrak `gnubg.motor_authoritative` default `'off'`. Bayrak off → sistem Faz-3 öncesiyle bit-bit aynı.
- **Saf gösterim:** `match_results.pr`/`gnubg_pr` DB DEĞERİ hiç değişmez (rating-otoriter); yalnız RESPONSE'ta motor_* tercih edilir. Rating/career/rütbe/×2 ödülü DOKUNULMAZ.
- **MOTOR-ONLY, fallback YOK (test duruşu, kullanıcı direktifi):** admin maçı + bayrak açıkken motor NE verirse o. `motor_review`/`motor_pr` NULL/bozuk → gnubg'ye DÜŞMEZ; görünür `{ok:false, engine:'motor'}` / null döner (testçi motor eksiğini görsün, maskeleme YOK). gnubg yalnız bayrak-kapalı / non-admin / motorAuthoritative=false yollarında.
- **Per-match gate:** `motorAuthoritative()` = `config('gnubg.motor_authoritative')==='admin' && involvesAdmin()` (motor verisinin varlığına BAKMAZ). Non-admin maç ASLA motor göstermez.
- **Tek resolver:** review ve PR yolları AYNI `motorAuthoritative()`'i çağırır (paylaşılan nokta).
- **engine alanı:** review + PR payload'larına `engine: 'motor'|'gnubg'` eklenir (rozet kaynağı).

## Review Focus

- **motor_review NULL admin maçı (backfill öncesi) + bayrak admin** → `{ok:false, engine:'motor'}` döner, gnubg'ye DÜŞMEZ (eksik görünür). → Task 2 testi.
- **Bozuk motor_review JSON** → `json_decode` null → `{ok:false, error:'motor-review-corrupt', engine:'motor'}`, gnubg DEĞİL. → Task 2 testi.
- **Non-admin maç + bayrak admin** → KESİNLİKLE gnubg (gate false, bu yol hiç motor değil). → Task 2 testi.
- **Bayrak off** → review + PR + job hepsi Faz-3 ile aynı (shadow birikir, gösterim gnubg). → Task 2/3/4 testleri.
- **PR motor ama rating gnubg'den** → gösterim ayrışır ama hiçbir rating YAZIMI tetiklenmez. → Task 4 testi (DB pr/gnubg_pr değişmez assert).

---

### Task 1: Şema + motor_review saklama

**Files:**
- Create: `backend/database/migrations/2026_12_02_000001_add_motor_review_to_match_results.php`
- Modify: `backend/app/Jobs/MotorShadowPrJob.php` (room-satır döngüsüne motor_review yazımı)
- Test: `backend/tests/Feature/MotorReviewStoreTest.php`

**Interfaces:**
- Produces: `match_results.motor_review` (longText nullable, JSON) + `match_results.motor_review_at` (timestamp nullable). MotorShadowPrJob başarılı reviewMatch'te her room satırına `motor_review=json_encode($res)` + `motor_review_at=now()` yazar.

- [ ] **Step 1: Write the failing test** `MotorReviewStoreTest`

```php
public function test_job_stores_motor_review_on_all_room_rows(): void {
    // iki satırlı room (user + opponent), motor_url set, GnuBgClient mock reviewMatch -> {ok,log:[...]}
    config(['gnubg.motor_url' => 'http://127.0.0.1:8200']);
    $gnubg = $this->mock(GnuBgClient::class);
    $gnubg->shouldReceive('motorHeavyBases')->andReturn(['http://127.0.0.1:8200']);
    $gnubg->shouldReceive('reviewMatch')->andReturn(['ok' => true, 'log' => [['x' => 1]], 'matchLength' => 1]);
    (new MotorShadowPrJob($mr->id))->handle($gnubg);
    foreach (MatchResult::where('room_code', $mr->room_code)->get() as $row) {
        $this->assertNotNull($row->motor_review);
        $this->assertTrue(json_decode($row->motor_review, true)['ok']);
        $this->assertNotNull($row->motor_review_at);
    }
    // mevcut davranış korunur: motor_pr da yazılı
    $this->assertNotNull($mr->fresh()->motor_pr);
}
```
(Mevcut `MotorShadowPrJobTest` kurulum desenini izle — MatchResult/mat fixture oradan.)

- [ ] **Step 2: Run** `cd backend && php artisan test --filter=MotorReviewStoreTest` → FAIL (kolon/yazım yok).
- [ ] **Step 3:** Migration ekle (`gnubg_review` migration'ının ikizi: longText nullable + timestamp). `MotorShadowPrJob::handle`'da `$res` başarılıysa room satır döngüsünde (mevcut motor_pr update'inin yanına) `motor_review`/`motor_review_at` ekle. `Schema::hasColumn` guard.
- [ ] **Step 4: Run** `php artisan test --filter="MotorReviewStoreTest|MotorShadow"` → PASS (yeni + mevcut shadow testleri).
- [ ] **Step 5: Commit** `feat(motor-faz4a): motor_review kolonu + MotorShadowPrJob saklar`

---

### Task 2: Bayrak + resolver (MatchResult)

**Files:**
- Modify: `backend/config/gnubg.php` (motor bölümüne `motor_authoritative`)
- Modify: `backend/app/Models/MatchResult.php` (`motorAuthoritative` + `authoritativeReview`)
- Test: `backend/tests/Feature/MotorAuthoritativeResolverTest.php`

**Interfaces:**
- Consumes: `involvesAdmin()` (mevcut), `gnubgReview(int $plies)` (mevcut), `motor_review` kolonu (Task 1).
- Produces:
  - config `gnubg.motor_authoritative` = `env('GNUBG_MOTOR_AUTHORITATIVE','off')` (`off|admin`).
  - `MatchResult::motorAuthoritative(?array $adminIds = null): bool` — `$adminIds` verilirse user_id/opponent_user_id üyeliğini IN-MEMORY kontrol eder (DB YOK, liste için); yoksa `involvesAdmin()` (DB). Her hâlde `config(...)==='admin'` şartı.
  - `MatchResult::authoritativeReview(int $plies = 2): array` — `motorAuthoritative()` ise: motor_review geçerli JSON (ok=true) → onu döner + `engine='motor'`; motor_review NULL → `{ok:false,error:'motor-review-missing',engine:'motor'}`; bozuk → `{ok:false,error:'motor-review-corrupt',engine:'motor'}`. **gnubg'ye DÜŞMEZ.** `motorAuthoritative()` değilse → `gnubgReview($plies)` + `engine='gnubg'`.

- [ ] **Step 1: Write the failing test** `MotorAuthoritativeResolverTest`

```php
public function test_flag_off_returns_gnubg(): void {
    config(['gnubg.motor_authoritative' => 'off']);
    $mr = /* admin match + motor_review dolu */;
    $this->assertSame('gnubg', $mr->authoritativeReview()['engine']);
}
public function test_admin_match_with_motor_review_returns_motor(): void {
    config(['gnubg.motor_authoritative' => 'admin']);
    $mr = /* involvesAdmin + motor_review = {"ok":true,"log":[...]} */;
    $r = $mr->authoritativeReview();
    $this->assertSame('motor', $r['engine']);
    $this->assertTrue($r['ok']);
}
public function test_admin_match_without_motor_review_surfaces_motor_absent(): void {
    config(['gnubg.motor_authoritative' => 'admin']);
    $mr = /* involvesAdmin + motor_review NULL, gnubg_review dolu */;
    $r = $mr->authoritativeReview();
    $this->assertSame('motor', $r['engine']); // gnubg'ye DÜŞMEZ
    $this->assertFalse($r['ok']);
    $this->assertSame('motor-review-missing', $r['error']);
}
public function test_corrupt_motor_review_surfaces_error(): void {
    config(['gnubg.motor_authoritative' => 'admin']);
    $mr = /* involvesAdmin + motor_review = "{bozuk" */;
    $r = $mr->authoritativeReview();
    $this->assertSame('motor', $r['engine']);
    $this->assertFalse($r['ok']); // motor-review-corrupt, gnubg DEĞİL
}
public function test_non_admin_match_returns_gnubg_even_with_flag(): void {
    config(['gnubg.motor_authoritative' => 'admin']);
    $mr = /* non-admin + motor_review dolu */;
    $this->assertFalse($mr->motorAuthoritative());
    $this->assertSame('gnubg', $mr->authoritativeReview()['engine']);
}
public function test_motor_authoritative_with_precomputed_ids_no_db(): void {
    config(['gnubg.motor_authoritative' => 'admin']);
    // $mr->user_id adminIds içinde -> true; involvesAdmin() DB çağrısı YAPILMAMALI (adminIds verildi)
    $this->assertTrue($mr->motorAuthoritative([$adminUserId]));
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorAuthoritativeResolverTest` → FAIL.
- [ ] **Step 3:** config anahtarı + iki metodu ekle. `authoritativeReview`: `motorAuthoritative()` ise motor_review decode → ok=true ise döndür (engine=motor), NULL ise `{ok:false,error:'motor-review-missing',engine:'motor'}`, decode null (bozuk) ise `{ok:false,error:'motor-review-corrupt',engine:'motor'}` — **gnubg'ye düşme**; değilse `gnubgReview($plies)`+engine=gnubg. `motorAuthoritative($adminIds)`: `$adminIds!==null` → `array_intersect(array_filter([user_id,opponent_user_id]),$adminIds)!==[]`; else `involvesAdmin()`; her hâlde `config('gnubg.motor_authoritative')==='admin'` şartı (motor verisine BAKMAZ).
- [ ] **Step 4: Run** `php artisan test --filter=MotorAuthoritativeResolverTest` → PASS.
- [ ] **Step 5: Commit** `feat(motor-faz4a): motor_authoritative bayragi + MatchResult resolver`

---

### Task 3: Review tüketicilerini resolver'a bağla + engine alanı

**Files:**
- Modify: `backend/app/Http/Controllers/AuthController.php:2206` (`matchGnubgReview`)
- Modify: `backend/app/Http/Controllers/RoomController.php:1416` (`roomSummary`)
- Test: `backend/tests/Feature/MotorAuthoritativeReviewEndpointTest.php`

**Interfaces:**
- Consumes: `MatchResult::authoritativeReview($plies)` (Task 2).

- [ ] **Step 1: Write the failing test** — admin maç + bayrak admin + motor_review dolu iken:
```php
// matchGnubgReview endpoint motor log'u + engine=motor döner
public function test_review_endpoint_serves_motor_for_admin_match(): void { /* GET tavlatv-review -> body['engine']==='motor', log motor'unki */ }
// bayrak off -> gnubg (regresyon)
public function test_review_endpoint_gnubg_when_flag_off(): void { /* engine==='gnubg' */ }
```
(roomSummary için: motorAuthoritative ODA BAŞINA BİR KEZ hesapla, `$src` satırına uygula — N+1 yok.)

- [ ] **Step 2: Run** `php artisan test --filter=MotorAuthoritativeReviewEndpointTest` → FAIL.
- [ ] **Step 3:** İki çağrı yerinde `$x->gnubgReview($plies)` → `$x->authoritativeReview($plies)`. Response'a `engine` alanını ekle (authoritativeReview döndürüyor; payload'a taşı). roomSummary'de motorAuthoritative tek kez.
- [ ] **Step 4: Run** `php artisan test --filter="MotorAuthoritativeReviewEndpointTest|roomSummary|MatchReview"` → PASS.
- [ ] **Step 5: Commit** `feat(motor-faz4a): review tuketicileri authoritativeReview + engine alani`

---

### Task 4: PR sayısı alanlarını resolver'a bağla + engine (myMatches/sonuç)

**Files:**
- Modify: `backend/app/Http/Controllers/AuthController.php` (`myMatches` ~1883; motor_* kolon seçimi + per-maç tercih)
- Modify: `backend/app/Http/Controllers/RoomController.php` (`roomSummary` PR alanları — varsa sonuç payload'ı)
- Test: `backend/tests/Feature/MotorAuthoritativePrTest.php`

**Interfaces:**
- Consumes: `MatchResult::motorAuthoritative(?array $adminIds)` (Task 2).

- [ ] **Step 1: Write the failing test** `MotorAuthoritativePrTest`
```php
public function test_my_matches_serves_motor_pr_for_admin_match(): void {
    config(['gnubg.motor_authoritative' => 'admin']);
    // admin kullanıcı, motor_pr dolu maç -> listede o maçın pr/gnubg_pr alanı = motor_pr, engine='motor'
    $row = /* response'tan o maç */;
    $this->assertSame($expectedMotorPr, $row['gnubg_pr']);  // otoriter alan motor'dan
    $this->assertSame('motor', $row['engine']);
    // DB DEĞİŞMEDİ (saf gösterim)
    $this->assertSame($origGnubgPr, $mr->fresh()->gnubg_pr);
}
public function test_my_matches_unchanged_when_flag_off(): void { /* engine yok/gnubg, pr = gnubg_pr */ }
public function test_my_matches_non_admin_match_unchanged(): void { /* bayrak admin ama non-admin maç -> gnubg */ }
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorAuthoritativePrTest` → FAIL.
- [ ] **Step 3:** `myMatches`: `motor_pr`/`motor_checker_pr`/`motor_cube_pr`/`motor_opponent_*` kolonlarını seçime ekle; admin ID setini BİR KEZ çek (`User::where('is_admin',true)->pluck('id')`); her maç için `motorAuthoritative($adminIds)` ise gösterilen pr/checker/cube/opponent alanları = motor_* değerleri (**motor_pr NULL olsa bile motor_*; gnubg_pr'a DÜŞME** — test duruşu) + `engine='motor'` (viewer self/opponent eşlemesi mevcut gnubg mantığıyla aynı). DB değeri EZİLMEZ.
- [ ] **Step 4: Run** `php artisan test --filter="MotorAuthoritativePrTest|MyMatches|MatchAnalytics"` → PASS.
- [ ] **Step 5: Commit** `feat(motor-faz4a): PR alanlari motorAuthoritative maclarda motor_* + engine`

---

### Task 5: Backfill komutu

**Files:**
- Create: `backend/app/Console/Commands/MotorReviewBackfill.php`
- Test: `backend/tests/Feature/MotorReviewBackfillTest.php`

**Interfaces:**
- Consumes: `MotorShadowPrJob` (Task 1 sonrası motor_review saklar).
- Produces: `tavla:motor-review-backfill {--limit=}` — admin + `motor_review IS NULL` maçlar için `MotorShadowPrJob::dispatch`. Resumable (null kalanları tekrar seçer), best-effort.

- [ ] **Step 1: Write the failing test** — admin + motor_review-null maç için job dispatch; non-admin VEYA motor_review-dolu için ETMEZ:
```php
public function test_backfill_dispatches_only_admin_missing_review(): void {
    Queue::fake();
    // admin maç A (motor_review null), admin maç B (motor_review dolu), non-admin maç C (null)
    $this->artisan('tavla:motor-review-backfill');
    Queue::assertPushed(MotorShadowPrJob::class, 1); // yalnız A
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorReviewBackfillTest` → FAIL.
- [ ] **Step 3:** Komutu yaz: admin ID setini bir kez çek, `MatchResult::whereNull('motor_review')->where(fn($q)=>$q->whereIn('user_id',$ids)->orWhereIn('opponent_user_id',$ids))->chunkById(...)` → her maça `MotorShadowPrJob::dispatch`. `--limit` desteği. Mevcut `*:backfill` komut desenini izle.
- [ ] **Step 4: Run** `php artisan test --filter=MotorReviewBackfillTest` → PASS.
- [ ] **Step 5: Commit** `feat(motor-faz4a): tavla:motor-review-backfill resumable komut`

---

### Task 6: Frontend "TavlaTVMotor" rozeti

**Files:**
- Modify: analizi/incelemeyi gösteren bileşen(ler) — `src/ui/BlunderLog.tsx` ve/veya `src/App.tsx` MatchReport/MatchAnalytics görünümleri (review/PR başlığı); `src/api.ts` (response tipine `engine?` alanı)
- Test: `src/analysis/matchSummary.test.ts` yanında yeni `src/ui/engineBadge.test.ts(x)` VEYA mevcut bileşen testine ekleme

**Interfaces:**
- Consumes: API review + PR yanıtındaki `engine: 'motor'|'gnubg'` (Task 3/4).

- [ ] **Step 1: Write the failing test** — (a) `engine==='motor'` + ok:true → "TavlaTVMotor" rozeti render edilir; (b) `'gnubg'`/undefined → rozet render EDİLMEZ (mevcut görünüm); (c) `engine==='motor'` + ok:false → görünür "Motor analizi yok/hata" mesajı (crash YOK, gnubg'ye düşme YOK). (vitest + testing-library; mevcut src test desenini izle.)
- [ ] **Step 2: Run** `npm test -- engineBadge` (veya ilgili dosya) → FAIL.
- [ ] **Step 3:** `api.ts` response tipine `engine?: 'motor'|'gnubg'`; analiz/inceleme başlığına `engine==='motor'` ise küçük "TavlaTVMotor" rozeti (mevcut rozet/etiket stilini izle). `'gnubg'`/undefined → gösterme (mevcut görünüm). **Motor-eksik/hata (engine='motor' + ok:false): görünür "Motor analizi yok/hata" göster — gnubg'ye düşme, CRASH etme** (test duruşu: eksik görünsün).
- [ ] **Step 4: Run** `npm test` → PASS.
- [ ] **Step 5: Commit** `feat(motor-faz4a): engine='motor' -> TavlaTVMotor rozeti`

---

## Aktivasyon (kod DEĞİL — deploy sonrası KULLANICI)

1. Frontend: `npm run deploy:build` → `git add backend/public` → commit (dist canlıya ulaşır).
2. A2 havuzu aktif + shadow koşuyor olmalı (motor_pr/motor_review dolsun). Değilse önce A2 aktivasyonu.
3. `tavla:motor-review-backfill` (mevcut admin maçlarının motor_review'ini doldur).
4. `backend/.env`: `GNUBG_MOTOR_AUTHORITATIVE=admin` → `config:cache` + `queue:restart` + php-fpm restart.
5. Doğrula: admin maçında analiz "TavlaTVMotor" rozetiyle + motor PR/blunder listesi; non-admin maç değişmemiş; rating değişmemiş.
   Geri alma: `GNUBG_MOTOR_AUTHORITATIVE=off` (anında Faz-3'e döner).

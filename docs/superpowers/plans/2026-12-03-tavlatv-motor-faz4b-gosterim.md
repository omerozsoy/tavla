# TavlaTVMotor Faz-4b (gösterim) — motor herkese otoriter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Motor'u Faz-4a'daki admin-maçı kapsamından ÇIKARIP, bir bayrak moduyla ('all') TÜM kullanıcıların maçlarında GÖSTERİMDE otoriter yapmak (motor-only, fallback yok). Rating/career bu planda DOKUNULMAZ (Faz-5).

**Architecture:** Faz-4a'nın tüm gösterim altyapısı (`motor_review`, `authoritativeReview()`, review+PR wiring, frontend rozet/hata) `MatchResult::motorAuthoritative()` tek resolver'ından geçer. Faz-4b = bu resolver'a **'all' modu** ekler: `config('gnubg.motor_authoritative')==='all'` → her maç otoriter (involvesAdmin'siz); 'admin' → Faz-4a (involvesAdmin); 'off' → gnubg. Endpoint/frontend DEĞİŞMEZ (hepsi resolver'a bağlı). Shadow'un herkese koşması (`motor_shadow_admin_only=false`) + A2 havuz ölçeği + geçmiş backfill = AKTİVASYON adımları (ayrı plan/operasyon).

**Tech Stack:** Laravel 12 (PHP 8.4, `php artisan test` sqlite :memory:). Frontend değişmez.

**Spec:** Bu plan kısa-tasarımı kendi içinde taşır (brainstorm kararları aşağıda). İlgili: Faz-4a tasarımı `docs/superpowers/specs/2026-12-02-tavlatv-motor-faz4a-cutover-design.md`.

## Global Constraints

- **Yalnız GÖSTERİM.** Rating/career/rütbe/match_results.pr/gnubg_pr DB değerleri DOKUNULMAZ — gnubg-türevli kalır (Faz-5). ⚠ Kabul edilen sonuç: 'all' modda her kullanıcı motor PR görür ama rating'i gnubg'den → görünür ayrışma (geçici, Faz-5'e kadar).
- **MOTOR-ONLY, fallback YOK — 'all' dahil (kullanıcı direktifi).** 'all' modda motor_review yok/bozuksa gnubg'ye DÜŞÜLMEZ; `{ok:false,engine:'motor'}` / "motor analizi yok" yüzer (Faz-4a `authoritativeReview` mantığı aynen geçerli; motorAuthoritative()=true olan HER maça uygulanır).
- **ADD-ONLY / geriye dönük.** Yeni mod 'all' bir değer; default 'off'. 'off'/'admin' davranışı BİT-BİT değişmez (Faz-4a regresyonu yok).
- **Tek resolver.** 'all' kararı YALNIZ `motorAuthoritative()` içinde; endpoint'lere config==='admin'/'all' hardcode SIZMAZ (hepsi resolver'ı çağırır).

## Review Focus

- **'all' modda NON-admin maç** → myMatches + roomSummary + matchGnubgReview hepsi motor servis etmeli (Faz-4a'da non-admin=gnubg'ydi; 'all'da motor). → Task 2 endpoint testleri.
- **'off'/'admin' regresyonu** → 'all' eklemesi mevcut off (gnubg) + admin (involvesAdmin) davranışını değiştirmemeli. → Task 1 testleri (off→false, admin→involvesAdmin korunur).
- **'all' + motor_review yok (backfill öncesi geçmiş maç)** → motor-only: `{ok:false,engine:'motor'}` / null PR (gnubg'ye düşmez) — Faz-4a davranışı 'all'da da aynı. → Task 1/2 testleri.
- **myMatches adminIds optimizasyonu 'all'da** → 'all' modda `$motorAdminIds` boş geçse de `motorAuthoritative([])` 'all' erken-return true dönmeli (N+1 yok, involvesAdmin çağrılmaz). → Task 1 testi.
- **'all' modda rating yazımı TETİKLENMEZ** → saf gösterim; match_results.pr/gnubg_pr + rating değişmez. → Task 2 testi (DB değişmez assert).

---

### Task 1: `motorAuthoritative()` 'all' modu + config

**Files:**
- Modify: `backend/config/gnubg.php` (`motor_authoritative` yorumu: off|admin|**all**)
- Modify: `backend/app/Models/MatchResult.php` (`motorAuthoritative()` ~379 + `authoritativeReview` docblock ~397)
- Test: `backend/tests/Feature/MotorAuthoritativeAllModeTest.php`

**Interfaces:**
- Consumes: `involvesAdmin()` (mevcut), config `gnubg.motor_authoritative`.
- Produces: `motorAuthoritative(?array $adminIds=null): bool` — yeni sıra: `$mode='all'` → `true` (involvesAdmin'siz, adminIds'e bakmaz); `$mode!=='admin'` → `false` (off); aksi (admin) → mevcut adminIds/involvesAdmin mantığı. `authoritativeReview()` DEĞİŞMEZ (motorAuthoritative()'e dayanır → 'all' otomatik akar).

- [ ] **Step 1: Write the failing test** `MotorAuthoritativeAllModeTest`

```php
public function test_all_mode_true_for_non_admin_match(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    $mr = /* iki non-admin oyunculu maç */;
    $this->assertTrue($mr->motorAuthoritative());
}
public function test_all_mode_true_without_db_when_adminids_passed(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    // 'all' erken-return -> involvesAdmin DB çağrısı YOK; adminIds=[] bile true
    DB::enableQueryLog();
    $this->assertTrue($mr->motorAuthoritative([]));
    $this->assertEmpty(array_filter(DB::getQueryLog(), fn($q)=>str_contains($q['query'],'is_admin')));
}
public function test_all_mode_authoritative_review_is_motor_for_non_admin(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    $mr = /* non-admin + motor_review={"ok":true,...} */;
    $this->assertSame('motor', $mr->authoritativeReview()['engine']);
}
public function test_all_mode_motor_missing_no_fallback(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    $mr = /* non-admin + motor_review NULL, gnubg_review dolu */;
    $r = $mr->authoritativeReview();
    $this->assertSame('motor', $r['engine']); // gnubg'ye DÜŞMEZ
    $this->assertFalse($r['ok']);
}
public function test_off_and_admin_modes_unchanged(): void {
    config(['gnubg.motor_authoritative' => 'off']);
    $this->assertFalse($mr->motorAuthoritative());
    config(['gnubg.motor_authoritative' => 'admin']);
    $this->assertSame($mr->involvesAdmin(), $mr->motorAuthoritative()); // admin=involvesAdmin
}
```

- [ ] **Step 2: Run** `cd backend && php artisan test --filter=MotorAuthoritativeAllModeTest` → FAIL ('all' henüz false döner).
- [ ] **Step 3:** `motorAuthoritative()`: başa `$mode = config('gnubg.motor_authoritative'); if ($mode === 'all') return true; if ($mode !== 'admin') return false;` ekle, kalan (admin) mantık aynı. config yorumunu off|admin|all güncelle. `authoritativeReview` docblock'unu "flag=admin VEYA all → motor" diye düzelt (kod değişmez).
- [ ] **Step 4: Run** `php artisan test --filter="MotorAuthoritativeAllModeTest|MotorAuthoritativeResolver"` → PASS (yeni + Faz-4a resolver testleri regresyonsuz).
- [ ] **Step 5: Commit** `feat(motor-faz4b): motorAuthoritative 'all' modu (herkes)`

---

### Task 2: Endpoint entegrasyon — 'all' non-admin maça motor servis eder

**Files:**
- Test: `backend/tests/Feature/MotorAllModeEndpointTest.php` (yeni; KOD değişikliği beklenmez — testler resolver'ın endpoint'lere doğru aktığını KANITLAR; bir test kırılırsa o gizli `==='admin'` sızıntısını ortaya çıkarır → düzelt)

**Interfaces:**
- Consumes: Task 1 'all' modu; mevcut `myMatches`/`roomSummary`/`matchGnubgReview` (Faz-4a).

- [ ] **Step 1: Write the failing test** `MotorAllModeEndpointTest` — bayrak 'all', NON-admin oyunculu maç + motor_review/motor_pr dolu:
```php
public function test_my_matches_serves_motor_for_non_admin_under_all(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    // non-admin kullanıcı kendi maçını listeler -> o maçın otoriter pr alanı = motor_pr, engine='motor'
    // + DB gnubg_pr DEĞİŞMEDİ (saf gösterim)
}
public function test_review_endpoint_serves_motor_for_non_admin_under_all(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    // GET tavlatv-review non-admin maç -> body engine='motor', motor log
}
public function test_room_summary_serves_motor_for_non_admin_under_all(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    // roomSummary non-admin maç -> authPr motor_*, engine='motor'
}
public function test_all_mode_does_not_mutate_db_or_rating(): void {
    config(['gnubg.motor_authoritative' => 'all']);
    // myMatches isteği sonrası match_results.gnubg_pr/pr + users.rating DEĞİŞMEMİŞ
}
```

- [ ] **Step 2: Run** `php artisan test --filter=MotorAllModeEndpointTest` → ya PASS (resolver zaten akıyor, Task 1 yeterli) ya da FAIL (bir endpoint config==='admin' hardcode'u saklıyor).
- [ ] **Step 3:** Testler Step 2'de GEÇTİYSE kod değişikliği YOK (yalnız testler eklenir — 'all' akışını kilitler). FAIL ettiyse: kıran endpoint'teki gizli `config==='admin'` / involvesAdmin hardcode'unu `motorAuthoritative()` çağrısına çevir (tek nokta). Non-admin maçın rating'ine/pr'ına DOKUNMA.
- [ ] **Step 4: Run** `php artisan test --filter="MotorAllModeEndpointTest|MotorAuthoritative|MyMatches|roomSummary"` → PASS.
- [ ] **Step 5: Commit** `test(motor-faz4b): 'all' modu endpoint entegrasyon (non-admin motor) + DB/rating değişmez`

---

## Aktivasyon (kod DEĞİL — sıralı, deploy sonrası KULLANICI)

⚠ **Sıra önemli** — 'all' motor-only olduğundan motor_review'i olmayan maçlar "motor analizi yok" gösterir:
1. **Shadow'u herkese aç:** `backend/.env` `GNUBG_MOTOR_SHADOW_ADMIN_ONLY=false` → config:cache + queue:restart. Artık BİTEN HER maç motor_review biriktirir (A2 background havuzu yükü karşılar — havuz aktif olmalı, A2 aktivasyonu).
2. **Birikme + hazırlık kapısı:** bir süre herkesin shadow'u birikince `php artisan tavla:motor-review-backfill` + `tavla:motor-shadow-report` (Δ motor-vs-gnubg) → sapma kabul edilebilir mi? ("shadow-diff temiz" go/no-go).
3. **Geçmiş backfill:** `tavla:motor-review-backfill` admin-only değil artık (admin ID filtresi kalkınca tüm null'lar) — ⚠ bu komut şu an admin-filtreli (Faz-4a Task 5); 'all' için TÜM maçları kapsaması gerekir → **bu AYRI küçük iş** (backfill'in admin-filtresini bayrak moduna göre genişlet) VEYA 5-backfill planına bırak. Backfill bitmeden 'all' = mass "motor yok" (kullanıcı direktifi motor-only, kabul ama UX ağır → backfill ÖNCE önerilir).
4. **Flip:** `GNUBG_MOTOR_AUTHORITATIVE=all` → config:cache + queue:restart + php-fpm restart. Geri al: `=admin` (Faz-4a'ya) veya `=off`.
5. Doğrula: non-admin kullanıcı maçında "TavlaTVMotor" rozeti + motor analiz; rating hâlâ gnubg (ayrışma beklenir — Faz-5'e kadar).

## Kapsam dışı (sonraki planlar)
- **Rating/career motora** (reportRating/PR-bonus/zincir) + **geçmiş rating yeniden-türetme** = Faz-5 (yüksek risk, ayrı).
- **Backfill'in 'all' kapsamı** (admin-filtresiz tüm maçlar) = 5-backfill veya küçük takip (yukarıda 3).
- `.rep-engine-badge`/`.rep-motor-error` CSS (Faz-4a deferred) — aktivasyonda ekle.

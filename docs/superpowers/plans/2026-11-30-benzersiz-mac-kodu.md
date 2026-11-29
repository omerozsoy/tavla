# Benzersiz Maç Kodu (sayısal) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (native) to implement task-by-task. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Her maçı, canlı davet dahil her yerde kullanılan benzersiz 6-haneli rastgele sayısal kodla tanımla; mevcut maçları backfill et.

**Architecture:** Kod üretimini tek `Room::newCode()` helper'ında topla (rooms.code + match_results.room_code'a karşı benzersiz, asla geri dönüştürülmez). İki mevcut 5-harfli üreteci (RoomController + PresenceController) buna yönlendir. Geçmişi maç-başına-atomik backfill komutu ile sayıya çevir (rooms + match_results + match_moves + commissions kilit adımda).

**Tech Stack:** Laravel 12 (PHP 8.4), React 19 + Vite, PHPUnit (sqlite :memory:), vitest.

**Spec:** `docs/superpowers/specs/2026-11-30-benzersiz-mac-kodu-design.md`

## Global Constraints
- Kod formatı: `(string) random_int(100000, 999999)` — 6 hane, ardışık DEĞİL.
- Benzersizlik: hem `rooms.code` hem `match_results.room_code`'a karşı (asla geri dönüştürme).
- Backfill maç-başına TEK transaction; hariç: null/`''` kod, `^\d{6}$`, `^T` (turnuva komisyonu), aktif (`playing`/`waiting`) oda.
- Türkçe yanıt/commit mesajı serbest; Pint ile format; backend testleri sqlite.

## Review Focus
- Yeniden kullanılan kod (MCX6B: 2 maç) → backfill İKİ ayrı numaraya bölmeli, oyuncu satırlarını ASLA ayırmamalı. (Task 3 testi)
- Yarı-dönüşmüş durum: backfill yarıda kesilirse `where('room_code',$numeric)` eski satırı bulamaz → atomiklik + idempotent re-run. (Task 3 testi)
- `match_moves` güncellenmezse .mat export boş döner → backfill match_moves'u da yazar. (Task 3 testi)
- Turnuva komisyonu `'T'+id` kodu yanlışlıkla çevrilirse komisyon kaydı kopar → filtre dışlar. (Task 3 testi)
- newCode mevcut bir koda çakışırsa (rooms VEYA match_results) → tekrar üret. (Task 1 testi)

---

### Task 1: `Room::newCode()` ortak helper + iki üreteci yönlendir

**Files:**
- Modify: `backend/app/Models/Room.php` (yeni static `newCode()`)
- Modify: `backend/app/Http/Controllers/RoomController.php:102` (generateCode → newCode delege)
- Modify: `backend/app/Http/Controllers/PresenceController.php` (~436 davet üreteci → newCode)
- Test: `backend/tests/Feature/RoomCodeNewCodeTest.php`

**Interfaces:**
- Produces: `Room::newCode(): string` — 6 haneli, `rooms.code` ve `match_results.room_code`'da var olmayan kod.

- [ ] **Step 1: Failing test** `RoomCodeNewCodeTest`:
  - `test_newcode_is_six_digits`: `preg_match('/^\d{6}$/', Room::newCode())`.
  - `test_newcode_avoids_existing_room_and_match_result_codes`: tüm 6-haneli alanı daraltmak yerine — seed: bir Room `code=100001`, bir MatchResult `room_code=100002`; `newCode()` 100 kez çağır, dönen hiçbiri 100001/100002 olmamalı (veya: mevcut kodları mock'layıp exists→ikinci denemeye düştüğünü doğrula). Basit: `Room::factory` yok → `Room::create([...])` + `MatchResult::create([...])` ile iki kod ekle, `newCode()`’un bu ikisini döndürmediğini N denemede doğrula.
- [ ] **Step 2: Run → FAIL** (`php artisan test --filter=RoomCodeNewCodeTest`). Expected: `newCode` undefined.
- [ ] **Step 3: Implement** `Room::newCode()`:
  ```php
  public static function newCode(): string
  {
      do {
          $code = (string) random_int(100000, 999999);
      } while (static::where('code', $code)->exists()
          || \App\Models\MatchResult::where('room_code', $code)->exists());
      return $code;
  }
  ```
  `RoomController::generateCode()` gövdesini `return Room::newCode();` yap (imza korunur, çağıranlar değişmez). PresenceController'daki 5-harfli döngüyü `$code = Room::newCode();` ile değiştir.
- [ ] **Step 4: Run → PASS.**
- [ ] **Step 5: Commit** (`feat(mac-kodu): Room::newCode 6-haneli benzersiz helper + iki ureteci yonlendir`).

---

### Task 2: Frontend davet girişi sayısal

**Files:**
- Modify: `src/ui/FriendGameSetup.tsx:240` (katılma input)

**Interfaces:** yok (UI).

- [ ] **Step 1: Değiştir** — `onChange` sanitizer `value.toUpperCase().replace(/\s/g,'')` → `value.replace(/[^0-9]/g,'')`; `maxLength={5}`→`{6}`; `autoCapitalize="characters"` kaldır, `inputMode="numeric"` ekle; placeholder'ı 6-haneli örneğe güncelle (örn. `487205`).
- [ ] **Step 2: Typecheck** `npm run typecheck` → PASS.
- [ ] **Step 3: Commit** (`feat(mac-kodu): davet giris alani sayisal 6-hane`). (Trivial sanitizer — ayrı test yok.)

---

### Task 3: `tavla:matchcode-backfill` komutu

**Files:**
- Create: `backend/app/Console/Commands/MatchCodeBackfill.php`
- Test: `backend/tests/Feature/MatchCodeBackfillTest.php`

**Interfaces:**
- Consumes: `Room::newCode()` (Task 1).
- Produces: artisan `tavla:matchcode-backfill` — tüm uygun maçların kodunu sayıya çevirir; idempotent.

- [ ] **Step 1: Failing tests** `MatchCodeBackfillTest`:
  - `test_splits_reused_code_into_two_matches`: iki ayrı maç, aynı `room_code='MCX6B'`, farklı `created_at` (ör. 10 gün arayla), her maçta 2 `match_results` satırı. Komut sonrası: 4 satır da `^\d{6}$`; ilk maçın 2 satırı AYNI kod, ikinci maçın 2 satırı AYNI kod, iki maç FARKLI kod.
  - `test_updates_match_moves_and_rooms_lockstep`: bir maç (`room_code='ABCDE'`) + aynı kodlu `rooms` satırı (`finished`) + 1 `match_moves` satırı. Komut sonrası üçünün de kodu yeni sayı ve BİRBİRİNE eşit.
  - `test_idempotent`: komutu iki kez çalıştır; ikinci çalıştırma hiçbir sayısal kodu değiştirmez (zaten `^\d{6}$` atlanır).
  - `test_excludes_tournament_and_null`: `room_code='T42'` ve `room_code=null` satırlar değişmeden kalır.
  - `test_skips_active_rooms`: `rooms.status='playing'` + aynı kodlu match_results — aktif oda kodu backfill edilmez (match_results de atlanır, desync olmasın).
- [ ] **Step 2: Run → FAIL** (komut yok).
- [ ] **Step 3: Implement** `MatchCodeBackfill` (signature `tavla:matchcode-backfill {--dry}`):
  - Uygun `match_results` room_code'larını seç: `whereNotNull('room_code')`, `room_code != ''`, `room_code NOT REGEXP '^[0-9]{6}$'`, `room_code NOT LIKE 'T%'`.
  - Aktif oda filtresi: o koda ait `rooms` satırı `playing`/`waiting` ise atla.
  - Grupla: `(room_code, created_at ≤120sn pencere)` → maç grupları. Her grup için `Room::newCode()`:
    ```
    DB::transaction(fn () => [
      MatchResult whereIn(ids) update room_code,
      Room where(old code) finished update code,
      MatchMove where(old code) update room_code,
      Commission where(old code) update room_code (tablo varsa),
    ]);
    ```
  - `--dry`: yalnız sayar/raporlar, yazmaz.
  - Resumable: `^\d{6}$` zaten atlandığından yeniden çalıştırma kaldığı yerden devam.
- [ ] **Step 4: Run → PASS** (`php artisan test --filter=MatchCodeBackfillTest`).
- [ ] **Step 5: Pint + Commit** (`feat(mac-kodu): tavla:matchcode-backfill gecmis kodlari sayiya cevir (atomik, idempotent)`).

---

### Task 4: Doğrulama (üretim backfill AYRI — kullanıcı tetikler)
- [ ] Tüm backend testleri: `cd backend && php artisan test` → yeşil.
- [ ] `npm run typecheck` → yeşil.
- [ ] Üretimde backfill ÇALIŞTIRMA bu planın parçası DEĞİL — deploy sonrası kullanıcı/ayrı adım (`--dry` ile önce say). Deploy akışı CLAUDE.md kuralı (QD + kullanıcı).

# TavlaTVMotor — rating ×2 + career/rank admin-scoped (match-level, COALESCE) — Tasarım

**Tarih:** 2026-12-04
**Durum:** Taslak
**İlgili:** Faz-6 (bot admin-scoped, main) · Faz-5a (×2 bonus motor_pr) · Faz-5b (career/rank motor_pr) · [[yeni-motor-once-kullanici-test-sonra-yayin-2026-12-03]]

## Niyet ve neden

Faz-6 botu + Faz-4a analiz gösterimini admin-scoped motora aldı. Kullanıcı rating ×2 bonusu + kariyer
PR/rütbeyi de **admin maçları için** motora istiyor — AMA `motor_rating`/`motor_career` şu an **GLOBAL bool**
(kodda admin kontrolü yok): true yapmak TÜM kullanıcıları vurur (non-admin ×2 bonusu kesilir / herkesin
rütbesi çöker, çünkü geçmişte motor_pr yok). Bu kullanıcının KESİN KURALINI ihlal eder.

**Çözüm: COALESCE(motor_pr, gnubg_pr).** `motor_shadow_admin_only=true` olduğundan motor_pr **yalnız
admin maçlarında** hesaplanır. Dolayısıyla `motor_pr ?? gnubg_pr` per-maç:
- Admin maçı → motor_pr dolu → **motor**.
- Non-admin maçı → motor_pr null → **gnubg_pr'a düşer** → non-admin HİÇ etkilenmez (sıfır regresyon).
= tam **match-level** admin kapsamı (kullanıcı seçimi) + global bayrak olsa bile non-admin güvenli.

## Hedefler

- `motor_rating` / `motor_career` açıkken (`!= 'off'`): PR kaynağı **per-maç `motor_pr ?? gnubg_pr`**,
  ağırlık **`motor_pr_decisions ?? pr_decisions`**.
- **non-admin invariant:** motor_pr'ı olmayan (non-admin) maçlar BİREBİR gnubg davranışı (fallback) →
  non-admin kullanıcıların rating ×2 bonusu + kariyer/rütbesi DEĞİŞMEZ.
- Kapalı (`off`, default) → BİREBİR mevcut gnubg (regresyon yok).
- Geri-alınabilir: `off` → gnubg; motor_pr kolonları kalır.

## Hedef-olmayanlar / Anti-hedefler

- motor_shadow scope'unu değiştirmek (admin-only kalır; motor_pr'ın NEREDE olduğunu o belirler).
- Geçmiş motor_pr backfill (yok; forward-only — admin yeni maç oynadıkça motor_pr birikir; geçmiş admin
  maçları motor_pr'sız → o maçlar COALESCE ile gnubg'den sayılır, zehir yok).
- Strict "motora geç, null ise bekle" (5a no-fake-0) — ARTIK COALESCE (null → gnubg_pr, bekleme yok).
  Match-level için doğru davranış budur.
- Analiz gösterimi (motor_authoritative) — zaten admin-scoped, DOKUNULMAZ.

## Kısıtlar

- Admin kapsamı DATA'dan gelir (motor_pr nerede varsa), ek admin-id CASE'i GEREKMEZ → basit + sağlam.
- İdempotent/geri-alınabilir. `off` bit-bit gnubg.
- gnubg_pr + mevcut türevler KORUNUR.

## Mevcut durum (buldum)

- `PrRatingBonus::apply` (satır 29): `$prCol = config('gnubg.motor_rating') ? 'motor_pr' : 'gnubg_pr'` —
  GLOBAL bool, strict motor_pr (null → no-fake-0 return). winner/loser `$row->{$prCol}` 3 yerde.
- `CareerPrService` (40,74): `(bool) config('gnubg.motor_career')` → `$prCol`/`$decCol` seçer;
  `eligibleMatches` whereNotNull($prCol)+$decCol>=MIN; `recalc` Σ($prCol×$decCol)/Σ.
- `RankProgress::forUser` (34): aynı `(bool) motor_career` → $prCol/$decCol.
- `MotorShadowPrJob` (126): `config('gnubg.motor_rating')` truthy → PrRatingBonus::apply çağırır.
- config: `motor_rating`/`motor_career` = `(bool) env(..., false)`.

## Yaklaşım (seçildi: A — COALESCE)

- **(A) COALESCE(motor_pr, gnubg_pr) + bayrak off|admin|all** (admin==all==COALESCE; scope shadow'dan).
- (B) Faz-6-tarzı açık admin-id CASE (match involvesAdmin) — ELENDİ: motor_pr zaten yalnız admin
  maçlarında var → COALESCE aynısını DATA ile yapar, admin-id listesi/sorgu gereksiz. YAGNI.
- (C) strict motor_pr (mevcut 5a/5b) — ELENDİ: global, non-admin'i kırar (kullanıcı kuralı).

## Tasarım (kararlar)

### 1) Config
- `motor_rating` => `env('GNUBG_MOTOR_RATING', 'off')` (string); `motor_career` => `env('GNUBG_MOTOR_CAREER', 'off')`.
  (bool→string; default 'off' = mevcut davranış.) Okuyucular **`!== 'off'`** ile kontrol eder ('off' string
  truthy olduğundan eski `? :` BUG olurdu → düzeltilmeli).

### 2) PrRatingBonus::apply (COALESCE)
- `$motorRating = config('gnubg.motor_rating', 'off') !== 'off';`
- winner/loser PR = `$motorRating ? ($row->motor_pr ?? $row->gnubg_pr) : $row->gnubg_pr` (yardımcı closure).
- 3 okuma noktası (hazırlık null-check, eligibility karşılaştırma, log) bu coalesced değeri kullanır.
- null-check: coalesced null ise return (gnubg_pr de null = analiz yok; mevcut davranış). **no-fake-0 KALKAR**
  (motor_pr null → gnubg_pr'a düşer, beklemez). $hasLater/rated/delta/idempotency/bonus matematiği AYNI.

### 3) CareerPrService + RankProgress (COALESCE)
- `$motorCareer = config('gnubg.motor_career','off') !== 'off';`
- `$motorCareer` iken: Σ ve eligibility **DB COALESCE** kullanır:
  - PR değeri: `COALESCE(motor_pr, gnubg_pr)`
  - ağırlık: `COALESCE(motor_pr_decisions, pr_decisions)`
  - eligibility: `(motor_pr IS NOT NULL OR gnubg_pr IS NOT NULL)` + `COALESCE(motor_pr_decisions,pr_decisions) >= MIN`
  - `whereNotNull($prCol)` yerine coalesced-not-null; Σ `selectRaw`/`DB::raw('COALESCE(...)')`.
- `$motorCareer` false iken: BİREBİR mevcut gnubg (gnubg_pr/pr_decisions).
- İki servis de (CareerPrService profil + RankProgress rütbe) aynı COALESCE — ikisi de değişmeli (5b dersi:
  rank_window_pr ayrı kod yolu).

### 4) MotorShadowPrJob tetiği
- satır 126 `config('gnubg.motor_rating')` → `config('gnubg.motor_rating','off') !== 'off'` (string truthy bug fix).

## Test stratejisi

- **PrRatingBonus:** off → gnubg_pr (regresyon, mevcut testler yeşil). on + motor_pr dolu → motor_pr kullanılır.
  **on + motor_pr NULL (non-admin maçı) → gnubg_pr kullanılır, bonus YİNE hesaplanır** (KRİTİK non-admin invariant).
  $hasLater guard korunur.
- **CareerPrService:** off → gnubg (regresyon). on → COALESCE: motor_pr'lı maç motor, motor_pr'sız maç gnubg;
  karışık kullanıcı (bazı maç motor, bazı gnubg) doğru Σ. **on + kullanıcının HİÇ motor_pr'ı yok (non-admin)
  → career BİREBİR gnubg** (invariant).
- **RankProgress:** aynı COALESCE; rank_key non-admin'de değişmez.
- **MotorShadowPrJob:** motor_rating='admin'/'all' → PrRatingBonus çağrılır; 'off' → çağrılmaz (string truthy fix).

## Review Focus

- **non-admin invariant (EN KRİTİK):** motor_rating/career='admin' + kullanıcının/maçın motor_pr'ı YOK →
  rating bonusu + career/rank BİREBİR gnubg (sıfır regresyon). Test: motor_pr=null satırlar.
- off (default) → bit-bit gnubg (regresyon).
- COALESCE DB ifadesi sqlite + mysql'de doğru (test sqlite; canlı mysql) — `COALESCE` ikisinde de standart.
- 'off' string truthy bug: hiçbir okuyucu `config(...) ?` (truthy) kullanmamalı → hepsi `!== 'off'`.
- career Σ: motor_pr'lı + gnubg_pr'lı maçlar KARIŞIK toplanır (motor≈gnubg bit-exact → skala uyumlu, kabul).

## Builder'a bırakılan

- COALESCE'in Eloquent/Query Builder'da tam ifadesi (`selectRaw`/`DB::raw`) — CareerPrService Σ + eligibility.
- PrRatingBonus coalesced-PR yardımcısının tam yeri (winner/loser 3 okuma).
- Worktree: `motor-rating-career-admin` (main 4bfb91dc9'dan).

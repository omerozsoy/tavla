# Task 2 Report — motor_rating bayrağı + PrRatingBonus motor_pr + motor tetiği

**Tarih:** 2026-12-03  
**Commit:** `7b16b0b2f`  
**Durum:** TAMAMLANDI — 4/4 yeni test yeşil, 25/25 mevcut test regresyonsuz

---

## Yapılan değişiklikler

### 1. `backend/config/gnubg.php`
Yeni `motor_rating` anahtarı eklendi (MOTOR SHADOW bloğunun hemen üstüne, kendi bloğuyla):
```php
'motor_rating' => (bool) env('GNUBG_MOTOR_RATING', false),
```
Default `false` → flag off'ta byte-identical davranış.

### 2. `backend/app/Support/PrRatingBonus.php`
- `select` listesine `'motor_pr'` eklendi.
- `apply()` başına `$prCol` resolver eklendi:
  ```php
  $prCol = config('gnubg.motor_rating') ? 'motor_pr' : 'gnubg_pr';
  ```
- 3 okuma noktası `$winner->{$prCol}` / `$loser->{$prCol}` ile değiştirildi:
  1. Readiness null-check
  2. Eligibility `winner < loser` karşılaştırması
  3. `Log::info` `winner_pr` / `loser_pr` alanları (+ `pr_col` eklendi)
- `$hasLater` guard, bonus math, idempotency, rated/delta kontrolleri **değişmedi**.

### 3. `backend/app/Jobs/MotorShadowPrJob.php`
Room-satır döngüsü bittikten sonra, `Log::info`'dan önce:
```php
if (! empty($mr->room_code) && config('gnubg.motor_rating')) {
    \App\Support\PrRatingBonus::apply((string) $mr->room_code);
}
```
- Döngü SONRASI çağrı: tüm satırların `motor_pr` değerleri DB'de committed.
- `AnalyzeMatchSnowieJob` da `apply()` çağırır; `pr_rating_bonus !== null` idempotency guard çift uygulamayı absorbe eder.

### 4. `backend/tests/Feature/MotorRatingBonusTest.php` (yeni)
4 test durumu:

| Test | Senaryo | Beklenen |
|------|---------|---------|
| `test_bonus_uses_motor_pr_when_flag_on` | flag on; winner gnubg=9>loser gnubg=1 (gnubg'ye göre eligible DEĞİL); winner motor=2<loser motor=5 (motor'a göre ELIGIBLE) | bonus=20, rating 1540 |
| `test_bonus_uses_gnubg_pr_when_flag_off` | flag off; aynı kurulum | bonus=0, rating 1520 (gnubg kriterleri tutmadı) |
| `test_no_bonus_when_motor_pr_null_under_flag` | flag on; winner motor_pr=null | pr_rating_bonus NULL (0 değil — "bekliyor") |
| `test_haslater_guard_under_flag` | flag on; motor eligible; winner'dan sonra rated maç var | rating dokunulmadı, pr_rating_bonus>0 (rozet işaretlendi) |

---

## Test sonuçları

```
Tests:    29 passed (67 assertions)
Duration: 10.20s
```

- `MotorRatingBonusTest`: 4/4 ✓
- `PrRatingBonusTest`: 5/5 ✓ (regresyon yok)
- `MotorShadowPrJobTest`: 7/7 ✓
- `MotorShadowDispatchTest`: 7/7 ✓
- `MotorShadowMigrationTest`: 2/2 ✓
- `MotorShadowReportTest`: 4/4 ✓

---

## Kritik doğrulamalar

**No-fake-0:** flag on + `motor_pr === null` → readiness check `return` → `pr_rating_bonus` NULL kalır. Test 3 bunu doğruladı.

**$hasLater guard korundu:** `motor_rating=true`'da da `$hasLater` aynı mantıkla çalışır. Test 4 live rating'e dokunulmadığını, rozet işaretlendiğini doğruladı.

**Flag off → byte-identical:** `$prCol = 'gnubg_pr'`, select listesi genişledi ama mevcut davranış aynı. PrRatingBonusTest'in 5 mevcut testi değişmeden geçti.

**Çift çağrı absorpsiyon:** MotorShadowPrJob `apply()` + AnalyzeMatchSnowieJob `apply()` → `pr_rating_bonus !== null` guard ikincisini bir kez daha idempotent reddeder.

---

## Endişeler / Dikkat noktaları

1. **Aktivasyon sırası önemli** (brief'te belirtildi): `motor_rating=true` açmadan önce `motor_shadow_admin_only=false` ve yeterli `motor_pr` birikimi şart. Yoksa sessizce NULL (güvenli ama bonus hiç gelmez).
2. **motor_pr kolonu select'e eklendi**: flag off'ta da `motor_pr` çekilir (ek veri, önemsiz). `motor_pr` kolonu olmayan eski migration'larda `Schema::hasColumn` guard yok — ama bu kolonu Task 1 migration'ı zaten ekledi (Faz-5a önkoşulu).
3. **Faz-5b kapsam dışı**: career PR / rank_key / rating zinciri backfill bu task'a dokunmadı.

---

## Critical Bug Fix — Atomik Claim (çifte-bonus yarışı)

**Ek commit:** bkz. `fix(motor-faz5a): PrRatingBonus atomik claim (cifte-bonus yarisi)`

### Sorun
`apply($roomCode)` artık iki job'dan çağrılıyor: `AnalyzeMatchSnowieJob` (`match-snowie-room:<room>`) ve `MotorShadowPrJob` (`motor-shadow-room:<room>`). Her ikisinin `WithoutOverlapping` kilitleri birbirini bloklamıyor. Non-atomic check-then-write:
- L34 SELECT `pr_rating_bonus` → L43 `if ($winner->pr_rating_bonus !== null) return;` → ardından L73 `$u->rating += $bonus; $u->save()` + UPDATE `pr_rating_bonus`

Eş zamanlı interleave: her iki job da `pr_rating_bonus=null` okur → her ikisi de guard'ı geçer → her ikisi de `users.rating += $bonus` yazar → rating 2×delta şişer. Faz-5a'da MotorShadowPrJob eklenmeden önce tek bir çağırıcı vardı; yarış yeni.

### Düzeltme — tek satır DB serializer

`$eligible` ve `$bonus` hesaplandıktan hemen sonra:

```php
$claimed = MatchResult::where('id', $winner->id)
    ->whereNull('pr_rating_bonus')
    ->update(['pr_rating_bonus' => $bonus]);

if ($claimed === 0) {
    return; // başka job zaten claim etti
}
```

`whereNull(pr_rating_bonus)->update()` DB seviyesinde compare-and-swap: yalnız null→değer geçişini yapan job devam eder. Diğeri 0 döner ve çıkar. `$hasLater` / `$eligible` hesaplama sırası değişmedi; eski `MatchResult::update(['pr_rating_bonus' => ...])` çağrıları kaldırıldı (claim zaten yazmış). `$hasLater=false` dalında rating_after/delta güncelleme korundu.

### Test
`MotorRatingBonusTest::test_second_apply_after_claim_does_not_double_apply` eklendi:
- Concurrent job'ı simüle: `pr_rating_bonus=20` ve `rating=1540` önceden set.
- `apply()` tekrar çağrılır → `whereNull` 0 döner → rating 1540'ta kalır (1560 değil).

### Test sonuçları
```
Tests: 30 passed (69 assertions)  — MotorRatingBonus(5) + PrRatingBonus(5) + MotorShadow*(20)
```

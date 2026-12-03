# TavlaTVMotor Faz-5a — rating-ileri (×2 bonus motor + decisions plumbing) — Tasarım

**Tarih:** 2026-12-03
**Durum:** Taslak — onay bekliyor
**İlgili:** [[tavlatv-motor-gnubg-degistirme-projesi]] · Faz-4b (gösterim 'all', main) · Faz-5b (career/rank + backfill, SONRA) · [[gec-pr-bonusu-canli-rating-sisme-2026-11-30]] (×2 drift scar)

## Niyet ve neden

Faz-5 = PR-türevli rating parçalarını gnubg→motor. Recon: temel Elo **galibiyet/mağlubiyet**ten
(`reportRating`), PR'dan DEĞİL. PR yalnız şunları besler: **×2 PR-bonusu** (`PrRatingBonus`) +
**career PR + rank_key** (`CareerPrService`/`RankService`). career/rank **tarihsel agrega** →
"ileri-only" temiz yapılamaz (eski maçlarda motor_pr yok) → **Faz-5b**'ye (backfill ile atomik).

**Faz-5a (bu plan) = yalnız ileri-uygulanabilir parça:**
1. **×2 bonus** yeni maçlarda `motor_pr`'dan (bayrakla, geri-alınabilir, no-fake-0).
2. **motor_pr_decisions** kolonu (motor shadow yazsın) — Faz-5b career backfill'inin kullanacağı veri.

career PR + rank_key bu planda **gnubg KALIR** (5b'de motora + backfill).

## Hedefler

- Yeni (online, puanlı, iki-hesaplı) maçlarda ×2 PR-bonusu kararı `motor_pr`'dan (bayrak açıkken).
- Bayrak: `gnubg.motor_rating` (bool, default false) — Faz-4b `motor_authoritative` (gösterim)'den
  BAĞIMSIZ (rating cutover ayrı/granüler; ikisi farklı anlarda açılabilir).
- `motor_pr_decisions` kolonu + MotorShadowPrJob `prFromReviewLog`'un `decisions`'ını yazsın.
- **No-fake-0:** motor_pr NULL ise bonus YAZILMAZ (bir sonraki motor denemesini bekler — gnubg'nin
  `gnubg_pr===null → return` deseni birebir).
- **$hasLater drift-guard KORUNUR** (geç bonus canlı rating zincirini şişirmesin — 2026-11-30 scar).
- Geri-alınabilir: bayrak off → ×2 bonusu gnubg_pr'dan (mevcut davranış bit-bit).

## Hedef-olmayanlar / Anti-hedefler

- **career PR / rank_key / RankService — DOKUNULMAZ** (Faz-5b). Bu planda gnubg_pr'dan hesaplanmaya devam.
- **Temel Elo (win/loss reportRating) — DOKUNULMAZ.**
- Geçmiş ×2 bonuslarını yeniden-hesaplama / backfill YOK (Faz-5b).
- `$hasLater` guard'ını, `rated`/`delta>0` eligibility mantığını DEĞİŞTİRMEK — yalnız PR KAYNAĞI
  (gnubg_pr→motor_pr) değişir, mantık aynı.
- Bayrak açıkken motor_pr null olan maça sahte 0/bonus yazmak.

## Mevcut durum (buldum)

- `PrRatingBonus::apply($roomCode)` — iki-satır online maç; `gnubg_pr`'ı 3 yerde okur:
  (1) hazırlık `if winner/loser gnubg_pr===null return`; (2) eligibility `winner_gnubg_pr < loser_gnubg_pr`;
  (3) log. `$hasLater` guard + idempotency (`pr_rating_bonus!==null return`). AnalyzeMatchSnowieJob
  gnubg_pr yazdıktan SONRA çağırır.
- `prFromReviewLog` döndürür: `pr`, `checker_pr`, `cube_pr`, `equity_lost`, **`decisions`** (havuzlanmış),
  checker/cube_decisions. MotorShadowPrJob bunu motor_review log'una uygular → motor_pr yazar (Faz-3)
  ama **decisions'ı yazmıyor**.
- MotorShadowPrJob motor_pr/checker/cube/motor_review yazar; PrRatingBonus'u ÇAĞIRMAZ.

## Yaklaşımlar (seçildi: A — resolver-tabanlı)

- **(A) SEÇİLDİ:** motor shadow decisions'ı da yazar; PrRatingBonus bayrak açıkken motor_pr okur
  (resolver deseni); gnubg_pr DB'de gnubg kalır (4a/4b invariantı + motor/gnubg kıyası korunur).
- (B) otoriter-kolon flip (gnubg_pr'a motor yaz) — elendi (4a/4b invariantını bozar, kıyas kaybı).

## Tasarım (nasıl — kararlar)

### 1) Şema
- Migration: `motor_pr_decisions` (unsignedInteger nullable). (Career ham girdisi; 5b kullanır.)

### 2) MotorShadowPrJob
- motor_pr/checker/cube yazımının yanına `motor_pr_decisions = $self['decisions']` ekle
  (prFromReviewLog dönüşü; `$self`/`$opp` zaten hesaplanıyor). Oda satır döngüsünde (motor_pr deseni).
  Schema::hasColumn guard.
- **Bayrak açıkken** (`config('gnubg.motor_rating')`): motor_pr yazıldıktan SONRA `PrRatingBonus::apply($room)`
  çağır (bonus motor_pr hazırken değerlendirilsin — AnalyzeMatchSnowieJob'ın çağrısı motor_pr yoksa
  erken döner; idempotency çift-çağrıyı emer).

### 3) Bayrak
- `config('gnubg.motor_rating')` = `env('GNUBG_MOTOR_RATING', false)` (bool). Default false → mevcut.

### 4) PrRatingBonus::apply (PR kaynağı resolver)
- Satır seçimine `motor_pr` ekle. Yerel `$prCol = config('gnubg.motor_rating') ? 'motor_pr' : 'gnubg_pr'`.
  3 okuma noktası `$winner->{$prCol}` / `$loser->{$prCol}` kullanır (hazırlık null-check, eligibility
  karşılaştırma, log). `$hasLater`/`rated`/`delta>0`/idempotency/bonus matematiği AYNI.
- Bayrak açık + motor_pr null → hazırlık null-check `return` (bekle; no-fake-0). gnubg_pr null olsa da
  motor modda önemsiz (motor_pr'a bakar).

## Test stratejisi
- PrRatingBonus: bayrak off → gnubg_pr sürer (regresyon — mevcut testler yeşil). Bayrak on →
  eligibility motor_pr'dan (winner motor_pr < loser motor_pr → bonus); motor_pr null → bonus yok (bekle,
  idempotent değil — pr_rating_bonus null kalır); $hasLater → canlı rating'e dokunmaz yalnız işaretler.
- MotorShadowPrJob: motor_pr_decisions yazılır (prFromReviewLog decisions); bayrak on → PrRatingBonus
  çağrılır (motor_pr hazırken bonus düşer); bayrak off → çağrılmaz (AnalyzeMatchSnowieJob yolu).
- Migration: kolon var, nullable.

## Review Focus
- Bayrak on, motor_pr null (motor analizi gelmemiş) → ×2 bonus YAZILMAZ (sahte 0 değil), motor gelince
  tekrar değerlendirilir. → PrRatingBonus + MotorShadowPrJob testi.
- $hasLater guard bayrak on'da da korunur (geç motor bonusu canlı rating zincirini şişirmesin). → test.
- Bayrak off → ×2 bonusu gnubg_pr'dan, mevcut PrRatingBonus testleri bit-bit yeşil. → regresyon.
- career PR / rank_key bu planda gnubg'den (motor_pr_decisions YAZILSA DA career onu kullanmaz 5a'da). → career testi değişmez.
- İki jobun PrRatingBonus'u (Snowie + motor) çift-çağırması → idempotency (pr_rating_bonus!==null) tek ödül. → test.

## Builder-check çözümleri (benim kararlarım — fresh-builder gözden geçirdi)

**Ç1 — PrRatingBonus çağrı konumu (MotorShadowPrJob).** **Karar:** room-satır `foreach` döngüsü
BİTTİKTEN SONRA (tüm satırların motor_pr/decisions UPDATE'i commit olunca), oda başına **BİR KEZ**
çağır. Döngü-içi çağrı = henüz yazılmamış motor_pr'ı null okuyabilir veya çift-try. İdempotency
(`pr_rating_bonus!==null`) zaten kalkan ama doğru konum = döngü-sonrası tek çağrı.

**Ç2 — motor_rating ↔ motor_shadow ilişkisi.** **Karar:** bayraklar BAĞIMSIZ (kod bağımlılığı yok).
AMA `motor_rating=true` + `motor_shadow=false` → MotorShadowPrJob hiç koşmaz → motor_pr daima null →
no-fake-0 gereği ×2 bonus HİÇ yazılmaz (`pr_rating_bonus` null kalır = "değerlendirilmedi", sahte 0
değil). **Güvenli ama operatör tuzağı** → AKTİVASYON ÖN-KOŞULU (doc'ta): `motor_rating`'i açmadan
ÖNCE `motor_shadow=true` (ve ideali Faz-4b `motor_authoritative=all` — yoksa kullanıcı gnubg PR görür
ama bonus motordan = tutarsız). Bayrak off'a alınca sonraki değerlendirme gnubg_pr'a döner (geri-alınır).

**Ç3 — motor_pr_decisions tekil mi (havuz) yoksa checker/cube ayrı mı.** **Karar:** YALNIZ tekil
`motor_pr_decisions` (havuzlanmış `decisions`). Mevcut career PR havuzlanmış `pr_decisions` kullanır
(`Σ gnubg_pr×pr_decisions`); 5b motor career'ının ana girdisi de havuz. checker/cube ayrı decisions
5b'de cube-career gerekirse eklenir (ucuz additive migration) — şimdi spekülatif kolon = YAGNI.

## Builder'a bırakılan
- `$self['decisions']` anahtarının MotorShadowPrJob'daki tam değişken adı (self/opp prFromReviewLog dönüşü).
- PrRatingBonus satır-select'ine motor_pr eklerken `$prCol` dinamik kolon erişiminin tam yeri.
- MotorShadowPrJob'ın PrRatingBonus çağrısının motor_pr write'ından sonra, room-loop dışında (oda başına bir kez) konumu.

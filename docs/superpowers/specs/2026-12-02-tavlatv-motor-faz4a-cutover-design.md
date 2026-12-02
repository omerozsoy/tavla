# TavlaTVMotor Faz-4a — admin maçlarında otoriter (cutover) — Tasarım

**Tarih:** 2026-12-02
**Durum:** Taslak — onay bekliyor
**İlgili:** [[tavlatv-motor-gnubg-degistirme-projesi]] · Faz-3 (admin shadow, motor_* kolonlar canlı) · A2 (instance havuzu, main) · Faz-5 (tüm-sistem + rating, sonraki)

## Niyet ve neden

Faz-3 admin maçlarına motor'un PR'ını (motor_* kolonlar) gnubg'nin YANINA (shadow) yazıyor ama
kullanıcı hiçbir yerde göremiyor — motor_pr yalnız admin CLI raporunda (`MotorShadowReport` Δ) +
Filament panelinde. Motor'un kalitesini **gerçek UI'da** (gnubg'yi tamamen söküp herkese açmadan
ÖNCE) görmek/kıyaslamak için bir köprü gerek.

**Faz-4a = admin maçlarında motor'u GÖSTERİMDE otoriter yap:** o maçlarda hem PR sayısı hem
hamle-hamle inceleme (blunder listesi) motor'dan servis edilsin. Bir bayrağın arkasında; bayrak
kapalıyken sistem Faz-3 öncesiyle bit-bit aynı davranır. **Rating/career/rütbeye DOKUNULMAZ** (o
Faz-5) — bu yalnız gösterim.

**⚠ TEST FAZI DURUŞU (kullanıcı direktifi 2026-12-02): MOTOR-ONLY, gnubg FALLBACK YOK.** 2 admin
bunu motoru STRES-test etmek için kullanacak; motor bozuksa/eksikse GÖRÜNSÜN (gnubg arkadan
desteklemesin, hata maskelenmesin). Admin maçı + bayrak açıkken gösterilen analiz motor NE VERİRSE
o: motor_review yok/bozuk → görünür hata/boş (ör. `{ok:false, error:'motor-review-missing',
engine:'motor'}`), gnubg'ye SESSİZCE düşmek YOK. "gnubg yok gibi davran." (Rating hâlâ gnubg'den —
o ayrı, Faz-5; burada söz konusu olan GÖSTERİM.)

Mümkün kılan gözlem: motor adaptörü gnubg sözleşmesini konuşur → `reviewMatch` **gnubg-şekilli**
`{ok, log, decisions, matchLength, names}` döndürür → saklanan motor review'i `gnubg_review`'in
**drop-in ikizi**dir, frontend MatchReport/MatchSummary DEĞİŞMEDEN tüketir.

## Hedefler

- **Tam motor analizi** admin maçlarında otoriter: PR sayısı (motor_pr/checker/cube + rakip) VE
  hamle-hamle inceleme (motor_review log) motor'dan.
- **Per-match** (kullanıcı kararı): `involvesAdmin()` olan maçlarda gösterilen analiz HERKESE
  (admin olmayan rakip/izleyici dahil) motor'dan — maçın kendisi kaynağı belirler, izleyici değil.
- **PR ve review AYNI kaynaktan** → tutarlı (motor PR 2.0 gösterirken blunder listesi de motor'un).
- **Bayrak** `motor_authoritative` (off | admin): off = Faz-3 (gösterim değişmez), admin = admin
  maçları motordan. Tek env, deploy'suz geri-alma.
- **Backfill**: mevcut admin maçlarının motor_review'i yok (shadow job log'u atıyordu) → resumable
  komutla doldur.
- **"Motor" rozeti**: yanıtta `engine: 'motor'|'gnubg'` alanı → frontend küçük "TavlaTVMotor" etiketi
  gösterir (admin/kullanıcı hangi motoru gördüğünü bilsin).

## Hedef-olmayanlar (non-goals)

- Rating / career PR / rütbe / ×2 ödülü — gnubg-türevli KALIR (Faz-5). Faz-4a saf gösterim.
- Non-admin maçlar — hiç etkilenmez (motor_review yok + gate involvesAdmin).
- Motor'u canlı bota almak (Faz-6), gnubg söküm (Faz-7).
- Her görüntülemede yeniden hesap — motor_review CACHE'lenir (gnubg_review deseni).
- match_results.pr/gnubg_pr kolonlarının DEĞERİNİ değiştirmek — onlar finalize'da yazılan
  rating-otoriter değerler; Faz-4a yalnız GÖSTERİMDE motor_*'ı tercih eder, DB değerini ezmez.

## Anti-hedefler (başarısızlık sayılır)

- Bayrak KAPALIyken herhangi bir gösterim değişirse (Faz-3 bit-bit korunmalı).
- Non-admin bir maçın gösterimi değişirse.
- Rating bir maçta motor_pr'a göre yeniden hesaplanırsa (saf gösterim olmalı).
- PR motor, blunder listesi gnubg (veya tersi) → tutarsızlık.
- motor_review yokken admin maçı SESSİZCE gnubg gösterirse — artık İSTENMİYOR: motor eksiği GÖRÜNMELİ
  (engine:'motor' + ok:false/boş). Maskeleme = başarısızlık (testçi motoru göremez).
- Bayrak KAPALI / non-admin maçta motor sızarsa (o yollar KESİNLİKLE gnubg).

## Kısıtlar

- **ADD-ONLY / geriye dönük:** yeni kolonlar nullable, yeni bayrak default `off`. Bayrak off →
  mevcut davranış.
- **Faz-3 korunur:** MotorShadowPrJob'ın mevcut motor_* PR yazımı değişmez; motor_review saklama EKLENİR.
- **MOTOR-ONLY, fallback YOK (test duruşu):** admin maçı + bayrak açıkken motor_review/motor_pr
  NULL/bozuk olsa bile gnubg'ye DÜŞÜLMEZ — görünür hata/boş döner (engine:'motor', ok:false).
  Sayfa "kırılabilir" (boş/hata gösterir) ki testçi motor eksiğini görsün. (gnubg yalnız bayrak
  KAPALI / non-admin maç / motorAuthoritative=false yollarında.)
- **Tek resolver noktası:** "admin maçı + bayrak + motor var mı" tek yerde (`motorAuthoritative()`),
  hem review hem PR yolu onu çağırır (symptom değil paylaşılan nokta).
- **Motor havuzu (A2):** backfill + shadow motor reviewMatch'i A2 havuzundan geçer (zaten `motorHeavyBases()`).

## Mevcut durum (buldum)

- Review: `MatchResult::gnubgReview($plies)` → .mat → `reviewMatch` → `gnubg_review` JSON kolonu +
  `gnubg_review_at` cache. Tüketiciler: **AuthController:2206 `matchGnubgReview`** (sahip) +
  **RoomController:1416 `roomSummary`** (izleyici). Frontend MatchReport LogEntry[] yer.
- PR sayıları: finalize'da `match_results.pr`/`gnubg_pr` (+checker/cube/opponent) yazılır;
  `myMatches` (AuthController:1883) + sonuç ekranı okur.
- motor_* kolonlar (Faz-3): motor_pr/motor_checker_pr/motor_cube_pr/motor_opponent_* /motor_pr_at.
  motor_review kolonu YOK.
- `MatchResult::involvesAdmin()` hazır. Shadow gate A2 sonrası `motorHeavyBases()` kullanır.

## Yaklaşımlar

- **(A) Tek kaynak resolver — SEÇİLDİ.** motor_review kolonu + job saklar; `authoritativeReview()`
  resolver (admin+bayrak+var → motor, yoksa gnubg); PR alanları aynı koşulda motor_*'a çözülür; 2
  review tüketicisi + PR montajı resolver'dan geçer; backfill. PR+review tek koşuldan → tutarlı.
- **(B) PR ve review ayrı flip** — tam-review seçimiyle tutarsız, iki kaynak riski. Elendi.
- **(C) Anında yeniden hesap (saklama yok)** — her bakışta motor reviewMatch ~saniyeler. Elendi
  (gnubg_review gibi cache şart).

## Tasarım (nasıl — kararlar)

### 1) Şema
- Migration: `motor_review` longText nullable (JSON, reviewMatch sonucu) + `motor_review_at`
  timestamp nullable. `gnubg_review` migration'ının birebir ikizi.

### 2) Motor review saklama (MotorShadowPrJob)
- Job zaten `$res = reviewMatch(...)` ile tam log'u alıyor + prFromReviewLog ile PR yazıyor. EKLE:
  `$res` başarılıysa room'un TÜM satırlarına `motor_review = json_encode($res)` + `motor_review_at = now()`
  yaz (mevcut motor_* PR yazımının yanına, aynı transaction/loop). Mevcut davranış korunur.

### 3) Bayrak
- `config('gnubg.motor_authoritative')` = `env('GNUBG_MOTOR_AUTHORITATIVE', 'off')`. Değer `off|admin`.
  `off` (default) → Faz-3. `admin` → admin maçları motordan.

### 4) Resolver (MatchResult)
- `motorAuthoritative(?array $adminIds = null): bool` = `config('gnubg.motor_authoritative')==='admin'`
  && (adminIds verildiyse in-memory üyelik, yoksa `involvesAdmin()`). **motor verisinin VARLIĞINA
  bakmaz** — "bu maç motordan servis edilmeli mi" kararı; veri yoksa motor-eksik GÖRÜNÜR (fallback yok).
- `authoritativeReview(int $plies = 2): array`:
  - `motorAuthoritative()` ise: motor_review geçerli JSON (ok=true) → onu döner + `engine:'motor'`;
    motor_review NULL/bozuk → `{ok:false, error:'motor-review-missing'|'motor-review-corrupt',
    engine:'motor'}` döner — **gnubg'ye DÜŞMEZ** (test duruşu: eksik görünsün).
  - değilse: `gnubgReview($plies)` + `engine:'gnubg'`.
- PR için yardımcı (myMatches/sonuç montajında): `motorAuthoritative()` ise gösterilen
  pr/checker/cube/opponent = motor_* değerleri (motor_pr NULL olsa bile motor_* döner, gnubg_pr DEĞİL)
  + `engine:'motor'`. Viewer self/opponent eşlemesi gnubg ile aynı.

### 5) Gösterim bağlama
- Review: AuthController:2206 + RoomController:1416 `gnubgReview()` → `authoritativeReview()`.
- PR sayıları: `myMatches` + sonuç-ekranı payload'ı motorAuthoritative maçlarda motor_*'ı sunar
  (+ `engine` alanı). match_results DB değeri EZİLMEZ — yalnız response'ta tercih.
- Frontend: yanıttaki `engine` alanıyla küçük "TavlaTVMotor" rozeti (MatchReport/MatchAnalytics/sonuç).

### 6) Backfill
- `tavla:motor-review-backfill` komutu: `involvesAdmin()` olan + `motor_review IS NULL` maçlar için
  `MotorShadowPrJob::dispatch` (job artık motor_review saklıyor). Resumable (chunk + `--limit`),
  best-effort (motor down → atla). Mevcut motor_pr'ı olanları da kapsar (log eksik).

## Test stratejisi
- Resolver birim: bayrak off → gnubg; bayrak admin + admin maç + motor_review var → motor + engine=motor;
  admin maç ama motor_review NULL → gnubg (graceful); non-admin maç + bayrak admin → gnubg.
- Job: başarılı reviewMatch → motor_review + motor_review_at yazılır (+ mevcut motor_pr korunur).
- Review endpoint (matchGnubgReview) + roomSummary: motorAuthoritative maçta motor_review log'u döner.
- PR montajı (myMatches): motorAuthoritative maçta pr=motor_pr, engine=motor; değilse eski.
- Bayrak off → tüm yollar Faz-3 ile AYNI (regresyon).
- Backfill: yalnız admin + motor_review-null maçlar için dispatch (chunk/limit).

## Review Focus (spec'in ima ettiği, test edilmezse ısıran girdiler)
- motor_review NULL admin maçı (backfill öncesi) + bayrak admin → `{ok:false, engine:'motor'}` döner
  (gnubg'ye DÜŞMEZ); frontend bunu "motor analizi yok" olarak gösterir, gnubg sonucu GÖSTERMEZ.
- Bozuk motor_review JSON → engine:'motor' + ok:false (motor-review-corrupt), gnubg DEĞİL.
- Non-admin maç, bayrak admin → KESİNLİKLE gnubg (gate false — bu yol fallback değil, hiç motor değil).
- PR motor ama rating gnubg'den → divergence KABUL (gösterim), ama rating YAZIMI tetiklenmemeli.
- Bayrak off → MotorShadowPrJob yine motor_review saklar (shadow birikir) ama GÖSTERİM gnubg.

## Builder-check çözümleri (benim kararlarım — fresh-builder gözden geçirdi)

**Ç1 — roomSummary N+1 (motorAuthoritative per-satır).** `involvesAdmin()` DB'ye vurur; roomSummary
2 satır işler. **Karar:** `motorAuthoritative()` ODA BAŞINA BİR KEZ hesaplanır (involvesAdmin maçın
özelliği, iki satır için aynı) → tek sonuç her iki satıra uygulanır. İzleyici isteği başına 1 sorgu
(kabul, mevcut roomSummary zaten maç satırlarını çekiyor).

**Ç2 — Backfill N+1.** **Karar:** backfill sorgusu admin user ID'lerini BİR KEZ çeker
(`User::where('is_admin',true)->pluck('id')`), sonra `MatchResult::whereNull('motor_review')
->where(fn($q)=>$q->whereIn('user_id',$ids)->orWhereIn('opponent_user_id',$ids))` ile filtreler —
satır başına 0 ek sorgu. `involvesAdmin()` per-row KULLANILMAZ.

**Ç3 — motor_review hangi satıra.** **Karar:** HER İKİ satıra yaz (mevcut motor_pr deseni birebir —
job zaten room satırları döngüsünde motor_pr yazıyor, motor_review aynı loop'a eklenir). Böylece
`authoritativeReview()` TEK satır üzerinde kendi `motor_review`'ini okur, imza basit kalır.

**Ç4 — myMatches (liste) N+1.** (Ç1'in liste karşılığı.) **Karar:** myMatches admin ID setini BİR KEZ
çeker (Ç2'deki gibi), `motorAuthoritative` liste içinde in-memory üyelik kontrolüyle çözülür (per-maç
DB sorgusu YOK). Tek-maç endpoint'leri (matchGnubgReview/roomSummary) `involvesAdmin()`'i doğrudan
çağırır (1 sorgu, kabul).

## Builder'a bırakılan
- `authoritativeReview`/`motorAuthoritative` tam imza + PR-yardımcısının myMatches/sonuç montajına
  tam enjeksiyon noktaları (mevcut gnubg_pr self/opponent eşlemesini izle).
- Frontend rozetin tam yerleşimi (MatchReport/MatchAnalytics/sonuç ekranı başlığı).
- Backfill komutunun chunk/limit biçimi (mevcut `*:backfill` komut desenini izle).
- `engine` alanının review + PR payload'larına tam adı/yeri.

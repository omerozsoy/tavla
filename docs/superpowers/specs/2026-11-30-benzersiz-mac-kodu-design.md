# Benzersiz Maç Kodu (sayısal) — Tasarım

Tarih: 2026-11-30 · Durum: onay bekliyor

## Amaç ve neden

Oda kodları (`rooms.code`, 5 harfli: `MCX6B`) **geri dönüştürülüyor**. `generateCode()`
(RoomController:102) yalnızca **o an var olan** odalara karşı benzersizlik kontrol eder
(`Room::where('code',$code)->exists()`). Eski odalar `matches:reap-stale` / cleanup ile
silinince kod serbest kalır ve yeni bir odaya yeniden atanır.

`match_results` ise kalıcıdır ve bir maçı **string koduyla** tanımlar. Kod yeniden
kullanılınca aynı kod birden fazla maça işaret eder:

- Üretimde `MCX6B`: hem 2026-11-12 (user 1559/1946) hem 2026-11-29 (ÖmerDOĞAN #9 /
  Zgrclskn91 #67) maçı aynı koda sahip (4 satır).
- Tüm kod tabanında maçın iki oyuncusunu ve analizini bağlamak için
  `MatchResult::where('room_code', $code)` kullanılıyor (AuthController:720, 753, 792,
  1217, 1285, 1633; RoomController, CheatScan, PrRatingBonus, ...). Yeniden kullanılan
  kodda bu sorgu **birden fazla maçın** satırlarını döndürüyor → admin paneli ve analiz
  "başka maç" gösteriyor; rakip satırı yanlış seçilebiliyor.

**Hedef:** her maç, canlı davet dahil her yerde kullanılan **benzersiz, asla yeniden
kullanılmayan sayısal** bir kodla tanımlanır.

## Hedefler / hedef-dışı

**Hedefler**
- Yeni odalar 6 haneli, rastgele, benzersiz (asla geri dönüştürülmeyen) sayısal kod alır.
- Kod hem **canlı davet/katılma** kodu hem **geçmiş/analiz/panel** kimliğidir (tek kimlik).
- Mevcut tüm maçlar benzersiz sayılara **geriye doldurulur**; çakışan kodlar (MCX6B gibi
  4 vaka) ayrı numaralara bölünür. Böylece `where('room_code', ...)` çağrı yerleri
  **mantık değişmeden** benzersiz kalır.

**Hedef-dışı (bu iş DEĞİL)**
- Bayat `gnubg_review` blob'u bug'ı (oyuncunun "böyle hamlem yok"u — ekran 18:20 blob'unu
  okurken skalerler 18:56 fix sonrası iyileşmiş; iki hayali "Katladın −3.000"). **Ayrı
  takip işi** — bu tasarıma dahil değil.
- Arkadaş **davet (referral) kodu** (`?ref=`, 4-12 alfanumerik, api.ts:30), e-posta/telefon
  OTP kodları — bunlar ayrı, dokunulmaz.

**Anti-hedef (teknik çalışsa bile başarısızlık)**
- Tahmin edilebilir (ardışık) kod → yabancı sıradaki numarayı deneyip açık davet / bahisli
  özel maça sızabilir. Bu yüzden **ardışık DEĞİL, rastgele**.
- Backfill'in iki oyuncu satırını farklı numaralara ayırması (maçı bölmesi) → asla.

## Kısıtlar

- Kod birden çok tabloda tekrar eder; backfill maç başına **atomik (tek transaction)** ve
  **kilit adımda** güncellemeli (builder-check bulgusu). Dokunulacak tablolar:
  - `rooms.code` — oda satırı (hâlâ var olan finished odalar).
  - `match_results.room_code` — iki oyuncu satırı.
  - **`match_moves.room_code`** — `.mat export`'un GERÇEK kaynağı (`MatchMove::orderedForRoom`
    yalnız buradan okur, rooms'tan OKUMAZ; AnalyzeMatchLuckJob da buna bağlı). **Eklenmezse
    export/luck boş/yanlış döner.**
  - `commissions.room_code` — bahisli maç komisyon/denetim linki (para bütünlüğü).
- **Aktif odalar (playing/waiting) yeniden yazılmaz** — istemci kodu elinde tutar. Backfill
  yalnız `finished`/eski odalara dokunur; yeni aktif odalar zaten sayısal doğar. Ephemeral
  `room_viewers` ve tüketilmiş `game_invites` (finished) **atlanır** (ölü referans).
- Hacim: ~33.350 maç / 900K alan = %3.7 → fizibıl. Yeni kod üretiminde benzersizlik **hem
  `rooms` hem `match_results`'a** karşı kontrol edilir (asla geri dönüştürme).
- **Yarı-dönüşmüş durum riski:** backfill resumable; maç başına atomik olmazsa
  `where('room_code', $numeric)` eski alfabetik satırı bulamaz → her maçın tüm tabloları TEK
  transaction'da döner.

## Yaklaşımlar

Kullanıcı kararı (brainstorm): **kodu tamamen sayıya çevir, davet dahil** + **6 haneli
rastgele** (ardışık değil — güvenlik).

- **Seçilen — 6 haneli rastgele, her yerde sayısal, geçmiş backfill'li.** `where('room_code')`
  linklemesi değişmez (kod artık global benzersiz). Canlı davet kısa kalır, güvenli.
- *Elenen — ardışık sayı (room.id):* en kısa ama tahmin edilebilir → davet hijack; ek guard
  gerektirir. Anti-hedefe aykırı.
- *Elenen — canlı harf kodu koru + ayrı sayısal match_no kolonu:* "her yerde sayı" isteğini
  karşılamaz; onlarca linkleme çağrı yerini match_no'ya taşımak gerekir (daha büyük diff).
- *Elenen — harf kodu koru, sadece asla-geri-dönüştürme:* mevcut 4 çakışma düzelmez, "sayı"
  değil.

## Nasıl (kararlaştırılan parçalar)

### 1. Kod üretimi — ortak helper (`Room::newCode()`)
6 haneli rastgele (`100000`–`999999`), benzersizlik **hem** `rooms.code` **hem**
`match_results.room_code`'a karşı (asla geri dönüştürme):

```php
do {
    $code = (string) random_int(100000, 999999);
} while (Room::where('code', $code)->exists()
    || MatchResult::where('room_code', $code)->exists());
```
- **İKİ üreteç var (builder-check):** `RoomController::generateCode()` (private, satır 102)
  **ve** `PresenceController` davet akışı (satır ~436) aynı 5-harfli döngüyü **kopyalamış**.
  Yalnız generateCode'u değiştirmek davet maçlarını harfli bırakır. → mantığı `Room::newCode()`
  **statik helper**'a çek, her iki yer de onu çağırsın.
- generateCode() gerçek çağıranları (hepsi newCode'a yönlendirilecek): RoomController
  :343 (davet-kod/create), :762 (matchmaking), :2489 (rematch), :5153 (bot). `enter()`→
  `firstOrCreate(:2006)` kodu route param'ından alır (istemci davet koduyla gelir) — davet
  kodu artık Presence'ta newCode ile üretildiği için sayısal gelir.

### 2. Geriye doldurma — `tavla:matchcode-backfill` (artisan, resumable/idempotent)
- **Filtre (atla):** `room_code` null/`''`; zaten `/^\d{6}$/` sayısal; turnuva komisyonu
  sentetik kodları `'T'+id` (`TournamentPool`, gerçek oda DEĞİL — çevrilirse komisyon kaydı
  kopar); aktif (`playing`/`waiting`) odalar.
- Her distinct `room_code` için maç grup(lar)ını çıkar: satırları **(room_code, created_at
  yakınlığı — pencere ≤120sn)** ile eşle. 33.330 kod tek maça (≤2 satır) → 1:1; **4 çok-maçlı
  kod** (MCX6B dahil) created_at ile ayrı maçlara bölünür + **el ile doğrulanır**. Bot maçları
  tek satır → 1:1 grup (sorun değil, test edilir).
- Her maç grubu için `Room::newCode()` ile yeni benzersiz sayı ata; **maç başına TEK
  transaction**'da şu satırların `room_code`/`code`'unu birlikte yaz: `match_results` (grubun
  tüm satırları) + hâlâ var olan `finished` `rooms.code` + `match_moves.room_code` +
  `commissions.room_code`.
- Atomiklik şart (yarı-dönüşüm `where('room_code')`'u bozar); idempotent filtre sayesinde
  yeniden çalıştırma kaldığı yerden devam eder.

### 3. Doğrulama / giriş
- `enter()` (RoomController:1926) `strtoupper($code)` — sayıda zararsız, kalabilir (ama
  gereksiz; temizlenebilir).
- Katılma/davet giriş doğrulama kuralları harf varsayıyorsa **sayısal**a güncellenir
  (backend route validation + frontend input).

### 4. Frontend (`src/`)
- **Gösterim:** kod zaten string olarak gösteriliyor → `#487205` otomatik. Analiz başlığı,
  panel, sonuç kartı, maç geçmişi değişmeden sayıyı gösterir.
- **Davet/katılma girişi — kesin yer `src/ui/FriendGameSetup.tsx:240`:** şu an
  `value.toUpperCase().replace(/\s/g,'')`, `maxLength={5}`, `autoCapitalize="characters"`.
  → `inputMode="numeric"`, `maxLength={6}`, `replace(/[^0-9]/g,'')`, toUpperCase &
  autoCapitalize kaldır.
- `App.tsx:3543/3550` spectate `code.toUpperCase()` (izleme) — sayıda zararsız, gereksiz
  temizlenebilir. `?ref=` referral kodu (api.ts:30) AYRI — dokunulmaz.

### 5. Admin (Filament)
- match-results paneli kodu string olarak gösterir/arar → sayıyla çalışır. Backfill sonrası
  kod başına tek maç → "başka maç" biter.

## Builder'a bırakılan
- generateCode() çağıranlarının tam listesi + her oda-oluşturma yolunun kodu generateCode
  ile ürettiğinin teyidi.
- Backfill'de created_at eşleme penceresi (sn) ve 4 çok-maçlı kodun el ile doğrulanması.
- Frontend davet-giriş bileşen(ler)inin tam yeri ve sayısal input UX'i.
- Backend katılma doğrulama kurallarının güncel format regex'i.
- Her mantıklı mantık için en küçük runnable kontrol (generateCode benzersizlik testi;
  backfill grup-ayırma testi — MCX6B 2 maça bölünüyor mu).

## Riskler
- Eski harf-kod referansları (`MCX6B` yazılı destek/ekran görüntüsü) backfill sonrası
  **çözülmez** — kullanıcı "her yerde sayı" dediği için kabul.
- Çoklu-tablo desync (`rooms`/`match_results`/`match_moves`/`commissions`) → .mat/review/luck/
  komisyon bozulur: backfill maç başına atomik + kilit adımda; aktif odalar atlanır.
- `roomTargetKey` turnuva cache (TTL 2 gün) **koda bağlı**: finished turnuva odasının kodu
  değişince cache eski kodda kalır → kısa süre tutarsızlık (düşük risk, finished maç).
- `generateCode`'a `match_results` exists kontrolü eklenince her üretimde o tabloya sorgu →
  `match_results.room_code` indexli mi builder doğrular (değilse index ekle).
- Çakışmada HAM `where('room_code')` siteleri (AuthController:720/988, CheatScan:365,
  CifteGirisler:128, AyniTelefon:143) backfill sonrası tekilleşir — ek düzeltme gerekmez,
  ama backfill ÖNCESİ bu panellerde karışık maç görülebilir (bilinen, geçici).

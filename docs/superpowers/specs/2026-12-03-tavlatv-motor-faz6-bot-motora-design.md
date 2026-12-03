# TavlaTVMotor Faz-6 — canlı bot'u motora (gnubg-fallback YOK) — Tasarım

**Tarih:** 2026-12-03
**Durum:** Taslak — onay bekliyor
**İlgili:** [[tavlatv-motor-gnubg-degistirme-projesi]] · Faz-4a (gösterim motor-only no-fallback, main) · Faz-5a/5b (rating/career motor, main) · Faz-7 (gnubg söküm, SONRA)

## Niyet ve neden

Canlı bot rakibin hamle + küp kararları şu an gnubg'den (`BotMoveService` → `$this->gnubg->analyze()`,
3 çağrı). Faz-6 = **botu TavlaTVMotor'a** al. Latency spike (2026-12-03) GO verdi: motor warm 2-ply
p50 93ms / p95 98ms (gnubg 10ms'den ~9× yavaş ama mutlak sub-100ms, bot turu başına ~3 çağrı ≈ 280ms —
insan-algısı eşiğinin altında, botun yapay düşünme beklemesi zaten var).

**KULLANICI DİREKTİFİ: yeni sistemde gnubg HİÇBİR YERDE, HİÇBİR ŞEKİLDE kullanılmayacak.** → bayrak
AÇIKKEN bot **motor-only, gnubg fallback YOK** (Faz-4a `authoritativeReview` ikizi: kırılırsa görünür
olsun, sessiz gnubg'ye düşmesin). Bayrak transitional: sen `GNUBG_MOTOR_BOT=true` ile açıp bota karşı
oynayarak test edeceksin; varış noktası kalıcı açık, Faz-7 gnubg dalını tamamen siler.

## Hedefler

- `BotMoveService`'in 3 analyze çağrısı (hamle `~76`, küp `~162` + `~249`) bayrak açıkken **motor
  foreground havuzuna** (8200-8203) gider; gnubg'ye ASLA düşmez.
- Bayrak `gnubg.motor_bot` (bool, default false) — Faz-4a/4b/5a bayraklarından BAĞIMSIZ (bot cutover ayrı an).
- Bayrak KAPALI → mevcut davranış BİT-BİT gnubg (geri-alınabilir, regresyon yok).
- Motor havuzu tümü düşükse (bayrak açık) → `BotUnavailableException` (maç duraklar, mevcut "gnubg-unavailable"
  deseni) — ZAYIF fallback ya da gnubg'ye kaçış YOK.

## Hedef-olmayanlar / Anti-hedefler

- gnubg KODUNU silmek (Faz-7). Bu planda gnubg dalı flag-off yolu olarak KALIR (reversibility).
- PR/analiz/review yollarını (`analyzeBackground`, reviewMatch) motora taşımak — onlar 5a/5b'de ayrı; bu plan YALNIZ canlı bot.
- Motor havuzu 8201-8203 PROVİZYONU (kod değil, operasyonel — plana operasyon-adımı olarak girer, kodu değil).
- Bayrak açıkken gnubg'ye sessiz fallback (ANTI — direktif: gnubg hiçbir yerde).
- Bot kararında motor ↔ gnubg hibrit (ANTI — ya hep motor ya hep gnubg, bayrak belirler).

## Kısıtlar

- Motor adaptörü gnubg `/analyze` sözleşmesini BİREBİR konuşur (aynı payload, `x-gnubg-secret`, aynı
  `result.hint` / `evaluate` dönüşü) → BotMoveService'in parse/eşleştirme mantığı DEĞİŞMEZ.
- Motor foreground havuzu config'te HAZIR: `motor_url` (8200) + `motor_url_backup` (8201-8203),
  GnuBgClient `motorForegroundBases()` mevcut (A2'den). Bu plan onu bot yoluna BAĞLAR.
- Idempotent/yan-etkisiz: analyze salt-okunur değerlendirme; retry güvenli.
- Bayrak call-time okunur (config cache sonrası etkili) — mevcut gnubg config call-time deseni.

## Mevcut durum (buldum)

- `BotMoveService::chooseSteps` (hamle) satır 76 `$this->gnubg->analyze($this->positionFor(...))`;
  `bestLegalByGnubg` (eşleşmezse en-iyi-yasal) satır 162 `analyze($this->cubePositionFor(...))`;
  küp-kararı metodu satır 249 `analyze(...)`. ÜÇÜ DE `$this->gnubg->analyze()` → tek method, tek resolver yeter.
- `GnuBgClient::analyze()` → `foregroundBases()` (gnubg canlı havuzu) + `backgroundBases()` fallback,
  `tryAnalyze()` sıralı failover. `motorForegroundBases()` / `motorBackgroundBases()` / `motorHeavyBases()`
  A2'de eklendi (motor_url* / motor_analysis_urls / motor_heavy_urls parse eder) ama HENÜZ bot'a bağlı değil.
- `tryAnalyze(array $bases, array $position)` taban-listesini SIRAYLA dener, ilk 2xx'i döner, hepsi düşükse
  null — motor bazlarıyla da çalışır (aynı sözleşme).

## Yaklaşımlar

- **(A) SEÇİLDİ — GnuBgClient'a bot-havuz resolver + BotMoveService 3 çağrı → yeni method.**
  `analyzeBot(array $position): ?array` — bayrak açık: `tryAnalyze(motorForegroundBases() +
  motorBackgroundBases-farkı, $pos)` (motor-only, gnubg bazı YOK); bayrak kapalı: mevcut `analyze()`'e delege
  (gnubg). BotMoveService 3 `->analyze(` → `->analyzeBot(`. Dar, bot-scoped, PR/heal yoluna dokunmaz,
  flag-off bit-bit gnubg, flag-on gnubg-temas YOK.
- (B) `foregroundBases()`'i bayrakla motora çevir — ELENDİ: `analyzeBackground` fallback'i +
  `analyzeHealthy` + başka çağıranları da etkiler → PR/analiz yoluna sızar (bot-scope ihlali).
- (C) GnuBgClient'ı motor-client ile DI-swap — ELENDİ: aşırı; 131 çağrı yerini etkiler, bot-scope'u aşar.

## Tasarım (nasıl — kararlar)

### 1) Bayrak
- `config/gnubg.php`: `'motor_bot' => env('GNUBG_MOTOR_BOT', false)` (bool). Default false → gnubg (mevcut).

### 2) GnuBgClient::analyzeBot
- İmza: `public function analyzeBot(array $position): ?array`.
- `if (! config('gnubg.motor_bot')) return $this->analyze($position);` (gnubg yolu, bit-bit mevcut).
- Açıkken: **YALNIZ `motorForegroundBases()`** (8200-8203) ile `tryAnalyze($fg, $position)`. **gnubg bazı
  GİRMEZ; `motorBackgroundBases()` (PR/heal havuzu) de GİRMEZ** (bkz Builder-check Ç2 — canlı botun PR
  havuzuyla karışmaması). `shuffle(if count>1)`. Tümü düşükse `tryAnalyze` null → BotMoveService'in
  mevcut null-işleme yolu (maç duraklar / küp güvenli-varsayılan — bkz Ç1).
- Motor base derlemesi `analyze()`'in foreground kısmının ikizi (satır 237-240) ama `motorForegroundBases()`
  ile; background fallback YOK.

### 3) BotMoveService
- 3 çağrı `$this->gnubg->analyze(` → `$this->gnubg->analyzeBot(`. Parse/eşleştirme/fallback mantığı AYNEN
  kalır (motor sözleşmesi birebir). `BotUnavailableException` davranışı değişmez.

## Test stratejisi

- `GnuBgClient::analyzeBot`: bayrak off → `analyze()` ile aynı sonuç (gnubg bazları çağrılır — mevcut
  foreground mock). Bayrak on → YALNIZ motor bazları çağrılır (gnubg bazı HİÇ çağrılmaz — assert), motor
  2xx dönerse sonuç; motor tümü down → null (gnubg'ye düşmez — assert gnubg base çağrılmadı).
- `BotMoveService`: bayrak on + motor hint → bot motor sırasını kullanır (mevcut chooseSteps testi motor
  mock'la yeşil); bayrak on + motor null → `BotUnavailableException` (gnubg'ye kaçış yok); bayrak off →
  gnubg yolu (mevcut testler bit-bit yeşil, regresyon).
- Http::fake ile base-URL ayrımı (8200* motor vs 8092* gnubg) hangi havuzun vurulduğunu kanıtlar.

## Review Focus

- Bayrak on + motor havuzu TÜMÜ down → bot gnubg'ye SESSİZCE düşmemeli (direktif ihlali) →
  `BotUnavailableException`; test: motor fake hepsi 500 → gnubg base çağrılmadı + exception.
- Bayrak off → bot davranışı bit-bit gnubg (mevcut 131-çağrı invariant korunur) → regresyon testi.
- Küp kararları (162/249) da motora gitmeli (hamle motor, küp gnubg = hibrit ANTI) → her 3 çağrı analyzeBot.
- Motor sözleşme sapması (hint/evaluate anahtarı eksik/farklı) → bot parse null → BotUnavailable (sahte
  hamle değil); test: motor fake eksik-hint → exception, körlemesine legal[0] YOK.
- config cache: `GNUBG_MOTOR_BOT` değişince config:cache gerekir (opcache) — operasyon-notu (kod değil).

## Builder-check çözümleri (benim kararlarım — fresh-builder gözden geçirdi)

**Ç1 — küp null-işleme (satır 249 `chooseCube` try/catch exception'ı yutar → güvenli varsayılan take/
no-double).** **Karar:** Faz-6 YALNIZCA PR-kaynağını (gnubg havuzu → motor havuzu) değiştirir, çevredeki
null-işleme POLİTİKASINI DEĞİL. Hamle (76) null → `BotUnavailableException` (mevcut); küp (162/249) null →
mevcut güvenli-varsayılan (take/no-double). Bu BUGÜN gnubg ile de böyle (gnubg küp analizi başarısızsa
zaten güvenli-varsayılana düşer) → davranış bit-bit korunur. **Güvenli-varsayılan gnubg DEĞİL** (sabit
kod) → "gnubg hiçbir yerde" direktifini İHLAL ETMEZ. ⚠ Bu bir politika kararı — kullanıcı küpün de
duraklamasını isterse ayrıca söylemeli (varsayılan: mevcut davranışı koru).

**Ç2 — fallback havuzu.** **Karar:** bayrak-açık analyzeBot YALNIZ `motorForegroundBases()` kullanır;
`motorBackgroundBases()` (= motor PR/heal arka-plan havuzu) canlı bota KARIŞTIRILMAZ. gnubg `analyze()`'in
background-fallback'i canlı/arka-plan izolasyonu için vardı; bot-scope'ta foreground-only daha temiz +
PR havuzunu meşgul etmez.

**Ç3 — motor havuzu boş (motor_url='' + backup boş) + bayrak açık.** **Karar:** `motorForegroundBases()`
`[]` → `tryAnalyze([],...)` null → `BotUnavailableException` (bot oynamaz). Builder açık bir
`Log::warning('bot.motor-no-bases')` guard'ı ekler (operatör bayrağı açıp havuzu kurmayı unutursa görünür).
Sessiz gnubg'ye düşmek YASAK.

**Ç4 — `bestLegalByGnubg` (162) döngü-içi N analyze (nadir no-match recovery).** **Karar:** kabul
(nadir notasyon-parse edge yolu); motor'da N×~95ms ≈ aday-sayısı kadar gecikme. Faz-6 bunu değiştirmez;
`ponytail:` ceiling notu — sık görülürse motor-batch (A2 motorBackgroundBatch ikizi) ile hızlandırılır.

**Ç5 — test config.** **Karar:** test setUp HEM `gnubg.url` (8092 gnubg) HEM `gnubg.motor_url` (8200
motor) + `gnubg.motor_bot` bayrağını açıkça kurar; Http::fake base-URL pattern'iyle hangi havuzun
vurulduğunu kanıtlar. Motor config'i boş bırakılırsa test yanıltıcı "geçer" → setUp'ta ikisi de set.

## Builder'a bırakılan

- ⚠ **Worktree MAIN'den (319cb8a60) açılmalı.** Ana checkout şu an `motor-perf-movefilter` dalında
  (docs-only, 4a/4b/5a/5b İMPLEMENTASYONU + `motorForegroundBases`/`motor_url_backup` YOK — onlar main'de).
  main'den açılmayan worktree'de analyzeBot'un dayandığı metotlar bulunmaz.
- `motorForegroundBases()` / `motorBackgroundBases()`'in A2'deki tam imzaları + motor-fallback derleme
  (gnubg `analyze()` satır 237-243 deseninin motor ikizi).
- Http::fake base ayrımı için motor vs gnubg URL pattern'i (config değerlerinden).
- analyzeBot'un döngü-içi `shuffle`/failover detayının `analyze()` ile birebir paralelliği.

## EK (2026-12-03, kullanıcı): admin-scoping — bayrak `off|admin|all`

**Niyet:** Kullanıcı motor-botu ÖNCE kendi (admin) test etmek, SONRA onayıyla herkese açmak istiyor
([[yeni-motor-once-kullanici-test-sonra-yayin-2026-12-03]]). Faz-6'nın global bool bayrağı bunu sağlamaz
(açınca herkesin botu motora geçer). → Faz-4a `motor_authoritative` deseninin ikizi.

**Kararlar (Faz-4a aynası):**
- `config('gnubg.motor_bot')`: bool → **string `off|admin|all`** (`env('GNUBG_MOTOR_BOT','off')`). Default `off`.
- **Admin = `is_admin` DB kolonu** (`MatchResult::involvesAdmin` + `EnsureAdmin` ile birebir; `isConfigAdmin`
  zaten `is_admin && email∈ADMIN_EMAILS` alt-kümesi → `is_admin` yeterli + tutarlı).
- **Uygunluk (`useMotor`):** `off`→false (gnubg); `all`→true (motor); `admin`→ bot maçının insanı
  (`room.p1_user_id`; p2=sunucu botu) `is_admin` ise true, değilse false. İnsan yoksa (turnuva botu)
  `admin`→false, `all`→true.
- **`all`'a geçiş YALNIZ kullanıcı** ("herkes kullansın"). Claude `off`/`admin` kurar, `all`'a kendi GEÇMEZ.
- **Kod şekli:** `GnuBgClient::analyzeBot(array $position, bool $useMotor): ?array` SAF ROUTER
  (`!$useMotor`→`analyze()` gnubg; aksi→motor foreground-only + boş→null+warning). off/admin/all + admin
  mantığı `BotMoveService`'e taşınır: private `useMotor(?int $humanUserId): bool`. `chooseSteps`/`chooseCube`
  `?int $humanUserId = null` alır; 3 analyzeBot çağrısı hesaplanan `$useMotor`'u geçer. Çağıranlar:
  RoomController (5457 chooseSteps, 4867/5416 chooseCube) → `$room->p1_user_id`; TourneyBots (543) → `null`.

## Operasyonel (kod değil — plana operasyon-adımı)

- Test öncesi motor foreground havuzu 8201-8203 ayağa (şu an yalnız 8200). Provizyon script'i
  `deploy/provision-tavlatv-motor.sh` N-instance üretir → 4 foreground instance.
- Aktivasyon: `GNUBG_MOTOR_BOT=true` + `config:cache` + bot maçı aç → motora karşı oyna. Geri al: `=false` + config:cache.

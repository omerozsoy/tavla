# TavlaTVMotor Entegrasyonu — Tasarım Dokümanı

> Tarih: 2026-12-01 · Durum: KARARLAR ALINDI — nihai onay bekliyor · Yaklaşım: **A (adaptör + config ile kesintisiz geçiş)**

## 1. Amaç ve neden

Kullanıcı gnubg'nin **analiz/sonuç kalitesinden** memnun değil ve tavla motorunu, tersine
mühendislikle çıkarılmış **bit-exact TavlaTVMotor** (Desktop `yenimodel/`) ile **değiştirmek**
istiyor. Zorunlu kısıt: **geçiş sırasında site hiç kesilmemeli** — kademeli, geri-alınabilir,
"shadow → kısmi → tam" bir devir.

Mimari bu geçişe elverişli: gnubg sistemde zaten tek bir HTTP servisi (`gnubg_service.py`) arkasında
ve PHP tarafı **tek giriş noktası** `GnuBgClient` üzerinden konuşuyor; ayrıca hazır **shadow modu**
(`GNUBG_PR_MODE`), **havuz failover** ve **yedek-instance** mekanizmaları var. Bu sayede 131 çağrı
noktasına dokunmadan, yalnızca servis ucunu değiştirerek geçiş yapılabilir.

## 2. Hedefler / Hedef-dışı / Anti-hedef

**Hedefler**
- TavlaTVMotor'u, `GnuBgClient`'in beklediği gnubg-service **sözleşmesini birebir** konuşan bir HTTP
  adaptör servisi arkasında koşmak.
- Geçişi **env/config** ile yapmak: shadow (yan yana, görünmez) → iş-iş canlı (ipucu → bot → PR).
- Her aşamada **saniyede gnubg'ye geri dönüş** (env geri alma) mümkün olmak.
- `verify_engine.py` 39 PASS'i bozmadan (motor dosyalarına dokunmadan) sarmalamak.

**Hedef-dışı (şimdilik)**
- Rollout tabanlı yeni ürün özellikleri (TavlaTVMotor rollout'u var ama bu iş kapsamı değil).
- Frontend'deki tarayıcı-içi wildbg ipucu motoru (ayrı; dokunulmuyor).

> **NOT:** gnubg'yi tamamen SÖKMEK artık kapsam İÇİNDE (kullanıcı kararı §6.4). Shadow doğrulaması +
> tüm işlerin (bot/ipucu/analiz/**luck**) adaptöre geçişi doğrulanınca gnubg fiziksel olarak kaldırılır.

**Anti-hedef (başarısızlık sayılır)**
- Big-bang kesinti / geri dönüşü olmayan geçiş.
- İki motorun **aynı anda** PR hesabına karışıp **PR/rating tutarsızlığı** yaratması (bellekte onlarca
  PR-tutarlılık bug'ı var — bu tekrarlanmamalı).
- Motor çıktısının gnubg sözleşmesine **sessizce uyumsuz** olup (ör. `played.loss`, `steps`, cube
  `equities` eksik) botun/PR'ın bozulması.

## 3. Kısıtlar

- **Kesintisizlik** birincil kısıt (yukarıda).
- Üretim **Laravel Forge + supervisor** (systemd değil); Python `recognition` venv (3.12) zaten var.
  Yeni servis **Forge Daemon** olarak eklenecek (deploy'da otomatik restart beklenmez).
- Motor şu an **Windows Desktop'ta, repo dışında**. Bir yere (repo + provizyon) taşınmalı.
- Motor **tek-thread + numpy**; statik eval 1–5ms, 2-ply en iyi hamle 0.1–0.5s, rollout **async** olmak
  zorunda (bot/PR için rollout kullanılmayacak; mevcut gnubg de /analyze ile statik/ply çalışıyor).
- gnubg sözleşmesi **cubeful + match-aware + 5'li kümülatif olasılık** verir; adaptör bunu birebir
  üretmeli (cubeless/cubeful karıştırma yasak — README notu).
- **`QUEUE_CONNECTION` ve gnubg havuz izolasyonu** (canlı ↔ backfill ayrı port havuzu) korunmalı.

## 4. Yaklaşımlar (değerlendirilen) ve seçim

**A — Adaptör servisi + config ile geçiş. ✅ SEÇİLDİ.**
TavlaTVMotor'u saran, gnubg-service'in **aynı uçlarını/JSON şeklini** sunan küçük bir HTTP servis.
İçeride koordinat dönüşümü + notasyon→steps + cube/olasılık eşlemesi. Geçiş env ile; önce shadow.
- *Artı:* kesintisiz, geri-alınabilir, 131 çağrı noktasına dokunmaz, mevcut shadow/failover altyapısını
  aynen kullanır, iş-bazında kademeli.
- *Eksi:* adaptör sözleşmeyi sadık taklit etmeli; motorun olmayan parçaları (luck) için gnubg kalır.

**B — PHP'de yeni client + motor-yönlendirici (reddedildi).**
`TavlaTvMotorClient` + motor-seçim soyutlaması; koordinat dönüşümü PHP'de. Çok sayıda çağrı noktasına
dokunur, motor bilgisini PHP'ye sızdırır, shadow kurmak zor, daha riskli.

**C — Sert değiştirme (reddedildi).**
gnubg'yi söküp her şeyi motorun kendi API'sine bağlamak. Kesintisizlik kısıtını ihlal eder (big-bang,
shadow yok, geçişte failover kaybı).

## 5. Kararlaştırılan "nasıl" (A yolu)

### 5.1 Adaptör servisi
- Yeni dizin **`tavlatv-motor-service/`** (repo'da, `gnubg-service/` desenini aynen takip eder):
  - `adapter.py` — aiohttp/stdlib HTTP; gnubg sözleşmeli uçlar: `/health`, `/analyze`, `/analyzematch`,
    `/reviewmatch`, `/matchluck`(bkz. 6.3), `x-gnubg-secret` doğrulama, tek-thread kilit + threaded health.
  - Motor çekirdeği (`tavlatv_*.py` + `engine.py` + `met.py` + `rcp_avx.py`) ve veri dosyaları
    (`.bin`/`.json`) — büyük ağırlık blob'ları (`tavlatv_dat_decompressed.bin`, bearoff db'leri)
    **repoya değil**, `recognition`/video desenindeki gibi sunucuda **shared provizyon** ile gelir
    (provision script). Küçük dosyalar + adaptör + .service repoda. *(Kesin ayrım: §9 builder-check.)*
  - `tavlatv-motor.service` benzeri Forge Daemon tanımı + provizyon script (`provision-tavlatv-motor.sh`).
- Portlar: gnubg 8092–8095/8098+. Adaptör **ayrı port bloğu** (ör. **8110+**) alır; birden çok instance
  (canlı/heavy/background ayrımı gnubg'deki gibi) gerekirse çoğaltılır.

### 5.2 Sözleşme eşlemesi (adaptör içi)
- **Koordinat:** backend structured (24 işaretli int, beyaz+/siyah−, `bar`, `turn`, `dice`, `cube`,
  `score`, `matchLength`, `crawford`) ↔ TavlaTVMotor own-numbering (`X`/`O` = `{point:count}`,
  nokta1=sıradakinin evi, 25=bar). Sıradaki oyuncu (`turn`) = own `X`. Tersi `own_to_physical` DEĞİL,
  doğrudan structured→own yazılır.
- **`/analyze` (zarlı):** `analyze_moves` → `result.hint[]` = `{move, equity, eqdiff(=best−bu), steps,
  details.probs[5 kümülatif]}`. `steps` = notasyondan türetilir (BotMoveService sonuç-tahtası eşlemesi
  için `from/to` şart). `playedSteps` gönderildiyse `played = {move, loss}` (oynanan hamlenin best'e
  göre equity kaybı) hesaplanır — checkerPr bunu kullanır.
- **`/analyze` (zarsız):** `evaluate[5 kümülatif]` + `cube = {proper, equities:{noDouble,doubleTake,
  doublePass}}` — `cube_decision`/`prices_exact`/`x_mwc`'den türetilir. BotMoveService + cubePr bunu okur.
- **`gnubgid`:** backend birçok yerde opsiyonel okur (`?? null`); adaptör TVID türetir, mümkünse
  gnubg-uyumlu `posID:matchID` üretir, değilse `null` + kendi id'si (frontend yalnız gösterir).
- **`/analyzematch`:** motorun `analyze_match`/`load_match_file` çıktısından per-oyuncu hata totalleri
  hesaplanır; `GnubgSnowieService` **ham `statistics_match` metnini** (Error total EMG / Snowie error
  rate / Unforced moves / Total moves / Close or actual cube) regex'liyor → adaptör bu metni
  **gnubg biçiminde üretir** ki PHP tarafı DEĞİŞMEDEN çalışsın. *(Alternatif: GnubgSnowieService'e
  yapısal yol; §6.2 risk.)*
- **`/reviewmatch`:** motorun hamle-hamle analizinden `log[]` = backend LogEntry uyumlu
  (`player, cands[{move,equity}], loss, cube{chosen,equities}, fill, pos...`). `progressKey` verilirse
  ilerleme dosyası yazılır (frontend poll eder).

### 5.3 Kesintisiz geçiş mekaniği
1. **Shadow:** adaptör ayağa kalkar; `GNUBG_PR_MODE=shadow` benzeri bir kanalla her analiz **hem gnubg
   hem adaptör**den alınıp **karşılaştırma loglanır** (gösterim gnubg kalır). Fark raporu toplanır.
2. **İpucu (düşük risk):** `AnalysisController` yolu adaptöre (Pozisyon Analizi) — kullanıcı-görünür ama
   PR'a dokunmaz.
3. **Bot:** `GnuBgClient::foregroundBases()` (GNUBG_URL) adaptör portuna → bot artık TavlaTVMotor oynar.
4. **PR/analiz (en son, en hassas):** `analyzematch`/`reviewmatch`/background batch adaptöre; PR-geçmiş
   kararı (§6.1) uygulanır.
- Her adım **env değişikliği** (config:cache + fpm restart + queue:restart) — PHP kodu değişmez. Geri
  alma = env'i gnubg portuna döndür.

### 5.4 Doğrulama
- `verify_engine.py` 39 PASS (motor dosyaları salt-çağrılır, değiştirilmez).
- **Adaptör sözleşme testleri:** her uç için gnubg yanıt-şekliyle alan-alan uyum (örnek pozisyonlar:
  açılış win≈0.526; cube equities; played.loss; reviewmatch log şekli).
- **Shadow diff raporu:** N gerçek maçta gnubg vs adaptör PR/karar farkı — canlıya almadan önce incelenir.
- Mevcut PHP test paketi (`GnuBg*Test`, `AnalysisOrchestratorTest`, `GnubgSnowieTest`...) adaptör
  portuna karşı da yeşil kalmalı.

## 6. Kararlar (KULLANICI ONAYLADI 2026-12-01)

> **Özet:** PR geçmişi = **önce ileri, sonra kontrollü backfill**. Luck = **motorda var, kullanılır**
> (gnubg gerekmez). gnubg = **%100 motor, doğrulama sonrası tamamen sökülür**. PR kaynağı = **motor-EMG**.

### 6.1 PR geçmişi — **KARAR: önce ileri, sonra kontrollü backfill**
Yeni maçlar motor-EMG PR'ı alır; geçmiş maçlar bir süre gnubg değerinde kalır (geçici iki ölçek), sonra
AYRI bir fazda **resumable backfill** ile motorla yeniden-analiz edilir (rating/rütbe o fazda yeniden
türetilir). Backfill, mevcut `*:backfill`/`careerpr:rebuild` deseniyle yarıda-kesilebilir yapılır.
Motor equity ölçeğinin EMG formülüyle (Σloss/Σkarar×500) uyumu fixture + shadow diff ile doğrulanır.

### 6.2 PR kaynağı — **[güncellendi: motor incelemesi sonrası]**
**Bulgu (tavlatv_server.py):** motor gnubg'nin `statistics_match` metnindeki **"Snowie error rate" /
"Unforced moves" / "Close or actual cube decisions"** alanlarını ÜRETMİYOR; yalnız per-tur
`equity_loss`/`mwc_loss`/`rating` veriyor. Mevcut otoriter PR (`GnubgSnowieService` → `min(emgPr,
Snowie)`) "Snowie error rate"e bağlı — bu **gnubg'ye özgü** bir büyüklük. Dolayısıyla "statistics_match
metnini birebir emüle et" **mümkün değil** (metni uydurmak kalibrasyonu taklit etmek olur).

**Karar (önerim):** Motora geçince PR **motor-EMG tabanlı** olur: `/reviewmatch` ucu per-karar
`cands`+`loss`+`cube.equities` üretir → sistemin zaten var olan `AnalysisOrchestrator::prFromReviewLog`
yolu PR'ı **tamamen PHP'de** (EMG = Σloss/Σkarar×500, çöp kalkanları dahil) hesaplar; `statistics_match`
/ Snowie yolu BYPASS edilir. Bu, hibrit `min(emgPr,Snowie)` kalibrasyonundan **motor-EMG'ye** geçiş
demek → **PR tanımı değişir**. **KARAR: kabul** (PR kaynağı = motor-EMG; §6.1 geçmiş kararıyla birlikte).

### 6.3 Luck/şans — **KARAR: motorda VAR, kullanılır (gnubg gerekmez)**
**Güncel bulgu (tavlatv_server.py):** motora luck eklenmiş — `luck(X,O,dice,...)` (equity+MWC+rating),
`match_luck(plies,...)` (toplam + joker/lucky/unlucky sayıları), `classify_luck()`
(joker/lucky/neutral/unlucky/anti-joker). Dolayısıyla `/matchluck` adaptörde karşılanır; **gnubg luck
için tutulmaz** (§6.4 ile uyumlu).

**Adaptör eşleme notu:** mevcut sözleşme `luck = {p0:{mwc_total,emg_total,jokers}, p1:{...}}` (per-oyuncu,
p0=beyaz/p1=siyah) bekliyor; motorun `match_luck`'ı tek-akış toplar → adaptör per-tur `luck()`'ı
**gerçek oyuncuya göre gruplar** (on-roll ≠ sabit p0/p1). `probeHeavyEngine` self-test'i artık adaptörün
`/matchluck`'ına gerçek yanıt alır (501 sorunu yok).

### 6.4 gnubg'nin kaderi — **KARAR: %100 motor, doğrulama sonrası tamamen sökülür**
Motor TÜM işleri (bot/ipucu/analiz/luck) devralır; gnubg **kalıcı yedek olarak tutulmaz**. Önemli:
"hemen sök" = **shadow doğrulaması + tüm uçların adaptörde yeşil olması** şartıyla; kesintisizlik için
sıra yine **shadow → doğrula → kes → gnubg'yi kaldır**. gnubg yalnız shadow/doğrulama penceresinde
canlı kalır; cutover doğrulanınca Forge Daemon'ları + `/opt/gnubg-service` + config anahtarları temizlenir.
⚠ Bu agresif seçenek cutover **sonrası** failover ağı bırakmaz → shadow diff kapısı (§8) sıkı tutulmalı.

## 7. Kapsam / iş büyüklüğü
**Proje** boyutu. Ana parçalar: (1) adaptör servisi + sözleşme eşlemesi + testler, (2) provizyon/deploy
(Forge Daemon + shared blob'lar), (3) shadow karşılaştırma + diff raporu, (4) kademeli env geçişi,
(5) PR-geçmiş kararının uygulanması. Plan `writing-plans` ile fazlara bölünecek.

## 8. Builder'a bırakılanlar / çözülmüş teknik notlar
- **Notasyon→steps + played.loss (FİZİBİL):** `analyze_moves` notasyon verir; adaptör from/to'ya parse
  eder. `played.loss` motorun `analyze_match` mantığıyla hesaplanır AMA eşleme **sonuç-tahtasıyla**
  yapılmalı (motorun string-eşitliği kırılgan — birleşik tek-taş hamlesi; BotMoveService deseni).
- **Koordinat doğrulama (Q3):** gerçek `match_moves` korpusundan mevcut gnubg `/analyze` çıktıları
  yakalanıp **fixture suite** oluşturulur; adaptör alan-alan diff'lenir (açılış win≈0.526 + N pozisyon).
  Aynalı-tahta hatası sessizdir → shadow-öncesi deterministik kapı bu fixture'dır.
- **Süreç/bellek modeli (Q5):** adaptör ağırlıkları **süreç başına bir kez** yükler (numpy, ~yüzlerce
  MB); havuz = N süreç (her biri tam ağırlık seti → RAM provizyonu buna göre). GIL-serileşme nedeniyle
  `analyzeBackgroundBatch` penceresi (`instance×4`) adaptör için yeniden ölçülür/ayarlanır.
- **Shadow diff harness (Q4):** mevcut `pr_mode=shadow` tek-motorlu (gnubg PR'ı sütuna yazar), **iki-motor
  diff DEĞİL** → bu net-new. Harness: aynı maça hem gnubg hem adaptör çağırıp per-karar/PR delta kaydeder
  + rapor. Kabul eşiği (örn. PR |Δ|<0.5 ve hamle-uyumu >%99) her rollout adımının çıkış kriteri — varsayılan
  önerilir, kullanıcı ayarlayabilir.
- Adaptör instance topolojisi (kaç port: canlı/heavy/background) — gnubg desenini izle, shadow yükü ölç.
- Provizyon script ayrıntıları (venv reuse mı ayrı venv mı; blob yolları).

## 9. Builder-check & kullanıcı onayı
- **Builder-check (yapıldı):** alt-ajan 6 risk çıkardı; Q1 (Snowie istatistiği) + Q2 (notasyon/played)
  motoru okuyarak çözüldü (§6.2, §8), Q3/Q4/Q5/Q6 builder notları olarak §8'e işlendi.
- **Kullanıcı kararları (alındı 2026-12-01):** §6.1 önce-ileri-sonra-backfill · §6.2 motor-EMG kabul ·
  §6.3 luck motorda (gnubg gerekmez) · §6.4 %100 motor + doğrulama sonrası gnubg söküm.
- **Sıradaki adım:** kullanıcı bu dokümanı onaylayınca `superpowers:writing-plans` ile fazlı plan.

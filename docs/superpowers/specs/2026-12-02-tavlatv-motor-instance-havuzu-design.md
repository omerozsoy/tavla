# TavlaTVMotor instance havuzu (A2) — Tasarım

**Tarih:** 2026-12-02
**Durum:** Taslak — onay bekliyor
**İlgili:** [[tavlatv-motor-gnubg-degistirme-projesi]] · backlog A2 · Faz-3 (admin shadow, canlı) · Faz-4b/5 (herkese açma, bunun müşterisi)

## Niyet ve neden

Motor bugün **tek instance** (supervisor `tavlatv-motor:tavlatv-motor-8200`, 127.0.0.1:8200). Adaptör
tek-thread + motor global kilitli → **eşzamanlı analiz istekleri seri**leşir. Faz-3 shadow bugün tek
kullanıcı (admin maçları) olduğu için sorun değil; ama **Faz-4b/5 "herkese açma"** herkesin PR'ını
motora yönlendirince eşzamanlılık patlar ve tek instance darboğaz olur.

**A2 = motoru yatay ölçekle: gnubg'nin instance-havuzu desenini birebir motora taşı.** gnubg zaten
31 instance'lık (8092-8122) 3-yönlü havuz (canlı-bot / PR / ağır-review) + shuffle + failover ile
koşuyor; PHP `GnuBgClient` bu havuzları yönetiyor. Motor adaptörü **gnubg sözleşmesini** konuştuğu
için (Faz-1), aynı `GnuBgClient` motor URL'lerini "başka bir backend" gibi çağırabilir.

**Bu bir ALTYAPI işidir — canlıyı FLİP ETMEZ.** A2 bittiğinde motor bir havuz olarak *çağrılabilir*
hale gelir; herkesin PR'ını motora *yönlendirme kararı* Faz-4b/5'tir (ayrı). A2 yalnız "herkese açma"
fazının ön-koşulunu kurar.

## Hedefler

- Motor **N instance** (kullanıcı kararı: ~16-31; varsayılan **24**) supervisor ile koşsun.
- gnubg ile **3-yönlü bölme ikizi**: foreground (canlı bot, Faz-6-hazır) / background (PR/heal) /
  heavy (reviewmatch/analyzematch). Her havuz config'te virgüllü URL listesi.
- PHP tarafı motor havuzlarını **shuffle + failover** ile kullansın (gnubg `*Bases()` ikizleri),
  kod yolu paylaşımlı (DRY — tek HTTP/parse/failover mantığı).
- **Geriye dönük güvenli:** motor havuz config'leri BOŞSA tekil `motor_url`'e düşer (Faz-3 davranışı
  birebir korunur). Hiçbir mevcut PR/rating/gösterim değişmez.
- Instance sayısı **config-ölçeklenir** (port ekle → kod değişmez; provision script üretir).

## Hedef-olmayanlar (non-goals)

- Canlı PR'ı motora yönlendirmek (Faz-4b/5). A2 yalnız çağrılabilir havuz kurar.
- Canlı bot'u motora almak (Faz-6). foreground havuzu kurulur ama BOŞ/kullanılmaz kalır.
- gnubg'yi sökmek (Faz-7).
- Motor kalite/PR matematiğini değiştirmek. Havuz yalnız *eşzamanlılık*, sonuç aynı.
- Adaptör kodunu (adapter.py/contract.py) değiştirmek — zaten çok-thread + port-env'li; yalnız
  N kopya koşturulur.

## Anti-hedefler (başarısızlık sayılır)

- Motor havuzuna geçince Faz-3 shadow'un davranışı DEĞİŞİRSE (motor_* havuz boşken eski tek-instance
  yoluyla bit-bit aynı olmalı).
- Bir instance düşünce (crash/restart) tüm motor analizinin durması (failover ŞART → SPOF olmasın).
- gnubg havuzunun CPU'sunu açlığa sürüklemek (ikisi pik yaparsa 32 çekirdek paylaşılır — kabul;
  motor instance'ları tek-thread, boştayken CPU yakmaz, gnubg load ~1.0 gözlendi).

## Kısıtlar

- **Sunucu:** Forge, 32 çekirdek, 125GB RAM (93GB free → RAM kısıt DEĞİL), gnubg 8092-8122 dolu,
  recognition venv (numpy) reuse. Motor instance ~50MB RSS → 24 instance ≈ 1.2GB.
- **Port bloğu:** gnubg 8092-8122. Motor **8200 bazlı** temiz blok (Faz-2 seçimi). 24 instance
  8200-8223 (gnubg'den uzak, büyüme payı var).
- **Daemon mekanizması:** supervisor (systemd DEĞİL). gnubg deseni: explicit per-port program
  blokları. `forge` NOPASSWD sudo + `supervisorctl`.
- **Secret:** `GNUBG_SECRET` tüm instance'larda AYNI (zaten `.env`'de). Koda/log'a gömülmez.
- **Kod yeri:** motor çekirdeği + adaptör `shared/tavlatv-motor/` (git-DIŞI). Supervisor conf
  provision script üretir. PHP değişiklikleri (config + GnuBgClient) git-deploy ile gider.
- **Adaptör port env:** `adapter.py` `TAVLATV_MOTOR_PORT`'u okur → her instance kendi portunda.

## Port yerleşimi (varsayılan 24 = 4/12/8)

Yakın-vade yükü **PR (background) + reviewmatch (heavy)**; canlı-bot (foreground) Faz-6, bu yüzden az:

| Havuz | Portlar | Adet | Kullanım |
|---|---|---|---|
| **foreground** (`motor_url` + `motor_url_backup`) | 8200-8203 | 4 | Canlı bot — Faz-6-hazır, A2'de BOŞ (config'e yazılmaz, instance koşar) |
| **background** (`motor_analysis_urls`) | 8204-8215 | 12 | PR/heal toplu analiz (Faz-4b/5 asıl müşteri) |
| **heavy** (`motor_heavy_urls`) | 8216-8223 | 8 | reviewmatch/analyzematch (Faz-3 shadow bugün burayı kullanacak) |

Oran config-türevi; provision script'e `MOTOR_FG_N`/`MOTOR_BG_N`/`MOTOR_HEAVY_N` env ile ayarlanır.
Toplam ≤31 (kullanıcı tavanı). ⚠ gnubg ile aynı anda pik → 32 çekirdek paylaşılır (kabul edildi).

## Yaklaşımlar (değerlendirilen)

- **(A) Düz tek havuz:** tek `motor_urls` listesi, shuffle+failover. En küçük yüzey. **Elendi** —
  kullanıcı Faz-6 bot'a hazırlık için gnubg 3-yönlü böl­meyi şimdi istedi.
- **(B) gnubg 3-yönlü böl­me ikizi — SEÇİLDİ.** foreground/background/heavy ayrı havuzlar, gnubg'nin
  birebir aynası; PHP `GnuBgClient`'e motor-havuz metotları + paylaşımlı pool-helper eklenir.
- **(C) Ayrı `MotorPoolClient` sınıfı:** motor için sıfırdan client. **Elendi** — adaptör gnubg
  sözleşmesini konuşuyor; `GnuBgClient`'in HTTP/parse/failover'ını tekrar yazmak DRY ihlali
  (Faz-3 motor'u zaten GnuBgClient url-override ile çağırıyor).

**Seçim: (B).** Motor "aynı protokolü konuşan ikinci backend". `GnuBgClient` genişletilir, tek
HTTP/parse/failover yolu paylaşılır.

## Tasarım (nasıl — kararlar)

### 1) Supervisor (provision script üretir)
- `deploy/provision-tavlatv-motor.sh` güncelle: tek program yerine **N explicit program bloğu**
  üret (gnubg.conf deseni), 3 grup: `tavlatv-motor-fg` (8200-8203), `-bg` (8204-8215),
  `-heavy` (8216-8223). Her blok: `environment=TAVLATV_MOTOR_PORT="82NN",GNUBG_SECRET="…",
  PYTHONIOENCODING="utf-8"`, aynı adapter.py, `user=tavla`.
- Idempotent: reread/update/restart `tavlatv-motor:*`. Mevcut tek `tavlatv-motor-8200` program adı
  grup içinde kalır (8200 foreground'ın ilki) → kesintisiz.
- Instance sayısı env-türevli (`MOTOR_FG_N`/`MOTOR_BG_N`/`MOTOR_HEAVY_N`, varsayılan 4/12/8).

### 2) PHP config (`backend/config/gnubg.php` motor bölümü)
Mevcut `motor_url`/`motor_shadow`/`motor_shadow_admin_only`'e EKLE (gnubg ikizleri):
- `motor_url_backup` (`GNUBG_MOTOR_URL_BACKUP`) — foreground yedeği.
- `motor_analysis_urls` (`GNUBG_MOTOR_ANALYSIS_URLS`) — background havuzu (virgüllü).
- `motor_heavy_urls` (`GNUBG_MOTOR_HEAVY_URLS`) — heavy havuzu (virgüllü).
- `motor_units` (`GNUBG_MOTOR_UNITS`) — supervisor program adları (panel/restart için).
Hepsi boş varsayılan → geriye dönük (boşsa `motor_url`'e düşer).

### 3) PHP `GnuBgClient` motor-havuz metotları
gnubg `foregroundBases()/backgroundBases()/heavyBases()` ile **paylaşımlı helper**'a refactor:
- Yeni private `poolBases(string $primaryCfg, string $backupCfg, string $bgCfg, ...)` — mevcut
  gnubg metotlarının ortak mantığı (explode+merge+unique+shuffle+failover).
- gnubg metotları bu helper'ı gnubg config anahtarlarıyla çağırır (davranış AYNI — regresyon yok).
- Yeni `motorForegroundBases()/motorBackgroundBases()/motorHeavyBases()` aynı helper'ı `motor_*`
  anahtarlarıyla çağırır. `motorHeavyBases()` boşsa tekil `motor_url`'e düşer (Faz-3 uyumu).
- `motorUnitNames()` panel/izleme için.

### 4) Motor çağrı noktaları (havuzu kullan)
- **Faz-3 shadow** (bugün `reviewMatch(..., motor_url)` tek instance): motor-shadow çağrısı
  `motorHeavyBases()`'ten shuffle+failover ile instance seçsin. motor_heavy_urls boşsa eski tek
  `motor_url` → **bit-bit aynı davranış**.
- Çağrı noktası tespiti: `config('gnubg.motor_url')`/`motor_shadow` kullanan yerler (MotorShadowPrJob
  / reviewMatch motor override). Hepsi havuz-seçimine yönlendirilir (tek nokta, symptom değil).

### 5) İzleme (parite — kapsam notu)
- `motor_units` dolunca ServiceStatus paneli/`services:watch` motor instance'larını gnubg gibi
  ayrı izleyip düşeni restart edebilir. **A2 kapsamı:** config + metot (`motorUnitNames`) kurulur;
  Filament widget'a motor lambalarını eklemek **AYRI küçük iş** (bu tasarımda plan görevi olarak
  işaretli, ama throughput'tan bağımsız — istenirse ertelenir).

## Test stratejisi
- **PHP birim:** `poolBases` helper (shuffle+failover+boş-fallback), `motorHeavyBases()` boşken
  `motor_url`'e düşer + doluyken havuz döner + background son-çare fallback. gnubg metotlarının
  regresyon yokluğu (aynı helper'a refactor sonrası eski testler yeşil).
- **Faz-3 shadow:** motor_heavy_urls boşken çağrı YALNIZ `motor_url`'e gider (mevcut Faz-3 testi
  korunur); doluyken havuzdan birine gider, biri down ise diğerine failover.
- **Provision (sunucu, elle doğrulama):** 24 instance RUNNING + her port /health 200 + eşzamanlı
  N reviewmatch seri değil paralel (throughput ölçümü: tek-instance vs havuz süre).
- **Entegrasyon:** gnubg havuz testleri (varsa) + motor havuz testleri yeşil; `php artisan test`.

## Builder-check çözümleri (benim kararlarım — fresh-builder gözden geçirdi)

**Ç1 — Havuz-bağlama noktası (`reviewMatch` baseOverride).** Bugün `reviewMatch(..., ?string
$baseOverride)` → `$override = [$baseOverride]` (tek-eleman liste, failover loop'una verilir).
**Karar:** imzayı `string|array|null $baseOverride`'a genişlet — **array verilirse doğrudan bases
listesi** (shuffle+failover motor havuzu); string eskisi gibi `[string]`; null → gnubg heavy.
`MotorShadowPrJob:74` tek `motor_url` yerine `motorHeavyBases()` (array) geçer. **Tüm gnubg
çağıranları etkilenmez** (null geçerler); tek dokunan nokta motor job'u. SPOF anti-hedefi karşılanır
(havuzda failover).

**Ç2 — Job dispatch guard'ı (boş-kontrol).** Bugün `empty($motorUrl)` HEM dispatch kapısı HEM hedef.
**Karar:** "motor yapılandırılmış mı" = `motorHeavyBases()` BOŞ DEĞİL (bu zaten motor_heavy_urls
boşsa `motor_url`'e düşer). Guard: `$bases = $gnubg->motorHeavyBases(); if (empty($bases)) return;`
→ yalnız motor_heavy_urls set + motor_url boş olan Faz-4 geçiş durumu da shadow'u tetikler (eski
`empty(motor_url)` bunu yanlışlıkla atlardı). Dispatch gate'i (varsa ayrı `MotorShadowDispatch`)
AYNI motorHeavyBases()-boş kontrolünü kullanır (tek nokta). motor_url set + heavy boş → `[motor_url]`
→ Faz-3 bit-bit aynı.

**Ç3 — Provision conf üretimi (statik dosya → generator).** Bugün step-5 tek statik
`tavlatv-motor.conf`'u awk ile substitute ediyor. **Karar:** script conf'u **tamamen in-script
üretir** (bash loop, N program bloğu + grup satırı + secret substitution bir kez). Statik tek-port
`tavlatv-motor.conf` **emekli** (git'ten kaldırılmaz ama provision artık onu okumaz — referans
kalır). Tek-instance'a rollback = `MOTOR_FG_N=1 MOTOR_BG_N=0 MOTOR_HEAVY_N=0` env (git değişmez).
Secret substitution mantığı (awk ENVIRON, % ve `"` fail-closed guard) KORUNUR, loop'un her bloğuna
uygulanır.

## Builder'a bırakılan
- `poolBases` helper'ın tam imzası/parametre sırası (mevcut 3 metodun ortak paydasından türet).
- Provision script'in conf-üretim döngüsünün biçimi (bash here-doc/loop).
- Motor çağrı noktalarının kesin listesi (grep `motor_url`/`motor_shadow` → tek guard).
- ServiceStatus motor-lamba entegrasyonunun dahil mi ertelenir mi (plan görevinde karar).

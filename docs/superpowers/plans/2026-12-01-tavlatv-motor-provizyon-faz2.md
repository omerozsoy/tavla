# TavlaTVMotor Provizyon (Faz-2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task (this is an OPS plan over SSH — native/inline execution, not subagent fan-out). Steps use checkbox (`- [ ]`) syntax.

**Goal:** TavlaTVMotor adaptör servisini Forge üretim sunucusuna **inert** (hiçbir şeye bağlı olmayan) bir supervisor daemon'u olarak kurmak — shadow/cutover öncesi, canlıya SIFIR etkiyle.

**Architecture:** recognition/video pipeline desenini izler: motor çekirdeği + adaptör kodu sunucuda **`shared/` dizininde** yaşar (git-deploy DIŞI, release'den bağımsız), recognition venv'i (numpy) yeniden kullanılır, supervisor ile daemon olarak koşar. **PHP'ye/gnubg'ye/nginx'e DOKUNMAZ** — sadece 127.0.0.1'de yeni bir portta analiz servisi açar. Canlıya geçiş (PHP cutover) AYRI plandır.

**Tech Stack:** SSH (forge@148.251.126.242, NOPASSWD sudo), supervisor, shared/recognition venv (Python 3.12 + numpy), scp/rsync.

**Spec:** `docs/superpowers/specs/2026-12-01-tavlatv-motor-entegrasyon-design.md` (§3 kısıtlar, §5.1 shared provizyon, §6.4 gnubg söküm sonra)

## Global Constraints (keşiften DOĞRULANMIŞ gerçekler)

- **Sunucu:** `ssh -i ~/.ssh/tavla forge@148.251.126.242` (PowerShell; git-bash agent anahtarı görmez). forge = NOPASSWD tam sudo; site user = `tavla`. Repo: `/home/tavla/tavlatv.com/current`. Shared: `/home/tavla/tavlatv.com/shared/`.
- **Port:** gnubg 8092–8122 (31 instance), validator 8090–8091, recognition 9191 DOLU. **Motor havuzu base = 8200** (temiz blok, gnubg büyümesinden uzak). İlk instance **8200**.
- **Daemon mekanizması:** supervisor `/etc/supervisor/conf.d/`. gnubg örneği: `gnubg.conf` (grup `gnubg`, program `gnubg-8092..8122`). Motor için yeni `tavlatv-motor.conf` (grup `tavlatv-motor`). Yönetim: `sudo -n supervisorctl ...` (şifresiz).
- **Python env:** recognition venv REUSE: `shared/recognition/venv/bin/python` (numpy mevcut — tflite/scipy koşuyor). Eksikse `uv --no-config` + `HOME=/home/tavla` ile ekle (video pipeline deseni).
- **Secret:** `GNUBG_SECRET` zaten `current/backend/.env`'de var — motor AYNI secret'i kullanır (backend ileride aynı secret'le çağıracak). Değer koda/log'a GÖMÜLMEZ; supervisor env'ine `.env`'den okunup konur (ya da `EnvironmentFile`/doğrudan değer, panelde/dosyada).
- **Kod yeri:** motor çekirdeği (`tavlatv_*.py`, `engine.py`, `met.py`, `rcp_avx.py` + veri `.bin/.json`) Desktop `C:/Users/Master/Desktop/yenimodel/`'den; adaptör (`adapter.py`, `convert.py`, `contract.py`) repodaki `tavlatv-motor-service/`'ten. İkisi de sunucuda **`shared/tavlatv-motor/`** altına (engine/ + service/ alt dizinleri). **Git-deploy'a GİRMEZ** (push gerekmez → canlı değişmez).
- **INERT KURALI:** Bu plan biten daemon hiçbir PHP route'una, gnubg havuzuna, nginx'e bağlı DEĞİLDİR. `curl localhost:8200` dışında kimse çağırmaz. "Yayına alma" = AYRI PHP cutover planı (kullanıcı kontrolünde).
- **Deploy kuralı:** git-deploy'a (QD) Claude basmaz; ama bu provizyon git-deploy DEĞİL (shared/ + supervisor, recognition gibi) → SSH ile yapılır, canlı siteyi değiştirmez.

## Review Focus (sessiz başarısızlık modları)

- **Port çakışması:** 8200 ileride başka bir servise verilirse daemon başlamaz/çakışır → Task 3 başlatmadan önce `ss -ltn | grep :8200` boş doğrular.
- **venv numpy sürüm uyumu:** recognition venv numpy'si motor ağırlıklarını yükleyemezse import patlar → Task 2 `verify_engine.py` 39 PASS ile uçtan uca doğrular (sadece `import numpy` değil).
- **Blob eksikliği/bozuk transfer:** büyük `.bin` dosyaları yarım kopyalanırsa motor sessizce yanlış/çöker → Task 1 dosya sayısı + boyut (`sha`/`stat`) karşılaştırır.
- **Secret sızıntısı:** `GNUBG_SECRET` supervisor conf'una düz yazılıp log/panelde görünürse güvenlik açığı → Task 3 secret'i dünya-okunur olmayan yoldan verir, conf'u `chmod 600`.
- **Deploy'da kaybolma:** motor shared'da (deploy'dan etkilenmez) AMA recognition gibi bir `reload-on-deploy` gerekiyorsa release değişince kod bayatlar → Task 5 provizyon script'i repoya koyar (tekrarlanabilir), reload gereğini değerlendirir.
- **RAM/throughput ölçülmeden ölçekleme:** motor ~6× yavaş (ölçüldü) + instance başı numpy ağırlık RAM'i → Task 4 tek instance RAM + latency ölçer; "kaç instance" kararı buna dayanır (körlemesine 31 KURMA).

---

## Dosya Yapısı (sunucu + repo)

- **Sunucu `shared/tavlatv-motor/engine/`** — motor çekirdeği + veri blobları (Desktop'tan ship).
- **Sunucu `shared/tavlatv-motor/service/`** — `adapter.py` + `convert.py` + `contract.py` (repodan ship).
- **Sunucu `/etc/supervisor/conf.d/tavlatv-motor.conf`** — grup `tavlatv-motor`, program `tavlatv-motor-8200` (ileride çoğaltılır).
- **Repo `deploy/provision-tavlatv-motor.sh`** — tekrarlanabilir provizyon script'i (ship + venv + supervisor) — commit'lenir (provision-recognition.sh deseni).
- **Repo `deploy/tavlatv-motor.conf`** — supervisor conf şablonu (secret placeholder) — commit'lenir.

---

### Task 1: Motor çekirdeği + adaptörü sunucuya ship et (`shared/tavlatv-motor/`)

**Files:** Sunucu: `shared/tavlatv-motor/engine/*` (motor), `shared/tavlatv-motor/service/*` (adaptör). Repo: — (ship işlemi; script Task 5'te).

**Interfaces:**
- Produces: sunucuda `shared/tavlatv-motor/engine/tavlatv_server.py` (+ tüm çekirdek + blob) ve `shared/tavlatv-motor/service/adapter.py` (+ convert.py, contract.py).

- [ ] **Step 1: Ship edilecek ÇEKİRDEK dosya listesini belirle** — Desktop `yenimodel/`'den INTEGRATION.md §3.1/§3.3'teki GEREKLİ set: `tavlatv_*.py`, `engine.py`, `met.py`, `rcp_avx.py` + veri: `tavlatv_dat_decompressed.bin`, `race_tables.json`, `dump_gap.bin`, `bearoff_db.bin`, `deepbearoff_db.bin`, `price_table.bin`, `cubeeff_W2.bin`, `cubeeff_b2.bin`, `net_200x128x5.json`, `dead_cubeful_200x128x5.json`, `dead_race_218x128x3.json`, `met_table.bin`, `met_1away_b.bin`, `sigmoid_table.bin`/`.json`. (OCR/eğitim script'leri ship EDİLMEZ.)
- [ ] **Step 2: `shared/tavlatv-motor/{engine,service}` oluştur** (sudo -u tavla mkdir -p).
- [ ] **Step 3: Çekirdek + blobları `engine/`'e, adaptör 3 dosyasını `service/`'e kopyala** (scp/rsync; PowerShell scp, `tavla` sahipliği `sudo chown`).
- [ ] **Step 4: DOĞRULA — dosya sayısı + boyut** — `ls shared/tavlatv-motor/engine | wc -l` beklenen set; her `.bin` boyutu Desktop'takiyle eşit (stat). Eksik/yarım transfer → tekrarla.
- [ ] **Step 5: Commit yok (ship işlemi)** — provizyon script'i Task 5'te commit'lenir.

---

### Task 2: Python env (recognition venv reuse + numpy) + motor doğrulama

**Files:** — (env + doğrulama).

**Interfaces:**
- Consumes: Task 1 `shared/tavlatv-motor/engine`.
- Produces: `shared/recognition/venv/bin/python` ile motor import edilebilir + `verify_engine.py` 39 PASS.

- [ ] **Step 1: venv numpy var mı** — `shared/recognition/venv/bin/python -c "import numpy;print(numpy.__version__)"`. Yoksa `HOME=/home/tavla uv pip install --python shared/recognition/venv/bin/python numpy` (video pipeline deseni, `--no-config`).
- [ ] **Step 2: Motor import + bit-exact aç** — `cd shared/tavlatv-motor/engine && .../venv/bin/python -c "import tavlatv_server as xs; r=xs.analyze({6:5,8:3,13:5,24:2},{6:5,8:3,13:5,24:2}); assert abs(r['win']-0.526001)<1e-3; print('OK',r['win'])"`.
- [ ] **Step 3: `verify_engine.py` koş** — `cd engine && .../venv/bin/python verify_engine.py` → beklenen **39 PASS, 0 FAIL**.
- [ ] **Step 4: FAIL olursa** — numpy sürüm/blob sorunu teşhis (Step 1/Task 1'e dön). Geçene kadar Task 3'e GEÇME.

---

### Task 3: Supervisor daemon (tek instance 8200, inert) + auth

**Files:** Sunucu: `/etc/supervisor/conf.d/tavlatv-motor.conf`. Repo: `deploy/tavlatv-motor.conf` (şablon, Task 5'te commit).

**Interfaces:**
- Consumes: Task 1 service dir, Task 2 venv.
- Produces: supervisor grup `tavlatv-motor`, program `tavlatv-motor-8200`, `127.0.0.1:8200`'de canlı; `GET /health` 200.

- [ ] **Step 1: 8200 boş DOĞRULA** — `ss -ltn | grep :8200` boş olmalı (çakışma yok).
- [ ] **Step 2: supervisor conf yaz** — grup `[group:tavlatv-motor]` + `[program:tavlatv-motor-8200]`: `command=shared/recognition/venv/bin/python shared/tavlatv-motor/service/adapter.py`, `directory=shared/tavlatv-motor/service`, `environment=TAVLATV_MOTOR_PATH="/home/tavla/tavlatv.com/shared/tavlatv-motor/engine",GNUBG_SECRET="<current/backend/.env'deki değer>",TAVLATV_MOTOR_PORT="8200"`, `user=tavla`, `autostart=true`, `autorestart=true`, `startretries=20`, `stdout_logfile=shared/tavlatv-motor/service.log`. Secret `.env`'den okunur; conf `chmod 600`, sahip tavla.
- [ ] **Step 3: yükle + başlat** — `sudo -n supervisorctl reread && sudo -n supervisorctl update && sudo -n supervisorctl start tavlatv-motor:*`.
- [ ] **Step 4: DOĞRULA** — `sudo -n supervisorctl status tavlatv-motor:tavlatv-motor-8200` → RUNNING; `curl -s http://127.0.0.1:8200/health` → `{"ok":true,"service":"tavlatv"}`. Auth: `curl -s -o /dev/null -w "%{http_code}" -X POST http://127.0.0.1:8200/analyze` → **401** (secret'siz).
- [ ] **Step 5: Başlamazsa** — `tail shared/tavlatv-motor/service.log` (import/secret/port hatası), düzelt, restart.

---

### Task 4: Uçtan uca inert smoke + RAM/latency ölçümü (ölçek kararı için)

**Files:** — (ölçüm).

**Interfaces:**
- Consumes: Task 3 daemon (8200).
- Produces: 8200'de tüm uçların çalıştığının + instance başı RAM + 2-ply latency'nin ölçülmüş rakamları (cutover planının instance-sayısı kararı için).

- [ ] **Step 1: Tüm uçlar** — `curl` ile 8200'de: `/analyze` zarlı (hint+steps), zarsız (evaluate+cube), `/reviewmatch` (küçük .mat → ok+log, ilk çağrı JIT), `/matchluck` (selftest → p0/p1). Hepsi 200 + beklenen anahtar. (Yerel smoke script'i referans: aynı çağrılar.)
- [ ] **Step 2: Instance RAM** — `ps -o rss= -p <pid>` (RUNNING pid) → RSS MB. Motor numpy ağırlıklarını süreç-başı yükler; bu rakam "N instance × RSS" RAM bütçesini belirler.
- [ ] **Step 3: Sunucu-taraf latency** — 8200'de ~20 `/analyze` (2-ply, karışık pozisyon) median ms (sunucuda, Windows'tan hızlı beklenir). Not: yerel ölçüm gnubg ~23ms vs motor ~146ms (6.3×) idi — sunucu mutlak hızlanır, oran kalır.
- [ ] **Step 4: Rapor + ÖLÇEK KARARI girdisi** — RSS + latency'yi ledger/nota yaz. **Admin-only faz için 1 instance yeter** (düşük hacim). "Herkes" fazında gereken instance sayısı = hedef throughput / (1000/latency) — RAM × N bütçeye sığmalı. Bu rakam cutover planına taşınır (gerekirse "bot gnubg'de kalır, analiz motora" ara-kararı). **Körlemesine 31 instance KURMA.**
- [ ] **Step 5: INERT doğrula** — gnubg havuzu + PHP + site etkilenmedi: `curl -sI https://tavlatv.com/` 200; gnubg `supervisorctl status gnubg:*` hepsi RUNNING; motor yalnız 8200'de, kimse çağırmıyor (service.log yalnız bizim smoke'u gösterir).

---

### Task 5: Tekrarlanabilir provizyon script'i + conf şablonu (repoya commit)

**Files:** Repo: `deploy/provision-tavlatv-motor.sh`, `deploy/tavlatv-motor.conf`, (ops) güncelle `deploy/README` veya kök not.

**Interfaces:**
- Consumes: Task 1–3'te elle yapılan adımlar.
- Produces: tek komutla (idempotent) motoru shared'a ship + venv + supervisor kuran script + conf şablonu; commit'li.

- [ ] **Step 1: `provision-tavlatv-motor.sh` yaz** — Task 1–3'ü idempotent kodla: engine+service ship (rsync), venv numpy ensure, conf yerleştir (secret `.env`'den `grep`), `supervisorctl reread/update`. `provision-recognition.sh` desenini izle. Secret'i script log'una BASMA.
- [ ] **Step 2: `tavlatv-motor.conf` şablonu** — Task 3'teki conf, secret placeholder (`__GNUBG_SECRET__`, script doldurur).
- [ ] **Step 3: Script'i sunucuda idempotent DOĞRULA** — tekrar çalıştır → daemon RUNNING kalır, hata yok (ikinci koşu zarar vermez).
- [ ] **Step 4: Commit** — `deploy/provision-tavlatv-motor.sh` + `deploy/tavlatv-motor.conf` repoya (⚠ **push kullanıcı kararı**; commit yerel kalır, provizyon zaten SSH ile yapıldı → push ŞART değil, yalnızca script'i sürümlemek için).

```bash
git add deploy/provision-tavlatv-motor.sh deploy/tavlatv-motor.conf
git commit -m "ops(tavlatv-motor): Faz-2 provizyon script + supervisor conf"
```

---

## Kapsam dışı (sonraki planlar)
- **PHP cutover (Faz-3):** backend'in motoru çağırması (config flag + **admin-only kapı** → sadece admin maçları 8200'e, gerisi gnubg), otoriter PR'ı reviewMatch→motor-EMG'ye alma, `GNUBG_*` env topoloji / ayrı motor URL'leri. Shadow diff. **Burada "yayına alma" başlar.**
- **Shadow diff harness:** aynı maça gnubg+motor → PR/karar delta raporu → admin maçlarında karşılaştır.
- **Genele açma + ölçek:** Task 4 RAM/latency'ye göre instance havuzunu büyüt (veya bot/analiz ayrımı).
- **gnubg söküm:** güven oturunca (§6.4).

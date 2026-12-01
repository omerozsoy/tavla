# TavlaTVMotor Hızlandırma — Root Move-Filter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Motorun 2-ply `/analyze` latency'sini **kök move-filter** ile düşürmek (kök adaylarını ucuz 0-ply ön-sıralamayla top-K'ya buda, yalnız onları tam 2-ply aç) — **bot/PR kalitesini bozmadan** (en-iyi-hamle uyumu ≥%99, PR oynanan-hamle loss Δ ≤0.02 EMG).

**Architecture:** Motorun `tavlatv_search.analyze()` kökte her yasal hamleyi 2-ply açıyor (asıl maliyet). `top_k` filtresi iç düğümlerde VAR, kökte YOK. gnubg'nin hızı kök budamasından gelir. Bu plan kök budamayı ekler (gnubg movefilter deseni): ucuz 0-ply ön-sıralama → top-K tam derinlik, kalanlar 0-ply değerinde (karışık-derinlik sıralama, tam liste korunur). KALİTE KAPISI birincil — motorun değeri kalite; budama en-iyi-hamleyi değiştirmemeli.

**Tech Stack:** Python (motor, Desktop `yenimodel/`; perf-kritik dosya repoda override olarak sürümlenir), numpy; benchmark/kalite harness (pytest/stdlib).

**Spec:** `docs/superpowers/specs/2026-12-01-tavlatv-motor-entegrasyon-design.md` §8 (performans) + INTEGRATION.md §8 (budama ~adaysayısı/K kazanç). Backlog: [[tavlatv-motor-yapilacaklar-backlog-2026-12-01]] A1.

## Global Constraints

- **KALİTE KAPISI (hız DEĞİL, gate):** filtreli analiz tam-expectimax'a karşı: en-iyi-hamle uyumu **≥%99** (korpusta), oynanan-hamle **loss Δ ≤0.02 EMG** (PR kalitesi). Bu kapı geçmeden filtre aktifleşmez / K düşürülmez.
- **Motor çekirdeği Desktop `C:/Users/Master/Desktop/yenimodel/`'de (git-DIŞI).** Perf değişikliği YALNIZ `tavlatv_search.py` (+ `tavlatv_server.py` top_k geçişi) — bu İKİ dosya repoda `tavlatv-motor-service/engine-overrides/` altında sürümlenir; provizyon bunları engine dizinine override eder (kalan engine Desktop'tan). Böylece perf-kritik değişiklik git'te, reviewable.
- **Geriye dönük:** `top_k=None` → eski tam-expectimax davranışı BİREBİR (varsayılan; mevcut çağıranlar etkilenmez). `verify_engine.py` 42/43 (net0 ~1e-4 FAIL hariç) korunur.
- **Budama kök + iç düğüm TUTARLI:** iç düğüm `_eval_move` top_k'yi zaten uyguluyor; kök `analyze` aynı ucuz 0-ply ön-sıralamayı kullanmalı (aynı metrik → tutarlı).
- **movefilter preset → top_k:** gnubg deseni 'normal'→K=8, 'large'→K=16 (BotMoveService levelEval bu presetleri gönderir). Küp/zarsız yol (evaluate/cube) ETKİLENMEZ (yalnız zarlı hamle araması).
- **INERT doğrulama:** değişiklik sonrası Faz-1 gnubg fixture kapısı (Task 9) hâlâ geçmeli (en-iyi-hamle board_signature eşleşmesi korunur, tolerans dışına çıkmaz).

## Review Focus

- **Budama en-iyi-hamleyi düşürür (sessiz kalite kaybı):** ucuz ön-sıralama gerçek-en-iyiyi top-K dışına atarsa bot daha kötü oynar / PR sapar. → Task 3 korpusta uyum ≥%99 + loss Δ ölçer; geçmezse K artır.
- **PR oynanan-hamle top-K dışında:** oynanan hamle budanırsa 0-ply equity'siyle loss yanlış → PR sapar. → Task 3 oynanan-hamle loss Δ ≤0.02 test eder (budananan oynanan hamle 0-ply değil, gerekirse tam değerlendirilir).
- **top_k=None regresyonu:** filtre eklerken varsayılan yol değişirse mevcut analiz bozulur. → Task 2 top_k=None'da çıktının eski kodla BİREBİR aynı olduğunu test eder.
- **Az-hamleli pozisyon:** legal_moves ≤ top_k ise budama no-op (hız ~aynı, kalite tam). → Task 2 len(moves)≤K'da filtre uygulanmaz testi.
- **Küp/zarsız yol etkilenir:** filtre yanlışlıkla evaluate/cube yoluna sızarsa küp equity bozulur. → Task 4 adaptör yalnız zarlı hamle yoluna top_k geçirir (zarsız /analyze değişmez) testi.

---

## Dosya Yapısı

- `tavlatv-motor-service/engine-overrides/tavlatv_search.py` — kök move-filter'lı patched search (repo; provizyon engine'e override eder).
- `tavlatv-motor-service/engine-overrides/tavlatv_server.py` — `analyze_moves(...,top_k)` geçişi (repo override).
- `tavlatv-motor-service/bench/benchmark_quality.py` — korpus üstünde tam-vs-filtreli: en-iyi-hamle uyumu, loss Δ, speedup.
- `tavlatv-motor-service/bench/corpus.json` — çeşitli pozisyonlar (açılış/orta/bearoff/kontak + zar).
- `tavlatv-motor-service/contract.py` — adaptör: movefilter preset → top_k, zarlı analyze_moves'a geçir.
- `deploy/provision-tavlatv-motor.sh` — engine-overrides'ı engine dizinine override et.

---

### Task 1: Benchmark + kalite harness + korpus (baseline)

**Files:**
- Create: `tavlatv-motor-service/bench/benchmark_quality.py`
- Create: `tavlatv-motor-service/bench/corpus.json`
- Test: `tavlatv-motor-service/tests/test_bench_harness.py`

**Interfaces:**
- Consumes: motor (`TAVLATV_MOTOR_PATH`, `import tavlatv_server as xs`).
- Produces: `run_bench(positions, top_k) -> dict` — her pozisyon için tam (top_k=None) vs filtreli (top_k) `analyze_moves` çalıştırır; döner `{best_move_agree_pct, max_equity_delta, mean_played_loss_delta, speedup, full_ms, filt_ms}`. `corpus.json` = ≥50 pozisyon (own X/O + dice), açılış + Faz-1 fixture'dan + rastgele/self-play türetilmiş çeşitli faz.

- [ ] **Step 1: Write the failing test** — `run_bench(corpus, top_k=None)` self-karşılaştırmada best_move_agree_pct==100, speedup≈1 (filtre yok=yok); korpus ≥50 pozisyon, her biri geçerli (analyze_moves boş değil).
- [ ] **Step 2: Run** `TAVLATV_MOTOR_PATH=... pytest tavlatv-motor-service/tests/test_bench_harness.py -v` → FAIL.
- [ ] **Step 3: Implement** `benchmark_quality.run_bench` (full vs filtered analyze_moves, best-move = [0]'ın move'u, equity delta, played-loss = rastgele 2.aday için best−played her iki motorda, speedup = full_ms/filt_ms) + `corpus.json` üret (açılış + fixture + N rastgele legal pozisyon).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `test(motor-perf): benchmark+quality harness + corpus`

---

### Task 2: Kök move-filter (engine override: tavlatv_search + tavlatv_server)

**Files:**
- Create: `tavlatv-motor-service/engine-overrides/tavlatv_search.py` (Desktop kopyası + kök filtre)
- Create: `tavlatv-motor-service/engine-overrides/tavlatv_server.py` (Desktop kopyası + top_k geçişi)
- Test: `tavlatv-motor-service/tests/test_root_filter.py`

**Interfaces:**
- Produces: `tavlatv_search.analyze(board, on_roll, dice, ply=2, ..., top_k=None)` — top_k doluysa VE len(legal)>top_k ise kök hamleleri ucuz 0-ply (`static_equity(nb, opp, ...)`, iç düğümle AYNI metrik) ile sırala, top-K'yı tam `_eval_pos(ply-1)` ile değerlendir, KALAN hamleler 0-ply equity'siyle sonuçta kalır (tam liste korunur, karışık derinlik). `tavlatv_server.analyze_moves(X, O, dice, ply=2, top_k=None)` — top_k'yi `_xs.analyze`'a geçirir.

- [ ] **Step 1: Write the failing test** — (a) `analyze(...,top_k=None)` eski (patched-öncesi) ile BİREBİR (açılış sıralı equity listesi değişmez — referans değerlerle); (b) `top_k=8` + >8 hamleli pozisyon → ilk-8 tam değerlendirilir, kalanı listede VAR (uzunluk=tüm legal); (c) len(legal)≤8 → top_k=8 no-op (tam-expectimax ile birebir).
- [ ] **Step 2: Run** `pytest tavlatv-motor-service/tests/test_root_filter.py -v` → FAIL.
- [ ] **Step 3: Implement** — Desktop `yenimodel/tavlatv_search.py`+`tavlatv_server.py`'yi `engine-overrides/`'a KOPYALA, sonra: `analyze`'da kök filtresi (`_eval_move`'un ply>=2 dalındaki 0-ply sıralama mantığını köke uygula; top-K tam, kalan 0-ply `static_full`), `analyze_moves`'a `top_k` param. Desktop kaynağa da AYNI değişikliği uygula (tek-kaynak; override repo'nun deploy-kaynağı). top_k=None dalı eski kodla satır-satır aynı kalmalı.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(motor-perf): root move-filter (top_k) in search + analyze_moves`

---

### Task 3: Kalite kapısı + K ayarı (uyum ≥%99 + loss Δ ≤0.02 + speedup)

**Files:**
- Create: `tavlatv-motor-service/tests/test_filter_quality.py`
- Modify: `tavlatv-motor-service/bench/benchmark_quality.py` (özet rapor)

**Interfaces:**
- Consumes: Task 1 `run_bench`, Task 2 filtreli engine.
- Produces: K seçimi (uyum ≥%99 + loss Δ ≤0.02'yi sağlayan EN DÜŞÜK K = en yüksek speedup) + ölçülmüş speedup, ledger/rapora.

- [ ] **Step 1: Write the failing test** — `run_bench(corpus, top_k=K)` (K=8 başla): `best_move_agree_pct >= 99.0` VE `mean_played_loss_delta <= 0.02` VE `speedup > 1.5`. (Geçmezse K artır: 8→12→16; raporla.)
- [ ] **Step 2: Run** `pytest tavlatv-motor-service/tests/test_filter_quality.py -v` → ölç (FAIL/PASS K'ya göre).
- [ ] **Step 3: Tune** — K'yı uyum+loss kapısını geçen en düşük değere ayarla (gnubg presetleri 8/16 referans). Eşik-bantlı varyant (best pre-rank'ın X equity'si içindekiler + min K) gerekirse ekle. Seçilen K + speedup'ı raporla.
- [ ] **Step 4: Run** → PASS (uyum ≥%99, loss Δ ≤0.02, speedup ölçülü).
- [ ] **Step 5: Commit** `test(motor-perf): quality gate (>=99% agree, loss<=0.02) + tuned K`

---

### Task 4: Adaptör wiring (movefilter preset → top_k, yalnız zarlı yol)

**Files:**
- Modify: `tavlatv-motor-service/contract.py`
- Test: `tavlatv-motor-service/tests/test_analyze_filter.py`

**Interfaces:**
- Consumes: Task 2 `analyze_moves(...,top_k)`, Task 3 K.
- Produces: `analyze_response` ZARLI dalı: pozisyon dict'indeki `movefilter` ('normal'→K_normal, 'large'→K_large; yoksa None=tam) → `top_k` olarak `analyze_moves`'a geçir. ZARSIZ (evaluate+cube) yol DEĞİŞMEZ.

- [ ] **Step 1: Write the failing test** — zarlı `/analyze` + `movefilter='normal'` → analyze_moves top_k=K_normal ile çağrılır (mock/spy veya latency-fark gözlemi); `movefilter` yoksa top_k=None (tam); zarsız pozisyon → top_k geçmez (cube equities değişmez, Faz-1 testi yeşil kalır).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** — contract.py zarlı dalında `pos.get('movefilter')` → top_k eşle, `xs.analyze_moves(X,O,dice,ply,top_k)` çağır. Zarsız dal dokunulmaz.
- [ ] **Step 4: Run** → PASS; Faz-1 `test_analyze`/`test_cube` regresyon yok.
- [ ] **Step 5: Commit** `feat(motor-perf): adapter maps movefilter preset -> top_k (diced only)`

---

### Task 5: Re-ship + sunucu latency + gnubg fixture kapısı

**Files:**
- Modify: `deploy/provision-tavlatv-motor.sh` (engine-overrides ship)
- Test: (ops doğrulama — sunucu latency + Faz-1 fixture)

**Interfaces:**
- Consumes: Task 2 overrides, Task 4 adaptör.
- Produces: sunucuda patched search aktif; ölçülmüş sunucu latency (öncesi ~23ms); Faz-1 gnubg fixture kapısı (en-iyi-hamle board_signature) hâlâ geçer.

- [ ] **Step 1:** `provision-tavlatv-motor.sh`'e adım: `engine-overrides/tavlatv_search.py` + `tavlatv_server.py`'yi `shared/tavlatv-motor/engine/`'e kopyala (engine blob ship'inden SONRA override). Idempotent.
- [ ] **Step 2:** Re-ship (ssh) + daemon restart; `verify_engine.py` 42/43 korunur (net0 ~1e-4 hariç).
- [ ] **Step 3:** Sunucu latency ölç (smoke): zarlı `/analyze` + movefilter median ms ÖNCESİNDEN (~23ms → budama ile daha düşük beklenir) düşük; raporla.
- [ ] **Step 4:** Faz-1 gnubg fixture kapısı (`test_contract_fixtures`) hâlâ geçer (en-iyi-hamle board_signature eşleşmesi; filtre en-iyiyi değiştirmediyse geçer) — kalite regresyonu yok doğrula.
- [ ] **Step 5: Commit** `ops(motor-perf): provision ships search override; server latency measured`

---

## Kapsam dışı (ayrı)
- **Instance havuzu (throughput, backlog A2):** 8201/8202... supervisor + GnuBgClient motor-URL havuz load-balance — "herkese açma" (Faz-4b) ile; per-call hız değil, ayrı kısa ops plan.
- **Cython move-gen (A3), fast=True vektörize (A5), PyPy (A6), rcp_avx Linux port (A7):** sonraki hızlandırma turları.
- **Bot'un 2-ply üstü (Level 11/12 3/4-ply):** movefilter 'large' presetiyle aynı mekanizma; bu plan 2-ply'ı hızlandırır, derin ply aynı filtreden faydalanır.

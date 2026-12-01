# TavlaTVMotor Adaptör Servisi (Faz 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** TavlaTVMotor'u saran, gnubg-service HTTP sözleşmesini birebir konuşan bir adaptör servisi inşa etmek; dev makinede sözleşme testleri + gnubg fixture diff'i ile doğrulanabilir (üretime dokunmadan).

**Architecture:** Yeni `tavlatv-motor-service/` dizini (repo kökü, `gnubg-service/` desenini izler). Stdlib `http.server` (ThreadingMixIn + tek-thread motor kilidi + kilitsiz `/health`) üzerine kurulu `adapter.py`, motor çekirdeğini (`yenimodel/`) `import tavlatv_server as xs` ile çağırır (env `TAVLATV_MOTOR_PATH` ile yol). İki saf modül — `convert.py` (koordinat + notasyon↔steps) ve `contract.py` (motor çıktısı → gnubg-şekilli JSON) — tüm eşleme mantığını taşır; adaptör yalnız HTTP + auth. Motor dosyaları DEĞİŞTİRİLMEZ (salt-çağrılır).

**Tech Stack:** Python 3.12, numpy (motor zorunluluğu), stdlib `http.server`/`json`/`unittest` veya pytest. Üretim deploy / PHP entegrasyonu / shadow harness bu planın DIŞINDA (takip planları).

**Spec:** `docs/superpowers/specs/2026-12-01-tavlatv-motor-entegrasyon-design.md`

## Global Constraints

- **Tek zorunlu bağımlılık `numpy`** (sunucu için stdlib `http.server`; aiohttp ŞART DEĞİL). Yeni pip bağımlılığı EKLEME.
- **Motor dosyalarına (`yenimodel/tavlatv_*.py`, `engine.py`, `met.py`, veri `.bin/.json`) DOKUNMA** — yalnız import/çağır. `verify_engine.py` 39 PASS bozulmamalı.
- **Auth:** `/health` hariç TÜM uçlar `x-gnubg-secret` başlığı ister (env `GNUBG_SECRET`); eşleşmezse `401`. Servis yalnız `127.0.0.1`'e bind eder.
- **Koordinat:** kamu girişleri gnubg structured (24 işaretli int, beyaz `+`/siyah `−`, `bar{white,black}`, `turn`, `dice`, `cube{value,owner}`, `score{white,black}`, `matchLength` (0=para), `crawford`). İçeride motor own-numbering `{point:count}`'a çevrilir; **sıradaki oyuncu (`turn`) = own `X`**, nokta 1 = sıradakinin evi, 25 = bar.
- **Equity birimi:** para oyununda (`matchLength=0`) loss = cubeless equity farkı; maç oyununda (`matchLength>0`) loss = **match-aware EMG** (`2·mwc_loss/(mwc_win−mwc_lose)`), motorun `analyze_match` formülüyle BİREBİR. PR katmanı bu loss'u ×500 ile çarpar — birim yanlışsa PR bozulur.
- **Olasılık:** `details.probs` ve `evaluate` **5'li KÜMÜLATİF** `[win, winG, winBG, loseG, loseBG]` (gnubg semantiği; AnalysisController `probs6` bunu bekler).
- **Hamle eşleme:** oynanan/aday hamle, notasyon string-eşitliğiyle DEĞİL **sonuç-tahtası imzasıyla** eşlenir (birleşik tek-taş hamlesi `24/13` ↔ `24/18 18/13`).
- **Port:** adaptör gnubg'den ayrı port bloğu kullanır (varsayılan `TAVLATV_MOTOR_PORT=8110`).
- **Dizin dışı yük yok:** adaptör motor ağırlıklarını süreç başına BİR kez yükler (import anında); istek başına yeniden yükleme YOK.

## Review Focus

- **Aynalı/ters tahta sessiz bozulması:** `turn='black'` veya işaret/ev yönü ters çevrilirse motor makul ama YANLIŞ equity döndürür, test patlamaz. → Task 2 hem beyaz hem siyah sıradayken + bilinen gnubg fixture'ıyla değer eşitliği doğrular.
- **Birleşik tek-taş / vuruşlu hamle notasyonu:** `24/13` (tek adım) vs `24/18 18/13` (iki adım) ve `*` vuruş, played/aday eşlemesini kaçırırsa `played.loss` null olur → PR karar düşer. → Task 3 bu notasyonları parse + sonuç-tahtası imzası eşitliğiyle test eder.
- **Maç vs para loss birimi:** `matchLength>0`'da EMG yerine ham equity farkı dönerse PR ölçeği kayar (sessiz, sadece sayı yanlış). → Task 4 money ve match aynı pozisyonda AYRI loss birimi doğrular.
- **Küp bağlamı (owner/crawford/değer):** zarsız `/analyze` küp equity'leri `cube.value`/`owner`/`crawford`/`score`'u motora iletmezse `cube.equities` yanlış → cubePr + bot küp kararı sapar. → Task 5 crawford + sahipli küp pozisyonunda equities doğrular.
- **Bar/dance/terk pozisyonu:** bardaki taş (`bar>0`) veya 0 yasal hamle (dance) `hint`'i boş/çöp yaparsa bot `BotUnavailable`'a düşer. → Task 4 bar-girişli pozisyonda hint üretimini, 0-hamle turunu Task 6 `fill` olarak doğrular.

---

## Dosya Yapısı

- `tavlatv-motor-service/adapter.py` — HTTP sunucu: routing + auth + tek-thread kilit + `/health`. Yalnız taşıma; iş mantığı yok.
- `tavlatv-motor-service/convert.py` — saf fonksiyonlar: structured↔own koordinat, notasyon→steps, steps→sonuç-tahtası imzası.
- `tavlatv-motor-service/contract.py` — motor (`xs`) çıktısını gnubg-şekilli dict'lere çevirir: `analyze_response`, `reviewmatch_response`, `matchluck_response`, `analyzematch_response`.
- `tavlatv-motor-service/tests/` — pytest: `test_convert.py`, `test_analyze.py`, `test_cube.py`, `test_reviewmatch.py`, `test_matchluck.py`, `test_contract_fixtures.py`.
- `tavlatv-motor-service/fixtures/` — gnubg'den yakalanmış referans çıktılar (JSON) + örnek `.mat`.
- `tavlatv-motor-service/capture_fixtures.py` — çalışan gnubg-service'ten korpus `/analyze` çıktılarını JSON'a yakalar (diff kaynağı).
- `tavlatv-motor-service/tavlatv-motor.service` — Forge Daemon/systemd şablonu (gnubg-analysis.service deseni); deploy takip planında kullanılır.
- `tavlatv-motor-service/README.md` — uçlar, env, çalıştırma, sözleşme notları.

Not: motor çekirdeği (`yenimodel/`) ve büyük `.bin/.json` blob'ları bu dizine KOPYALANMAZ; `TAVLATV_MOTOR_PATH` env ile import edilir (prod'da shared provizyon — takip planı).

---

### Task 1: Servis iskeleti — `/health` + auth + motor yükleme

**Files:**
- Create: `tavlatv-motor-service/adapter.py`
- Create: `tavlatv-motor-service/tests/test_adapter_health.py`
- Create: `tavlatv-motor-service/README.md`

**Interfaces:**
- Consumes: env `TAVLATV_MOTOR_PATH` (motor dizini, `sys.path`'e eklenir), `GNUBG_SECRET`, `TAVLATV_MOTOR_PORT` (vars 8110).
- Produces: `make_server(secret: str) -> HTTPServer` ve `Handler` (routing). `_check_auth(headers) -> bool`. Modül düzeyinde `xs` (import edilmiş `tavlatv_server`). `/health` → `{"ok": true, "service": "tavlatv", "version": <str>}` (secret'siz); diğer yollar auth'suz → `401`.

- [ ] **Step 1: Write the failing test**

```python
# health secret'siz 200 + {ok,service}; korumalı yol secret'siz 401; yanlış secret 401.
def test_health_no_secret_ok(client):
    r = client.get("/health")
    assert r.status == 200 and r.json()["ok"] is True and r.json()["service"] == "tavlatv"

def test_protected_requires_secret(client):
    r = client.post("/analyze", json={}, headers={})
    assert r.status == 401

def test_wrong_secret_rejected(client):
    r = client.post("/analyze", json={}, headers={"x-gnubg-secret": "nope"})
    assert r.status == 401

def test_engine_imported(client):
    # motor import edildi: modülde xs mevcut ve analyze çağrılabilir.
    import adapter
    assert hasattr(adapter, "xs") and callable(adapter.xs.analyze)
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd tavlatv-motor-service && TAVLATV_MOTOR_PATH=/path/to/yenimodel pytest tests/test_adapter_health.py -v`
Expected: FAIL (adapter yok / import hatası).

- [ ] **Step 3: Implement `adapter.py`**

`http.server.ThreadingHTTPServer` + `BaseHTTPRequestHandler`. Import: `sys.path.insert(0, os.environ["TAVLATV_MOTOR_PATH"])` sonra `import tavlatv_server as xs`. `_GLOBAL_LOCK = threading.Lock()` (motor çağrıları seri). `/health` kilitsiz anında döner. `do_POST` önce `_check_auth` (sabit-zaman `hmac.compare_digest`), fail → 401. Bilinmeyen yol → 404. `version` = sabit string (ör. `"1.0"`). Test client: stdlib `http.client` veya küçük `conftest.py` fixture (gerçek soket, ephemeral port).

- [ ] **Step 4: Run test to verify it passes**

Run: `pytest tests/test_adapter_health.py -v` → Expected: PASS (4/4).

- [ ] **Step 5: Commit**

```bash
git add tavlatv-motor-service/
git commit -m "feat(tavlatv-motor): adapter skeleton + health + auth"
```

---

### Task 2: Koordinat dönüşümü (structured ↔ own)

**Files:**
- Create: `tavlatv-motor-service/convert.py`
- Create: `tavlatv-motor-service/tests/test_convert.py`

**Interfaces:**
- Consumes: Task 1 `xs`.
- Produces: `structured_to_own(pos: dict) -> tuple[dict, dict]` — gnubg structured dict → `(X, O)` own-numbering; `turn` oyuncusu `X`. `own_turn_sign(pos) -> int`. Ters yön (test için) gerekmez. Döndürülen `X`/`O`: `{point:count}` (1..24) + `25` = bar.

- [ ] **Step 1: Write the failing test**

```python
def test_opening_white_on_roll_win_0526():
    pos = {"points": OPENING_24, "bar": {"white":0,"black":0}, "turn":"white",
           "dice": [], "matchLength": 0}
    X, O = structured_to_own(pos)
    r = xs.analyze(X, O)
    assert abs(r["win"] - 0.526001) < 1e-3   # INTEGRATION.md bit-exact açılış

def test_black_on_roll_is_symmetric():
    # Aynı tahtada turn=black -> motor win'i beyaz-sıradaki ile simetrik olmalı (mirror doğru).
    ...
    assert abs(rb["win"] - 0.526001) < 1e-3

def test_bar_and_hit_positions_map():
    # bar{white:1} ve işaretli noktalar own X/O'ya doğru (adet/sahiplik) taşınır.
    ...
```

- [ ] **Step 2: Run** `pytest tests/test_convert.py -v` → FAIL (convert yok).

- [ ] **Step 3: Implement `structured_to_own` in `convert.py`**

`turn` own `X` olur: sıradaki taşları `points` işaretinden (beyaz `+`, siyah `−`) sahipliğe göre ayır, sıradakinin ev-yönüne göre own nokta numarasına çevir (nokta 1 = sıradakinin bear-off evi). Rakip `O` ayna. Bar: `bar[turn]` → `X[25]`, `bar[opp]` → `O[25]`. `off` kullanılmaz (motor off'u türetir). Yön/işaret eşlemesi `own_to_physical`'ın TERSİ mantıkla (INTEGRATION §5.1–5.2); kesin yön fixture ile (Task 9) çapa.

- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): structured<->own coordinate conversion`

---

### Task 3: Notasyon → steps + sonuç-tahtası imzası

**Files:**
- Modify: `tavlatv-motor-service/convert.py`
- Create: `tavlatv-motor-service/tests/test_steps.py`

**Interfaces:**
- Produces: `move_to_steps(notation: str) -> list[dict]` — `"24/18 18/13"` → `[{"from":24,"to":18},{"from":18,"to":13}]`; `"bar/22"` → `[{"from":"bar","to":22}]`; `"6/off"` → `[{"from":6,"to":"off"}]`; vuruş `*` ara nokta vuruşu olarak işlenir (hedef aynı). `board_signature(pos_own_X, pos_own_O, steps) -> str` — adımları uygulayıp kanonik imza string'i (BotMoveService `boardAfter` muadili).

- [ ] **Step 1: Write the failing test** — parse 4 vaka (`24/18 18/13`, `bar/22`, `6/off`, `24/18*/13`), + iki farklı notasyonun (`24/13` vs `24/18 18/13`) AYNI `board_signature` ürettiği.

- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** — notasyonu `/` ve boşlukla böl, `bar`/`off` özel, `*` strip. `board_signature`: steps'i own tahtaya uygula (vuruş = rakip blot bara), `points|bar|off` imzası.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): move notation->steps + board signature`

---

### Task 4: `/analyze` (zarlı) — hint + steps + played.loss

**Files:**
- Create: `tavlatv-motor-service/contract.py`
- Modify: `tavlatv-motor-service/adapter.py` (route `/analyze`)
- Create: `tavlatv-motor-service/tests/test_analyze.py`

**Interfaces:**
- Consumes: Task 2 `structured_to_own`, Task 3 `move_to_steps`/`board_signature`, `xs.analyze_moves`.
- Produces: `analyze_response(pos: dict) -> dict`. Zarlı (`len(dice)>=2`) dönüş:
  `{"gnubgid": str|None, "result": {"hint": [ {"move":str, "equity":float, "eqdiff":float, "steps":[...], "details": {"probs":[5 kümülatif]}} ... ]}, "played": {"move":str, "loss":float}|None, "diag": {"plies_used":int, "response_ms":int}}`.
  `hint` equity-azalan sıralı; `eqdiff = best.equity − cand.equity (≥0)`. `playedSteps` verildiyse `played`: adayı **board_signature** ile eşle, `loss = best.equity − played.equity` (money) veya **EMG** (match; §Global).

- [ ] **Step 1: Write the failing test**

```python
def test_analyze_diced_shape_and_sort():
    res = analyze_response({**POS, "dice":[6,5], "plies":2})
    h = res["result"]["hint"]
    assert h and all("steps" in c and "move" in c for c in h)
    assert all(h[i]["equity"] >= h[i+1]["equity"] for i in range(len(h)-1))
    assert h[0]["eqdiff"] == 0 and all(c["eqdiff"] >= 0 for c in h)
    assert len(h[0]["details"]["probs"]) == 5

def test_played_loss_money_is_equity_diff():
    res = analyze_response({**POS, "dice":[6,5], "matchLength":0,
                            "playedSteps": SUBOPTIMAL_STEPS})
    assert res["played"]["loss"] > 0

def test_played_loss_match_is_emg_not_raw():
    money = analyze_response({**POS,"dice":[6,5],"matchLength":0,"playedSteps":S})["played"]["loss"]
    match = analyze_response({**POS,"dice":[6,5],"matchLength":7,"score":{"white":0,"black":0},
                              "playedSteps":S})["played"]["loss"]
    assert match != money   # EMG ölçeği farklı

def test_bar_entry_produces_hint():
    res = analyze_response({**BAR_POS, "dice":[6,5]})
    assert res["result"]["hint"]   # bar girişli hamleler üretildi
```

- [ ] **Step 2: Run** `pytest tests/test_analyze.py -v` → FAIL.
- [ ] **Step 3: Implement `analyze_response` (zarlı dal) in `contract.py`** — `structured_to_own` → `xs.analyze_moves(X,O,dice,ply=plies)`; her aday için `move`, `equity`, `eqdiff`, `steps=move_to_steps(move)`, `probs` = motorun kümülatif 5'lisi (win,gammon,bg,opp_gammon,opp_bg sırası — gerekirse yeniden-sırala). `played`: `playedSteps`→imza, adaylarda eşleşeni bul; match ise EMG (`xs` `x_mwc`/`met` ile, `analyze_match` formülü) hesapla. `adapter.py` `/analyze` zar sayısına göre bu dalı çağırır.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): /analyze diced hint+steps+played.loss`

---

### Task 5: `/analyze` (zarsız) — evaluate + cube

**Files:**
- Modify: `tavlatv-motor-service/contract.py`, `tavlatv-motor-service/adapter.py`
- Create: `tavlatv-motor-service/tests/test_cube.py`

**Interfaces:**
- Consumes: `xs.analyze` (cube_decision + probs), Task 2.
- Produces: `analyze_response` zarsız dalı: `{"gnubgid":..., "evaluate":[5 kümülatif], "cube": {"proper": str, "equities": {"noDouble":float, "doubleTake":float, "doublePass":float}}}`. `proper` metni BotMoveService'in beklediği gibi: `double`/`redouble`/`no double`/`too good`/`...pass`/`...take` içermeli. `equities` doubler-perspektifi (AnalysisOrchestrator cubeLoss ile uyumlu).

- [ ] **Step 1: Write the failing test**

```python
def test_diceless_evaluate_len5_cumulative():
    res = analyze_response({**POS, "dice":[]})
    e = res["evaluate"]; assert len(e) == 5 and e[0] >= e[1] >= e[2]

def test_cube_equities_present_and_proper():
    res = analyze_response({**CUBE_POS, "dice":[], "cube":{"value":1,"owner":None}})
    eq = res["cube"]["equities"]
    assert {"noDouble","doubleTake","doublePass"} <= set(eq)
    assert isinstance(res["cube"]["proper"], str) and res["cube"]["proper"]

def test_crawford_no_double():
    res = analyze_response({**CUBE_POS,"dice":[],"matchLength":3,
                            "score":{"white":2,"black":0},"crawford":True})
    assert "double" not in res["cube"]["proper"] or "no" in res["cube"]["proper"].lower()
```

- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement zarsız dal** — `xs.analyze(X,O,cube_value,cube_owner,match_len,score_a,score_b,crawford)`; `evaluate` = kümülatif 5'li; `cube.equities` motorun `cube`/`prices_exact`/`x_mwc` yollarından noDouble/doubleTake/doublePass türet (INTEGRATION §4.1 `cube_decision` + analyze alanları); `proper` = `cube_decision` string'ini gnubg sözlüğüne eşle (`no-double`→"no double", `double-take`→"double, take", `double-pass`→"double, pass", `too-good`→"too good"). `score`/`cube.owner`/`crawford` motora İLET.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): /analyze diceless evaluate+cube`

---

### Task 6: `/reviewmatch` — hamle-hamle log (PR kaynağı)

**Files:**
- Modify: `tavlatv-motor-service/contract.py`, `tavlatv-motor-service/adapter.py`
- Create: `tavlatv-motor-service/tests/test_reviewmatch.py`
- Create: `tavlatv-motor-service/fixtures/sample.mat`

**Interfaces:**
- Consumes: `xs.load_match_file`/`tavlatv_match` (replay → her tur X,O,dice,played), Task 4/5.
- Produces: `reviewmatch_response(mat_text: str, plies: int, progress_key: str|None) -> dict` =
  `{"ok":True, "matchLength":int, "names":[p0,p1], "log":[entry...]}`.
  Checker entry: `{"player":"white|black", "cands":[{"move":str,"equity":float}...], "loss":float, "fill":bool}`.
  Küp entry: `{"player":..., "cube":{"chosen":"double|no-double|take|drop", "equities":{"noDouble","doubleTake","doublePass"}}}`.
  Zorunlu/dance turu `fill:True`. `loss` birimi §Global (match→EMG). Bu, PHP `AnalysisOrchestrator::prFromReviewLog`'un girdisidir.

- [ ] **Step 1: Write the failing test**

```python
def test_reviewmatch_ok_shape():
    res = reviewmatch_response(SAMPLE_MAT, plies=2, progress_key=None)
    assert res["ok"] and res["matchLength"] >= 0 and len(res["names"]) == 2
    assert all("player" in e for e in res["log"])

def test_checker_entries_have_cands_and_loss():
    log = reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    chk = [e for e in log if "cube" not in e and not e.get("fill")]
    assert chk and all(len(e["cands"]) >= 1 and "loss" in e for e in chk)

def test_cube_entries_have_equities():
    log = reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    cubes = [e for e in log if "cube" in e]
    for e in cubes:
        assert {"noDouble","doubleTake","doublePass"} <= set(e["cube"]["equities"])

def test_pr_from_review_matches_expected():
    # PHP prFromReviewLog mantığının Python muadilini (test yardımcı) sabit .mat'te doğrula.
    log = reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    pr = pr_from_review_log(log, "white")   # test helper (PHP formülü birebir)
    assert abs(pr - EXPECTED_WHITE_PR) < 0.5
```

- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement `reviewmatch_response`** — `.mat`→yapı; her turu replay ile `(X,O,dice,played)` üret; checker: `analyze_moves`→`cands`+`loss` (played imzayla); küp turu: zarsız analizden `equities`+`chosen`; tur-sırası dolgu/dance → `fill`. `progress_key` verilirse `/dev/shm/tavla-review/{key}.json`'a `{done,total}` yaz (frontend poll — AnalysisController muadili). Test helper `pr_from_review_log` PHP formülünün birebir Python kopyası (OBVIOUS=0.001, CHK_LOSS_MAX=3, cube çöp-kalkanı).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): /reviewmatch log + PR-from-review parity`

---

### Task 7: `/matchluck` — per-oyuncu şans

**Files:**
- Modify: `tavlatv-motor-service/contract.py`, `tavlatv-motor-service/adapter.py`
- Create: `tavlatv-motor-service/tests/test_matchluck.py`

**Interfaces:**
- Consumes: `xs.luck` (per-tur), `xs.load_match_file`.
- Produces: `matchluck_response(mat_text: str|None, selftest: bool) -> dict` =
  `{"luck": {"names":[p0,p1], "p0": {"mwc_total":float,"emg_total":float,"jokers":int}, "p1": {...}}}`.
  p0=beyaz, p1=siyah; per-tur `xs.luck` **gerçek oyuncuya göre gruplanır** (on-roll ≠ sabit). `selftest=True`/`mat None` → motor örnek maçıyla geçerli yanıt.

- [ ] **Step 1: Write the failing test** — shape (`p0`/`p1` + 3 alan); per-oyuncu gruplama (iki oyuncunun toplamı ≠ tek-akış toplamı sanity); `selftest` yanıtı `p0,p1` içerir.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** — `.mat` replay turlarını gez, her turda `xs.luck(X,O,dice,...)`; tur sahibini (beyaz/siyah) izleyip `emg_total`(equity_luck) ve `mwc_total`(mwc_luck) toplamını, joker sayısını (`classify_luck`→'joker') oyuncuya ekle.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): /matchluck per-player`

---

### Task 8: `/analyzematch` — minimal uyum (otoriter DEĞİL)

**Files:**
- Modify: `tavlatv-motor-service/contract.py`, `tavlatv-motor-service/adapter.py`
- Create: `tavlatv-motor-service/tests/test_analyzematch.py`

**Interfaces:**
- Produces: `analyzematch_response(mat_text: str, plies: int) -> dict` =
  `{"ok":True, "matchLength":int, "names":[p0,p1], "players":[{"name":str},{"name":str}]}`. Üretimde otoriter PR `/reviewmatch`'ten geldiği için `statistics_match` ÜRETİLMEZ (Snowie yolu bypass — §6.2). Bu uç yalnız `AnalysisController::matchAnalysis`'in `ok`+isim beklentisini karşılar; PHP tarafı Snowie'den EMG'ye geçişi TAKİP PLANINDA yapar.

- [ ] **Step 1: Write the failing test** — `ok`, `matchLength`, `names`/`players` isim alanları; `statistics_match` anahtarı YOK (bilinçli).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** — `.mat`'ten maç uzunluğu + isimler. Not docstring: otoriter PR reviewmatch yolundadır.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(tavlatv-motor): /analyzematch minimal (names/len)`

---

### Task 9: gnubg fixture yakalama + diff kapısı

**Files:**
- Create: `tavlatv-motor-service/capture_fixtures.py`
- Create: `tavlatv-motor-service/fixtures/analyze_corpus.json`
- Create: `tavlatv-motor-service/tests/test_contract_fixtures.py`

**Interfaces:**
- Consumes: çalışan gnubg-service (`GNUBG_URL`,`GNUBG_SECRET`) — yalnız capture script; test fixture'tan okur (gnubg'siz çalışır).
- Produces: `capture_fixtures.py` — korpus structured pozisyon listesini gnubg `/analyze`'a gönderip `(pozisyon, gnubg_yaniti)` çiftlerini `analyze_corpus.json`'a yazar. Test: her pozisyonda `analyze_response` vs fixture'ı alan-alan diff (tolerans: equity |Δ|<0.02, hint sıralaması aynı ilk-3, cube equities |Δ|<0.02).

- [ ] **Step 1: Write the failing test** — `analyze_corpus.json`'daki her kayıt için adaptör yanıtı toleransta mı; rapor (N geçti/M saptı, en büyük Δ).
- [ ] **Step 2: Run** → FAIL (fixture/capture yok).
- [ ] **Step 3: Implement** — korpus: açılış + birkaç bilinen pozisyon + (varsa) gerçek `match_moves`'tan türetilmiş structured örnekler. `capture_fixtures.py` gnubg'den yakalar; fixture commit'lenir. Test gnubg'ye GİTMEZ (offline, CI-dostu). Bu, Task 2 koordinat yönünün nihai çapası.
- [ ] **Step 4: Run** → PASS (tolerans içinde).
- [ ] **Step 5: Commit** `test(tavlatv-motor): gnubg fixture diff gate`

---

### Task 10: Servis uçları uçtan-uca + deploy şablonu + README

**Files:**
- Modify: `tavlatv-motor-service/adapter.py` (tüm uçları `contract.py`'ye bağla)
- Create: `tavlatv-motor-service/tavlatv-motor.service`
- Create: `tavlatv-motor-service/tests/test_endpoints_e2e.py`
- Modify: `tavlatv-motor-service/README.md`

**Interfaces:**
- Consumes: Task 4–8 contract fonksiyonları.
- Produces: canlı HTTP: `POST /analyze|/reviewmatch|/analyzematch|/matchluck` auth'lu, JSON in/out; `.service` şablonu (`ExecStart` env: `TAVLATV_MOTOR_PATH`, `GNUBG_SECRET`, `TAVLATV_MOTOR_PORT=8110`; `Restart=always`, `StartLimitIntervalSec=0`).

- [ ] **Step 1: Write the failing test** — gerçek soket: `/analyze` (zarlı+zarsız), `/reviewmatch`, `/matchluck` auth'lu 200 + beklenen anahtarlar; auth'suz 401.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** — `adapter.py` POST gövdesini parse edip ilgili `contract` fonksiyonuna yönlendir, JSON döndür; `/dev/shm` progress dizini güvenli oluştur. `.service` şablonu + README (uçlar, env, "motor dosyalarına dokunma", prod provizyonun takip planda olduğu notu).
- [ ] **Step 4: Run** → PASS; ayrıca `TAVLATV_MOTOR_PATH=... python adapter.py` elle `curl` duman testi (README'de).
- [ ] **Step 5: Commit** `feat(tavlatv-motor): wire endpoints e2e + service template + README`

---

## Takip planları (bu planın DIŞINDA — çekirdek doğrulandıktan sonra ayrı yazılır)

1. **PHP entegrasyon + PR-kaynağı geçişi:** otoriter maç PR'ını `GnubgSnowieService`(Snowie)→`prFromReviewLog`(motor-EMG) kanalına al (config flag arkasında); `matchReview` snowie/luck yollarını adaptöre bağla; `GNUBG_*` env topolojisi (adaptör portları). PHP testleri yeşil.
2. **Shadow diff harness:** aynı maça gnubg+adaptör çağırıp per-karar/PR delta kaydı + admin raporu; cutover kapısı (PR |Δ|<0.5, hamle-uyumu >%99).
3. **Provizyon + deploy:** Forge Daemon + shared blob provizyonu (`provision-tavlatv-motor.sh`, recognition deseni); instance topolojisi (canlı/heavy/background port havuzu); süreç-başı RAM ölçümü.
4. **Kademeli cutover:** env ile shadow→ipucu→bot→PR; her adım shadow kapısından geçer.
5. **Geçmiş backfill:** resumable motor-EMG yeniden-analizi (rating/rütbe yeniden türetme); `careerpr:rebuild`/`*:backfill` deseni.
6. **gnubg söküm:** doğrulama sonrası Forge Daemon'ları + `/opt/gnubg-service` + `GNUBG_*` config temizliği.

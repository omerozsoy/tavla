# Task 10 Report — Wire endpoints e2e + service template + README

## TDD RED → GREEN

**Step 1 (RED):** `test_endpoints_e2e.py` written first. Ran against the existing
adapter (only `/analyze` wired). Results:
- `/reviewmatch`, `/matchluck`, `/analyzematch` → 404 (not wired) → test failures
- diceless `/analyze` → engine crash (ZeroDivisionError on empty board) → RemoteDisconnected
- lock cascades: hanging server thread caused subsequent tests to timeout

**Step 2 (GREEN):** Three issues fixed:
1. `adapter.py` — wired the 3 missing POST routes; wrapped entire dispatch in
   `try/except` so engine errors return 500 instead of crashing the connection.
2. Test position — diceless test used empty board (all-zero) which caused
   `ZeroDivisionError` in `tavlatv_nn.py:489`; replaced with the opening
   position (same as `test_analyze.py`).
3. Client timeout — `/reviewmatch` ply=0 takes ~29s on the first HTTP call
   (ONNX JIT warmup in the HTTP server thread); `_SlowClient` with 60s timeout
   defined in the test file (session client timeout is 5s, unchanged).
4. Engine depth — diced and reviewmatch use `plies=0` in e2e tests (wiring check,
   not depth check; ply=2 takes 10–64s through HTTP, well beyond any CI timeout).

## e2e Test Results

```
tavlatv-motor-service/tests/test_endpoints_e2e.py  12/12 PASSED
Full suite: 98 passed, 2 skipped (pre-existing), 0 failed in 58.57s
```

## Manual curl smoke (adapter started on 8110)

```
GET  /health                → {"ok":true,"service":"tavlatv","version":"1.0"}
POST /analyze (diceless)    → {"evaluate":[0.887,...],"cube":{"proper":"too good",...}}
POST /matchluck selftest    → {"luck":{"p0":{"emg_total":-0.0817,...},"p1":{...}}}
POST /analyzematch          → {"ok":true,"matchLength":1,"names":["Alice","Bob"],...}
POST /analyze (no-auth)     → HTTP 401
```

## Files changed / created

- `tavlatv-motor-service/adapter.py` — wired `/reviewmatch`, `/analyzematch`,
  `/matchluck`; added `try/except` guard returning 500 on engine errors.
- `tavlatv-motor-service/tests/test_endpoints_e2e.py` — new; 12 e2e tests.
- `tavlatv-motor-service/tavlatv-motor.service` — systemd/Forge Daemon template
  mirroring `gnubg-analysis.service`; env `TAVLATV_MOTOR_PATH`, `GNUBG_SECRET`,
  `TAVLATV_MOTOR_PORT=8110`; `Restart=always`, `StartLimitIntervalSec=300`.
- `tavlatv-motor-service/README.md` — full endpoint table, env vars, curl smoke,
  "DO NOT MODIFY engine files" rule, provisioning/deploy follow-on note.

---

## Final-fix wave (whole-branch review pass)

### #1 — IMPORTANT FIX: diced `/analyze` cube dict TypeError

**Bug:** `contract.py` diced branch (~line 236) did `cube = int(pos.get("cube", 1) or 1)`.
Production sends `cube` as `{"value": N, "owner": ...}` → `int({...})` → `TypeError` → HTTP 500.
The diceless branch already handled the dict form but diverged from the diced branch.

**Fix:** Extracted `_cube_value(pos) -> int` helper (tolerates both dict and legacy int).
Both branches now call `_cube_value(pos)` — they cannot drift again.

**RED pre-fix evidence:**
```python
# Before fix, with cube={"value":2,"owner":"white"} and matchLength>0:
# int({"value":2,"owner":"white"}) → TypeError: int() argument must be a string, a
# bytes-like object or a real number, not 'dict'
# → played.loss was unreachable (exception before _emg_loss call)
```

**GREEN post-fix test:** `test_diced_played_loss_cube_dict` in `test_analyze.py` —
passes with `cube={"value":2,"owner":"white"}`, `matchLength=7`, `playedSteps=SUBOPTIMAL_STEPS`.
Asserts `played.loss` is a non-negative float (not None / TypeError).

```
test_analyze.py::test_diced_played_loss_cube_dict PASSED
Full suite: 99 passed, 2 skipped — no regressions
Command: TAVLATV_MOTOR_PATH=C:/Users/Master/Desktop/yenimodel python -m pytest tavlatv-motor-service/tests/ -v
```

### #2 — Minor: diceless cube fallback simplified

Replaced verbose `cube.get("value", pos.get("cube", 1))` inline with `_cube_value(pos)` from #1.

### #3 — Comment only: Crawford TODO in `reviewmatch_response`

Added `# TODO(faz-2): derive Crawford from match length + game_scores (already parsed) — §6.2 makes reviewmatch authoritative for cube PR` after the `crawford = False` line (~contract.py:503).

### #4 — Comment only: service secret `EnvironmentFile` note

Added comment above `Environment=GNUBG_SECRET=...` in `tavlatv-motor.service` noting that real provisioning should source from `EnvironmentFile=` rather than an inline committed value.

## Concerns / known ceilings

- `_GLOBAL_LOCK` serialises all engine calls (by design for single-process safety).
  Throughput ceiling is one request at a time — pool of instances (port per worker)
  is the production pattern, same as gnubg-service.
- `plies=0` in e2e tests: wiring is verified, depth parity covered by
  `test_reviewmatch.py` (ply=2, PR=31.64 fixture).
- Windows ONNX JIT warmup on first call: ~29s delay on the first `/reviewmatch`
  per process. In production (Linux, pre-warmed venv) this will be much faster.
  The 60s `_SlowClient` timeout is a test harness workaround for local Windows dev.

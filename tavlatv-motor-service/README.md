# tavlatv-motor-service

HTTP adapter wrapping TavlaTVMotor backgammon engine behind auth + a global engine lock.

## Run locally

```bash
TAVLATV_MOTOR_PATH=/path/to/yenimodel GNUBG_SECRET=mysecret python adapter.py
```

Default port: `8110` (override with `TAVLATV_MOTOR_PORT`).

Curl smoke example:

```bash
# liveness (no auth)
curl http://127.0.0.1:8110/health

# diceless analyze
curl -s -X POST http://127.0.0.1:8110/analyze \
  -H "x-gnubg-secret: mysecret" -H "Content-Type: application/json" \
  -d '{"points":[0,0,0,0,0,5,0,3,0,0,0,0,-5,0,-3,0,0,-5,0,0,0,0,0,2],
       "bar":{"white":0,"black":0},"turn":"white","matchLength":0,
       "score":{"white":0,"black":0},"cube":{"value":1}}'

# reviewmatch (passes mat + optional plies, progressKey)
curl -s -X POST http://127.0.0.1:8110/reviewmatch \
  -H "x-gnubg-secret: mysecret" -H "Content-Type: application/json" \
  -d '{"mat":"<mat-text>","plies":2}'

# matchluck selftest
curl -s -X POST http://127.0.0.1:8110/matchluck \
  -H "x-gnubg-secret: mysecret" -H "Content-Type: application/json" \
  -d '{"selftest":true}'

# analyzematch (names + matchLength only; full PR is on /reviewmatch)
curl -s -X POST http://127.0.0.1:8110/analyzematch \
  -H "x-gnubg-secret: mysecret" -H "Content-Type: application/json" \
  -d '{"mat":"<mat-text>"}'
```

## Endpoints

| Method | Path | Auth | Body | Response keys |
|--------|------|------|------|---------------|
| GET | `/health` | none | — | `ok`, `service`, `version` |
| POST | `/analyze` | required | position JSON (see contract.py) | diced: `result.hint`, `played`; diceless: `evaluate`, `cube` |
| POST | `/reviewmatch` | required | `{mat, plies?, progressKey?}` | `ok`, `log`, `matchLength`, `names` |
| POST | `/matchluck` | required | `{mat?, selftest?}` | `luck.p0`, `luck.p1`, `luck.names` |
| POST | `/analyzematch` | required | `{mat, plies?}` | `ok`, `names`, `players`, `matchLength` |

## Auth

All paths except `/health` require header `x-gnubg-secret: <GNUBG_SECRET>`.
Missing or wrong secret → HTTP 401.

## Env vars

| Var | Default | Description |
|-----|---------|-------------|
| `GNUBG_SECRET` | (required) | Shared secret with PHP backend |
| `TAVLATV_MOTOR_PATH` | (required) | Directory containing `tavlatv_server.py` and engine modules |
| `TAVLATV_MOTOR_PORT` | `8110` | Listening port |

## Engine files — DO NOT MODIFY

Files under `TAVLATV_MOTOR_PATH` (`tavlatv_server.py`, `tavlatv_engine.py`,
`tavlatv_nn.py`, `tavlatv_match.py`, `met.py`, `engine.py`, etc.) are
**upstream engine artefacts**. Treat them as read-only binaries — changes
break determinism and invalidate PR parity tests.

## Test

```bash
TAVLATV_MOTOR_PATH=/path/to/yenimodel python -m pytest tavlatv-motor-service/tests/ -v
```

## Production provisioning & deploy

`tavlatv-motor.service` is a **template** — real provisioning (shared blob
setup, venv, numpy/onnxruntime, Forge Daemon registration) and PHP
`GnuBgClient` cutover are follow-on plans (see `task-10-brief.md §Takip planları`).

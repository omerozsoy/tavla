# tavlatv-motor-service

HTTP adapter for TavlaTVMotor backgammon engine.

## Run

```bash
TAVLATV_MOTOR_PATH=/path/to/yenimodel GNUBG_SECRET=mysecret python adapter.py
```

Default port: `8110` (override with `TAVLATV_MOTOR_PORT`).

## Endpoints

| Method | Path | Auth | Description |
|--------|------|------|-------------|
| GET | `/health` | none | liveness check |
| POST | `/analyze` | required | (task 4+) |

## Auth

All paths except `/health` require header `x-gnubg-secret: <GNUBG_SECRET>`.
Missing or wrong secret → HTTP 401.

## Test

```bash
TAVLATV_MOTOR_PATH=/path/to/yenimodel GNUBG_SECRET=test-secret \
  python -m pytest tavlatv-motor-service/tests/test_adapter_health.py -v
```

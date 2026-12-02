#!/bin/bash
set -e
OUT=$(EMIT_ONLY=1 MOTOR_FG_N=2 MOTOR_BG_N=3 MOTOR_HEAVY_N=1 MOTOR_BASE=8200 \
      GNUBG_SECRET_OVERRIDE=testsecret bash deploy/provision-tavlatv-motor.sh)
# 6 program blogu, portlar 8200-8205
[ "$(echo "$OUT" | grep -c '^\[program:tavlatv-motor-')" = "6" ] || { echo FAIL blok sayisi; exit 1; }
echo "$OUT" | grep -q '\[program:tavlatv-motor-8205\]' || { echo FAIL port 8205; exit 1; }
echo "$OUT" | grep -q 'TAVLATV_MOTOR_PORT="8200"' || { echo FAIL port env; exit 1; }
echo "$OUT" | grep -q 'PYTHONIOENCODING="utf-8"' || { echo FAIL pyio; exit 1; }
# All 6 ports must appear in the group line (8200-8205); check comma count = 5
PROG_LINE=$(echo "$OUT" | grep '^programs=')
[ "$(echo "$PROG_LINE" | tr ',' '\n' | wc -l)" = "6" ] || { echo "FAIL group comma count (expected 5 commas)"; exit 1; }
for port in 8200 8201 8202 8203 8204 8205; do
  echo "$PROG_LINE" | grep -q "tavlatv-motor-$port" || { echo "FAIL group missing port $port"; exit 1; }
done
# fail-closed: bozuk secret
if EMIT_ONLY=1 MOTOR_FG_N=1 MOTOR_BG_N=0 MOTOR_HEAVY_N=0 GNUBG_SECRET_OVERRIDE='bad%secret' bash deploy/provision-tavlatv-motor.sh 2>/dev/null; then
  echo FAIL bozuk secret kabul edildi; exit 1; fi
echo PASS

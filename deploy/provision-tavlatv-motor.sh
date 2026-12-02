#!/bin/bash
# =============================================================================
# TavlaTVMotor adapter daemon — Faz-2 provizyon (idempotent, INERT).
# Recognition/video deseni: motor shared/ dizininde yasar (git-DISI), recognition
# venv'i (numpy) yeniden kullanir, supervisor ile 127.0.0.1:8200'de koşar.
# PHP/gnubg/nginx'e DOKUNMAZ. "Yayina alma" AYRI PHP cutover planidir (Faz-3).
#
# Calistirma (sunucuda, forge olarak):
#   bash provision-tavlatv-motor.sh
# Opsiyonel env:
#   ENGINE_TGZ=/tmp/tvmotor_engine.tgz   -> engine cekirdegini (yenimodel) ac
#   SERVICE_SRC=/path/to/tavlatv-motor-service -> adapter 3 dosyasini kopyala
#
# NOT (git-DISI parcalar, bir-kerelik ship):
#  * Engine cekirdegi (tavlatv_*.py, engine.py, met.py, rcp_avx.py + .bin/.json)
#    Desktop/yenimodel'den gelir, GIT'TE DEGIL. INTEGRATION.md §3 gerekli set.
#    met.py tasinabilirlik yamali olmali (XG .met yoksa bundled eXtremeGammon.met'e
#    dus + encoding='latin-1') ve eXtremeGammon.met engine/ icine konmali.
#  * rcp_avx.py Windows-only (AVX JIT) -> Linux'ta numpy 1/x fallback (~1e-4, kabul;
#    verify_engine net0 bit-exact kontrolu bu yuzden FAIL eder, digerleri PASS).
# =============================================================================
set -euo pipefail
BASE=/home/tavla/tavlatv.com/shared/tavlatv-motor
ENVF=/home/tavla/tavlatv.com/current/backend/.env
VENV=/home/tavla/tavlatv.com/shared/recognition/venv/bin/python
HERE="$(cd "$(dirname "$0")" && pwd)"

# EMIT_ONLY: conf'u STDOUT'a yazip cik — sudo/supervisorctl/dosya islemleri YOK.
# Steps 1-4 (dizin/engine/venv) atlanir; cikti sadece supervisor conf metni.
if [ -z "${EMIT_ONLY:-}" ]; then

echo "[1/6] dizinler"
sudo -n -u tavla mkdir -p "$BASE/engine" "$BASE/service"

echo "[2/6] engine (opsiyonel tarball)"
if [ -n "${ENGINE_TGZ:-}" ]; then
  sudo -n -u tavla tar -xzf "$ENGINE_TGZ" -C "$BASE/engine"
  echo "   engine tarball acildi: $ENGINE_TGZ"
else
  echo "   ENGINE_TGZ verilmedi -> mevcut $BASE/engine kullanilir"
fi

echo "[2b/6] engine-overrides overlay (repo -> engine, blob'dan SONRA)"
# engine-overrides/ repo'nun kanonik yamalaridir (fast=True + top_k move-filter).
# Engine tarball Desktop'tan gelir; override'lar HER ZAMAN ustune yazilir ki
# reprovision fast/top_k'yi geri almasin (idempotent).
if [ -n "${SERVICE_SRC:-}" ] && [ -d "$SERVICE_SRC/engine-overrides" ]; then
  for f in tavlatv_search.py tavlatv_server.py; do
    sudo -n -u tavla cp "$SERVICE_SRC/engine-overrides/$f" "$BASE/engine/$f"
  done
  echo "   engine-overrides overlay OK (fast=True + top_k)"
else
  echo "   engine-overrides atlandi (SERVICE_SRC yok)"
fi

echo "[3/6] adapter service dosyalari (opsiyonel)"
if [ -n "${SERVICE_SRC:-}" ]; then
  for f in adapter.py convert.py contract.py; do
    sudo -n -u tavla cp "$SERVICE_SRC/$f" "$BASE/service/$f"
  done
  echo "   adapter 3 dosya kopyalandi"
else
  echo "   SERVICE_SRC verilmedi -> mevcut $BASE/service kullanilir"
fi

echo "[4/6] venv numpy"
if ! "$VENV" -c 'import numpy' >/dev/null 2>&1; then
  HOME=/home/tavla uv pip install --python "$VENV" numpy
fi
echo "   numpy OK"

fi # end: !EMIT_ONLY

echo "[5/6] supervisor conf (N-instance 3-havuz)"
# --- secret al ---
# EMIT_ONLY modunda GNUBG_SECRET_OVERRIDE test kancasi; normalde .env'den.
if [ -n "${EMIT_ONLY:-}" ] && [ -z "${GNUBG_SECRET_OVERRIDE:-}" ]; then
  echo "ERR: EMIT_ONLY=1 requires GNUBG_SECRET_OVERRIDE" >&2
  exit 1
fi
if [ -n "${EMIT_ONLY:-}" ] && [ -n "${GNUBG_SECRET_OVERRIDE:-}" ]; then
  SECRET="$GNUBG_SECRET_OVERRIDE"
else
  SECRET=$(sudo -n grep '^GNUBG_SECRET=' "$ENVF" | head -1 | cut -d= -f2-)
  SECRET="${SECRET%\"}"; SECRET="${SECRET#\"}"; SECRET="${SECRET%\'}"; SECRET="${SECRET#\'}"
fi
[ -n "$SECRET" ] || { echo "ERR: GNUBG_SECRET bos" >&2; exit 1; }
# supervisor environment= degeri % (string-format) ve " (deger-sonu) ile BOZULUR -> fail-closed.
case "$SECRET" in *%*|*\"*) echo "ERR: GNUBG_SECRET % veya \" iceriyor -> supervisor environment= bozulur" >&2; exit 1;; esac

# --- port listesi ---
MOTOR_BASE="${MOTOR_BASE:-8200}"
MOTOR_FG_N="${MOTOR_FG_N:-4}"
MOTOR_BG_N="${MOTOR_BG_N:-12}"
MOTOR_HEAVY_N="${MOTOR_HEAVY_N:-8}"
TOTAL=$(( MOTOR_FG_N + MOTOR_BG_N + MOTOR_HEAVY_N ))
[ "$TOTAL" -gt 0 ] || { echo "ERR: toplam instance sayisi 0" >&2; exit 1; }

# --- conf uret (her port icin bir program blogu) ---
_gen_conf() {
  local programs=""
  local port block
  for (( i=0; i<TOTAL; i++ )); do
    port=$(( MOTOR_BASE + i ))
    programs="${programs:+$programs,}tavlatv-motor-$port"
  done

  printf '[group:tavlatv-motor]\nprograms=%s\n' "$programs"

  for (( i=0; i<TOTAL; i++ )); do
    port=$(( MOTOR_BASE + i ))
    printf '\n[program:tavlatv-motor-%d]\n' "$port"
    printf 'command=/home/tavla/tavlatv.com/shared/recognition/venv/bin/python /home/tavla/tavlatv.com/shared/tavlatv-motor/service/adapter.py\n'
    printf 'directory=/home/tavla/tavlatv.com/shared/tavlatv-motor/service\n'
    # LITERAL secret substitution: awk ENVIRON (safe vs & | \ / special chars)
    printf 'environment=TAVLATV_MOTOR_PATH="/home/tavla/tavlatv.com/shared/tavlatv-motor/engine",GNUBG_SECRET="__GNUBG_SECRET__",TAVLATV_MOTOR_PORT="%d",PYTHONIOENCODING="utf-8"\n' "$port" \
      | S="$SECRET" awk '{p="__GNUBG_SECRET__"; i=index($0,p); if(i>0){print substr($0,1,i-1) ENVIRON["S"] substr($0,i+length(p))} else print}'
    printf 'user=tavla\nautostart=true\nautorestart=true\nstartsecs=3\nstartretries=20\n'
    printf 'stopsignal=TERM\nstopwaitsecs=15\nredirect_stderr=true\n'
    printf 'stdout_logfile=/var/log/supervisor/tavlatv-motor-%d.log\n' "$port"
    printf 'stdout_logfile_maxbytes=10MB\nstdout_logfile_backups=2\n'
  done
}

if [ -n "${EMIT_ONLY:-}" ]; then
  _gen_conf
  exit 0
fi

TMPCONF=$(mktemp); chmod 600 "$TMPCONF"
_gen_conf > "$TMPCONF"
sudo -n cp "$TMPCONF" /etc/supervisor/conf.d/tavlatv-motor.conf
sudo -n chmod 600 /etc/supervisor/conf.d/tavlatv-motor.conf
rm -f "$TMPCONF"

echo "[6/6] supervisor reread/update/restart + health"
sudo -n supervisorctl reread
sudo -n supervisorctl update
sudo -n supervisorctl restart 'tavlatv-motor:*' 2>/dev/null || sudo -n supervisorctl start 'tavlatv-motor:*'
sleep 3
sudo -n supervisorctl status 'tavlatv-motor:*'
echo -n "health: "; curl -s "http://127.0.0.1:${MOTOR_BASE}/health"; echo
echo "DONE (INERT: gnubg/PHP/site degismedi)"

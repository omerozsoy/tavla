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
CONF_SRC="$HERE/tavlatv-motor.conf"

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

echo "[5/6] supervisor conf (secret .env'den, chmod 600)"
[ -f "$CONF_SRC" ] || { echo "ERR: conf sablonu yok: $CONF_SRC"; exit 1; }
SECRET=$(sudo -n grep '^GNUBG_SECRET=' "$ENVF" | head -1 | cut -d= -f2-)
SECRET="${SECRET%\"}"; SECRET="${SECRET#\"}"; SECRET="${SECRET%\'}"; SECRET="${SECRET#\'}"
[ -n "$SECRET" ] || { echo "ERR: GNUBG_SECRET bos"; exit 1; }
# supervisor environment= degeri % (string-format) ve " (deger-sonu) ile BOZULUR -> fail-closed.
case "$SECRET" in *%*|*\"*) echo "ERR: GNUBG_SECRET % veya \" iceriyor -> supervisor environment= bozulur"; exit 1;; esac
TMPCONF=$(mktemp); chmod 600 "$TMPCONF"   # secret yazilmadan ONCE 600 (temp pencere kapali)
# LITERAL, ozel-karakter-guvenli substitution (& | \ / dahil): awk ENVIRON (-v escape ETMEZ)
# + index/substr (sed delimiter + gsub '&' sihri YOK). Secret rotasyonunda sessiz-bozulma onlenir.
S="$SECRET" awk '{p="__GNUBG_SECRET__"; i=index($0,p); if(i>0){print substr($0,1,i-1) ENVIRON["S"] substr($0,i+length(p))} else print}' "$CONF_SRC" > "$TMPCONF"
sudo -n cp "$TMPCONF" /etc/supervisor/conf.d/tavlatv-motor.conf
sudo -n chmod 600 /etc/supervisor/conf.d/tavlatv-motor.conf
rm -f "$TMPCONF"

echo "[6/6] supervisor reread/update/restart + health"
sudo -n supervisorctl reread
sudo -n supervisorctl update
sudo -n supervisorctl restart 'tavlatv-motor:*' 2>/dev/null || sudo -n supervisorctl start 'tavlatv-motor:*'
sleep 3
sudo -n supervisorctl status 'tavlatv-motor:*'
echo -n "health: "; curl -s http://127.0.0.1:8200/health; echo
echo "DONE (INERT: gnubg/PHP/site degismedi)"

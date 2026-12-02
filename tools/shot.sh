#!/bin/bash
# Headless screenshot helper (Chrome runs single-process in this environment).
set -u
URL="${1:-http://127.0.0.1:18080/plugins/tanknas/#/dashboard}"
OUT="${2:-/tmp/tanknas-shot.png}"
W="${3:-1440}"
H="${4:-1000}"
BUDGET="${5:-9000}"
timeout -s KILL 90 google-chrome --headless=new --single-process --no-sandbox --disable-gpu \
  --disable-dev-shm-usage --hide-scrollbars --force-device-scale-factor=1 \
  --window-size="${W},${H}" --virtual-time-budget="${BUDGET}" \
  --screenshot="${OUT}" "${URL}" >/tmp/tanknas-chrome.log 2>&1
rc=$?
if [ -f "${OUT}" ]; then echo "shot ${OUT} $(stat -c%s "${OUT}") bytes rc=${rc}"; else echo "FAILED rc=${rc}"; tail -5 /tmp/tanknas-chrome.log; fi

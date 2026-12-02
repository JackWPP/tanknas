#!/bin/bash
# Deploy the TankNAS plugin to the NAS and verify it is being served.
# Usage: tools/deploy.sh
set -euo pipefail
cd "$(dirname "$0")/.."

FLASH=/boot/config/plugins/tanknas
R="python3 tools/remote.py"

echo "== uploading app"
$R putdir plugin/app "$FLASH/app" >/dev/null
echo "== uploading scripts"
$R putdir plugin/scripts "$FLASH/scripts" >/dev/null
echo "== uploading campus code (per-file, preserves accounts.json/config.json)"
$R put plugin/campus/srun.py "$FLASH/campus/srun.py" >/dev/null
$R put plugin/campus/buct_auth.py "$FLASH/campus/buct_auth.py" >/dev/null
$R put plugin/campus/accounts.example.json "$FLASH/campus/accounts.example.json" >/dev/null
echo "== uploading plg / cron / config"
$R put plugin/tanknas.plg /boot/config/plugins/tanknas.plg >/dev/null
$R put plugin/tanknas.cron "$FLASH/tanknas.cron" >/dev/null
$R put plugin/config.default.json /tmp/tanknas-config-default.json >/dev/null
$R put tools/deploy_remote.sh /tmp/tanknas-deploy.sh >/dev/null

echo "== running remote deploy"
$R exec "bash /tmp/tanknas-deploy.sh" --timeout 120

echo
echo "LAN: http://192.168.31.99/TankNAS"

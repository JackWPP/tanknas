#!/bin/bash
# Upload the pinned Tailscale binaries to the NAS, install them and start the daemon.
set -euo pipefail
cd "$(dirname "$0")/.."
VERSION=1.102.2

if [ ! -f "vendor/ts/tailscale_${VERSION}_amd64/tailscaled" ]; then
  tools/fetch_tailscale.sh
fi

R="python3 tools/remote.py"
$R exec "mkdir -p /boot/config/plugins/tanknas/tailscale" >/dev/null
$R put "vendor/ts/tailscale_${VERSION}_amd64/tailscaled" /boot/config/plugins/tanknas/tailscale/tailscaled
$R put "vendor/ts/tailscale_${VERSION}_amd64/tailscale" /boot/config/plugins/tanknas/tailscale/tailscale

$R exec "set -e
install -m 0755 /boot/config/plugins/tanknas/tailscale/tailscaled /usr/local/sbin/tailscaled
install -m 0755 /boot/config/plugins/tanknas/tailscale/tailscale /usr/local/sbin/tailscale
CFG=/boot/config/plugins/tanknas/config.json
jq '.tailscale.enabled=true | .tailscale.hostname=(.tailscale.hostname // \"tanknas\")' \"\$CFG\" > /tmp/tncfg.json
mv /tmp/tncfg.json \"\$CFG\"
chmod 600 \"\$CFG\"
bash /boot/config/plugins/tanknas/scripts/tailscale-watch.sh || true
sleep 4
/usr/local/sbin/tailscale --socket=/var/run/tailscale/tailscaled.sock status 2>&1 | head -6
" --timeout 120

echo
echo "如果需要登录，打开控制台 → 系统 → 远程访问，或执行："
echo "  ssh root@192.168.31.99 /usr/local/sbin/tailscale --socket=/var/run/tailscale/tailscaled.sock up --hostname=tanknas --accept-dns=false --netfilter-mode=off"

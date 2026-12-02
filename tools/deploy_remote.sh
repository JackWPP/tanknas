#!/bin/bash
# Executed on the NAS by tools/deploy.sh (uploaded to /tmp).
set -u
FLASH=/boot/config/plugins/tanknas
PLG=/boot/config/plugins/tanknas.plg
mkdir -p "$FLASH/cache" "$FLASH/tailscale/state" /var/log/tanknas
mkdir -p /var/tmp/tanknas/jobs /var/tmp/tanknas/thumbs /var/tmp/tanknas/zips /var/tmp/tanknas/uploads /var/tmp/tanknas/logs
if [ ! -f "$FLASH/config.json" ]; then
  cp /tmp/tanknas-config-default.json "$FLASH/config.json"
fi
chmod 600 "$FLASH/config.json" 2>/dev/null || true
rm -f /boot/config/plugins-error/tanknas.plg 2>/dev/null

if [ ! -e /var/log/plugins/tanknas.plg ]; then
  echo "=== plugin install ==="
  /usr/local/sbin/plugin install "$PLG" || true
fi

# Make sure the webGui symlink exists even if plugin install refused (dev loop).
if [ ! -e /usr/local/emhttp/plugins/tanknas ]; then
  ln -sfn "$FLASH/app" /usr/local/emhttp/plugins/tanknas
fi

echo "=== start.sh ==="
/bin/bash "$FLASH/scripts/start.sh" || true

# Pick up new PHP daemon code after an in-place upgrade.
/bin/bash "$FLASH/scripts/devices-watch.sh" restart 2>/dev/null || true
/bin/bash "$FLASH/scripts/vnc-gateway.sh" restart 2>/dev/null || true

echo "=== verify ==="
readlink -f /usr/local/emhttp/plugins/tanknas
readlink /var/log/plugins/tanknas.plg 2>/dev/null || echo "no /var/log/plugins symlink"
php -r 'var_dump(simplexml_load_file("/boot/config/plugins/tanknas.plg")!==false);' 2>/dev/null | tail -1
curl -s -o /dev/null -w 'index=%{http_code} ' http://127.0.0.1/plugins/tanknas/
curl -s -o /dev/null -w 'api=%{http_code} ' http://127.0.0.1/plugins/tanknas/api.php
curl -s -o /dev/null -w 'page=%{http_code}\n' http://127.0.0.1/TankNAS
curl -s http://127.0.0.1/plugins/tanknas/api.php?action=bootstrap | head -c 500
echo
echo "=== crontab ==="
grep -n tanknas /etc/cron.d/root 2>/dev/null || echo "cron not registered yet"

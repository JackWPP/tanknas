#!/bin/bash
# Periodic guard: DNS sanity, temporary file cleanup, tailscale watchdog.
set -u
LOG=/var/log/tanknas/guard.log
TS=/usr/local/sbin/tailscale
SOCK=/var/run/tailscale/tailscaled.sock

# --- download center cleanup policy (keep in sync with app config.json) ----
# The app (lib/downloads.php) reads downloads.ttl_hours / downloads.max_gb from
# config.json; guard.sh must use the same values, otherwise raising the TTL in
# Settings would still get cached ZIPs deleted by this */10 sweep.
DL_TTL_H=24
DL_MAX_GB=20
THUMB_CAP_MB=500
MEDIA_CAP_GB=20
TN_CFG=/boot/config/plugins/tanknas/config.json
if [ -r "$TN_CFG" ] && command -v jq >/dev/null 2>&1; then
  _v=$(jq -r '.downloads.ttl_hours // empty' "$TN_CFG" 2>/dev/null)
  case "$_v" in
    ''|*[!0-9]*) ;;
    *) if [ "$_v" -ge 1 ] && [ "$_v" -le 168 ]; then DL_TTL_H=$_v; fi ;;
  esac
  _v=$(jq -r '.downloads.max_gb // empty' "$TN_CFG" 2>/dev/null)
  case "$_v" in
    ''|*[!0-9]*) ;;
    *) if [ "$_v" -ge 1 ] && [ "$_v" -le 200 ]; then DL_MAX_GB=$_v; fi ;;
  esac
  _v=$(jq -r '.files.thumb_cache_mb // empty' "$TN_CFG" 2>/dev/null)
  case "$_v" in
    ''|*[!0-9]*) ;;
    *) if [ "$_v" -ge 50 ] && [ "$_v" -le 4096 ]; then THUMB_CAP_MB=$_v; fi ;;
  esac
  _v=$(jq -r '.media.cache_cap_gb // empty' "$TN_CFG" 2>/dev/null)
  case "$_v" in
    ''|*[!0-9]*) ;;
    *) if [ "$_v" -ge 1 ] && [ "$_v" -le 200 ]; then MEDIA_CAP_GB=$_v; fi ;;
  esac
fi
DL_TTL_MIN=$((DL_TTL_H * 60))
DL_MAX_MB=$((DL_MAX_GB * 1024))
MEDIA_CAP_MB=$((MEDIA_CAP_GB * 1024))

# --- DNS guard -------------------------------------------------------------
# Unraid regenerates /etc/resolv.conf from DHCP; this NAS gets no nameserver,
# which breaks tailscale/plugin updates/containers. Restore a sane resolver.
if ! grep -qE '^[[:space:]]*nameserver[[:space:]]+[0-9a-fA-F:.]+' /etc/resolv.conf 2>/dev/null; then
  {
    echo "# TankNAS DNS guard $(date '+%F %T')"
    echo "nameserver 192.168.31.1"
    echo "nameserver 223.5.5.5"
    echo "options timeout:2 attempts:2"
  } > /etc/resolv.conf
  logger -t tanknas "DNS guard: restored /etc/resolv.conf"
  echo "$(date '+%F %T') dns restored" >> "$LOG"
fi

# --- temp cleanup ----------------------------------------------------------
find /var/tmp/tanknas/uploads -mindepth 1 -maxdepth 1 -type d -mmin +360 -exec rm -rf {} + 2>/dev/null
find /var/tmp/tanknas/jobs -type f -mmin +1440 -delete 2>/dev/null
find /var/tmp/tanknas/logs -type f -mmin +1440 -delete 2>/dev/null
# promote queued heavy jobs into free slots (safety net for lost wakeups)
/usr/bin/php -d auto_prepend_file= /boot/config/plugins/tanknas/app/jobs/dispatch.php >/dev/null 2>&1

# --- media thumbnail cache cap --------------------------------------------
for CACHE in /mnt/cache/.tanknas-media /var/tmp/tanknas/media; do
  [ -d "$CACHE/thumbs" ] || continue
  USED=$(du -sm "$CACHE/thumbs" 2>/dev/null | awk '{print $1}')
  if [ "${USED:-0}" -gt "$MEDIA_CAP_MB" ]; then
    find "$CACHE/thumbs" -type f -printf '%T@ %p\n' 2>/dev/null | sort -n | head -n 5000 | cut -d' ' -f2- | xargs -r rm -f
    logger -t tanknas "media cache trimmed (${USED} MB > ${MEDIA_CAP_GB} GB)"
  fi
  find "$CACHE/tmp" -type f -mmin +120 -delete 2>/dev/null
done
find /var/tmp/tanknas/dircache -type f -mmin +60 -delete 2>/dev/null
find /mnt/cache/.tanknas-media/cache/dircache -type f -mmin +10080 -delete 2>/dev/null
find /var/tmp/tanknas/cache -type f -mmin +120 -delete 2>/dev/null

# ZIP downloads on SSD (fallback tmpfs): TTL / size cap come from config.json
# downloads.* (Settings → 下载中心), so raising the TTL in the UI is honoured.
for ZD in /mnt/cache/.tanknas-media/zips /var/tmp/tanknas/zips; do
  [ -d "$ZD" ] || continue
  find "$ZD" -type f -name '*.zip' -mmin "+$DL_TTL_MIN" -delete 2>/dev/null
  # cancel/delete 与 worker 收尾竞态偶尔留下 *.zip.*.part，兜底清掉 2 小时前的残片
  find "$ZD" -type f -name '*.part' -mmin +120 -delete 2>/dev/null
  ZIP_MB=$(du -sm "$ZD" 2>/dev/null | awk '{print $1}')
  if [ "${ZIP_MB:-0}" -gt "$DL_MAX_MB" ]; then
    find "$ZD" -type f -name '*.zip' -printf '%T@ %p\n' 2>/dev/null | sort -n | head -n 200 | cut -d' ' -f2- | xargs -r rm -f
    logger -t tanknas "zip cache trimmed (${ZIP_MB} MB > ${DL_MAX_GB} GB)"
  fi
done


# --- tailscale watchdog ----------------------------------------------------
if [ -x "$TS" ]; then
  STATE=""
  [ -S "$SOCK" ] && STATE=$("$TS" --socket="$SOCK" status --json 2>/dev/null | jq -r '.BackendState // empty' 2>/dev/null)
  if [ -z "$STATE" ]; then
    logger -t tanknas "tailscale watchdog: daemon not answering, restarting"
    pkill -x tailscaled 2>/dev/null
    nohup /bin/bash /boot/config/plugins/tanknas/scripts/tailscale-watch.sh >>/var/log/tanknas/tailscale.log 2>&1 &
  else
    /bin/bash /boot/config/plugins/tanknas/scripts/tailscale-net.sh >/dev/null 2>&1
  fi
fi

# --- LAN device watcher / VNC gateway --------------------------------------
if [ -f /boot/config/plugins/tanknas/scripts/devices-watch.sh ]; then
  /bin/bash /boot/config/plugins/tanknas/scripts/devices-watch.sh status >/dev/null 2>&1 \
    || /bin/bash /boot/config/plugins/tanknas/scripts/devices-watch.sh start >>"$LOG" 2>&1
fi
if [ -f /boot/config/plugins/tanknas/scripts/vnc-gateway.sh ]; then
  /bin/bash /boot/config/plugins/tanknas/scripts/vnc-gateway.sh status >/dev/null 2>&1 \
    || /bin/bash /boot/config/plugins/tanknas/scripts/vnc-gateway.sh start >>"$LOG" 2>&1
fi

# --- campus Srun auth monitor keepalive -------------------------------------
if [ -f /boot/config/plugins/tanknas/campus/config.json ] && command -v jq >/dev/null 2>&1 \
   && [ "$(jq -r '.enabled // false' /boot/config/plugins/tanknas/campus/config.json 2>/dev/null)" = "true" ]; then
  /bin/bash /boot/config/plugins/tanknas/scripts/campus-watch.sh status >/dev/null 2>&1 \
    || /bin/bash /boot/config/plugins/tanknas/scripts/campus-watch.sh start >>"$LOG" 2>&1
fi

# --- self-heal storage/service mounts after boot ----------------------------
# At boot emhttp can deadlock scanning share xattrs before shfs is up; docker
# and libvirt loop-mounts also depend on /mnt/user. Re-assert them once array is
# STARTED so a reboot self-heals without manual console intervention.
if grep -q 'mdState="STARTED"' /var/local/emhttp/var.ini 2>/dev/null; then
  if ! mountpoint /mnt/user >/dev/null 2>&1; then
    /usr/local/bin/shfs /mnt/user -disks 7 -o default_permissions,allow_other,noatime -o remember=330 >/dev/null 2>&1
    logger -t tanknas "self-heal: mounted shfs /mnt/user"
  fi
  if [ -f /mnt/user/system/docker/docker.img ] && ! mountpoint /var/lib/docker >/dev/null 2>&1; then
    mount -o loop,noatime /mnt/user/system/docker/docker.img /var/lib/docker 2>/dev/null
    /etc/rc.d/rc.docker start >/dev/null 2>&1
    logger -t tanknas "self-heal: docker img mounted + started"
  fi
  if [ -f /mnt/user/system/libvirt/libvirt.img ] && ! mountpoint /etc/libvirt >/dev/null 2>&1; then
    mount -o loop /mnt/user/system/libvirt/libvirt.img /etc/libvirt 2>/dev/null
    /etc/rc.d/rc.libvirt start >/dev/null 2>&1
    logger -t tanknas "self-heal: libvirt img mounted + started"
  fi
fi

# --- keep plugin cron registered (boot runs start.sh before the plugin symlink) ---
if [ -L /var/log/plugins/tanknas.plg ] && ! crontab -l 2>/dev/null | grep -q 'tanknas/scripts/guard.sh'; then
  /usr/local/sbin/update_cron >/dev/null 2>&1
fi

# --- thumbnail cache cap (config files.thumb_cache_mb, default 500 MB) ------
THUMBS=/var/tmp/tanknas/thumbs
if [ -d "$THUMBS" ]; then
  USED=$(du -sm "$THUMBS" 2>/dev/null | awk '{print $1}')
  if [ "${USED:-0}" -gt "$THUMB_CAP_MB" ]; then
    find "$THUMBS" -type f -printf '%T@ %p\n' 2>/dev/null | sort -n | head -n 400 | cut -d' ' -f2- | xargs -r rm -f
  fi
fi

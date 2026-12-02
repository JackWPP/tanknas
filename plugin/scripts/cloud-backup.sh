#!/bin/bash
# TankNAS cloud backup: NAS -> OpenList (WebDAV) -> 百度网盘 / 夸克网盘.
# Config: /boot/config/plugins/tanknas/cloud-backup.conf (bash syntax).
# Runs from cron; safe to run by hand. Never deletes anything on the remote.
set -u
FLASH=/boot/config/plugins/tanknas
CONF="$FLASH/cloud-backup.conf"
RCLONE=${RCLONE:-/usr/local/bin/rclone}
RCLONE_CONFIG=${RCLONE_CONFIG:-$FLASH/rclone.conf}
export RCLONE_CONFIG
LOG=/var/log/tanknas/cloud-backup.log
STATUS=/var/log/tanknas/cloud-backup.status.json
LOCK=/var/run/tanknas-cloud-backup.lock
NOTIFY="$FLASH/cloud-backup.notify.json"
NOTIFY_BIN=/usr/local/emhttp/webGui/scripts/notify

mkdir -p /var/log/tanknas

# ---- config ---------------------------------------------------------------
ENABLED=0
REMOTE="openlist:baidu/照片备份"
TRANSFERS=4
CHECKERS=8
BWLIMIT=""
INCLUDE="jpg jpeg png heic heif dng nef cr2 arw raf tif tiff bmp webp"
SOURCES=()
if [ -f "$CONF" ]; then . "$CONF"; fi
CONF_ENABLED=$ENABLED

# Manual run from the console forces a run even when auto backup is disabled.
if [ "${TN_CLOUD_FORCE:-0}" = "1" ]; then ENABLED=1; fi

log() { echo "$(date '+%F %T') $*" >>"$LOG"; }

# JSON-escape a string for printf interpolation (paths may contain " or \).
json_esc() { local s=$1; s=${s//\\/\\\\}; s=${s//\"/\\\"}; printf '%s' "$s"; }

status() { # status <ok> <message> [current]
  local ok=$1 msg=$2 cur=${3:-}
  printf '{"ts":"%s","ok":%s,"message":"%s","current":"%s","remote":"%s","enabled":%s}\n' \
    "$(date '+%FT%T%z')" "$ok" "$(json_esc "$msg")" "$(json_esc "$cur")" "$(json_esc "$REMOTE")" "${CONF_ENABLED:-$ENABLED}" >"$STATUS"
}

# ---- failure alerting (dedup: only on ok->fail transition or once / 24h) ----
# State lives on flash so it survives reboot (/var/log is tmpfs).
_notify_field() { # _notify_field <key>
  if command -v jq >/dev/null 2>&1 && [ -f "$NOTIFY" ]; then
    jq -r ".$1" "$NOTIFY" 2>/dev/null
  fi
}
notify_failure() { # notify_failure <message>
  local msg=$1 prev_ok last now
  now=$(date +%s)
  prev_ok=$(_notify_field ok)
  last=$(_notify_field last_notify)
  case "$last" in ''|null|*[!0-9]*) last=0 ;; esac
  if [ "$prev_ok" != "false" ] || [ $((now - last)) -ge 86400 ]; then
    "$NOTIFY_BIN" -e "TankNAS 云备份" -s "云备份失败" \
      -d "$msg（远端 $REMOTE，详见 /var/log/tanknas/cloud-backup.log）" -i warning add >/dev/null 2>&1
    printf '{"ok":false,"last_notify":%s}\n' "$now" >"$NOTIFY"
    log "notify: failure alert sent ($msg)"
  fi
}
notify_success() {
  local prev_ok
  prev_ok=$(_notify_field ok)
  if [ "$prev_ok" = "false" ]; then
    "$NOTIFY_BIN" -e "TankNAS 云备份" -s "云备份已恢复" \
      -d "上次失败的备份已成功完成（远端 $REMOTE）" -i normal add >/dev/null 2>&1
    log "notify: recovery alert sent"
  fi
  printf '{"ok":true,"last_notify":0}\n' >"$NOTIFY"
}

# rotate log at ~10MB
if [ -f "$LOG" ] && [ "$(wc -c <"$LOG")" -gt 10485760 ]; then
  mv -f "$LOG" "$LOG.1"
fi

if [ "$ENABLED" != "1" ]; then
  log "disabled (ENABLED=$ENABLED), nothing to do"
  status false "disabled"
  exit 0
fi
if [ ! -x "$RCLONE" ]; then
  log "rclone missing at $RCLONE"
  status false "rclone missing"
  notify_failure "rclone 不存在（$RCLONE）"
  exit 1
fi
if [ ${#SOURCES[@]} -eq 0 ]; then
  log "no SOURCES configured in $CONF"
  status false "no sources"
  notify_failure "未配置备份源 SOURCES"
  exit 1
fi

# single instance
exec 9>"$LOCK"
if ! flock -n 9; then
  log "another run is in progress, skipping"
  exit 0
fi

REMOTE_ROOT=${REMOTE%%/*}   # e.g. openlist:baidu/照片备份 -> openlist:baidu
if ! "$RCLONE" lsd "$REMOTE_ROOT" >/dev/null 2>&1; then
  log "remote not reachable: $REMOTE_ROOT (OpenList 里还没绑定网盘存储?)"
  status false "remote not ready: $REMOTE_ROOT"
  notify_failure "远端不可达 $REMOTE_ROOT（OpenList 里还没绑定网盘存储?）"
  exit 0
fi

INC_ARGS=()
for ext in $INCLUDE; do INC_ARGS+=(--include "*.$ext"); done

log "=== backup start: $REMOTE (${#SOURCES[@]} sources, transfers=$TRANSFERS) ==="
status true "running" ""
rc_all=0
for src in "${SOURCES[@]}"; do
  if [ ! -d "$src" ]; then
    log "skip missing source: $src"
    continue
  fi
  name=$(basename "$src")
  dest="$REMOTE/$name"
  log "--- $src -> $dest"
  status true "running" "$src"
  "$RCLONE" copy "$src" "$dest" \
    "${INC_ARGS[@]}" \
    --min-size 1B \
    --transfers "$TRANSFERS" \
    --checkers "$CHECKERS" \
    ${BWLIMIT:+--bwlimit "$BWLIMIT"} \
    --retries 3 --low-level-retries 10 --timeout 5m --contimeout 1m \
    --create-empty-src-dirs \
    --log-file "$LOG" --log-level INFO \
    --stats 10m --stats-one-line \
    >>"$LOG" 2>&1
  rc=$?
  if [ $rc -ne 0 ]; then rc_all=$rc; log "source failed rc=$rc: $src"; fi
done
log "=== backup done (rc=$rc_all) ==="
if [ $rc_all -eq 0 ]; then
  status true "done"
  notify_success
else
  status false "finished with errors (rc=$rc_all)"
  notify_failure "备份完成但有错误（rc=$rc_all）"
fi
exit $rc_all
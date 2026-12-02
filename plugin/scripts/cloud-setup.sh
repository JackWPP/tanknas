#!/bin/bash
# TankNAS cloud gateway bootstrap: OpenList container + rclone client + config.
# Idempotent; called from start.sh (boot / plugin update) and by hand.
set -u
FLASH=/boot/config/plugins/tanknas
DATA=/mnt/user/appdata/openlist
ENVF="$FLASH/openlist.env"
CONF="$FLASH/rclone.conf"
IMAGE=${OPENLIST_IMAGE:-openlistteam/openlist:latest}
NAME=${OPENLIST_NAME:-openlist}
LOG=/var/log/tanknas/cloud-setup.log

mkdir -p /var/log/tanknas
log() { echo "$(date '+%F %T') $*" >>"$LOG"; }

# ---- rclone binary (kept xz-compressed on flash; /boot cannot exec) -------
if [ ! -x /usr/local/bin/rclone ] && [ -s "$FLASH/bin/rclone.tar.xz" ]; then
  if xz -dc "$FLASH/bin/rclone.tar.xz" >/usr/local/bin/rclone 2>/dev/null; then
    chmod 755 /usr/local/bin/rclone
    log "rclone installed: $(/usr/local/bin/rclone version 2>/dev/null | head -1)"
  else
    rm -f /usr/local/bin/rclone
    log "rclone extract failed"
  fi
fi

# ---- admin password for OpenList (generated once, kept on flash 0600) -----
if [ ! -s "$ENVF" ]; then
  umask 077
  PW=$(openssl rand -hex 12 2>/dev/null || tr -dc 'a-zA-Z0-9' </dev/urandom | head -c 24)
  printf 'OPENLIST_ADMIN_PASSWORD=%s\n' "$PW" >"$ENVF"
  chmod 600 "$ENVF"
  log "generated OpenList admin password (see $ENVF)"
fi
. "$ENVF"

# ---- container -----------------------------------------------------------
if ! docker inspect "$NAME" >/dev/null 2>&1; then
  mkdir -p "$DATA"
  chown -R 99:100 "$DATA" 2>/dev/null
  log "creating container $NAME"
  docker run -d --name "$NAME" --restart unless-stopped --user 99:100 \
    -p 5244:5244 -e UMASK=022 \
    -e OPENLIST_ADMIN_PASSWORD="$OPENLIST_ADMIN_PASSWORD" \
    -v "$DATA":/opt/openlist/data \
    "$IMAGE" >>"$LOG" 2>&1
elif ! docker ps --format '{{.Names}}' | grep -qx "$NAME"; then
  log "starting container $NAME"
  docker start "$NAME" >>"$LOG" 2>&1
fi

# OpenList 4.x only creates the admin user from OPENLIST_ADMIN_PASSWORD on the
# first start of an empty data dir; if the dir predates that, fix it up.
for _ in 1 2 3 4 5 6; do
  curl -s -o /dev/null -m 3 http://127.0.0.1:5244/ && break
  sleep 2
done

# WebDAV PUT/MKCOL require the "webdav manage" permission bit; the shipped
# admin permission (0x71FF) lacks it, so rclone uploads get 403.
if command -v sqlite3 >/dev/null 2>&1 && [ -f "$DATA/data.db" ]; then
  PERM=$(sqlite3 "file:$DATA/data.db?mode=ro" \
    "select permission from x_users where username='admin';" 2>/dev/null)
  if [ -n "${PERM:-}" ] && [ "$PERM" -lt 32767 ] 2>/dev/null; then
    log "raising admin permission $PERM -> 32767"
    docker stop "$NAME" >/dev/null 2>&1
    sleep 1
    sqlite3 "$DATA/data.db" "update x_users set permission=32767 where username='admin';" 2>>"$LOG"
    docker start "$NAME" >/dev/null 2>&1
    for _ in 1 2 3 4 5 6; do
      curl -s -o /dev/null -m 3 http://127.0.0.1:5244/ && break
      sleep 2
    done
  fi
fi

# ---- rclone remote pointing at the local WebDAV endpoint -----------------
if [ ! -s "$CONF" ] && [ -x /usr/local/bin/rclone ]; then
  OBSCURED=$(/usr/local/bin/rclone obscure "$OPENLIST_ADMIN_PASSWORD")
  umask 077
  cat >"$CONF" <<EOF
[openlist]
type = webdav
url = http://127.0.0.1:5244/dav
vendor = other
user = admin
pass = $OBSCURED
EOF
  chmod 600 "$CONF"
  log "wrote $CONF"
fi

log "cloud-setup done"

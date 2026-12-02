#!/bin/bash
# Start tailscaled when enabled, and kick off the interactive login if needed.
# Safe to run repeatedly.
set -u
FLASH=/boot/config/plugins/tanknas
CFG=$FLASH/config.json
TS=/usr/local/sbin/tailscale
TSD=/usr/local/sbin/tailscaled
SOCK=/var/run/tailscale/tailscaled.sock
LOG=/var/log/tanknas/tailscale.log
mkdir -p /var/run/tailscale /var/log/tanknas "$FLASH/tailscale/state"

cfg() { jq -r "$1 // empty" "$CFG" 2>/dev/null; }
enabled=$(cfg '.tailscale.enabled')
[ "$enabled" = "true" ] || exit 0
# Manual "断开连接" sets a runtime flag; it is cleared on connect or reboot.
[ -f /var/tmp/tanknas/tailscale-disabled ] && exit 0
hostname=$(cfg '.tailscale.hostname'); hostname=${hostname:-tanknas}
authkey=$(cfg '.tailscale.authkey')

[ -f "$TSD" ] || [ -f "$FLASH/tailscale/tailscaled" ] || exit 0
[ -x "$TSD" ] || install -m 0755 "$FLASH/tailscale/tailscaled" "$TSD" 2>/dev/null
[ -x "$TS" ] || install -m 0755 "$FLASH/tailscale/tailscale" "$TS" 2>/dev/null

# Wait for a working resolver / route (max 2 minutes), but do not die if it never comes.
for _ in $(seq 1 60); do
  if getent hosts controlplane.tailscale.com >/dev/null 2>&1; then break; fi
  sleep 2
done

if ! pgrep -x tailscaled >/dev/null 2>&1; then
  echo "$(date '+%F %T') starting tailscaled" >> "$LOG"
  rm -f "$SOCK"
  nohup "$TSD" --state="$FLASH/tailscale/state/tailscaled.state" \
    --socket="$SOCK" --port=41641 >> "$LOG" 2>&1 &
  for _ in $(seq 1 30); do [ -S "$SOCK" ] && break; sleep 1; done
fi

[ -S "$SOCK" ] || { echo "$(date '+%F %T') tailscaled socket missing" >> "$LOG"; exit 1; }

state=""
for _ in $(seq 1 15); do
  state=$("$TS" --socket="$SOCK" status --json 2>/dev/null | jq -r '.BackendState // empty' 2>/dev/null)
  [ "$state" = "Running" ] && break
  sleep 1
done
echo "$(date '+%F %T') tailscale state=$state" >> "$LOG"

case "$state" in
  Running)
    rm -f /var/tmp/tanknas/tailscale-up.pid
    /bin/bash "$FLASH/scripts/tailscale-net.sh" >/dev/null 2>&1
    ;;
  NeedsLogin|Stopped|NoState)
    if [ -n "$authkey" ] && [ "$authkey" != "null" ]; then
      "$TS" --socket="$SOCK" up --authkey="$authkey" --hostname="$hostname" --accept-dns=false --netfilter-mode=off >> "$LOG" 2>&1
    else
      UPPID=/var/tmp/tanknas/tailscale-up.pid
      if [ -f "$UPPID" ] && kill -0 "$(cat "$UPPID" 2>/dev/null)" 2>/dev/null; then
        :
      else
        nohup "$TS" --socket="$SOCK" up --hostname="$hostname" --accept-dns=false --netfilter-mode=off \
          > /var/tmp/tanknas/tailscale-up.log 2>&1 &
        echo $! > "$UPPID"
      fi
    fi
    ;;
esac

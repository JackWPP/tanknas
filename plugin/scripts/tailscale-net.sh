#!/bin/bash
# Expose the Unraid webGUI to the tailnet without touching nginx.
# DNAT keeps the original 100.x source address, so Unraid's auth_request still
# applies (a plain localhost proxy would bypass it).
set -u
LAN_IP=192.168.31.99
SOCK=/var/run/tailscale/tailscaled.sock
TS=/usr/local/sbin/tailscale
LOG=/var/log/tanknas/tailscale-net.log

[ -x "$TS" ] || exit 0
[ -S "$SOCK" ] || exit 0
state=$("$TS" --socket="$SOCK" status --json 2>/dev/null | jq -r '.BackendState // empty' 2>/dev/null)
[ "$state" = "Running" ] || exit 0
ip link show tailscale0 >/dev/null 2>&1 || exit 0

for port in 80 443; do
  if ! iptables -t nat -C PREROUTING -i tailscale0 -p tcp --dport "$port" -j DNAT --to-destination "${LAN_IP}:${port}" 2>/dev/null; then
    iptables -t nat -A PREROUTING -i tailscale0 -p tcp --dport "$port" -j DNAT --to-destination "${LAN_IP}:${port}" >>"$LOG" 2>&1 \
      && echo "$(date '+%F %T') added DNAT :$port -> ${LAN_IP}:$port" >>"$LOG"
  fi
done

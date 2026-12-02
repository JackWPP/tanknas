#!/bin/bash
# Start/stop the TankNAS LAN device watcher (pings, status, auto-wake).
set -u
FLASH=/boot/config/plugins/tanknas
APP=$FLASH/app
PIDFILE=/var/run/tanknas-devices.pid
LOG=/var/log/tanknas/devices-watch.log
PHP=$(command -v php 2>/dev/null || true)

ENABLED=$(jq -r '.devices.enabled // true' "$FLASH/config.json" 2>/dev/null || true)
[ -z "$ENABLED" ] && ENABLED=true

alive() {
  local pid
  pid=$(cat "$PIDFILE" 2>/dev/null || true)
  [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null
}

start() {
  if [ "$ENABLED" != "true" ]; then
    echo "device watcher disabled"
    return 0
  fi
  if alive; then
    echo "device watcher already running (pid $(cat "$PIDFILE"))"
    return 0
  fi
  rm -f "$PIDFILE"
  if [ -z "$PHP" ] || [ ! -f "$APP/devices-watch.php" ]; then
    echo "device watcher missing php or devices-watch.php"
    return 1
  fi
  mkdir -p /var/log/tanknas /var/tmp/tanknas/devices
  nohup "$PHP" "$APP/devices-watch.php" >>"$LOG" 2>&1 &
  echo $! >"$PIDFILE"
  sleep 0.5
  if alive; then
    echo "device watcher started (pid $(cat "$PIDFILE"))"
    return 0
  fi
  echo "device watcher failed to start"
  tail -n 8 "$LOG" 2>/dev/null || true
  return 1
}

stop() {
  local pid
  pid=$(cat "$PIDFILE" 2>/dev/null || true)
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    kill "$pid" 2>/dev/null || true
    for _ in 1 2 3 4 5 6; do
      kill -0 "$pid" 2>/dev/null || break
      sleep 0.3
    done
    kill -9 "$pid" 2>/dev/null || true
  fi
  pkill -f 'tanknas/app/devices-watch.php' 2>/dev/null || true
  rm -f "$PIDFILE"
  echo "device watcher stopped"
  return 0
}

status() {
  if [ "$ENABLED" != "true" ]; then
    echo "device watcher disabled"
    return 0
  fi
  if alive; then
    echo "device watcher running (pid $(cat "$PIDFILE"))"
    return 0
  fi
  echo "device watcher stopped"
  return 1
}

case "${1:-start}" in
  start) start ;;
  stop) stop ;;
  restart) stop; start ;;
  status) status ;;
  *) echo "usage: $0 {start|stop|restart|status}"; exit 2 ;;
esac

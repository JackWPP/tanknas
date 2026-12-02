#!/bin/bash
# TankNAS campus auth watcher: start/stop/status the Srun monitor daemon.
# Credentials + runtime config live on flash; monitor log on tmpfs (no flash wear).
set -u
FLASH=/boot/config/plugins/tanknas
PY=/usr/local/python/bin/python3
APP="$FLASH/campus/buct_auth.py"
LOGDIR=/var/log/tanknas/campus
PIDFILE=/var/run/tanknas-campus.pid
CONF="$FLASH/campus/config.json"
mkdir -p "$LOGDIR"

running() {
  [ -f "$PIDFILE" ] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null
}

start() {
  if running; then echo "already running (pid $(cat "$PIDFILE"))"; return 0; fi
  if [ ! -x "$PY" ]; then echo "python missing at $PY"; return 1; fi
  if [ ! -f "$APP" ]; then echo "campus app missing: $APP"; return 1; fi
  SRUN_DATA_DIR="$LOGDIR" SRUN_ACCOUNTS="$FLASH/campus/accounts.json" SRUN_RUNTIME_CONFIG="$CONF" \
    nohup "$PY" "$APP" monitor >>"$LOGDIR/watch.log" 2>&1 &
  echo $! > "$PIDFILE"
  echo "campus monitor started (pid $(cat "$PIDFILE"))"
}

stop() {
  if [ -f "$PIDFILE" ]; then kill "$(cat "$PIDFILE")" 2>/dev/null; rm -f "$PIDFILE"; fi
  pkill -f "campus/buct_auth.py monitor" 2>/dev/null
  echo "campus monitor stopped"
}

status() {
  if running; then echo "running (pid $(cat "$PIDFILE"))"; return 0; else echo "stopped"; return 1; fi
}

case "${1:-status}" in
  start) start ;;
  stop) stop ;;
  restart) stop; start ;;
  status) status ;;
  *) echo "usage: $0 {start|stop|restart|status}"; exit 2 ;;
esac
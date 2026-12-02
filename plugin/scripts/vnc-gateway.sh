#!/bin/bash
# Start/stop the TankNAS VNC WebSocket gateway.
# It binds 127.0.0.1 and is exposed through Unraid's stock /wsproxy/<port>/.
set -u
FLASH=/boot/config/plugins/tanknas
APP=$FLASH/app
PIDFILE=/var/run/tanknas-vnc.pid
LOG=/var/log/tanknas/vnc-gateway.log
PHP=$(command -v php 2>/dev/null || true)

PORT=$(jq -r '.devices.vnc.port // 6080' "$FLASH/config.json" 2>/dev/null || true)
[ -z "$PORT" ] && PORT=6080
ENABLED=$(jq -r '.devices.vnc.enabled // true' "$FLASH/config.json" 2>/dev/null || true)
[ -z "$ENABLED" ] && ENABLED=true

alive() {
  local pid
  pid=$(cat "$PIDFILE" 2>/dev/null || true)
  [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null
}

listening() {
  timeout 2 bash -c "exec 3<>/dev/tcp/127.0.0.1/$PORT" 2>/dev/null
}

start() {
  if [ "$ENABLED" != "true" ]; then
    echo "vnc gateway disabled"
    return 0
  fi
  if alive && listening; then
    echo "vnc gateway already running (pid $(cat "$PIDFILE"), port $PORT)"
    return 0
  fi
  if alive && ! listening; then
    echo "vnc gateway process exists but is not listening; restarting"
    stop
  fi
  rm -f "$PIDFILE"
  if [ -z "$PHP" ] || [ ! -f "$APP/vnc-gateway.php" ]; then
    echo "vnc gateway missing php or vnc-gateway.php"
    return 1
  fi
  mkdir -p /var/log/tanknas
  nohup "$PHP" "$APP/vnc-gateway.php" --port="$PORT" --bind=127.0.0.1 >>"$LOG" 2>&1 &
  echo $! >"$PIDFILE"
  sleep 0.6
  if alive && listening; then
    echo "vnc gateway started (pid $(cat "$PIDFILE"), port $PORT)"
    return 0
  fi
  echo "vnc gateway failed to start on port $PORT"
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
  pkill -f 'tanknas/app/vnc-gateway.php' 2>/dev/null || true
  rm -f "$PIDFILE"
  echo "vnc gateway stopped"
  return 0
}

status() {
  if [ "$ENABLED" != "true" ]; then
    echo "vnc gateway disabled"
    return 0
  fi
  if alive && listening; then
    echo "vnc gateway running (pid $(cat "$PIDFILE"), port $PORT)"
    return 0
  fi
  echo "vnc gateway stopped"
  return 1
}

case "${1:-start}" in
  start) start ;;
  stop) stop ;;
  restart) stop; start ;;
  status) status ;;
  *) echo "usage: $0 {start|stop|restart|status}"; exit 2 ;;
esac

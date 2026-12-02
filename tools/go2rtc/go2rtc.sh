#!/bin/bash
# ---------------------------------------------------------------------------
# go2rtc @ NAS —— 只管 P2P 取流，不做转码
#
#   go2rtc.sh start     安装并启动
#   go2rtc.sh stop      停止
#   go2rtc.sh status    状态
#   go2rtc.sh ensure    巡检（守护循环用：挂了就拉起来）
#
# 两个原因决定它必须这么装：
#   1. 闪存是 fmask=0177 挂载的，文件一律 0600 且 chmod 无效 —— 二进制必须
#      复制到 tmpfs 才可执行（和 Tailscale 的做法一致）
#   2. go2rtc 会通过 API 回写配置，所以工作副本放 /var/lib（tmpfs），
#      闪存上的那份只作只读母版，避免频繁写闪存
# ---------------------------------------------------------------------------
set -u

FLASH=/boot/config/plugins/go2rtc
BIN=/usr/local/sbin/go2rtc
RUN=/var/lib/go2rtc
CONF=$RUN/go2rtc.yaml
PIDF=/var/run/go2rtc.pid
LOG=/var/log/go2rtc.log
API=http://127.0.0.1:1984/api

log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >>"$LOG" 2>/dev/null; }

install_bin() {
  [ -f "$FLASH/go2rtc" ] || { log "缺少二进制 $FLASH/go2rtc"; return 1; }
  if [ ! -x "$BIN" ] || ! cmp -s "$FLASH/go2rtc" "$BIN"; then
    cp -f "$FLASH/go2rtc" "$BIN" || return 1
    chmod 755 "$BIN"
    log "installed binary -> $BIN"
  fi
  return 0
}

install_conf() {
  mkdir -p "$RUN" || return 1
  if [ ! -f "$CONF" ]; then
    cp -f "$FLASH/go2rtc.yaml" "$CONF" || return 1
    chmod 600 "$CONF"
    log "installed config -> $CONF"
  fi
  return 0
}

alive() {
  curl -s -m 2 -o /dev/null "$API" 2>/dev/null
}

do_start() {
  install_bin || return 1
  install_conf || return 1
  if alive; then
    log "already running"
    return 0
  fi
  nohup "$BIN" -config "$CONF" >>"$LOG" 2>&1 &
  echo $! >"$PIDF"
  # 等它把 RTSP/API 端口拉起来
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    sleep 0.5
    alive && { log "started pid=$(cat "$PIDF")"; return 0; }
  done
  log "start failed (api not responding)"
  return 1
}

do_stop() {
  local p=""
  [ -f "$PIDF" ] && p=$(cat "$PIDF" 2>/dev/null)
  if [ -n "${p:-}" ] && kill -0 "$p" 2>/dev/null; then
    kill "$p" 2>/dev/null
    for _ in 1 2 3 4 5 6; do sleep 0.5; kill -0 "$p" 2>/dev/null || break; done
  fi
  rm -f "$PIDF"
  log "stopped"
  return 0
}

do_status() {
  if alive; then
    echo "go2rtc: 运行中  pid=$(cat "$PIDF" 2>/dev/null || echo '?')"
    curl -s -m 3 "$API/streams" 2>/dev/null | tr ',' '\n' | grep -o '"cam_[^"]*"' | tr -d '"' | sort -u | sed 's/^/  stream: /'
  else
    echo "go2rtc: 未运行"
    return 1
  fi
}

do_ensure() {
  if alive; then return 0; fi
  log "not alive, restarting"
  do_start
}

case "${1:-status}" in
  start)   do_start ;;
  stop)    do_stop ;;
  restart) do_stop; sleep 1; do_start ;;
  status)  do_status ;;
  ensure)  do_ensure ;;
  *) echo "usage: $0 {start|stop|restart|status|ensure}" >&2; exit 2 ;;
esac

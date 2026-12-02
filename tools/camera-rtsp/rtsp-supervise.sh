#!/bin/bash
# ---------------------------------------------------------------------------
# RTSP 录制总控：按需拉起每路录制进程 + 每天 04:10 跑保留策略。
# 由 boot-hook.sh 在开机时调用；重复调用不会起重复进程。
# ---------------------------------------------------------------------------
set -u
BASE=/boot/config/plugins/camera-pool
# 流源：go2rtc 现在跑在 NAS 本机
RTSP_BASE=${RTSP_BASE:-rtsp://127.0.0.1:8554}
RUNDIR=/var/run/camera-rtsp
mkdir -p "$RUNDIR"

start_one() {
  local cam=$1
  local pidf="$RUNDIR/$cam.pid"
  if [ -f "$pidf" ]; then
    local old
    old=$(cat "$pidf" 2>/dev/null)
    if [ -n "${old:-}" ] && kill -0 "$old" 2>/dev/null; then
      return 0   # 已在跑
    fi
  fi
  nohup bash "$BASE/rtsp-rec.sh" "$cam" >/dev/null 2>&1 &
  echo $! >"$pidf"
}

# 每台摄像机录两条：
#   <cam>      1080p H.264 代理 —— 浏览器秒开
#   <cam>_raw  原始 HEVC 母版 —— 全画质，CPU≈0
for cam in ${RTSP_CAMS:-cam_039c01 cam_079ac1}; do
  # 只录原始 HEVC 母版：全画质、CPU≈0、体积最小。
  # -tag:v hvc1 是给 Safari/QuickTime 用的，hev1 它们不认。
  rawpid="$RUNDIR/${cam}_raw.pid"
  if [ -f "$rawpid" ] && kill -0 "$(cat "$rawpid" 2>/dev/null)" 2>/dev/null; then
    :
  else
    RTSP_TAG=hvc1 RTSP_ACODEC=none nohup bash "$BASE/rtsp-rec.sh" "${cam}_raw" \
      "${RTSP_BASE}/${cam}" "/mnt/camera/rtsp_${cam}_raw" >/dev/null 2>&1 &
    echo $! >"$rawpid"
  fi
done

# 保留策略：每天 04:10 跑一次
if [ ! -f "$RUNDIR/retention.pid" ] || ! kill -0 "$(cat "$RUNDIR/retention.pid" 2>/dev/null)" 2>/dev/null; then
  nohup bash -c '
    while :; do
      now=$(date +%s); next=$(date -d "tomorrow 04:10" +%s)
      sleep $(( next - now ))
      bash /boot/config/plugins/camera-pool/rtsp-retention.sh
    done' >/dev/null 2>&1 &
  echo $! >"$RUNDIR/retention.pid"
fi

exit 0

#!/bin/bash
# ---------------------------------------------------------------------------
# 从 go2rtc 拉流，按固定时长分段写入监控池。
#
# 用法：rtsp-rec.sh <流名> [RTSP 地址] [输出目录]
#   rtsp-rec.sh cam_039c01_raw rtsp://...:8554/cam_039c01 /mnt/camera/rtsp_cam_039c01_raw
#
# 环境变量：
#   RTSP_SEG     分段秒数，默认 600
#   RTSP_TAG     视频 tag，HEVC 用 hvc1（Safari/QuickTime 只认这个）
#   RTSP_ACODEC  音频编码，默认 copy；摄像头原音是 Opus，MP4 里多数播放器不认，
#                要给 Safari 播就设 aac
#   RTSP_FFMPEG  ffmpeg 路径
#
# 设计要点：
#   视频 -c:v copy  不转码，NAS 侧 CPU 占用≈0，画质零损失
#   分段 600 秒     文件名是 14 位时间戳，控制台扫描器自动识别成一路摄像头
#   死循环+重连      断流/源站重启后自动恢复
# ---------------------------------------------------------------------------
set -u

CAM=${1:?用法: rtsp-rec.sh <流名> [RTSP 地址] [输出目录]}
URL=${2:-rtsp://192.168.31.197:8554/${CAM}_opt}
OUT=${3:-/mnt/camera/rtsp_${CAM}}
SEG=${RTSP_SEG:-600}
TAG=${RTSP_TAG:-}
ACODEC=${RTSP_ACODEC:-copy}
FF=${RTSP_FFMPEG:-/usr/local/sbin/ffmpeg}
LOG=/var/log/camera-rtsp.log

log() { printf '%s [%s] %s\n' "$(date '+%F %T')" "$CAM" "$*" >>"$LOG" 2>/dev/null; }

VOPTS=(-c:v copy)
[ -n "$TAG" ] && VOPTS+=(-tag:v "$TAG")

# 音频默认不录：摄像头原始音轨是 Opus，转 AAC 会写出损坏的 MP4 头
# （症状：Invalid sample size / Non-monotonic DTS，文件在部分播放器上整条拒播）。
# 需要音频时设 RTSP_ACODEC=copy，但要接受兼容性风险。
if [ "$ACODEC" = "none" ]; then
  AOPTS=(-an)
elif [ "$ACODEC" = "copy" ]; then
  AOPTS=(-c:a copy)
else
  AOPTS=(-c:a "$ACODEC" -b:a 64k)
fi

mkdir -p "$OUT" || exit 1
log "start -> $URL  seg=${SEG}s tag=${TAG:-none} audio=$ACODEC out=$OUT"

while :; do
  "$FF" -nostdin -hide_banner -loglevel warning \
    -rtsp_transport tcp -timeout 15000000 \
    -i "$URL" \
    "${VOPTS[@]}" "${AOPTS[@]}" \
    -f segment -segment_time "$SEG" -reset_timestamps 1 \
    -segment_atclocktime 1 -strftime 1 \
    "$OUT/%Y%m%d%H%M%S.mp4" 2>>"$LOG"
  rc=$?
  log "exit rc=$rc，10 秒后重连"
  sleep 10
done

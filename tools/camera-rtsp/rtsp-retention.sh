#!/bin/bash
# ---------------------------------------------------------------------------
# RTSP 录像保留策略
#
# 三道闸，从轻到重：
#   1. 按天数：超过 RTSP_KEEP_DAYS 天（默认 30）的删掉
#   2. 按预算：rtsp_* 总体积超过 RTSP_BUDGET_GB（默认 500）时，从最旧的开始删
#   3. 按磁盘：池子使用率 > 92% 时按最旧删到 85%
#
# 为什么用「预算」而不是把池子缩到 500G：
#   缩容需要卸载文件系统再 resize，一旦失败代价很大（2026-11-11 就出过一次事故）。
#   保留 2T 物理容量、按 500G 预算滚动删除，效果一样但没有文件系统操作风险；
#   以后想放宽只改一个数字，不用再扩容。
# ---------------------------------------------------------------------------
set -u
KEEP=${RTSP_KEEP_DAYS:-30}
BUDGET_GB=${RTSP_BUDGET_GB:-500}
LOG=/var/log/camera-rtsp.log
log() { printf '%s [retention] %s\n' "$(date '+%F %T')" "$*" >>"$LOG" 2>/dev/null; }

GLOB=/mnt/camera/rtsp_*
NEWEST_GUARD=${RTSP_NEWEST_GUARD:-120}   # 最近 N 秒内还在写的文件不删

# 只列可删的（跳过正在写入的）
list_deletable() {
  find $GLOB -name '*.mp4' -type f -mmin +$((NEWEST_GUARD / 60)) -printf '%T@ %s %p\n' 2>/dev/null | sort -n
}

# 1) 按天数
n=0
while IFS= read -r line; do
  [ -z "$line" ] && continue
  p=${line#* * }
  p=${p#* }
  [ -n "$p" ] && rm -f "$p" && n=$((n + 1))
done < <(find $GLOB -name '*.mp4' -type f -mtime +"$KEEP" -printf '%T@ %s %p\n' 2>/dev/null)
[ "$n" -gt 0 ] && log "按天数清理 $n 个 (>${KEEP}天)"

# 2) 按预算
budget=$((BUDGET_GB * 1024 * 1024 * 1024))
used=$(du -sb $GLOB 2>/dev/null | awk '{s+=$1} END{print s+0}')
if [ "${used:-0}" -gt "$budget" ]; then
  # 多删 5% 留余量，避免每次巡检都刚好踩线
  need=$((used - budget + budget / 20))
  m=0
  while IFS=' ' read -r ts size p; do
    [ -z "${p:-}" ] && continue
    [ "$need" -le 0 ] && break
    if rm -f "$p"; then
      need=$((need - size)); m=$((m + 1))
    fi
  done < <(list_deletable)
  log "按预算清理 $m 个（预算 ${BUDGET_GB}G，清理前 $((used / 1024 / 1024 / 1024))G）"
fi

# 3) 磁盘兜底
use=$(df --output=pcent /mnt/camera 2>/dev/null | tail -1 | tr -dc '0-9')
if [ -n "${use:-}" ] && [ "$use" -ge 92 ]; then
  log "池子使用率 ${use}%，开始按最旧清理到 85%"
  k=0
  while IFS=' ' read -r ts size p; do
    [ -z "${p:-}" ] && continue
    rm -f "$p" || continue
    k=$((k + 1))
    cur=$(df --output=pcent /mnt/camera 2>/dev/null | tail -1 | tr -dc '0-9')
    [ -n "${cur:-}" ] && [ "$cur" -le 85 ] && break
  done < <(list_deletable)
  log "容量清理 $k 个，当前 $(df --output=pcent /mnt/camera 2>/dev/null | tail -1)"
fi

# 汇总
now=$(du -sb $GLOB 2>/dev/null | awk '{s+=$1} END{print s+0}')
log "巡检完成：当前 $((now / 1024 / 1024 / 1024))G / 预算 ${BUDGET_GB}G / 保留 ${KEEP} 天"
exit 0

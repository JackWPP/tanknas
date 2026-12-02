#!/bin/bash
# ---------------------------------------------------------------------------
# 小米摄像头 NAS 存储 —— 500G 硬上限监控池
#
#   镜像文件：/mnt/disk2/camera-pool.img   （稀疏文件，真实占用随写入增长）
#   挂载点　：/mnt/camera                  （ext4，最多 500G，写满为止）
#   SMB 共享：camera  ->  /mnt/camera
#
# 用法：
#   camera-pool.sh mount     首次创建并挂载
#   camera-pool.sh umount    卸载
#   camera-pool.sh ensure    巡检（cron 每 10 分钟：掉线自动挂回）
#   camera-pool.sh status    查看容量 / 占用 / 设备
#
# 环境变量可覆盖：CAMERA_IMG / CAMERA_MNT / CAMERA_SIZE
# ---------------------------------------------------------------------------
set -u

IMG=${CAMERA_IMG:-/mnt/disk2/camera-pool.img}
MNT=${CAMERA_MNT:-/mnt/camera}
SIZE=${CAMERA_SIZE:-2T}
BACKING=${CAMERA_BACKING:-/mnt/disk2}
LABEL=CAMERA500
LOG=/var/log/camera-pool.log

log() { printf '%s %s\n' "$(date '+%F %T')" "$*" >>"$LOG" 2>/dev/null; }

is_mounted()  { mountpoint -q "$MNT"; }
backing_ok()  { mountpoint -q "$BACKING"; }

# 首次使用：生成稀疏镜像 + ext4
#   -T largefile4  摄像头写的是大视频文件，按 4MB/inode 分配，元数据几乎不占地方
ensure_image() {
  [[ -f $IMG ]] && return 0
  if ! backing_ok; then
    log "backing $BACKING not mounted, skip creating image"
    return 1
  fi

  mkdir -p "$(dirname "$IMG")" || return 1
  log "creating sparse image $IMG ($SIZE)"
  truncate -s "$SIZE" "$IMG" || { log "truncate failed"; return 1; }

  if ! mkfs.ext4 -q -F -T largefile4 -m 0 -L "$LABEL" "$IMG" >>"$LOG" 2>&1; then
    log "mkfs.ext4 failed"
    rm -f "$IMG"
    return 1
  fi
  log "image ready: $(du -h --apparent-size "$IMG" | cut -f1) apparent, $(du -h "$IMG" | cut -f1) on disk"
}

do_mount() {
  if is_mounted; then
    log "already mounted at $MNT"
    return 0
  fi
  if ! backing_ok; then
    log "backing $BACKING not mounted (array stopped?), skip"
    return 1
  fi

  ensure_image || return 1
  mkdir -p "$MNT" || return 1

  # 上次非正常断电后先修一下
  if ! e2fsck -p "$IMG" >>"$LOG" 2>&1; then
    log "e2fsck reported issues, continuing anyway"
  fi

  if ! mount -t ext4 -o loop,noatime,nodiratime "$IMG" "$MNT" >>"$LOG" 2>&1; then
    log "mount failed"
    return 1
  fi

  chmod 0777 "$MNT"
  mkdir -p "$MNT/xiaomi" && chmod 0777 "$MNT/xiaomi"
  log "mounted $IMG -> $MNT"
}

do_umount() {
  if is_mounted; then
    umount "$MNT" && log "unmounted $MNT"
  else
    log "$MNT not mounted"
  fi
}

# cron 巡检：阵列停了就摘掉，阵列回来了就挂上
do_ensure() {
  if ! backing_ok; then
    if is_mounted; then
      log "backing disk gone, lazily unmounting $MNT"
      umount -l "$MNT" 2>/dev/null
    fi
    return 0
  fi

  if ! is_mounted; then
    log "pool missing, remounting"
    do_mount
    return $?
  fi

  # 占用超过 95% 提前预警（摄像头写满会自己停录）
  local pct
  pct=$(df --output=pcent "$MNT" 2>/dev/null | tail -1 | tr -dc '0-9')
  if [[ -n ${pct:-} && $pct -ge 95 ]]; then
    log "WARN pool ${pct}% full"
  fi
  return 0
}

do_status() {
  echo "镜像文件 : $IMG"
  if [[ -f $IMG ]]; then
    echo "          表观 $(du -h --apparent-size "$IMG" | cut -f1) / 实占 $(du -h "$IMG" | cut -f1)"
  else
    echo "          (尚未创建)"
  fi
  echo "挂载点   : $MNT"
  if is_mounted; then
    local dev
    dev=$(findmnt -no SOURCE "$MNT" 2>/dev/null)
    echo "          已挂载 ($dev)"
    df -h "$MNT" | sed 's/^/          /'
    echo "录像占用 :"
    du -sh "$MNT"/* 2>/dev/null | sed 's/^/          /' || echo "          (空)"
  else
    echo "          未挂载"
  fi
  echo "SMB 共享 : camera -> $MNT"
}

case "${1:-status}" in
  mount)  do_mount ;;
  umount) do_umount ;;
  ensure) do_ensure ;;
  status) do_status ;;
  *) echo "usage: $0 {mount|umount|ensure|status}" >&2; exit 2 ;;
esac

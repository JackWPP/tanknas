#!/bin/bash
# ---------------------------------------------------------------------------
# 把摄像头池缩容到指定大小（默认 500G）
#
# 用法：shrink-pool.sh [目标大小，如 500G]
#
# 教训：上一次缩容没有「每一步都校验成功再继续」，结果 umount 因占用失败后，
# 脚本仍然把镜像截断了，把挂载中的文件系统切掉一半，随后强杀进程又带走了
# sshd/nginx/smbd。所以这里全部改成 fail-fast，任何一步不成功就立刻停下。
# ---------------------------------------------------------------------------
set -euo pipefail

TARGET=${1:-500G}
IMG=/mnt/disk2/camera-pool.img
MNT=/mnt/camera
POOL=/boot/config/plugins/camera-pool/camera-pool.sh
REC=/boot/config/plugins/camera-pool/rtsp-supervise.sh
LOG=/var/log/camera-pool.log

log() { printf '%s %s\n' "$(date '+%F %T')" "$*" | tee -a "$LOG"; }
die() { log "✗ $*"; exit 1; }

log "=== 缩容开始：目标 $TARGET ==="

# 0) 校验目标大小 <= 当前文件系统大小
CUR=$(df -B1 --output=size "$MNT" 2>/dev/null | tail -1 | tr -dc '0-9' || echo 0)
[ -n "$CUR" ] && [ "$CUR" -gt 0 ] || die "读不到当前文件系统大小（池子是否已挂载？）"
TGT_B=$(numfmt --from=iec "$TARGET")
[ "$TGT_B" -lt "$CUR" ] || die "目标 $TARGET 不小于当前 $CUR 字节，无需缩容"
log "当前 $CUR 字节 → 目标 $TGT_B 字节"

# 1) 停录制
log "停录制"
for f in /var/run/camera-rtsp/*_raw.pid; do
  [ -f "$f" ] || continue
  kill "$(cat "$f")" 2>/dev/null || true
done
sleep 3
rm -f /var/run/camera-rtsp/*_raw.pid
pgrep -f "camera-pool/rtsp-rec" >/dev/null && die "录制进程仍在运行，中止"

# 2) 卸载（必须成功）
log "卸载 $MNT"
umount "$MNT" || die "umount 失败（仍有进程占用），中止 —— 不做任何截断"
mountpoint -q "$MNT" && die "$MNT 仍然挂载，中止"

# 3) 摘掉 loop
LOS=$(losetup -j "$IMG" | cut -d: -f1 | head -1)
if [ -n "$LOS" ]; then
  losetup -d "$LOS" || die "detach $LOS 失败"
fi

# 4) 文件系统检查（必须成功）
log "e2fsck"
/sbin/e2fsck -f -y "$IMG" >/tmp/e2fsck.out 2>&1 || die "e2fsck 失败，见 /tmp/e2fsck.out"
tail -2 /tmp/e2fsck.out | sed 's/^/  /'

# 5) 缩文件系统（必须成功）
log "resize2fs → $TARGET"
LOOP=$(losetup -f --show "$IMG")
/sbin/resize2fs "$LOOP" "$TARGET" || { losetup -d "$LOOP"; die "resize2fs 失败"; }
losetup -d "$LOOP"

# 6) 只有在上面全部成功后，才截断镜像文件
log "截断镜像到 $TARGET"
truncate -s "$TARGET" "$IMG" || die "truncate 失败"

# 7) 挂回
log "重新挂载"
bash "$POOL" mount || die "挂载失败"
df -h "$MNT" | tail -1 | sed 's/^/  /'

# 8) 恢复录制
log "恢复录制"
bash "$REC" >/dev/null 2>&1 || true

log "=== 缩容完成 ==="

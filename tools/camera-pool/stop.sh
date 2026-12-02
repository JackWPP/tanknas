#!/bin/bash
# ---------------------------------------------------------------------------
# 关机钩子（Unraid 的 /boot/config/stop 会在关机/重启前执行）
# 目的：先摘掉摄像头池的 loop 挂载，避免关机时 /mnt/disk2 卸载失败
# ---------------------------------------------------------------------------
bash /boot/config/plugins/camera-pool/camera-pool.sh umount >/dev/null 2>&1
sync
exit 0

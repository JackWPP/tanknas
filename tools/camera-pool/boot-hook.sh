#!/bin/bash
# ---------------------------------------------------------------------------
# 开机钩子：由 /boot/config/go 调用（闪存上的文件不可执行，故只作 bash 调用）
#
# 做三件事：
#   1. 在 tmpfs 注册 Unraid 事件脚本
#        disks_mounted     -> 阵列挂好，把 500G 池子挂上
#        unmounting_disks  -> 停阵列前先卸池子，否则 loop 占住 /mnt/disk2
#   2. 安装 10 分钟巡检 cron
#   3. 确保日志目录存在
# ---------------------------------------------------------------------------
set -u

PLUGIN=/boot/config/plugins/camera-pool
PLUG=/usr/local/emhttp/plugins/camera-pool
POOL=$PLUGIN/camera-pool.sh

mkdir -p "$PLUG/event" /etc/cron.d /var/log

# 1) 阵列挂载完成 -> 挂池子
cat >"$PLUG/event/disks_mounted" <<'EOS'
#!/bin/bash
# 摄像头 500G 池子：阵列挂好后自动挂载
bash /boot/config/plugins/camera-pool/camera-pool.sh mount >/dev/null 2>&1
exit 0
EOS

# 2) 停阵列前 -> 卸池子（否则 /mnt/disk2 被 loop 占住，卸载会失败）
cat >"$PLUG/event/unmounting_disks" <<'EOS'
#!/bin/bash
# 摄像头 500G 池子：卸载磁盘前先摘掉 loop 挂载
bash /boot/config/plugins/camera-pool/camera-pool.sh umount >/dev/null 2>&1
exit 0
EOS

# 3) 停服务时也摘一次（覆盖只停 SMB 的场景）
cat >"$PLUG/event/stopping_svcs" <<'EOS'
#!/bin/bash
bash /boot/config/plugins/camera-pool/camera-pool.sh umount >/dev/null 2>&1
exit 0
EOS

chmod 755 "$PLUG" "$PLUG/event"
chmod 755 "$PLUG/event/disks_mounted" "$PLUG/event/unmounting_disks" "$PLUG/event/stopping_svcs"

# 3.5) go2rtc：P2P 取流源，必须在录制器之前起来
if [ -f /boot/config/plugins/go2rtc/go2rtc.sh ]; then
  bash /boot/config/plugins/go2rtc/go2rtc.sh start >/dev/null 2>&1
fi

# 4) 每 10 分钟巡检：掉线自动挂回；阵列停了就摘掉
#
# 这里不用 cron：Unraid 的 /etc/cron.d/root 是「无 user 字段」的 crontab 格式，
# 而且 /usr/local/sbin/update_cron 只合并「已安装插件」目录下的 *.cron。
# camera-pool 不是注册插件，写进 /etc/cron.d 既格式不对（多写的 user 字段会被
# 当成命令的一部分 → exit 127），也会在下次 update_cron 时被清掉。
# 用一个独立的后台循环最稳，不依赖 cron 的重新生成。
PIDFILE=/var/run/camera-pool-watch.pid
if [ -f "$PIDFILE" ]; then
  OLD=$(cat "$PIDFILE" 2>/dev/null)
  if [ -n "$OLD" ] && kill -0 "$OLD" 2>/dev/null; then
    kill "$OLD" 2>/dev/null
  fi
fi
rm -f /etc/cron.d/camera-pool
nohup bash -c 'while :; do
  sleep 60
  bash /boot/config/plugins/go2rtc/go2rtc.sh ensure >/dev/null 2>&1
done' >/dev/null 2>&1 &
GO2RTC_WATCH=$!
nohup bash -c 'while :; do sleep 600; bash /boot/config/plugins/camera-pool/camera-pool.sh ensure >/dev/null 2>&1; done' \
  >/dev/null 2>&1 &
echo $! >"$PIDFILE"

# 5) RTSP 录制总控（流来自本机 go2rtc）
if [ -f /boot/config/plugins/camera-pool/rtsp-supervise.sh ]; then
  bash /boot/config/plugins/camera-pool/rtsp-supervise.sh
fi

# 6) 立刻按当前状态同步一次（重启后阵列可能已经好了）
if mountpoint -q /mnt/disk2; then
  bash "$POOL" mount >/dev/null 2>&1
fi

exit 0

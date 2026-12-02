#!/bin/bash
# .197 (AMD B450M) 死机/卡死辅助恢复：panic 自动重启 + 内核看门狗。
# 在 .197 上以 root 运行；不会修改 GRUB/BIOS。
#
#   sudo tools/enable_hang_recovery_197.sh           # 应用设置
#   sudo tools/enable_hang_recovery_197.sh --status  # 只查看
#
# 注意：软件看门狗只能处理内核/用户态卡死，无法处理整机硬件级死锁。
# 要 100% 强制重启，仍然需要智能插座（TankNAS 设备页的“强制重启”）。
set -u

MODE=${1:-apply}
SYSCTL_FILE=/etc/sysctl.d/99-tanknas-hang.conf
WATCHDOG_CONF=/etc/systemd/system.conf.d/99-tanknas-watchdog.conf
MODULES_FILE=/etc/modules-load.d/tanknas-watchdog.conf

show_status() {
  echo "== panic / lockup"
  for k in panic panic_on_oops hung_task_panic hung_task_timeout_secs \
           hardlockup_panic softlockup_panic panic_on_io_nmi nmi_watchdog; do
    p=/proc/sys/kernel/$k
    [ -r "$p" ] && printf '  kernel.%-26s %s\n' "$k" "$(cat "$p" 2>/dev/null)"
  done
  echo "== watchdog devices"
  ls -l /dev/watchdog* 2>/dev/null || echo "  /dev/watchdog 不存在"
  for d in /sys/class/watchdog/*; do
    [ -d "$d" ] || continue
    echo "  $d identity=$(cat "$d/identity" 2>/dev/null) timeout=$(cat "$d/timeout" 2>/dev/null) state=$(cat "$d/state" 2>/dev/null)"
  done
  echo "== systemd watchdog"
  grep -h 'WatchdogSec' "$WATCHDOG_CONF" 2>/dev/null || echo "  未配置"
  systemctl show -p RuntimeWatchdogUSec 2>/dev/null || true
}

if [ "$MODE" = "--status" ]; then
  show_status
  exit 0
fi

if [ "$(id -u)" -ne 0 ]; then
  echo "请用 sudo 运行：sudo $0" >&2
  exit 1
fi

echo "== 1/3 写入 panic / lockup 设置"
mkdir -p /etc/sysctl.d /etc/systemd/system.conf.d /etc/modules-load.d
cat >"$SYSCTL_FILE" <<'EOF'
# TankNAS: hang recovery for the example workstation (adapt IP/MAC to your own)
kernel.panic = 10
kernel.panic_on_oops = 1
kernel.hung_task_panic = 1
kernel.hung_task_timeout_secs = 120
kernel.hardlockup_panic = 1
kernel.softlockup_panic = 1
kernel.panic_on_io_nmi = 1
kernel.nmi_watchdog = 1
EOF

for pair in \
  panic:10 panic_on_oops:1 hung_task_panic:1 hung_task_timeout_secs:120 \
  hardlockup_panic:1 softlockup_panic:1 panic_on_io_nmi:1 nmi_watchdog:1; do
  k=${pair%%:*}; v=${pair#*:}; p=/proc/sys/kernel/$k
  if [ -w "$p" ]; then
    if echo "$v" >"$p" 2>/dev/null; then
      echo "  kernel.$k = $v"
    else
      echo "  kernel.$k 不支持或写入失败（可忽略）"
    fi
  fi
done
systemctl restart systemd-sysctl >/dev/null 2>&1 || true

echo "== 2/3 尝试加载内核看门狗"
WDT_MODULE=""
if [ -e /dev/watchdog ]; then
  echo "  /dev/watchdog 已存在"
else
  for mod in sp5100_tco softdog; do
    /sbin/modprobe "$mod" 2>/dev/null || true
    if [ -e /dev/watchdog ]; then
      WDT_MODULE=$mod
      echo "  已加载 $mod，/dev/watchdog 就绪"
      break
    fi
  done
fi
if [ -n "$WDT_MODULE" ]; then
  echo "$WDT_MODULE" >"$MODULES_FILE"
fi
if [ ! -e /dev/watchdog ]; then
  echo "  !! 没有可用的 /dev/watchdog；只能依赖 panic 自动重启"
fi

echo "== 3/3 配置 systemd 看门狗"
if [ -e /dev/watchdog ]; then
  cat >"$WATCHDOG_CONF" <<'EOF'
# TankNAS: systemd feeds /dev/watchdog; reboot if the system stops responding
[Manager]
RuntimeWatchdogSec=30s
RebootWatchdogSec=10min
KExecWatchdogSec=off
EOF
  systemctl daemon-reexec >/dev/null 2>&1 || true
  systemctl daemon-reload >/dev/null 2>&1 || true
  echo "  已配置 RuntimeWatchdogSec=30s"
else
  echo "  跳过（没有看门狗设备）"
fi

echo
echo "== 完成；当前状态："
show_status
echo
echo "说明：panic=10 会在内核 oops/硬锁死时 10 秒后重启；看门狗可覆盖内核/用户态卡死。"
echo "整机硬件级死锁（风扇转但完全无响应、BIOS 卡死）仍需要智能插座强制断电。"

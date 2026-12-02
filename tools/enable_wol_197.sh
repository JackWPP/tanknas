#!/bin/bash
# Enable Wake-on-LAN on the machine at 192.168.31.197 (run there with sudo).
#
# Usage:
#   sudo tools/enable_wol_197.sh          # enable + persist via NetworkManager
#   sudo tools/enable_wol_197.sh check    # only show current state
#
# The NIC is a Realtek RTL8111/8168 (enp34s0). WoL also needs to be enabled in
# the BIOS/UEFI (Wake on LAN / Power On by PCI-E) and ErP must be off.
set -u

IFACE=${IFACE:-enp34s0}
MODE=${1:-enable}

if ! command -v ethtool >/dev/null 2>&1; then
  echo "ethtool 未安装，请先：sudo apt install ethtool" >&2
  exit 1
fi

echo "== interface: $IFACE"
ethtool "$IFACE" 2>/dev/null | grep -iE 'Supports Wake-on|Wake-on' || {
  echo "找不到 $IFACE 的 Wake-on 信息" >&2
  exit 1
}

if [ "$MODE" = "check" ]; then
  exit 0
fi

if [ "$(id -u)" -ne 0 ]; then
  echo "请用 sudo 运行（需要 root 才能改网卡 Wake-on 设置）" >&2
  exit 1
fi

echo "== enabling ethtool wol g"
ethtool -s "$IFACE" wol g || exit 1

if command -v nmcli >/dev/null 2>&1; then
  CONN=$(nmcli -t -f NAME,DEVICE connection show --active 2>/dev/null | awk -F: -v d="$IFACE" '$2==d{print $1; exit}')
  if [ -n "${CONN:-}" ]; then
    echo "== persisting via NetworkManager connection: $CONN"
    nmcli connection modify "$CONN" 802-3-ethernet.wake-on-lan magic || true
    # Applying the setting may briefly bounce the link; keep it optional.
    # nmcli connection up "$CONN" >/dev/null 2>&1 || true
  else
    echo "!! 找不到 $IFACE 的 NetworkManager 连接；ethtool 设置重启后可能丢失" >&2
  fi
fi

echo "== result"
ethtool "$IFACE" | grep -iE 'Supports Wake-on|Wake-on'
echo
echo "还需要：BIOS 开启 Wake on LAN / Power On by PCI-E，关闭 ErP；使用有线网络。"
echo "然后关机，在 TankNAS 设备页点“唤醒”验证。"

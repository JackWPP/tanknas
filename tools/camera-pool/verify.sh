#!/bin/bash
# 以「小米摄像头」的视角验证 SMB1 可用性：枚举 / 匿名写 / 带账号写
CONF=/tmp/smb1-client.conf
cat >"$CONF" <<'EOF'
[global]
	client min protocol = NT1
	client max protocol = NT1
	client lanman auth = yes
	client ntlmv2 auth = no
EOF

F='WARNING|lpcfg_|^\s*$'

echo "=== 1) SMB1 枚举共享 ==="
smbclient -s "$CONF" -L //192.168.31.99 -N 2>&1 | grep -Ev "$F"

echo
echo "=== 2) 匿名(guest)写入 ==="
echo "smb1 guest test $(date +%F_%T)" >/tmp/selftest.txt
smbclient -s "$CONF" //192.168.31.99/camera -N \
  -c 'put /tmp/selftest.txt guest-selftest.txt; ls' 2>&1 | grep -Ev "$F"

echo
echo "=== 3) cameraaccess 账号写入 ==="
smbclient -s "$CONF" //192.168.31.99/camera -U 'cameraaccess%Xiaomi2024' \
  -c 'put /tmp/selftest.txt auth-selftest.txt; ls' 2>&1 | grep -Ev "$F"

echo
echo "=== 4) 落盘结果 ==="
ls -la /mnt/camera/
df -h /mnt/camera | tail -1

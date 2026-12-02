#!/bin/bash
# 在开发机上安装转码服务为 systemd 单元（需要 sudo 密码，执行一次即可）
set -euo pipefail
UNIT=/etc/systemd/system/tanknas-tc.service
sudo install -m 644 "$(dirname "$0")/tanknas-tc.service" "$UNIT"
sudo systemctl daemon-reload
sudo systemctl enable --now tanknas-tc
sleep 2
systemctl --no-pager status tanknas-tc | head -5
curl -s -m 5 http://127.0.0.1:8091/health && echo

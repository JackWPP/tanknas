# 运维手册

## 1. 访问与账户

| 入口 | 地址 |
|---|---|
| LAN | `http://192.168.31.99/TankNAS` → `/plugins/tanknas/` |
| Unraid 原生 | `http://192.168.31.99/Main` |
| Unraid 顶栏入口 | `http://192.168.31.99/TankNAS`（顶部导航 TankNAS 按钮，内嵌控制台） |
| Tailscale | `http://tanknas.example-tailnet.ts.net/TankNAS`（登录后） |
| 直连 | `http://192.168.31.99/plugins/tanknas/` |

账户与 Unraid 相同（root）。没有额外的用户数据库。

## 2. 日常检查

```bash
# 插件与服务
ls -l /var/log/plugins/tanknas.plg /usr/local/emhttp/plugins/tanknas
pgrep -a tailscaled
pgrep -af 'devices-watch|vnc-gateway'
tailscale --socket=/var/run/tailscale/tailscaled.sock status

# 网络规则（登录后应看到两条 DNAT）
iptables -t nat -S PREROUTING | grep -E 'tailscale0.*(80|443)'

# 日志
tail -50 /var/log/tanknas/install.log
tail -50 /var/log/tanknas/tailscale.log
tail -30 /var/log/tanknas/tailscale-net.log
tail -30 /var/log/tanknas/guard.log
tail -30 /var/log/tanknas/share-sizes.log
tail -30 /var/log/tanknas/devices.log
tail -30 /var/log/tanknas/devices-watch.log
tail -30 /var/log/tanknas/vnc-gateway.log
tail -30 /var/log/tanknas/php-errors.log

# 健康
curl -s http://127.0.0.1/plugins/tanknas/api.php?action=health
```

## 2.1 时钟

交付时发现 NAS 的 RTC 比真实时间快约 **8 小时 41 分**（NTP 未运行，且 `NTP_SERVER1` 拼写为 `time.windwos.com`）。已用 `ntpdate -u ntp1.aliyun.com` 校正并启动 ntpd：

```bash
ntpq -p          # 应看到 * 标记的同步源
date -u          # 与真实 UTC 对比
```

`start.sh` 每次启动会检查 NTP 偏差，>5 秒时先停 ntpd、步进时钟、再启动 ntpd；因此重启后不会回到错误时间。日志/共享容量时间戳此前偏快 8 小时，校正后恢复正常。

## 3. 常见问题

### 打开控制台被跳转到 /login
正常。控制台继承 Unraid 登录；登录后重新打开 `/TankNAS`。控制台的轮询会保持会话，超时后弹出“登录已过期”。

### POST 返回空 200 / 提示“请求被拒绝”
Unraid 的 `local_prepend.php` 在 CSRF 失效时 `exit`（空响应）。刷新页面会重新取 token；前端已实现自动重试一次。若持续出现，检查 `/var/local/emhttp/var.ini` 的 `csrf_token` 是否可读、浏览器是否禁用了 Cookie。

### 上传 413 / 分片失败
- nginx 全局 `client_max_body_size 20m`；分片必须小于该值。
- `app/.user.ini` 将 `upload_max_filesize/post_max_size` 提升为 16M/20M；如果 FPM 未加载，系统会自动降到 1.5 MB。
- 检查磁盘空间与目标目录权限。

### 文件操作 403/400
- 路径必须位于 `/mnt/user`、`/mnt/cache`、`/mnt/disk1`、`/mnt/disk2`（可写）或 `/boot`、`/var/log`（只读）。
- 指向白名单外的软链接会被拒绝；删除链接本身可以。
- 包含 `..`、NUL、非绝对路径会被拒绝。

### Docker 页面空白 / 503
阵列停止时 Docker 不可用；启动阵列后刷新。`docker version` 可验证守护进程。

### 点了“断开连接”又自动连上
`tailscale-watch.sh` 每 5 分钟检查 daemon。断开时会在 `/var/tmp/tanknas/tailscale-disabled` 写一个运行期标记，watcher 会跳过；重启或再次点“连接”时清除。若想永久关闭自启，请在“远程访问”里关闭“随 NAS 启动”。

### Tailscale 一直是 NeedsLogin
1. 打开控制台 → 系统 → 远程访问，点“连接 Tailscale”。
2. 复制授权链接，在任意设备登录 tailnet。
3. 状态变为 Running 后，`tailscale-net.sh` 会在 10 分钟内（或下次 guard）添加 DNAT 规则。
4. 若链接过期，再点一次“连接 Tailscale”会生成新链接。

### Tailscale Running 但远程打不开
- 检查规则：`iptables -t nat -S PREROUTING | grep tailscale0`。
- 手动执行：`/bin/bash /boot/config/plugins/tanknas/scripts/tailscale-net.sh`。
- 确认节点 IP：`tailscale ip -4`。
- 从 tailnet 设备 `curl -v http://100.x.x.x/Main`，应返回 302 到 `/login`（不是连接拒绝）。
- 如果仍然失败，可临时改用 `tailscale serve --bg --http=80 http://192.168.31.99:80` **仅用于诊断**：切勿反代到 `127.0.0.1`，会绕过 Unraid 登录。

### DNS 又坏了
`guard.sh` 每 10 分钟恢复 `/etc/resolv.conf`。可手动执行 `dns.repair` API 或：
```bash
printf 'nameserver 192.168.31.1\nnameserver 223.5.5.5\noptions timeout:2 attempts:2\n' > /etc/resolv.conf
```
重启后 dhcpcd 会重新生成，不影响 Unraid 网络配置。

### Unraid 升级后
1. 检查 `/var/log/plugins/tanknas.plg` 是否存在；不存在则重装。
2. `/usr/local/sbin/plugin install /boot/config/plugins/tanknas.plg forced`
3. 打开 `/plugins/tanknas/`，检查概览、文件、系统。
4. 如 nginx/认证机制变化，查看 `/usr/local/emhttp/webGui/include/local_prepend.php` 与 `auth-request.php`。

## 3.1 媒体索引与缩略图

```bash
# 状态
curl -s http://127.0.0.1/plugins/tanknas/api.php?action=media.status | python3 -m json.tool

# 更新 / 重建（POST 需要 CSRF；控制台页面操作更简单）
CSRF=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=media.scan"   -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&full=0"

# 缓存位置/大小
du -sh /mnt/cache/.tanknas-media
sqlite3 /mnt/cache/.tanknas-media/db/media.sqlite "select count(*), sum(raw), sum(kind='video') from media;"
```

- 首次索引约 10.7 万个媒体文件（约 21 分钟），低优先级、可取消；只读元数据，不修改照片。
- 默认排除 `appdata/system/domains/isos` 等；媒体页索引只覆盖用户共享。
- 2026-11-01 v1.2 实测：107,197 媒体 / 2,101 文件夹节点 / DB 94.4 MB；`media_folders`、`taken_ym/ymd` 自动迁移。
- 2026-11-03 v1.3：新增 dir/taken、taken_ym/dir 索引，DB 约 128.4 MB；目录列表缓存迁至 SSD。
- `media_folders` 在每次扫描结束重建；`media.tree` 只读该表，按 parent 懒加载。
- 视频元数据：`media.video_probe` 探测时长/分辨率，约 5 分钟；`media.poster` 按需生成 640px 封面，不转码。
- 缩略图/封面上限 20 GB，guard 每 10 分钟清理最旧文件；索引数据库损坏可直接删除重建。
- 缓存池未挂载时自动回退 `/var/tmp/tanknas/media`，重启后需重建。
- HEIC 暂不支持；RAW 使用内嵌 JPEG 预览；极少数手机 DNG 无内嵌预览会回落图标。

### v1.5 设备 / WoL / VNC

```bash
# 设备清单与状态
curl -s http://127.0.0.1/plugins/tanknas/api.php?action=devices.list | jq
curl -s http://127.0.0.1:6080/health | jq

# 守护进程
bash /boot/config/plugins/tanknas/scripts/devices-watch.sh status
bash /boot/config/plugins/tanknas/scripts/vnc-gateway.sh status
ss -ltn | grep -E ':(5900|6080)\b'   # 5900 在目标机，不在 NAS 上

# 重启网关
bash /boot/config/plugins/tanknas/scripts/vnc-gateway.sh restart

# 强制探测一台
CSRF=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=devices.check" \
  -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&id=pc-197" | jq
```

- VNC 网关日志出现 `connect failed ...`：目标 5900 没开或 IP 填错；先 `nc -vz <ip> 5900`（目标机）或设备页状态。
- `auth_request` 生效：未登录访问 `/wsproxy/6080/health` 应 302 到 `/login`；127.0.0.1 直连应 200。
- 设备状态长期“未探测”：检查 watcher 是否运行、`devices.json` 是否可读、`state.json` 是否写入。
- 自动唤醒反复拉起已关机的设备：在设备编辑里关闭“自动唤醒”。
- 详细说明：[DEVICES.md](../guide/DEVICES.md)。

### v1.6 智能插座 / 强制重启

```bash
# 查看设备电源配置（密码/token 已打码）
curl -s http://127.0.0.1/plugins/tanknas/api.php?action=devices.list | jq '.data.items[] | {id,power}'

# 读插座状态
curl -s "http://127.0.0.1/plugins/tanknas/api.php?action=devices.power&id=pc-197" | jq

# 手动断电重启（危险，先确认设备真的卡死）
CSRF=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=devices.power.cycle" \
  -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&id=pc-197&confirm=FORCE" | jq

# 状态/自动重启日志
tail -50 /var/log/tanknas/devices.log
grep power /var/log/tanknas/audit.log | tail -20
```

- 电源状态一直是 `unknown`：插座 IP/端口/类型错、局域网隔离、认证失败或 TLS 证书。
- 自动重启不触发：确认 `auto_wake` 开、插座状态读到 `on`、WoL 已尝试 ≥2 次、离线时间 ≥`cycle_after`、`max_cycles>0`。
- 强制重启本身失败：看 API 返回的 `cycle.steps` 哪一步失败；常见是插座 HTTP 401/超时。
- 详细方案与适配器：[POWER.md](../guide/POWER.md)。

### v1.3 购物车 / 上传 / ZIP

```bash
# ZIP 缓存（SSD，超过 24 小时或 20 GB guard 清理）
du -sh /mnt/cache/.tanknas-media/zips
ls -lt /mnt/cache/.tanknas-media/zips | head

# 目录列表持久缓存
du -sh /mnt/cache/.tanknas-media/cache/dircache

# 上传临时目录（目标目录下 .tn-upload-*；24 小时后下次上传时清理）
find /mnt/user/publicaccess -maxdepth 2 -name '.tn-upload-*' -type d 2>/dev/null | head
```

- 购物车保存在浏览器 localStorage（`tn-cart-v1`），不在 NAS 落库；换浏览器不同步。
- 多文件/文件夹 ZIP 以 `store` 方式写入 SSD，不占用 tmpfs；单包上限 50 GB，tmpfs 回退上限 2 GB。
- 上传队列在当前 SPA 标签页内继续；刷新浏览器后不续传，服务端临时目录由清理逻辑处理。
- `media.refresh` 对目标目录强制重扫（含子目录），用于媒体页上传后的增量索引。

### 静态 ffmpeg

```bash
# 闪存包（约 40 MB）与校验值
ls -lh /boot/config/plugins/tanknas/bin/ffmpeg.tar.xz
sha256sum /boot/config/plugins/tanknas/bin/ffmpeg.tar.xz
# 应输出 abda8d77ce8309141f83ab8edf0596834087c52467f6badf376a6a2a4c87cf67

# 启动时解压到 /usr/local/sbin（/boot 的 fmask=0177 不允许直接执行）
/usr/local/sbin/ffmpeg -version | head -1

# 手动探测视频信息 / 生成封面
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=media.video_probe"   -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&limit=5000"
```

## 4. 备份与回滚

改造前快照在本机 `backup/preinstall-20261101/`，包含：
- `/boot/config/{go,ident.cfg,network.cfg,docker.cfg,share.cfg}`
- `/var/local/emhttp/*.ini`
- `/etc/nginx`、`/etc/php.ini`、crontab、系统报告

回滚：

```bash
# 1) 卸载插件（停止服务、删除符号链接/cron，数据移到 plugins-removed）
/usr/local/sbin/plugin remove tanknas.plg

# 2) 确认无残留
pgrep -a tailscaled
iptables -t nat -S PREROUTING | grep tailscale0
ls -l /usr/local/emhttp/plugins/tanknas

# 3) DNS 由 dhcpcd 在重启后还原；无需改 network.cfg
```

全程没有修改阵列、共享、SMB、用户、密码或 Docker 配置。

## 5. 升级部署

```bash
# 开发机
tools/deploy.sh                 # app + scripts + cron + plg；更新是热生效（符号链接）
tools/install_tailscale.sh      # 仅在需要更新二进制时
```

`.plg` 版本号在 `plugin/tanknas.plg`；同版本手动 `plugin install` 会被跳过，可加 `forced`。

## 6. 重启与持久化验证

重启 NAS 后应自动完成：
- `/usr/local/emhttp/plugins/tanknas` 符号链接重建
- cron 注册（start.sh 延迟 12 秒重试）
- `tailscaled` 启动并恢复上次登录状态
- DNAT 规则（登录后 5–10 分钟内由 watcher/guard 添加）

建议在低峰期执行一次重启验证；重启前确认阵列/校验状态正常。

## 7. 安全清单

- [ ] 修改 root 密码后，控制台会自动使用新密码（无额外存储）。
- [ ] Tailscale 管理台启用 ACL，限制可访问 NAS 的设备（默认 tailnet 内全部允许）。
- [ ] 不要把 `/boot/config/plugins/tanknas/tailscale/state/`、`config.json` 或 `devices.json` 外传（包含节点密钥/auth key/设备 token）。
- [ ] 不要把 5900（VNC）或 6080（网关）映射到公网；VNC 经控制台/Tailscale 访问。
- [ ] 智能插座只放局域网，启用本地密码；不要把插座管理端口映射到公网。
- [ ] 定期检查 `/var/log/tanknas/audit.log` 的删除/电源操作。
- [ ] 远程访问只暴露 webGUI 的 80/443；SMB/SSH 仍在 LAN。

## 8. 性能与容量

- 共享容量统计约 1–2 分钟（`du` 全盘），每天 03:30；可在存储页手动触发。
- 文件夹列表默认 200 条/页，可加载更多；单目录最多扫描 10,000 项；搜索 15 秒/300 条；`du`/zip 走后台任务。
- 媒体缩略图位于 `/mnt/cache/.tanknas-media/thumbs`（SSD），上限 20 GB，按最久未访问清理；重启不丢。
- 媒体索引 SQLite 约 66 MB；首次扫描约 21 分钟，可取消/重建。
- 闪存写入很少：配置、Tailscale state、每日容量快照。

## 9. 测试记录

`python3 tools/test_api.py` 覆盖：分片上传/下载哈希、Range、文本/图片预览、重命名、复制任务、zip 任务、解压、路径越权、CSRF、删除任务。
手工验证：Docker 启停/日志/统计、SMART、共享容量、未登录 302、登录后 200、路径软链接逃逸拒绝、上传偏移校验。

v1.5 手工验证：设备页在线状态、魔术包发送（102 字节、3 个目标）、局域网扫描（17 台）、noVNC 通过 `/wsproxy/6080/` 连到 .197:5900（密码框）、临时 5901 无密码会话完整显示桌面、网关重启、设备增删、自动唤醒（离线测试设备）。

v1.6 手工验证（mock 插座）：Tasmota/Shelly Gen1/Gen2/ESPHome/通用 HTTP 的状态/开/关；完整断电重启约 5 秒（断电 3 秒 + 等 2 秒 + 魔术包）；临时离线设备在两次 WoL 失败后自动断电重启 1 次，`power_cycles=1`、`max_cycles=1` 后停止。真实插座和真实断电待用户接上后验证。

## 10. 交付验证状态

- Tailscale 已由用户授权，状态 **Running**，节点 `100.64.0.10` / `tanknas.example-tailnet.ts.net`。
- DNAT 验证：
  - 未登录访问 `http://100.64.0.10/Main`、`http://tanknas.example-tailnet.ts.net/Main` → **302 /login**
  - 使用 root 登录后 `/plugins/tanknas/`、dashboard API、`/Main` → **200**
  - 用 network namespace 模拟 100.64.x 源地址做 DNAT 回归，同样返回 302（确认没有 localhost 绕过）
- tailscaled 重启后状态自动恢复 Running，DNAT 规则仍在（无需重新登录）。
- 已模拟开机安装路径：删除 `/var/log/plugins/tanknas.plg` 后执行 `plugin install`，符号链接、二进制、cron、服务均恢复。
- **未执行真实重启**：该 NAS `startArray=no`，重启后阵列需要手动启动；如需要可另行安排。

# TankNAS 控制台

在 Unraid NAS 上运行的**类群晖管理控制台**。服务端运行在 NAS 自带的 PHP-FPM 中，前端是零依赖的单页应用；远程访问由 NAS 上的原生 Tailscale 提供，不开放公网端口。

- 局域网：`http://192.168.31.99/TankNAS`
- Tailscale（登录后）：`http://tanknas.example-tailnet.ts.net/TankNAS`
- 控制台本身也支持直接访问：`/plugins/tanknas/`

安装插件后，Unraid 顶部导航会多出一个 **TankNAS** 按钮（位于「设置」与「插件」之间），点开即可内嵌使用控制台；`Tools → TankNAS 控制台` 仍然保留。

![Unraid 顶部入口](docs/screenshots/unraid-entry.png)

> 账户与 Unraid 相同（Unraid 6.12 的 WebGUI 仅 root 可登录）。控制台不保存任何额外的密码。

---

## 给 AI Agent / 二次开发者

本仓库按「**任意 Agent 克隆后即可接管并改造自己的 Unraid**」组织：

- **[AGENTS.md](AGENTS.md)** —— 接管入口：仓库地图、部署/验证命令、工程约定、安全边界，以及「改造你自己的 Unraid」的**站点常量清单**（NAS IP/DNS/Tailscale 名/媒体根/监控根/校园网门户等，逐项给出文件位置）。
- 凭据模板：`tools/.nas.env.example` → 复制为 `tools/.nas.env`（gitignore）；校园网凭据参考 `plugin/campus/accounts.example.json`（真实凭据只存 NAS 闪存，不进仓库）。
- 部署：`bash tools/deploy.sh`；验收：`bash tools/verify_downloads.sh` / `tools/test_api.py` / `tools/test_media.py`。
- 文中出现的 IP/MAC/tailnet/学号均为**示例值**，适配时替换为你自己的。

---

## 功能

| 模块 | 能力 |
|---|---|
| 概览 | CPU / 内存 / 网络 / 磁盘 IO 实时曲线，系统体检（无校验盘、容量、温度、SMART、DNS、Tailscale），存储/容器/通知/日志摘要 |
| 存储 | 阵列与缓存池用量、磁盘卡片、SMART 详情（温度/通电时间/重分配扇区等）、11 个共享的容量/缓存策略/SMB 安全/读写名单 |
| 文件 | 浏览共享与磁盘、列表/网格、缩略图、图片/视频/音频/PDF/文本/压缩包预览、全局上传队列（文件夹结构/暂停继续）、Range 下载、新建/重命名/复制/移动/删除/压缩/解压、搜索、后台任务 |
| 媒体 | 多级文件夹树、年/月/日日期筛选、子文件夹卡片、10 万级索引、分页懒加载网格、灯箱预加载、RAW 内嵌预览、视频封面/时长、选择/加入购物车、媒体页上传、SSD 缩略图缓存与后台索引 |
| 监控 | 小米摄像头 NAS 录像：多机位切换、日期条、可缩放时间轴（24h/6h/1h/15m、滚轮+拖拽）、分段连播与跨天续播、跳到指定时间、键盘快捷键、录制中标记、整天下载 ZIP、时钟偏差告警、增量索引（8 万段不卡） |
| 应用 | Docker 容器列表、CPU/内存占用、启动/停止/重启/暂停、日志、环境变量/挂载/端口详情、镜像列表 |
| 设备 | 局域网设备清单、实时在线/延迟、Wake-on-LAN 魔术包、离线自动唤醒、局域网扫描、内置 noVNC 远程桌面；智能插座/Tasmota/Shelly/ESPHome 强制重启与卡死自动重启（.197 已预置） |
| 用户 | Unraid 用户、UID、最近登录、共享读写矩阵（来自 SMB 安全设置） |
| 系统 | 硬件/版本/闪存、网络接口与 DNS、Tailscale 远程访问管理、syslog/操作审计、通知中心、计划任务、重启/关机 |
| 设置 | 主题（浅色/深色/跟随系统）、上传分片、媒体缓存、远程访问入口、诊断包、维护 |
| 购物车/传输 | 跨文件夹/跨媒体页全局选择、底部抽屉、批量打包 ZIP、上传队列、暂停/继续/重试 |
| 下载中心 | 文件夹/多选/购物车/监控整天的 ZIP 统一管理：后台打包、完成自动下载、去重复用、取消/重试/删除、TTL 与缓存上限 |
| 网盘备份 | OpenList 网关（WebDAV :5244）+ rclone：照片按扩展名增量 copy 到百度/夸克网盘（跳过 0 字节损坏文件），每日 04:20 定时、可限速、失败告警；控制台「网盘备份」页可开关自动备份、手动运行、改配置、浏览远端与看日志 |
| 校园网 | 北化深澜 Srun 认证（tree.buct.edu.cn）搬到 NAS：便携 python 跑号池守护，断网自动重连；控制台「校园网」页看在线/流量/余额、手动登录注销、开关守护、编辑账号池与看日志 |

界面支持浅色/深色主题、桌面/平板/手机响应式布局、后台任务面板与操作审计。

![概览](docs/screenshots/dashboard-light.png)
![文件](docs/screenshots/files.png)

---

## 媒体库（v1.2 基础，含 v1.3 查询索引）

- **多级文件夹树**：按真实目录懒加载展开（1,774 个有媒体的目录，最深 18 级），显示含子文件夹的数量、封面和日期范围；含面包屑与“上一级”。
- **日期筛选**：全部/今天/近7天/近30天/本月/今年/去年 + 自定义起止日期；年→月→日树；与文件夹、类型、搜索组合生效；范围 ≤62 天时按天分组，否则按月。
- **更丰富的浏览**：子文件夹卡片、文件夹信息条、排序（最新/最早/文件名/大小）、筛选 chips、URL 深链、移动端文件夹/日期抽屉。
- **三档缩略图**：网格只用 256px 的 tiny（优先直接提取 JPG EXIF / RAW 内嵌预览），灯箱按需生成 1280px WebP；网格不会加载原图。
- **SSD 持久缓存**：缩略图/视频封面放在 `/mnt/cache/.tanknas-media/`（隐藏目录），重启不丢；上限 20 GB，`guard.sh` 按 LRU 清理。
- **视频封面/时长**：静态 ffmpeg 7.0.2（压缩包约 40 MB，解压后 ffmpeg 约 77 MB，复制到 `/usr/local/sbin` 运行）；按需抽帧 640px，不做转码。已探测 2,449 个视频。
- **SQLite 媒体索引**：约 10.7 万个媒体文件；`media_folders` 2,101 个节点；数据库约 128 MB（v1.3 新增查询索引）。
- **分页**：目录列表默认 200 条/页，1,286 张目录首屏 JSON 从 350 KB 降到约 33 KB；二次读取走目录缓存。
- **RAW**：NEF/CR2/ARW/DNG 使用相机内嵌 JPEG 预览，灯箱可看 1280px；原文件仍可下载。
- **不做**：视频转码/HLS、HEIC 解码、RAW 去马赛克。
- 实测数据见 [`docs/BENCHMARKS.md`](docs/BENCHMARKS.md)。

## 购物车、批量下载与上传（v1.3）

- **全局购物车**：文件页勾选后“加入购物车”，媒体页可用“选择”模式或卡片上的 +；跨文件夹/月份保留，刷新页面不丢（localStorage，最多 5,000 项）。
- **批量打包下载**：购物车抽屉统一查看；单文件直接下载，多文件/文件夹生成 ZIP 后台任务；媒体默认“仅存储”不重压缩，ZIP 写在缓存 SSD（回退 tmpfs 时限制 2 GB）。
- **上传队列**：文件页/媒体页上传、拖拽、粘贴；全局队列最多 2 并发；支持文件夹结构、暂停/继续/取消/重试；媒体页上传完成后自动刷新媒体索引。
- **ZIP 清理**：超过 24 小时的 ZIP、超 20 GB 的 ZIP 缓存由 guard 清理。
- **性能**：新增 `(dir,taken_at)`、`(taken_ym,dir)` 等索引；媒体计数/日期缓存；1,286 张目录列表缓存持久化到 SSD；ZIP 不再占用 RAM、不再对媒体做 deflate。

![购物车](docs/screenshots/cart.png)
![上传队列](docs/screenshots/uploads.png)

## 局域网设备、WoL 与 VNC（v1.5）

- **设备页**：预置本机 `192.168.31.197`（MAC `02:00:00:00:00:01`，VNC `5900`）；之后可添加任意局域网机器。
- **实时状态**：守护进程每 20 秒 ping / TCP 探测，显示在线、延迟、最近在线、在线时长；离线 60 秒后可按开关自动唤醒。
- **Wake-on-LAN**：魔术包同时发往全网广播、子网广播和目标 IP；需 BIOS/网卡开启 WoL、使用有线网络（Windows 关闭快速启动）。
- **VNC 远程桌面**：noVNC 1.5.0 + PHP WebSocket 网关，浏览器里直接操作设备；网关只监听 `127.0.0.1:6080`，经 Unraid 登录和每设备随机 token 保护，复用 nginx 自带的 `/wsproxy/`，不改 nginx 配置。
- **局域网扫描**：并行 ping 后读 ARP 表，快速发现同网段机器并加入清单。
- 详见 [局域网设备 / WoL / VNC](docs/DEVICES.md)。

![设备](docs/screenshots/devices.png)
![VNC](docs/screenshots/vnc.png)

![媒体](docs/screenshots/media.png)
![媒体移动端](docs/screenshots/media-mobile.png)
![日期抽屉](docs/screenshots/media-drawer.png)
![灯箱](docs/screenshots/media-lightbox.png)

## 死机强制重启（v1.6）

WoL 只能唤醒关机/睡眠，**不能复位死机**。TankNAS 新增带外电源控制：

- **智能插座**：Tasmota / Shelly Gen1/Gen2 / ESPHome / 通用 HTTP（Home Assistant、PiKVM、继电器网关）。
- **强制重启**：设备卡按钮 → 输入 `FORCE` → 断电 6 秒 → 上电 → 魔术包；页面轮询上线。
- **卡死自动重启**：离线超过设定时间且 WoL 两次失败后自动执行一次；默认关闭，可配冷却与次数。
- **看门狗兜底**：`tools/enable_hang_recovery_197.sh` 启用 panic 自动重启和 `sp5100_tco`/`softdog` 看门狗（只能兜内核/用户态卡死，整机死锁仍需智能插座）。
- 选型、接线、BIOS、风险与排障详见 [死机强制重启 / 电源控制](docs/POWER.md)。

## 统一下载中心（v1.7）

文件夹、多选文件、购物车与监控「整天录像」的打包结果现在都收进**下载中心**：

- **后台打包**：任务在 NAS 上执行，关掉网页不影响；顶栏「下载」按钮显示角标（进行中 + 待自动下载）。
- **完成后自动下载**：打包开始时勾选自动下载，完成后浏览器自动保存 ZIP；每个包只触发一次，重复下载点条目按钮即可。
- **三个入口**：顶栏下载抽屉（不离开当前页）、侧边栏「文件 → 下载中心」、直接访问 `?#/downloads`。
- **去重复用**：相同路径集合 + 压缩方式的包会复用未过期的成品或正在跑的任务，秒回不重复打包；「重新打包」强制生成新包。
- **TTL 与容量**：默认保留 24 小时 / 20 GB，可在「设置 → 通用 → 打包下载缓存」调整为 1–168 小时、1–200 GB；`guard.sh` 读取同一份配置定时清理最旧 ZIP。
- **可管可控**：支持取消（删除残包）、失败/取消后重试、删除单条、清空已完成；下载支持 Range 断点续传，旧 `jobs.download` 接口继续兼容。
- 用户文档见 [下载中心](docs/DOWNLOADS.md)，实现细节见 [架构 · 7.5](docs/ARCHITECTURE.md#75-统一下载中心v17)。

## 架构

```
浏览器 (LAN / Tailscale)
        │
        ▼
Unraid nginx :80  ── auth_request ──▶ Unraid 会话（root）
        │
        ├── /plugins/tanknas/  静态 SPA（index.html + assets）
        │
        └── /plugins/tanknas/api.php ── PHP-FPM (root)
                  │
                  ├── /proc、/var/local/emhttp/*.ini、/boot
                  ├── smartctl -j、sensors -j
                  ├── docker CLI
                  └── tailscale CLI

NAS 常驻：tailscaled（约 115 MB RSS，实测） + 既有 PHP-FPM/nginx
```

- **无额外容器、无额外 Web 服务**：PHP 使用 Unraid 现有的 FPM，静态文件从闪存经符号链接提供。
- **随阵列停止也可用**：控制台不依赖 `/mnt/user`，阵列停止时仍能显示状态。
- **持久化**：插件目录在 `/boot/config/plugins/tanknas/`，开机由 `/boot/config/plugins/tanknas.plg` 安装。
- **认证**：继承 Unraid 的 `auth_request`，仅 root 登录；所有写操作再校验会话与 CSRF。
- **VNC 网关**：只监听 `127.0.0.1:6080`，经 nginx `/wsproxy/6080/` 暴露；每台设备一个随机 token，VNC 自身密码仍然生效。
- **文件安全**：根白名单 + `realpath` 校验；软链接指向白名单外会被拒绝。

### 目录

```
/boot/config/plugins/tanknas.plg        插件描述（开机安装）
/boot/config/plugins/tanknas/
├── app/                                控制台源码（经符号链接提供）
├── app/vnc/                            noVNC 1.5.0 静态资源
├── app/{devices-watch,vnc-gateway}.php 设备守护 / VNC WebSocket 网关
├── scripts/{start,guard,share-sizes,tailscale-watch,tailscale-net,devices-watch,vnc-gateway}.sh
├── tanknas.cron                        合并进 /etc/cron.d/root
├── config.json                         控制台设置（不含密码）
├── devices.json                        局域网设备 / WoL / VNC（0600，含设备 token）
├── tailscale/{tailscale,tailscaled}    静态二进制 1.102.2
├── tailscale/state/                    tailscaled.state（节点密钥）
├── cache/share-sizes.json              共享容量快照
└── backup/                             改造前快照/说明

/usr/local/emhttp/plugins/tanknas       → /boot/config/plugins/tanknas/app
/usr/local/sbin/{tailscale,tailscaled}  开机从闪存复制
/var/tmp/tanknas/{jobs,thumbs,zips,uploads}
/var/log/tanknas/                       安装/审计/各服务日志
```

---

## 首次安装 / 更新

### 前置
- Unraid 6.12.x（已在 6.12.13 验证）
- SSH 已启用（root）
- 闪存剩余空间 > 150 MB（Tailscale 73 MB + 视频封面 ffmpeg 包 40 MB + noVNC 约 1.6 MB）

### 部署（在开发机执行）

```bash
cd /home/xgx/nass
tools/deploy.sh                 # 上传 app/scripts/cron/plg 并执行 start.sh
```

首次安装后 `start.sh` 会建立符号链接、注册 cron、修复 DNS 并启动 Tailscale。也可以在 Unraid 插件页确认 `tanknas` 已安装。

### Tailscale 组件

```bash
tools/fetch_tailscale.sh        # 下载并校验 1.102.2 静态包
tools/install_tailscale.sh      # 上传二进制、启用并启动 tailscaled
```

若 `config.json` 里 `tailscale.enabled=false`，可在控制台“系统 → 远程访问”打开开关。

### 手动安装 .plg

```bash
scp tanknas.plg root@192.168.31.99:/boot/config/plugins/
ssh root@192.168.31.99 '/usr/local/sbin/plugin install /boot/config/plugins/tanknas.plg'
```

卸载：

```bash
ssh root@192.168.31.99 '/usr/local/sbin/plugin remove tanknas.plg'
```

卸载会把数据目录移动到 `/boot/config/plugins-removed/tanknas-<时间戳>/`，不会直接删除。

---

## Tailscale 登录（一次性）

1. 打开控制台 → **系统 → 远程访问**。
2. 点“连接 Tailscale”，页面会显示授权链接；或在 NAS 上执行：
   ```bash
   /usr/local/sbin/tailscale --socket=/var/run/tailscale/tailscaled.sock up --hostname=tanknas --accept-dns=false --netfilter-mode=off
   ```
3. 在任意设备打开授权链接，用 tailnet 账号登录。
4. 状态变为 `Running` 后，获得 `100.x` 地址与 `tanknas.example-tailnet.ts.net`。

节点上线后，`tailscale-net.sh` 会添加一条 DNAT 规则，把 tailnet 的 `:80` 转发到 `192.168.31.99:80`。**DNAT 保留原始 100.x 源地址**，因此 Unraid 的登录校验仍然生效；如果直接用 `tailscale serve` 反代到 127.0.0.1，会触发 Unraid 的 localhost 信任而绕过登录，所以没有采用。

Tailscale 状态保存在闪存，重启后自动恢复，不需要重复登录。auth key（如使用）也只保存在 NAS 本地 `config.json`。

---

## 安全说明

- 控制台与 Unraid webGUI 同一认证面：**仅 root**。
- 所有 POST 需通过 Unraid 全局 `csrf_token`；前端另带 `X-TN-CSRF` 头。
- API 只接受白名单根目录内的路径；软链接逃逸会被拒绝。
- Docker 容器 ID/名称经过正则校验；命令通过 `escapeshellarg` 传参。
- 文件删除不可撤销，UI 强制二次确认；电源操作需输入 `REBOOT` / `SHUTDOWN`。
- 操作审计写入 `/var/log/tanknas/audit.log`（2 MB 轮转）。
- 远程经 Tailscale 暴露 webGUI 端口；SMB/SSH 不会自动暴露到 tailnet。OpenList 网关 5244 绑定 0.0.0.0，LAN 与 tailnet 均可达，由 OpenList 自身登录保护（不经过 Unraid 认证）。
- VNC 网关不直接监听局域网；`devices.json` 含设备 token，权限 0600，不要外传。
- Tailscale ACL 默认允许同一 tailnet 的设备；如需限制，请在 Tailscale 管理台配置 ACL。

---

## 维护

```bash
# 查看状态
ssh root@192.168.31.99 'tail -50 /var/log/tanknas/install.log; \
  tail -30 /var/log/tanknas/tailscale.log; \
  /usr/local/sbin/tailscale --socket=/var/run/tailscale/tailscaled.sock status'

# 重新计算共享容量（约 1–2 分钟）
curl -s -X POST http://127.0.0.1/plugins/tanknas/api.php?action=shares.refresh \
  -d "csrf_token=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')"

# 重新应用插件（开机同路径）
/usr/local/sbin/plugin install /boot/config/plugins/tanknas.plg forced

# 重启控制台后端（无需重启 NAS）
pkill -f 'tanknas/app/jobs/worker.php'; /bin/bash /boot/config/plugins/tanknas/scripts/start.sh
```

- DNS：`guard.sh` 每 10 分钟检查，缺失时写入 `192.168.31.1` / `223.5.5.5`。
- Tailscale：`tailscale-watch.sh` 每 5 分钟确保 daemon 在线；状态保存在闪存。
- 共享容量：每日 03:30 自动统计；也可在存储页手动刷新。
- 任务/上传临时文件由 `guard.sh` 清理；媒体缩略图位于 SSD，上限 20 GB，按 LRU 清理。
- 设备守护：`devices-watch.sh` 每 20 秒探测；VNC 网关：`vnc-gateway.sh`。`guard.sh` 每 10 分钟检查，挂掉自动拉起。
- 电源控制：插座密码/token 存在 `devices.json`（0600），API 返回打码；断电重启会写审计日志。
- 日志：`/var/log/tanknas/{devices,devices-watch,vnc-gateway}.log`。
- 网盘备份：OpenList 后台 http://192.168.31.99:5244 ，配置 `cloud-backup.conf`，日志 `/var/log/tanknas/cloud-backup.log`（详见 [网盘挂载与备份](docs/CLOUD-BACKUP.md)）。

更多： [架构](docs/ARCHITECTURE.md) · [API](docs/API.md) · [运维手册](docs/OPS.md) · [设备 / WoL / VNC](docs/DEVICES.md) · [死机强制重启](docs/POWER.md) · [摄像头 NAS（500G 池）](docs/CAMERA-NAS.md) · [网盘挂载与备份](docs/CLOUD-BACKUP.md)

---

## 交付时的额外修复

- **DNS**：NAS 原本没有 nameserver，已由 `guard.sh` 修复并每 10 分钟巡检。
- **系统时钟**：RTC 比真实时间快约 8 小时 41 分（且 NTP 未运行）。已用阿里云 NTP 校正，并在 `start.sh` 中加入启动时检查；`ntpq -p` 显示已同步。
- **闪存/DNS/端口** 均未引入公网暴露；Tailscale 只转发 80/443 到现有 nginx。

## 已知限制

- Unraid 6.12 的 webGUI 仅 root 可登录，因此控制台没有独立的多用户/权限体系。
- 不做回收站；删除是永久的（有二次确认）。
- 不修改阵列、共享、SMB、用户、Docker 配置；相关修改请使用 Unraid 原生页面（控制台提供链接）。
- 共享容量依赖 `du`，超大目录首次统计需要时间；数据每日更新。
- 预览依赖浏览器编解码器：MKV/HEVC 等可能只能下载后播放。
- 仅实测 Unraid 6.12.13；升级 7.x 后建议重新执行一次安装并在测试页确认。
- 远程访问需要在首次使用时由你完成一次 Tailscale 授权。
- WoL 依赖目标机 BIOS/网卡开启，且必须是有线；VNC 是明文 RFB，远程请走 Tailscale。
- 强制重启是物理断电，系统正在写盘时使用可能损坏数据；只在确认死机时用。
- 智能插座必须支持局域网 HTTP API；只支持厂商云的插座需要先接 Home Assistant 等桥接。

---

## 开发与测试

```bash
tools/deploy.sh                         # 部署到 NAS（app 实时更新）
python3 tools/test_api.py               # 文件后端端到端测试（需 SSH 隧道）
python3 tools/tunnel.py 18080           # 127.0.0.1:18080 → NAS:80（localhost 免登录，仅用于测试）
python3 tools/make_preview.py           # 生成 /tmp/tnpreview 的 file:// 预览
tools/shot.sh 'file:///tmp/tnpreview/index.html#/dashboard' /tmp/dash.png 1440 1000
```

测试通道利用 Unraid 对 127.0.0.1 的信任，仅用于开发；真实外部访问仍走登录。

## 许可

MIT（见 [LICENSE](LICENSE)）。 bundled 的第三方组件遵循其上游许可：Tailscale（BSD-3-Clause）、noVNC（MPL-2.0）、rclone（MIT）、OpenList（AGPL-3.0，独立容器运行）、python-build-standalone（PSF/上游许可）。校园网 Srun 协议实现为对本校门户的互操作客户端，请遵守你所在学校的使用条款。

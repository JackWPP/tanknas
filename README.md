# TankNAS

> **把 Unraid 变成类群晖的家庭数据中心控制台。** 零依赖单页前端 + 单入口 PHP API，跑在 Unraid 自带的 PHP-FPM 上；不引入额外 Web 服务，远程访问走原生 Tailscale。仓库按「任意 AI Agent 克隆后即可接管并改造自己的 Unraid」组织。

![License](https://img.shields.io/badge/license-MIT-blue) ![Unraid](https://img.shields.io/badge/Unraid-6.12.x-orange) ![PHP](https://img.shields.io/badge/PHP-8.2-777bb4) ![Frontend](https://img.shields.io/badge/frontend-zero--dep%20ES%20modules-success)

- **零依赖**：前端原生 ES module，无构建、无 CDN、无框架；后端 PHP 零第三方库。
- **不加重负担**：复用 Unraid 现有 nginx / PHP-FPM；静态文件从闪存经符号链接提供；阵列停止时控制台仍可用。
- **安全继承 Unraid**：仅 root 登录，`auth_request` + 全局 CSRF；远程只经 Tailscale，不开公网端口。
- **后台化**：删除/复制/打包/索引/备份都是后台 job，关网页不影响；下载中心统一管理。
- **Agent-ready**：[AGENTS.md](AGENTS.md) 提供接管入口与「改造你自己的 Unraid」站点常量清单。

---

## 界面一览

| 概览 | 文件 |
|---|---|
| ![概览](docs/screenshots/dashboard.png) | ![文件](docs/screenshots/files.png) |
| **媒体库**（文件夹树 / 日期筛选 / 灯箱） | **监控回放**（可缩放时间轴 / 分段连播） |
| ![媒体](docs/screenshots/media.png) | ![监控](docs/screenshots/camera.png) |
| **下载中心**（后台打包 / 自动下载 / 去重） | **网盘备份**（百度/夸克增量 / 告警 / 远端浏览） |
| ![下载中心](docs/screenshots/downloads.png) | ![网盘备份](docs/screenshots/cloud.png) |
| **校园网认证**（深澜 Srun / 断网自动重连） | **设备**（WoL / VNC / 智能插座断电） |
| ![校园网](docs/screenshots/campus.png) | ![设备](docs/screenshots/devices.png) |

更多：[存储](docs/screenshots/storage.png) · [媒体灯箱](docs/screenshots/media-lightbox.png) · [媒体移动端](docs/screenshots/media-mobile.png) · [购物车](docs/screenshots/cart.png) · [上传队列](docs/screenshots/uploads.png) · [VNC](docs/screenshots/vnc.png) · [Unraid 顶部入口](docs/screenshots/unraid-entry.png)

---

## 功能

| 模块 | 能力 |
|---|---|
| 概览 | CPU/内存/网络/磁盘 IO 实时曲线，系统体检（校验盘/容量/温度/SMART/DNS/Tailscale），存储/容器/通知/日志摘要 |
| 存储 | 阵列与缓存池用量、磁盘卡片、SMART 详情、共享容量/缓存策略/SMB 安全/读写名单 |
| 文件 | 浏览/列表/网格/缩略图，图片/视频/音频/PDF/文本/压缩包预览，全局上传队列（文件夹/暂停续传），Range 下载，新建/重命名/复制/移动/删除/压缩/解压/搜索 |
| 媒体 | 多级文件夹树、年/月/日筛选、10 万级 SQLite 索引、分页懒加载、灯箱预加载、RAW 内嵌预览、视频封面/时长、SSD 缩略图缓存 |
| 监控 | 小米摄像头 NAS 录像：多机位、日期条、可缩放时间轴、分段连播/跨天续播、整天打包、增量索引（8 万段不卡） |
| 应用 | Docker 容器列表/资源占用/启停/日志/详情/镜像 |
| 设备 | 局域网清单、在线/延迟、WoL、离线自动唤醒、LAN 扫描、noVNC 远程桌面、智能插座强制重启/卡死自动重启 |
| 下载中心 | 文件夹/多选/购物车/监控整天统一后台打包，完成自动下载、去重复用、取消/重试、TTL 与容量清理 |
| 网盘备份 | OpenList(WebDAV) + rclone 增量 copy 到百度/夸克，跳过损坏空文件，失败告警，管理页开关/手动/配置/远端/日志 |
| 校园网 | 深澜 Srun 认证搬到 NAS（便携 python），号池轮换断网自动重连，管理页状态/登录/号池/日志 |
| 系统/设置 | 硬件/网络/Tailscale 管理、syslog/审计、通知、计划任务、重启/关机、主题/缓存/诊断包 |

---

## 架构

### 请求与组件

```mermaid
flowchart LR
  B["浏览器<br/>LAN / Tailscale"] --> N["Unraid nginx :80<br/>auth_request 会话校验"]
  N --> S["静态 SPA<br/>/plugins/tanknas/<br/>闪存 symlink"]
  N --> A["api.php 单入口<br/>PHP-FPM (root)"]
  A --> L["lib/* 按路由懒加载<br/>(无 OPcache, 省解析)"]
  L --> P["/proc · emhttp *.ini"]
  L --> C["smartctl / sensors<br/>docker / tailscale CLI"]
  A --> W["jobs/worker.php<br/>后台任务 · 2 槽并发闸"]
  G["start.sh / guard.sh<br/>cron 保活"] --> D["守护进程<br/>devices-watch · vnc-gateway<br/>campus · tailscaled"]
```

### 存储分层（SSD 真正干活）

```mermaid
flowchart TB
  subgraph FLASH["闪存 /boot（持久 · 无 exec 位）"]
    F1["app / scripts / 凭据 0600"]
    F2["静态包 tailscale·ffmpeg·python·rclone"]
  end
  subgraph TMP["tmpfs /var/tmp（重启丢）"]
    T1["jobs · uploads · 下载注册表"]
  end
  subgraph SSD["SSD 缓存池 /mnt/cache"]
    S1[".tanknas-media<br/>缩略图 · SQLite 索引 · zips"]
    S2["docker.img · appdata · domains"]
    S3["写缓存共享 (useCache=yes)"]
  end
  subgraph ARR["阵列 /mnt/user（parity 保护）"]
    A1["照片 / 视频 / 备份数据"]
  end
  CAM["camera 池 /mnt/camera<br/>监控录像"]
  F2 -->|开机解压到 tmpfs| TMP
  S3 -->|mover 每日搬回| A1
```

### 远程访问：DNAT 保留源地址

```mermaid
flowchart LR
  T["tailnet 设备 100.x"] --> TS["tailscale0"]
  TS -->|"DNAT :80 → NAS LAN IP<br/>保留原始源地址"| NG["nginx auth_request"]
  NG --> OK["仍需 Unraid 登录 ✔"]
  X["tailscale serve → 127.0.0.1"] -.->|"localhost 受信<br/>绕过登录 ✘ 不采用"| BAD["安全隐患"]
```

深入：[架构说明](docs/dev/ARCHITECTURE.md) · [API 参考](docs/dev/API.md) · [性能基准](docs/dev/BENCHMARKS.md)

---

## 快速开始

前置：Unraid 6.12.x、SSH root 可达、闪存余量 >150MB。

```bash
git clone https://github.com/JackWPP/tanknas.git && cd tanknas
cp tools/.nas.env.example tools/.nas.env   # 填你的 NAS host/user/key（gitignore）
bash tools/deploy.sh                      # 上传 + start.sh（符号链接/cron/守护）
python3 tools/tunnel.py 18080             # 仅测试用 localhost 通道
bash tools/verify_downloads.sh            # E2E + 回归 + UI 断言
```

浏览器开 `http://<NAS_IP>/TankNAS`（或 Unraid 顶部 TankNAS 按钮）。账户 = Unraid root。
Tailscale 首次需在「系统 → 远程访问」完成一次授权；状态存闪存，重启不丢。

**改造你自己的 Unraid**：见 [AGENTS.md](AGENTS.md) 的站点常量清单（NAS IP/DNS、Tailscale 名、媒体根、监控根、校园网门户、共享 cache/mover 等，逐项给出文件位置）。

---

## 文档分级

| 级别 | 位置 | 内容 |
|---|---|---|
| L0 入口 | [README](README.md) / [AGENTS](AGENTS.md) | 产品 / Agent 接管 |
| L1 使用 | [docs/guide/](docs/guide/) | [下载中心](docs/guide/DOWNLOADS.md) · [设备/WoL/VNC](docs/guide/DEVICES.md) · [强制重启](docs/guide/POWER.md) |
| L2 运维 | [docs/ops/](docs/ops/) | [运维手册](docs/ops/OPS.md) · [网盘备份](docs/ops/CLOUD-BACKUP.md) · [摄像头池](docs/ops/CAMERA-NAS.md) |
| L3 开发 | [docs/dev/](docs/dev/) | [架构](docs/dev/ARCHITECTURE.md) · [API](docs/dev/API.md) · [基准](docs/dev/BENCHMARKS.md) |

完整地图与阅读路径：[docs/README.md](docs/README.md)。

---

## 安全边界

- 认证继承 Unraid（仅 root）；所有 POST 校验全局 CSRF + Origin；不关 `auth_request`、不开公网端口。
- 文件操作限白名单根 + `realpath`；软链接逃逸拒绝；内联输出走 MIME 白名单防存储型 XSS。
- 删除不可撤销、断电重启是物理断电：UI 二次确认（FORCE/REBOOT/SHUTDOWN）+ 审计日志。
- 凭据/密钥只存 NAS 闪存 0600，**绝不入 git**；`.nas.env`/`accounts.json`/`rclone.conf` 等已 gitignore。
- 测试隧道利用 localhost 受信，**仅开发**，不暴露到 LAN/公网。
- cache 池单盘无 parity：docker/appdata/VM 放 SSD 换速度，重要数据请另有备份。

## 已知限制

- Unraid 6.12 WebGUI 仅 root，故无独立多用户体系；仅实测 6.12.13，7.x 需重装验证。
- 不做回收站；不做视频转码/HLS、HEIC 解码、RAW 去马赛克；预览依赖浏览器编解码。
- 共享 cache/mover 由 Unraid emhttp 掌控，请在原生 UI 调整（手改 var.ini 会被回写）。
- WoL 需目标 BIOS/网卡开启且有线；VNC 明文 RFB，远程请走 Tailscale。

## 许可

MIT（见 [LICENSE](LICENSE)）。bundled 第三方组件遵循上游许可：Tailscale(BSD-3)、noVNC(MPL-2.0)、rclone(MIT)、OpenList(AGPL-3.0，独立容器)、python-build-standalone(上游)。校园网 Srun 客户端为对本校门户的互操作实现，请遵守学校使用条款。
# AGENTS.md — 接管本仓库并改造你自己的 Unraid

> 面向 AI Agent / 二次开发者。目标：克隆本仓库后，无需原作者即可理解、部署、验证，并把它适配到**你自己的** Unraid NAS。
> 人类读者请先看 [README.md](README.md)；架构细节看 [docs/dev/ARCHITECTURE.md](docs/dev/ARCHITECTURE.md)。

## 0. 这是什么

TankNAS = 跑在 **Unraid 自带 PHP-FPM（root）** 上的类群晖管理控制台：零依赖单页前端（原生 ES module，无构建/无 CDN）+ 单入口 PHP API（`plugin/app/api.php`）+ PHP CLI 后台 worker。远程访问用 NAS 原生 Tailscale（DNAT 保留源地址，不绕过 Unraid 登录）。不引入额外容器/Web 服务（网盘备份的 OpenList 容器除外）。

功能面：概览/存储/文件/媒体/监控回放/Docker/局域网设备(WoL/VNC/智能插座断电)/用户/系统/设置/下载中心/网盘备份/校园网认证。

## 1. 接管第一步（部署到你的 NAS）

1. 读 `README.md` + `docs/dev/ARCHITECTURE.md` + `docs/ops/OPS.md`。
2. `cp tools/.nas.env.example tools/.nas.env`，填你的 NAS `NAS_HOST/NAS_PORT/NAS_USER`；认证推荐 SSH key（`NAS_KEY`），过渡期可用 `NAS_PASS`。**`.nas.env` 已 gitignore，绝不提交。**
3. 前置：Unraid 6.12.x、SSH root 可达、闪存余量 >150MB（Tailscale/ffmpeg/python 静态包）。
4. `bash tools/deploy.sh` —— 上传 app/scripts/campus/plg/cron 并执行 `start.sh`（建符号链接、注册 cron、修 DNS、起守护）。
5. 验证：`bash tools/verify_downloads.sh`（下载中心 E2E + 旧 API 回归 + UI 截图/DOM 断言）、`python3 tools/test_api.py`、`python3 tools/test_media.py`。需先 `python3 tools/tunnel.py 18080`（localhost 受信通道，仅测试用）。
6. 浏览器开 `http://<NAS_IP>/TankNAS`（或 Unraid 顶部 TankNAS 按钮）。账户=Unraid root。

## 2. 仓库地图

```
plugin/app/            控制台源码（部署到闪存后经符号链接提供）
  api.php              单入口 + 路由表 + 路由→lib 懒加载表
  lib/*.php            各子系统；每个 lib 自包含（require_once 跨库依赖）
  jobs/worker.php      后台任务 worker（flock 槽并发闸 cap=2）
  jobs/dispatch.php    排队 job 唤醒（guard 兜底）
  assets/js/           前端 ES module；pages/*.js 每页 mount(view,ctx)
  campus/              校园网 Srun 认证（srun.py 协议 + buct_auth.py 守护，便携 python 跑）
plugin/scripts/        start/guard/各守护包装脚本（开机自愈 + 保活）
plugin/tanknas.plg     Unraid 插件描述（开机安装/卸载）
plugin/config.default.json  控制台默认配置
tools/                 deploy/remote(SSH)/tunnel/测试/截图
docs/                  ARCHITECTURE/API/OPS/DEVICES/POWER/DOWNLOADS/CLOUD-BACKUP/CAMERA-NAS
```

## 3. 改造你自己的 Unraid：站点常量清单

以下是**原作者站点**的值，适配时按需改（grep 定位）：

| 常量 | 位置 | 说明 |
|---|---|---|
| NAS LAN IP | `tools/.nas.env`、`plugin/scripts/tailscale-net.sh`(DNAT `--to-destination`)、`plugin/scripts/guard.sh`(DNS) | 改成你的 NAS IP / 路由 DNS |
| LAN 网段/DNS | `guard.sh`、`actions.php dns.repair` | 默认 192.168.31.1 / 223.5.5.5 |
| Tailscale 主机名 | `config.json tailscale.hostname` | MagicDNS 名随之变 |
| 媒体根/缓存目录 | `config.default.json media.roots/cache_dir` | 默认 /mnt/user、/mnt/cache/.tanknas-media |
| 监控录像根 | `config.json camera.roots` | 默认 /mnt/camera（小米布局自动识别） |
| 校园网门户 | `plugin/campus/srun.py` `PORTAL_BASE/AC_ID/N/TYPE` | 默认北化 tree.buct.edu.cn；换学校改协议常量 |
| 校园网凭据 | NAS 闪存 `campus/accounts.json`（**不进仓库**） | 参考 `campus/accounts.example.json` |
| 设备清单 | 无种子（空列表） | 设备页/LAN 扫描自行添加 |
| 共享 cache/mover | Unraid 原生 UI | emhttp 掌控，**不要**手改 var.ini（会被回写）；持久化用 `/boot/config/mover.cfg` |

## 4. 工程约定（改代码前必读）

- PHP 零第三方依赖；lib 必须自包含（`require_once` 自己的跨库依赖），api.php 按路由懒加载（无 OPcache）。
- 前端零构建；所有插值用 `ui.esc()`；页面导出 `mount(view, ctx)` 返回 `{refresh, destroy}`。
- 状态文件原子写：`tn_write_json`(tmp+rename) 或 flock c+ 读改写；**读侧用 `tn_read_json_shared`(LOCK_SH)** 配对写侧 LOCK_EX，避免截断竞态。
- 后台重 IO job 走 `tn_job_new` + worker + 2 槽并发闸；新增重类型要加进 `tn_job_heavy()`。
- 路径安全：`tn_safe_path/tn_safe_entry` 白名单根 + realpath；内联输出走 `tn_output_file` 的 MIME 白名单（防存储型 XSS）。
- 写操作写 `tn_audit`；删除/电源需二次确认（UI 输入 FORCE/REBOOT 等）。
- 凭据/密钥一律闪存 0600、**绝不入 git**（见 .gitignore）。

## 5. 安全边界（不要越界）

- 认证继承 Unraid（仅 root）；不要为便利关掉 auth_request / 开放公网端口 / 用 tailscale serve 反代 127.0.0.1（会绕过登录）。
- 测试隧道 `tunnel.py` 利用 localhost 受信，**仅开发**；不要把它暴露到 LAN/公网。
- 删除不可撤销、断电重启是物理断电：保持二次确认与审计。
- 不要提交 `.nas.env`、`campus/accounts.json`、`openlist.env`、`rclone.conf`、tailscale state、任何私钥/密码。

## 6. 验证清单（改动后）

- `php -l` 所有改动的 PHP（NAS 上：`/usr/bin/php -l`）。
- `bash tools/verify_downloads.sh` 全绿；`test_media.py` OK。
- 改了路由/懒加载：跑全 GET 路由冒烟，grep `php-errors.log` 无 `undefined function`。
- 改了守护：`guard.sh`/`start.sh` 幂等，重启后自愈。
- UI 改动：`tools/shot.sh '<url>#/<page>' out.png` 截图目检。
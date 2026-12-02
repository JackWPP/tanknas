# 架构说明

## 1. 组件

| 组件 | 位置 | 说明 |
|---|---|---|
| Unraid nginx | `/etc/nginx` | 已有服务；全局 `auth_request /auth-request.php` 保护除 127.0.0.1 外的所有请求 |
| PHP-FPM | `/var/run/php5-fpm.sock` | 以 root 运行，`auto_prepend_file` 注入全局 CSRF 校验 |
| TankNAS SPA | `/usr/local/emhttp/plugins/tanknas/` → 闪存 `app/` | 纯静态；无构建、无 CDN、无框架 |
| TankNAS API | `app/api.php` + `lib/*.php` | 单入口；读 `/proc`、`/var/local/emhttp`、`smartctl`、`docker`、`tailscale` |
| Worker | `app/jobs/worker.php` | PHP CLI 后台任务（删除/复制/移动/压缩/解压/du/共享容量） |
| tailscaled | `/usr/local/sbin/tailscaled` | 原生 1.102.2；状态在闪存；随机启动 |
| 设备守护 | `app/devices-watch.php` | 20 秒探测 LAN 设备、自动 WoL、状态落 tmpfs |
| VNC 网关 | `app/vnc-gateway.php` | 127.0.0.1:6080；WebSocket ↔ 设备 5900；经 nginx `/wsproxy/6080/` |
| 电源控制 | `app/lib/devices.php` | 智能插座/继电器 HTTP 适配器；强制重启、卡死自动重启 |
| 插件 | `/boot/config/plugins/tanknas.plg` | 开机安装、建立符号链接、注册 cron、启动服务 |

## 2. 请求链路

```
GET /plugins/tanknas/
  → nginx: auth_request 校验 Unraid 会话（无会话 302 /login）
  → 静态 index.html + assets（来自 /boot 的符号链接）
  → ES module app.js → api.php?action=bootstrap
  → API: session_start 读取 unraid_user → session_write_close
  → 路由 → lib 读取数据 → JSON

POST /plugins/tanknas/api.php?action=...
  → Unraid local_prepend.php：校验全局 csrf_token（缺省时返回空 200）
  → API：Origin 校验 + 可选 X-TN-CSRF 头
  → 成功返回 {ok:true,data}; 失败 {ok:false,error}
```

`api.php` 自己也会校验会话；localhost 作为受信任的开发/本机通道（与 Unraid 的规则一致）。

## 3. 启动链路

```
rc.local
  → /usr/local/sbin/plugin install /boot/config/plugins/tanknas.plg
      → 建立 /usr/local/emhttp/plugins/tanknas 符号链接（指向闪存 app）
      → 复制 tailscale/tailscaled 到 /usr/local/sbin（vfat 无可执行位）
      → 后台执行 scripts/start.sh
          → guard.sh（DNS/清理/缩略图）
          → update_cron（cron 可能因插件符号链接尚未建立而延迟 12 秒重试）
          → tailscale-watch.sh（若 enabled）
          → tailscale-net.sh（登录后由 watcher/guard 调用）
          → devices-watch.sh / vnc-gateway.sh（设备页，默认启用）
  → Unraid 原有 emhttp/nginx 正常启动
```

cron（合并进 `/etc/cron.d/root`）：

```
*/10 * * * * guard.sh              # DNS、清理、Tailscale 看护
30 3 * * *  share-sizes.sh         # 共享容量快照
*/5 * * * * tailscale-watch.sh     # daemon 在线与网络规则
# guard.sh 同时检查 devices-watch / vnc-gateway 是否存活
```

## 4. 认证与 CSRF

- **认证**：完全复用 Unraid。`/boot/config/plugins/tanknas/app` 下的静态资源同样受 nginx `auth_request` 保护；未登录访问会 302 到 `/login`。
- **授权**：Unraid 6.12 只有 root 能登录 WebGUI，因此控制台等价于管理员面；仍保留 `tn_require_root()` 做防御式检查。
- **CSRF**：Unraid 在 `local_prepend.php` 对所有 POST 强制 `csrf_token`（来自 `/var/local/emhttp/var.ini`），不匹配时退出并返回空 200。前端从 `bootstrap` 取得 token，随表单字段提交，同时带 `X-TN-CSRF` 头供后端二次校验；遇到空响应会刷新 token 重试一次。
- **Origin**：POST 若带 `Origin`，必须与 `Host` 同源。

## 5. 文件安全模型

- 允许根：`/mnt/user`、`/mnt/cache`、`/mnt/disk1`、`/mnt/disk2`（可写）；`/boot`、`/var/log`（只读）。
- `tn_safe_path()`：规范化 → `realpath` → 必须位于某个根内；写操作再校验根可写且不在 `/boot`。
- `tn_safe_entry()`：用于删除/重命名，校验父目录并将最后一个组件视为条目本身（不跟随符号链接），因此可以删除“指向外部”的链接本身，但不能通过它读写外部内容。
- 上传临时目录建在目标目录下的 `.tn-upload-<id>`（同一文件系统，完成后 `rename` 原子落盘）；分片按偏移写入，支持重试。
- 命令一律以数组 + `escapeshellarg` 执行；容器标识、磁盘设备名等有正则白名单。
- 删除、电源等写操作写 `audit.log`。

## 6. 后台任务

- API 创建 job（JSON 状态 + spec），`exec` 启动 `worker.php`，worker 通过 `flock` 原子更新状态。
- 进度字段：`status/progress/done/total/message/result/error`；前端任务面板每 900 ms 轮询，完成后 toast，并可下载 zip 结果。
- 取消：写入 `cancelled` 并 `SIGTERM` worker；worker 在文件循环之间检查状态。
- 任务目录在 tmpfs；`guard.sh` 清理超过 24 小时的状态和 6 小时的上传目录。

## 7. Tailscale 设计

### 为什么用原生二进制
- 不依赖 Docker/阵列，开机即可用；
- 比容器少一层网络，节点直接拥有 100.x 地址；
- 版本固定 1.102.2，与 tailnet 客户端一致；状态在闪存，重启不需要重新登录。

### 为什么不是 `tailscale serve` 到 127.0.0.1
Unraid 的 nginx 配置了 `satisfy any; allow 127.0.0.1; auth_request ...`。任何来自 localhost 的请求都会**跳过登录**。`tailscale serve` 在 NAS 本地反代到 `127.0.0.1:80`，会把所有远端用户伪装成本机，导致整个 webGUI（文件、Docker、终端）无需登录即可访问。

因此采用 **DNAT 保留源地址**：

```
iptables -t nat -A PREROUTING -i tailscale0 -p tcp --dport 80 \
  -j DNAT --to-destination 192.168.31.99:80
```

远端 100.x 的源地址不变，nginx 的 `auth_request` 照常生效；nginx 仍只监听原 LAN 地址，无需修改 Unraid 配置。规则由 `tailscale-net.sh` 在登录后及每 10 分钟幂等维护，卸载时删除。

### 网络
- `tailscaled --port=41641`，kernel TUN 模式，`netfilter-mode=off`（Unraid 的 legacy iptables 缺少 MARK 扩展，Tailscale 自带的 filter 规则会报错；本机无防火墙，DNAT 规则由插件自己维护）；
- `--accept-dns=false`，DNS 由 `guard.sh` 管理，避免 tailnet DNS 影响 NAS 解析；
- 不启用 subnet router / exit node；
- 首次登录可用授权链接（推荐）或 `tailscale.authkey`（可选，保存在闪存）。

## 7.1 媒体子系统（v1.2）

- **缩略图管线**：`lib/media.php` + `lib/exif.php`。
  - `tiny` 256px：JPG 优先提取 EXIF 内嵌缩略图（约 0.02–0.05 s）；RAW 优先提取内嵌小预览再 `cwebp`；无内嵌时 `cwebp -resize 256`。
  - `card` 512px / `preview` 1280px：`cwebp`（`nice/ionice`）或 GD 回退；RAW 预览是相机内嵌 JPEG，不做去马赛克。
  - 缓存目录：`/mnt/cache/.tanknas-media/thumbs`；键含 path+mtime+size+tier；先写临时文件再 rename。
  - 全局最多 2 个生成槽；命中缓存不走锁；ETag/Last-Modified/304 + `immutable`。
- **媒体索引**：SQLite WAL（`/mnt/cache/.tanknas-media/db/media.sqlite`）。`media.scan` 后台 job 只读元数据；目录 mtime 未变则跳过；支持取消；全量重建在事务中完成，旧索引在提交前保持可读。
- **文件夹树**：`media_folders` 表由媒体目录向上补齐祖先并做子树汇总，包含 `total/images/raws/videos/bytes/min_taken/max_taken/cover/cover_kind/has_children`；`media.tree` 只返回直接子节点，前端按需展开；扫描结束后重建，迁移时自动构建。
- **日期桶**：`media.taken_ym/taken_ymd`（本地时区）+ 索引；`media.facets` 返回年/月/日计数并缓存 60 秒；日期筛选仍使用 `from/to` Unix 秒。
- **视频**：`media_video` 表保存 duration/width/height/codec；`media.poster` 用静态 ffmpeg 抽 640px JPEG（`-ss` 1 秒，失败回退 0 秒），缓存键含 mtime，ETag/304；不转码。
- **静态 ffmpeg**：闪存 `bin/ffmpeg.tar.xz`（SHA256 `abda8d77…`），`start.sh` 解压出 ffmpeg 到 `/usr/local/sbin`；因为 `/boot` 的 `fmask=0177` 不能直接执行。
- **媒体页**：`pages/media.js`，文件夹树 + 面包屑 + 文件夹卡片 + 年/月/日筛选 + 120 条分页；网格只加载 tiny；灯箱加载 1280 preview 并预加载相邻项；URL 保存 dir/kind/from/to/q/sort。
- **目录分页**：`files.list` 支持 `offset/limit/type`，目录树缓存 8 秒，避免 1,286 项整表返回。
- **兼容**：`media.albums` 保留；`media.items` 默认参数保持旧行为；新表/列可安全回滚。
- **限制**：视频不做转码/HLS；HEIC 无解码；极少数手机 DNG 没有内嵌预览，UI 回落图标。

## 7.2 全局购物车、上传与打包（v1.3）

- **购物车**：`assets/js/cart.js`，localStorage `tn-cart-v1`，按路径去重，最多 5,000 项；跨页面/跨标签页同步；服务端不存购物车。
- **购物车抽屉**：`assets/js/cart-ui.js` + 顶栏 `#cart-btn`；单文件直下，多文件/文件夹调用 `files.zip`。
- **上传队列**：`assets/js/transfers.js` + `transfers-ui.js`，单例、并发 2、跨 SPA 页面继续；保留 `webkitRelativePath`，用 `files.mkdir` 创建目录；支持暂停/继续/重试/取消。
- **续传**：`files.upload.status` 返回 received/size/target；前端用 `upload_id` 从已收字节继续；只保证当前标签页生命周期，刷新后不恢复 File 对象。
- **媒体刷新**：`media.refresh` 以目标目录为 root、`force=true` 重扫（包括子目录），更新 `media`/`dirs`/`media_folders`，供媒体页上传后刷新。
- **ZIP**：`tn_zip_dir()` 优先 `/mnt/cache/.tanknas-media/zips`；媒体文件 `CM_STORE`；预检 50 GB/磁盘余量/回退 2 GB；`jobs.download` 读取 job result 的文件路径；guard 24h/20GB 清理。
- **性能**：媒体索引新增 dir/taken、taken_ym/dir 复合索引；`tn_list_dir` 缓存持久化到 `/mnt/cache/.tanknas-media/cache/dircache`（mtime + 600 秒 TTL）；媒体计数缓存 30 秒、日期缓存 60 秒。

## 7.3 局域网设备、WoL 与 VNC（v1.5）

- **清单**：`/boot/config/plugins/tanknas/devices.json`（0600），字段包括 IP/MAC/广播/端口/自动唤醒/VNC。首次访问时若文件不存在，会种入 `.197` 并生成随机设备 token。
- **状态**：`devices-watch.php` 每 20 秒对每台设备 ping（失败时按需 TCP），可选检查 VNC 端口；结果写 `/var/tmp/tanknas/devices/state.json`。在线变化、唤醒写 `/var/log/tanknas/devices.log`。
- **WoL**：PHP `sockets` 扩展构造 6×`FF` + 16×MAC，发往 `255.255.255.255`、网段广播、设备 IP、可选自定义广播；端口为设备 `wol_port` 与 9。自动唤醒在离线 60 秒后触发，默认冷却 600 秒，连续 4 次失败后提升到 30 分钟。
- **VNC**：noVNC 1.5.0 静态资源在 `app/vnc/`，由 nginx 静态提供（同样受 `auth_request` 保护）。浏览器连接 `vnc/vnc.html?path=wsproxy/6080/websockify/<token>`；nginx 自带的 `location ~ /wsproxy/(.*)$` 把连接转到 `127.0.0.1:6080`，WebSocket Upgrade 头已由 Unraid 配置好。
- **网关**：`vnc-gateway.php` 只绑定 `127.0.0.1:6080`；`pcntl_fork` 每连接一个子进程，最多 8 个并发；校验 `devices.json` 中的 token 与 `vnc_enabled`，只允许连接已登记设备，不是开放代理。VNC 密码（x11vnc `-rfbauth`）仍然生效。
- **鉴权**：`/wsproxy/` 继承 nginx 全局 `auth_request`；未登录的浏览器会 302 到 `/login`。token 只在 `devices.vnc` 打开时下发，`devices.list` 不返回。
- **扫描**：`devices.scan` 对 NAS 所在 `/24` 用 `xargs -P 64` 并行 ping，再读 `ip neigh`；结果由前端一键加入清单。
- **守护**：`start.sh` 启动两个脚本；`guard.sh` 每 10 分钟检查 PID/端口，挂掉重启；`.plg` 卸载时停止。
- **边界**：仅 IPv4；WoL 需要同一二层且目标 BIOS/网卡开启；VNC 是明文 RFB，远程走 Tailscale；noVNC 在 Celeron 上可用但不适合高帧率 4K 桌面。

## 7.4 死机强制重启 / 电源控制（v1.6）

- **背景**：WoL 只能唤醒 S3/S4/S5，无法复位卡死的系统；需要带外断电。
- **适配器**：`tn_power_url()` + `tn_power_http()` 支持 Tasmota、Shelly Gen1/Gen2、ESPHome、通用 HTTP；状态解析支持 JSON/纯文本。
- **强制重启**：`devices.power.cycle` → 读状态 → 断电 → `off_delay`（默认 6 秒）→ 上电 → 等 2 秒 → 魔术包；结果写 `devices.log` 和 `audit.log`。前端要求输入 `FORCE`。
- **自动重启**：`devices-watch.php` 中，设备离线 ≥ `cycle_after`、插座状态为开、WoL 已尝试 ≥2 次时，执行一次断电重启；`max_cycles` 限制每个离线周期的次数；成功后 `power_cycles++`，上线清零；两次尝试至少间隔 300 秒。
- **联动**：`auto_wake` 时如果插座状态为关，先上电再 WoL；手动“唤醒”同样会先上电。
- **状态**：`tn_device_probe()` 会读取插座状态（2.5 秒超时），写入 state 的 `power_state`/`power_on`；设备卡显示开/关/未知。
- **安全**：`devices.json` 0600 保存 Basic 密码/Bearer token，`devices.list` 只返回 `pass_set`/`token_set`；强制重启是物理断电，页面有风险提示。
- **看门狗兜底**：`tools/enable_hang_recovery_197.sh` 开启 `kernel.panic=10`、hard/soft lockup panic，并尝试 `sp5100_tco`/`softdog` + systemd `RuntimeWatchdogSec=30s`；只能兜内核/用户态卡死，整机死锁仍需智能插座。
- **边界**：插座必须支持局域网 HTTP API；只支持云的插座需 HA 等桥接；断电重启可能损坏正在写入的数据。

## 7.5 统一下载中心（v1.7）

- **目标**：文件夹 / 多选 / 购物车 / 监控整天四类打包统一到一个「下载中心」，后台打包、完成后自动下载，并提供去重、TTL 与手动管理。
- **注册表**：`lib/downloads.php`，文件 `TN_TMP/downloads.json`（`/var/tmp/tanknas/downloads.json`，0600，`flock` 原子读改写）；结构 `{version, entries:{<job-id>:Entry}, meta:{last_reap}}`。Entry 记录 kind（files/camera）、name/title/source、count/bytes、size、status、progress、file、sig、auto、params、created/finished/expires、downloaded/last_download。
- **与后台任务的关系**：打包仍走 `tn_job_new('zip', …)`，entry.id 就是 job id；`tn_dl_sync()` 把 job 的终态回填进注册表（done 写 size/finished/expires，error/cancelled 记状态并删残包；job 丢失或 running 超 180 秒且 pid 不存活则标记「任务已中断，请重试」）。`worker.php` 在 zip 结束分支同步一次（try/catch，绝不影响 job）。
- **去重**：`sig` 为 sha1（files = 排序后的路径集合 + mode；camera = 摄像头 + 日期）。创建前查同 sig：正在跑的任务直接复用（返回 `reused:true`）；done 且文件仍在且未过期则秒回复用。`force=1` 忽略复用；error/cancelled/过期会新建。复用的 job 会补齐 `result.download_name` 等字段，保持旧前端 shape。
- **自动下载**：纯前端行为，服务端不推送。`downloads.js` 用 localStorage `tn-dl-pending-v1` 记录 auto 条目，轮询发现 done 后移出 pending 并触发同源 `<a download>`；进行中/待下载时 2 秒轮询，空闲 15 秒，页面隐藏时暂停。
- **接口**：`downloads.list`（entries + stats + config + disk）、`downloads.status`、`downloads.download`（流式，复用 `tn_output_file`，支持 HEAD/Range；成功下载后 downloaded++）、`downloads.cancel` / `delete` / `clear` / `retry`；`files.zip` 与 `camera.zip` 增加 `auto`/`force`/`source` 并返回 `{job,entry,reused?}`；旧 `jobs.download` 与 `downloads.download` 共用 `tn_dl_result_file()`，保持兼容。
- **安全**：下载/删除只允许注册为 done 且 realpath 位于 `tn_zip_dir()` 或 `TN_TMP/zips` 内的文件；所有写操作要求 root 且校验 CSRF。
- **TTL 与容量**：`downloads.ttl_hours`（默认 24，1–168）与 `downloads.max_gb`（默认 20，1–200）保存在 `config.json`，设置页可改；`tn_dl_reap()` 在 list 与创建任务时节流（60 秒）清理过期/文件丢失条目并按完成时间从旧到新压到容量上限。`plugin/scripts/guard.sh` 读取同一份 `config.json` 做兜底清理，两者行为一致。
- **边界**：注册表在 tmpfs，NAS 重启后未完成任务与条目丢失（重新打包即可）；PDF/视频等大包仍受 50 GB/单包与缓存盘余量限制；缓存盘不可用时退回 `/var/tmp/tanknas/zips`（回退模式单包上限 2 GB）。

## 8. 资源

| 项 | 常驻 |
|---|---|
| tailscaled | 约 115 MB RSS（实测） |
| PHP-FPM | ondemand；空闲 0，请求时约 10–15 MB/worker |
| 闪存 | app ~3 MB（含 noVNC 1.6 MB）+ Tailscale 73 MB + ffmpeg tar 40 MB |
| tmpfs | 任务/上传临时文件；媒体缓存 99 MB 在 SSD |
| ffmpeg | 按需运行，约 77 MB 二进制在 /usr/local/sbin；不常驻 |
| devices-watch | 约 10–15 MB RSS（PHP CLI） |
| vnc-gateway | 约 10–15 MB + 每会话子进程；无会话时仅监听 |
| 电源轮询 | 每设备 1 次 HTTP（约 2.5 秒超时），仅在配置了电源控制时 |

## 9. 兼容性与边界

- 仅实测 Unraid 6.12.13。7.x 的 emhttp 状态文件路径与认证机制大概率保持；升级后请重跑安装并检查 `/Main`、`/plugins/tanknas/`。
- 阵列停止时：存储/文件/共享/Docker 显示不可用，但控制台、Tailscale、系统信息仍可用。
- 磁盘休眠：SMART 使用 `smartctl -n standby`，不会唤醒磁盘。
- 大目录：列表最多 5000 条；搜索限时 15 秒 / 300 条；`du` 与 zip 走后台任务。
- 大文件：分片上传默认 8 MB，下载支持 Range；zip 使用 ZipArchive（zip64 由 PHP/系统支持）。

# API 参考

入口：`/plugins/tanknas/api.php?action=<name>`

- 读：`GET`
- 写：`POST`（表单字段 `csrf_token` 必须匹配 Unraid 全局 token；前端另带 `X-TN-CSRF`）
- 成功：`{"ok":true,"data":...}`；失败：`{"ok":false,"error":{"code":"...","message":"..."}}`
- 除 `bootstrap` 外均需登录；所有写操作要求 root（Unraid 6.12 只有 root 能登录 WebGUI）。
- 返回 `Cache-Control: no-store`。

## 基础

| action | 方法 | 参数 | 说明 |
|---|---|---|---|
| `bootstrap` | GET | — | 用户、CSRF、版本、上传分片、根目录、Tailscale 状态 |
| `dashboard` | GET | — | 指标 + 存储 + 体检 + 容器摘要 + 通知 + 最近日志 + 局域网设备摘要 |
| `metrics` | GET | — | CPU/内存/网络/磁盘 IO/温度/负载（3 秒轮询） |
| `health` | GET | — | 系统体检（分数、问题列表） |
| `storage` | GET | — | 阵列、磁盘、共享、共享容量、Docker 状态 |
| `smart` | GET | `disk=disk1`、`force=1` | SMART（缓存 5 分钟；休眠盘不唤醒） |
| `users` | GET | — | 用户 + 共享访问矩阵 |
| `system.info` | GET | — | 系统/硬件/版本/闪存 |
| `network` | GET | — | 接口、网关、DNS、端口、Tailscale |
| `tasks` | GET | — | crontab + user.scripts |

## 文件

| action | 方法 | 参数 | 说明 |
|---|---|---|---|
| `files.roots` | GET | — | 根目录列表 |
| `files.list` | GET | `path`、`hidden=0/1`、`limit`（默认 200）、`offset`、`type=all/image/video` | 目录列表；返回 `total/has_more` |
| `files.stat` | GET | `path` | 属性 |
| `files.search` | GET | `path`、`q`、`limit` | 名称搜索（限时） |
| `files.preview` | GET | `path` | 文本/压缩包/图片/媒体/PDF 元数据 |
| `files.thumb` | GET | `path`、`tier=tiny/card/preview`（兼容 `w`） | WebP/JPEG 缩略图（流式，ETag/304） |
| `files.raw` | GET | `path` | 内联流，支持 Range |
| `files.download` | GET | `path` | 附件下载，支持 Range |
| `files.mkdir` | POST | `path`（父目录）、`name` | 新建目录 |
| `files.rename` | POST | `path`、`name` | 重命名 |
| `files.delete` | POST | `paths`（JSON 数组） | 删除（后台任务） |
| `files.copy` | POST | `paths`、`dest` | 复制（后台任务） |
| `files.move` | POST | `paths`、`dest` | 移动（后台任务） |
| `files.zip` | POST | `paths`、`mode=store/auto/deflate`、`name`、`auto=0/1`、`source`、`force=0/1` | 打包（默认 store，写缓存 SSD）；相同路径+模式在 TTL 内自动复用旧包；返回 `job/entry/reused` |
| `files.unzip` | POST | `path`（zip） | 解压到同级同名目录 |
| `files.du` | POST | `path` | 目录大小（后台任务） |
| `files.upload` | POST | `phase=start|chunk|finish|abort` | 分片上传；start 返回 received |
| `files.upload.status` | GET | `upload_id` | 断点续传状态：received/size/target/name |

### 上传协议

1. `phase=start`：`dir`、`name`、`size`、`mtime`、`conflict=rename|overwrite|skip` → `upload_id`、`target`
2. `phase=chunk`：`upload_id`、`offset`，multipart 字段 `chunk` → `received`
3. `phase=finish`：`upload_id` → `path`、`size`
4. `phase=abort`：`upload_id`

分片上限由 `.user.ini`（16M/20M）与 nginx `client_max_body_size 20m` 决定；前端默认 8 MB，失败重试 4 次。

## 任务

| action | 方法 | 参数 | 说明 |
|---|---|---|---|
| `jobs.list` | GET | `limit` | 最近任务 |
| `jobs.status` | GET | `id` | 单任务状态 |
| `jobs.cancel` | POST | `id` | 取消 |
| `jobs.download` | GET | `id` | 下载 zip 任务结果（旧接口，与 `downloads.download` 共用校验） |
| `shares.refresh` | POST | — | 启动共享容量统计任务 |

## 下载中心

文件夹/摄像头打包任务的统一管理：注册表 `/var/tmp/tanknas/downloads.json`（0600，flock 并发安全），
同一来源重复打包直接复用进行中/未过期的旧包（`reused: true`），完成后可自动下载。
打包入口 `files.zip` / `camera.zip` 返回 `{job, entry}`（`camera.zip` 另带 `count/bytes`）；条目按 TTL 与缓存容量自动清理。

| action | 方法 | 参数 | 说明 |
|---|---|---|---|
| `downloads.list` | GET | `limit`（默认 100，最大 200） | `entries[]` + `stats`（count/total_bytes/active/done/available_bytes）+ `config`（ttl_hours/max_gb）+ `disk`（free/total） |
| `downloads.status` | GET | `id` | 单条进度/结果；不存在返回 404 `download_not_found` |
| `downloads.download` | GET | `id` | 附件下载（流式，支持 Range）；成功计数 `downloaded++` |
| `downloads.cancel` | POST | `id` | 取消进行中任务并删除半成品；返回 `{entry,cancelled}` |
| `downloads.delete` | POST | `id` | 删除条目与 ZIP；活动任务先取消；返回 `{deleted,freed}` |
| `downloads.clear` | POST | — | 清理全部 done/error/cancelled 条目；返回 `{cleared,freed,kept,cleared_ids}` |
| `downloads.retry` | POST | `id` | 仅 error/cancelled 可重试，用原参数新建任务；返回 `{entry,job}` |

条目字段：`id/kind(files|camera)/name/title/source/count/bytes/size/status(queued|running|done|error|cancelled)/progress/message/file/sig/auto/params/created/finished/expires/downloaded/last_download/error`，
读取时附加 `available`（ZIP 仍在且未过期）、`age`、`job_status`。
活动条目状态由 job 实时合并；worker 中断（超过 180 秒无心跳且进程不存在）标记为 `error`「任务已中断，请重试」。
打包完成的 ZIP 保留 `downloads.ttl_hours`（默认 24 小时），缓存盘占用超过 `downloads.max_gb`（默认 20 GB）时从旧删除。

## 媒体库

| action | 方法 | 参数 | 说明 |
|---|---|---|---|
| `media.status` | GET | — | 索引计数、数据库/缓存大小、上次扫描、当前扫描任务 |
| `media.scan` | POST | `full=0/1`、`roots`（逗号分隔，可选） | 启动/继续索引；`full=1` 重建 |
| `media.scan.cancel` | POST | `id` | 取消扫描 |
| `media.albums` | GET | — | 兼容旧接口：共享/顶层相册计数 |
| `media.tree` | GET | `parent=/mnt/user` | 直接子文件夹（含子树的 total/images/raws/videos/bytes/cover/date range） |
| `media.breadcrumb` | GET | `path` | 祖先面包屑及计数 |
| `media.folder` | GET | `path` | 单文件夹信息 |
| `media.facets` | GET | `dir`、`share`、`kind`、`q`、`year`、`month` | 年/月/日计数（不含当前日期范围） |
| `media.items` | GET | `kind`、`share`、`dir`、`q`、`from`、`to`、`cursor`、`limit`、`sort=taken_desc/taken_asc/name_asc/size_desc` | 时间线分页；返回 `duration` 与 `next` 游标 |
| `media.item` | GET | `path` | 单条详情 + prev/next |
| `media.poster` | GET | `path`、`v` | 视频封面 JPEG（ETag/304） |
| `media.video_probe` | POST | `limit` | 后台探测视频时长/分辨率 |
| `media.pregen` | POST | `dir`、`tier=tiny/card/preview`、`limit` | 后台预热缩略图 |
| `media.refresh` | POST | `dir` | 强制增量刷新目录（含子目录）并重建文件夹树 |

`files.thumb` 增加 `tier=tiny|card|preview`，保留 `w=` 兼容；RAW 文件同样可用。
`media.poster` 仅用于视频；无 ffmpeg/无可用帧时返回 404，前端回落图标。
`files.list` 增加 `offset/limit`（默认 200）与 `total/has_more/next`；`type=image|video` 可过滤。

## Docker

| action | 方法 | 参数 |
|---|---|---|
| `docker.list` | GET | `stats=0/1` | 容器 + 镜像 |
| `docker.stats` | GET | `force=1` |
| `docker.inspect` | GET | `id` |
| `docker.logs` | GET | `id`、`lines` |
| `docker.start` / `stop` / `restart` / `pause` / `unpause` | POST | `id`（名称或 ID） |

## 日志 / 通知

| action | 方法 | 参数 |
|---|---|---|
| `logs.syslog` | GET | `lines`、`filter` |
| `logs.audit` | GET | `lines` |
| `notifications` | GET | — |
| `notifications.read` | POST | `file` |

## Tailscale

| action | 方法 | 参数 |
|---|---|---|
| `tailscale.status` | GET | — |
| `tailscale.connect` | POST | —（启用并启动，返回后轮询 status 获取授权链接） |
| `tailscale.disconnect` | POST | — |
| `tailscale.enable` | POST | `enabled=0/1`（开机自启） |

## 系统 / 设置 / 电源

| action | 方法 | 参数 |
|---|---|---|
| `settings.get` | GET | — |
| `settings.save` | POST | `tailscale_hostname`、`tailscale_authkey`（`***` 表示保持）、`chunk_size`、`thumb_cache_mb`、`share_sizes_auto`、`dl_ttl_hours`（1-168）、`dl_max_gb`（1-200） |
| `dns.repair` | POST | — |
| `diagnostics` | GET | —（JSON 诊断包） |
| `power.reboot` | POST | `confirm=REBOOT` |
| `power.shutdown` | POST | `confirm=SHUTDOWN` |

`power.*` 在阵列校验/重建时会返回 409。

## 设备 / WoL / VNC

| action | 方法 | 参数 | 说明 |
|---|---|---|---|
| `devices.list` | GET | — | 设备清单（不含 token）+ 运行状态 + 网关/守护状态 + 局域网信息 |
| `devices.save` | POST | `device`（JSON 字符串） | 新增/更新；字段见下 |
| `devices.delete` | POST | `id` | 从清单删除（不影响设备本身） |
| `devices.wake` | POST | `id` | 发送魔术包到全网广播/子网广播/设备 IP，返回每个目标的发送结果 |
| `devices.check` | POST | `id`（可选） | 现场探测；不传 `id` 时探测全部（有并发锁） |
| `devices.scan` | POST | — | 对 NAS 所在 `/24` 并行 ping 后读 ARP 表，返回发现的主机 |
| `devices.vnc` | GET | `id` | 返回 noVNC 的 `ws_path`、设备 token、VNC 地址、网关状态 |
| `devices.gateway.restart` | POST | — | 重启 VNC 网关（`vnc-gateway.sh restart`） |
| `devices.power` | GET | `id` | 读取智能插座状态（on/off/unknown/none） |
| `devices.power.on` | POST | `id` | 智能插座上电 |
| `devices.power.off` | POST | `id`、`confirm=OFF` | 强制断电（危险） |
| `devices.power.cycle` | POST | `id`、`confirm=FORCE`、可选 `off_delay` | 强制重启：断电 → 等待 → 上电 → 魔术包 |

`device` JSON 字段：

```json
{
  "id": "pc-197",
  "name": "本机 · my-desktop",
  "type": "pc",
  "ip": "192.168.31.197",
  "mac": "02:00:00:00:00:01",
  "broadcast": "",
  "wol_port": 9,
  "check_port": 0,
  "auto_wake": true,
  "wake_cooldown": 600,
  "vnc_enabled": true,
  "vnc_host": "192.168.31.197",
  "vnc_port": 5900,
  "power": {
    "type": "tasmota",
    "scheme": "http",
    "host": "192.168.31.60",
    "port": 80,
    "channel": 0,
    "entity": "",
    "user": "",
    "pass": "",
    "token": "",
    "on_url": "",
    "off_url": "",
    "status_url": "",
    "method": "GET",
    "off_delay": 6,
    "wol_after": true,
    "auto_cycle": false,
    "cycle_after": 900,
    "max_cycles": 1,
    "tls_insecure": false
  },
  "notes": "开发机"
}
```

- `type`：`pc|nas|tv|phone|router|other`。
- `mac` 可省略（则该设备不能 WoL）；`broadcast` 留空自动使用 NAS 网段广播。
- `check_port=0` 表示仅用 ping 判断在线；否则 ping 失败时尝试 TCP。
- `auto_wake` 离线 60 秒后触发；连续失败 4 次后冷却提升到 30 分钟。
- 响应中的 `vnc_token` 永不返回；只有 `devices.vnc` 会下发本次打开所需的 token。
- `power.pass`/`power.token` 在 `devices.list` 中只返回 `pass_set`/`token_set`；保存时传 `***` 表示保持原值。
- `power.type`：`none|tasmota|shelly1|shelly2|esphome|generic`。
- `power.auto_cycle=true` 时，设备离线 ≥ `cycle_after` 且 WoL 失败 ≥2 次后自动断电重启，每个离线周期最多 `max_cycles` 次。

示例：

```bash
CSRF=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=devices.check" \
  -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&id=pc-197" | jq
```

配置项（`config.json`）：

```json
{
  "devices": {
    "enabled": true,
    "watch_interval": 20,
    "vnc": { "enabled": true, "port": 6080 }
  }
}
```

网关只监听 `127.0.0.1:6080`，经 nginx `/wsproxy/6080/` 暴露；详见 [DEVICES.md](../guide/DEVICES.md)。

电源控制的选型、适配器和风险见 [POWER.md](../guide/POWER.md)。

## 错误码

| code | 含义 |
|---|---|
| `unauthorized` | 会话过期 |
| `csrf` / `empty` | CSRF 校验失败（Unraid 返回空 200 时前端会刷新 token 重试） |
| `outside_roots` / `read_only` | 路径越权/只读 |
| `bad_container` | 容器名非法 |
| `no_job` | 任务不存在 |
| `download_not_found` | 下载条目不存在 |
| `retry_not_allowed` | 该条目状态不允许重试 |
| `confirm` | 电源确认文本不匹配 |
| `resync` | 阵列正在校验/重建 |

文件流（`thumb/raw/download/jobs.download/downloads.download`）成功时直接输出二进制，不返回 JSON。

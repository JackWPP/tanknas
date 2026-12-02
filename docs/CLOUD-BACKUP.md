# 网盘挂载与备份（百度网盘 / 夸克网盘）调研

> 调研时间：2026-11（版本与价格会变，请以各项目/官网为准）。
> 结论先行：**能做**，但「挂载成本地目录」和「定时备份」是两件不同的事。**备份用 OpenList + rclone 最省心且免费**；「给媒体库直读的挂载」百度可以用 CloudDrive2（付费、要 FUSE），夸克只能用 WebDAV/302。

---

## 1. 先分清两件事

| 需求 | 本质 | 需要的组件 | 是否必需 |
|---|---|---|---|
| 把网盘挂成本地目录（浏览、播放、给 Emby/Jellyfin 直读） | FUSE / WebDAV 挂载 | CloudDrive2 或 `rclone mount`（底下仍需 WebDAV 网关） | 只有要"像本地盘一样看"才需要 |
| 把 NAS 上的东西定时同步/备份到网盘 | 单向增量上传 | rclone（或 OpenList 自带任务、BaiduPCS-Go） | 备份场景的**唯一**必需项 |

**重要**：备份不需要挂载；挂载也不等于备份（挂载点里被误删，网盘上同样没了）。

---

## 2. 方案矩阵

| 方案 | 百度 | 夸克 | 挂载 | 备份 | 费用 | 维护风险 |
|---|---|---|---|---|---|---|
| **OpenList**（Alist 社区分叉，Docker） | ✅ OAuth 刷新令牌 | ✅ 网页 Cookie（`quark_open` 驱动） | ✅ 提供 WebDAV（`/dav`）、302、STRM | ✅ 配合 rclone / WebDAV | 免费（开源） | 中：需自己盯版本；Cookie 有失效风险 |
| Alist 原版（AlistGo/alist） | ✅ | ✅ | ✅ | ✅ | 免费 | 高：2025-06 被"不够科技(贵州)"收购、原作者退出，供应链有争议 → **新装不推荐** |
| **CloudDrive2**（cloudnas/clouddrive2） | ✅ | ❌ | ✅ 原生 FUSE，`/CloudNAS` 可给其它容器用 | 弱（有同步但不如 rclone 灵活） | 免费版 2 云盘/1 挂载/2 设备；约 ¥4.99/月，买断 ¥199 / ¥499 | 中：需 `--privileged --device /dev/fuse`、宿主挂载传播 shared |
| **rclone** 直连 | ❌ 官方无 backend | ❌ 官方无 backend（rclone.org/quark 404） | 需外部 remote | ✅ 最成熟（copy/sync/check/加密/cron） | 免费 | 低（但要挂 OpenList WebDAV 才有网盘） |
| **BaiduPCS-Go**（qjfoidnh，v4.0.2） | ✅ 仅百度 | ❌ | ❌ | ✅ `upload --policy rsync`（新版不支持上传断点续传，单文件 128G） | 免费 | 低：命令行，适合"只备份百度、要最简" |
| quark-auto-save | — | 转存/签到 | ❌ | ❌ | 免费 | 不是备份工具 |
| alist-strm / SmartStrm | 配合 OpenList 生成 STRM | 同左 | 供播放器刮削 | ❌ | 免费 | 只解决媒体播放，不解决备份 |

### 关键事实（决定选型的几条）

- **百度网盘**：用 OAuth 授权（OpenList/CloudDrive2 都是扫码/网页授权后拿刷新令牌）；第三方下载 >20MB 需要 UA 伪装 `pan.baidu.com`；老的"破解加速"接口已失效，非会员下载会被限速（上传一般不限速）。
- **夸克网盘**：没有官方 API，只能拿网页 Cookie（Chrome F12 → Application → Cookies 里 `__puus` 等）；Firefox 容易掉成访客态。会员限速主要影响下载，上传尚可。
- **rclone 官方没有百度/夸克 backend**，所以 rclone 只能当"搬运工"：`rclone → WebDAV(OpenList) → 网盘`。第三方有自编译的 quark 分支（zly2006/rclone），**不建议**用于生产备份。
- **CloudDrive2 不支持夸克**，所以"一个工具全包"目前不存在；要么 OpenList 全包，要么 CD2（百度）+ OpenList（夸克）组合。
- **容量现实**：本机 `/mnt/user` 已用 3.2T。百度/夸克免费额度远不够，要做全量备份必须买会员（夸克大容量常见于 88VIP/年卡，百度超级会员按年计，价格以官网为准）；即使买了，**家宽上行带宽**才是真正的瓶颈（几十 GB 起步就要跑通宵）。

---

## 3. 推荐组合

### 方案 A（推荐）：OpenList + rclone，免费、一套管两个网盘

```
NAS 本地目录 ──rclone copy/sync──> OpenList WebDAV(:5244/dav) ──> 百度 / 夸克
                                        │
                                        └─ WebDAV 也可再被 rclone mount 成本地盘（可选）
```

- 一个容器同时挂百度 + 夸克，WebUI 里加"存储"即可，不用装两个东西。
- 备份用 rclone：支持 `--dry-run`、`copy`（只增不删，适合备份）/`sync`（镜像，慎用 `--delete`）、`check` 校验、失败重试、限速（`--bwlimit`）与日志。
- 可选 `rclone crypt` 加密：网盘上看到的是密文，避免"网盘扫盘/分享泄露"。代价是丢配置就解不开，务必备份 rclone.conf。

### 方案 B（要"像本地盘一样"用，且愿意付费）：CloudDrive2 + OpenList

- 百度用 CD2 挂到 `/CloudNAS/baidu`，宿主上直接可见，Emby/Jellyfin 以只读方式挂进去直读。
- 夸克交给 OpenList（CD2 不支持）。
- CD2 免费额度只够试水，长期用要买断（¥199 起）。

### 方案 C（只要备份百度、越简单越好）：BaiduPCS-Go + cron

- 单个二进制，`login` 后 `upload --policy rsync` 定时跑。缺点：只有百度、无断点续传、没有校验/加密生态。

---

## 4. 落地命令（选定后再执行）

> 本机现状（已实测）：Unraid 6.12.13；docker 24.0.9，data-root 为 `docker.img`（btrfs，20G/余 9.7G）；`/dev/fuse` 存在；Docker Hub 直连不通（000），daemon.json 已配镜像源，`openlistteam/openlist`、`cloudnas/clouddrive2` 经镜像源可拉取；`/mnt/user` 余 4.1T。

### 4.1 OpenList

```bash
mkdir -p /mnt/user/appdata/openlist
docker run -d --name openlist --restart unless-stopped \
  -p 5244:5244 \
  -e PUID=99 -e PGID=100 -e UMASK=022 \
  -v /mnt/user/appdata/openlist:/opt/openlist/data \
  openlistteam/openlist:latest

# 首次设置管理员密码（容器内二进制名/路径以官方文档为准）
docker exec -it openlist ./openlist admin set '你的强密码'
```

- 打开 `http://192.168.31.99:5244` → 管理 → 存储 → 添加：
  - 百度网盘：类型选「百度网盘」，按提示完成 OAuth 授权，挂载路径 `/baidu`；
  - 夸克网盘：类型选「夸克网盘(Open)」，填网页 Cookie，挂载路径 `/quark`。
- WebDAV 入口：`http://127.0.0.1:5244/dav`，账号即 OpenList 管理员。

### 4.2 rclone（宿主机）

```bash
# 注意：/usr/local 是 tmpfs，重启会丢；放 flash 或 appdata，cron 里用绝对路径
mkdir -p /boot/config/plugins/tanknas/bin
cd /tmp && curl -LO https://downloads.rclone.org/rclone-current-linux-amd64.zip
unzip -o rclone-current-linux-amd64.zip
cp rclone-*-linux-amd64/rclone /boot/config/plugins/tanknas/bin/rclone
chmod +x /boot/config/plugins/tanknas/bin/rclone

# 指向本机 OpenList 的 WebDAV
/boot/config/plugins/tanknas/bin/rclone config create openlist webdav \
  url=http://127.0.0.1:5244/dav vendor=other user=admin \
  pass="$(/boot/config/plugins/tanknas/bin/rclone obscure '你的强密码')"

/boot/config/plugins/tanknas/bin/rclone lsd openlist:   # 应看到 baidu / quark
```

### 4.3 备份（cron）

```bash
# /boot/config/plugins/tanknas/scripts/cloud-backup.sh
#!/bin/bash
RCLONE=/boot/config/plugins/tanknas/bin/rclone
LOG=/var/log/tanknas/cloud-backup.log
$RCLONE copy /mnt/user/appdata  openlist:baidu/tanknas/appdata \
  --create-empty-src-dirs --transfers 2 --checkers 4 \
  --bwlimit 8M --retries 3 --log-file "$LOG" --log-level INFO
```

```cron
0 4 * * * /bin/bash /boot/config/plugins/tanknas/scripts/cloud-backup.sh >/dev/null 2>&1
```

> `copy` 不删远端（适合备份）；`sync` 是镜像语义，加 `--delete` 前先 `--dry-run` 跑一遍。

### 4.4 可选：把网盘挂成本地盘（给媒体库直读）

```bash
mkdir -p /mnt/cloud
/boot/config/plugins/tanknas/bin/rclone mount openlist: /mnt/cloud \
  --vfs-cache-mode writes --allow-other --dir-cache-time 10m \
  --vfs-cache-max-size 20G --daemon
```

- 挂载点**不要**放在 `/mnt/user/*` 下（shfs 与 FUSE 叠挂容易出问题），用 `/mnt/cloud` 再在 Unraid 里建共享指过去。
- 重启后 FUSE 挂载不会自动恢复，需要写进启动脚本（`plugin/tanknas/scripts/start.sh` 里拉起）。
- 只想"能播"不想挂载的话，OpenList 的 **302 直链 / STRM** 更轻。

### 4.5 方案 B 的 CloudDrive2

```bash
mkdir -p /mnt/user/appdata/clouddrive2/Config
mount --make-shared /mnt/user    # 宿主挂载传播必须为 shared，否则容器内看不到挂载点
docker run -d --name clouddrive2 --restart unless-stopped \
  --privileged --device /dev/fuse --pid=host --network=host \
  -e CLOUDDRIVE_HOME=/Config \
  -v /mnt/user/appdata/clouddrive2/Config:/Config \
  -v /mnt/user:/CloudNAS:shared \
  cloudnas/clouddrive2
```

- 管理台 `http://192.168.31.99:19798`；WebDAV `http://192.168.31.99:19798/dav`。
- 已知坑：docker 若用**目录模式**（data-root 指向 `/mnt/user` 目录），CD2 会因 FUSE 冲突失败；本机是 `docker.img`，不受影响。

---

## 5. Unraid 特有的坑（实测/社区已知）

1. `/usr/local`、`/tmp` 是 tmpfs，二进制和配置重启即丢 → 放 `/boot/config/plugins/tanknas/`（flash）或 appdata。
2. 容器里挂 `/mnt/user/...` 是 shfs 视图，重启后可能丢挂载；FUSE 类应用优先挂具体磁盘或用 `/mnt/user` + `:shared`。
3. FUSE 挂载（CD2 / `rclone mount`）重启不自动恢复，要写进 `start.sh` 或 `go` 文件。
4. Docker Hub 直连被墙：拉镜像要走已配置的镜像源；`latest` 标签升级前先 `docker pull` 再 `stop/rm/run`，不要盲目 `--pull=always`。
5. 第三方网盘客户端会占用"在线设备数"（百度会踢设备），别和手机/PC 同时多端登录。
6. 中文文件名、超长路径：OpenList/CloudDrive2 基本没问题；`BaiduPCS-Go` 对某些特殊字符仍可能失败。

---

## 6. 成本与风险

- **费用**：OpenList/rclone/BaiduPCS-Go 全免费；CloudDrive2 免费额度小，长期用 ¥199 买断较划算；网盘侧要"大容量 + 不限速"基本只能买会员（价格以官网为准，常有年卡活动）。
- **合规/风控**：用网页 Cookie 接第三方客户端属于"非常规客户端"，存在账号风控、限速、Cookie 被踢、甚至封号的可能；**建议专门开小号做备份**，不要把主号（尤其绑了手机/支付/相册的）Cookie 交给容器。Cookie ≈ 账号控制权，容器被入侵即等于账号被接管。
- **数据安全**：网盘不是"备份的唯一副本"，遵守 3-2-1（本地 + 异地 + 离线至少两份）；重要数据建议开 `rclone crypt`，并**离线保存 rclone.conf**，否则加密数据等于永久丢失。
- **一致性**：数据库/虚拟机镜像这类正在写的文件，直接同步会得到"坏备份"，要么停服务，要么排除（appdata 里的 docker 库、虚拟机 img 建议排除或先快照）。

---

## 7. 选型结论（已定：方案 A）

1. 选 **A（OpenList + rclone，免费）** / **B（CD2 挂载 + OpenList）** / **C（BaiduPCS-Go 只备份）**？（默认建议 A）
2. 备份范围：先 `appdata` + 重要文档（几十 GB 级）？还是含 `video`/`cameraaccess`（TB 级，必须会员 + 长时间上传）？
3. 用主号还是新开小号？百度/夸克是否已有会员（决定容量与速度）？
4. 是否需要"网盘挂载成 NAS 本地目录"给 Emby/Jellyfin 直读，还是只要定时备份？

选定后可以做成：`tools/cloud/` 一键部署脚本 + 控制台新增「网盘」页（列出远端、手动触发备份、看日志），作为下一轮开发。

---

## 8. 已部署状态（2026-11-23，方案 A 落地）

组件（全部在 NAS 上，随插件开机自愈）：

| 组件 | 位置 | 说明 |
| --- | --- | --- |
| OpenList 容器 | 容器名 `openlist`，`openlistteam/openlist:latest` | `--user 99:100`，端口 `5244`，数据 `/mnt/user/appdata/openlist` |
| OpenList 后台 | http://192.168.31.99:5244 （Tailscale 同端口） | 用户名 `admin`，密码见 NAS 上 `/boot/config/plugins/tanknas/openlist.env` |
| rclone | `/usr/local/bin/rclone`（v1.76.0） | 压缩包放 flash `bin/rclone.tar.xz`，开机由 `cloud-setup.sh` 解包 |
| rclone 远端 | `/boot/config/plugins/tanknas/rclone.conf` | `[openlist]` → `http://127.0.0.1:5244/dav` |
| 备份脚本 | `plugin/scripts/cloud-backup.sh` | 配置 `/boot/config/plugins/tanknas/cloud-backup.conf` |
| 定时 | `plugin/tanknas.cron` 每日 `04:20` | 日志 `/var/log/tanknas/cloud-backup.log` |
| 状态 | `/var/log/tanknas/cloud-backup.status.json` | `{ts, ok, message, remote}`，给控制台/脚本读 |

**还差一步（需要本人操作）**：在 OpenList 后台「存储 → 添加」里绑定网盘。

- 百度网盘：驱动 `百度网盘`，挂载路径填 `/baidu`，按提示用手机 App 扫码授权（OAuth，令牌自动刷新）。
- 夸克网盘：驱动 `夸克网盘`，挂载路径填 `/quark`，把浏览器里 `pan.quark.cn` 的 Cookie（`__pus`/`__puus` 等整串）粘进去。
- 绑定完成后，`rclone lsd openlist:baidu` 能看到目录，备份就能跑。

**备份范围与体量**（`cloud-backup.conf` 的 `SOURCES`，只传 `INCLUDE` 里的照片扩展名，不传视频）：

| 源目录 | 照片体积 |
| --- | --- |
| `/mnt/user/publicaccess/wppbackup/OUTPUT` | ~471 GB |
| `/mnt/user/publicaccess/wppbackup/青岛` | ~38 GB |
| `/mnt/user/publicaccess/wppbackup/lovelive` | ~19 GB |
| `/mnt/user/publicaccess/wppbackup/CCD` | ~1 GB |

合计约 **530 GB**。百度/夸克免费额度远不够，需会员；首次全量取决于家宽上行，可在配置里设 `BWLIMIT="8M"` 限速，分几天传完（`rclone copy` 是增量的，中断重跑会续传）。

常用操作（在 NAS 上）：

```bash
# 手动跑一次
/bin/bash /boot/config/plugins/tanknas/scripts/cloud-backup.sh

# 看进度 / 结果
tail -f /var/log/tanknas/cloud-backup.log
cat /var/log/tanknas/cloud-backup.status.json

# 临时停用
sed -i 's/^ENABLED=.*/ENABLED=0/' /boot/config/plugins/tanknas/cloud-backup.conf

# 只备份某几个目录：改 SOURCES=( ... ) 即可
```

已实测：`rclone → OpenList WebDAV → 本地存储` 端到端通过（只传指定扩展名、保留子目录、空目录保留、远端不删除）；未绑定网盘时脚本会记一条 `remote not ready` 并正常退出，不会报错刷屏。

**备份健壮性与告警（2026-12-02）**：

- `rclone copy` 加 `--min-size 1B`，跳过 0 字节损坏文件（OpenList 百度驱动传空文件会 500，导致整轮 rc=1）。注意是 `1B`（1 字节）不是 `1`（rclone 裸数字默认 KiB，会漏掉所有 <1KiB 照片）。OUTPUT 目录里曾有 8 个 0 字节文件，其中 4 个照片扩展名匹配、每晚触发失败；其余照片已全量传完。
- 失败告警：脚本在 `rc!=0` / `remote not ready` / `rclone missing` / `no sources` 时调用 Unraid `notify -i warning add`，控制台铃铛与概览自动接住。去重状态存 flash `cloud-backup.notify.json`（`{ok,last_notify}`），仅在 ok→fail 转变或距上次 ≥24h 时通知，成功时发一条恢复通知并重新武装。
- 健康检查：`lib/health.php` 读 `cloud-backup.status.json`（字段 `{ts,ok,message,current,remote,enabled}`），`enabled && !ok && ≤26h` → warning `cloud_backup_fail`；`enabled && >26h` → info `cloud_backup_stale`。`/var/log` 是 tmpfs，重启后首次 04:20 运行前无状态文件，静默跳过。

**踩过的坑（已固化在 `cloud-setup.sh`）**：

1. OpenList ≥4.1 移除了 `PUID/PGID`，必须 `--user 99:100`，否则启动即报 `no write permission for ./data`。
2. 镜像默认 admin 权限 `0x71FF` 不含 WebDAV 写权限位（`CanWebdavManage`），rclone 上传会 403；脚本会自动把 admin 权限改成 `32767`。
3. 4.2.9 起空数据目录不会自动建 admin，需 `OPENLIST_ADMIN_PASSWORD` 环境变量（或 Web 安装向导）；密码已生成在 `openlist.env`。
4. 数据目录若在 `/mnt/user`（shfs）上，root 写入会被 squash，容器必须用 uid 99。

---

## 9. 来源

- OpenList 项目：https://github.com/OpenListTeam/OpenList （v4.2.9 / 2026-10-25）
- Alist 原版与收购争议：https://github.com/AlistGo/alist 、https://m.ithome.com/html/861275.htm
- 夸克驱动文档：https://alistgo.com/zh/guide/drivers/quark.html
- 百度驱动文档：https://alistgo.com/zh/guide/drivers/baidu.html
- OpenList 安装文档：https://doc.oplist.org/guide/installation/docker
- CloudDrive2（Docker/特性/价格）：https://www.clouddrive2.com/docker.html 、https://www.clouddrive2.com/features.html 、https://www.clouddrive2.com/en/pricing.html
- rclone 支持的存储列表（无百度/夸克）：https://rclone.org/overview/
- BaiduPCS-Go：https://github.com/qjfoidnh/BaiduPCS-Go/releases （v4.0.2 / 2026-08-21）
- quark-auto-save（转存/签到，非备份）：https://github.com/Cp0204/quark-auto-save

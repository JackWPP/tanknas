# 局域网设备、WoL、VNC 与强制重启（v1.6）

TankNAS 的“设备”页把家里常开的机器、需要时唤醒的机器和它们的远程桌面放在一个地方：

- **设备清单**：名称、IPv4、MAC、类型、备注；支持手动添加和局域网扫描。
- **实时在线**：守护进程每 20 秒探测一次（ping / TCP），记录延迟、最近在线、在线时长。
- **Wake-on-LAN**：网页点击发送魔术包；可开启“离线自动唤醒”。
- **VNC 远程桌面**：内置 noVNC，浏览器里直接连设备 5900 端口；经 Unraid 登录保护。
- **可扩展**：.197 只是预置的一台，后续任何 VNC/WoL/智能插座设备都可以加进来。
- **死机救回**：WoL 无法复位死机；配置智能插座后可断电重启（见 2.5 节）。

> 预置设备：`本机 · my-desktop`，`192.168.31.197`，MAC `02:00:00:00:00:01`，VNC `5900`。

![设备页](../screenshots/devices.png)
![VNC 密码提示](../screenshots/vnc.png)

---

## 1. 架构

```
浏览器（已登录 Unraid）
   │  GET /plugins/tanknas/vnc/vnc.html?path=wsproxy/6080/websockify/<token>
   │  WebSocket /wsproxy/6080/websockify/<token>
   ▼
Unraid nginx
   ├─ auth_request（与 webGUI 相同，只有 root 会话可过）
   └─ location ~ /wsproxy/(.*)$  →  http://127.0.0.1:6080/<path>
   ▼
vnc-gateway.php（PHP CLI，127.0.0.1:6080）
   ├─ 校验 devices.json 中的一次性设备 token
   └─ TCP → 192.168.31.197:5900（x11vnc）
```

- **不新增 nginx 配置**：复用 Unraid 自带的 `/wsproxy/<port>/` 反向代理和全局 `auth_request`。
- **网关只监听 127.0.0.1**：外网/局域网都无法直接连 6080；必须经过 Unraid 登录。
- **token 只能连已登记设备**：不是开放 TCP 代理；即使 token 泄漏，还要过 VNC 自己的密码。
- **WoL 是 UDP**：从 NAS 的 `eth1` 发往 `255.255.255.255`、`192.168.31.255` 和目标 IP 的 9 端口。
- **状态守护**：`devices-watch.php` 常驻，状态写 `/var/tmp/tanknas/devices/state.json`。

---

## 2. Wake-on-LAN

### 2.1 目标机器要求

| 项目 | 要求 |
|---|---|
| 网络 | **有线**以太网（Wi-Fi 基本不支持 WoL） |
| BIOS/UEFI | 开启 `Wake on LAN` / `Power On by PCI-E` / `Resume by LAN`；关闭 `ErP`（ErP 会切断待机供电） |
| 网卡 | 支持并在系统中开启 Wake-on-LAN |
| Windows | 关闭“快速启动”（控制面板 → 电源选项 → 选择电源按钮的功能） |
| 系统 | 关机后网卡仍保持待机供电（主板/电源支持） |

### 2.2 Ubuntu / Debian 上开启（.197 实测为 RTL8111/8168）

```bash
# 查看是否支持
sudo ethtool enp34s0 | grep -i wake
# Supports Wake-on: pumbg
# Wake-on: d              ← d=disabled

# 临时开启（重启后可能丢失）
sudo ethtool -s enp34s0 wol g

# NetworkManager 持久化（推荐）
nmcli connection show
sudo nmcli connection modify "Wired connection 1" 802-3-ethernet.wake-on-lan magic
sudo nmcli connection up "Wired connection 1"
```

验证：

```bash
sudo ethtool enp34s0 | grep -i wake   # Wake-on: g
```

仓库里也带了脚本（在 .197 上执行）：

```bash
sudo tools/enable_wol_197.sh          # 开启并写入 NetworkManager
sudo tools/enable_wol_197.sh check    # 只查看当前状态
```

> 如果 `Supports Wake-on` 不含 `g`，说明 BIOS/网卡没把 WoL 暴露给系统，先在 BIOS 里打开。

### 2.3 使用

1. 打开控制台 → **设备** → 目标设备 → **唤醒**。
2. 也可以开启编辑里的 **自动唤醒**：离线 60 秒后自动发魔术包。
3. 首次建议让目标机器正常关机，点一次“唤醒”，等 30–60 秒确认能起来。
4. 如果没反应：检查 BIOS、网线、交换机端口、是否同一二层网络；Windows 还要看快速启动。

### 2.4 自动唤醒的退避

- 设备离线 **60 秒**后才会尝试，避免刚重启时的短暂离线误触发。
- 默认冷却 `600` 秒；连续 4 次失败后冷却提升到 **30 分钟**。
- 设备上线后计数清零；关闭“自动唤醒”即可完全停止。
- **注意**：如果目标机器是你主动关掉的，自动唤醒会把它再次拉起。长期关机请在编辑里关闭该开关。

---

## 2.5 死机强制重启（智能插座）

WoL **不能复位死机**：机器卡住时网卡可能不再响应魔术包。真正的强制重启需要带外断电：

- 设备编辑里配置 **电源控制**：Tasmota / Shelly Gen1/Gen2 / ESPHome / 通用 HTTP。
- 设备卡出现 **强制重启**：断电 → 等待 → 上电 → 魔术包。
- 可选 **卡死后自动断电重启**：离线超过设定时间且 WoL 两次失败后自动执行一次（可配置冷却与次数）。

完整选型、接线、BIOS 和风控见 [死机强制重启 / 电源控制](POWER.md)。

## 3. VNC 远程桌面

### 3.1 .197 的现状

本机（`my-desktop`）已经配置好：

```bash
# 用户级 systemd 服务（GDM 自动登录后启动）
cat ~/.config/systemd/user/x11vnc.service
systemctl --user status x11vnc
ss -ltn | grep 5900
```

服务内容：

```
ExecStart=/usr/bin/x11vnc -display :0 -auth /run/user/1000/gdm/Xauthority \
  -rfbauth /home/xgx/.vnc/passwd -forever -shared -rfbport 5900 \
  -noxdamage -repeat -o /home/xgx/.vnc/x11vnc.log
```

- 端口 `5900`，密码文件 `~/.vnc/passwd`（0600）。
- GDM `AutomaticLoginEnable=true`，所以重启后会自动登录并启动 x11vnc。
- 控制台预置的 VNC 密码就是 `~/.vnc/passwd` 里的密码；不知道时按 3.3 重置。

### 3.2 在控制台里连接

1. 设备页点 **远程桌面**。
2. 弹窗里 noVNC 连接 `192.168.31.197:5900`，输入 VNC 密码。
3. 可以点 **新标签打开** 获得更大的画面；手机/平板同样可用。

- noVNC 资源位于 `/plugins/tanknas/vnc/`（noVNC 1.5.0，MPL-2.0）。
- 网关地址：`/wsproxy/6080/websockify/<token>`；token 在打开时由 API 下发。
- 远程访问请走 Tailscale 的 `http://tanknas.example-tailnet.ts.net/TankNAS`，不要映射 5900 到公网。

### 3.3 重置 VNC 密码

在 .197 上以 `xgx` 用户执行：

```bash
x11vnc -storepasswd '你的新密码' ~/.vnc/passwd
systemctl --user restart x11vnc
ss -ltn | grep 5900
```

> `x11vnc -storepasswd` 会覆盖密码文件；如果忘记旧密码，直接重置即可。

### 3.4 接入其他机器

以 Ubuntu + TigerVNC 为例：

```bash
sudo apt install tigervnc-standalone-server
vncpasswd
vncserver :1 -geometry 1920x1080 -depth 24
# 监听 5901
```

然后在控制台 **设备 → 添加设备**：

- IPv4 / MAC（WoL 需要）
- 勾选 **VNC 远程桌面**
- VNC 主机默认同 IPv4，端口填 `5901`
- 保存后点“远程桌面”验证

Windows 可以装 TightVNC/UltraVNC，端口通常也是 5900；macOS 打开“屏幕共享”（VNC 5900）。

---

## 4. 设备页字段

| 字段 | 说明 |
|---|---|
| 名称 | 显示名，最长 60 字符 |
| 类型 | 电脑/NAS/电视/手机/路由/其他，仅影响图标 |
| IPv4 | 设备地址；ping/TCP 探测目标 |
| MAC | 魔术包目标；留空则不能 WoL，但仍可 VNC/状态 |
| 广播地址 | 可留空；留空时自动使用 NAS 所在网段的广播 |
| WoL 端口 | 默认 9；多数设备 9 或 7 |
| 在线探测端口 | ping 不通时尝试 TCP 连接（如 22/3389/5900），0 = 仅 ping |
| 自动唤醒 | 离线 60 秒后自动发魔术包 |
| 唤醒冷却 | 两次魔术包的最小间隔，60–86400 秒 |
| VNC 主机/端口 | 默认同 IPv4 / 5900 |
| 电源控制 | `none` / Tasmota / Shelly Gen1/2 / ESPHome / 通用 HTTP；用于死机强制重启 |
| 断电时长 | 强制重启时切断插座的秒数，默认 6 秒 |
| 卡死自动重启 | 离线 + 两次 WoL 失败后自动断电重启；默认关闭 |
| 备注 | 系统、用途、密码提示等 |

> 设备信息保存在闪存 `/boot/config/plugins/tanknas/devices.json`（0600），重启不丢；运行状态在 tmpfs，重启后重新探测。

---

## 5. 运维

```bash
# 状态
curl -s http://127.0.0.1/plugins/tanknas/api.php?action=devices.list | jq

# 手动探测
CSRF=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=devices.check" \
  -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&id=pc-197" | jq

# 手动唤醒
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=devices.wake" \
  -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&id=pc-197" | jq

# 服务
bash /boot/config/plugins/tanknas/scripts/devices-watch.sh status
bash /boot/config/plugins/tanknas/scripts/devices-watch.sh restart
bash /boot/config/plugins/tanknas/scripts/vnc-gateway.sh status
bash /boot/config/plugins/tanknas/scripts/vnc-gateway.sh restart

# 日志
tail -50 /var/log/tanknas/devices.log
tail -50 /var/log/tanknas/devices-watch.log
tail -50 /var/log/tanknas/vnc-gateway.log

# 网关自检（经 Unraid 登录后；127.0.0.1 直接访问）
curl -s http://127.0.0.1:6080/health | jq
curl -s http://127.0.0.1/wsproxy/6080/health | jq
```

`guard.sh` 每 10 分钟检查两个守护进程，挂掉会自动拉起；`start.sh` 在开机时启动。

---

## 6. 排障

### 设备显示离线，但机器明明开着
- `ping 192.168.31.x` 是否通？ICMP 被防火墙拦时，填一个 TCP 端口（22/3389/5900）。
- 设备是否在另一个 VLAN/访客网络？WoL 和 ping 都需要二层可达。
- 看 `devices.log` 的“上线/离线”记录；守护进程 20 秒一轮。

### 点“唤醒”后没反应
- 目标是否支持 WoL（3.1/3.2）；关机后网卡灯是否还亮？
- BIOS 是否开启 `Wake on LAN` / `Power On by PCI-E`；是否开了 ErP？
- 是否用无线？WoL 基本只支持有线。
- Windows 快速启动是否关闭？
- 交换机/路由器是否隔离了广播？可以尝试把“广播地址”显式填成 `192.168.31.255`。
- 魔术包必须发到目标所在二层；跨网段需要路由器配置 directed broadcast。

### 远程桌面 502 / “Failed to connect to server”
- 目标 VNC 端口是否在听：`ss -ltn | grep 5900`。
- x11vnc 服务是否运行：`systemctl --user status x11vnc`。
- 网关日志：`tail -20 /var/log/tanknas/vnc-gateway.log`。
- 设备的 VNC 主机/端口是否填错；设备页会显示“VNC 端口关闭”。
- 网关是否在跑：`bash .../vnc-gateway.sh status`；在设备页点“重启网关”。

### 远程桌面能打开，但提示密码错误
- 输入的是 `~/.vnc/passwd` 对应的密码，不是 Unraid 密码。
- 忘记就按 3.3 重置。
- noVNC 的密码框区分大小写；复制粘贴时注意空格。

### `/wsproxy/6080/` 502
- 6080 被别的服务占用：`ss -ltn | grep 6080`；改 `config.json` 的 `devices.vnc.port`，再重启网关。
- 网关没启动：看日志；`guard.sh` 会在 10 分钟内拉起，也可以手动 `start`。

### 强制重启 / 电源控制失败

- 看 API 返回的 `cycle.steps`：`status`/`off`/`on` 哪一步失败。
- 电源状态 `unknown`：插座 IP/端口/类型/认证/TLS 证书；先用手动 `curl` 测状态 URL。
- 插座状态一直 `off`：确认通道号（从 0 开始）和本地 API 开关。
- 自动重启不触发见 [POWER.md](POWER.md) 第 8 节。

### 局域网扫描找不到设备
- 扫描只覆盖 NAS 所在 `/24`，且需要设备回应 ARP/ICMP；防火墙可能不响应。
- 结果里的 `DELAY/STALE` 说明 ARP 有记录但主机没及时回 ping，通常仍可添加。
- 直接手动填 IP/MAC 更可靠。

---

## 7. 安全

- **网关不对外监听**：`127.0.0.1:6080`，只能经 nginx `/wsproxy/6080/` 访问；nginx 继承 Unraid `auth_request`，未登录会被 302 到 `/login`。
- **设备 token**：每台设备一个随机 token，存在 `devices.json`；`devices.list` 不返回 token，只有打开远程桌面时才下发。
- **VNC 密码**：x11vnc 的 `-rfbauth` 仍然生效；token + 密码两层。
- **VNC 不加密**：RFB 本身没有 TLS；局域网内也应设密码。远程请走 Tailscale，不要端口映射 5900/6080。
- **审计**：唤醒、打开 VNC、添加/删除设备、重启网关都会写 `/var/log/tanknas/audit.log`。
- `devices.json` 含 MAC/IP、VNC token 和智能插座密码/token，权限 0600，不要外传。
- 强制重启是物理断电；系统正在写盘时使用可能损坏数据，只在确认死机时用。

---

## 8. 文件与版本

| 文件 | 作用 |
|---|---|
| `app/lib/devices.php` | 设备注册表、WoL、探测、扫描、VNC 元数据、智能插座/强制重启 |
| `app/devices-watch.php` | 状态/自动唤醒守护进程 |
| `app/vnc-gateway.php` | WebSocket ↔ TCP 网关（PHP CLI） |
| `app/vnc/` | noVNC 1.5.0 静态资源（MPL-2.0） |
| `scripts/devices-watch.sh` | 守护进程启停 |
| `scripts/vnc-gateway.sh` | 网关启停/重启 |
| `tools/enable_hang_recovery_197.sh` | 目标机 panic/看门狗辅助脚本（在 .197 上 sudo 运行） |
| `/boot/config/plugins/tanknas/devices.json` | 设备清单（持久化） |
| `/var/tmp/tanknas/devices/state.json` | 运行状态（tmpfs） |

- v1.5.0：设备页、WoL、自动唤醒、局域网扫描、noVNC 网关。
- v1.6.0：智能插座电源控制、强制重启、卡死自动断电重启、看门狗辅助脚本。
- noVNC 版本：1.5.0（`app/vnc/VERSION`）。

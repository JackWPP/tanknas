# 死机强制重启：电源控制（v1.6）

**结论：Wake-on-LAN 只能把机器从关机/睡眠唤醒，不能复位已经死机的机器。**
真正的“强制重启”必须让机器**断一次电**，或者用带外硬件（IPMI / PiKVM / 继电器）按电源键。TankNAS 现在支持通过智能插座/继电器做这件事。


---

## 1. 方案对比

| 方案 | 成本 | 能复位死机 | 能看 BIOS/开机画面 | 备注 |
|---|---|---|---|---|
| **智能插座 + TankNAS 电源控制** | ￥30–120 | ✅ 断电再上电 | ❌ | 最推荐；本页重点 |
| **PiKVM / JetKVM / NanoKVM** | ￥300–1000+ | ✅ 继电器接 ATX 针 | ✅ HDMI + USB | 也可用“通用 HTTP”接入 |
| USB/串口继电器接主板电源针 | ￥20–60 | ✅ 模拟按电源键 | ❌ | 需要拆机接线；需有 HTTP/串口桥 |
| 主板 IPMI/BMC | 贵 | ✅ | ✅ | B450M 消费级主板没有 |
| 内核看门狗 + panic 自动重启 | 免费 | ⚠️ 只能处理内核/用户态卡死 | ❌ | 见第 6 节；整机硬件死锁无效 |

> 你的机器是 **AMD Ryzen 5 3600 + MSI B450M MORTAR MAX**，没有 vPro/AMT/IPMI。  
> 所以最实用的组合是：**智能插座（带外断电）+ BIOS 来电自启（可选）+ 内核看门狗（免费兜底）**。

---

## 2. 智能插座怎么选

必须是**能本地 HTTP 控制**的型号，不能只依赖厂商云：

| 类型 | 推荐 | 说明 |
|---|---|---|
| **Tasmota** | Sonoff S40/S31、刷了 Tasmota 的 ESP 插座 | `http://IP/cm?cmnd=Power%20On`；最稳 |
| **Shelly Gen1** | Shelly Plug S / 1PM | `http://IP/relay/0?turn=on` |
| **Shelly Gen2** | Shelly Plus Plug S | `http://IP/rpc/Switch.Set?id=0&on=true` |
| **ESPHome** | 自己刷的 ESP32/ESP8266 继电器 | `http://IP/switch/<id>/turn_on` |
| **通用 HTTP** | Home Assistant REST、PiKVM、USB 继电器网关 | 自定义开/关/状态 URL |

不建议：只支持米家/涂鸦云、没有局域网 API 的插座。除非你已经有 Home Assistant，可以用 HA 的 REST API 作为“通用 HTTP”适配。

### 网络建议

- 插座用 **2.4 GHz Wi-Fi**（多数插座不支持 5 GHz）。
- 在路由器上给插座固定 DHCP / 静态 IP。
- 给插座设置**本地用户名密码或 token**；TankNAS 会保存在闪存 `devices.json`（0600），API 返回时打码。
- 不要把插座管理端口映射到公网。

---

## 3. BIOS / 电源设置

在目标机 BIOS/UEFI 里：

- `Wake on LAN` / `Power On by PCI-E`：**Enabled**
- `Restore on AC Power Loss` / `AC Back`：**Power On**（可选，但推荐）
- `ErP` / `EuP`：**Disabled**（ErP 会切断关机后的待机供电）
- 使用**有线网**做 WoL

即使 `Restore on AC Power Loss` 是关闭的，TankNAS 的强制重启也会在通电后**再发一次魔术包**，通常仍能启动；但开启来电自启更稳。

Windows 还需关闭“快速启动”；Linux 确保 `ethtool` 里 `Wake-on: g`。

---

## 4. 在 TankNAS 里配置

1. 打开 **设备** → 目标设备 → **编辑**。
2. 拉到“电源控制（死机强制重启）”：
   - **类型**：Tasmota / Shelly Gen1 / Shelly Gen2 / ESPHome / 通用 HTTP
   - **协议**：http（局域网插座一般 http）
   - **主机/IP**：插座 IP
   - **端口**：通常 80
   - **通道**：多路插座/多路继电器从 0 开始；Tasmota 第 1 路是 0，第 2 路是 1
   - **用户名/密码**：可选（HTTP Basic）
   - **Bearer Token**：可选（HA / PiKVM）
   - **断电时长**：默认 6 秒（3–60）
   - **上电后自动发魔术包**：默认开
   - **卡死后自动断电重启**：默认关；见第 5 节
3. 保存后设备卡上会出现 **电源 开/关** 和 **强制重启** 按钮。

### 各适配器对应的请求

| 类型 | 开 | 关 | 状态 |
|---|---|---|---|
| Tasmota | `/cm?cmnd=Power%20On` | `/cm?cmnd=Power%20Off` | `/cm?cmnd=Power` |
| Tasmota 第 2 路 | `Power2%20On` | `Power2%20Off` | `Power2` |
| Shelly Gen1 | `/relay/0?turn=on` | `/relay/0?turn=off` | `/status` |
| Shelly Gen2 | `/rpc/Switch.Set?id=0&on=true` | `...on=false` | `/rpc/Switch.GetStatus?id=0` |
| ESPHome | `/switch/<entity>/turn_on` | `/turn_off` | `/switch/<entity>` |
| 通用 HTTP | 自定义 `on_url` | `off_url` | `status_url` |

通用 URL 支持占位符：`{base}`、`{host}`、`{port}`、`{channel}`、`{entity}`。

### Home Assistant 示例

如果已经有 HA，推荐在 HA 里建两个“webhook 自动化”或脚本，然后填通用 HTTP：

```
on_url  = http://HA_IP:8123/api/webhook/tanknas_plug_on
off_url = http://HA_IP:8123/api/webhook/tanknas_plug_off
method  = POST
token   = 可留空（webhook 默认不校验）
```

直接调用 HA 的 `switch.turn_on` 服务需要 JSON 请求体（`entity_id`），当前通用适配器发送空 body；用 webhook 包装更稳。

### PiKVM 示例

PiKVM 的 ATX 电源接口（具体路径以你的 PiKVM 版本为准）：

```
on_url  = https://PIKVM_IP/api/atx/power?action=on
off_url = https://PIKVM_IP/api/atx/power?action=off
token   = PiKVM 的 API token
```

PiKVM 的电源动作通常是 POST，而通用适配器对开/关/状态使用**同一个** HTTP 方法。如果你需要状态走 GET、动作走 POST，建议在 Home Assistant 或 PiKVM 侧做两个 webhook 包装，再填通用 HTTP。自签名证书请勾选“跳过 HTTPS 证书校验”。

---

## 5. 强制重启与自动重启

### 5.1 手动“强制重启”

设备卡 → **强制重启**：

1. 弹窗要求输入 `FORCE` 确认。
2. 后端读取插座状态：
   - 如果当前是 **关**：直接上电 → 等 2 秒 → 魔术包。
   - 如果当前是 **开/未知**：断电 → 等 `off_delay` 秒 → 上电 → 等 2 秒 → 魔术包。
3. 返回每一步结果；页面轮询设备上线。
4. 写 `/var/log/tanknas/devices.log` 和审计日志。

> **风险**：如果系统还在写盘（只是网络/界面卡住），突然断电可能损坏文件系统。只在**确定死机、完全无响应**时使用。

### 5.2 自动断电重启（可选）

在设备编辑里开启“卡死后自动断电重启”：

- 前提：设备 `auto_wake` 开启、配置了电源、且插座状态能读到 **开**。
- 触发：离线 ≥ `cycle_after`（默认 900 秒）且已发过 **至少 2 次** WoL 仍离线。
- 动作：断电 → 上电 → 魔术包。
- 每个离线周期最多 `max_cycles` 次（默认 1，0 关闭）；设备上线后计数清零。
- 两次自动重启尝试之间至少间隔 300 秒。
- 如果插座报告 **关**，不会触发自动重启；`auto_wake` 会先把插座打开再发 WoL。

推荐值：
- `cycle_after = 600–900` 秒
- `max_cycles = 1`
- `wake_cooldown = 600` 秒

这样机器正常关机后不会被立刻断电重上电；只有“插座有电、机器 ping 不通、WoL 两次无效”才判定为卡死。

---

## 6. 内核看门狗 / panic（免费兜底）

在 .197 上执行：

```bash
sudo tools/enable_hang_recovery_197.sh          # 应用
sudo tools/enable_hang_recovery_197.sh --status # 查看
```

脚本会：

1. 写入 `/etc/sysctl.d/99-tanknas-hang.conf`：
   - `kernel.panic=10`：内核 oops/panic 后 10 秒自动重启
   - `kernel.panic_on_oops=1`
   - `kernel.hung_task_panic=1`、`hung_task_timeout_secs=120`
   - `kernel.hardlockup_panic=1`、`kernel.softlockup_panic=1`
   - `kernel.panic_on_io_nmi=1`、`kernel.nmi_watchdog=1`
2. 尝试加载 `sp5100_tco`（AMD FCH 硬件看门狗），失败则回退 `softdog`。
3. 如果有 `/dev/watchdog`，配置 systemd：
   - `RuntimeWatchdogSec=30s`
   - `RebootWatchdogSec=10min`

**能覆盖**：内核死锁、soft lockup、hung task、部分用户态完全卡死。
**不能覆盖**：整机硬件级死锁、BIOS 卡死、电源/主板故障——那种情况只能智能插座断电。

脚本不会修改 GRUB/BIOS；可逆：删除 `/etc/sysctl.d/99-tanknas-hang.conf`、`/etc/systemd/system.conf.d/99-tanknas-watchdog.conf`、`/etc/modules-load.d/tanknas-watchdog.conf` 后重启。

---

## 7. 安全与限制

- 插座密码/token 存在 `/boot/config/plugins/tanknas/devices.json`（0600）；`devices.list` 只返回 `pass_set`/`token_set`，不返回明文。
- 电源控制接口仅 root（Post + CSRF）。
- 插座一般只支持 HTTP 明文；只放在局域网，不要映射到公网。
- 通用 HTTP 适配器只允许 http/https，不跟随重定向；仍建议只填自己的内网设备。
- 断电重启不是“优雅关机”；对数据库/虚拟机等有写入风险的机器要谨慎。
- 目前只支持单路/多路开关，不支持调压、UPS 关机等。

---

## 8. 排障

| 现象 | 检查 |
|---|---|
| 电源状态“未知” | 插座 IP/端口/类型是否正确；`curl` 手动访问状态 URL；局域网是否隔离 |
| 状态一直“关” | 插座本地 API 是否启用；通道号是否正确（从 0 开始） |
| 401/403 | 用户名密码/Bearer token；Shelly 是否开启认证 |
| TLS 错误 | 自签名证书勾选“跳过 HTTPS 证书校验”，或把协议改成 http |
| 强制重启后仍不上线 | 插座是否真的断电（听继电器/看功率）；BIOS 来电自启/WoL；网线 |
| 自动重启不触发 | `auto_wake` 是否开；插座状态是否读到“开”；是否已 2 次 WoL；`cycle_after` 是否到；`max_cycles` 是否为 0 |
| 只想手动、不想自动 | 关闭“卡死后自动断电重启” |

日志：

```bash
tail -50 /var/log/tanknas/devices.log
grep power /var/log/tanknas/audit.log | tail
tail -20 /var/log/tanknas/devices-watch.log
```

API 调试：

```bash
CSRF=$(php -r '$v=parse_ini_file("/var/local/emhttp/var.ini"); echo $v["csrf_token"];')
curl -s "http://127.0.0.1/plugins/tanknas/api.php?action=devices.power&id=pc-197" | jq
curl -s -X POST "http://127.0.0.1/plugins/tanknas/api.php?action=devices.power.cycle" \
  -H "X-TN-CSRF: $CSRF" -d "csrf_token=$CSRF&id=pc-197&confirm=FORCE" | jq
```

---

## 9. 实测记录（2026-11-14）

用本地 mock 插座验证了全部适配器：

- Tasmota / Shelly Gen1 / Shelly Gen2 / ESPHome / 通用 HTTP 的“状态 / 开 / 关”均正确。
- 完整断电重启：`on → off → 等 3 秒 → on → 魔术包`，耗时约 5 秒（3 秒断电 + 2 秒等待）。
- 自动卡死重启：临时设备离线 + 两次 WoL 失败后，自动执行断电重启 1 次；`power_cycles=1`，之后按 `max_cycles` 停止。
- 这是软件层验证；**真实插座/真实断电**需要你接上插座后按第 4 节配置并点一次“强制重启”确认。

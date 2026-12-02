# TankNAS 文档地图（分级）

文档按「离产品的距离」分三级，按需下钻，不必一次读完：

| 级别 | 目录 | 读者 | 内容 |
|---|---|---|---|
| L0 产品入口 | 根目录 [README](../README.md) / [AGENTS](../AGENTS.md) | 所有人 / AI Agent | 是什么、截图、快速开始、接管与适配 |
| L1 使用指南 | [`guide/`](guide/) | 日常使用者 | 功能怎么用：[下载中心](guide/DOWNLOADS.md) · [设备/WoL/VNC](guide/DEVICES.md) · [死机强制重启](guide/POWER.md) |
| L2 部署运维 | [`ops/`](ops/) | 部署/运维者 | [运维手册](ops/OPS.md) · [网盘备份](ops/CLOUD-BACKUP.md) · [摄像头 NAS 池](ops/CAMERA-NAS.md) |
| L3 架构与参考 | [`dev/`](dev/) | 二次开发者 | [架构](dev/ARCHITECTURE.md) · [API 参考](dev/API.md) · [性能基准](dev/BENCHMARKS.md) |

截图统一存放在 [`screenshots/`](screenshots/)，被各级文档引用。

## 阅读路径建议

- **第一次接触**：README → 挑一个 L1 指南上手。
- **要部署到自己的 Unraid**：AGENTS.md（站点常量清单）→ L2 运维手册。
- **要改代码 / 加功能**：L3 架构 → API 参考 → AGENTS.md 工程约定。
- **排查问题**：L2 运维手册 → L3 架构对应子系统章节。
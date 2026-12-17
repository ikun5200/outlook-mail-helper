# Outlook Mail Helper / Outlook 邮箱助手

本地运行的 **Outlook / Hotmail 多账号验活 + 批量收件 + 验证码提取** 工具。

> 基于 [CN-Root/OutlookPanel](https://github.com/CN-Root/OutlookPanel)（MIT）二改，协议 **MIT**。  
> 面向「自己管理自己的邮箱号池」场景：导入 OAuth 凭证、后台并发验活、读信提码。

---

## 功能

- 批量导入 `email----password----client_id----refresh_token`
- **后台真并发验活**（独立 CLI worker + `curl_multi`，关面板不中断）
- 多选 / 全选 / 反选，**批量删除**（选中 / Live / Dead / 全部）
- **批量备注**（设置 / 追加 / 清空）
- HTTP / SOCKS5 代理（OAuth + IMAP 全链路）
- 收件箱 / 垃圾箱 / 合并视图，验证码与链接提取
- 设置页全量可配：并发、超时、IMAP 主机、OAuth scope、验证码规则等
- **定时任务**（独立 scheduler 容器，默认关闭）：定时刷新 token（仅写回 refresh_token）、自动检测账号状态、连续失败阈值、可选自动删除 Dead 账号、TG 汇总
- **全量管理外部 API**：账号增删改/导入导出、批量验活/刷新令牌、后台任务管理、设置读取修改（敏感字段脱敏）、批量取码取信
- **邮件自动化中心**：定时收信监听、关键词/正则规则、事件流、带 HMAC 签名的 Webhook 推送、Telegram 通知、取码会话 Watch API
- **安全治理中心**：多 API Key（哈希存储、作用域、IP 白名单、独立限流、有效期、轮换）、审计日志、登录限流、CSRF 保护
- **号池健康中心**：存活趋势与每日快照、令牌刷新质量、错误归因（Token/IMAP/网络/限流等）、阈值告警（TG）
- **备份与迁移中心**：AES-256-GCM 加密快照、恢复预检对比、恢复前自动快照、定时加密备份与保留份数、WebDAV 上传、CLI 备份/恢复
- 首页导航栏内置 GitHub 入口与版本号
- **全新响应式界面**：Graphite + Cobalt 设计系统、深浅主题、移动端底部导航与全屏弹层、快捷搜索 `/` 或 `Ctrl/Cmd+K`、卡片/列表密度切换
- Windows 双击 exe / Linux 命令行启动

---

## 快速开始

### Docker（推荐）

```bash
docker run -d \
  --name outlook-mail-helper \
  -p 17891:17891 \
  -v $(pwd)/data:/var/www/app/data \
  ghcr.io/ikun5200/outlook-mail-helper:latest
```

或使用 docker-compose（推荐，会同时启动 Web 服务与 scheduler 定时任务容器）：

```bash
# 克隆仓库（或下载 docker-compose.yml）
git clone https://github.com/ikun5200/outlook-mail-helper.git
cd outlook-mail-helper
docker compose up -d
```

> 单容器 `docker run` 只包含 Web 服务；需要定时刷新令牌/自动检测状态时请使用 docker compose，它会额外运行 `outlook-mail-helper-scheduler` 容器。定时任务默认全部关闭，可在后台「设置 -> 定时任务」中开启。

浏览器打开 `http://127.0.0.1:17891`，默认账号 `admin` / `admin123`（首次登录强制改密）。

### Windows

1. 下载 Release 中的 `Outlook邮箱助手-Windows版.zip`
2. 解压后双击 **`Outlook邮箱助手.exe`**
3. 浏览器打开 `http://127.0.0.1:17890`
4. 默认账号：`admin` / `admin123`（**首次登录强制改密**）

### Linux

```bash
tar -xzf outlook-mail-helper-linux-amd64.tar.gz
cd outlook-mail-helper
chmod +x outlook-mail-helper
./outlook-mail-helper
```

需要系统已安装 PHP 8.1+（cli + curl + openssl + mbstring + pdo_sqlite），或自行放置 `runtime/php/`。

### 从源码运行

```bash
cd app
php -S 127.0.0.1:17890 -t . router.php
```

---

## 导入格式

```text
user@outlook.com----密码----client_id----refresh_token
user2@hotmail.com----密码----client_id----refresh_token
```

分隔符可在设置中修改。

---

## 截图说明（界面）

- 顶部：导入 / 批量验活 / 导出 Live·Dead / 设置
- 卡片：勾选多选、备注、状态 LIVE/DEAD
- 底部黑条：已选数量 → 删除 / 备注 / 验活选中
- 验活：后端任务，顶部进度条可「后台运行」

---

## 安全说明（请读）

- 默认**只监听 127.0.0.1**，不要改成 `0.0.0.0` 裸奔公网。
- 数据库 `app/data/mail.db` 含 refresh_token，**等同邮箱钥匙**，勿明文上传网盘。
- 邮件预览使用 sandbox iframe；仍建议只导入你有权使用的账号。
- 本工具**不提供**批量注册、撞库、未授权访问他人邮箱的能力或教程。

详见 [USER_GUIDE.md](./USER_GUIDE.md) 与 [DISCLAIMER.md](./DISCLAIMER.md)。

---

## 开发

```text
app/                    PHP 应用
  api.php               HTTP API
  api_external.php      外部管理 API (/api/v1)
  check_engine.php      curl_multi 验活引擎
  job_store.php         后台任务状态
  scheduler_lib.php     定时任务库（令牌刷新 / 自动检测）
  cli/check_worker.php  后台任务 worker
  cli/scheduler.php     常驻定时调度器（scheduler 容器）
  dashboard.php         前端
launcher/               Go 启动器源码（编译 exe / linux 二进制）
```

编译启动器：

```bash
cd launcher
go build -ldflags="-s -w" -o Outlook邮箱助手.exe .
# linux:
GOOS=linux GOARCH=amd64 go build -ldflags="-s -w" -o outlook-mail-helper .
```

---

## License

[MIT](./LICENSE) — 见 [NOTICE](./NOTICE) 第三方归属。

## Disclaimer

**软件按现状提供，作者不对滥用、封号、数据丢失、法律风险负责。**  
完整声明：[DISCLAIMER.md](./DISCLAIMER.md)

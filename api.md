# Outlook 邮箱助手 - 外部 API 文档

通过标准 RESTful API 将邮箱管理能力开放给第三方系统调用。

---

## 认证方式

**多 API Key（v4.0.0 起）** — 在管理后台 `安全中心`（`security.php`）创建与管理。

```http
X-API-Key: omh_xxxxxxxxxxxxxxxxxxxxxxxx
```

> 旧版 `settings.api_key` 会首次启动时自动迁移为全权限 Key。`api_enabled` 仍是全局总开关；`api_key` Query 参数仅作兼容保留，建议只用请求头。

### 作用域（Scopes）

创建 Key 时勾选最小必要权限（`admin` 拥有全部权限）：

| 作用域 | 可访问接口 |
|--------|------------|
| read | `/ping`、`/stats`、`/accounts` 查询、`/events` 读取 |
| code | `/code`、`/mails`、`/accounts/{id}/mails`、`/accounts/{id}/code` |
| write | 账号增删改/导入/备注/验活/刷新令牌 |
| jobs | `/jobs`、`/scheduler/*` |
| settings | `/settings`、`/groups/reclassify` |
| export | `/export` |
| automation | `/rules*`、`/webhooks*`、`/webhook-deliveries*`、`/watch*` |
| backup | `/backups*`（列表/创建/预检/恢复） |
| admin | 全部权限 |

每个 Key 支持独立 IP 白名单、独立速率限制、有效期、启用停用与轮换；密钥明文只在创建/轮换时显示一次，数据库仅保存 SHA-256 哈希与前缀。缺少权限返回 code `403`。

---

## 速率限制

默认每分钟 **60** 次请求（可在后台设置中调整）。超限返回 code `429`。

---

## 响应格式

```json
{
  "code": 0,
  "message": "success",
  "data": { ... }
}
```

| code | 含义 |
|------|------|
| 0    | 成功 |
| 400  | 参数错误 |
| 401  | 认证失败 |
| 403  | API Key 缺少作用域权限 / CSRF 校验失败 |
| 404  | 接口/资源不存在 |
| 409  | 冲突（已有任务运行 / 调度器忙） |
| 429  | 频率限制 |
| 500  | 服务错误 |

> 本项目 API 错误统一返回 JSON 中的 `code` 字段（HTTP 状态码通常为 200，路由不存在等个别情况仍按约定返回）。

---

## 接口列表

### 1. 服务状态

```
GET /api/v1/ping
```

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "version": "1.0.5",
    "service": "Outlook Mail Helper API",
    "time": "2025-06-15 12:00:00",
    "uptime": 1,
    "accounts": { "total": 500, "live": 420, "dead": 80 }
  }
}
```

---

### 2. 账号统计

```
GET /api/v1/stats
```

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "total": 500,
    "live": 420,
    "dead": 80,
    "unknown": 0,
    "groups": { "hotmail": 200, "outlook": 250, "other": 50 }
  }
}
```

---

### 3. 账号列表

```
GET /api/v1/accounts
```

**请求参数：**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| status | string | 否 | 状态筛选：all / live / dead / unknown，默认 all |
| group | string | 否 | 邮箱分组：all / hotmail / outlook / other，默认 all |
| search / q | string | 否 | 邮箱/备注关键词搜索 |
| page | int | 否 | 页码，默认 1 |
| page_size | int | 否 | 每页条数，1~300，默认 50 |

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "page": 1,
    "page_size": 50,
    "total": 1,
    "items": [
      {
        "id": 1,
        "email": "user@outlook.com",
        "remark": "主号",
        "status": "live",
        "mail_group": "outlook",
        "has_password": true,
        "has_token": true,
        "last_check_at": "2025-06-15 11:30:00",
        "last_error": null,
        "consecutive_fail": 0,
        "last_token_refresh_at": "2025-06-15 11:30:00",
        "created_at": "2025-06-01 08:00:00"
      }
    ]
  }
}
```

---

### 4. 账号创建 / 更新 / 删除

#### 4.1 创建或按邮箱更新单条账号

```
POST /api/v1/accounts
```

请求体（JSON）支持两种方式：

```json
{
  "raw": "user@outlook.com----密码----client_id----refresh_token",
  "remark": "可选备注"
}
```

或分字段：

```json
{
  "email": "user@outlook.com",
  "password": "密码",
  "client_id": "client_id",
  "refresh_token": "refresh_token",
  "remark": "备注"
}
```

同邮箱已存在时会更新凭证并把状态重置为 `unknown`。返回：

```json
{
  "code": 0,
  "message": "success",
  "data": { "id": 1, "updated": false, "mail_group": "outlook" }
}
```

#### 4.2 单账号详情

```
GET /api/v1/accounts/{id}
```

返回账号公开字段（不返回 `password`、`client_id`、`refresh_token` 明文），包含 `consecutive_fail`、`last_token_refresh_at` 等。

#### 4.3 更新单账号

```
PUT /api/v1/accounts/{id}
PATCH /api/v1/accounts/{id}
```

可更新字段（仅传入需要修改的字段）：

| 字段 | 说明 |
|------|------|
| email | 邮箱地址（会重新计算 mail_group） |
| password | 密码 |
| client_id | OAuth Client ID |
| refresh_token | OAuth Refresh Token |
| remark | 备注 |
| status | live / dead / unknown |
| mail_group | hotmail / outlook / other |

#### 4.4 删除单账号

```
DELETE /api/v1/accounts/{id}
```

#### 4.5 批量删除

```
POST /api/v1/accounts/delete
```

```json
{ "scope": "selected", "ids": [1, 2, 3] }
```

或按筛选删除：

```json
{ "scope": "dead", "group": "all", "search": "" }
```

`scope` 可为 `selected`（配合 ids）/ `all` / `live` / `dead` / `unknown`。

---

### 5. 批量导入与备注

#### 5.1 批量导入

```
POST /api/v1/accounts/import
```

支持三种请求体：

```json
{ "text": "user1@outlook.com----p----cid----rt\nuser2@hotmail.com----p----cid----rt", "line_offset": 0 }
```

```json
{ "accounts": [ { "email": "a@outlook.com", "password": "p", "client_id": "cid", "refresh_token": "rt" } ] }
```

或直接 POST 纯文本，一行一条。

返回：

```json
{
  "code": 0,
  "message": "success",
  "data": { "added": 2, "updated": 0, "failed": 0, "errors": [], "total_lines": 2 }
}
```

#### 5.2 批量备注

```
POST /api/v1/accounts/remark
```

```json
{ "ids": [1, 2], "mode": "append", "remark": "已验活" }
```

`mode`：`set` / `append` / `clear`；也可以不传 `ids`，传 `scope`（all/live/dead/unknown）配合 `group` / `search` 批量操作。

---

### 6. 拉取邮件与验证码

#### 6.1 单账号邮件

```
GET /api/v1/accounts/{id}/mails
```

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| folder | string | 否 | INBOX / Junk / all，默认 all |
| limit | int | 否 | 拉取封数，默认 20，上限由后台设置决定 |
| include_body | bool | 否 | 是否返回邮件正文 |
| keyword / search | string | 否 | 按主题/发件人/正文关键词过滤 |
| min_len / max_len | int | 否 | 本次验证码提取最短/最长位数 |
| keywords | string | 否 | 本次验证码关键词，逗号分隔 |
| loose_6digit | bool | 否 | 是否额外匹配独立 6 位数字 |
| extract_links | bool | 否 | 是否提取链接 |

每封邮件返回 `codes` 和 `links`，开启 `include_body` 时包含 `body`。

#### 6.2 单账号提取验证码

```
GET /api/v1/accounts/{id}/code
```

参数同上，另可用 `force=1` 跳过 `status=live` 限制。返回：

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "email": "user@outlook.com",
    "codes": ["123456"],
    "codes_count": 1,
    "extracted_from": [{ "subject": "您的验证码", "from": "noreply@example.com", "date": "..." }],
    "mails_checked": 15
  }
}
```

#### 6.3 批量取码

```
GET /api/v1/code
```

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| email / domain / account_id / group | - | 否 | 匹配条件，优先级 email > account_id > domain > group |
| folder | string | 否 | INBOX / Junk / all，默认 all |
| limit | int | 否 | 每账号拉取封数，默认 20 |
| max_accounts | int | 否 | 最多匹配几个账号，默认 5，上限 20 |
| keyword / search | string | 否 | 过滤邮件关键词 |
| min_len / max_len / keywords / loose_6digit / extract_links | - | 否 | 单次验证码提取规则覆盖 |

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "matched_accounts": 3,
    "all_codes": ["123456", "789012", "CDE345"],
    "results": [
      { "email": "user1@hotmail.com", "codes": ["123456"], "mails_checked": 20 }
    ]
  }
}
```

#### 6.4 批量取信

```
GET /api/v1/mails
```

过滤参数与 `/code` 相同，另支持 `folder`、`limit`、`max_accounts`、`include_body`、`keyword`、`code_opts` 等。返回每个账号的邮件列表：

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "matched_accounts": 2,
    "results": [
      { "id": 1, "email": "user1@outlook.com", "mails": [ ... ], "mail_count": 3 }
    ]
  }
}
```

---

### 7. 账号验活与令牌刷新

#### 7.1 同步验活

```
POST /api/v1/accounts/check
```

```json
{ "ids": [1, 2, 3], "imap_probe": true, "update_token": true }
```

单次上限由后台 `api_check_batch_max` 控制（默认 20）。同步返回结果并更新数据库状态：

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "total": 3, "live": 2, "dead": 0, "unknown": 1,
    "results": [
      { "id": 1, "email": "user1@outlook.com", "status": "live", "error": null, "stage": null }
    ]
  }
}
```

#### 7.2 同步刷新令牌

```
POST /api/v1/accounts/refresh-token
```

```json
{ "ids": [1, 2, 3] }
```

或按筛选：

```json
{ "scope": "all", "status": "live", "group": "all" }
```

仅用 `refresh_token` 换取新令牌并写回新的 `refresh_token`（`access_token` 不落库，也不改变账号状态），返回成功/失败与是否写回：

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "total": 3, "success": 3, "failed": 0, "updated": 1,
    "results": [
      { "id": 1, "email": "user1@outlook.com", "ok": true, "refresh_token_updated": true }
    ]
  }
}
```

单次同步刷新受 `api_check_batch_max` 限制，大批量请用下方的后台任务接口。

---

### 8. 后台任务（验活 / 刷新令牌）

#### 8.1 启动后台任务

```
POST /api/v1/jobs
```

```json
{
  "ids": [1, 2, 3],
  "mode": "check",
  "concurrency": 10,
  "imap_probe": true,
  "update_token": true
}
```

也可以按筛选启动（不传 `ids`）：

```json
{ "scope": "live", "group": "hotmail", "mode": "refresh" }
```

`mode`：`check`（验活）/ `refresh`（仅刷新令牌）。启动成功返回 `job_id` 与任务摘要；已有任务运行时返回 code `409`。

#### 8.2 任务列表 / 详情 / 取消

```
GET  /api/v1/jobs?limit=15
GET  /api/v1/jobs/{id}
POST /api/v1/jobs/{id}/cancel
```

`GET /api/v1/jobs/active` 可查询当前活跃任务，`POST /api/v1/jobs/active/cancel` 可取消当前活跃任务。

---

### 9. 导出

```
GET /api/v1/export
```

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| type | string | 否 | all / live / dead / unknown，默认 all |
| group | string | 否 | all / hotmail / outlook / other |
| search / q | string | 否 | 关键词搜索 |
| format | string | 否 | txt（默认）或 json |

`txt` 返回 `content` 字符串；`json` 返回 `accounts` 数组（包含凭证字段，请妥善保管 API 访问权限）。

---

### 10. 设置管理

#### 10.1 读取设置

```
GET /api/v1/settings
```

返回全部设置；`api_key`、`proxy_pass`、`tg_token` 等敏感字段已脱敏为 `********`。

#### 10.2 修改设置

```
POST /api/v1/settings
PATCH /api/v1/settings
```

只传需要修改的字段即可，例如：

```json
{
  "token_refresh_enabled": "1",
  "auto_check_enabled": "1",
  "check_fail_threshold": "4"
}
```

未知设置项会返回 code `400`；密码类字段传 `********` 会被忽略（保持原值）。

#### 10.3 重算邮箱分组

```
POST /api/v1/groups/reclassify
```

---

### 11. 定时任务（Scheduler）

定时任务由独立的 `outlook-mail-helper-scheduler` 容器执行（`docker-compose.yml` 已包含），配置由设置项控制，**默认全部关闭**。

- **令牌定时刷新**：仅处理 `live` / `unknown` 账号，按最久未刷新顺序分批轮转；用 `refresh_token` 换新令牌并写回新的 `refresh_token`，`access_token` 不落库；**不探测 IMAP、不改变账号状态**。
- **账号状态定时检测**：按最久未检测顺序轮询；连续失败达到 `check_fail_threshold`（默认 3 次）才标 `Dead`，未达阈值标 `unknown`；可选自动删除确认 Dead 的账号（默认关闭，需手动打开）；可选 TG 汇总（需配置 TG Token/Chat ID）。
- **邮件监听 / 健康快照 / 定时加密备份**：分别见第 12 / 14 / 15 节，默认全部关闭。
- 定时任务与手动后台任务互斥：后台任务运行中会跳过本轮。

#### 11.1 查看调度状态

```
GET /api/v1/scheduler/status
```

返回 `token_refresh` / `auto_check` / `mail_watch` / `health` / `backup` 的开关、间隔、批大小、最近执行时间与最近结果摘要。

#### 11.2 立即执行一次

```
POST /api/v1/scheduler/run
```

```json
{ "task": "token_refresh" }
```

`task` 可为 `token_refresh` / `auto_check` / `mail_watch` / `health` / `backup`；按当前批大小立即执行一次并返回摘要与统计。

#### 定时任务设置项

| 设置项 | 默认值 | 说明 |
|--------|--------|------|
| token_refresh_enabled | 0（关） | 启用定时刷新令牌 |
| token_refresh_interval_minutes | 360 | 刷新间隔（分钟） |
| token_refresh_batch | 20 | 每次刷新数量（按最久未刷新轮转） |
| token_refresh_concurrency | 10 | 刷新并发数 |
| auto_check_enabled | 0（关） | 启用定时检测账号状态 |
| auto_check_interval_minutes | 1440 | 自动检测间隔（分钟） |
| auto_check_batch | 200 | 每次检测数量 |
| auto_check_concurrency | 5 | 检测并发数 |
| auto_check_imap_probe | 1 | 自动检测时探测 IMAP |
| check_fail_threshold | 3 | 自动检测连续失败阈值（次数） |
| auto_delete_dead_enabled | 0（关） | 自动删除定时检测确认的 Dead 账号（不可恢复，需手动开启） |
| scheduler_tg_notify | 1 | 定时检测后发送 TG 汇总（需配置 TG） |

---

### 12. 邮件自动化（v3.0.0）

规则、事件、Webhook 与取码会话接口：

| 接口 | 说明 |
|------|------|
| `GET /api/v1/events?after_id=&limit=&account_id=&email=&include_ignored=1` | 按 ID 游标拉取邮件事件（默认按 ID 倒序，`after_id` 时正序） |
| `GET /api/v1/events/{id}` | 单条事件详情 |
| `GET /api/v1/rules` | 规则列表 |
| `POST /api/v1/rules` | 新建规则：`name`、`match_field`(any/subject/from/body)、`match_pattern`（关键词或 `re:/正则/i`）、`action`(notify/ignore)、`notify_tg`、`fire_webhook`、`priority`、`enabled` |
| `PUT/PATCH /api/v1/rules/{id}` | 更新规则（支持只传需要修改的字段） |
| `DELETE /api/v1/rules/{id}` | 删除规则 |
| `GET /api/v1/webhooks` | Webhook 端点列表（含 secret） |
| `POST /api/v1/webhooks` | 新建端点：`name`、`url`、`secret`（可留空自动生成）、`enabled` |
| `PUT/PATCH /api/v1/webhooks/{id}` | 更新端点 |
| `DELETE /api/v1/webhooks/{id}` | 删除端点 |
| `POST /api/v1/webhooks/{id}/test` | 发送测试事件 |
| `GET /api/v1/webhook-deliveries?endpoint_id=&limit=` | 投递日志 |
| `POST /api/v1/webhook-deliveries/{id}/retry` | 重试投递 |
| `POST /api/v1/watch` | 创建取码会话：`account_id` 或 `email`，可选 `keyword`、`timeout_seconds`（默认 300） |
| `GET /api/v1/watch/{id}` | 轮询取码会话；匹配到新事件后状态变为 `found` 并返回 `codes`/`links` |
| `POST /api/v1/watch/{id}/cancel` | 取消取码会话 |

Webhook 以 JSON POST 发送，头部包含：

- `X-OMH-Signature: sha256=<hex(HMAC_SHA256(secret, raw_body))>`
- `X-OMH-Event-Id: <event id>`

事件 Payload 字段：`event_type`、`id`、`account_id`、`email`、`folder`、`subject`、`from`、`date`、`codes`、`links`、`body_preview`、`created_at`。

定时收信监听相关设置（后台「设置 → 邮件自动化」）：

| 设置项 | 默认值 | 说明 |
|--------|--------|------|
| mail_watch_enabled | 0（关） | 启用定时收信监听 |
| mail_watch_interval_minutes | 5 | 扫描间隔（分钟） |
| mail_watch_batch | 10 | 每次扫描账号数（live 账号轮转） |
| mail_watch_limit | 10 | 每账号拉取封数 |
| mail_watch_folder | all | 监听文件夹：all / INBOX / Junk |
| mail_watch_default_tg | 0 | 未命中规则时默认 TG 通知 |
| mail_watch_default_webhook | 1 | 未命中规则时默认触发 Webhook |
| webhook_max_attempts | 3 | 投递失败最大尝试次数 |
| webhook_timeout | 10 | 投递超时（秒） |

`POST /api/v1/scheduler/run` 的 `task` 支持 `token_refresh` / `auto_check` / `mail_watch` / `health` / `backup`；`GET /api/v1/scheduler/status` 包含对应任务状态。

---

### 14. 健康中心与趋势（v5.0.0）

后台 `health.php` 展示号池健康概览、存活趋势图、错误归因、近期告警与检测/刷新事件。所有读取类接口使用 `read` 作用域，手动快照需要 `write` 或 `admin`。

| 接口 | 说明 |
|------|------|
| `GET /api/v1/health/summary` | 当前健康概览：总数/Live/Dead/Unknown、存活率、今日刷新成功/失败/失败率、令牌新鲜度、近 24h 检测失败、告警配置、最近快照结果与近期告警 |
| `GET /api/v1/health/errors?days=7` | 错误归因：近 N 天检测失败分类计数 + 当前 Dead 账号原因分布 |
| `GET /api/v1/health/events?limit=&account_id=&email=&event_type=&status=&days=` | 检测/刷新事件明细（`event_type` 可为 `check` / `refresh`） |
| `GET /api/v1/stats/trends?days=30` | 每日快照趋势（`date/total/live/dead/unknown/refresh_ok/refresh_fail`），自动刷新今日快照 |
| `POST /api/v1/health/snapshot` | 立即生成今日快照并评估告警，返回快照、上次快照、告警与 TG 结果 |

健康快照与告警设置（后台「设置 → 健康与告警」）：

| 设置项 | 默认值 | 说明 |
|--------|--------|------|
| health_snapshot_enabled | 0（关） | 启用 scheduler 定时健康快照 |
| health_snapshot_interval_minutes | 1440 | 快照间隔（分钟） |
| health_alert_enabled | 0（关） | 启用 TG 告警通知 |
| health_alert_live_drop_percent | 10 | Live 数量较上次快照下降达到该百分比触发告警 |
| health_alert_dead_ratio_percent | 50 | Dead 账号占比达到该百分比触发告警 |
| health_alert_refresh_fail_percent | 20 | 今日刷新失败率达到该百分比触发告警（当日刷新次数 ≥ 5 时评估） |

后台内部接口（需登录 + CSRF）：`health_summary`、`health_trends`、`health_errors`、`health_events`、`health_run_snapshot`。

---

## 使用示例

### curl

```bash
# 查看服务状态
curl -H "X-API-Key: your_key" http://127.0.0.1:17891/api/v1/ping

# 获取 Live 状态的 hotmail 账号
curl -H "X-API-Key: your_key" \
  "http://127.0.0.1:17891/api/v1/accounts?status=live&group=hotmail&page_size=10"

# 批量取 hotmail.com 域名的验证码
curl -H "X-API-Key: your_key" \
  "http://127.0.0.1:17891/api/v1/code?domain=hotmail.com&limit=30"

# 新建账号
curl -X POST -H "X-API-Key: your_key" -H "Content-Type: application/json" \
  -d '{"email":"user@outlook.com","password":"p","client_id":"cid","refresh_token":"rt"}' \
  http://127.0.0.1:17891/api/v1/accounts

# 验活指定账号
curl -X POST -H "X-API-Key: your_key" -H "Content-Type: application/json" \
  -d '{"ids":[1,2,3]}' \
  http://127.0.0.1:17891/api/v1/accounts/check

# 刷新指定账号令牌
curl -X POST -H "X-API-Key: your_key" -H "Content-Type: application/json" \
  -d '{"ids":[1,2,3]}' \
  http://127.0.0.1:17891/api/v1/accounts/refresh-token

# 查看定时任务状态
curl -H "X-API-Key: your_key" http://127.0.0.1:17891/api/v1/scheduler/status
```

### Python

```python
import requests

BASE = "http://127.0.0.1:17891"
HEADERS = {"X-API-Key": "your_api_key"}

# 获取统计
r = requests.get(f"{BASE}/api/v1/stats", headers=HEADERS)
print(r.json())

# 批量取码
r = requests.get(f"{BASE}/api/v1/code", headers=HEADERS,
    params={"domain": "hotmail.com", "limit": 30, "max_accounts": 5})
print(r.json())

# 启动后台验活任务
r = requests.post(f"{BASE}/api/v1/jobs", headers=HEADERS,
    json={"ids": [1, 2, 3], "mode": "check", "concurrency": 10})
print(r.json())
```

---

### 13. 安全中心与审计（管理后台）

后台 `security.php` 可管理 API Key、查看审计日志；相关内部接口（需登录 + CSRF）包括：`security_api_keys_list`、`security_api_key_create`、`security_api_key_update`、`security_api_key_delete`、`security_api_key_rotate`、`security_audit_logs`、`security_toggle_api`。

v4.0.0 安全增强：
- 管理后台写操作与登录/改密/拿 Token 表单启用 CSRF 校验（前端 fetch 自动携带 `X-CSRF-Token`）
- 登录失败 5 次锁定 10 分钟（按 IP+用户名）
- 外部 API 请求不创建 PHP Session；速率限制按 Key+IP 维度文件锁计数
- 审计日志记录管理员写操作、外部 API 写请求与导出、登录成功/失败/受限

### 15. 备份与迁移（v6.0.0）

后台 `backup.php` 可创建/下载/删除加密快照，并在恢复前进行预检对比。快照文件位于 `data/backups/*.omhbak`，加密算法 AES-256-GCM（PBKDF2-SHA256 派生密钥，口令至少 8 位），内容包括账号、设置、自动化规则与 Webhook 配置。

| 接口 | 说明 |
|------|------|
| `GET /api/v1/backups` | 快照列表与备份运行状态（口令是否已配置、保留份数、定时/WebDAV 状态、最近执行结果） |
| `POST /api/v1/backups` | 创建加密快照：`name`、`passphrase`（留空使用设置中的备份口令）、`upload`（可选同时上传 WebDAV） |
| `GET /api/v1/backups/{id}` | 单份快照元数据（不含内容） |
| `DELETE /api/v1/backups/{id}` | 删除快照及本地文件 |
| `POST /api/v1/backups/preflight` | 恢复预检：`id` 或 `content_base64`（上传 .omhbak 文件内容），以及 `passphrase`；返回 added/updated/same/conflict/deleted 与样例 |
| `POST /api/v1/backups/restore` | 执行恢复：同上来源 + `confirm: true`，可选 `delete_missing`（删除缺失账号）、`restore_settings`（合并设置）、`restore_automation`（替换规则与 Webhook）；恢复前自动创建当前状态快照 |

外部 API 调用 `/backups*` 需要 Key 具备 `backup`（或 `admin`）作用域。后台内部接口（需登录 + CSRF）：`backup_list`、`backup_create`、`backup_delete`、`backup_download`、`backup_preflight`、`backup_restore`。

备份设置项（后台「设置 → 备份与迁移」）：

| 设置项 | 默认值 | 说明 |
|--------|--------|------|
| backup_passphrase | 空 | 备份加密口令（至少 8 位）；定时备份与留空时使用，请妥善保管 |
| backup_retention_count | 10 | 本地快照保留份数，超出自动清理最旧快照 |
| backup_snapshot_enabled | 0（关） | 启用 scheduler 定时加密备份 |
| backup_snapshot_interval_minutes | 1440 | 定时备份间隔（分钟） |
| backup_webdav_enabled | 0（关） | 快照创建后自动上传 WebDAV |
| backup_webdav_url | 空 | WebDAV 地址，如 `https://dav.example.com/remote.php/dav/files/user/` |
| backup_webdav_username | 空 | WebDAV 用户名（Basic Auth） |
| backup_webdav_password | 空 | WebDAV 密码或应用密码 |
| backup_webdav_path | outlook-mail-helper | WebDAV 目标目录，不存在时尝试 MKCOL 创建 |

CLI（在容器内执行）：

```bash
php /var/www/app/cli/backup.php create --name=升级前备份 [--passphrase=口令] [--upload]
php /var/www/app/cli/backup.php list
php /var/www/app/cli/backup.php preflight <快照ID|文件路径> [--passphrase=口令]
php /var/www/app/cli/restore.php <快照ID|文件路径> [--passphrase=口令] [--replace] [--restore-settings] [--restore-automation] [--dry-run]
php /var/www/app/cli/backup.php delete <快照ID>
php /var/www/app/cli/backup.php prune
```

`POST /api/v1/scheduler/run` 的 `task` 也支持 `backup`（立即执行一次定时备份逻辑，受 `backup_passphrase` 等设置约束）。

---

## 后台设置说明

在管理后台「系统设置 > 外部 API」中配置：

| 设置项 | 说明 |
|--------|------|
| 启用外部 API | 总开关，关闭后所有 API 请求返回 401（写操作也统一由该开关 + API Key 控制） |
| API 密钥 | 调用 API 时传入的密钥，建议随机生成 32 位以上 |
| IP 白名单 | 逗号分隔，支持 CIDR（如 `192.168.1.0/24`），留空不限制 |
| 速率限制 | 同一 IP 每分钟最大请求数 |
| 批量验活上限 | 单次同步 `/accounts/check`、`/accounts/refresh-token` 最多处理几个账号 |
| 取件上限 | 单次拉取邮件最大封数 |

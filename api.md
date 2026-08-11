# Outlook 邮箱助手 - 外部 API 文档

通过标准 RESTful API 将邮箱管理能力开放给第三方系统调用。

---

## 认证方式

**API Key** — 在管理后台「系统设置 > 外部 API」中配置。

### 请求头方式（推荐）

```http
X-API-Key: your_api_key_here
```

### Query 参数方式

```http
GET /api/v1/ping?api_key=your_api_key_here
```

> 必须先在设置中「启用外部 API」并设置「API 密钥」。

---

## 速率限制

默认每分钟 **60** 次请求（可在后台设置中调整）。超限返回 `429`。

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
| 404  | 资源不存在 |
| 429  | 频率限制 |
| 500  | 服务错误 |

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
| search | string | 否 | 邮箱关键词搜索 |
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
    "total": 500,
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
        "created_at": "2025-06-01 08:00:00"
      }
    ]
  }
}
```

---

### 4. 单账号详情

```
GET /api/v1/accounts/{id}
```

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | int | 是 | 账号 ID（路径参数） |

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "id": 1,
    "email": "user@outlook.com",
    "remark": "主号",
    "status": "live",
    "mail_group": "outlook",
    "has_password": true,
    "has_token": true,
    "last_check_at": "2025-06-15 11:30:00",
    "last_error": null,
    "created_at": "2025-06-01 08:00:00"
  }
}
```

> 出于安全考虑，不返回 `password`、`client_id`、`refresh_token` 等敏感字段。

---

### 5. 拉取单账号邮件

```
GET /api/v1/accounts/{id}/mails
```

**请求参数：**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | int | 是 | 账号 ID（路径参数） |
| folder | string | 否 | 文件夹：INBOX / Junk / all，默认 all |
| limit | int | 否 | 拉取封数，默认 20，上限由后台设置决定 |

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "email": "user@outlook.com",
    "id": 1,
    "mails": [
      {
        "message_id": "abc123",
        "subject": "您的验证码",
        "from": "noreply@example.com",
        "date": "2025-06-15T11:25:00+00:00",
        "folder": "INBOX"
      }
    ],
    "mail_count": 3
  }
}
```

---

### 6. 单账号提取验证码

```
GET /api/v1/accounts/{id}/code
```

**请求参数：**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | int | 是 | 账号 ID（路径参数） |
| folder | string | 否 | 收件箱：INBOX / Junk / all，默认 all |
| limit | int | 否 | 拉取封数，默认 20 |

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "email": "user@outlook.com",
    "codes": ["123456"],
    "codes_count": 1,
    "extracted_from": [
      {
        "subject": "您的验证码",
        "from": "noreply@example.com",
        "date": "2025-06-15T11:25:00+00:00"
      }
    ],
    "mails_checked": 15
  }
}
```

---

### 7. 批量取码（核心接口）

```
GET /api/v1/code
```

按邮箱/域名/分组批量获取验证码。

**请求参数：**

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| email | string | 否 | 完整邮箱地址，精准匹配 |
| domain | string | 否 | 域名（如 hotmail.com），模糊匹配 `%@domain` |
| account_id | int | 否 | 指定账号 ID |
| group | string | 否 | 邮箱分组：hotmail / outlook / other |
| folder | string | 否 | 文件夹：INBOX / Junk / all，默认 all |
| limit | int | 否 | 每账号拉取封数，默认 20 |
| max_accounts | int | 否 | 最多匹配几个账号，默认 5，上限 20 |

> `email` > `domain` > `account_id` > `group` 优先级依次降低。

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "matched_accounts": 3,
    "all_codes": ["123456", "789012", "CDE345"],
    "results": [
      {
        "email": "user1@hotmail.com",
        "codes": ["123456"],
        "mails_checked": 20
      },
      {
        "email": "user2@hotmail.com",
        "codes": ["789012"],
        "mails_checked": 20
      }
    ]
  }
}
```

---

### 8. 账号验活

```
POST /api/v1/accounts/check
```

**请求体（JSON）：**

```json
{
  "ids": [1, 2, 3]
}
```

| 字段 | 类型 | 必填 | 说明 |
|------|------|------|------|
| ids | int[] | 是 | 要验活的账号 ID 数组，上限由后台设置决定（默认 20） |

**返回示例：**

```json
{
  "code": 0,
  "message": "success",
  "data": {
    "total": 3,
    "live": 2,
    "dead": 1,
    "results": [
      {
        "id": 1,
        "email": "user1@outlook.com",
        "status": "live",
        "error": null,
        "stage": null
      },
      {
        "id": 2,
        "email": "user2@hotmail.com",
        "status": "dead",
        "error": "token 失败",
        "stage": "oauth"
      }
    ]
  }
}
```

> 验活结果同步返回，会自动更新账号状态到数据库。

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

# 验活指定账号
curl -X POST -H "X-API-Key: your_key" \
  -H "Content-Type: application/json" \
  -d '{"ids":[1,2,3]}' \
  http://127.0.0.1:17891/api/v1/accounts/check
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

# 验活
r = requests.post(f"{BASE}/api/v1/accounts/check", headers=HEADERS,
    json={"ids": [1, 2, 3]})
print(r.json())
```

---

## 后台设置说明

在管理后台「系统设置 > 外部 API」中配置：

| 设置项 | 说明 |
|--------|------|
| 启用外部 API | 总开关，关闭后所有 API 请求返回 401 |
| API 密钥 | 调用 API 时传入的密钥，建议随机生成 32 位以上 |
| IP 白名单 | 逗号分隔，支持 CIDR（如 `192.168.1.0/24`），留空不限制 |
| 速率限制 | 同一 IP 每分钟最大请求数 |
| 批量验活上限 | 单次 `/accounts/check` 最多验活几个账号 |
| 取件上限 | 单次拉取邮件最大封数 |

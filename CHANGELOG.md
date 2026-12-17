# 更新日志

## v4.0.0
- 新增安全中心页面（`security.php`）：API 总开关、多 API Key 管理（创建/编辑/启停/轮换/删除）、审计日志查询
- 新增数据库表：`api_keys`、`audit_logs`、`login_attempts`
- 外部 API 认证升级：多 Key + 作用域（read/code/write/jobs/settings/export/automation/admin）+ 独立 IP 白名单/限流/有效期/轮换；旧 `settings.api_key` 自动迁移
- 外部 API 请求跳过 PHP Session；限流改为按 Key+IP 的文件锁原子计数；写请求与导出写入审计日志
- 管理后台写操作启用 CSRF 校验；退出登录改为 POST
- 登录失败 5 次锁定 10 分钟；登录/改密写入审计日志；安全响应头补充 Referrer-Policy

## v3.0.0
- 新增邮件自动化中心页面（`automation.php`）：监听状态、规则管理、Webhook 管理、事件流、投递日志与重试
- 新增数据库表：`mail_automation_rules`、`mail_events`、`webhook_endpoints`、`webhook_deliveries`、`watch_sessions`
- 新增定时收信监听任务 `mail_watch`（scheduler 容器自动轮询 live 账号新邮件，按账号+指纹去重）
- 新增规则引擎：按主题/发件人/正文关键词或 `re:` 正则匹配，动作支持通知/忽略、TG 通知、触发 Webhook
- 新增 Webhook 投递：HMAC-SHA256 签名头 `X-OMH-Signature`、失败自动重试、投递日志与手动重试
- 新增取码会话 Watch API：创建会话后轮询新事件，命中关键词后自动汇总验证码/链接
- 外部 API 新增 `/events`、`/rules`、`/webhooks`、`/webhook-deliveries`、`/watch` 系列接口；`/scheduler/run` 支持 `mail_watch`

## v2.0.0
- 重构全部页面视觉与响应式布局（Graphite + Cobalt，非液态玻璃风格）
- 登录 / 改密 / 拿 Token 页面统一设计系统
- 首页：导航整合与“更多”菜单、可点击统计卡、状态芯片计数、卡片/列表密度切换
- 移动端：底部导航、全屏弹层 Sheet、邮件列表/详情单栏切换返回、safe-area 适配、16px 输入防缩放
- 交互：深浅主题切换并记忆、`/` 或 `Ctrl/Cmd+K` 聚焦搜索、Esc 关闭弹层、键盘可达卡片
- 拆分静态样式到 `app/static/css/base.css` 与 `app/static/css/app.css`

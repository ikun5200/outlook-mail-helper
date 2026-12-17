# 更新日志

## v6.1.0
- 修复邮件正文排版：不再用全局样式覆盖邮件自身的表格/单元格/链接布局，改为把最小必要的响应式样式注入邮件 `<head>`，保留原始 DOCTYPE 与标准模式，邮件按自身 HTML/CSS 正常排版
- 邮件详情标题旁新增「复制邮箱」「备注」按钮，并显示当前账号备注（超长省略，点击展开完整备注）
- 账号卡片新增「复制」「备注」快捷按钮；备注超长省略显示，点击备注可展开/收起完整内容
- 备注编辑复用现有备注接口，仅更新备注字段，不影响账号凭证

## v6.0.1
- 修复邮件详情弹层中正文被顶部信息（标题、验证码、提取链接）挤出视野的问题：顶部信息区最高占 42% 且可独立滚动，邮件正文 iframe 始终填充剩余高度并可正常滚动
- 仅调整邮件展示布局，不修改取件、验证码、链接提取与视图切换功能

## v6.0.0
- 新增备份与迁移中心页面（`backup.php`）：加密快照创建/列表/下载/删除、恢复预检对比、确认恢复（恢复前自动快照）
- 快照加密：AES-256-GCM + PBKDF2-SHA256（至少 8 位口令，默认 12 万次迭代），包含账号、设置、自动化规则与 Webhook 配置
- 新增数据库表：`backup_snapshots`
- 恢复预检：新增 / 更新 / 相同 / 冲突无效行 / 删除缺失 统计与样例；恢复支持合并或删除缺失账号、可选合并设置、可选替换自动化规则与 Webhook
- 定时加密备份任务 `backup`（scheduler 容器，默认关闭），支持保留份数自动清理与 WebDAV 自动上传（MKCOL + PUT）
- 新增 CLI：`php cli/backup.php`（create/list/preflight/restore/delete/prune）与 `php cli/restore.php`
- 外部 API 新增 `backup` 作用域与 `GET/POST /backups`、`GET/DELETE /backups/{id}`、`POST /backups/preflight`、`POST /backups/restore`
- 后台「设置 → 备份与迁移」新增备份口令、保留份数、定时间隔、WebDAV 配置；调度状态与设置页显示定时备份状态

## v5.0.0
- 新增健康中心页面（`health.php`）：存活率/Live/Dead/Unknown 概览、今日刷新成功与失败率、令牌新鲜度、近 24h 检测失败
- 新增数据库表：`account_events`、`stats_daily`、`health_alerts`
- 检测与令牌刷新事件归类：`missing_credential` / `token_invalid` / `imap_auth` / `network` / `rate_limit` / `other`，记录来源（手动/定时/API/任务）
- 每日账号快照与趋势图（7/30/90 天）；错误归因统计（检测失败分类 + 当前 Dead 原因分布）
- 健康告警规则：Live 数量下降、Dead 占比、今日刷新失败率阈值；支持 TG 推送并记录告警历史
- scheduler 容器新增 `health` 健康快照任务（默认关闭）；`GET /scheduler/status` 增加 `mail_watch` 与 `health` 状态
- 外部 API 新增 `GET /health/summary`、`GET /health/errors`、`GET /health/events`、`GET /stats/trends`、`POST /health/snapshot`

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

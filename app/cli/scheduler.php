<?php
/**
 * 常驻定时调度器（scheduler 容器运行）
 * - 令牌定时刷新：access_token 不落库，仅写回 refresh_token
 * - 账号状态定时检测：连续失败阈值、可选自动删除、TG 汇总
 * 配置全部在后台「设置 -> 定时任务」里，默认关闭。
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require dirname(__DIR__) . '/config.php';

@set_time_limit(0);
if (function_exists('ignore_user_abort')) ignore_user_abort(true);

echo '[scheduler] started pid=' . getmypid() . ' time=' . date('c') . "\n";

$lastBusyLog = 0;
while (true) {
    try {
        $active = job_find_active();
        if ($active !== null) {
            if (time() - $lastBusyLog > 300) {
                echo '[scheduler] ' . date('c') . ' 后台任务运行中(' . ($active['id'] ?? '?') . ')，跳过本轮定时任务' . "\n";
                $lastBusyLog = time();
            }
        } else {
            if (scheduler_token_refresh_due($db)) {
                $res = scheduler_token_refresh_run($db);
                echo '[scheduler] token_refresh: ' . ($res['summary'] ?? json_encode($res, JSON_UNESCAPED_UNICODE)) . "\n";
            }
            if (scheduler_auto_check_due($db)) {
                $res = scheduler_auto_check_run($db);
                echo '[scheduler] auto_check: ' . ($res['summary'] ?? json_encode($res, JSON_UNESCAPED_UNICODE)) . "\n";
            }
            if (scheduler_mail_watch_due($db)) {
                $res = scheduler_mail_watch_run($db);
                echo '[scheduler] mail_watch: ' . ($res['summary'] ?? json_encode($res, JSON_UNESCAPED_UNICODE)) . "\n";
            }
            if (scheduler_health_due($db)) {
                $res = health_snapshot_run($db);
                echo '[scheduler] health: ' . ($res['summary'] ?? json_encode($res, JSON_UNESCAPED_UNICODE)) . "\n";
            }
            if (scheduler_backup_due($db)) {
                $res = backup_run_scheduled($db);
                echo '[scheduler] backup: ' . ($res['summary'] ?? json_encode($res, JSON_UNESCAPED_UNICODE)) . "\n";
            }
        }
    } catch (Throwable $e) {
        echo '[scheduler] error: ' . $e->getMessage() . "\n";
    }
    sleep(20);
}

<?php
/**
 * 定时任务库（令牌刷新 / 自动状态检测 / 调度状态）
 * 供 scheduler 容器 CLI 与 Web/API 共用。
 */

function scheduler_now_ms(): int {
    return (int)floor(microtime(true) * 1000);
}

function scheduler_internal_setting_set(PDO $db, string $key, string $value): void {
    $stmt = $db->prepare("INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value=excluded.value");
    $stmt->execute([$key, $value]);
}

function scheduler_lock_path(): string {
    return __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'scheduler.lock';
}

/** @return resource|false */
function scheduler_acquire_lock() {
    $path = scheduler_lock_path();
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $fp = @fopen($path, 'c+');
    if (!$fp) return false;
    if (!@flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }
    return $fp;
}

function scheduler_release_lock($fp): void {
    if ($fp) {
        @flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function scheduler_task_due(PDO $db, string $enabledKey, string $intervalKey, string $lastRunKey, int $defaultIntervalMinutes): bool {
    if (!setting_bool($enabledKey)) return false;
    $interval = max(1, setting_int($intervalKey, $defaultIntervalMinutes));
    $last = (int)setting_get_fresh($lastRunKey, '0');
    if ($last <= 0) return true;
    return (scheduler_now_ms() - $last) >= $interval * 60 * 1000;
}

function scheduler_token_refresh_due(PDO $db): bool {
    return scheduler_task_due($db, 'token_refresh_enabled', 'token_refresh_interval_minutes', 'token_refresh_last_run', 360);
}

function scheduler_auto_check_due(PDO $db): bool {
    return scheduler_task_due($db, 'auto_check_enabled', 'auto_check_interval_minutes', 'auto_check_last_run', 1440);
}

function scheduler_mail_watch_due(PDO $db): bool {
    return scheduler_task_due($db, 'mail_watch_enabled', 'mail_watch_interval_minutes', 'mail_watch_last_run', 5);
}

function scheduler_health_due(PDO $db): bool {
    return scheduler_task_due($db, 'health_snapshot_enabled', 'health_snapshot_interval_minutes', 'health_last_run', 1440);
}

/**
 * 发送 TG 文本消息（复用现有 tg_token / tg_chatid 设置）
 */
function scheduler_tg_send(string $text): array {
    $token = trim((string)setting_get_fresh('tg_token', ''));
    $chatId = trim((string)setting_get_fresh('tg_chatid', ''));
    if ($token === '' || $chatId === '') {
        return ['ok' => false, 'error' => 'TG 未配置'];
    }
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => 'true',
        ]),
    ]);
    curl_apply_defaults($ch);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'error' => 'CURL: ' . $err];
    }
    $j = json_decode((string)$body, true);
    if (is_array($j) && !empty($j['ok'])) return ['ok' => true];
    return ['ok' => false, 'error' => 'TG: ' . (is_array($j) ? ($j['description'] ?? ('HTTP ' . $code)) : ('HTTP ' . $code))];
}

/**
 * 定时刷新令牌：仅用 refresh_token 换新令牌并写回新的 refresh_token，
 * access_token 不落库；不探测 IMAP，不改变账号状态。
 * 覆盖 live / unknown 账号，按最久未刷新顺序分批轮转。
 */
function scheduler_token_refresh_run(PDO $db, array $opts = []): array {
    if (job_find_active() !== null) {
        return ['ok' => false, 'error' => '已有后台任务在运行'];
    }
    $lock = scheduler_acquire_lock();
    if (!$lock) {
        return ['ok' => false, 'error' => '已有定时任务在运行'];
    }

    try {
        $batch = max(1, min(500, (int)($opts['batch'] ?? setting_int('token_refresh_batch', 20))));
        $concurrency = max(1, min(50, (int)($opts['concurrency'] ?? setting_int('token_refresh_concurrency', 10))));

        $sql = "SELECT * FROM accounts
                WHERE IFNULL(client_id,'') <> '' AND IFNULL(refresh_token,'') <> ''
                  AND (status IS NULL OR status = '' OR status IN ('live','unknown'))
                ORDER BY CASE WHEN last_token_refresh_at IS NULL OR last_token_refresh_at='' THEN 0 ELSE 1 END,
                         last_token_refresh_at ASC, id ASC
                LIMIT $batch";
        $accounts = $db->query($sql)->fetchAll();

        $now = date('Y-m-d H:i:s');
        $total = count($accounts);
        $success = 0;
        $fail = 0;
        $updated = 0;
        $errors = [];

        foreach (array_chunk($accounts, $concurrency) as $chunk) {
            $handles = [];
            $byId = [];
            foreach ($chunk as $acc) {
                $id = (int)$acc['id'];
                $handles[$id] = make_token_refresh_handle((string)$acc['client_id'], (string)$acc['refresh_token']);
                $byId[$id] = $acc;
            }
            $raws = curl_multi_run($handles);
            foreach ($byId as $id => $acc) {
                $raw = $raws[$id] ?? ['body' => false, 'err' => 'no handle', 'code' => 0];
                $tok = parse_token_body($raw['body'], $raw['err'], $raw['code']);
                if (!empty($tok['ok'])) {
                    $success++;
                    $newRt = (string)($tok['refresh_token'] ?? '');
                    if ($newRt !== '' && $newRt !== (string)$acc['refresh_token']) {
                        $db->prepare("UPDATE accounts SET refresh_token=?, last_token_refresh_at=? WHERE id=?")
                            ->execute([$newRt, $now, $id]);
                        $updated++;
                    } else {
                        $db->prepare("UPDATE accounts SET last_token_refresh_at=? WHERE id=?")
                            ->execute([$now, $id]);
                    }
                    health_record_event($db, $id, (string)$acc['email'], 'refresh', 'live', null, 'scheduler');
                } else {
                    $fail++;
                    $errMsg = (string)($tok['error'] ?? 'token刷新失败');
                    if (count($errors) < 10) $errors[] = $acc['email'] . ': ' . $errMsg;
                    // 失败也记录尝试时间，避免失败账号长期占住轮转队首
                    $db->prepare("UPDATE accounts SET last_token_refresh_at=? WHERE id=?")
                        ->execute([$now, $id]);
                    health_record_event($db, $id, (string)$acc['email'], 'refresh', 'dead', $errMsg, 'scheduler');
                }
            }
        }

        $summary = date('Y-m-d H:i:s') . " 定时刷新令牌 {$total} 个：成功 {$success}，失败 {$fail}，写回新 refresh_token {$updated}";
        if ($errors) {
            $summary .= '；示例错误：' . implode(' | ', array_slice($errors, 0, 3));
        }
        scheduler_internal_setting_set($db, 'token_refresh_last_run', (string)scheduler_now_ms());
        scheduler_internal_setting_set($db, 'token_refresh_last_result', $summary);

        return [
            'ok' => true,
            'summary' => $summary,
            'total' => $total,
            'success' => $success,
            'fail' => $fail,
            'updated' => $updated,
            'errors' => $errors,
        ];
    } finally {
        scheduler_release_lock($lock);
    }
}

/**
 * 定时自动检测账号状态：
 * - 按最久未检测顺序分批轮转
 * - 连续失败达到 check_fail_threshold 才标 Dead（手动验活仍立即判 Dead）
 * - 可选自动删除检测确认的 Dead 账号、发送 TG 汇总
 */
function scheduler_auto_check_run(PDO $db, array $opts = []): array {
    if (job_find_active() !== null) {
        return ['ok' => false, 'error' => '已有后台任务在运行'];
    }
    $lock = scheduler_acquire_lock();
    if (!$lock) {
        return ['ok' => false, 'error' => '已有定时任务在运行'];
    }

    try {
        $batch = max(1, min(5000, (int)($opts['batch'] ?? setting_int('auto_check_batch', 200))));
        $concurrency = max(1, min(50, (int)($opts['concurrency'] ?? setting_int('auto_check_concurrency', 5))));
        $threshold = max(1, min(10, (int)($opts['fail_threshold'] ?? setting_int('check_fail_threshold', 3))));
        $imap = array_key_exists('imap_probe', $opts)
            ? (bool)$opts['imap_probe']
            : setting_bool('auto_check_imap_probe');
        $autoDelete = array_key_exists('auto_delete_dead', $opts)
            ? (bool)$opts['auto_delete_dead']
            : setting_bool('auto_delete_dead_enabled');
        $tgNotify = array_key_exists('tg_notify', $opts)
            ? (bool)$opts['tg_notify']
            : setting_bool('scheduler_tg_notify');

        $sql = "SELECT * FROM accounts
                ORDER BY CASE WHEN last_check_at IS NULL OR last_check_at='' THEN 0 ELSE 1 END,
                         last_check_at ASC, id ASC
                LIMIT $batch";
        $accounts = $db->query($sql)->fetchAll();

        $total = count($accounts);
        $live = 0;
        $dead = 0;
        $unknown = 0;
        $deleted = 0;
        $errors = [];

        foreach (array_chunk($accounts, $concurrency) as $chunk) {
            $results = check_accounts_parallel($db, $chunk, [
                'force_imap' => $imap,
                'force_update_token' => true,
                'fail_threshold' => $threshold,
                'auto_delete_dead' => $autoDelete,
                'source' => 'auto',
            ]);
            foreach ($results as $r) {
                $st = $r['status'] ?? 'dead';
                if ($st === 'live') $live++;
                elseif ($st === 'unknown') $unknown++;
                else $dead++;
                if (!empty($r['deleted'])) $deleted++;
                if (!empty($r['error']) && count($errors) < 10) {
                    $errors[] = ($r['email'] ?? ('#' . ($r['id'] ?? '?'))) . ': ' . $r['error'];
                }
            }
        }

        $summary = date('Y-m-d H:i:s') . " 定时检测 {$total} 个：live {$live}，dead {$dead}，unknown {$unknown}";
        if ($deleted > 0) $summary .= "，已自动删除 {$deleted}";
        if ($errors) $summary .= '；示例错误：' . implode(' | ', array_slice($errors, 0, 3));

        scheduler_internal_setting_set($db, 'auto_check_last_run', (string)scheduler_now_ms());
        scheduler_internal_setting_set($db, 'auto_check_last_result', $summary);

        $tgResult = null;
        if ($tgNotify) {
            $tgResult = scheduler_tg_send("【Outlook 邮箱助手】定时检测汇总\n" . $summary);
        }

        return [
            'ok' => true,
            'summary' => $summary,
            'total' => $total,
            'live' => $live,
            'dead' => $dead,
            'unknown' => $unknown,
            'deleted' => $deleted,
            'errors' => $errors,
            'tg' => $tgResult,
        ];
    } finally {
        scheduler_release_lock($lock);
    }
}

/**
 * 定时收信监听（v3.0.0）：扫描 live 账号的新邮件 → 规则匹配 → 事件 / Webhook / TG
 */
function scheduler_mail_watch_run(PDO $db, array $opts = []): array {
    if (job_find_active() !== null) {
        return ['ok' => false, 'error' => '已有后台任务在运行'];
    }
    $lock = scheduler_acquire_lock();
    if (!$lock) {
        return ['ok' => false, 'error' => '已有定时任务在运行'];
    }

    try {
        $batch = max(1, min(200, (int)($opts['batch'] ?? setting_int('mail_watch_batch', 10))));
        $limit = max(1, min(50, (int)($opts['limit'] ?? setting_int('mail_watch_limit', 10))));
        $folderSetting = (string)setting_get_fresh('mail_watch_folder', 'all');
        $folders = $folderSetting === 'all' ? ['INBOX', 'Junk'] : [$folderSetting === 'Junk' ? 'Junk' : 'INBOX'];

        $sql = "SELECT * FROM accounts
                WHERE status='live' AND IFNULL(client_id,'') <> '' AND IFNULL(refresh_token,'') <> ''
                ORDER BY CASE WHEN last_mail_watch_at IS NULL OR last_mail_watch_at='' THEN 0 ELSE 1 END,
                         last_mail_watch_at ASC, id ASC
                LIMIT $batch";
        $accounts = $db->query($sql)->fetchAll();

        $checked = 0;
        $events = 0;
        $ignored = 0;
        $errorCount = 0;
        $whOk = 0;
        $whFail = 0;
        $tgOk = 0;
        $tgFail = 0;
        $errors = [];
        $now = date('Y-m-d H:i:s');

        foreach ($accounts as $acc) {
            $checked++;
            $id = (int)$acc['id'];
            $email = (string)$acc['email'];
            $tok = refresh_access_token((string)$acc['client_id'], (string)$acc['refresh_token']);
            if (empty($tok['ok'])) {
                $errorCount++;
                if (count($errors) < 10) $errors[] = $email . ': ' . ($tok['error'] ?? 'token 刷新失败');
                $db->prepare("UPDATE accounts SET last_mail_watch_at=? WHERE id=?")->execute([$now, $id]);
                continue;
            }
            if (!empty($tok['refresh_token']) && $tok['refresh_token'] !== $acc['refresh_token']) {
                $db->prepare("UPDATE accounts SET refresh_token=?, last_token_refresh_at=? WHERE id=?")
                    ->execute([$tok['refresh_token'], $now, $id]);
            }
            foreach ($folders as $folder) {
                $res = fetch_recent_mails($email, $tok['access_token'], $limit, $folder);
                if (empty($res['ok'])) {
                    $errorCount++;
                    if (count($errors) < 10) $errors[] = $email . ': ' . ($res['error'] ?? '收信失败');
                    continue;
                }
                foreach (($res['messages'] ?? []) as $msg) {
                    $p = automation_process_message($db, $acc, $msg, $folder);
                    if (empty($p['created'])) continue;
                    if (($p['action'] ?? '') === 'ignored') {
                        $ignored++;
                        continue;
                    }
                    $events++;
                    if (!empty($p['webhook'])) {
                        $whOk += (int)($p['webhook']['success'] ?? 0);
                        $whFail += (int)($p['webhook']['failed'] ?? 0);
                    }
                    if (!empty($p['tg'])) {
                        if (!empty($p['tg']['ok'])) $tgOk++;
                        else $tgFail++;
                    }
                }
            }
            $db->prepare("UPDATE accounts SET last_mail_watch_at=? WHERE id=?")->execute([$now, $id]);
        }

        $summary = date('Y-m-d H:i:s') . " 收信监听 {$checked} 个账号：新事件 {$events}，忽略 {$ignored}，Webhook 成功 {$whOk}/失败 {$whFail}，TG 成功 {$tgOk}/失败 {$tgFail}，失败/异常 {$errorCount}";
        if ($errors) $summary .= '；示例错误：' . implode(' | ', array_slice($errors, 0, 3));
        scheduler_internal_setting_set($db, 'mail_watch_last_run', (string)scheduler_now_ms());
        scheduler_internal_setting_set($db, 'mail_watch_last_result', $summary);

        return [
            'ok' => true,
            'summary' => $summary,
            'checked' => $checked,
            'events' => $events,
            'ignored' => $ignored,
            'webhook_success' => $whOk,
            'webhook_failed' => $whFail,
            'tg_success' => $tgOk,
            'tg_failed' => $tgFail,
            'errors_count' => $errorCount,
            'errors' => $errors,
        ];
    } finally {
        scheduler_release_lock($lock);
    }
}

/**
 * 调度器运行状态快照
 */
function scheduler_get_status(PDO $db): array {
    $now = scheduler_now_ms();
    $tokInterval = max(1, setting_int('token_refresh_interval_minutes', 360));
    $autoInterval = max(1, setting_int('auto_check_interval_minutes', 1440));
    $watchInterval = max(1, setting_int('mail_watch_interval_minutes', 5));
    $tokLast = (int)setting_get_fresh('token_refresh_last_run', '0');
    $autoLast = (int)setting_get_fresh('auto_check_last_run', '0');
    $watchLast = (int)setting_get_fresh('mail_watch_last_run', '0');
    $healthLast = (int)setting_get_fresh('health_last_run', '0');
    $healthInterval = max(1, setting_int('health_snapshot_interval_minutes', 1440));
    $backupLast = (int)setting_get_fresh('backup_last_run', '0');
    $backupInterval = max(1, setting_int('backup_snapshot_interval_minutes', 1440));
    $tokEnabled = setting_bool('token_refresh_enabled');
    $autoEnabled = setting_bool('auto_check_enabled');
    $watchEnabled = setting_bool('mail_watch_enabled');
    $healthEnabled = setting_bool('health_snapshot_enabled');
    $backupEnabled = setting_bool('backup_snapshot_enabled');

    return [
        'server_time' => date('Y-m-d H:i:s'),
        'server_time_ms' => $now,
        'token_refresh' => [
            'enabled' => $tokEnabled,
            'interval_minutes' => $tokInterval,
            'batch' => setting_int('token_refresh_batch', 20),
            'concurrency' => setting_int('token_refresh_concurrency', 10),
            'last_run_ms' => $tokLast,
            'last_run_at' => $tokLast > 0 ? date('Y-m-d H:i:s', intdiv($tokLast, 1000)) : null,
            'next_run_at' => ($tokEnabled && $tokLast > 0)
                ? date('Y-m-d H:i:s', intdiv($tokLast, 1000) + $tokInterval * 60)
                : null,
            'last_result' => (string)setting_get_fresh('token_refresh_last_result', ''),
        ],
        'auto_check' => [
            'enabled' => $autoEnabled,
            'interval_minutes' => $autoInterval,
            'batch' => setting_int('auto_check_batch', 200),
            'concurrency' => setting_int('auto_check_concurrency', 5),
            'imap_probe' => setting_bool('auto_check_imap_probe'),
            'fail_threshold' => setting_int('check_fail_threshold', 3),
            'auto_delete_dead' => setting_bool('auto_delete_dead_enabled'),
            'tg_notify' => setting_bool('scheduler_tg_notify'),
            'last_run_ms' => $autoLast,
            'last_run_at' => $autoLast > 0 ? date('Y-m-d H:i:s', intdiv($autoLast, 1000)) : null,
            'next_run_at' => ($autoEnabled && $autoLast > 0)
                ? date('Y-m-d H:i:s', intdiv($autoLast, 1000) + $autoInterval * 60)
                : null,
            'last_result' => (string)setting_get_fresh('auto_check_last_result', ''),
        ],
        'mail_watch' => [
            'enabled' => $watchEnabled,
            'interval_minutes' => $watchInterval,
            'batch' => setting_int('mail_watch_batch', 10),
            'limit' => setting_int('mail_watch_limit', 10),
            'folder' => (string)setting_get_fresh('mail_watch_folder', 'all'),
            'default_tg' => setting_bool('mail_watch_default_tg'),
            'default_webhook' => setting_bool('mail_watch_default_webhook'),
            'last_run_ms' => $watchLast,
            'last_run_at' => $watchLast > 0 ? date('Y-m-d H:i:s', intdiv($watchLast, 1000)) : null,
            'next_run_at' => ($watchEnabled && $watchLast > 0)
                ? date('Y-m-d H:i:s', intdiv($watchLast, 1000) + $watchInterval * 60)
                : null,
            'last_result' => (string)setting_get_fresh('mail_watch_last_result', ''),
        ],
        'health' => [
            'enabled' => $healthEnabled,
            'interval_minutes' => $healthInterval,
            'alert_enabled' => setting_bool('health_alert_enabled'),
            'last_run_ms' => $healthLast,
            'last_run_at' => $healthLast > 0 ? date('Y-m-d H:i:s', intdiv($healthLast, 1000)) : null,
            'next_run_at' => ($healthEnabled && $healthLast > 0)
                ? date('Y-m-d H:i:s', intdiv($healthLast, 1000) + $healthInterval * 60)
                : null,
            'last_result' => (string)setting_get_fresh('health_last_result', ''),
        ],
        'backup' => [
            'enabled' => $backupEnabled,
            'interval_minutes' => $backupInterval,
            'retention_count' => max(1, setting_int('backup_retention_count', 10)),
            'webdav_enabled' => setting_bool('backup_webdav_enabled'),
            'last_run_ms' => $backupLast,
            'last_run_at' => $backupLast > 0 ? date('Y-m-d H:i:s', intdiv($backupLast, 1000)) : null,
            'next_run_at' => ($backupEnabled && $backupLast > 0)
                ? date('Y-m-d H:i:s', intdiv($backupLast, 1000) + $backupInterval * 60)
                : null,
            'last_result' => (string)setting_get_fresh('backup_last_result', ''),
        ],
    ];
}

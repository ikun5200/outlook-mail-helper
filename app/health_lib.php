<?php
/**
 * 号池健康度与告警（v5.0.0）
 * - 账号检测/刷新事件与错误归因
 * - 每日快照与趋势
 * - 告警规则（存活下降 / Dead 比例 / 刷新失败率）→ TG + 告警记录
 */

function health_classify_error(?string $error): string {
    $e = strtolower(trim((string)$error));
    if ($e === '') return '';
    if (str_contains($e, '缺少 oauth') || str_contains($e, '缺少 client_id') || str_contains($e, 'missing')) return 'missing_credential';
    if (preg_match('/invalid_grant|aadsts|invalid_grant|token|oauth|refresh_token|unauthorized/', $e)) return 'token_invalid';
    if (preg_match('/imap|login denied|authenticate|authentication|xoauth/', $e)) return 'imap_auth';
    if (preg_match('/timeout|timed out|curl|network|dns|connect|proxy|socks|ssl|tls/', $e)) return 'network';
    if (preg_match('/429|rate|flood|too many/', $e)) return 'rate_limit';
    return 'other';
}

function health_error_class_label(string $class): string {
    $map = [
        'token_invalid' => 'Token 失效',
        'imap_auth' => 'IMAP 认证失败',
        'network' => '网络/代理异常',
        'missing_credential' => '缺少凭证',
        'rate_limit' => '限流',
        'other' => '其他',
        '' => '未知',
    ];
    return $map[$class] ?? $class;
}

function health_record_event(PDO $db, int $accountId, string $email, string $eventType, string $status, ?string $error, string $source = 'manual'): void {
    try {
        $errorClass = $error ? health_classify_error($error) : '';
        $db->prepare("INSERT INTO account_events (account_id, email, event_type, status, error_class, error_msg, source, created_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$accountId, $email, $eventType, $status, $errorClass, $error ? mb_substr($error, 0, 500) : '', $source, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {}
}

function health_counts(PDO $db): array {
    $row = $db->query("SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status='live' THEN 1 ELSE 0 END) AS live,
        SUM(CASE WHEN status='dead' THEN 1 ELSE 0 END) AS dead,
        SUM(CASE WHEN status NOT IN ('live','dead') OR status IS NULL THEN 1 ELSE 0 END) AS unknown
        FROM accounts")->fetch();
    return [
        'total' => (int)($row['total'] ?? 0),
        'live' => (int)($row['live'] ?? 0),
        'dead' => (int)($row['dead'] ?? 0),
        'unknown' => (int)($row['unknown'] ?? 0),
    ];
}

function health_today_refresh_stats(PDO $db, string $date): array {
    $stmt = $db->prepare("SELECT
        SUM(CASE WHEN status='live' THEN 1 ELSE 0 END) AS ok,
        SUM(CASE WHEN status!='live' THEN 1 ELSE 0 END) AS fail
        FROM account_events WHERE event_type='refresh' AND substr(created_at,1,10)=?");
    $stmt->execute([$date]);
    $row = $stmt->fetch();
    $ok = (int)($row['ok'] ?? 0);
    $fail = (int)($row['fail'] ?? 0);
    return ['ok' => $ok, 'fail' => $fail, 'total' => $ok + $fail, 'fail_rate' => ($ok + $fail) > 0 ? round($fail / ($ok + $fail) * 100, 1) : 0.0];
}

function health_snapshot_today(PDO $db, string $date = ''): array {
    if ($date === '') $date = date('Y-m-d');
    $c = health_counts($db);
    $rs = health_today_refresh_stats($db, $date);
    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare("INSERT INTO stats_daily (date, total, live, dead, unknown, refresh_ok, refresh_fail, updated_at)
        VALUES (?,?,?,?,?,?,?,?)
        ON CONFLICT(date) DO UPDATE SET total=excluded.total, live=excluded.live, dead=excluded.dead, unknown=excluded.unknown, refresh_ok=excluded.refresh_ok, refresh_fail=excluded.refresh_fail, updated_at=excluded.updated_at");
    $stmt->execute([$date, $c['total'], $c['live'], $c['dead'], $c['unknown'], $rs['ok'], $rs['fail'], $now]);
    return [
        'date' => $date, 'total' => $c['total'], 'live' => $c['live'], 'dead' => $c['dead'], 'unknown' => $c['unknown'],
        'refresh_ok' => $rs['ok'], 'refresh_fail' => $rs['fail'], 'updated_at' => $now,
    ];
}

function health_daily_series(PDO $db, int $days = 30): array {
    $days = max(1, min(365, $days));
    $today = date('Y-m-d');
    // 自动刷新今日快照，保证图表包含当前状态
    health_snapshot_today($db, $today);
    $cutoff = date('Y-m-d', time() - ($days - 1) * 86400);
    $stmt = $db->prepare("SELECT date, total, live, dead, unknown, refresh_ok, refresh_fail, updated_at FROM stats_daily WHERE date >= ? ORDER BY date ASC");
    $stmt->execute([$cutoff]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            'date' => $r['date'],
            'total' => (int)$r['total'],
            'live' => (int)$r['live'],
            'dead' => (int)$r['dead'],
            'unknown' => (int)$r['unknown'],
            'refresh_ok' => (int)$r['refresh_ok'],
            'refresh_fail' => (int)$r['refresh_fail'],
            'updated_at' => $r['updated_at'],
        ];
    }
    return $rows;
}

function health_error_summary(PDO $db, int $days = 7): array {
    $days = max(1, min(365, $days));
    $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);
    $stmt = $db->prepare("SELECT error_class, COUNT(*) AS c FROM account_events
        WHERE event_type='check' AND status!='live' AND created_at >= ? GROUP BY error_class ORDER BY c DESC");
    $stmt->execute([$cutoff]);
    $classes = [];
    foreach ($stmt->fetchAll() as $r) {
        $classes[] = ['error_class' => (string)$r['error_class'], 'label' => health_error_class_label((string)$r['error_class']), 'count' => (int)$r['c']];
    }
    // 当前 dead 账号原因分布
    $deadRows = $db->query("SELECT last_error FROM accounts WHERE status='dead'")->fetchAll();
    $deadMap = [];
    foreach ($deadRows as $r) {
        $cls = health_classify_error((string)($r['last_error'] ?? ''));
        if ($cls === '') $cls = 'other';
        if (!isset($deadMap[$cls])) $deadMap[$cls] = 0;
        $deadMap[$cls]++;
    }
    $deadReasons = [];
    foreach ($deadMap as $cls => $c) {
        $deadReasons[] = ['error_class' => $cls, 'label' => health_error_class_label($cls), 'count' => $c];
    }
    usort($deadReasons, fn($a, $b) => $b['count'] <=> $a['count']);
    return ['days' => $days, 'classes' => $classes, 'dead_reasons' => $deadReasons];
}

function health_recent_events(PDO $db, array $filters = []): array {
    $where = [];
    $bind = [];
    $limit = max(1, min(200, (int)($filters['limit'] ?? 100)));
    $accountId = (int)($filters['account_id'] ?? 0);
    $email = trim((string)($filters['email'] ?? ''));
    $eventType = trim((string)($filters['event_type'] ?? ''));
    $status = trim((string)($filters['status'] ?? ''));
    $days = (int)($filters['days'] ?? 0);
    if ($accountId > 0) { $where[] = 'account_id = ?'; $bind[] = $accountId; }
    if ($email !== '') { $where[] = 'email = ?'; $bind[] = $email; }
    if ($eventType !== '') { $where[] = 'event_type = ?'; $bind[] = $eventType; }
    if ($status !== '') { $where[] = 'status = ?'; $bind[] = $status; }
    if ($days > 0) { $where[] = 'created_at >= ?'; $bind[] = date('Y-m-d H:i:s', time() - $days * 86400); }
    $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmt = $db->prepare("SELECT * FROM account_events $sqlWhere ORDER BY id DESC LIMIT $limit");
    $stmt->execute($bind);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'account_id' => (int)$r['account_id'], 'email' => $r['email'],
            'event_type' => $r['event_type'], 'status' => $r['status'], 'error_class' => $r['error_class'],
            'error_class_label' => health_error_class_label((string)$r['error_class']),
            'error_msg' => $r['error_msg'], 'source' => $r['source'], 'created_at' => $r['created_at'],
        ];
    }
    return $out;
}

function health_recent_alerts(PDO $db, int $limit = 20): array {
    $limit = max(1, min(100, $limit));
    $stmt = $db->query("SELECT * FROM health_alerts ORDER BY id DESC LIMIT $limit");
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'alert_type' => $r['alert_type'], 'message' => $r['message'],
            'sent_ok' => $r['sent_ok'] === null ? null : (bool)$r['sent_ok'], 'created_at' => $r['created_at'],
        ];
    }
    return $out;
}

function health_summary(PDO $db): array {
    $c = health_counts($db);
    $todayDate = date('Y-m-d');
    $today = health_snapshot_today($db, $todayDate);
    $refreshToday = health_today_refresh_stats($db, $todayDate);
    $liveRatio = $c['total'] > 0 ? round($c['live'] / $c['total'] * 100, 1) : 0.0;

    $never = (int)$db->query("SELECT COUNT(*) FROM accounts WHERE status='live' AND (last_token_refresh_at IS NULL OR last_token_refresh_at='')")->fetchColumn();
    $staleCutoff = date('Y-m-d H:i:s', time() - 7 * 86400);
    $st = $db->prepare("SELECT COUNT(*) FROM accounts WHERE status='live' AND (last_token_refresh_at IS NULL OR last_token_refresh_at='' OR last_token_refresh_at < ?)");
    $st->execute([$staleCutoff]);
    $stale7d = (int)$st->fetchColumn();

    $failCutoff = date('Y-m-d H:i:s', time() - 24 * 3600);
    $st2 = $db->prepare("SELECT COUNT(*) FROM account_events WHERE event_type='check' AND status!='live' AND created_at >= ?");
    $st2->execute([$failCutoff]);
    $fail24h = (int)$st2->fetchColumn();

    $lastRun = (int)setting_get_fresh('health_last_run', '0');
    $lastResult = (string)setting_get_fresh('health_last_result', '');

    return [
        'generated_at' => date('Y-m-d H:i:s'),
        'counts' => $c,
        'live_ratio' => $liveRatio,
        'today' => $today,
        'refresh_today' => $refreshToday,
        'tokens' => ['never_refreshed' => $never, 'stale_7d' => $stale7d],
        'check_fail_24h' => $fail24h,
        'alerts' => [
            'enabled' => setting_bool('health_alert_enabled'),
            'live_drop_percent' => setting_int('health_alert_live_drop_percent', 10),
            'dead_ratio_percent' => setting_int('health_alert_dead_ratio_percent', 50),
            'refresh_fail_percent' => setting_int('health_alert_refresh_fail_percent', 20),
        ],
        'last_run_ms' => $lastRun,
        'last_run_at' => $lastRun > 0 ? date('Y-m-d H:i:s', intdiv($lastRun, 1000)) : null,
        'last_result' => $lastResult,
        'recent_alerts' => health_recent_alerts($db, 10),
    ];
}

/**
 * 生成今日快照并评估告警；由 scheduler 或 API 手动触发
 */
function health_snapshot_run(PDO $db, array $opts = []): array {
    if (job_find_active() !== null) {
        return ['ok' => false, 'error' => '已有后台任务在运行'];
    }
    $lock = scheduler_acquire_lock();
    if (!$lock) {
        return ['ok' => false, 'error' => '已有定时任务在运行'];
    }
    try {
        $snap = health_snapshot_today($db);
        $prev = null;
        $stmt = $db->prepare("SELECT * FROM stats_daily WHERE date < ? ORDER BY date DESC LIMIT 1");
        $stmt->execute([$snap['date']]);
        $prev = $stmt->fetch();
        if ($prev) $prev = ['date' => $prev['date'], 'total' => (int)$prev['total'], 'live' => (int)$prev['live'], 'dead' => (int)$prev['dead'], 'unknown' => (int)$prev['unknown']];

        $alerts = [];
        $liveDropPct = 0.0;
        if ($prev && $prev['live'] > 0 && $snap['live'] < $prev['live']) {
            $liveDropPct = round(($prev['live'] - $snap['live']) / $prev['live'] * 100, 1);
            $threshold = max(1, setting_int('health_alert_live_drop_percent', 10));
            if ($liveDropPct >= $threshold) {
                $alerts[] = [
                    'alert_type' => 'live_drop',
                    'message' => "Live 数量较上次快照（{$prev['date']}）下降 {$liveDropPct}%（{$prev['live']} → {$snap['live']}），阈值 {$threshold}%",
                ];
            }
        }
        if ($snap['total'] > 0) {
            $deadPct = round($snap['dead'] / $snap['total'] * 100, 1);
            $threshold = max(1, setting_int('health_alert_dead_ratio_percent', 50));
            if ($deadPct >= $threshold) {
                $alerts[] = [
                    'alert_type' => 'dead_ratio',
                    'message' => "Dead 账号占比 {$deadPct}%（{$snap['dead']}/{$snap['total']}），阈值 {$threshold}%",
                ];
            }
        }
        $refreshTotal = $snap['refresh_ok'] + $snap['refresh_fail'];
        if ($refreshTotal >= 5) {
            $failRate = round($snap['refresh_fail'] / $refreshTotal * 100, 1);
            $threshold = max(1, setting_int('health_alert_refresh_fail_percent', 20));
            if ($failRate >= $threshold) {
                $alerts[] = [
                    'alert_type' => 'refresh_fail_rate',
                    'message' => "今日令牌刷新失败率 {$failRate}%（失败 {$snap['refresh_fail']}/{$refreshTotal}），阈值 {$threshold}%",
                ];
            }
        }

        $tgResult = null;
        $alertEnabled = setting_bool('health_alert_enabled');
        if ($alerts && $alertEnabled) {
            $lines = [];
            foreach ($alerts as $a) $lines[] = '• ' . $a['message'];
            $tgResult = scheduler_tg_send("【Outlook 邮箱助手】健康告警\n" . implode("\n", $lines));
        }
        $sentOk = $tgResult !== null ? (!empty($tgResult['ok']) ? 1 : 0) : null;
        $recorded = [];
        if ($alerts) {
            $ins = $db->prepare("INSERT INTO health_alerts (alert_type, message, sent_ok, created_at) VALUES (?,?,?,?)");
            foreach ($alerts as $a) {
                $msg = $a['message'];
                if ($tgResult !== null && empty($tgResult['ok'])) $msg .= '（TG 发送失败：' . ($tgResult['error'] ?? '') . '）';
                $ins->execute([$a['alert_type'], $msg, $sentOk, date('Y-m-d H:i:s')]);
                $recorded[] = ['alert_type' => $a['alert_type'], 'message' => $msg, 'sent_ok' => $sentOk];
            }
        }
        $summary = date('Y-m-d H:i:s') . " 健康快照：总 {$snap['total']} · live {$snap['live']} · dead {$snap['dead']} · unknown {$snap['unknown']} · 今日刷新成功 {$snap['refresh_ok']}/失败 {$snap['refresh_fail']} · 告警 " . count($alerts);
        if ($alerts) $summary .= '（' . implode('；', array_map(fn($a) => $a['message'], $alerts)) . '）';
        if ($tgResult !== null) $summary .= !empty($tgResult['ok']) ? ' · TG 已发送' : (' · TG 发送失败：' . ($tgResult['error'] ?? ''));
        scheduler_internal_setting_set($db, 'health_last_run', (string)scheduler_now_ms());
        scheduler_internal_setting_set($db, 'health_last_result', $summary);

        return [
            'ok' => true, 'summary' => $summary, 'snapshot' => $snap, 'previous' => $prev,
            'live_drop_percent' => $liveDropPct, 'alerts' => $recorded, 'tg' => $tgResult,
        ];
    } finally {
        scheduler_release_lock($lock);
    }
}

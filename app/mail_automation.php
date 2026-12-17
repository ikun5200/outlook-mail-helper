<?php
/**
 * 邮件自动化（v3.0.0）
 * - 邮件规则（发件人/主题/正文关键词或正则）
 * - 新邮件事件（按账号 + 指纹去重）
 * - Webhook 投递（HMAC-SHA256 签名 + 投递日志 + 重试）
 * - 取码会话 watch（供外部脚本等待验证码）
 */

function automation_normalize_bool($v): int {
    if (is_bool($v)) return $v ? 1 : 0;
    if (is_int($v)) return $v ? 1 : 0;
    $s = strtolower(trim((string)$v));
    return in_array($s, ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
}

function automation_rule_match(array $rule, string $subject, string $from, string $body): bool {
    $field = (string)($rule['match_field'] ?? 'any');
    if ($field === 'subject') $text = $subject;
    elseif ($field === 'from') $text = $from;
    elseif ($field === 'body') $text = $body;
    else $text = $subject . "\n" . $from . "\n" . $body;

    $pattern = (string)($rule['match_pattern'] ?? '');
    if ($pattern === '') return false;
    if (str_starts_with($pattern, 're:')) {
        $rx = substr($pattern, 3);
        if ($rx === '') return false;
        $res = @preg_match($rx, $text);
        return $res === 1;
    }
    return mb_stripos($text, $pattern) !== false;
}

/**
 * 找到第一条命中的启用规则（priority 升序）
 */
function automation_find_rule(PDO $db, string $subject, string $from, string $body): ?array {
    $rows = $db->query("SELECT * FROM mail_automation_rules WHERE enabled=1 ORDER BY priority ASC, id ASC")->fetchAll();
    foreach ($rows as $rule) {
        if (automation_rule_match($rule, $subject, $from, $body)) return $rule;
    }
    return null;
}

function automation_valid_regex_pattern(string $pattern): bool {
    if (!str_starts_with($pattern, 're:')) return true;
    $rx = substr($pattern, 3);
    if ($rx === '') return false;
    return @preg_match($rx, '') !== false;
}

function automation_event_public(array $row): array {
    $codes = json_decode((string)($row['codes'] ?? '[]'), true);
    $links = json_decode((string)($row['links'] ?? '[]'), true);
    return [
        'id' => (int)($row['id'] ?? 0),
        'account_id' => (int)($row['account_id'] ?? 0),
        'email' => (string)($row['email'] ?? ''),
        'folder' => (string)($row['folder'] ?? ''),
        'subject' => (string)($row['subject'] ?? ''),
        'from' => (string)($row['from_addr'] ?? ''),
        'date' => (string)($row['mail_date'] ?? ''),
        'codes' => is_array($codes) ? $codes : [],
        'links' => is_array($links) ? $links : [],
        'body_preview' => (string)($row['body_preview'] ?? ''),
        'matched_rule_id' => $row['matched_rule_id'] !== null ? (int)$row['matched_rule_id'] : null,
        'action' => (string)($row['action'] ?? 'notify'),
        'created_at' => (string)($row['created_at'] ?? ''),
    ];
}

function automation_event_payload(array $event, string $eventType = 'mail_event'): string {
    return json_encode([
        'event_type' => $eventType,
        'id' => (int)($event['id'] ?? 0),
        'account_id' => (int)($event['account_id'] ?? 0),
        'email' => (string)($event['email'] ?? ''),
        'folder' => (string)($event['folder'] ?? ''),
        'subject' => (string)($event['subject'] ?? ''),
        'from' => (string)($event['from'] ?? ''),
        'date' => (string)($event['date'] ?? ''),
        'codes' => $event['codes'] ?? [],
        'links' => $event['links'] ?? [],
        'body_preview' => (string)($event['body_preview'] ?? ''),
        'created_at' => (string)($event['created_at'] ?? ''),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function automation_send_tg_event(array $event): array {
    $codes = $event['codes'] ?? [];
    $links = $event['links'] ?? [];
    $text = "【Outlook 邮箱助手】新邮件事件\n"
        . "账号: " . ($event['email'] ?? '') . "\n"
        . "发件人: " . ($event['from'] ?? '') . "\n"
        . "主题: " . ($event['subject'] ?? '') . "\n";
    if ($codes) $text .= "验证码: " . implode(' / ', $codes) . "\n";
    if ($links) $text .= "链接: " . implode(' ', array_slice($links, 0, 3)) . "\n";
    $preview = trim((string)($event['body_preview'] ?? ''));
    if ($preview !== '') $text .= "摘要: " . mb_substr($preview, 0, 200);
    return scheduler_tg_send($text);
}

function automation_send_webhook_request(string $url, string $secret, string $payload, string $eventHeader): array {
    $sig = 'sha256=' . hash_hmac('sha256', $payload, $secret);
    $ch = curl_init($url);
    $timeout = max(3, min(60, setting_int('webhook_timeout', 10)));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'User-Agent: OutlookMailHelper/' . APP_VERSION,
            'X-OMH-Signature: ' . $sig,
            'X-OMH-Event-Id: ' . $eventHeader,
        ],
        CURLOPT_TIMEOUT => $timeout,
    ]);
    curl_apply_defaults($ch);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) return ['ok' => false, 'http_code' => 0, 'error' => 'CURL: ' . $err];
    if ($code >= 200 && $code < 300) return ['ok' => true, 'http_code' => $code, 'error' => null];
    return ['ok' => false, 'http_code' => $code, 'error' => 'HTTP ' . $code];
}

function automation_deliver_webhook(PDO $db, array $endpoint, array $event, int $deliveryId = 0): array {
    $endpointId = (int)$endpoint['id'];
    $eventId = (int)($event['id'] ?? 0);
    $payload = automation_event_payload($event);
    $now = date('Y-m-d H:i:s');

    if ($deliveryId > 0) {
        $db->prepare("UPDATE webhook_deliveries SET attempts=attempts+1, status='pending', updated_at=? WHERE id=?")->execute([$now, $deliveryId]);
        $row = $db->query("SELECT attempts FROM webhook_deliveries WHERE id=" . (int)$deliveryId)->fetch();
        $attempts = (int)($row['attempts'] ?? 1);
    } else {
        $stmt = $db->prepare("INSERT INTO webhook_deliveries (endpoint_id, event_id, event_type, payload, status, attempts, created_at, updated_at) VALUES (?,?,?,?, 'pending', 1, ?, ?)");
        $stmt->execute([$endpointId, $eventId, 'mail_event', $payload, $now, $now]);
        $deliveryId = (int)$db->lastInsertId();
        $attempts = 1;
    }

    $res = automation_send_webhook_request((string)$endpoint['url'], (string)$endpoint['secret'], $payload, (string)$eventId);
    $status = $res['ok'] ? 'success' : 'failed';
    $db->prepare("UPDATE webhook_deliveries SET status=?, http_code=?, last_error=?, updated_at=? WHERE id=?")
        ->execute([$status, $res['http_code'], $res['error'], $now, $deliveryId]);
    $db->prepare("UPDATE webhook_endpoints SET last_status=?, last_error=?, last_sent_at=? WHERE id=?")
        ->execute([$res['http_code'], $res['error'], $now, $endpointId]);

    return [
        'ok' => $res['ok'], 'delivery_id' => $deliveryId, 'endpoint_id' => $endpointId,
        'attempts' => $attempts, 'http_code' => $res['http_code'], 'error' => $res['error'],
    ];
}

/**
 * 对事件触发全部启用的 webhook（最多尝试 webhook_max_attempts 次）
 */
function automation_fire_webhooks(PDO $db, array $event): array {
    $endpoints = $db->query("SELECT * FROM webhook_endpoints WHERE enabled=1 ORDER BY id ASC")->fetchAll();
    if (!$endpoints) return ['endpoints' => 0, 'success' => 0, 'failed' => 0, 'results' => []];
    $maxAttempts = max(1, min(10, setting_int('webhook_max_attempts', 3)));
    $success = 0;
    $failed = 0;
    $results = [];
    foreach ($endpoints as $ep) {
        $r = automation_deliver_webhook($db, $ep, $event);
        $attempts = 1;
        while (!$r['ok'] && $attempts < $maxAttempts) {
            $attempts++;
            usleep(200000 * $attempts);
            $r = automation_deliver_webhook($db, $ep, $event, (int)$r['delivery_id']);
        }
        if ($r['ok']) $success++;
        else $failed++;
        $results[] = $r;
    }
    return ['endpoints' => count($endpoints), 'success' => $success, 'failed' => $failed, 'results' => $results];
}

function automation_retry_delivery(PDO $db, int $deliveryId): array {
    $stmt = $db->prepare("SELECT * FROM webhook_deliveries WHERE id=?");
    $stmt->execute([$deliveryId]);
    $d = $stmt->fetch();
    if (!$d) return ['ok' => false, 'error' => '投递记录不存在'];
    $stmt = $db->prepare("SELECT * FROM webhook_endpoints WHERE id=?");
    $stmt->execute([(int)$d['endpoint_id']]);
    $ep = $stmt->fetch();
    if (!$ep) return ['ok' => false, 'error' => 'Webhook 端点不存在'];
    $event = json_decode((string)$d['payload'], true);
    if (!is_array($event)) $event = [];
    $event['id'] = (int)($event['id'] ?? $d['event_id']);
    $r = automation_deliver_webhook($db, $ep, $event, $deliveryId);
    return ['ok' => $r['ok'], 'id' => $deliveryId] + $r;
}

/**
 * 处理一封新邮件：规则匹配 → 事件入库 → 通知
 * @return array{created:bool, event_id:int, action:string, rule_id:?int, tg:?array, webhook:?array}
 */
function automation_process_message(PDO $db, array $acc, array $msg, string $folder): array {
    $accountId = (int)$acc['id'];
    $email = (string)$acc['email'];
    $subject = (string)($msg['subject'] ?? '');
    $from = (string)($msg['from'] ?? '');
    $date = (string)($msg['date'] ?? '');
    $body = (string)($msg['body'] ?? '');
    $fp = sha1(strtolower(trim($subject)) . '|' . strtolower(trim($from)) . '|' . trim($date) . '|' . strtolower($folder));

    $sel = $db->prepare("SELECT id, action FROM mail_events WHERE account_id=? AND fingerprint=?");
    $sel->execute([$accountId, $fp]);
    $existing = $sel->fetch();
    if ($existing && (string)$existing['action'] !== 'ignored') {
        return ['created' => false, 'event_id' => (int)$existing['id'], 'action' => (string)$existing['action'], 'rule_id' => null, 'tg' => null, 'webhook' => null];
    }
    if ($existing) {
        return ['created' => false, 'event_id' => (int)$existing['id'], 'action' => 'ignored', 'rule_id' => null, 'tg' => null, 'webhook' => null];
    }

    $rule = automation_find_rule($db, $subject, $from, $body);
    $ruleId = $rule ? (int)$rule['id'] : null;
    if ($rule && ($rule['action'] ?? 'notify') === 'ignore') {
        $action = 'ignored';
        $notifyTg = false;
        $fireWebhook = false;
    } else {
        $action = 'notify';
        $notifyTg = $rule ? (bool)(int)$rule['notify_tg'] : setting_bool('mail_watch_default_tg');
        $fireWebhook = $rule ? (bool)(int)$rule['fire_webhook'] : setting_bool('mail_watch_default_webhook');
    }

    $extracted = extract_codes($subject . "\n" . $body);
    $codes = $extracted['codes'];
    $links = $extracted['links'];
    $preview = mb_substr(trim($body), 0, 500);
    $now = date('Y-m-d H:i:s');

    $ins = $db->prepare("INSERT INTO mail_events
        (account_id, email, folder, subject, from_addr, mail_date, fingerprint, codes, links, body_preview, matched_rule_id, action, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $ins->execute([
        $accountId, $email, $folder, $subject, $from, $date, $fp,
        json_encode($codes, JSON_UNESCAPED_UNICODE),
        json_encode($links, JSON_UNESCAPED_UNICODE),
        $preview, $ruleId, $action, $now,
    ]);
    $eventId = (int)$db->lastInsertId();
    $event = automation_event_public([
        'id' => $eventId, 'account_id' => $accountId, 'email' => $email, 'folder' => $folder,
        'subject' => $subject, 'from_addr' => $from, 'mail_date' => $date,
        'codes' => json_encode($codes, JSON_UNESCAPED_UNICODE),
        'links' => json_encode($links, JSON_UNESCAPED_UNICODE),
        'body_preview' => $preview, 'matched_rule_id' => $ruleId, 'action' => $action, 'created_at' => $now,
    ]);

    $tg = null;
    $webhook = null;
    if ($action === 'notify') {
        if ($notifyTg) $tg = automation_send_tg_event($event);
        if ($fireWebhook) $webhook = automation_fire_webhooks($db, $event);
    }
    return ['created' => true, 'event_id' => $eventId, 'action' => $action, 'rule_id' => $ruleId, 'tg' => $tg, 'webhook' => $webhook];
}

function automation_list_events(PDO $db, array $filters = []): array {
    $where = [];
    $bind = [];
    $afterId = (int)($filters['after_id'] ?? 0);
    $accountId = (int)($filters['account_id'] ?? 0);
    $email = trim((string)($filters['email'] ?? ''));
    $includeIgnored = !empty($filters['include_ignored']);
    $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));
    $order = strtoupper((string)($filters['order'] ?? ($afterId > 0 ? 'ASC' : 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

    if ($afterId > 0) { $where[] = 'id > ?'; $bind[] = $afterId; }
    if ($accountId > 0) { $where[] = 'account_id = ?'; $bind[] = $accountId; }
    if ($email !== '') { $where[] = 'email = ?'; $bind[] = $email; }
    if (!$includeIgnored) { $where[] = "action != 'ignored'"; }
    $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmt = $db->prepare("SELECT * FROM mail_events $sqlWhere ORDER BY id $order LIMIT $limit");
    $stmt->execute($bind);
    return array_map('automation_event_public', $stmt->fetchAll());
}

function automation_save_rule(PDO $db, array $data): array {
    $id = (int)($data['id'] ?? 0);
    if ($id > 0) {
        $exists = $db->prepare("SELECT * FROM mail_automation_rules WHERE id=?");
        $exists->execute([$id]);
        $existing = $exists->fetch();
        if (!$existing) return ['ok' => false, 'error' => '规则不存在'];
        $data = array_merge($existing, $data);
    }
    $name = trim((string)($data['name'] ?? ''));
    $matchField = (string)($data['match_field'] ?? 'any');
    if (!in_array($matchField, ['any', 'subject', 'from', 'body'], true)) $matchField = 'any';
    $pattern = trim((string)($data['match_pattern'] ?? ''));
    $action = (string)($data['action'] ?? 'notify');
    if (!in_array($action, ['notify', 'ignore'], true)) $action = 'notify';
    if ($name === '') $name = '规则';
    if ($pattern === '') return ['ok' => false, 'error' => '匹配内容不能为空'];
    if (!automation_valid_regex_pattern($pattern)) return ['ok' => false, 'error' => '正则表达式无效（re: 后需带完整定界符，如 re:/验证码/i）'];
    $enabled = array_key_exists('enabled', $data) ? automation_normalize_bool($data['enabled']) : 1;
    $notifyTg = array_key_exists('notify_tg', $data) ? automation_normalize_bool($data['notify_tg']) : 0;
    $fireWebhook = array_key_exists('fire_webhook', $data) ? automation_normalize_bool($data['fire_webhook']) : 1;
    $priority = array_key_exists('priority', $data) ? (int)$data['priority'] : 100;
    $now = date('Y-m-d H:i:s');

    if ($id > 0) {
        $db->prepare("UPDATE mail_automation_rules SET name=?, enabled=?, match_field=?, match_pattern=?, action=?, notify_tg=?, fire_webhook=?, priority=?, updated_at=? WHERE id=?")
            ->execute([$name, $enabled, $matchField, $pattern, $action, $notifyTg, $fireWebhook, $priority, $now, $id]);
    } else {
        $db->prepare("INSERT INTO mail_automation_rules (name, enabled, match_field, match_pattern, action, notify_tg, fire_webhook, priority, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$name, $enabled, $matchField, $pattern, $action, $notifyTg, $fireWebhook, $priority, $now, $now]);
        $id = (int)$db->lastInsertId();
    }
    $stmt = $db->prepare("SELECT * FROM mail_automation_rules WHERE id=?");
    $stmt->execute([$id]);
    return ['ok' => true, 'rule' => $stmt->fetch()];
}

function automation_webhook_public(array $row, bool $withSecret = true): array {
    $out = [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
        'url' => (string)$row['url'],
        'enabled' => (bool)(int)$row['enabled'],
        'last_status' => $row['last_status'] !== null ? (int)$row['last_status'] : null,
        'last_error' => $row['last_error'] ?? null,
        'last_sent_at' => $row['last_sent_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
    ];
    if ($withSecret) $out['secret'] = (string)($row['secret'] ?? '');
    return $out;
}

function automation_save_webhook(PDO $db, array $data): array {
    $id = (int)($data['id'] ?? 0);
    if ($id > 0) {
        $stmt = $db->prepare("SELECT * FROM webhook_endpoints WHERE id=?");
        $stmt->execute([$id]);
        $old = $stmt->fetch();
        if (!$old) return ['ok' => false, 'error' => 'Webhook 不存在'];
        $data = array_merge(['name' => $old['name'], 'url' => $old['url'], 'secret' => '', 'enabled' => $old['enabled']], $data);
    }
    $name = trim((string)($data['name'] ?? ''));
    $url = trim((string)($data['url'] ?? ''));
    $secret = trim((string)($data['secret'] ?? ''));
    $enabled = array_key_exists('enabled', $data) ? automation_normalize_bool($data['enabled']) : 1;
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return ['ok' => false, 'error' => 'URL 无效'];
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) return ['ok' => false, 'error' => '仅支持 http/https URL'];
    if ($name === '') $name = 'Webhook';

    if ($id > 0) {
        if ($secret === '') $secret = (string)$old['secret'];
        $db->prepare("UPDATE webhook_endpoints SET name=?, url=?, secret=?, enabled=? WHERE id=?")
            ->execute([$name, $url, $secret, $enabled, $id]);
    } else {
        if ($secret === '') $secret = bin2hex(random_bytes(24));
        $db->prepare("INSERT INTO webhook_endpoints (name, url, secret, enabled, created_at) VALUES (?,?,?,?,?)")
            ->execute([$name, $url, $secret, $enabled, date('Y-m-d H:i:s')]);
        $id = (int)$db->lastInsertId();
    }
    $stmt = $db->prepare("SELECT * FROM webhook_endpoints WHERE id=?");
    $stmt->execute([$id]);
    return ['ok' => true, 'webhook' => automation_webhook_public($stmt->fetch())];
}

function automation_test_webhook(PDO $db, int $id): array {
    $stmt = $db->prepare("SELECT * FROM webhook_endpoints WHERE id=?");
    $stmt->execute([$id]);
    $ep = $stmt->fetch();
    if (!$ep) return ['ok' => false, 'error' => 'Webhook 不存在'];
    $payload = automation_event_payload([
        'id' => 0, 'account_id' => 0, 'email' => 'test@example.com', 'folder' => 'INBOX',
        'subject' => 'Webhook 测试', 'from' => 'system', 'date' => date('c'),
        'codes' => ['123456'], 'links' => [], 'body_preview' => 'This is a test event from Outlook Mail Helper.',
        'created_at' => date('Y-m-d H:i:s'),
    ], 'test_event');
    $r = automation_send_webhook_request((string)$ep['url'], (string)$ep['secret'], $payload, '0');
    $db->prepare("UPDATE webhook_endpoints SET last_status=?, last_error=?, last_sent_at=? WHERE id=?")
        ->execute([$r['http_code'], $r['error'], date('Y-m-d H:i:s'), $id]);
    return ['ok' => $r['ok'], 'http_code' => $r['http_code'], 'error' => $r['error']];
}

function automation_watch_public(array $row): array {
    $codes = json_decode((string)($row['codes'] ?? '[]'), true);
    $links = json_decode((string)($row['links'] ?? '[]'), true);
    return [
        'id' => (int)($row['id'] ?? 0),
        'account_id' => (int)($row['account_id'] ?? 0),
        'email' => (string)($row['email'] ?? ''),
        'keyword' => (string)($row['keyword'] ?? ''),
        'status' => (string)($row['status'] ?? 'active'),
        'codes' => is_array($codes) ? $codes : [],
        'links' => is_array($links) ? $links : [],
        'event_count' => (int)($row['event_count'] ?? 0),
        'since_event_id' => (int)($row['since_event_id'] ?? 0),
        'created_at' => (string)($row['created_at'] ?? ''),
        'updated_at' => (string)($row['updated_at'] ?? ''),
        'expires_at' => (string)($row['expires_at'] ?? ''),
    ];
}

function automation_create_watch(PDO $db, array $data): array {
    $accountId = (int)($data['account_id'] ?? 0);
    $email = trim((string)($data['email'] ?? ''));
    if ($accountId <= 0 && $email !== '') {
        $stmt = $db->prepare("SELECT * FROM accounts WHERE email=?");
        $stmt->execute([$email]);
        $acc = $stmt->fetch();
        if ($acc) $accountId = (int)$acc['id'];
    }
    if ($accountId <= 0) return ['ok' => false, 'error' => '请提供 account_id 或 email'];
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$accountId]);
    $acc = $stmt->fetch();
    if (!$acc) return ['ok' => false, 'error' => '账号不存在'];
    $keyword = trim((string)($data['keyword'] ?? ''));
    $timeout = max(30, min(3600, (int)($data['timeout_seconds'] ?? 300)));
    $sinceId = (int)$db->query("SELECT COALESCE(MAX(id),0) FROM mail_events")->fetchColumn();
    $now = date('Y-m-d H:i:s');
    $expires = date('Y-m-d H:i:s', time() + $timeout);
    $db->prepare("INSERT INTO watch_sessions (account_id, email, keyword, since_event_id, codes, links, event_count, status, created_at, updated_at, expires_at) VALUES (?,?,?,?,?,?,0,'active',?,?,?)")
        ->execute([$accountId, (string)$acc['email'], $keyword, $sinceId, '[]', '[]', $now, $now, $expires]);
    $id = (int)$db->lastInsertId();
    $stmt = $db->prepare("SELECT * FROM watch_sessions WHERE id=?");
    $stmt->execute([$id]);
    return ['ok' => true, 'watch' => automation_watch_public($stmt->fetch())];
}

function automation_get_watch(PDO $db, int $id): array {
    $stmt = $db->prepare("SELECT * FROM watch_sessions WHERE id=?");
    $stmt->execute([$id]);
    $w = $stmt->fetch();
    if (!$w) return ['ok' => false, 'error' => '取码会话不存在'];

    if ($w['status'] === 'active' && strtotime((string)$w['expires_at']) < time()) {
        $db->prepare("UPDATE watch_sessions SET status='expired', updated_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
        $w['status'] = 'expired';
    }

    if ($w['status'] === 'active') {
        $stmt = $db->prepare("SELECT * FROM mail_events WHERE account_id=? AND id>? AND action != 'ignored' ORDER BY id ASC LIMIT 50");
        $stmt->execute([(int)$w['account_id'], (int)$w['since_event_id']]);
        $rows = $stmt->fetchAll();
        $keyword = trim((string)$w['keyword']);
        $matched = [];
        foreach ($rows as $r) {
            $ev = automation_event_public($r);
            if ($keyword !== '') {
                $hay = ($ev['subject'] ?? '') . "\n" . ($ev['from'] ?? '') . "\n" . ($ev['body_preview'] ?? '') . "\n" . implode(' ', $ev['codes'] ?? []);
                if (mb_stripos($hay, $keyword) === false) continue;
            }
            $matched[] = $ev;
        }
        if ($matched) {
            $codes = [];
            $links = [];
            $maxId = (int)$w['since_event_id'];
            foreach ($matched as $ev) {
                $codes = array_merge($codes, $ev['codes'] ?? []);
                $links = array_merge($links, $ev['links'] ?? []);
                if ($ev['id'] > $maxId) $maxId = $ev['id'];
            }
            $codes = array_values(array_unique($codes));
            $links = array_values(array_unique($links));
            $status = $codes ? 'found' : (count($matched) >= (int)($w['event_count'] ?? 0) ? ($w['event_count'] > 0 ? 'found' : 'active') : 'active');
            // 只要匹配到事件且带验证码/链接即视为命中；否则继续等待（但仍推进游标避免重复统计）
            $newStatus = ($codes || $links) ? 'found' : 'active';
            $now = date('Y-m-d H:i:s');
            $db->prepare("UPDATE watch_sessions SET since_event_id=?, codes=?, links=?, event_count=event_count+?, status=?, updated_at=? WHERE id=?")
                ->execute([$maxId, json_encode($codes, JSON_UNESCAPED_UNICODE), json_encode($links, JSON_UNESCAPED_UNICODE), count($matched), $newStatus, $now, $id]);
            $w['since_event_id'] = $maxId;
            $w['codes'] = json_encode($codes, JSON_UNESCAPED_UNICODE);
            $w['links'] = json_encode($links, JSON_UNESCAPED_UNICODE);
            $w['event_count'] = (int)$w['event_count'] + count($matched);
            $w['status'] = $newStatus;
            $w['updated_at'] = $now;
        }
    }

    $out = automation_watch_public($w);
    $stmt = $db->prepare("SELECT * FROM mail_events WHERE account_id=? AND id>? AND action != 'ignored' ORDER BY id DESC LIMIT 5");
    $stmt->execute([(int)$w['account_id'], (int)$w['since_event_id']]);
    $out['recent_events'] = array_map('automation_event_public', $stmt->fetchAll());
    return ['ok' => true, 'watch' => $out];
}

function automation_cancel_watch(PDO $db, int $id): array {
    $stmt = $db->prepare("UPDATE watch_sessions SET status='cancelled', updated_at=? WHERE id=? AND status='active'");
    $stmt->execute([date('Y-m-d H:i:s'), $id]);
    return automation_get_watch($db, $id);
}

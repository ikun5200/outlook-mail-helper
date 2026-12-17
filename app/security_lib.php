<?php
/**
 * 安全治理（v4.0.0）
 * - 多 API Key（哈希存储、作用域、IP 白名单、独立限流、有效期、轮换）
 * - 审计日志
 * - 登录失败限流
 * - 内部请求 CSRF 辅助
 */

function security_scopes(): array {
    return [
        'read'       => '只读（账号/统计/事件）',
        'code'       => '取码/取信（code、mails）',
        'write'      => '账号写操作（增删改/导入/验活/刷新）',
        'jobs'       => '任务与调度（jobs、scheduler）',
        'settings'   => '设置与分组（settings、groups）',
        'export'     => '导出凭证（export）',
        'automation' => '自动化（rules/webhooks/watch/deliveries）',
        'backup'     => '备份与迁移（backups 列表/创建/预检/恢复）',
        'admin'      => '管理员（全部权限）',
    ];
}

function security_normalize_scopes($scopes): array {
    $valid = array_keys(security_scopes());
    if (is_string($scopes)) $scopes = preg_split('/[\s,]+/', $scopes);
    if (!is_array($scopes)) $scopes = [];
    $out = [];
    foreach ($scopes as $s) {
        $s = strtolower(trim((string)$s));
        if ($s !== '' && in_array($s, $valid, true) && !in_array($s, $out, true)) $out[] = $s;
    }
    if (!$out) $out = ['read'];
    return $out;
}

function security_generate_api_key(): array {
    $plain = 'omh_' . bin2hex(random_bytes(24));
    $prefix = substr($plain, 0, 12);
    $hash = hash('sha256', $plain);
    return ['plain' => $plain, 'prefix' => $prefix, 'hash' => $hash];
}

function security_api_key_public(array $row, bool $withPlain = false, string $plain = ''): array {
    $scopes = array_values(array_filter(array_map('trim', explode(',', (string)($row['scopes'] ?? '')))));
    $out = [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['name'] ?? ''),
        'key_prefix' => (string)($row['key_prefix'] ?? ''),
        'scopes' => $scopes,
        'ip_whitelist' => (string)($row['ip_whitelist'] ?? ''),
        'rate_limit' => (int)($row['rate_limit'] ?? 0),
        'enabled' => (bool)(int)($row['enabled'] ?? 0),
        'expires_at' => $row['expires_at'] ?? null,
        'last_used_at' => $row['last_used_at'] ?? null,
        'last_used_ip' => $row['last_used_ip'] ?? null,
        'created_at' => $row['created_at'] ?? null,
    ];
    if ($withPlain) $out['plain_key'] = $plain;
    return $out;
}

function security_normalize_expires($value): ?string {
    $v = trim((string)($value ?? ''));
    if ($v === '') return null;
    $v = str_replace('T', ' ', $v);
    if (strlen($v) === 16) $v .= ':00';
    $ts = strtotime($v);
    if ($ts === false) return null;
    return date('Y-m-d H:i:s', $ts);
}

function security_list_api_keys(PDO $db): array {
    $rows = $db->query("SELECT * FROM api_keys ORDER BY id ASC")->fetchAll();
    return array_map(fn($r) => security_api_key_public($r), $rows);
}

function security_create_api_key(PDO $db, array $data): array {
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') $name = 'API Key';
    $scopes = security_normalize_scopes($data['scopes'] ?? ['read']);
    $ipWhitelist = trim((string)($data['ip_whitelist'] ?? ''));
    $rateLimit = max(0, min(10000, (int)($data['rate_limit'] ?? 0)));
    $expires = security_normalize_expires($data['expires_at'] ?? '');
    $enabled = array_key_exists('enabled', $data) ? ((int)$data['enabled'] ? 1 : 0) : 1;
    $k = security_generate_api_key();
    $db->prepare("INSERT INTO api_keys (name, key_prefix, key_hash, scopes, ip_whitelist, rate_limit, enabled, expires_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$name, $k['prefix'], $k['hash'], implode(',', $scopes), $ipWhitelist, $rateLimit, $enabled, $expires, date('Y-m-d H:i:s')]);
    $id = (int)$db->lastInsertId();
    $stmt = $db->prepare("SELECT * FROM api_keys WHERE id=?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return ['ok' => true, 'key' => security_api_key_public($row, true, $k['plain'])];
}

function security_update_api_key(PDO $db, int $id, array $data): array {
    $stmt = $db->prepare("SELECT * FROM api_keys WHERE id=?");
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    if (!$old) return ['ok' => false, 'error' => 'API Key 不存在'];
    $data = array_merge($old, $data);
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') $name = 'API Key';
    $scopes = security_normalize_scopes($data['scopes'] ?? $old['scopes']);
    $ipWhitelist = trim((string)($data['ip_whitelist'] ?? ''));
    $rateLimit = max(0, min(10000, (int)($data['rate_limit'] ?? 0)));
    $expires = array_key_exists('expires_at', $data) ? security_normalize_expires($data['expires_at']) : ($old['expires_at'] ?? null);
    $enabled = array_key_exists('enabled', $data) ? ((int)$data['enabled'] ? 1 : 0) : (int)$old['enabled'];
    $db->prepare("UPDATE api_keys SET name=?, scopes=?, ip_whitelist=?, rate_limit=?, enabled=?, expires_at=? WHERE id=?")
        ->execute([$name, implode(',', $scopes), $ipWhitelist, $rateLimit, $enabled, $expires, $id]);
    $stmt = $db->prepare("SELECT * FROM api_keys WHERE id=?");
    $stmt->execute([$id]);
    return ['ok' => true, 'key' => security_api_key_public($stmt->fetch())];
}

function security_rotate_api_key(PDO $db, int $id): array {
    $stmt = $db->prepare("SELECT * FROM api_keys WHERE id=?");
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    if (!$old) return ['ok' => false, 'error' => 'API Key 不存在'];
    $k = security_generate_api_key();
    $db->prepare("UPDATE api_keys SET key_prefix=?, key_hash=? WHERE id=?")->execute([$k['prefix'], $k['hash'], $id]);
    $stmt = $db->prepare("SELECT * FROM api_keys WHERE id=?");
    $stmt->execute([$id]);
    return ['ok' => true, 'key' => security_api_key_public($stmt->fetch(), true, $k['plain'])];
}

function security_delete_api_key(PDO $db, int $id): array {
    $stmt = $db->prepare("DELETE FROM api_keys WHERE id=?");
    $stmt->execute([$id]);
    return ['ok' => true, 'deleted' => $stmt->rowCount()];
}

/**
 * 验证并返回 API Key 行（哈希存储）
 */
function security_find_api_key(PDO $db, string $provided): ?array {
    $provided = trim($provided);
    if ($provided === '') return null;
    $prefix = substr($provided, 0, 12);
    $stmt = $db->prepare("SELECT * FROM api_keys WHERE key_prefix=? AND enabled=1 LIMIT 1");
    $stmt->execute([$prefix]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if (!hash_equals((string)$row['key_hash'], hash('sha256', $provided))) return null;
    if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) return null;
    $now = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $last = (string)($row['last_used_at'] ?? '');
    if ($last === '' || strtotime($now) - strtotime($last) >= 60) {
        try {
            $db->prepare("UPDATE api_keys SET last_used_at=?, last_used_ip=? WHERE id=?")->execute([$now, $ip, (int)$row['id']]);
        } catch (Throwable $e) {}
    }
    return $row;
}

function security_key_has_scope(array $key, string $scope): bool {
    $scopes = array_map('trim', explode(',', (string)($key['scopes'] ?? '')));
    if (in_array('admin', $scopes, true)) return true;
    return in_array($scope, $scopes, true);
}

function security_required_scope(string $method, string $path): ?string {
    $method = strtoupper($method);
    $path = '/' . ltrim($path, '/');
    if ($path === '/' || $path === '/ping') return null;
    if (str_starts_with($path, '/export')) return 'export';
    if (str_starts_with($path, '/backups')) return 'backup';
    if (str_starts_with($path, '/settings') || str_starts_with($path, '/groups')) return 'settings';
    if (str_starts_with($path, '/jobs') || str_starts_with($path, '/scheduler')) return 'jobs';
    if (preg_match('#^/(rules|webhooks|webhook-deliveries|watch)(/|$)#', $path)) return 'automation';
    if (str_starts_with($path, '/events')) return 'read';
    if ($method === 'GET') {
        if (preg_match('#^/(code|mails)(/|$)#', $path) || preg_match('#^/accounts/\d+/(mails|code)$#', $path)) return 'code';
        return 'read';
    }
    return 'write';
}

function security_ip_in_cidr(string $ip, string $cidr): bool {
    [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '0');
    $bits = (int)$bits;
    if ($bits < 0 || $bits > 128) return false;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        $bytes = intdiv($bits, 8);
        $remain = $bits % 8;
        for ($i = 0; $i < $bytes; $i++) if ($ipBin[$i] !== $subnetBin[$i]) return false;
        if ($remain > 0) {
            $mask = 0xff << (8 - $remain);
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subnetBin[$bytes]) & $mask)) return false;
        }
        return true;
    }
    return false;
}

function security_ip_allowed(string $ip, string $whitelist): bool {
    $whitelist = trim($whitelist);
    if ($whitelist === '') return true;
    foreach (array_map('trim', explode(',', $whitelist)) as $entry) {
        if ($entry === '') continue;
        if (str_contains($entry, '/')) {
            if (security_ip_in_cidr($ip, $entry)) return true;
        } elseif ($entry === $ip) {
            return true;
        }
    }
    return false;
}

function security_migrate_legacy_key(PDO $db): void {
    try {
        $cnt = (int)$db->query("SELECT COUNT(*) FROM api_keys")->fetchColumn();
        if ($cnt > 0) return;
        $stmt = $db->query("SELECT value FROM settings WHERE key='api_key'");
        $legacy = $stmt ? trim((string)$stmt->fetchColumn()) : '';
        if ($legacy === '') return;
        $hash = hash('sha256', $legacy);
        $prefix = substr($legacy, 0, 12);
        $db->prepare("INSERT INTO api_keys (name, key_prefix, key_hash, scopes, enabled, created_at) VALUES (?,?,?,?,1,?)")
            ->execute(['Legacy settings.api_key', $prefix, $hash, 'admin', date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        // 迁移失败不阻塞启动
    }
}

function security_sanitize_data($data): string {
    if (is_array($data)) {
        $clean = [];
        foreach ($data as $k => $v) {
            $kl = strtolower((string)$k);
            if (preg_match('/pass|token|secret|key|auth|csrf|credential/', $kl)) {
                $clean[$k] = '***';
            } elseif (is_array($v)) {
                $clean[$k] = security_sanitize_data($v);
            } else {
                $s = (string)$v;
                $clean[$k] = mb_substr($s, 0, 200);
            }
        }
        return json_encode($clean, JSON_UNESCAPED_UNICODE);
    }
    return mb_substr((string)$data, 0, 400);
}

/**
 * 记录审计日志（失败不阻塞业务）
 */
function security_audit(PDO $db, string $actorType, string $actorId, string $actorName, string $action, string $targetType = '', string $targetId = '', string $summary = ''): void {
    try {
        $stmt = $db->prepare("INSERT INTO audit_logs (actor_type, actor_id, actor_name, action, target_type, target_id, summary, ip, user_agent, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $actorType, $actorId, $actorName, mb_substr($action, 0, 120), mb_substr($targetType, 0, 60), mb_substr($targetId, 0, 120),
            mb_substr($summary, 0, 1000),
            (string)($_SERVER['REMOTE_ADDR'] ?? ''), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            date('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {}
}

function security_list_audit_logs(PDO $db, array $filters = []): array {
    $where = [];
    $bind = [];
    $limit = max(1, min(200, (int)($filters['limit'] ?? 100)));
    $actorType = trim((string)($filters['actor_type'] ?? ''));
    $action = trim((string)($filters['action'] ?? ''));
    $search = trim((string)($filters['search'] ?? ''));
    if ($actorType !== '') { $where[] = 'actor_type = ?'; $bind[] = $actorType; }
    if ($action !== '') { $where[] = 'action LIKE ?'; $bind[] = '%' . $action . '%'; }
    if ($search !== '') { $where[] = '(actor_name LIKE ? OR summary LIKE ? OR target_id LIKE ?)'; $like = '%' . $search . '%'; array_push($bind, $like, $like, $like); }
    $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmt = $db->prepare("SELECT * FROM audit_logs $sqlWhere ORDER BY id DESC LIMIT $limit");
    $stmt->execute($bind);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'actor_type' => $r['actor_type'], 'actor_id' => $r['actor_id'], 'actor_name' => $r['actor_name'],
            'action' => $r['action'], 'target_type' => $r['target_type'], 'target_id' => $r['target_id'],
            'summary' => $r['summary'], 'ip' => $r['ip'], 'user_agent' => $r['user_agent'], 'created_at' => $r['created_at'],
        ];
    }
    return $out;
}

function security_login_check(PDO $db, string $ip, string $username): array {
    try {
        $stmt = $db->prepare("SELECT * FROM login_attempts WHERE ip=? AND username=?");
        $stmt->execute([$ip, $username]);
        $row = $stmt->fetch();
        if ($row && !empty($row['blocked_until']) && strtotime((string)$row['blocked_until']) > time()) {
            return ['allowed' => false, 'retry_after' => strtotime((string)$row['blocked_until']) - time(), 'attempts' => (int)$row['attempts']];
        }
    } catch (Throwable $e) {}
    return ['allowed' => true, 'retry_after' => 0, 'attempts' => 0];
}

function security_login_record(PDO $db, string $ip, string $username, bool $success): void {
    try {
        if ($success) {
            $db->prepare("DELETE FROM login_attempts WHERE ip=? AND username=?")->execute([$ip, $username]);
            return;
        }
        $stmt = $db->prepare("SELECT * FROM login_attempts WHERE ip=? AND username=?");
        $stmt->execute([$ip, $username]);
        $row = $stmt->fetch();
        $attempts = ($row ? (int)$row['attempts'] : 0) + 1;
        $blockedUntil = null;
        if ($attempts >= 5) {
            $blockedUntil = date('Y-m-d H:i:s', time() + 600);
            $attempts = 0;
        }
        $now = date('Y-m-d H:i:s');
        $db->prepare("INSERT INTO login_attempts (ip, username, attempts, blocked_until, last_attempt_at) VALUES (?,?,?,?,?)
            ON CONFLICT(ip, username) DO UPDATE SET attempts=excluded.attempts, blocked_until=excluded.blocked_until, last_attempt_at=excluded.last_attempt_at")
            ->execute([$ip, $username, $attempts, $blockedUntil, $now]);
    } catch (Throwable $e) {}
}

<?php
/**
 * Outlook 邮箱助手 - 外部 API
 * 提供标准 RESTful API 供第三方系统调用
 *
 * 认证方式: Header X-API-Key 或 Query 参数 api_key
 * 响应格式: JSON { "code": 0, "message": "success", "data": {...} }
 *
 * 访问路径: /api/v1/...
 */

require __DIR__ . '/config.php';

// ==================== API 入口 ====================
$method = $_SERVER['REQUEST_METHOD'];
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');

api_handle_request($method, $uri);

// ==================== 请求分发 ====================
function api_handle_request(string $method, string $uri): void {
    global $db;
    $method = strtoupper($method);

    // 鉴权（api_enabled 总开关 + 多 API Key + IP 白名单）
    if (!api_verify_auth()) {
        api_response(401, '未授权访问，请检查 API Key');
    }

    // 速率限制
    if (!api_rate_check()) {
        api_response(429, '请求过于频繁，请稍后重试');
    }

    // 路由路径
    $prefix = '/api/v1';
    if (!str_starts_with($uri, $prefix)) {
        api_response(404, '接口不存在');
    }
    $path = rtrim(substr($uri, strlen($prefix)), '/') ?: '/';

    // 作用域校验
    $authKey = $GLOBALS['api_auth_key'] ?? null;
    $requiredScope = security_required_scope($method, $path);
    if ($requiredScope !== null && (!is_array($authKey) || !security_key_has_scope($authKey, $requiredScope))) {
        api_response(403, 'API Key 缺少权限: ' . $requiredScope);
    }

    // 审计日志（写操作与导出）
    if ($method !== 'GET' || str_starts_with($path, '/export')) {
        $summary = $method === 'GET' ? security_sanitize_data($_GET ?? []) : security_sanitize_data(api_raw_body());
        security_audit($db, 'api_key', (string)($authKey['id'] ?? ''), (string)($authKey['name'] ?? ''), $method . ' ' . $path, 'api', $path, $summary);
    }

    // 构建路由
    $routes = api_build_routes();
    $params = [];
    $handler = null;

    foreach ($routes as $definition => $h) {
        if (api_match_route($definition, $method, $path, $params)) {
            $handler = $h;
            break;
        }
    }

    if (!$handler) {
        api_response(404, '接口不存在');
    }

    try {
        $handler($db, $params, $_GET);
    } catch (Throwable $e) {
        api_response(500, '服务内部错误: ' . $e->getMessage());
    }
}

function api_build_routes(): array {
    return [
        'GET /'                                 => 'api_ping',
        'GET /ping'                             => 'api_ping',
        'GET /stats'                            => 'api_stats',
        'GET /accounts'                         => 'api_accounts_list',
        'POST /accounts'                        => 'api_accounts_create',
        'POST /accounts/import'                 => 'api_accounts_import',
        'POST /accounts/delete'                 => 'api_accounts_delete_batch',
        'POST /accounts/remark'                 => 'api_accounts_remark',
        'POST /accounts/check'                  => 'api_accounts_check',
        'POST /accounts/refresh-token'          => 'api_accounts_refresh_tokens',
        'GET /accounts/{id}'                    => 'api_accounts_get',
        'PUT /accounts/{id}'                    => 'api_account_update',
        'PATCH /accounts/{id}'                  => 'api_account_update',
        'DELETE /accounts/{id}'                 => 'api_account_delete',
        'GET /accounts/{id}/mails'              => 'api_accounts_mails',
        'GET /accounts/{id}/code'               => 'api_accounts_code',
        'GET /mails'                            => 'api_mails_batch',
        'GET /code'                             => 'api_code',
        'GET /export'                           => 'api_export',
        'GET /settings'                         => 'api_settings_get',
        'POST /settings'                        => 'api_settings_save',
        'PATCH /settings'                       => 'api_settings_save',
        'POST /groups/reclassify'               => 'api_groups_reclassify',
        'GET /scheduler/status'                 => 'api_scheduler_status',
        'POST /scheduler/run'                   => 'api_scheduler_run',
        'POST /jobs'                            => 'api_jobs_start',
        'GET /jobs'                             => 'api_jobs_list',
        'GET /jobs/{id}'                        => 'api_jobs_get',
        'POST /jobs/{id}/cancel'                => 'api_jobs_cancel',
        'GET /events'                           => 'api_events_list',
        'GET /events/{id}'                      => 'api_event_get',
        'GET /rules'                            => 'api_rules_list',
        'POST /rules'                           => 'api_rule_save',
        'PUT /rules/{id}'                       => 'api_rule_save',
        'PATCH /rules/{id}'                     => 'api_rule_save',
        'DELETE /rules/{id}'                    => 'api_rule_delete',
        'GET /webhooks'                         => 'api_webhooks_list',
        'POST /webhooks'                        => 'api_webhook_save',
        'PUT /webhooks/{id}'                    => 'api_webhook_save',
        'PATCH /webhooks/{id}'                  => 'api_webhook_save',
        'DELETE /webhooks/{id}'                 => 'api_webhook_delete',
        'POST /webhooks/{id}/test'              => 'api_webhook_test',
        'GET /webhook-deliveries'               => 'api_webhook_deliveries',
        'POST /webhook-deliveries/{id}/retry'   => 'api_webhook_delivery_retry',
        'POST /watch'                           => 'api_watch_create',
        'GET /watch/{id}'                       => 'api_watch_get',
        'POST /watch/{id}/cancel'               => 'api_watch_cancel',
        'GET /health/summary'                  => 'api_health_summary',
        'GET /health/errors'                   => 'api_health_errors',
        'GET /health/events'                   => 'api_health_events',
        'GET /stats/trends'                     => 'api_stats_trends',
        'POST /health/snapshot'                 => 'api_health_snapshot',
        'GET /backups'                          => 'api_backups_list',
        'POST /backups'                         => 'api_backup_create',
        'POST /backups/preflight'               => 'api_backup_preflight',
        'POST /backups/restore'                 => 'api_backup_restore',
        'GET /backups/{id}'                     => 'api_backup_get',
        'DELETE /backups/{id}'                  => 'api_backup_delete',
    ];
}

// ==================== 路由匹配 ====================
function api_match_route(string $definition, string $method, string $actualPath, array &$params): bool {
    $parts = explode(' ', $definition, 2);
    if (count($parts) !== 2) return false;
    [$defMethod, $defPath] = $parts;
    if (strcasecmp($defMethod, $method) !== 0) return false;

    $defParts = explode('/', trim($defPath, '/'));
    $actParts = explode('/', trim($actualPath, '/'));

    if (count($defParts) !== count($actParts)) return false;

    $tmp = [];
    for ($i = 0; $i < count($defParts); $i++) {
        $dp = $defParts[$i];
        $ap = $actParts[$i];

        if (str_starts_with($dp, '{') && str_ends_with($dp, '}')) {
            $tmp[trim($dp, '{}')] = $ap;
        } elseif (strcasecmp($dp, $ap) !== 0) {
            return false;
        }
    }
    $params = array_merge($params, $tmp);
    return true;
}

// ==================== 鉴权 ====================
function api_verify_auth(): bool {
    global $db;
    if (!setting_bool('api_enabled')) {
        return false;
    }

    $provided = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? '');
    if ($provided === '') return false;

    $row = security_find_api_key($db, (string)$provided);
    if (!$row) return false;

    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $whitelist = trim((string)($row['ip_whitelist'] ?? ''));
    if ($whitelist === '') $whitelist = trim((string)setting_get_fresh('api_allowed_ips', ''));
    if ($whitelist !== '' && !security_ip_allowed($clientIp, $whitelist)) return false;

    $GLOBALS['api_auth_key'] = $row;
    return true;
}

function api_check_ip(): bool {
    $whitelist = trim((string)setting_get_fresh('api_allowed_ips', ''));
    if ($whitelist === '') return true;

    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $allowed = array_map('trim', explode(',', $whitelist));

    foreach ($allowed as $entry) {
        if ($entry === '') continue;
        if (str_contains($entry, '/')) {
            if (api_ip_in_cidr($clientIp, $entry)) return true;
        } elseif ($entry === $clientIp) {
            return true;
        }
    }
    return false;
}

function api_ip_in_cidr(string $ip, string $cidr): bool {
    [$subnet, $bits] = explode('/', $cidr);
    $bits = (int)$bits;
    if ($bits < 0 || $bits > 128) return false;

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) &&
        filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        $mask = -1 << (32 - $bits);
        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) &&
        filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        $bytes = (int)($bits / 8);
        $remain = $bits % 8;

        for ($i = 0; $i < $bytes; $i++) {
            if ($ipBin[$i] !== $subnetBin[$i]) return false;
        }
        if ($remain > 0) {
            $mask = 0xff << (8 - $remain);
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subnetBin[$bytes]) & $mask)) return false;
        }
        return true;
    }
    return false;
}

// ==================== 速率限制 ====================
function api_rate_check(): bool {
    $key = $GLOBALS['api_auth_key'] ?? null;
    $limit = ($key && (int)($key['rate_limit'] ?? 0) > 0)
        ? (int)$key['rate_limit']
        : setting_int('api_rate_limit', 60);
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $identity = $key ? ('key:' . (int)$key['id'] . '|' . $clientIp) : $clientIp;

    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);

    $file = $dir . DIRECTORY_SEPARATOR . 'ratelimit_' . md5($identity) . '.json';
    $now = time();
    $window = 60;

    $fp = @fopen($file, 'c+');
    if (!$fp) return true;
    if (!@flock($fp, LOCK_EX)) {
        fclose($fp);
        return true;
    }
    $raw = stream_get_contents($fp);
    $data = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data) || ($data['reset'] ?? 0) <= $now) {
        $data = ['count' => 0, 'reset' => $now + $window];
    }
    $allowed = ($data['count'] ?? 0) < $limit;
    if ($allowed) $data['count'] = (int)($data['count'] ?? 0) + 1;
    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $allowed;
}

// ==================== 响应 ====================
function api_response(int $code, string $message, $data = null, int $httpStatus = 200): void {
    // 显式传入 HTTP 状态时使用；业务错误保持 JSON code 约定
    http_response_code($httpStatus);
    header('Content-Type: application/json; charset=utf-8');
    header('X-API-Version: 1.1');

    $result = [
        'code' => $code,
        'message' => $message,
    ];
    if ($data !== null) {
        $result['data'] = $data;
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function api_ok($data = null, string $message = 'success'): void {
    api_response(0, $message, $data);
}

// ==================== 请求辅助 ====================
function api_raw_body(): string {
    static $raw = null;
    if ($raw === null) {
        $raw = (string)file_get_contents('php://input');
    }
    return $raw;
}

function api_json_input(): array {
    $j = json_decode(api_raw_body(), true);
    return is_array($j) ? $j : [];
}

function api_bool_val($v, bool $default = false): bool {
    if ($v === null) return $default;
    if (is_bool($v)) return $v;
    if (is_int($v)) return $v !== 0;
    $s = strtolower(trim((string)$v));
    if (in_array($s, ['1', 'true', 'yes', 'on', 'y'], true)) return true;
    if (in_array($s, ['0', 'false', 'no', 'off', 'n', ''], true)) return false;
    return $default;
}

function api_code_opts_from(array $params): array {
    $opts = [];
    foreach (['min_len', 'max_len'] as $k) {
        if (isset($params[$k]) && $params[$k] !== '') {
            $opts[$k === 'min_len' ? 'min_len' : 'max_len'] = max(1, (int)$params[$k]);
        }
    }
    if (isset($params['keywords']) && $params['keywords'] !== '') {
        $kw = $params['keywords'];
        $opts['keywords'] = is_array($kw) ? $kw : preg_split('/[,，;|]+/u', (string)$kw);
    }
    if (isset($params['loose_6digit'])) $opts['loose_6digit'] = api_bool_val($params['loose_6digit']);
    if (isset($params['extract_links'])) $opts['extract_links'] = api_bool_val($params['extract_links']);
    return $opts;
}

function api_account_public(array $a): array {
    $mg = (string)($a['mail_group'] ?? '');
    if (!in_array($mg, account_group_values(), true)) {
        $mg = account_group_from_email((string)($a['email'] ?? ''));
    }
    return [
        'id' => (int)($a['id'] ?? 0),
        'email' => (string)($a['email'] ?? ''),
        'remark' => (string)($a['remark'] ?? ''),
        'status' => ($a['status'] ?? '') ?: 'unknown',
        'mail_group' => $mg,
        'has_password' => array_key_exists('password', $a) ? !empty($a['password']) : !empty($a['has_password']),
        'has_token' => array_key_exists('refresh_token', $a) ? !empty($a['refresh_token']) : !empty($a['has_token']),
        'last_check_at' => $a['last_check_at'] ?? null,
        'last_error' => $a['last_error'] ?? null,
        'consecutive_fail' => (int)($a['consecutive_fail'] ?? 0),
        'last_token_refresh_at' => $a['last_token_refresh_at'] ?? null,
        'created_at' => $a['created_at'] ?? null,
    ];
}

function api_settings_public(PDO $db): array {
    $all = settings_all($db);
    $out = [];
    $masked = [];
    foreach (settings_schema() as $key => $meta) {
        $v = (string)($all[$key] ?? '');
        if (($meta['type'] ?? '') === 'password') {
            if ($v !== '') {
                $out[$key] = '********';
                $masked[] = $key;
            } else {
                $out[$key] = '';
            }
        } else {
            $out[$key] = $v;
        }
    }
    return ['settings' => $out, 'groups' => settings_groups(), 'masked_fields' => $masked];
}

// ==================== GET /api/v1/ping ====================
function api_ping(PDO $db, array $params, array $query): void {
    $total = (int)$db->query("SELECT COUNT(*) FROM accounts")->fetchColumn();
    $live = (int)$db->query("SELECT COUNT(*) FROM accounts WHERE status='live'")->fetchColumn();
    $dead = (int)$db->query("SELECT COUNT(*) FROM accounts WHERE status='dead'")->fetchColumn();

    api_ok([
        'version' => APP_VERSION,
        'service' => 'Outlook Mail Helper API',
        'time' => date('Y-m-d H:i:s'),
        'uptime' => (time() - ($_SERVER['REQUEST_TIME'] ?? time())),
        'accounts' => ['total' => $total, 'live' => $live, 'dead' => $dead],
    ]);
}

// ==================== GET /api/v1/stats ====================
function api_stats(PDO $db, array $params, array $query): void {
    $row = $db->query("SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status='live' THEN 1 ELSE 0 END) AS live,
        SUM(CASE WHEN status='dead' THEN 1 ELSE 0 END) AS dead,
        SUM(CASE WHEN status NOT IN ('live','dead') OR status IS NULL THEN 1 ELSE 0 END) AS unknown,
        SUM(CASE WHEN mail_group='hotmail' THEN 1 ELSE 0 END) AS hotmail,
        SUM(CASE WHEN mail_group='outlook' THEN 1 ELSE 0 END) AS outlook,
        SUM(CASE WHEN mail_group='other' THEN 1 ELSE 0 END) AS other
    FROM accounts")->fetch();

    api_ok([
        'total' => (int)($row['total'] ?? 0),
        'live' => (int)($row['live'] ?? 0),
        'dead' => (int)($row['dead'] ?? 0),
        'unknown' => (int)($row['unknown'] ?? 0),
        'groups' => [
            'hotmail' => (int)($row['hotmail'] ?? 0),
            'outlook' => (int)($row['outlook'] ?? 0),
            'other' => (int)($row['other'] ?? 0),
        ],
    ]);
}

// ==================== GET /api/v1/accounts ====================
function api_accounts_list(PDO $db, array $params, array $query): void {
    $status = trim((string)($query['status'] ?? 'all'));
    $group = account_group_normalize($query['group'] ?? 'all');
    $search = trim((string)($query['search'] ?? ($query['q'] ?? '')));
    $page = max(1, (int)($query['page'] ?? 1));
    $pageSize = min(300, max(1, (int)($query['page_size'] ?? 50)));

    $clause = accounts_filter_clause(['status' => $status, 'group' => $group, 'q' => $search]);
    $sqlWhere = $clause['sql'];
    $bindParams = $clause['params'];

    $stCount = $db->prepare("SELECT COUNT(*) FROM accounts $sqlWhere");
    $stCount->execute($bindParams);
    $total = (int)$stCount->fetchColumn();

    $offset = ($page - 1) * $pageSize;
    $st = $db->prepare("SELECT id, email, remark, status, mail_group, last_check_at, last_error, created_at,
        consecutive_fail, last_token_refresh_at,
        CASE WHEN IFNULL(password,'') != '' THEN 1 ELSE 0 END AS has_password,
        CASE WHEN IFNULL(refresh_token,'') != '' THEN 1 ELSE 0 END AS has_token
      FROM accounts $sqlWhere
      ORDER BY id DESC
      LIMIT $pageSize OFFSET $offset");
    $st->execute($bindParams);
    $items = array_map('api_account_public', $st->fetchAll());

    api_ok([
        'page' => $page,
        'page_size' => $pageSize,
        'total' => $total,
        'items' => $items,
    ]);
}

// ==================== GET /api/v1/accounts/{id} ====================
function api_accounts_get(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();
    if (!$acc) api_response(404, '账号不存在');
    api_ok(api_account_public($acc));
}

// ==================== POST /api/v1/accounts ====================
function api_accounts_create(PDO $db, array $params, array $query): void {
    $data = array_merge($query, api_json_input());
    $raw = trim((string)($data['raw'] ?? ''));
    if ($raw !== '') {
        $parsed = parse_account_line($raw);
        if (!$parsed) api_response(400, 'raw 格式错误，需要: 邮箱----密码----ClientID----RefreshToken');
    } else {
        $email = trim((string)($data['email'] ?? ''));
        if ($email === '' || !str_contains($email, '@')) api_response(400, 'email 必填且格式有效');
        $parsed = [
            'email' => $email,
            'password' => (string)($data['password'] ?? ''),
            'client_id' => (string)($data['client_id'] ?? ''),
            'refresh_token' => (string)($data['refresh_token'] ?? ''),
            'remark' => (string)($data['remark'] ?? ''),
        ];
    }
    if (array_key_exists('remark', $data)) {
        $parsed['remark'] = trim((string)$data['remark']);
    }
    $mailGroup = account_group_from_email((string)$parsed['email']);
    $sel = $db->prepare("SELECT id FROM accounts WHERE email = ?");
    $sel->execute([$parsed['email']]);
    $old = $sel->fetch();
    if ($old) {
        $stmt = $db->prepare("UPDATE accounts SET password=?, client_id=?, refresh_token=?, remark=?, status='unknown', last_error=NULL, consecutive_fail=0, mail_group=? WHERE id=?");
        $stmt->execute([$parsed['password'], $parsed['client_id'], $parsed['refresh_token'], $parsed['remark'], $mailGroup, $old['id']]);
        api_ok(['id' => (int)$old['id'], 'updated' => true, 'mail_group' => $mailGroup]);
    }
    $stmt = $db->prepare("INSERT INTO accounts (email, password, client_id, refresh_token, remark, status, mail_group) VALUES (?,?,?,?,?, 'unknown', ?)");
    $stmt->execute([$parsed['email'], $parsed['password'], $parsed['client_id'], $parsed['refresh_token'], $parsed['remark'], $mailGroup]);
    api_ok(['id' => (int)$db->lastInsertId(), 'updated' => false, 'mail_group' => $mailGroup]);
}

// ==================== PUT/PATCH /api/v1/accounts/{id} ====================
function api_account_update(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();
    if (!$acc) api_response(404, '账号不存在');

    $data = array_merge($query, api_json_input());
    $updates = [];
    $binds = [];
    $credChanged = false;

    if (array_key_exists('email', $data)) {
        $email = trim((string)$data['email']);
        if ($email === '' || !str_contains($email, '@')) api_response(400, 'email 格式无效');
        $updates[] = "email=?";
        $binds[] = $email;
        $credChanged = true;
        if (!array_key_exists('mail_group', $data)) {
            $updates[] = "mail_group=?";
            $binds[] = account_group_from_email($email);
        }
    }
    foreach (['password', 'client_id', 'refresh_token', 'remark'] as $f) {
        if (array_key_exists($f, $data)) {
            $updates[] = "$f=?";
            $binds[] = (string)$data[$f];
            if ($f !== 'remark') $credChanged = true;
        }
    }
    if (array_key_exists('status', $data)) {
        $status = strtolower(trim((string)$data['status']));
        if (!in_array($status, ['live', 'dead', 'unknown'], true)) api_response(400, 'status 只能是 live/dead/unknown');
        $updates[] = "status=?";
        $binds[] = $status;
        $credChanged = true;
    }
    if (array_key_exists('mail_group', $data)) {
        $mg = strtolower(trim((string)$data['mail_group']));
        if (!in_array($mg, account_group_values(), true)) api_response(400, 'mail_group 只能是 hotmail/outlook/other');
        $updates[] = "mail_group=?";
        $binds[] = $mg;
    }
    if (!$updates) api_response(400, '没有需要更新的字段');
    if ($credChanged) $updates[] = "consecutive_fail=0";
    $binds[] = $id;
    $sql = "UPDATE accounts SET " . implode(', ', $updates) . " WHERE id=?";
    $db->prepare($sql)->execute($binds);

    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    api_ok(api_account_public($stmt->fetch() ?: []));
}

// ==================== DELETE /api/v1/accounts/{id} ====================
function api_account_delete(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("DELETE FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) api_response(404, '账号不存在');
    api_ok(['deleted' => 1, 'id' => $id]);
}

// ==================== POST /api/v1/accounts/delete ====================
function api_accounts_delete_batch(PDO $db, array $params, array $query): void {
    $data = array_merge($query, api_json_input());
    $scope = (string)($data['scope'] ?? 'selected');
    $group = account_group_normalize($data['group'] ?? 'all');
    $q = trim((string)($data['search'] ?? ($data['q'] ?? '')));
    $ids = $data['ids'] ?? [];
    if (is_string($ids)) $ids = json_decode($ids, true) ?: [];

    if (in_array($scope, ['all', 'live', 'dead', 'unknown'], true)) {
        $status = $scope === 'all' ? 'all' : $scope;
        $clause = accounts_filter_clause(['status' => $status, 'group' => $group, 'q' => $q]);
        $st = $db->prepare("DELETE FROM accounts {$clause['sql']}");
        $st->execute($clause['params']);
        api_ok(['deleted' => $st->rowCount(), 'scope' => $scope, 'group' => $group]);
    }
    if (!is_array($ids) || !$ids) api_response(400, '请提供 ids，或 scope=all/live/dead/unknown');
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $stmt = $db->prepare("DELETE FROM accounts WHERE id=?");
    $n = 0;
    foreach ($ids as $id) {
        $stmt->execute([$id]);
        $n += $stmt->rowCount();
    }
    api_ok(['deleted' => $n, 'scope' => 'selected']);
}

// ==================== POST /api/v1/accounts/import ====================
function api_accounts_import(PDO $db, array $params, array $query): void {
    $raw = api_raw_body();
    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    $input = array_merge($query, is_array($decoded) && !array_is_list($decoded) ? $decoded : []);
    $lineOffset = max(0, (int)($input['line_offset'] ?? 0));

    $items = null;
    if (is_array($decoded) && isset($decoded['accounts']) && is_array($decoded['accounts'])) {
        $items = $decoded['accounts'];
    } elseif (is_array($decoded) && array_is_list($decoded)) {
        $items = $decoded;
    } elseif (isset($input['text'])) {
        $lines = preg_split('/\r\n|\r|\n/', (string)$input['text']);
        while ($lines && trim((string)end($lines)) === '') array_pop($lines);
        $items = $lines;
    } elseif ($raw !== '' && !is_array($decoded)) {
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        while ($lines && trim((string)end($lines)) === '') array_pop($lines);
        $items = $lines;
    }
    if ($items === null) api_response(400, '请提供 text（按行文本）、accounts 数组，或直接 POST 文本行');

    if ($raw !== '' && strlen($raw) > 32 * 1024 * 1024) {
        api_response(400, '单次请求过大（>32MB），请分块导入');
    }
    try {
        $res = import_account_batch($db, $items, $lineOffset);
    } catch (Throwable $e) {
        api_response(500, '导入异常: ' . $e->getMessage());
    }
    api_ok($res);
}

// ==================== POST /api/v1/accounts/remark ====================
function api_accounts_remark(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    $ids = $input['ids'] ?? [];
    if (is_string($ids)) $ids = json_decode($ids, true) ?: [];
    $scope = (string)($input['scope'] ?? 'selected');
    $mode = (string)($input['mode'] ?? 'set');
    $remark = (string)($input['remark'] ?? '');
    if (!in_array($mode, ['set', 'append', 'clear'], true)) api_response(400, 'mode 只能是 set/append/clear');

    if (in_array($scope, ['all', 'live', 'dead', 'unknown'], true)) {
        $group = account_group_normalize($input['group'] ?? 'all');
        $status = $scope === 'all' ? 'all' : $scope;
        $clause = accounts_filter_clause(['status' => $status, 'group' => $group, 'q' => trim((string)($input['search'] ?? ''))]);
        $st = $db->prepare("SELECT id FROM accounts {$clause['sql']}");
        $st->execute($clause['params']);
        $ids = array_column($st->fetchAll(), 'id');
    }
    if (!is_array($ids) || !$ids) api_response(400, '未选择账号');
    $ids = array_values(array_unique(array_map('intval', $ids)));

    $n = 0;
    if ($mode === 'clear') {
        $stmt = $db->prepare("UPDATE accounts SET remark='' WHERE id=?");
        foreach ($ids as $id) { $stmt->execute([$id]); $n += $stmt->rowCount(); }
    } elseif ($mode === 'append') {
        $sel = $db->prepare("SELECT remark FROM accounts WHERE id=?");
        $upd = $db->prepare("UPDATE accounts SET remark=? WHERE id=?");
        foreach ($ids as $id) {
            $sel->execute([$id]);
            $old = (string)($sel->fetchColumn() ?: '');
            $next = trim($old === '' ? $remark : ($old . ' | ' . $remark));
            $upd->execute([$next, $id]);
            $n += $upd->rowCount();
        }
    } else {
        $stmt = $db->prepare("UPDATE accounts SET remark=? WHERE id=?");
        foreach ($ids as $id) { $stmt->execute([$remark, $id]); $n += $stmt->rowCount(); }
    }
    api_ok(['updated' => $n, 'mode' => $mode, 'scope' => $scope, 'count' => count($ids)]);
}

// ==================== POST /api/v1/accounts/check ====================
function api_accounts_check(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    $ids = $input['ids'] ?? [];
    if (is_string($ids)) $ids = json_decode($ids, true) ?: [];
    if (!is_array($ids)) $ids = [];
    $ids = array_values(array_unique(array_map('intval', $ids)));

    $maxBatch = setting_int('api_check_batch_max', 20);
    if (count($ids) > $maxBatch) api_response(400, "单次验活最多 {$maxBatch} 个账号，批量请使用 /api/v1/jobs");
    if (!$ids) api_response(400, '请提供 ids 数组');

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll();
    if (!$rows) api_response(404, '未找到匹配的账号');

    $byId = [];
    foreach ($rows as $r) $byId[(int)$r['id']] = $r;
    $ordered = [];
    foreach ($ids as $id) if (isset($byId[$id])) $ordered[] = $byId[$id];

    $opts = ['source' => 'api'];
    if (array_key_exists('imap_probe', $input)) $opts['force_imap'] = api_bool_val($input['imap_probe']);
    if (array_key_exists('update_token', $input)) $opts['force_update_token'] = api_bool_val($input['update_token']);
    $rawResults = check_accounts_parallel($db, $ordered, $opts);

    $results = [];
    $live = 0; $dead = 0; $unknown = 0;
    foreach ($rawResults as $r) {
        $st = $r['status'] ?? 'dead';
        if ($st === 'live') $live++;
        elseif ($st === 'unknown') $unknown++;
        else $dead++;
        $results[] = [
            'id' => $r['id'],
            'email' => $r['email'],
            'status' => $st,
            'error' => $r['error'] ?? null,
            'stage' => $r['stage'] ?? null,
        ];
    }
    api_ok([
        'total' => count($ordered),
        'live' => $live,
        'dead' => $dead,
        'unknown' => $unknown,
        'results' => $results,
    ]);
}

// ==================== POST /api/v1/accounts/refresh-token ====================
function api_accounts_refresh_tokens(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    $ids = $input['ids'] ?? [];
    if (is_string($ids)) $ids = json_decode($ids, true) ?: [];
    if (!is_array($ids)) $ids = [];

    if (!$ids) {
        $scope = strtolower(trim((string)($input['scope'] ?? '')));
        $status = strtolower(trim((string)($input['status'] ?? '')));
        $group = account_group_normalize($input['group'] ?? 'all');
        if ($scope !== 'all' && $status === '' && $group === 'all') {
            api_response(400, '请提供 ids，或提供 scope=all / status / group 过滤条件');
        }
        $clause = accounts_filter_clause([
            'status' => $scope === 'all' ? 'all' : ($status !== '' ? $status : 'all'),
            'group' => $group,
            'q' => trim((string)($input['search'] ?? ($input['q'] ?? ''))),
        ]);
        $st = $db->prepare("SELECT id FROM accounts {$clause['sql']} ORDER BY CASE WHEN last_token_refresh_at IS NULL OR last_token_refresh_at='' THEN 0 ELSE 1 END, last_token_refresh_at ASC, id ASC");
        $st->execute($clause['params']);
        $ids = array_column($st->fetchAll(), 'id');
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) api_response(400, '没有符合条件的账号');
    $maxBatch = setting_int('api_check_batch_max', 20);
    if (count($ids) > $maxBatch) api_response(400, "单次同步刷新最多 {$maxBatch} 个账号，批量请使用 /api/v1/jobs (mode=refresh)");

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll();
    if (!$rows) api_response(404, '未找到匹配的账号');
    $byId = [];
    foreach ($rows as $r) $byId[(int)$r['id']] = $r;
    $ordered = [];
    foreach ($ids as $id) if (isset($byId[$id])) $ordered[] = $byId[$id];

    $now = date('Y-m-d H:i:s');
    $success = 0; $fail = 0; $updated = 0; $results = [];
    foreach ($ordered as $acc) {
        $id = (int)$acc['id'];
        if (empty($acc['client_id']) || empty($acc['refresh_token'])) {
            $fail++;
            $results[] = ['id' => $id, 'email' => $acc['email'], 'ok' => false, 'error' => '缺少 client_id 或 refresh_token'];
            continue;
        }
        $tok = refresh_access_token((string)$acc['client_id'], (string)$acc['refresh_token']);
        if (!$tok['ok']) {
            $fail++;
            $db->prepare("UPDATE accounts SET last_token_refresh_at=? WHERE id=?")->execute([$now, $id]);
            health_record_event($db, $id, (string)$acc['email'], 'refresh', 'dead', (string)($tok['error'] ?? 'token 刷新失败'), 'api');
            $results[] = ['id' => $id, 'email' => $acc['email'], 'ok' => false, 'error' => $tok['error'] ?? 'token 刷新失败'];
            continue;
        }
        $success++;
        $newRt = (string)($tok['refresh_token'] ?? '');
        $didUpdate = false;
        if ($newRt !== '' && $newRt !== (string)$acc['refresh_token']) {
            $db->prepare("UPDATE accounts SET refresh_token=?, last_token_refresh_at=? WHERE id=?")->execute([$newRt, $now, $id]);
            $didUpdate = true;
            $updated++;
        } else {
            $db->prepare("UPDATE accounts SET last_token_refresh_at=? WHERE id=?")->execute([$now, $id]);
        }
        health_record_event($db, $id, (string)$acc['email'], 'refresh', 'live', null, 'api');
        $results[] = ['id' => $id, 'email' => $acc['email'], 'ok' => true, 'refresh_token_updated' => $didUpdate];
    }
    api_ok([
        'total' => count($ordered),
        'success' => $success,
        'failed' => $fail,
        'updated' => $updated,
        'results' => $results,
    ]);
}

// ==================== 邮件拉取辅助 ====================
function api_fetch_account_mails(PDO $db, array $acc, string $folder, int $limit, array $opts = []): array {
    $id = (int)$acc['id'];
    $email = (string)$acc['email'];
    $now = date('Y-m-d H:i:s');
    $includeBody = !empty($opts['include_body']);
    $keyword = trim((string)($opts['keyword'] ?? ''));
    $codeOpts = is_array($opts['code_opts'] ?? null) ? $opts['code_opts'] : [];

    $tok = refresh_access_token((string)$acc['client_id'], (string)$acc['refresh_token']);
    if (!$tok['ok']) {
        $db->prepare("UPDATE accounts SET status='dead', last_check_at=?, last_error=? WHERE id=?")
            ->execute([$now, $tok['error'] ?? 'token失效', $id]);
        return ['ok' => false, 'error' => "账号 {$email} Token 失效: " . ($tok['error'] ?? 'unknown')];
    }
    if (!empty($tok['refresh_token']) && $tok['refresh_token'] !== ($acc['refresh_token'] ?? '')) {
        $db->prepare("UPDATE accounts SET refresh_token=? WHERE id=?")->execute([$tok['refresh_token'], $id]);
    }
    $db->prepare("UPDATE accounts SET status='live', last_check_at=?, last_error=NULL, consecutive_fail=0, last_token_refresh_at=? WHERE id=?")
        ->execute([$now, $now, $id]);

    $folders = $folder === 'all' ? ['INBOX', 'Junk'] : [strcasecmp($folder, 'Junk') === 0 ? 'Junk' : 'INBOX'];
    $allMails = [];
    $lastError = '';

    foreach ($folders as $f) {
        $r = fetch_recent_mails($email, $tok['access_token'], $limit, $f);
        if (!$r['ok']) {
            $lastError = $r['error'] ?? '收件失败';
            continue;
        }
        if (empty($r['messages'])) continue;
        foreach ($r['messages'] as $m) {
            $subject = $m['subject'] ?? '';
            $from = $m['from'] ?? '';
            $body = $m['body'] ?? '';
            if ($keyword !== '') {
                $hay = $subject . "\n" . $from . "\n" . $body;
                if (mb_stripos($hay, $keyword) === false) continue;
            }
            $extracted = extract_codes($subject . "\n" . $body, $codeOpts);
            $mail = [
                'message_id' => $m['message_id'] ?? '',
                'subject' => $subject,
                'from' => $from,
                'date' => $m['date'] ?? '',
                'folder' => $f,
                'codes' => $extracted['codes'],
                'links' => $extracted['links'],
            ];
            if ($includeBody) $mail['body'] = $body;
            $allMails[] = $mail;
        }
    }
    if (!$allMails && $lastError !== '' && $folder !== 'all') {
        return ['ok' => false, 'error' => $lastError];
    }

    usort($allMails, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

    return [
        'ok' => true,
        'data' => [
            'email' => $email,
            'id' => $id,
            'mails' => $allMails,
            'mail_count' => count($allMails),
        ],
    ];
}

// ==================== GET /api/v1/accounts/{id}/mails ====================
function api_accounts_mails(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();
    if (!$acc) api_response(404, '账号不存在');
    if (($acc['status'] ?? '') !== 'live') api_response(400, '账号状态非 Live，请先验活');

    $folder = trim((string)($query['folder'] ?? 'all'));
    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));
    $opts = [
        'include_body' => api_bool_val($query['include_body'] ?? null, false),
        'keyword' => trim((string)($query['keyword'] ?? ($query['search'] ?? ''))),
        'code_opts' => api_code_opts_from($query),
    ];
    $res = api_fetch_account_mails($db, $acc, $folder, $limit, $opts);
    if (!$res['ok']) api_response(400, $res['error']);
    api_ok($res['data']);
}

// ==================== GET /api/v1/accounts/{id}/code ====================
function api_accounts_code(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $folder = trim((string)($query['folder'] ?? 'all'));
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();
    if (!$acc) api_response(404, '账号不存在');
    if (($acc['status'] ?? '') !== 'live' && !api_bool_val($query['force'] ?? null)) api_response(400, '账号状态非 Live，请先验活');

    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));
    $res = api_fetch_account_mails($db, $acc, $folder, $limit, [
        'include_body' => false,
        'keyword' => trim((string)($query['keyword'] ?? ($query['search'] ?? ''))),
        'code_opts' => api_code_opts_from($query),
    ]);
    if (!$res['ok']) api_response(400, $res['error']);

    $allCodes = [];
    $extractedFrom = [];
    foreach (($res['data']['mails'] ?? []) as $mail) {
        $codes = $mail['codes'] ?? [];
        if ($codes) {
            $allCodes = array_merge($allCodes, $codes);
            $extractedFrom[] = [
                'subject' => $mail['subject'] ?? '',
                'from' => $mail['from'] ?? '',
                'date' => $mail['date'] ?? '',
            ];
        }
    }
    $allCodes = array_values(array_unique($allCodes));

    api_ok([
        'email' => $res['data']['email'],
        'codes' => $allCodes,
        'codes_count' => count($allCodes),
        'extracted_from' => $extractedFrom,
        'mails_checked' => count($res['data']['mails'] ?? []),
    ]);
}

// ==================== GET /api/v1/code (批量取码) ====================
function api_code(PDO $db, array $params, array $query): void {
    $email = trim((string)($query['email'] ?? ''));
    $domain = trim((string)($query['domain'] ?? ''));
    $accountId = (int)($query['account_id'] ?? 0);
    $group = account_group_normalize($query['group'] ?? 'all');
    $folder = trim((string)($query['folder'] ?? 'all'));
    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));
    $maxAccounts = min(20, max(1, (int)($query['max_accounts'] ?? 5)));
    $codeOpts = api_code_opts_from($query);

    $conditions = ["status = 'live'"];
    $bind = [];
    if ($accountId > 0) {
        $conditions[] = "id = ?";
        $bind[] = $accountId;
    } elseif ($email !== '') {
        $conditions[] = "email = ?";
        $bind[] = $email;
    } elseif ($domain !== '') {
        $domain = ltrim($domain, '@');
        $conditions[] = "email LIKE ?";
        $bind[] = '%@' . $domain;
    } elseif ($group !== 'all') {
        $conditions[] = "mail_group = ?";
        $bind[] = $group;
    }

    $sqlWhere = ' WHERE ' . implode(' AND ', $conditions);
    $stmt = $db->prepare("SELECT * FROM accounts $sqlWhere ORDER BY last_check_at DESC LIMIT $maxAccounts");
    $stmt->execute($bind);
    $accounts = $stmt->fetchAll();

    if (!$accounts) {
        api_ok([
            'matched_accounts' => 0,
            'results' => [],
            'all_codes' => [],
            'message' => '未找到符合条件的 Live 账号',
        ]);
    }

    $results = [];
    $allCodes = [];
    foreach ($accounts as $acc) {
        $res = api_fetch_account_mails($db, $acc, $folder, $limit, [
            'include_body' => false,
            'keyword' => trim((string)($query['keyword'] ?? ($query['search'] ?? ''))),
            'code_opts' => $codeOpts,
        ]);
        if (!$res['ok']) {
            $results[] = ['email' => $acc['email'], 'codes' => [], 'mails_checked' => 0, 'error' => $res['error']];
            continue;
        }
        $codes = [];
        foreach (($res['data']['mails'] ?? []) as $mail) {
            if (!empty($mail['codes'])) $codes = array_merge($codes, $mail['codes']);
        }
        $codes = array_values(array_unique($codes));
        $results[] = [
            'email' => $res['data']['email'],
            'codes' => $codes,
            'mails_checked' => count($res['data']['mails'] ?? []),
        ];
        $allCodes = array_merge($allCodes, $codes);
    }
    $allCodes = array_values(array_unique($allCodes));

    api_ok([
        'matched_accounts' => count($accounts),
        'all_codes' => $allCodes,
        'results' => $results,
    ]);
}

// ==================== GET /api/v1/mails (批量取信) ====================
function api_mails_batch(PDO $db, array $params, array $query): void {
    $email = trim((string)($query['email'] ?? ''));
    $domain = trim((string)($query['domain'] ?? ''));
    $accountId = (int)($query['account_id'] ?? 0);
    $group = account_group_normalize($query['group'] ?? 'all');
    $folder = trim((string)($query['folder'] ?? 'all'));
    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));
    $maxAccounts = min(20, max(1, (int)($query['max_accounts'] ?? 5)));
    $opts = [
        'include_body' => api_bool_val($query['include_body'] ?? null, false),
        'keyword' => trim((string)($query['keyword'] ?? ($query['search'] ?? ''))),
        'code_opts' => api_code_opts_from($query),
    ];

    $conditions = ["status = 'live'"];
    $bind = [];
    if ($accountId > 0) {
        $conditions[] = "id = ?";
        $bind[] = $accountId;
    } elseif ($email !== '') {
        $conditions[] = "email = ?";
        $bind[] = $email;
    } elseif ($domain !== '') {
        $domain = ltrim($domain, '@');
        $conditions[] = "email LIKE ?";
        $bind[] = '%@' . $domain;
    } elseif ($group !== 'all') {
        $conditions[] = "mail_group = ?";
        $bind[] = $group;
    }

    $sqlWhere = ' WHERE ' . implode(' AND ', $conditions);
    $stmt = $db->prepare("SELECT * FROM accounts $sqlWhere ORDER BY last_check_at DESC LIMIT $maxAccounts");
    $stmt->execute($bind);
    $accounts = $stmt->fetchAll();
    if (!$accounts) {
        api_ok(['matched_accounts' => 0, 'results' => [], 'message' => '未找到符合条件的 Live 账号']);
    }

    $results = [];
    foreach ($accounts as $acc) {
        $res = api_fetch_account_mails($db, $acc, $folder, $limit, $opts);
        if (!$res['ok']) {
            $results[] = ['id' => (int)$acc['id'], 'email' => $acc['email'], 'mails' => [], 'mail_count' => 0, 'error' => $res['error']];
            continue;
        }
        $results[] = [
            'id' => $res['data']['id'],
            'email' => $res['data']['email'],
            'mails' => $res['data']['mails'],
            'mail_count' => $res['data']['mail_count'],
        ];
    }
    api_ok([
        'matched_accounts' => count($accounts),
        'results' => $results,
    ]);
}

// ==================== GET /api/v1/export ====================
function api_export(PDO $db, array $params, array $query): void {
    $type = strtolower(trim((string)($query['type'] ?? 'all')));
    if (!in_array($type, ['all', 'live', 'dead', 'unknown'], true)) api_response(400, 'type 只能是 all/live/dead/unknown');
    $group = account_group_normalize($query['group'] ?? 'all');
    $format = strtolower(trim((string)($query['format'] ?? 'txt')));
    if (!in_array($format, ['txt', 'json'], true)) api_response(400, 'format 只能是 txt/json');
    $q = trim((string)($query['search'] ?? ($query['q'] ?? '')));
    $clause = accounts_filter_clause(['status' => $type, 'group' => $group, 'q' => $q]);
    $st = $db->prepare("SELECT * FROM accounts {$clause['sql']} ORDER BY id");
    $st->execute($clause['params']);
    $rows = $st->fetchAll();

    if ($format === 'json') {
        $accounts = [];
        foreach ($rows as $r) {
            $accounts[] = [
                'id' => (int)$r['id'],
                'email' => $r['email'],
                'password' => $r['password'] ?? '',
                'client_id' => $r['client_id'] ?? '',
                'refresh_token' => $r['refresh_token'] ?? '',
                'remark' => $r['remark'] ?? '',
                'status' => $r['status'] ?? 'unknown',
                'mail_group' => $r['mail_group'] ?? 'other',
            ];
        }
        api_ok(['format' => 'json', 'count' => count($accounts), 'accounts' => $accounts]);
    }

    $delim = (string)setting_get_fresh('export_delimiter', '----');
    if ($delim === '') $delim = '----';
    $lines = [];
    foreach ($rows as $r) {
        $lines[] = implode($delim, [
            $r['email'],
            $r['password'] ?? '',
            $r['client_id'] ?? '',
            $r['refresh_token'] ?? '',
        ]);
    }
    api_ok([
        'format' => 'txt',
        'count' => count($lines),
        'content' => implode("\r\n", $lines),
    ]);
}

// ==================== GET /api/v1/settings & POST/PATCH ====================
function api_settings_get(PDO $db, array $params, array $query): void {
    api_ok(api_settings_public($db));
}

function api_settings_save(PDO $db, array $params, array $query): void {
    $input = api_json_input();
    if (!$input) $input = $_POST;
    if (!$input) api_response(400, '请提供要修改的设置 JSON');

    $schema = settings_schema();
    $unknown = [];
    $payload = [];
    foreach ($input as $key => $value) {
        if (!isset($schema[$key])) {
            $unknown[] = $key;
            continue;
        }
        if (($schema[$key]['type'] ?? '') === 'password' && $value === '********') {
            continue;
        }
        $payload[$key] = $value;
    }
    if ($unknown) api_response(400, '未知设置项: ' . implode(', ', $unknown));
    if (!$payload) api_response(400, '没有需要修改的设置');

    $result = settings_save($db, $payload);
    if (!$result['ok']) {
        api_response(400, '设置校验失败', ['errors' => $result['errors'] ?? []]);
    }
    api_ok([
        'saved' => array_keys($result['saved'] ?? []),
        'settings' => api_settings_public($db)['settings'],
    ]);
}

// ==================== POST /api/v1/groups/reclassify ====================
function api_groups_reclassify(PDO $db, array $params, array $query): void {
    try {
        $res = accounts_reclassify_mail_groups($db, 1000);
        api_ok(['updated' => $res['updated'], 'total' => $res['total']]);
    } catch (Throwable $e) {
        api_response(500, '重算分组失败: ' . $e->getMessage());
    }
}

// ==================== 定时任务状态 / 手动触发 ====================
function api_scheduler_status(PDO $db, array $params, array $query): void {
    api_ok(scheduler_get_status($db));
}

function api_scheduler_run(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    $task = (string)($input['task'] ?? '');
    if ($task === 'token_refresh') {
        $res = scheduler_token_refresh_run($db);
    } elseif ($task === 'auto_check') {
        $res = scheduler_auto_check_run($db);
    } elseif ($task === 'mail_watch') {
        $res = scheduler_mail_watch_run($db);
    } elseif ($task === 'health') {
        $res = health_snapshot_run($db);
    } elseif ($task === 'backup') {
        $res = backup_run_scheduled($db);
    } else {
        api_response(400, 'task 必须为 token_refresh、auto_check、mail_watch、health 或 backup');
    }
    if (empty($res['ok'])) api_response(409, (string)($res['error'] ?? '执行失败'), $res);
    api_ok($res);
}

// ==================== 后台任务接口 ====================
function api_jobs_start(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    $ids = $input['ids'] ?? null;
    if (is_string($ids)) $ids = json_decode($ids, true);
    $scope = (string)($input['scope'] ?? 'ids');
    $group = account_group_normalize($input['group'] ?? 'all');

    if (is_array($ids) && $ids) {
        $idList = array_map('intval', $ids);
    } else {
        $scope = strtolower(trim($scope));
        if ($scope === '' || $scope === 'ids') api_response(400, '请提供 ids 或 scope（all/live/dead/unknown）');
        $status = in_array($scope, ['live', 'dead', 'unknown'], true) ? $scope : 'all';
        $clause = accounts_filter_clause(['status' => $status, 'group' => $group, 'q' => trim((string)($input['search'] ?? ($input['q'] ?? '')))]);
        $st = $db->prepare("SELECT id FROM accounts {$clause['sql']} ORDER BY id ASC");
        $st->execute($clause['params']);
        $idList = array_map('intval', array_column($st->fetchAll(), 'id'));
    }
    if (!$idList) api_response(400, '没有符合条件的账号');

    $mode = (string)($input['mode'] ?? 'check');
    if (!in_array($mode, ['check', 'refresh'], true)) api_response(400, 'mode 只能是 check 或 refresh');
    $opts = [
        'concurrency' => isset($input['concurrency']) ? (int)$input['concurrency'] : setting_int('check_concurrency', 20),
        'mode' => $mode,
    ];
    if (array_key_exists('imap_probe', $input)) $opts['imap_probe'] = api_bool_val($input['imap_probe']);
    if (array_key_exists('update_token', $input)) $opts['update_token'] = api_bool_val($input['update_token']);
    if ($mode === 'refresh') {
        $opts['imap_probe'] = false;
        $opts['update_token'] = true;
    }
    $res = job_start_check($db, $idList, $opts);
    if (empty($res['ok'])) {
        api_response(409, (string)($res['error'] ?? '任务启动失败'), [
            'job' => $res['job'] ?? null,
        ]);
    }
    api_ok(['job_id' => $res['job_id'] ?? null, 'job' => $res['job'] ?? null]);
}

function api_jobs_list(PDO $db, array $params, array $query): void {
    $limit = max(1, min(50, (int)($query['limit'] ?? 15)));
    api_ok(['jobs' => job_list_recent($limit)]);
}

function api_jobs_get(PDO $db, array $params, array $query): void {
    $id = (string)($params['id'] ?? '');
    if ($id === 'active' || $id === 'current') {
        $active = job_find_active();
        api_ok(['job' => $active ? job_public_view($active) : null, 'active' => $active !== null]);
    }
    $job = job_read($id);
    if (!$job) api_response(404, '任务不存在');
    api_ok([
        'job' => job_public_view($job),
        'active' => in_array($job['status'] ?? '', ['queued', 'running', 'cancelling'], true),
    ]);
}

function api_jobs_cancel(PDO $db, array $params, array $query): void {
    $id = (string)($params['id'] ?? '');
    if ($id === 'active' || $id === 'current') {
        $active = job_find_active();
        $id = $active['id'] ?? '';
    }
    if ($id === '') api_response(404, '没有运行中的任务');
    $job = job_read($id);
    if (!$job) api_response(404, '任务不存在');
    $res = job_request_cancel($id);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '取消失败'));
    api_ok($res['job'] ?? null);
}

// ==================== 邮件自动化（v3.0.0） ====================
function api_events_list(PDO $db, array $params, array $query): void {
    $events = automation_list_events($db, [
        'after_id' => (int)($query['after_id'] ?? 0),
        'account_id' => (int)($query['account_id'] ?? 0),
        'email' => trim((string)($query['email'] ?? '')),
        'include_ignored' => api_bool_val($query['include_ignored'] ?? null, false),
        'limit' => (int)($query['limit'] ?? 50),
        'order' => (string)($query['order'] ?? ''),
    ]);
    $lastId = (int)($query['after_id'] ?? 0);
    foreach ($events as $ev) {
        if ((int)$ev['id'] > $lastId) $lastId = (int)$ev['id'];
    }
    api_ok(['events' => $events, 'count' => count($events), 'last_id' => $lastId]);
}

function api_event_get(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("SELECT * FROM mail_events WHERE id=?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) api_response(404, '事件不存在');
    api_ok(automation_event_public($row));
}

function api_rules_list(PDO $db, array $params, array $query): void {
    $rows = $db->query("SELECT * FROM mail_automation_rules ORDER BY priority ASC, id ASC")->fetchAll();
    api_ok(['rules' => $rows]);
}

function api_rule_save(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    if (!empty($params['id'])) $input['id'] = (int)$params['id'];
    $res = automation_save_rule($db, $input);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '保存失败'));
    api_ok($res['rule']);
}

function api_rule_delete(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("DELETE FROM mail_automation_rules WHERE id=?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) api_response(404, '规则不存在');
    api_ok(['deleted' => 1, 'id' => $id]);
}

function api_webhooks_list(PDO $db, array $params, array $query): void {
    $rows = $db->query("SELECT * FROM webhook_endpoints ORDER BY id ASC")->fetchAll();
    api_ok(['webhooks' => array_map(function ($r) { return automation_webhook_public($r, true); }, $rows)]);
}

function api_webhook_save(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    if (!empty($params['id'])) $input['id'] = (int)$params['id'];
    $res = automation_save_webhook($db, $input);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '保存失败'));
    api_ok($res['webhook']);
}

function api_webhook_delete(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $stmt = $db->prepare("DELETE FROM webhook_endpoints WHERE id=?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) api_response(404, 'Webhook 不存在');
    api_ok(['deleted' => 1, 'id' => $id]);
}

function api_webhook_test(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $res = automation_test_webhook($db, $id);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '测试失败'), $res);
    api_ok($res);
}

function api_webhook_deliveries(PDO $db, array $params, array $query): void {
    $limit = max(1, min(200, (int)($query['limit'] ?? 50)));
    $endpointId = (int)($query['endpoint_id'] ?? 0);
    if ($endpointId > 0) {
        $stmt = $db->prepare("SELECT * FROM webhook_deliveries WHERE endpoint_id=? ORDER BY id DESC LIMIT $limit");
        $stmt->execute([$endpointId]);
    } else {
        $stmt = $db->query("SELECT * FROM webhook_deliveries ORDER BY id DESC LIMIT $limit");
    }
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'endpoint_id' => (int)$r['endpoint_id'], 'event_id' => (int)$r['event_id'],
            'event_type' => $r['event_type'], 'status' => $r['status'], 'attempts' => (int)$r['attempts'],
            'http_code' => $r['http_code'] !== null ? (int)$r['http_code'] : null,
            'last_error' => $r['last_error'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
        ];
    }
    api_ok(['deliveries' => $out]);
}

function api_webhook_delivery_retry(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $res = automation_retry_delivery($db, $id);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '重试失败'), $res);
    api_ok($res);
}

function api_watch_create(PDO $db, array $params, array $query): void {
    $input = array_merge($query, api_json_input());
    $res = automation_create_watch($db, $input);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '创建失败'));
    api_ok($res['watch']);
}

function api_watch_get(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $res = automation_get_watch($db, $id);
    if (empty($res['ok'])) api_response(404, (string)($res['error'] ?? '取码会话不存在'));
    api_ok($res['watch']);
}

function api_watch_cancel(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $res = automation_cancel_watch($db, $id);
    if (empty($res['ok'])) api_response(404, (string)($res['error'] ?? '取码会话不存在'));
    api_ok($res['watch']);
}

// ==================== 健康度与趋势（v5.0.0） ====================
function api_health_summary(PDO $db, array $params, array $query): void {
    api_ok(health_summary($db));
}

function api_health_errors(PDO $db, array $params, array $query): void {
    $days = max(1, min(365, (int)($query['days'] ?? 7)));
    api_ok(health_error_summary($db, $days));
}

function api_health_events(PDO $db, array $params, array $query): void {
    $rows = health_recent_events($db, [
        'limit' => (int)($query['limit'] ?? 100),
        'account_id' => (int)($query['account_id'] ?? 0),
        'email' => trim((string)($query['email'] ?? '')),
        'event_type' => trim((string)($query['event_type'] ?? '')),
        'status' => trim((string)($query['status'] ?? '')),
        'days' => (int)($query['days'] ?? 0),
    ]);
    api_ok(['events' => $rows, 'count' => count($rows)]);
}

function api_stats_trends(PDO $db, array $params, array $query): void {
    $days = max(1, min(365, (int)($query['days'] ?? 30)));
    $series = health_daily_series($db, $days);
    api_ok(['days' => $days, 'series' => $series, 'count' => count($series)]);
}

function api_health_snapshot(PDO $db, array $params, array $query): void {
    $res = health_snapshot_run($db);
    if (empty($res['ok'])) api_response(409, (string)($res['error'] ?? '执行失败'), $res);
    api_ok($res);
}

// ==================== 备份与迁移（v6.0.0） ====================
function api_backups_list(PDO $db, array $params, array $query): void {
    api_ok(['snapshots' => backup_list($db), 'summary' => backup_runtime_summary($db)]);
}

function api_backup_get(PDO $db, array $params, array $query): void {
    $row = backup_snapshot_row($db, (int)($params['id'] ?? 0));
    if (!$row) api_response(404, '备份快照不存在');
    api_ok(['snapshot' => $row]);
}

function api_backup_create(PDO $db, array $params, array $query): void {
    $input = api_json_input();
    if (!$input) $input = $_POST;
    $pass = (string)($input['passphrase'] ?? '');
    if ($pass === '') $pass = (string)setting_get_fresh('backup_passphrase', '');
    $res = backup_create_snapshot($db, $pass, (string)($input['name'] ?? ''), 'api', [
        'upload' => api_bool_val($input['upload'] ?? null, false),
    ]);
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '创建备份失败'), $res);
    api_ok($res);
}

function api_backup_delete(PDO $db, array $params, array $query): void {
    $res = backup_delete_snapshot($db, (int)($params['id'] ?? 0));
    if (empty($res['ok'])) api_response(404, (string)($res['error'] ?? '删除失败'));
    api_ok($res);
}

function api_backup_preflight(PDO $db, array $params, array $query): void {
    $input = api_json_input();
    if (!$input) $input = $_POST;
    $pass = (string)($input['passphrase'] ?? '');
    if ($pass === '') $pass = (string)setting_get_fresh('backup_passphrase', '');
    $dec = backup_decode_input($db, $input, $pass);
    if (empty($dec['ok'])) api_response(400, (string)($dec['error'] ?? '解密失败'));
    api_ok([
        'source' => $dec['source'],
        'meta' => $dec['meta'],
        'manifest' => $dec['manifest'],
        'preflight' => backup_preflight_payload($db, $dec['payload']),
    ]);
}

function api_backup_restore(PDO $db, array $params, array $query): void {
    $input = api_json_input();
    if (!$input) $input = $_POST;
    if (!api_bool_val($input['confirm'] ?? null, false)) api_response(400, '需要确认恢复（confirm=true）');
    $pass = (string)($input['passphrase'] ?? '');
    if ($pass === '') $pass = (string)setting_get_fresh('backup_passphrase', '');
    $dec = backup_decode_input($db, $input, $pass);
    if (empty($dec['ok'])) api_response(400, (string)($dec['error'] ?? '解密失败'));
    $res = backup_restore_payload($db, $dec['payload'], $pass, [
        'delete_missing' => api_bool_val($input['delete_missing'] ?? null, false),
        'restore_settings' => api_bool_val($input['restore_settings'] ?? null, false),
        'restore_automation' => api_bool_val($input['restore_automation'] ?? null, false),
    ]);
    $res['source'] = $dec['source'];
    if (empty($res['ok'])) api_response(400, (string)($res['error'] ?? '恢复失败'), $res);
    api_ok($res);
}

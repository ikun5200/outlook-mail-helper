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

    // 鉴权
    if (!api_verify_auth()) {
        api_response(401, '未授权访问，请检查 API Key');
    }

    // 速率限制
    if (!api_rate_check()) {
        api_response(429, '请求过于频繁，请稍后重试');
    }

    // 路由匹配
    $prefix = '/api/v1';
    if (!str_starts_with($uri, $prefix)) {
        api_response(404, '接口不存在');
    }
    $path = substr($uri, strlen($prefix));
    $path = rtrim($path, '/') ?: '/';

    // 构建路由
    $routes = api_build_routes();
    $params = [];
    $handler = null;

    foreach ($routes as $pattern => $h) {
        if (api_match_route($method . ' ' . $pattern, $method . ' ' . $path, $params)) {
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
        '/'                                     => 'api_ping',
        '/ping'                                 => 'api_ping',
        '/stats'                                => 'api_stats',
        '/accounts'                             => 'api_accounts_list',
        '/accounts/{id}'                        => 'api_accounts_get',
        '/accounts/{id}/mails'                  => 'api_accounts_mails',
        '/accounts/{id}/code'                   => 'api_accounts_code',
        '/code'                                 => 'api_code',
        '/accounts/check'                       => 'api_accounts_check',
    ];
}

// ==================== 路由匹配 ====================
function api_match_route(string $definition, string $actual, array &$params): bool {
    $defParts = explode('/', trim($definition, '/'));
    $actParts = explode('/', trim($actual, '/'));

    if (count($defParts) !== count($actParts)) return false;

    for ($i = 0; $i < count($defParts); $i++) {
        $dp = $defParts[$i];
        $ap = $actParts[$i];

        if (str_starts_with($dp, '{') && str_ends_with($dp, '}')) {
            $params[trim($dp, '{}')] = $ap;
        } elseif (strcasecmp($dp, $ap) !== 0) {
            return false;
        }
    }
    return true;
}

// ==================== 鉴权 ====================
function api_verify_auth(): bool {
    if (!setting_bool('api_enabled')) {
        return false;
    }

    $apiKey = setting_get_fresh('api_key', '');
    if ($apiKey === '') {
        return false;
    }

    $provided = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? '');
    if ($provided === '') {
        return false;
    }

    if (!hash_equals($apiKey, (string)$provided)) {
        return false;
    }

    return api_check_ip();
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
    $limit = setting_int('api_rate_limit', 60);
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $key = 'ratelimit_' . md5($clientIp);

    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);

    $file = $dir . DIRECTORY_SEPARATOR . $key . '.json';
    $now = time();
    $window = 60;

    if (is_file($file)) {
        $data = json_decode((string)@file_get_contents($file), true);
        if (is_array($data) && ($data['reset'] ?? 0) > $now) {
            if (($data['count'] ?? 0) >= $limit) return false;
            $data['count']++;
        } else {
            $data = ['count' => 1, 'reset' => $now + $window];
        }
    } else {
        $data = ['count' => 1, 'reset' => $now + $window];
    }

    @file_put_contents($file, json_encode($data), LOCK_EX);
    return true;
}

// ==================== 响应 ====================
function api_response(int $code, string $message, $data = null, int $httpStatus = 200): void {
    http_response_code($httpStatus);
    header('Content-Type: application/json; charset=utf-8');
    header('X-API-Version: 1.0');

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

// ==================== GET /api/v1/ping ====================
function api_ping(PDO $db, array $params, array $query): void {
    $total = (int)$db->query("SELECT COUNT(*) FROM accounts")->fetchColumn();
    $live = (int)$db->query("SELECT COUNT(*) FROM accounts WHERE status='live'")->fetchColumn();
    $dead = (int)$db->query("SELECT COUNT(*) FROM accounts WHERE status='dead'")->fetchColumn();

    api_ok([
        'version' => '1.0.5',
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
    $search = trim((string)($query['search'] ?? ''));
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
        CASE WHEN IFNULL(password,'') != '' THEN 1 ELSE 0 END AS has_password,
        CASE WHEN IFNULL(refresh_token,'') != '' THEN 1 ELSE 0 END AS has_token
      FROM accounts $sqlWhere
      ORDER BY id DESC
      LIMIT $pageSize OFFSET $offset");
    $st->execute($bindParams);
    $items = $st->fetchAll();

    // 不暴露敏感字段
    $items = array_map(function ($a) {
        return [
            'id' => (int)$a['id'],
            'email' => $a['email'],
            'remark' => $a['remark'] ?? '',
            'status' => $a['status'] ?? 'unknown',
            'mail_group' => $a['mail_group'] ?? 'other',
            'has_password' => (int)($a['has_password'] ?? 0),
            'has_token' => (int)($a['has_token'] ?? 0),
            'last_check_at' => $a['last_check_at'],
            'last_error' => $a['last_error'],
            'created_at' => $a['created_at'],
        ];
    }, $items);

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
    $stmt = $db->prepare("SELECT id, email, remark, status, mail_group, last_check_at, last_error, created_at,
        CASE WHEN IFNULL(password,'') != '' THEN 1 ELSE 0 END AS has_password,
        CASE WHEN IFNULL(refresh_token,'') != '' THEN 1 ELSE 0 END AS has_token
      FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();

    if (!$acc) {
        api_response(404, '账号不存在');
    }

    api_ok([
        'id' => (int)$acc['id'],
        'email' => $acc['email'],
        'remark' => $acc['remark'] ?? '',
        'status' => $acc['status'] ?? 'unknown',
        'mail_group' => $acc['mail_group'] ?? 'other',
        'has_password' => (int)($acc['has_password'] ?? 0),
        'has_token' => (int)($acc['has_token'] ?? 0),
        'last_check_at' => $acc['last_check_at'],
        'last_error' => $acc['last_error'],
        'created_at' => $acc['created_at'],
    ]);
}

// ==================== GET /api/v1/accounts/{id}/mails ====================
function api_accounts_mails(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $folder = trim((string)($query['folder'] ?? 'all'));
    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));

    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();
    if (!$acc) api_response(404, '账号不存在');
    if (($acc['status'] ?? '') !== 'live') api_response(400, '账号状态非 Live，请先验活');

    $accData = api_refresh_and_get_mails($db, $acc, $folder, $limit);
    api_ok($accData);
}

// ==================== GET /api/v1/accounts/{id}/code ====================
function api_accounts_code(PDO $db, array $params, array $query): void {
    $id = (int)($params['id'] ?? 0);
    $folder = trim((string)($query['folder'] ?? 'all'));

    $stmt = $db->prepare("SELECT * FROM accounts WHERE id=?");
    $stmt->execute([$id]);
    $acc = $stmt->fetch();
    if (!$acc) api_response(404, '账号不存在');
    if (($acc['status'] ?? '') !== 'live') api_response(400, '账号状态非 Live，请先验活');

    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));
    $accData = api_refresh_and_get_mails($db, $acc, $folder, $limit);

    // 从所有邮件中提取验证码
    $allCodes = [];
    $extractedFrom = [];
    foreach (($accData['mails'] ?? []) as $mail) {
        $codes = extract_codes($mail['subject'] ?? '' . ' ' . ($mail['body'] ?? ''));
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
        'email' => $accData['email'],
        'codes' => $allCodes,
        'codes_count' => count($allCodes),
        'extracted_from' => $extractedFrom,
        'mails_checked' => count($accData['mails'] ?? []),
    ]);
}

// ==================== GET /api/v1/code (批量取码) ====================
function api_code(PDO $db, array $params, array $query): void {
    // 支持 email (精准匹配) 或 domain (域名模糊匹配) 或 account_id
    $email = trim((string)($query['email'] ?? ''));
    $domain = trim((string)($query['domain'] ?? ''));
    $accountId = (int)($query['account_id'] ?? 0);
    $group = account_group_normalize($query['group'] ?? 'all');
    $folder = trim((string)($query['folder'] ?? 'all'));
    $limit = min(setting_int('api_mail_limit_max', 30), max(1, (int)($query['limit'] ?? 20)));
    $maxAccounts = min(20, max(1, (int)($query['max_accounts'] ?? 5)));

    // 构建查询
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
        $accData = api_refresh_and_get_mails($db, $acc, $folder, $limit);

        $codes = [];
        foreach (($accData['mails'] ?? []) as $mail) {
            $subjCodes = extract_codes(($mail['subject'] ?? '') . ' ' . ($mail['body'] ?? ''));
            if ($subjCodes) {
                $codes = array_merge($codes, $subjCodes);
            }
        }
        $codes = array_values(array_unique($codes));

        $result = [
            'email' => $accData['email'],
            'codes' => $codes,
            'mails_checked' => count($accData['mails'] ?? []),
        ];
        $results[] = $result;
        $allCodes = array_merge($allCodes, $codes);
    }

    $allCodes = array_values(array_unique($allCodes));

    api_ok([
        'matched_accounts' => count($accounts),
        'all_codes' => $allCodes,
        'results' => $results,
    ]);
}

// ==================== POST /api/v1/accounts/check ====================
function api_accounts_check(PDO $db, array $params, array $query): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        api_response(405, '仅支持 POST 请求');
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $ids = $input['ids'] ?? [];
    if (!is_array($ids)) $ids = [];
    $ids = array_values(array_unique(array_map('intval', $ids)));

    $maxBatch = setting_int('api_check_batch_max', 20);
    if (count($ids) > $maxBatch) {
        api_response(400, "单次验活最多 {$maxBatch} 个账号");
    }
    if (!$ids) {
        api_response(400, '请提供 ids 数组');
    }

    // 查询账号
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll();

    if (!$rows) {
        api_response(404, '未找到匹配的账号');
    }

    // 逐个验活
    $results = [];
    $live = 0;
    $dead = 0;
    foreach ($rows as $acc) {
        $r = do_check_account($db, $acc);
        $results[] = [
            'id' => $r['id'],
            'email' => $r['email'],
            'status' => $r['status'],
            'error' => $r['error'] ?? null,
            'stage' => $r['stage'] ?? null,
        ];
        if ($r['status'] === 'live') $live++;
        else $dead++;
    }

    api_ok([
        'total' => count($rows),
        'live' => $live,
        'dead' => $dead,
        'results' => $results,
    ]);
}

// ==================== 公共辅助函数 ====================
function api_refresh_and_get_mails(PDO $db, array $acc, string $folder, int $limit): array {
    $email = (string)$acc['email'];

    $tok = refresh_access_token((string)$acc['client_id'], (string)$acc['refresh_token']);
    if (!$tok['ok']) {
        $db->prepare("UPDATE accounts SET status='dead', last_check_at=?, last_error=? WHERE id=?")
            ->execute([date('Y-m-d H:i:s'), $tok['error'] ?? 'token失效', (int)$acc['id']]);
        api_response(400, "账号 {$email} Token 失效: " . ($tok['error'] ?? 'unknown'));
    }

    if (!empty($tok['refresh_token']) && $tok['refresh_token'] !== ($acc['refresh_token'] ?? '')) {
        $db->prepare("UPDATE accounts SET refresh_token=? WHERE id=?")->execute([$tok['refresh_token'], (int)$acc['id']]);
    }

    $db->prepare("UPDATE accounts SET status='live', last_check_at=?, last_error=NULL WHERE id=?")
        ->execute([date('Y-m-d H:i:s'), (int)$acc['id']]);

    $folders = $folder === 'all' ? ['INBOX', 'Junk'] : [$folder === 'Junk' ? 'Junk' : 'INBOX'];
    $allMails = [];

    foreach ($folders as $f) {
        $r = fetch_recent_mails($email, $tok['access_token'], $limit, $f);
        if ($r['ok'] && !empty($r['messages'])) {
            foreach ($r['messages'] as $m) {
                $allMails[] = [
                    'message_id' => $m['message_id'] ?? '',
                    'subject' => $m['subject'] ?? '',
                    'from' => $m['from'] ?? '',
                    'date' => $m['date'] ?? '',
                    'folder' => $f,
                ];
            }
        }
    }

    usort($allMails, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

    return [
        'email' => $email,
        'id' => (int)$acc['id'],
        'mails' => $allMails,
        'mail_count' => count($allMails),
    ];
}

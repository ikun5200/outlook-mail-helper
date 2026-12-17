<?php
/**
 * 备份与迁移中心（v6.0.0）
 * - AES-256-GCM 加密快照（PBKDF2-SHA256 派生密钥，口令至少 8 位）
 * - 本地快照存放在 data/backups/*.omhbak，元数据记录在 backup_snapshots 表
 * - 恢复预检（added / updated / same / conflict / deleted）与事务恢复（恢复前自动快照）
 * - 定时快照、保留份数清理与可选 WebDAV 上传
 */

const BACKUP_FORMAT = 'omh-backup';
const BACKUP_FORMAT_VERSION = 1;
const BACKUP_AAD = 'omh-backup-v1';
const BACKUP_KDF_ITERATIONS = 120000;

function backup_dir(): string {
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    return $dir;
}

function backup_passphrase_error(string $passphrase): ?string {
    if (strlen($passphrase) < 8) return '备份口令至少 8 位';
    if (strlen($passphrase) > 256) return '备份口令过长';
    return null;
}

function backup_account_columns(): array {
    return [
        'email', 'password', 'client_id', 'refresh_token', 'client_secret', 'remark',
        'status', 'mail_group', 'last_check_at', 'last_error', 'consecutive_fail',
        'last_token_refresh_at', 'last_mail_watch_at', 'created_at',
    ];
}

function backup_internal_setting_key(string $key): bool {
    if (in_array($key, ['backup_last_run', 'backup_last_result', 'backup_passphrase'], true)) return true;
    return (bool)preg_match('/^(token_refresh_last_|auto_check_last_|mail_watch_last_|health_last_)/', $key);
}

function backup_collect_data(PDO $db): array {
    $cols = backup_account_columns();
    $accounts = [];
    foreach ($db->query("SELECT * FROM accounts ORDER BY id ASC")->fetchAll() as $r) {
        $row = [];
        foreach ($cols as $c) $row[$c] = $r[$c] ?? null;
        $accounts[] = $row;
    }

    $settings = [];
    foreach ($db->query("SELECT key, value FROM settings ORDER BY key ASC")->fetchAll() as $r) {
        $k = (string)$r['key'];
        if ($k === '' || backup_internal_setting_key($k)) continue;
        $settings[$k] = (string)($r['value'] ?? '');
    }

    $rules = $db->query("SELECT name, enabled, match_field, match_pattern, action, notify_tg, fire_webhook, priority, created_at, updated_at FROM mail_automation_rules ORDER BY id ASC")->fetchAll();
    $webhooks = $db->query("SELECT name, url, secret, enabled, created_at FROM webhook_endpoints ORDER BY id ASC")->fetchAll();

    return [
        'accounts' => $accounts,
        'settings' => $settings,
        'rules' => $rules,
        'webhooks' => $webhooks,
    ];
}

function backup_build_manifest(array $data): array {
    return [
        'accounts' => count($data['accounts'] ?? []),
        'settings' => count($data['settings'] ?? []),
        'rules' => count($data['rules'] ?? []),
        'webhooks' => count($data['webhooks'] ?? []),
    ];
}

function backup_encrypt_payload(array $payload, string $passphrase): array {
    $plain = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($plain === false) return ['ok' => false, 'error' => '备份数据序列化失败'];
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $passphrase, $salt, BACKUP_KDF_ITERATIONS, 32, true);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BACKUP_AAD, 16);
    if ($cipher === false) return ['ok' => false, 'error' => '备份加密失败'];
    return [
        'ok' => true,
        'encrypted' => true,
        'cipher' => 'aes-256-gcm',
        'kdf' => 'pbkdf2-sha256',
        'iterations' => BACKUP_KDF_ITERATIONS,
        'salt' => base64_encode($salt),
        'iv' => base64_encode($iv),
        'tag' => base64_encode($tag),
        'ciphertext' => base64_encode($cipher),
        'plain_sha256' => hash('sha256', $plain),
        'plain_size' => strlen($plain),
    ];
}

function backup_decrypt_envelope(array $env, string $passphrase): array {
    if (($env['format'] ?? '') !== BACKUP_FORMAT) return ['ok' => false, 'error' => '不是有效的备份文件'];
    if ((int)($env['version'] ?? 0) !== BACKUP_FORMAT_VERSION) return ['ok' => false, 'error' => '不支持的备份版本'];
    if (empty($env['encrypted'])) return ['ok' => false, 'error' => '仅支持加密备份文件'];
    foreach (['salt', 'iv', 'tag', 'ciphertext'] as $f) {
        if (empty($env[$f]) || !is_string($env[$f])) return ['ok' => false, 'error' => '备份文件缺少字段: ' . $f];
    }
    $salt = base64_decode((string)$env['salt'], true);
    $iv = base64_decode((string)$env['iv'], true);
    $tag = base64_decode((string)$env['tag'], true);
    $cipher = base64_decode((string)$env['ciphertext'], true);
    if ($salt === false || $iv === false || $tag === false || $cipher === false) {
        return ['ok' => false, 'error' => '备份文件编码损坏'];
    }
    $iterations = (int)($env['iterations'] ?? BACKUP_KDF_ITERATIONS);
    if ($iterations < 10000 || $iterations > 2000000) return ['ok' => false, 'error' => '备份文件迭代参数异常'];
    $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BACKUP_AAD);
    if ($plain === false) return ['ok' => false, 'error' => '解密失败：口令错误或文件已损坏'];
    if (!empty($env['plain_sha256']) && !hash_equals((string)$env['plain_sha256'], hash('sha256', $plain))) {
        return ['ok' => false, 'error' => '备份完整性校验失败'];
    }
    $payload = json_decode($plain, true);
    if (!is_array($payload)) return ['ok' => false, 'error' => '备份内容解析失败'];
    foreach (['accounts', 'settings', 'rules', 'webhooks'] as $k) {
        if (!isset($payload[$k]) || !is_array($payload[$k])) $payload[$k] = [];
    }
    return ['ok' => true, 'payload' => $payload, 'manifest' => backup_build_manifest($payload)];
}

function backup_normalize_row(array $r): array {
    $r['id'] = (int)($r['id'] ?? 0);
    $r['size'] = (int)($r['size'] ?? 0);
    $r['encrypted'] = !empty($r['encrypted']);
    $m = json_decode((string)($r['manifest'] ?? ''), true);
    $r['manifest'] = is_array($m) ? $m : [];
    $r['exists'] = is_file(backup_dir() . DIRECTORY_SEPARATOR . basename((string)($r['filename'] ?? '')));
    return $r;
}

function backup_snapshot_row(PDO $db, int $id): ?array {
    $stmt = $db->prepare("SELECT * FROM backup_snapshots WHERE id = ?");
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    return $r ? backup_normalize_row($r) : null;
}

function backup_list(PDO $db): array {
    $rows = $db->query("SELECT * FROM backup_snapshots ORDER BY id DESC")->fetchAll();
    return array_map('backup_normalize_row', $rows);
}

function backup_snapshot_path(array $row): string {
    return backup_dir() . DIRECTORY_SEPARATOR . basename((string)($row['filename'] ?? ''));
}

function backup_delete_snapshot(PDO $db, int $id): array {
    $row = backup_snapshot_row($db, $id);
    if (!$row) return ['ok' => false, 'error' => '备份快照不存在'];
    $path = backup_snapshot_path($row);
    if (is_file($path)) @unlink($path);
    $db->prepare("DELETE FROM backup_snapshots WHERE id = ?")->execute([$id]);
    return ['ok' => true, 'deleted_id' => $id];
}

function backup_prune(PDO $db): int {
    $keep = max(1, min(200, setting_int('backup_retention_count', 10)));
    $rows = $db->query("SELECT id, filename FROM backup_snapshots ORDER BY id DESC")->fetchAll();
    $removed = 0;
    foreach (array_slice($rows, $keep) as $r) {
        $path = backup_dir() . DIRECTORY_SEPARATOR . basename((string)$r['filename']);
        if (is_file($path)) @unlink($path);
        $db->prepare("DELETE FROM backup_snapshots WHERE id = ?")->execute([(int)$r['id']]);
        $removed++;
    }
    return $removed;
}

function backup_create_snapshot(PDO $db, string $passphrase, string $name = '', string $source = 'manual', array $opts = []): array {
    $err = backup_passphrase_error($passphrase);
    if ($err !== null) return ['ok' => false, 'error' => $err];
    $name = trim($name);
    if ($name === '') $name = '快照 ' . date('Y-m-d H:i:s');
    $name = mb_substr($name, 0, 120);

    $data = backup_collect_data($db);
    $enc = backup_encrypt_payload($data, $passphrase);
    if (empty($enc['ok'])) return $enc;
    $manifest = backup_build_manifest($data);
    $createdAt = date('Y-m-d H:i:s');
    $uid = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $filename = 'backup_' . $uid . '.omhbak';

    $envelope = array_merge([
        'format' => BACKUP_FORMAT,
        'version' => BACKUP_FORMAT_VERSION,
        'app_version' => APP_VERSION,
        'created_at' => $createdAt,
        'name' => $name,
    ], $enc, ['manifest' => $manifest]);
    $json = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) return ['ok' => false, 'error' => '备份文件生成失败'];

    $dir = backup_dir();
    $tmp = $dir . DIRECTORY_SEPARATOR . $filename . '.tmp';
    $final = $dir . DIRECTORY_SEPARATOR . $filename;
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return ['ok' => false, 'error' => '写入备份文件失败'];
    @chmod($tmp, 0640);
    if (!@rename($tmp, $final)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => '保存备份文件失败'];
    }
    $size = (int)@filesize($final);

    $stmt = $db->prepare("INSERT INTO backup_snapshots (filename, name, size, manifest, encrypted, source, created_at) VALUES (?,?,?,?,?,?,?)");
    $stmt->execute([$filename, $name, $size, json_encode($manifest, JSON_UNESCAPED_UNICODE), 1, $source, $createdAt]);
    $id = (int)$db->lastInsertId();
    $snapshot = backup_snapshot_row($db, $id);

    $pruned = empty($opts['skip_prune']) ? backup_prune($db) : 0;
    $webdav = null;
    $wantUpload = array_key_exists('upload', $opts) ? (bool)$opts['upload'] : false;
    if ($wantUpload && setting_bool('backup_webdav_enabled')) {
        $webdav = backup_webdav_upload($final, $filename);
    }

    $summary = "快照 #{$id} 生成成功：账号 {$manifest['accounts']} · 设置 {$manifest['settings']} · 规则 {$manifest['rules']} · Webhook {$manifest['webhooks']}";
    if ($pruned > 0) $summary .= " · 清理旧快照 {$pruned} 份";
    if ($webdav !== null) {
        $summary .= !empty($webdav['ok']) ? ' · WebDAV 已上传' : (' · WebDAV 上传失败：' . ($webdav['error'] ?? '未知'));
    }
    return ['ok' => true, 'snapshot' => $snapshot, 'pruned' => $pruned, 'webdav' => $webdav, 'summary' => $summary];
}

function backup_load_envelope_from_row(array $row): array {
    $path = backup_snapshot_path($row);
    if (!is_file($path)) return ['ok' => false, 'error' => '备份文件不存在（可能已被删除）'];
    $raw = @file_get_contents($path);
    if ($raw === false) return ['ok' => false, 'error' => '读取备份文件失败'];
    $env = json_decode($raw, true);
    if (!is_array($env)) return ['ok' => false, 'error' => '备份文件格式损坏'];
    return ['ok' => true, 'envelope' => $env];
}

function backup_decode_base64_content(string $b64): array {
    if (str_starts_with($b64, 'data:')) {
        $pos = strpos($b64, ',');
        if ($pos !== false) $b64 = substr($b64, $pos + 1);
    }
    if (strlen($b64) > 80 * 1024 * 1024) return ['ok' => false, 'error' => '上传文件过大'];
    $raw = base64_decode($b64, true);
    if ($raw === false) return ['ok' => false, 'error' => '上传内容不是有效的 Base64'];
    if (strlen($raw) > 60 * 1024 * 1024) return ['ok' => false, 'error' => '上传文件过大'];
    $env = json_decode($raw, true);
    if (!is_array($env)) return ['ok' => false, 'error' => '不是有效的备份文件（JSON 解析失败）'];
    return ['ok' => true, 'envelope' => $env];
}

/**
 * 预检：比较备份 payload 与当前账号库
 */
function backup_preflight_payload(PDO $db, array $payload): array {
    $cur = $db->query("SELECT * FROM accounts ORDER BY id ASC")->fetchAll();
    $curMap = [];
    foreach ($cur as $r) {
        $k = strtolower(trim((string)($r['email'] ?? '')));
        if ($k === '' || isset($curMap[$k])) continue;
        $curMap[$k] = $r;
    }
    $bakSeen = [];
    $added = [];
    $updated = [];
    $conflicts = [];
    $same = 0;
    $diffCols = ['password', 'client_id', 'refresh_token', 'client_secret', 'remark', 'status', 'mail_group'];

    foreach (($payload['accounts'] ?? []) as $a) {
        $email = trim((string)($a['email'] ?? ''));
        $k = strtolower($email);
        if ($k === '' || !str_contains($email, '@')) {
            $conflicts[] = ['email' => $email, 'reason' => '邮箱为空或格式无效'];
            continue;
        }
        if (isset($bakSeen[$k])) {
            $conflicts[] = ['email' => $email, 'reason' => '备份中该邮箱重复'];
            continue;
        }
        $bakSeen[$k] = true;
        if (!isset($curMap[$k])) {
            $added[] = $email;
            continue;
        }
        $c = $curMap[$k];
        $diff = [];
        foreach ($diffCols as $f) {
            $bv = (string)($a[$f] ?? '');
            $cv = (string)($c[$f] ?? '');
            if ($f === 'status') {
                if ($bv === '') $bv = 'unknown';
                if ($cv === '') $cv = 'unknown';
            }
            if ($bv !== $cv) $diff[] = $f;
        }
        if ($diff) $updated[] = ['email' => $email, 'fields' => $diff];
        else $same++;
    }

    $deleted = [];
    foreach ($curMap as $k => $r) {
        if (!isset($bakSeen[$k])) $deleted[] = (string)$r['email'];
    }

    return [
        'accounts_in_backup' => count($payload['accounts'] ?? []),
        'current_total' => count($cur),
        'added' => count($added),
        'updated' => count($updated),
        'same' => $same,
        'conflict' => count($conflicts),
        'deleted' => count($deleted),
        'samples' => [
            'added' => array_slice($added, 0, 50),
            'updated' => array_slice($updated, 0, 50),
            'conflict' => array_slice($conflicts, 0, 50),
            'deleted' => array_slice($deleted, 0, 50),
        ],
        'payload_manifest' => backup_build_manifest($payload),
    ];
}

/**
 * 恢复：先自动生成恢复前快照，再在事务中应用
 */
function backup_restore_payload(PDO $db, array $payload, string $passphrase, array $opts = []): array {
    $err = backup_passphrase_error($passphrase);
    if ($err !== null) return ['ok' => false, 'error' => $err];
    $preflight = backup_preflight_payload($db, $payload);
    $pre = backup_create_snapshot($db, $passphrase, '恢复前自动快照 ' . date('Y-m-d H:i:s'), 'pre-restore', []);
    if (empty($pre['ok'])) {
        return ['ok' => false, 'error' => '恢复前自动快照失败：' . ($pre['error'] ?? '未知'), 'preflight' => $preflight];
    }

    $deleteMissing = !empty($opts['delete_missing']);
    $restoreSettings = !empty($opts['restore_settings']);
    $restoreAutomation = !empty($opts['restore_automation']);

    $inserted = 0; $updatedCount = 0; $sameCount = 0; $skipped = 0; $deletedCount = 0;
    $settingsRestored = 0; $rulesRestored = 0; $webhooksRestored = 0;

    try {
        $db->beginTransaction();
        $curMap = [];
        $curByKey = [];
        foreach ($db->query("SELECT * FROM accounts ORDER BY id ASC")->fetchAll() as $r) {
            $k = strtolower(trim((string)($r['email'] ?? '')));
            if ($k === '' || isset($curMap[$k])) continue;
            $curMap[$k] = (int)$r['id'];
            $curByKey[$k] = $r;
        }
        $bakSeen = [];
        $ins = $db->prepare("INSERT INTO accounts (email, password, client_id, refresh_token, client_secret, remark, status, mail_group, last_check_at, last_error, consecutive_fail, last_token_refresh_at, last_mail_watch_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $upd = $db->prepare("UPDATE accounts SET password=?, client_id=?, refresh_token=?, client_secret=?, remark=?, status=?, mail_group=?, last_check_at=?, last_error=?, consecutive_fail=?, last_token_refresh_at=?, last_mail_watch_at=? WHERE id=?");

        foreach (($payload['accounts'] ?? []) as $a) {
            $email = trim((string)($a['email'] ?? ''));
            $k = strtolower($email);
            if ($k === '' || !str_contains($email, '@')) { $skipped++; continue; }
            if (isset($bakSeen[$k])) { $skipped++; continue; }
            $bakSeen[$k] = true;

            $status = (string)($a['status'] ?? 'unknown');
            if (!in_array($status, ['live', 'dead', 'unknown'], true)) $status = 'unknown';
            $group = strtolower(trim((string)($a['mail_group'] ?? 'other')));
            if (!in_array($group, account_group_values(), true)) $group = 'other';
            $nullable = function ($v) { $s = $v === null ? '' : trim((string)$v); return $s === '' ? null : $s; };

            $vals = [
                (string)($a['password'] ?? ''),
                (string)($a['client_id'] ?? ''),
                (string)($a['refresh_token'] ?? ''),
                (string)($a['client_secret'] ?? ''),
                (string)($a['remark'] ?? ''),
                $status,
                $group,
                $nullable($a['last_check_at'] ?? null),
                $nullable($a['last_error'] ?? null),
                (int)($a['consecutive_fail'] ?? 0),
                $nullable($a['last_token_refresh_at'] ?? null),
                $nullable($a['last_mail_watch_at'] ?? null),
            ];

            if (isset($curMap[$k])) {
                $changed = false;
                $c = $curByKey[$k] ?? [];
                foreach (['password', 'client_id', 'refresh_token', 'client_secret', 'remark', 'status', 'mail_group'] as $f) {
                    $bv = (string)($a[$f] ?? '');
                    $cv = (string)($c[$f] ?? '');
                    if ($f === 'status') {
                        if ($bv === '') $bv = 'unknown';
                        if ($cv === '') $cv = 'unknown';
                    }
                    if ($bv !== $cv) { $changed = true; break; }
                }
                $upd->execute(array_merge($vals, [$curMap[$k]]));
                if ($changed) $updatedCount++; else $sameCount++;
            } else {
                $created = trim((string)($a['created_at'] ?? ''));
                if ($created === '') $created = date('Y-m-d H:i:s');
                $ins->execute(array_merge([$email], $vals, [$created]));
                $curMap[$k] = (int)$db->lastInsertId();
                $inserted++;
            }
        }

        if ($deleteMissing) {
            $del = $db->prepare("DELETE FROM accounts WHERE id = ?");
            foreach ($curMap as $k => $id) {
                if (!isset($bakSeen[$k])) { $del->execute([$id]); $deletedCount++; }
            }
        }

        if ($restoreSettings) {
            $ups = $db->prepare("INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value=excluded.value");
            foreach (($payload['settings'] ?? []) as $key => $val) {
                $key = (string)$key;
                if ($key === '' || backup_internal_setting_key($key)) continue;
                $ups->execute([$key, (string)$val]);
                $settingsRestored++;
            }
        }

        if ($restoreAutomation) {
            if (isset($payload['rules']) && is_array($payload['rules'])) {
                $db->exec("DELETE FROM mail_automation_rules");
                $st = $db->prepare("INSERT INTO mail_automation_rules (name, enabled, match_field, match_pattern, action, notify_tg, fire_webhook, priority, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)");
                $now = date('Y-m-d H:i:s');
                foreach ($payload['rules'] as $r) {
                    $name = trim((string)($r['name'] ?? ''));
                    $pattern = (string)($r['match_pattern'] ?? '');
                    if ($name === '' || $pattern === '') continue;
                    $st->execute([
                        mb_substr($name, 0, 120),
                        !empty($r['enabled']) ? 1 : 0,
                        (string)($r['match_field'] ?? 'any'),
                        $pattern,
                        (string)($r['action'] ?? 'notify') === 'ignore' ? 'ignore' : 'notify',
                        !empty($r['notify_tg']) ? 1 : 0,
                        !empty($r['fire_webhook']) ? 1 : 0,
                        (int)($r['priority'] ?? 100),
                        (string)($r['created_at'] ?? $now) ?: $now,
                        (string)($r['updated_at'] ?? $now) ?: $now,
                    ]);
                    $rulesRestored++;
                }
            }
            if (isset($payload['webhooks']) && is_array($payload['webhooks'])) {
                $db->exec("DELETE FROM webhook_endpoints");
                $st = $db->prepare("INSERT INTO webhook_endpoints (name, url, secret, enabled, created_at) VALUES (?,?,?,?,?)");
                $now = date('Y-m-d H:i:s');
                foreach ($payload['webhooks'] as $w) {
                    $url = trim((string)($w['url'] ?? ''));
                    if ($url === '') continue;
                    $secret = (string)($w['secret'] ?? '');
                    if ($secret === '') $secret = bin2hex(random_bytes(16));
                    $st->execute([
                        mb_substr(trim((string)($w['name'] ?? 'Webhook')), 0, 120),
                        $url,
                        $secret,
                        !empty($w['enabled']) ? 1 : 0,
                        (string)($w['created_at'] ?? $now) ?: $now,
                    ]);
                    $webhooksRestored++;
                }
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return [
            'ok' => false,
            'error' => '恢复失败：' . $e->getMessage(),
            'pre_restore_snapshot' => $pre['snapshot'] ?? null,
            'preflight' => $preflight,
        ];
    }

    $summary = "恢复完成：新增 {$inserted} · 更新 {$updatedCount} · 相同 {$sameCount} · 跳过 {$skipped}"
        . ($deleteMissing ? " · 删除 {$deletedCount}" : '')
        . ($restoreSettings ? " · 设置 {$settingsRestored}" : '')
        . ($restoreAutomation ? " · 规则 {$rulesRestored} · Webhook {$webhooksRestored}" : '');
    return [
        'ok' => true,
        'summary' => $summary,
        'pre_restore_snapshot' => $pre['snapshot'] ?? null,
        'preflight' => $preflight,
        'applied' => [
            'inserted' => $inserted,
            'updated' => $updatedCount,
            'same' => $sameCount,
            'skipped' => $skipped,
            'deleted' => $deletedCount,
            'settings' => $settingsRestored,
            'rules' => $rulesRestored,
            'webhooks' => $webhooksRestored,
        ],
    ];
}

/**
 * WebDAV 上传（PUT），按需 MKCOL 目录
 */
function backup_webdav_upload(string $localPath, string $remoteName): array {
    $base = trim((string)setting_get_fresh('backup_webdav_url', ''));
    if ($base === '' || !preg_match('#^https?://#i', $base)) return ['ok' => false, 'error' => '未配置有效的 WebDAV 地址'];
    if (!is_file($localPath)) return ['ok' => false, 'error' => '本地快照文件不存在'];

    $path = trim((string)setting_get_fresh('backup_webdav_path', ''), '/');
    $segs = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg !== '') $segs[] = $seg;
    }
    $encodedPath = implode('/', array_map('rawurlencode', $segs));
    $user = trim((string)setting_get_fresh('backup_webdav_username', ''));
    $pass = (string)setting_get_fresh('backup_webdav_password', '');
    $authOpts = [];
    if ($user !== '') {
        $authOpts[CURLOPT_USERPWD] = $user . ':' . $pass;
        $authOpts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
    }

    if ($segs) {
        $cur = rtrim($base, '/');
        foreach ($segs as $seg) {
            $cur .= '/' . rawurlencode($seg);
            $ch = curl_init($cur);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'MKCOL',
                CURLOPT_RETURNTRANSFER => true,
            ] + $authOpts);
            curl_apply_defaults($ch);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_exec($ch);
            curl_close($ch);
        }
    }

    $target = rtrim($base, '/') . '/' . ($encodedPath !== '' ? $encodedPath . '/' : '') . rawurlencode($remoteName);
    $fh = @fopen($localPath, 'rb');
    if (!$fh) return ['ok' => false, 'error' => '打开本地快照文件失败'];
    $ch = curl_init($target);
    curl_setopt_array($ch, [
        CURLOPT_UPLOAD => true,
        CURLOPT_INFILE => $fh,
        CURLOPT_INFILESIZE => filesize($localPath),
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Expect:'],
    ] + $authOpts);
    curl_apply_defaults($ch);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fh);

    if ($body === false) return ['ok' => false, 'error' => 'CURL: ' . $err];
    if (in_array($code, [200, 201, 204], true)) return ['ok' => true, 'http_code' => $code, 'url' => $target];
    return ['ok' => false, 'error' => 'WebDAV HTTP ' . $code, 'http_code' => $code, 'url' => $target];
}

function backup_runtime_summary(PDO $db): array {
    $lastRun = (int)setting_get_fresh('backup_last_run', '0');
    return [
        'passphrase_set' => strlen((string)setting_get_fresh('backup_passphrase', '')) >= 8,
        'retention_count' => max(1, setting_int('backup_retention_count', 10)),
        'scheduler_enabled' => setting_bool('backup_snapshot_enabled'),
        'scheduler_interval_minutes' => max(1, setting_int('backup_snapshot_interval_minutes', 1440)),
        'webdav_enabled' => setting_bool('backup_webdav_enabled'),
        'webdav_url' => (string)setting_get_fresh('backup_webdav_url', ''),
        'webdav_path' => (string)setting_get_fresh('backup_webdav_path', ''),
        'last_run_ms' => $lastRun,
        'last_run_at' => $lastRun > 0 ? date('Y-m-d H:i:s', intdiv($lastRun, 1000)) : null,
        'last_result' => (string)setting_get_fresh('backup_last_result', ''),
        'snapshot_count' => (int)$db->query("SELECT COUNT(*) FROM backup_snapshots")->fetchColumn(),
    ];
}

function backup_resolve_input_envelope(PDO $db, array $input): array {
    if (!empty($input['content_base64']) && is_string($input['content_base64'])) {
        $d = backup_decode_base64_content($input['content_base64']);
        if (empty($d['ok'])) return $d;
        $fn = basename((string)($input['filename'] ?? 'backup.omhbak'));
        return ['ok' => true, 'envelope' => $d['envelope'], 'source' => 'upload:' . $fn];
    }
    if (!empty($input['id'])) {
        $row = backup_snapshot_row($db, (int)$input['id']);
        if (!$row) return ['ok' => false, 'error' => '备份快照不存在'];
        $d = backup_load_envelope_from_row($row);
        if (empty($d['ok'])) return $d;
        return ['ok' => true, 'envelope' => $d['envelope'], 'source' => 'snapshot#' . $row['id']];
    }
    return ['ok' => false, 'error' => '请提供快照 ID 或上传备份文件'];
}

function backup_decode_input(PDO $db, array $input, string $passphrase): array {
    $src = backup_resolve_input_envelope($db, $input);
    if (empty($src['ok'])) return $src;
    $dec = backup_decrypt_envelope($src['envelope'], $passphrase);
    if (empty($dec['ok'])) return ['ok' => false, 'error' => $dec['error'] ?? '解密失败'];
    $env = $src['envelope'];
    return [
        'ok' => true,
        'payload' => $dec['payload'],
        'manifest' => $dec['manifest'],
        'source' => $src['source'],
        'meta' => [
            'format' => (string)($env['format'] ?? ''),
            'version' => (int)($env['version'] ?? 0),
            'app_version' => (string)($env['app_version'] ?? ''),
            'created_at' => (string)($env['created_at'] ?? ''),
            'name' => (string)($env['name'] ?? ''),
        ],
    ];
}

function scheduler_backup_due(PDO $db): bool {
    return scheduler_task_due($db, 'backup_snapshot_enabled', 'backup_snapshot_interval_minutes', 'backup_last_run', 1440);
}

function backup_run_scheduled(PDO $db): array {
    if (job_find_active() !== null) {
        $summary = date('Y-m-d H:i:s') . ' 定时备份跳过：已有后台任务在运行';
        return ['ok' => false, 'summary' => $summary];
    }
    $pass = (string)setting_get_fresh('backup_passphrase', '');
    $res = backup_create_snapshot($db, $pass, '定时备份 ' . date('Y-m-d H:i:s'), 'scheduler', [
        'upload' => setting_bool('backup_webdav_enabled'),
    ]);
    if (!empty($res['ok'])) {
        $summary = date('Y-m-d H:i:s') . ' 定时备份：' . ($res['summary'] ?? '成功');
    } else {
        $summary = date('Y-m-d H:i:s') . ' 定时备份失败：' . ($res['error'] ?? '未知错误');
    }
    scheduler_internal_setting_set($db, 'backup_last_run', (string)scheduler_now_ms());
    scheduler_internal_setting_set($db, 'backup_last_result', $summary);
    $res['summary'] = $summary;
    return $res;
}

<?php
/**
 * 备份与迁移 CLI（v6.0.0）
 *
 * 用法：
 *   php cli/backup.php create [--name=名称] [--passphrase=口令] [--upload]
 *   php cli/backup.php list
 *   php cli/backup.php preflight <快照ID|文件路径> [--passphrase=口令]
 *   php cli/backup.php restore <快照ID|文件路径> [--passphrase=口令] [--replace] [--restore-settings] [--restore-automation] [--dry-run]
 *   php cli/backup.php delete <快照ID>
 *   php cli/backup.php prune
 *
 * 未传 --passphrase 时使用设置项 backup_passphrase。
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require dirname(__DIR__) . '/config.php';

function backup_cli_out($data, int $code = 0): void {
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    exit($code);
}

function backup_cli_load_envelope(PDO $db, string $target): array {
    if ($target === '') return ['ok' => false, 'error' => '缺少快照 ID 或文件路径'];
    if (ctype_digit($target)) {
        $row = backup_snapshot_row($db, (int)$target);
        if (!$row) return ['ok' => false, 'error' => '快照不存在'];
        return backup_load_envelope_from_row($row);
    }
    if (!is_file($target)) return ['ok' => false, 'error' => '文件不存在: ' . $target];
    $raw = @file_get_contents($target);
    if ($raw === false) return ['ok' => false, 'error' => '读取文件失败'];
    $env = json_decode($raw, true);
    if (!is_array($env)) return ['ok' => false, 'error' => '不是有效的备份文件'];
    return ['ok' => true, 'envelope' => $env, 'source' => 'file:' . $target];
}

$cmd = $argv[1] ?? 'help';
$opts = [];
$pos = [];
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, '--')) {
        $kv = explode('=', substr($a, 2), 2);
        $opts[$kv[0]] = $kv[1] ?? true;
    } else {
        $pos[] = $a;
    }
}

$pass = isset($opts['passphrase']) && is_string($opts['passphrase'])
    ? $opts['passphrase']
    : (string)setting_get_fresh('backup_passphrase', '');

if ($cmd === 'help' || $cmd === '-h' || $cmd === '--help') {
    backup_cli_out([
        'usage' => [
            'create [--name=名称] [--passphrase=口令] [--upload]',
            'list',
            'preflight <快照ID|文件路径> [--passphrase=口令]',
            'restore <快照ID|文件路径> [--passphrase=口令] [--replace] [--restore-settings] [--restore-automation] [--dry-run]',
            'delete <快照ID>',
            'prune',
        ],
    ]);
}

if ($cmd === 'list') {
    backup_cli_out(['ok' => true, 'snapshots' => backup_list($db), 'summary' => backup_runtime_summary($db)]);
}

if ($cmd === 'create') {
    $res = backup_create_snapshot($db, $pass, (string)($opts['name'] ?? ''), 'cli', [
        'upload' => !empty($opts['upload']),
    ]);
    backup_cli_out($res, !empty($res['ok']) ? 0 : 1);
}

if ($cmd === 'delete') {
    $res = backup_delete_snapshot($db, (int)($pos[0] ?? 0));
    backup_cli_out($res, !empty($res['ok']) ? 0 : 1);
}

if ($cmd === 'prune') {
    $n = backup_prune($db);
    backup_cli_out(['ok' => true, 'pruned' => $n]);
}

if ($cmd === 'preflight' || $cmd === 'restore') {
    $target = (string)($pos[0] ?? '');
    $load = backup_cli_load_envelope($db, $target);
    if (empty($load['ok'])) backup_cli_out($load, 1);
    $dec = backup_decrypt_envelope($load['envelope'], $pass);
    if (empty($dec['ok'])) backup_cli_out($dec, 1);
    $pre = backup_preflight_payload($db, $dec['payload']);

    if ($cmd === 'preflight' || !empty($opts['dry-run'])) {
        backup_cli_out([
            'ok' => true,
            'dry_run' => $cmd === 'restore',
            'source' => $load['source'] ?? ('snapshot#' . $target),
            'meta' => [
                'app_version' => (string)($load['envelope']['app_version'] ?? ''),
                'created_at' => (string)($load['envelope']['created_at'] ?? ''),
                'name' => (string)($load['envelope']['name'] ?? ''),
            ],
            'manifest' => $dec['manifest'],
            'preflight' => $pre,
        ]);
    }

    $res = backup_restore_payload($db, $dec['payload'], $pass, [
        'delete_missing' => !empty($opts['replace']),
        'restore_settings' => !empty($opts['restore-settings']),
        'restore_automation' => !empty($opts['restore-automation']),
    ]);
    backup_cli_out($res, !empty($res['ok']) ? 0 : 1);
}

backup_cli_out(['ok' => false, 'error' => '未知命令: ' . $cmd], 2);

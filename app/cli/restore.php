<?php
/**
 * 恢复 CLI 入口（等价于 php cli/backup.php restore ...）
 *
 * 用法：
 *   php cli/restore.php <快照ID|文件路径> [--passphrase=口令] [--replace] [--restore-settings] [--restore-automation] [--dry-run]
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

array_splice($argv, 1, 0, ['restore']);
require __DIR__ . '/backup.php';

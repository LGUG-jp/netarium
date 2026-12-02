<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/bootstrap.php';

use Netarium\Core\AuditLog;
use Netarium\Core\Config;
use Netarium\Services\Backup\RestoreWorkspace;

$workspace = null;
$operationGate = null;
try {
    $config = Config::create();
    $options = getopt('', ['storage-dir:'], $argumentEnd);
    $storageDir = $options['storage-dir'] ?? ($argc === 1 ? $config['storage_dir'] : null);
    if (!is_string($storageDir) || $argumentEnd !== $argc) {
        throw new RuntimeException('--storage-dir は絶対パスで1件指定してください。');
    }
    $windows = PHP_OS_FAMILY === 'Windows';
    $path = $windows ? str_replace('\\', '/', trim($storageDir)) : trim($storageDir);
    $prefix = $windows ? '~\A(?:[A-Za-z]:/|//[^./:?*<>|"]+[^/:?*<>|"]*/[^./:?*<>|"]+[^/:?*<>|"]*/)~' : '~\A/+~';
    if (!preg_match($prefix, $path, $match)) {
        throw new RuntimeException('--storage-dir はルート以外の絶対パスで指定してください。');
    }
    $segments = [];
    foreach (explode('/', substr($path, strlen($match[0]))) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..' || ($windows && preg_match('~[. ]\z|[:?*<>|"]~', $segment))) {
            throw new RuntimeException('--storage-dir にトラバーサルや無効なパス要素は指定できません。');
        }
        $segments[] = $segment;
    }
    if ($segments === []) {
        throw new RuntimeException('--storage-dir にルートディレクトリは指定できません。');
    }
    $storageDir = $match[0] . implode('/', $segments);
    $config['backup_restore_directory'] = $storageDir . '/temp/backup-restore';
    $config['operation_lock_file'] = $storageDir . '/temp/operation.lock';
    if (
        AuditLog::containsSymlinkInPath($config['backup_restore_directory'] . '/.workspace.lock') ||
        AuditLog::containsSymlinkInPath($config['operation_lock_file'])
    ) {
        throw new RuntimeException('復元作業領域やロックパスにリンクは指定できません。');
    }
    $operationGate = new \Netarium\Core\OperationGate((string)$config['operation_lock_file']);
    $operationGate->acquireShared();
    $workspace = new RestoreWorkspace($config);
    $result = $workspace->cleanupExpired();
    fwrite(STDOUT, sprintf("復元プレビュー整理: 回収%d件、残存%d件、%dバイト、削除失敗%d件\n", $result['removed'], $result['remaining'], $result['bytes'], $result['failed']));
    if ($result['failed'] !== 0) {
        fwrite(STDERR, "期限切れ領域を削除できません。保存先のACLとファイルの状態を確認してください。\n");
    }
    $exitCode = $result['failed'] === 0 ? 0 : 1;
} catch (Throwable $e) {
    fwrite(STDERR, '復元プレビューの整理に失敗しました: ' . $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    $workspace?->release();
    $operationGate?->release();
}
exit($exitCode);

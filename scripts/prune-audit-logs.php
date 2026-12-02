<?php
declare(strict_types=1);

/*
 * 停止期間中の期限超過分（90日超過）を整理する管理者用CLI。
 * 週次保守等で定期実行する。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/bootstrap.php';

use Netarium\Core\AuditLog;
use Netarium\Core\Config;

$options = getopt('', [
    'storage-dir:',
    'audit-log-dir:',
]);

$config = Config::create();

$validateDirectoryOption = static function (string $path, string $label): string {
    $trimmed = trim($path);
    $windows = PHP_OS_FAMILY === 'Windows';
    $slashPath = $windows ? str_replace('\\', '/', $trimmed) : $trimmed;
    if (preg_match('~(?:^|/)\.\.(?:/|$)~', $slashPath) === 1) {
        fwrite(STDERR, "{$label} に相対トラバーサル(..)は指定できません。\n");
        exit(1);
    }
    $unc = $windows && str_starts_with($slashPath, '//');
    $rootPath = rtrim(preg_replace('~(?:/\.)+(?=/|\z)~', '', $slashPath), '/');
    if (
        ($rootPath === '' && str_starts_with($slashPath, '/')) ||
        ($windows && preg_match('~\A[A-Za-z]:/~', $slashPath) === 1 && strlen($rootPath) === 2) ||
        ($unc && preg_match('~\A//[^/]+/[^/]+\z~', $rootPath) === 1)
    ) {
        fwrite(STDERR, "{$label} にルートディレクトリは指定できません。\n");
        exit(1);
    }
    $absolute = !$windows
        ? str_starts_with($slashPath, '/')
        : preg_match('~\A(?:[A-Za-z]:/|//[^/]+/[^/]+/)~', $slashPath) === 1;
    if (!$absolute) {
        fwrite(STDERR, "{$label} は絶対パスで指定してください。\n");
        exit(1);
    }
    if (AuditLog::containsSymlinkInPath($trimmed)) {
        fwrite(STDERR, "{$label} にシンボリックリンクは指定できません。\n");
        exit(1);
    }
    return $trimmed;
};

if (isset($options['audit-log-dir']) && is_string($options['audit-log-dir']) && trim($options['audit-log-dir']) !== '') {
    $config['audit_log_directory'] = $validateDirectoryOption($options['audit-log-dir'], '--audit-log-dir');
} elseif (isset($options['storage-dir']) && is_string($options['storage-dir']) && trim($options['storage-dir']) !== '') {
    $storageDir = rtrim($validateDirectoryOption($options['storage-dir'], '--storage-dir'), PHP_OS_FAMILY === 'Windows' ? '\\/' : '/');
    $config['audit_log_directory'] = $storageDir . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'audit';
    $config['operation_lock_file'] = $storageDir . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'operation.lock';
    if (
        AuditLog::containsSymlinkInPath((string)$config['audit_log_directory']) ||
        AuditLog::containsSymlinkInPath((string)$config['operation_lock_file'])
    ) {
        fwrite(STDERR, "--storage-dir 配下にシンボリックリンクが含まれています。\n");
        exit(1);
    }
}

$operationGate = null;
$exitCode = 0;
try {
    $operationGate = new \Netarium\Core\OperationGate((string)$config['operation_lock_file']);
    $operationGate->acquireShared();
    AuditLog::prune($config);
    fwrite(STDOUT, "監査ログの期限超過ファイルの整理が完了しました。\n");
} catch (Throwable $e) {
    fwrite(STDERR, '監査ログの整理に失敗しました: ' . $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    $operationGate?->release();
}
exit($exitCode);

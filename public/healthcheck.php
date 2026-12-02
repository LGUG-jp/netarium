<?php
declare(strict_types=1);

ini_set('display_errors', '0');

try {
    require_once dirname(__DIR__) . '/bootstrap.php';
    $config = \Netarium\Core\Config::create();
    $storageDir = (string)$config['storage_dir'];
    $dbDir = dirname(APP_DB_FILE);

    if (!is_dir($storageDir) || !is_writable($storageDir) || !is_dir($dbDir) || !is_writable($dbDir)) {
        throw new \RuntimeException('Storage unavailable');
    }

    if (is_file(APP_DB_FILE)) {
        $db = new \PDO('sqlite:' . APP_DB_FILE, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $db->exec('PRAGMA busy_timeout = 1000');
        $db->exec('PRAGMA query_only = ON');
        $schemaVersion = (int)$db->query('PRAGMA user_version')->fetchColumn();
        if ($schemaVersion !== APP_DATABASE_SCHEMA_VERSION) {
            throw new \RuntimeException('Unexpected schema version');
        }
    }

    $status = 'ok';
} catch (\Throwable) {
    http_response_code(503);
    $status = 'unavailable';
}

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
echo json_encode(['status' => $status], JSON_UNESCAPED_SLASHES);

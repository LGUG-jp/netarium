<?php
declare(strict_types=1);

namespace Netarium\Services\Backup;

use DateTimeImmutable;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use ZipArchive;
use Netarium\Core\ApiException;
use Netarium\Core\Database;
use Netarium\Core\Request;
use Netarium\Core\ResourceId;
use Netarium\Repositories\AppMetaRepository;
use Netarium\Services\FloorPlan\FloorPlanService;
use Netarium\Services\Storage\CapacityService;
use Netarium\Services\Quality\QualityNotApplicable;
use Netarium\Services\Topology\DeviceFields;
use Netarium\Services\Topology\LinkRoute;
use Netarium\Services\Topology\CanvasNote;
use Netarium\Services\Topology\LinkSystemService;
use Netarium\Services\Topology\ChangeHistoryService;
use Netarium\Services\Topology\DeviceConfigService;
use Netarium\Services\Topology\BuildingHierarchyService;
use Netarium\Services\Topology\LegacyLinkMigration;
use Netarium\Services\Topology\ConnectionSaveService;


class BackupService
{
    private const QUALITY_NOT_APPLICABLE_QUERY = 'SELECT device_id, link_id, field FROM quality_not_applicable
        ORDER BY device_id, link_id, field';

    private PDO $db;
    private AppMetaRepository $appMetaRepo;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->appMetaRepo = new AppMetaRepository($db);
    }

    public function prepareBackupExportRoot(string $directory): string
    {
        if (!is_dir($directory)) {
            if (!@mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new ApiException('バックアップ一時保存先を作成できません', 500);
            }
        }

        if (!is_writable($directory)) {
            throw new ApiException('バックアップ一時保存先へ書き込めません', 500);
        }

        return $directory;
    }

    public function createBackupWorkDirectory(string $rootDirectory): string
    {
        $name = 'export-' . date('Ymd-His') . '-' . bin2hex(random_bytes(8));
        $directory = $rootDirectory . DIRECTORY_SEPARATOR . $name;

        if (!mkdir($directory, 0700, true)) {
            throw new ApiException('バックアップ作業領域を作成できません', 500);
        }

        return $directory;
    }

    public function removeDirectoryTree(string $directory): void
    {
        if ($directory === '' || !is_dir($directory)) {
            return;
        }

        $items = scandir($directory);

        if ($items === false) {
            error_log('[Backup Export] Failed to scan: ' . $directory);
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;

            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectoryTree($path);
            } else {
                if (!@unlink($path)) {
                    error_log('[Backup Export] Failed to delete file: ' . $path);
                }
            }
        }

        if (!@rmdir($directory)) {
            error_log('[Backup Export] Failed to delete directory: ' . $directory);
        }
    }

    public function writeBackupJsonFile(string $path, array $data): void
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_PRETTY_PRINT |
            JSON_THROW_ON_ERROR
        );

        if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('バックアップJSONを書き込めません');
        }
    }

    public function createBackupFileEntry(string $absolutePath, string $archivePath): array
    {
        $size = filesize($absolutePath);

        if ($size === false) {
            throw new RuntimeException('バックアップファイルのサイズを取得できません');
        }

        $hash = hash_file('sha256', $absolutePath);

        if ($hash === false) {
            throw new RuntimeException('バックアップファイルのハッシュを計算できません');
        }

        return [
            'path' => str_replace('\\', '/', $archivePath),
            'size' => $size,
            'sha256' => $hash,
        ];
    }

    private function getImageStorageUsage(array $config): array
    {
        $usage = $this->db->query("
            SELECT COUNT(*) AS files, COALESCE(SUM(MAX(0, file_size)), 0) AS bytes
            FROM (
                SELECT file_size FROM view_floor_plans
                UNION ALL
                SELECT file_size FROM device_images
            )
        ")->fetch(PDO::FETCH_ASSOC);

        return CapacityService::imageUsage(
            (int)$usage['files'],
            (int)$usage['bytes'],
            $config
        );
    }

    public function estimateBackupSource(array $config): array
    {
        $tables = $this->fetchBackupTables();
        $bytes = strlen(json_encode($this->dataDocument($tables), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $reserve = CapacityService::BYTES_PER_MIB;
        $this->assertBackupExportUsage($bytes + $reserve, 0, $config);
        return [
            'data_bytes' => $bytes,
            'file_count' => 2,
            'uncompressed_bytes' => $bytes + $reserve,
            'work_bytes' => $bytes + $reserve,
            'tables' => $tables,
        ];
    }

    private function dataDocument(array $tables): array
    {
        return [
            'format' => 'netarium-config-data',
            'version' => 1,
            'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'tables' => $tables,
        ];
    }


    public function fetchBackupTables(int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): array
    {
        $views = $this->db->query("
            SELECT
                id,
                resource_revision,
                name,
                facility,
                floor,
                view_type,
                sort_order,
                memo" . ($schemaVersion >= 24 ? ', floor_id' : '') . ($schemaVersion >= 27 ? ', show_connections' : '') . "
            FROM views
            ORDER BY sort_order, id
        ")->fetchAll();

        $devices = $this->db->query("
            SELECT
                id,
                resource_revision,
                name,
                type,
                ip,
                x,
                y,
                facility,
                floor,
                location,
                manufacturer,
                model,
                asset_number,
                serial_number,
                mac_address,
                memo,
                management_scheme,
                management_port,
                department,
                maintenance_vendor,
                install_date,
                maintenance_expiry" . ($schemaVersion >= 18 ? ', ip_segment_id' : '') . ($schemaVersion >= 25 ? ', floor_id' : '') . "
            FROM devices
            ORDER BY id
        ")->fetchAll();

        $monitorStatuses = $this->db->query("
            SELECT
                device_id,
                status,
                last_checked_at,
                last_response_ms,
                last_error
            FROM device_monitor_status
            ORDER BY device_id
        ")->fetchAll();

        $placements = $this->db->query("
            SELECT
                id,
                device_id,
                view_id,
                x,
                y
            FROM device_placements
            ORDER BY id
        ")->fetchAll();

        if ($schemaVersion >= 27) {
            $links = $this->db->query('SELECT * FROM links ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $links = $this->db->query('SELECT id, view_id, from_id, to_id, system_id, label, from_port, to_port,
                vlan, memo, route_mode, manual_route FROM links ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($links as &$link) {
                $link['manual_route'] = Request::decodeJson($link['manual_route']);
                $link = array_replace($link, LinkRoute::normalize($link));
            }
            unset($link);
        }

        $floorPlans = $this->db->query("
            SELECT
                view_id,
                stored_name,
                original_name,
                mime_type,
                file_size,
                sha256,
                image_width,
                image_height,
                x,
                y,
                scale,
                opacity" . ($schemaVersion >= 23 ? ', rotation' : '') . ",
                is_visible,
                revision,
                created_at,
                updated_at
            FROM view_floor_plans
            ORDER BY view_id
        ")->fetchAll();

        $deviceImages = $this->db->query("
            SELECT
                id,
                device_id,
                stored_name,
                mime_type,
                file_size,
                sha256,
                image_width,
                image_height,
                caption,
                sort_order,
                created_at,
                updated_at
            FROM device_images
            ORDER BY device_id, sort_order, id
        ")->fetchAll();

        $metaStmt = $this->db->query("
            SELECT
                meta_key,
                meta_value
            FROM app_meta
            WHERE meta_key IN (
                'data_revision',
                'monitor_revision',
                'last_saved_at',
                'last_monitored_at'
            )
            ORDER BY meta_key
        ");

        $appMeta = $metaStmt->fetchAll();
        $changeHistory = [];
        if ($schemaVersion >= 19) {
            // Export the retention window without modifying the source DB.
            $historyStmt = $this->db->prepare(
                'SELECT id, event_id, request_id, occurred_at, actor_user_id, actor_name, target_type, target_id, target_name, operation, summary, changes_json FROM change_history WHERE occurred_at >= :cutoff ORDER BY id'
            );
            $historyStmt->execute([':cutoff' => ChangeHistoryService::cutoffUtc()]);
            $changeHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return [
            'views' => $views,
            'devices' => $devices,
            'device_monitor_status' => $monitorStatuses,
            'device_placements' => $placements,
            'links' => $links,
            'link_systems' => $this->db->query('SELECT id, name, color_key, resource_revision FROM link_systems ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'canvas_notes' => $this->db->query('SELECT ' . implode(', ', CanvasNote::COLUMNS) . ' FROM canvas_notes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'view_floor_plans' => $floorPlans,
            'device_images' => $deviceImages,
            'app_meta' => $appMeta,
            ...($schemaVersion >= 12 ? [
                'rack_settings' => $this->db->query('SELECT view_id, total_u, location FROM rack_settings ORDER BY view_id')->fetchAll(PDO::FETCH_ASSOC),
                'rack_mounts' => $this->db->query('SELECT device_id, view_id, face, start_u, height_u, width_slot'
                    . ($schemaVersion >= 14 ? ', depth' : '') . ' FROM rack_mounts ORDER BY device_id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 15 ? [
                'rack_shelves' => $this->db->query('SELECT * FROM rack_shelves ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
                'rack_shelf_devices' => $this->db->query('SELECT * FROM rack_shelf_devices ORDER BY device_id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 16 ? [
                'floor_rack_placements' => $this->db->query('SELECT * FROM floor_rack_placements ORDER BY rack_view_id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 17 ? [
                'device_ip_addresses' => $this->db->query('SELECT id, device_id, ip, label, sort_order'
                    . ($schemaVersion >= 18 ? ', segment_id' : '') . ' FROM device_ip_addresses ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 18 ? [
                'address_spaces' => $this->db->query('SELECT id, name, memo' . ($schemaVersion >= 21 ? ', ping_reachability' : '') . ' FROM address_spaces ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
                'ip_segments' => $this->db->query('SELECT id, address_space_id, cidr, name, purpose, facility, vlan_id, memo FROM ip_segments ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 19 ? [
                'change_history' => $changeHistory,
            ] : []),
            ...($schemaVersion >= 20 ? [
                'device_config_states' => $this->db->query('SELECT device_id, revision, next_generation FROM device_config_states ORDER BY device_id')->fetchAll(PDO::FETCH_ASSOC),
                // Web構成情報ZIPは各機器の直近1世代のみ。採番状態は空履歴の機器も含めて保持する。
                'device_configs' => $this->db->query('SELECT id, device_id, generation, content, created_at, actor_user_id, actor_name, memo FROM device_configs AS config WHERE id = (SELECT latest.id FROM device_configs AS latest WHERE latest.device_id = config.device_id ORDER BY latest.created_at DESC, latest.generation DESC LIMIT 1) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 24 ? [
                'buildings' => $this->db->query('SELECT id, name, sort_order'
                    . ($schemaVersion >= 26 ? ', building_view_enabled' : '')
                    . ' FROM buildings ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC),
                'floors' => $this->db->query('SELECT id, building_id, name, sort_order, representative_view_id, scale, offset_x, offset_y, rotation FROM floors ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
            ...($schemaVersion >= 27 ? $this->fetchBackupConnectionTables($schemaVersion) : []),
            ...($schemaVersion >= 29 ? [
                'quality_not_applicable' => $this->db->query(self::QUALITY_NOT_APPLICABLE_QUERY)->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
        ];
    }

    private function qualityNotApplicableFingerprint(): string
    {
        $hash = hash_init('sha256');
        $rows = $this->db->query(self::QUALITY_NOT_APPLICABLE_QUERY);
        while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
        }
        return hash_final($hash);
    }

    /** Connection tables shared by the Web archive and full database contract. */
    public function fetchBackupConnectionTables(int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): array
    {
        $routes = $this->db->query('SELECT * FROM view_link_routes ORDER BY view_id, device_a_id, device_b_id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($routes as &$route) { $route['manual_route'] = Request::decodeJson($route['manual_route']); }
        unset($route);
        $conflicts = $this->db->query('SELECT * FROM legacy_link_conflicts ORDER BY legacy_link_id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($conflicts as &$conflict) { $conflict['payload'] = Request::decodeJson($conflict['payload']); }
        unset($conflict);
        return [
            'device_ports' => $this->db->query('SELECT * FROM device_ports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'view_link_routes' => $routes,
            'legacy_link_conflicts' => $conflicts,
            'resource_sequences' => $this->db->query("SELECT name, value FROM resource_sequences
                WHERE name IN ('device_ports', 'links') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
            ...($schemaVersion >= 28 ? [
                'legacy_link_vlans' => $this->db->query('SELECT link_id, vlan FROM legacy_link_vlans ORDER BY link_id')->fetchAll(PDO::FETCH_ASSOC),
            ] : []),
        ];
    }

    public function prepareWritableDirectory(string $directory, string $label): string
    {
        if ($directory === '') {
            throw new ApiException("{$label}が設定されていません", 500);
        }

        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ApiException("{$label}を作成できません", 500);
        }

        if (!is_writable($directory)) {
            throw new ApiException("{$label}へ書き込めません", 500);
        }

        return $directory;
    }

    public function buildBackupZipFile(
        array $config,
        string $workDirectory,
        string $zipPath
    ): array {
        if (!class_exists(ZipArchive::class)) {
            throw new ApiException('PHPのZipArchiveが利用できません', 500);
        }
        $limits = CapacityService::limits($config);
        $dataDirectory = $workDirectory . DIRECTORY_SEPARATOR . 'data';
        if (!mkdir($dataDirectory, 0700, true)) {
            throw new RuntimeException('構成情報の作業領域を作成できません');
        }
        $this->db->beginTransaction();
        try {
            $tables = $this->fetchBackupTables();
            if (count($tables['views']) > (int)($config['max_views'] ?? 100)) {
                throw new ApiException('ビュー数が登録上限を超えています', 400);
            }
            // 移行前の画像だけ初回にdigestを補完する。登録済みdigestのある実体は読み込まない。
            foreach (['view_floor_plans' => 'floor_plan_directory', 'device_images' => 'device_image_directory'] as $table => $directoryKey) {
                foreach ($tables[$table] as &$row) {
                    if ($row['sha256'] !== '') {
                        continue;
                    }
                    $path = $config[$directoryKey] . DIRECTORY_SEPARATOR . $row['stored_name'];
                    if ($this->matchesImageAttributes($row, $path)) {
                        $sha = hash_file('sha256', $path);
                        if ($sha !== false) {
                            $row['sha256'] = $sha;
                            $key = $table === 'view_floor_plans' ? 'view_id' : 'id';
                            $stmt = $this->db->prepare("UPDATE {$table} SET sha256 = :sha WHERE {$key} = :id AND sha256 = ''");
                            $stmt->execute([':sha' => $sha, ':id' => $row[$key]]);
                        }
                    }
                }
                unset($row);
            }
            $dataPath = $dataDirectory . DIRECTORY_SEPARATOR . 'netarium.json';
            $this->writeBackupJsonFile($dataPath, $this->dataDocument($tables));
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $entry = $this->createBackupFileEntry($dataPath, 'data/netarium.json');
        $manifest = [
            'format' => 'netarium-config',
            'format_version' => 1,
            'application_version' => (string)$config['application_version'],
            'schema_version' => APP_DATABASE_SCHEMA_VERSION,
            'created_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'summary' => [
                'views' => count($tables['views']),
                'devices' => count($tables['devices']),
                'placements' => count($tables['device_placements']),
                'links' => count($tables['links']),
                'link_systems' => count($tables['link_systems']),
                'canvas_notes' => count($tables['canvas_notes']),
                'floor_plans' => count($tables['view_floor_plans']),
                'device_images' => count($tables['device_images']),
                'rack_settings' => count($tables['rack_settings']),
                'rack_mounts' => count($tables['rack_mounts']),
                'rack_shelves' => count($tables['rack_shelves']),
                'rack_shelf_devices' => count($tables['rack_shelf_devices']),
                'floor_rack_placements' => count($tables['floor_rack_placements']),
                'device_ip_addresses' => count($tables['device_ip_addresses']),
                'address_spaces' => count($tables['address_spaces']),
                'ip_segments' => count($tables['ip_segments']),
                'change_history' => count($tables['change_history']),
                'device_configs' => count($tables['device_configs']),
                'device_config_states' => count($tables['device_config_states']),
                'buildings' => count($tables['buildings']),
                'floors' => count($tables['floors']),
                'device_ports' => count($tables['device_ports']),
                'view_link_routes' => count($tables['view_link_routes']),
                'legacy_link_conflicts' => count($tables['legacy_link_conflicts']),
                'legacy_link_vlans' => count($tables['legacy_link_vlans']),
                'quality_not_applicable' => count($tables['quality_not_applicable']),
                'resource_sequences' => count($tables['resource_sequences']),
                'files' => 1,
                'total_bytes' => $entry['size'],
            ],
            'files' => [$entry],
        ];
        $manifestPath = $workDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
        $this->writeBackupJsonFile($manifestPath, $manifest);
        $bytes = $entry['size'] + (int)filesize($manifestPath);
        $this->assertBackupExportUsage($bytes, 0, $config);
        CapacityService::requireFreeSpace($workDirectory, $limits['backup']['max_zip_bytes'] + $limits['workspace_reserve_bytes'], '構成情報ZIP作業領域');
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('構成情報ZIPを作成できません');
        }
        $added = $zip->addFile($manifestPath, 'manifest.json') && $zip->addFile($dataPath, 'data/netarium.json');
        $closed = $zip->close();
        if (!$added || !$closed) {
            throw new RuntimeException('構成情報ZIPの書込みに失敗しました');
        }
        $size = filesize($zipPath);
        $sha = hash_file('sha256', $zipPath);
        if ($size === false || $size <= 0 || $sha === false) {
            throw new RuntimeException('構成情報ZIPを確認できません');
        }
        $this->assertBackupExportUsage($bytes, $size, $config);
        return [
            'manifest' => $manifest,
            'zip_path' => $zipPath,
            'zip_size' => $size,
            'zip_sha256' => $sha,
            'capacity' => CapacityService::backupUsage(2, $bytes, $size, 0, 0, $config),
        ];
    }

    private function assertBackupExportUsage(int $bytes, int $zipBytes, array $config): void
    {
        try {
            CapacityService::assertBackupUsage(2, $bytes, $zipBytes, $config);
        } catch (ApiException $e) {
            throw new ApiException($e->getMessage() . '。Web構成情報ZIPを出力できません。サーバー側の停止型完全バックアップを利用してください', $e->getHttpStatus());
        }
    }

    private function matchesImageAttributes(array $row, string $path): bool
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || !is_readable($path) || @filesize($path) !== (int)$row['file_size']) {
            return false;
        }
        $info = @getimagesize($path);
        return is_array($info)
            && ($info['mime'] ?? '') === $row['mime_type']
            && (int)$info[0] === (int)$row['image_width']
            && (int)$info[1] === (int)$row['image_height'];
    }

    public function streamBackupZipFile(
        string $zipPath,
        string $downloadFilename,
        bool &$responseStarted,
        array $capacity = []
    ): void {
        if (!is_file($zipPath) || !is_readable($zipPath)) {
            throw new RuntimeException('ダウンロード対象のZIPが存在しません');
        }

        $size = filesize($zipPath);

        if ($size === false) {
            throw new RuntimeException('ダウンロード対象ZIPのサイズを取得できません');
        }

        while (ob_get_level() > 0) {
            if (!@ob_end_clean()) {
                break;
            }
        }

        header_remove('Content-Type');
        header('Content-Type: application/zip', true);
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"', true);
        header('Content-Length: ' . (string)$size, true);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
        header('Pragma: no-cache', true);
        header('Expires: 0', true);
        if (($capacity['near_limit'] ?? false) === true) {
            header('X-Netarium-Capacity-Warning: 1', true);
        }


        $responseStarted = true;

        $stream = fopen($zipPath, 'rb');

        if ($stream === false) {
            throw new RuntimeException('ダウンロードZIPを開けません');
        }

        try {
            while (!feof($stream)) {
                $buffer = fread($stream, 1048576);

                if ($buffer === false) {
                    throw new RuntimeException('ZIPのストリーミングに失敗しました');
                }

                echo $buffer;
                flush();
                if (connection_aborted()) {
                    throw new RuntimeException('ダウンロード接続が中断されました');
                }
            }
        } finally {
            fclose($stream);
        }
    }

    public function exportBackupZip(array $config): void
    {
        $rootDirectory = $this->prepareBackupExportRoot((string)$config['backup_export_directory']);
        $workDirectory = '';
        $responseStarted = false;

        try {
            $workDirectory = $this->createBackupWorkDirectory($rootDirectory);
            $downloadFilename = 'netarium-config_' . date('Ymd_His') . '.zip';
            $zipPath = $workDirectory . DIRECTORY_SEPARATOR . $downloadFilename;

            $result = $this->buildBackupZipFile($config, $workDirectory, $zipPath);
            $this->streamBackupZipFile(
                $zipPath,
                $downloadFilename,
                $responseStarted,
                $result['capacity'] ?? []
            );
        } catch (Throwable $e) {
            error_log('[Backup Export] ' . get_class($e) . ': ' . $e->getMessage());
            throw $e;
        } finally {
            if ($workDirectory !== '') {
                $this->removeDirectoryTree($workDirectory);
            }
        }
    }

    public function validateBackupArchivePath(string $path): void
    {
        if (
            $path === '' ||
            str_contains($path, "\0") ||
            str_contains($path, '\\') ||
            str_starts_with($path, '/') ||
            preg_match('/\A[A-Za-z]:/', $path) === 1 ||
            str_contains($path, '../') ||
            str_contains($path, '/./') ||
            str_starts_with($path, './')
        ) {
            throw new ApiException('ZIP内に不正なパスがあります', 400);
        }

        $allowed =
            $path === 'manifest.json' ||
            $path === 'data/netarium.json';

        if (!$allowed) {
            throw new ApiException('ZIP内に許可されていないファイルがあります: ' . $path, 400);
        }
    }

    public function readBackupJsonFile(string $path, string $label): array
    {
        $json = file_get_contents($path);

        if ($json === false) {
            throw new ApiException("{$label}を読み取れません", 500);
        }

        try {
            $data = Request::decodeJson($json);
        } catch (Throwable $e) {
            throw new ApiException("{$label}のJSONが不正です", 400);
        } finally {
            $json = '';
            unset($json);
        }

        if (!is_array($data)) {
            throw new ApiException("{$label}はオブジェクト形式である必要があります", 400);
        }

        return $data;
    }

    public function inspectBackupZip(string $zipPath, array $config): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ApiException('PHPのZipArchiveが利用できません', 500);
        }

        $limits = CapacityService::limits($config);
        $zipSize = @filesize($zipPath);

        if ($zipSize === false || $zipSize <= 0) {
            throw new ApiException('バックアップZIPのサイズを確認できません', 400);
        }

        if ($zipSize > $limits['backup']['max_zip_bytes']) {
            throw new ApiException('バックアップZIPの容量が上限を超えています', 400);
        }

        $zip = new ZipArchive();
        $result = $zip->open($zipPath, ZipArchive::RDONLY);

        if ($result !== true) {
            throw new ApiException('バックアップZIPを開けません', 400);
        }

        if ($zip->numFiles > $limits['backup']['max_files'] * 2) {
            $zip->close();
            throw new ApiException('ZIP内のエントリ数が上限を超えています', 400);
        }

        $seen = [];
        $fileCount = 0;
        $totalBytes = 0;
        $hasManifest = false;
        $hasData = false;

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);

                if (!is_array($stat)) {
                    throw new ApiException('ZIP内のファイル情報を取得できません', 400);
                }

                $name = (string)($stat['name'] ?? '');

                if (!in_array($name, ['manifest.json', 'data/netarium.json'], true)) {
                    throw new ApiException('構成情報ZIPには指定のJSON 2ファイルだけを格納してください', 400);
                }

                $this->validateBackupArchivePath($name);
                $key = strtolower($name);

                if (isset($seen[$key])) {
                    throw new ApiException('ZIP内のファイル名が重複しています', 400);
                }

                $seen[$key] = true;
                $fileCount++;
                $size = (int)($stat['size'] ?? -1);

                if ($size < 0 || $size > $limits['backup']['max_entry_bytes']) {
                    throw new ApiException('ZIP内ファイルの容量が上限を超えています: ' . $name, 400);
                }


                $totalBytes += $size;

                if ($fileCount > $limits['backup']['max_files']) {
                    throw new ApiException('ZIP内のファイル数が上限外です', 400);
                }

                if ($totalBytes > $limits['backup']['max_uncompressed_bytes']) {
                    throw new ApiException('ZIP展開後の総容量が上限を超えています', 400);
                }

                $hasManifest = $hasManifest || $name === 'manifest.json';
                $hasData = $hasData || $name === 'data/netarium.json';
            }
        } finally {
            $zip->close();
        }

        if (
            $fileCount < 2 ||
            !$hasManifest ||
            !$hasData
        ) {
            throw new ApiException('必須ファイル（manifest.json, data/netarium.json）が不足しています', 400);
        }


        return [
            'files' => $fileCount,
            'uncompressed_bytes' => $totalBytes,
            'zip_bytes' => (int)$zipSize,
            'image_files' => 0,
            'image_bytes' => 0,
        ];
    }

    public function extractValidatedBackupZip(string $zipPath, string $destination, array $config): array
    {
        $archiveSummary = $this->inspectBackupZip($zipPath, $config);
        $limits = CapacityService::limits($config);
        $zip = new ZipArchive();
        $result = $zip->open($zipPath, ZipArchive::RDONLY);

        if ($result !== true) {
            throw new ApiException('バックアップZIPを開けません', 400);
        }

        if ($zip->numFiles > $limits['backup']['max_files'] * 2) {
            $zip->close();
            throw new ApiException('ZIP内のエントリ数が上限を超えています', 400);
        }

        $seen = [];
        $totalBytes = 0;
        $extracted = [];

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);

                if (!is_array($stat)) {
                    throw new ApiException('ZIP内のファイル情報を取得できません', 400);
                }

                $name = (string)($stat['name'] ?? '');

                if (str_ends_with($name, '/')) {
                    continue;
                }

                $this->validateBackupArchivePath($name);
                $key = strtolower($name);

                if (isset($seen[$key])) {
                    throw new ApiException('ZIP内のファイル名が重複しています', 400);
                }

                $seen[$key] = true;
                $size = (int)($stat['size'] ?? -1);

                if ($size < 0 || $size > $limits['backup']['max_entry_bytes']) {
                    throw new ApiException('ZIP内ファイルの容量が上限を超えています: ' . $name, 400);
                }


                $totalBytes += $size;

                if (
                    $totalBytes > $limits['backup']['max_uncompressed_bytes'] ||
                    count($extracted) >= $limits['backup']['max_files']
                ) {
                    throw new ApiException('ZIP展開後の容量またはファイル数が上限を超えています', 400);
                }

                $source = $zip->getStream($name);

                if ($source === false) {
                    throw new ApiException('ZIP内ファイルを読み取れません: ' . $name, 400);
                }

                $destinationPath = $destination . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
                $parent = dirname($destinationPath);

                if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
                    fclose($source);
                    throw new RuntimeException('ZIP展開先を作成できません');
                }

                $target = fopen($destinationPath, 'xb');

                if ($target === false) {
                    fclose($source);
                    throw new RuntimeException('ZIP内ファイルを保存できません');
                }

                $hashContext = hash_init('sha256');
                $written = 0;

                while (!feof($source)) {
                    $chunk = fread($source, 1048576);

                    if ($chunk === false) {
                        fclose($source);
                        fclose($target);
                        throw new RuntimeException('ZIP内ファイルの展開に失敗しました');
                    }

                    $written += strlen($chunk);

                    if ($written > $size) {
                        fclose($source);
                        fclose($target);
                        throw new ApiException('ZIP内ファイルが宣言サイズを超過しました', 400);
                    }

                    hash_update($hashContext, $chunk);
                    if (fwrite($target, $chunk) === false) {
                        fclose($source);
                        fclose($target);
                        throw new RuntimeException('ZIP内ファイルを書き込めません');
                    }
                }

                fclose($source);
                fclose($target);

                if ($written !== $size) {
                    throw new ApiException('展開後サイズが一致しません: ' . $name, 400);
                }

                $extracted[$name] = [
                    'path' => $name,
                    'absolute_path' => $destinationPath,
                    'size' => $size,
                    'sha256' => hash_final($hashContext),
                ];
            }
        } finally {
            $zip->close();
        }

        if (
            count($extracted) !== $archiveSummary['files'] ||
            $totalBytes !== $archiveSummary['uncompressed_bytes']
        ) {
            throw new ApiException('ZIP検証結果が一致しません', 400);
        }

        return $extracted;
    }

    public function validateBackupManifest(array $manifest, array $extracted, string $expectedVersion): void
    {
        $format = $manifest['format'] ?? null;
        $formatVersion = $manifest['format_version'] ?? null;

        if (!BackupCompatibilityPolicy::isSupportedFormat(
            BackupCompatibilityPolicy::FORMAT_CONFIG,
            $format,
            $formatVersion
        )) {
            throw new ApiException('netarium-config形式1のみ復元できます。旧画像同梱ZIP（形式2〜7）は非対応です', 400);
        }
        $schemaVersion = $manifest['schema_version'] ?? null;
        $applicationVersion = $manifest['application_version'] ?? null;
        if (!BackupCompatibilityPolicy::isCompatible(
            BackupCompatibilityPolicy::FORMAT_CONFIG,
            $format,
            $formatVersion,
            $schemaVersion,
            $applicationVersion,
            APP_DATABASE_SCHEMA_VERSION,
            $expectedVersion
        )) {
            throw new ApiException(
                BackupCompatibilityPolicy::describeConfigIncompatibility(
                    $schemaVersion,
                    $applicationVersion,
                    APP_DATABASE_SCHEMA_VERSION,
                    $expectedVersion
                ),
                400
            );
        }

        $this->requireExactBackupKeys(
            $manifest,
            ['format', 'format_version', 'application_version', 'schema_version', 'created_at', 'summary', 'files'],
            'manifest.json'
        );
        $this->validateBackupTimestamp(
            is_string($manifest['created_at'] ?? null) ? $manifest['created_at'] : null,
            'manifest.created_at',
            false
        );
        $summary = $manifest['summary'] ?? null;
        if (!is_array($summary)) {
            throw new ApiException('マニフェストのサマリー情報が不正です', 400);
        }
        $this->requireExactBackupKeys(
            $summary,
            array_merge(['views', 'devices', 'placements', 'links', 'link_systems', 'canvas_notes', 'floor_plans', 'device_images', 'files', 'total_bytes'],
                $schemaVersion >= 12 ? ['rack_settings', 'rack_mounts'] : [],
                $schemaVersion >= 15 ? ['rack_shelves', 'rack_shelf_devices'] : [],
                $schemaVersion >= 16 ? ['floor_rack_placements'] : [],
                $schemaVersion >= 17 ? ['device_ip_addresses'] : [],
                $schemaVersion >= 18 ? ['address_spaces', 'ip_segments'] : [],
                $schemaVersion >= 19 ? ['change_history'] : [],
                $schemaVersion >= 20 ? ['device_configs', 'device_config_states'] : [],
                $schemaVersion >= 24 ? ['buildings', 'floors'] : [],
                $schemaVersion >= 27 ? ['device_ports', 'view_link_routes', 'legacy_link_conflicts', 'resource_sequences'] : [],
                $schemaVersion >= 28 ? ['legacy_link_vlans'] : [],
                $schemaVersion >= 29 ? ['quality_not_applicable'] : []),
            'manifest.summary'
        );

        $files = $manifest['files'] ?? null;

        if (!is_array($files)) {
            throw new ApiException('マニフェストのファイル一覧が不正です', 400);
        }

        $manifestEntries = [];

        foreach ($files as $file) {
            if (!is_array($file)) {
                throw new ApiException('マニフェストファイル行が不正です', 400);
            }
            $this->requireExactBackupKeys($file, ['path', 'size', 'sha256'], 'manifest.files');

            $path = (string)($file['path'] ?? '');
            $size = (int)($file['size'] ?? -1);
            $sha = (string)($file['sha256'] ?? '');

            if ($path === '' || $size < 0 || preg_match('/\A[a-f0-9]{64}\z/', $sha) !== 1) {
                throw new ApiException('マニフェストファイル属性が不正です', 400);
            }

            if (isset($manifestEntries[$path])) {
                throw new ApiException('マニフェスト内でファイルパスが重複しています', 400);
            }

            if (!isset($extracted[$path])) {
                throw new ApiException('マニフェストに記載されたファイルがZIP内に存在しません: ' . $path, 400);
            }

            $actual = $extracted[$path];

            if ($actual['size'] !== $size || !hash_equals($sha, (string)$actual['sha256'])) {
                throw new ApiException('バックアップファイルの整合性検証に失敗しました: ' . $path, 400);
            }

            $manifestEntries[$path] = true;
        }

        if (!isset($manifestEntries['data/netarium.json'])) {
            throw new ApiException('マニフェストにdata/netarium.jsonがありません', 400);
        }

        foreach ($extracted as $extractedPath => $_) {
            if ($extractedPath === 'manifest.json') {
                continue;
            }

            if (!isset($manifestEntries[$extractedPath])) {
                throw new ApiException('マニフェストに未登録のファイルがあります: ' . $extractedPath, 400);
            }
        }
    }

    public function requireBackupTable(array $tables, string $tableName): array
    {
        $table = $tables[$tableName] ?? null;

        if (!is_array($table)) {
            throw new ApiException("データJSONにテーブル {$tableName} がありません", 400);
        }

        return $table;
    }

    public function requireJsonInteger($value, string $field, int $min = 1, ?int $max = null): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $digits = ltrim($value, '0');
            $bound = (string)($max ?? PHP_INT_MAX);
            if (strlen($digits) > strlen($bound) ||
                (strlen($digits) === strlen($bound) && strcmp($digits, $bound) > 0)) {
                throw new ApiException("{$field}が許容範囲外です", 400);
            }
            $value = (int)$digits;
        }
        if (!is_int($value)) {
            throw new ApiException("{$field}は整数である必要があります", 400);
        }
        if ($value < $min || ($max !== null && $value > $max)) {
            throw new ApiException("{$field}が許容範囲外です", 400);
        }
        return $value;
    }

    public function requireJsonNumber($value, string $field): float
    {
        if (!is_numeric($value)) {
            throw new ApiException("{$field}は数値である必要があります", 400);
        }

        $val = (float)$value;

        if (is_nan($val) || is_infinite($val)) {
            throw new ApiException("{$field}の数値が不正です", 400);
        }

        return $val;
    }

    public function requireJsonString($value, string $field, int $maxLength, bool $allowEmpty = true): string
    {
        if (!is_string($value)) {
            throw new ApiException("{$field}は文字列である必要があります", 400);
        }

        $text = trim($value);

        if (!$allowEmpty && $text === '') {
            throw new ApiException("{$field}を入力してください", 400);
        }

        if (Request::normalizeLedgerText($text, $maxLength) !== $text) {
            throw new ApiException("{$field}は{$maxLength}文字以内で入力してください", 400);
        }

        return $text;
    }

    private function requireLegacyLocation(mixed $value, string $field, int $maxLength): string
    {
        $this->requireJsonString($value, $field, $maxLength);
        return $value;
    }

    private function requireBackupFlag(mixed $value, string $field): int
    {
        if ($value !== 0 && $value !== 1) {
            throw new ApiException("{$field}は0または1の整数である必要があります", 400);
        }
        return $value;
    }

    public function requireExactBackupKeys(array $row, array $expectedKeys, string $label): void
    {
        $keys = array_keys($row);
        sort($keys);
        $expected = $expectedKeys;
        sort($expected);

        if ($keys !== $expected) {
            throw new ApiException("{$label}の列構造が不正です", 400);
        }
    }

    public function requireNullableJsonString($value, string $field, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->requireJsonString($value, $field, $maxLength, true);
    }

    public function requireNullableJsonInteger($value, string $field, ?int $min = null, ?int $max = null): ?int
    {
        if ($value === null) {
            return null;
        }

        $int = $this->requireJsonInteger($value, $field, $min ?? -2147483648, $max);

        return $int;
    }

    public function validateBackupTimestamp(?string $value, string $field, bool $nullable = false): ?string
    {
        if ($value === null || $value === '') {
            if ($nullable) {
                return null;
            }

            throw new ApiException("{$field}の日時が未設定です", 400);
        }

        try {
            new DateTimeImmutable($value);
        } catch (Throwable $e) {
            throw new ApiException("{$field}の日時形式が不正です", 400);
        }

        return $value;
    }

    public function validateBackupDataDocument(array $doc): array
    {
        if (($doc['format'] ?? '') !== 'netarium-config-data') {
            throw new ApiException('データJSONのフォーマット識別子が不正です', 400);
        }

        if (($doc['version'] ?? null) !== 1) {
            throw new ApiException('未対応のデータJSONバージョンです', 400);
        }

        $this->requireExactBackupKeys($doc, ['format', 'version', 'generated_at', 'tables'], 'data/netarium.json');
        $this->validateBackupTimestamp(
            is_string($doc['generated_at'] ?? null) ? $doc['generated_at'] : null,
            'data.generated_at',
            false
        );

        $tables = $doc['tables'] ?? null;

        if (!is_array($tables)) {
            throw new ApiException('データJSONにテーブル群がありません', 400);
        }

        return $tables;
    }


    public function validateBackupViews(array $views, array $config = [], int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): array
    {
        if (count($views) < 1) {
            throw new ApiException('ビューが1件も含まれていません', 400);
        }

        $maxViews = max(1, (int)($config['max_views'] ?? 100));

        if (count($views) > $maxViews) {
            throw new ApiException('ビュー数が登録上限を超えています', 400);
        }

        $expectedKeys = ['id', 'resource_revision', 'name', 'facility', 'floor', 'view_type', 'sort_order', 'memo'];
        if ($schemaVersion >= 24) { $expectedKeys[] = 'floor_id'; }
        if ($schemaVersion >= 27) { $expectedKeys[] = 'show_connections'; }
        $viewsById = [];
        $viewNames = [];

        foreach ($views as $view) {
            if (!is_array($view)) {
                throw new ApiException('viewsの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($view, $expectedKeys, 'views');

            $id = $this->requireJsonInteger($view['id'], 'views.id', 1);

            if (isset($viewsById[$id])) {
                throw new ApiException("views.id {$id} が重複しています", 400);
            }

            $name = $this->requireJsonString($view['name'], 'views.name', 100, false);
            $nameKey = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            if (isset($viewNames[$nameKey])) {
                throw new ApiException("views.name 「{$name}」が重複しています", 400);
            }
            $viewNames[$nameKey] = true;
            $type = (string)$view['view_type'];

            if (!in_array($type, $schemaVersion >= 12 ? ['topology', 'floor', 'rack'] : ['topology', 'floor'], true)) {
                throw new ApiException('views.view_typeが不正です', 400);
            }

            $viewsById[$id] = [
                'id' => $id,
                'resource_revision' => $this->requireJsonInteger($view['resource_revision'], 'views.resource_revision', 1),
                'name' => $name,
                'facility' => $this->requireLegacyLocation($view['facility'], 'views.facility', 100),
                'floor' => $this->requireLegacyLocation($view['floor'], 'views.floor', 50),
                'view_type' => $type,
                'sort_order' => $this->requireJsonInteger($view['sort_order'], 'views.sort_order', -10000, 10000),
                'memo' => $this->requireJsonString($view['memo'] ?? '', 'views.memo', 1000, true),
                ...($schemaVersion >= 24 ? ['floor_id' => $view['floor_id']] : []),
                ...($schemaVersion >= 27 ? ['show_connections' => $this->requireBackupFlag($view['show_connections'], 'views.show_connections')] : []),
            ];
        }

        return $viewsById;
    }

    public function validateBackupDevices(array $devices, int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): array
    {
        $expectedKeys = [
            'id', 'name', 'type', 'ip', 'x', 'y', 'facility', 'floor', 'location',
            'manufacturer', 'model', 'asset_number', 'serial_number', 'mac_address', 'memo',
            'management_scheme', 'management_port', 'department', 'maintenance_vendor', 'install_date', 'maintenance_expiry',
            'resource_revision',
        ];
        if ($schemaVersion >= 18) { $expectedKeys[] = 'ip_segment_id'; }
        if ($schemaVersion >= 25) { $expectedKeys[] = 'floor_id'; }

        $devicesById = [];
        $allowedTypes = [
            'switch', 'l3_switch', 'router', 'firewall', 'ap', 'server', 'printer', 'other',
        ];
        if ($schemaVersion >= 13) {
            $allowedTypes[] = 'pc';
        }

        foreach ($devices as $device) {
            if (!is_array($device)) {
                throw new ApiException('devicesの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($device, $expectedKeys, 'devices');

            $id = $this->requireJsonInteger($device['id'], 'devices.id', 1);

            if (isset($devicesById[$id])) {
                throw new ApiException("devices.id {$id} が重複しています", 400);
            }

            $type = (string)$device['type'];

            if (!in_array($type, $allowedTypes, true)) {
                throw new ApiException('devices.typeが不正です', 400);
            }

            $ip = $this->requireJsonString($device['ip'] ?? '', 'devices.ip', 50, true);
            if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new ApiException('devices.ipのIPv4形式が不正です', 400);
            }

            $fields = DeviceFields::normalizeAndValidate($device, "devices[{$id}]: ");

            $deviceX = $this->requireJsonNumber($device['x'], 'devices.x');
            $deviceY = $this->requireJsonNumber($device['y'], 'devices.y');
            if ($deviceX < 0 || $deviceY < 0) {
                throw new ApiException('devicesの座標は0以上にしてください', 400);
            }

            $devicesById[$id] = [
                'id' => $id,
                'resource_revision' => $this->requireJsonInteger($device['resource_revision'], 'devices.resource_revision', 1),
                'name' => $this->requireJsonString($device['name'], 'devices.name', 100, false),
                'type' => $type,
                'ip' => $ip,
                ...($schemaVersion >= 18 ? ['ip_segment_id' => $this->backupSegmentId($device['ip_segment_id'], 'devices.ip_segment_id')] : []),
                ...($schemaVersion >= 25 ? ['floor_id' => $device['floor_id']] : []),
                'x' => $deviceX,
                'y' => $deviceY,
                'facility' => $this->requireLegacyLocation($device['facility'], 'devices.facility', 100),
                'floor' => $this->requireLegacyLocation($device['floor'], 'devices.floor', 50),
                'location' => $this->requireJsonString($device['location'] ?? '', 'devices.location', 150, true),
                'manufacturer' => $this->requireJsonString($device['manufacturer'] ?? '', 'devices.manufacturer', 100, true),
                'model' => $this->requireJsonString($device['model'] ?? '', 'devices.model', 100, true),
                'asset_number' => $this->requireJsonString($device['asset_number'] ?? '', 'devices.asset_number', 100, true),
                'serial_number' => $this->requireJsonString($device['serial_number'] ?? '', 'devices.serial_number', 100, true),
                'mac_address' => $this->requireJsonString($device['mac_address'] ?? '', 'devices.mac_address', 50, true),
                'memo' => $this->requireJsonString($device['memo'] ?? '', 'devices.memo', 1000, true),
                'management_scheme' => $fields['management_scheme'],
                'management_port' => $fields['management_port'],
                'department' => $fields['department'],
                'maintenance_vendor' => $fields['maintenance_vendor'],
                'install_date' => $fields['install_date'],
                'maintenance_expiry' => $fields['maintenance_expiry'],
            ];
        }

        return $devicesById;
    }

    public function validateBackupDeviceIpAddresses(array $rows, array $devicesById, int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): array
    {
        $result = [];
        $seenIds = [];
        $seenIps = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ApiException('device_ip_addressesの行形式が不正です', 400);
            }
            $this->requireExactBackupKeys($row, array_merge(['id', 'device_id', 'ip', 'label', 'sort_order'],
                $schemaVersion >= 18 ? ['segment_id'] : []), 'device_ip_addresses');
            $id = ResourceId::parse($row['id'], 'device_ip_addresses.id', ResourceId::MAX_RESTORE);
            $deviceId = ResourceId::parse($row['device_id'], 'device_ip_addresses.device_id', ResourceId::MAX_RESTORE);
            if (isset($seenIds[$id]) || !isset($devicesById[$deviceId])) {
                throw new ApiException('追加IPのID重複または機器参照が不正です', 400);
            }
            $ip = $this->requireJsonString($row['ip'], 'device_ip_addresses.ip', 15, false);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || isset($seenIps[$deviceId][$ip]) || $ip === trim($devicesById[$deviceId]['ip'])) {
                throw new ApiException('追加IPのIPv4形式が不正、または機器内で重複しています', 400);
            }
            $seenIds[$id] = true;
            $seenIps[$deviceId][$ip] = true;
            $result[] = [
                'id' => $id, 'device_id' => $deviceId, 'ip' => $ip,
                'label' => $this->requireExactBackupString($row['label'], 'device_ip_addresses.label', 100),
                'sort_order' => $this->requireJsonInteger($row['sort_order'], 'device_ip_addresses.sort_order', 0, 2147483647),
                ...($schemaVersion >= 18 ? ['segment_id' => $this->backupSegmentId($row['segment_id'], 'device_ip_addresses.segment_id')] : []),
            ];
        }
        usort($result, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        return $result;
    }

    private function backupSegmentId(mixed $value, string $field): ?int
    {
        return $value === null ? null : ResourceId::parse($value, $field, ResourceId::MAX_RESTORE);
    }

    private function requireExactBackupString(mixed $value, string $field, int $maxLength, bool $allowEmpty = true): string
    {
        $this->requireJsonString($value, $field, $maxLength, $allowEmpty);
        $length = preg_match_all('/./us', $value);
        if ($length === false || $length > $maxLength) {
            throw new ApiException("{$field}は{$maxLength}文字以内で入力してください", 400);
        }
        return $value;
    }

    /** 保存時の重複確認を通さず、既存データの所属と範囲だけを検証する。 */
    public function validateBackupIpManagement(array $spaces, array $segments, array $devices, array $addresses, int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): array
    {
        $spacesById = [];
        foreach ($spaces as $row) {
            if (!is_array($row)) { throw new ApiException('address_spacesの行形式が不正です', 400); }
            $this->requireExactBackupKeys($row, array_merge(['id', 'name', 'memo'], $schemaVersion >= 21 ? ['ping_reachability'] : []), 'address_spaces');
            $id = ResourceId::parse($row['id'], 'address_spaces.id', ResourceId::MAX_RESTORE);
            if (isset($spacesById[$id])) { throw new ApiException('アドレス空間IDが重複しています', 400); }
            $name = $this->requireExactBackupString($row['name'], 'address_spaces.name', 100, false);
            if (trim($name) === '') { throw new ApiException('アドレス空間名は必須です', 400); }
            $spacesById[$id] = ['id' => $id, 'name' => $name,
                'memo' => $this->requireExactBackupString($row['memo'], 'address_spaces.memo', 1000)];
            if ($schemaVersion >= 21) {
                if (!is_string($row['ping_reachability']) || !in_array($row['ping_reachability'], ['unset', 'reachable', 'unreachable'], true)) {
                    throw new ApiException('address_spaces.ping_reachabilityが不正です', 400);
                }
                $spacesById[$id]['ping_reachability'] = $row['ping_reachability'];
            }
        }
        $segmentsById = [];
        $ranges = [];
        foreach ($segments as $row) {
            if (!is_array($row)) { throw new ApiException('ip_segmentsの行形式が不正です', 400); }
            $this->requireExactBackupKeys($row, ['id', 'address_space_id', 'cidr', 'name', 'purpose', 'facility', 'vlan_id', 'memo'], 'ip_segments');
            $id = ResourceId::parse($row['id'], 'ip_segments.id', ResourceId::MAX_RESTORE);
            $spaceId = ResourceId::parse($row['address_space_id'], 'ip_segments.address_space_id', ResourceId::MAX_RESTORE);
            if (isset($segmentsById[$id]) || !isset($spacesById[$spaceId])) {
                throw new ApiException('セグメントID重複またはアドレス空間参照が不正です', 400);
            }
            $cidr = $this->requireExactBackupString($row['cidr'], 'ip_segments.cidr', 18, false);
            $range = \Netarium\Services\Topology\Ipv4Cidr::parse($cidr);
            if ($range['cidr'] !== $cidr) { throw new ApiException('CIDRが正規形ではありません', 400); }
            foreach ($ranges[$spaceId] ?? [] as $other) {
                if ($range['start'] <= $other['end'] && $other['start'] <= $range['end']) {
                    throw new ApiException('同じアドレス空間のセグメント範囲が重複しています', 400);
                }
            }
            $ranges[$spaceId][] = $range;
            $segmentsById[$id] = [
                'id' => $id, 'address_space_id' => $spaceId, 'cidr' => $cidr,
                'name' => $this->requireExactBackupString($row['name'], 'ip_segments.name', 100),
                'purpose' => $this->requireExactBackupString($row['purpose'], 'ip_segments.purpose', 100),
                'facility' => $this->requireExactBackupString($row['facility'], 'ip_segments.facility', 100),
                'vlan_id' => $this->requireNullableJsonInteger($row['vlan_id'], 'ip_segments.vlan_id', 1, 4094),
                'memo' => $this->requireExactBackupString($row['memo'], 'ip_segments.memo', 1000),
            ];
        }
        foreach (['ip_segment_id' => $devices, 'segment_id' => $addresses] as $field => $records) {
            foreach ($records as $row) {
                if (!array_key_exists($field, $row)) { throw new ApiException('IP所属フィールドがありません', 400); }
                $id = $this->backupSegmentId($row[$field], $field);
                if ($id !== null && (!isset($segmentsById[$id])
                    || !\Netarium\Services\Topology\Ipv4Cidr::contains($segmentsById[$id]['cidr'], $row['ip']))) {
                    throw new ApiException('IPの所属セグメント参照またはアドレス範囲が不正です', 400);
                }
            }
        }
        return ['address_spaces' => array_values($spacesById), 'ip_segments' => array_values($segmentsById)];
    }

    public function validateBackupDeviceImages(
        array $deviceImages,
        array $deviceIds,
        array $config = []
    ): array {
        $expectedKeys = [
            'id', 'device_id', 'stored_name', 'mime_type', 'file_size',
            'image_width', 'image_height', 'caption', 'sort_order',
            'created_at', 'updated_at', 'sha256',
        ];

        $result = [];
        $countsByDevice = [];
        $seenIds = [];
        $seenStoredNames = [];
        $maxPerDevice = (int)($config['max_device_images_per_device'] ?? 3);
        $maxCaptionLen = (int)($config['max_device_image_caption_length'] ?? 100);
        $maxDim = (int)($config['max_device_image_width'] ?? 4000);
        $maxPixels = (int)($config['max_device_image_pixels'] ?? 12000000);

        foreach ($deviceImages as $row) {
            if (!is_array($row)) {
                throw new ApiException('device_imagesの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($row, $expectedKeys, 'device_images');

            $id = $this->requireJsonInteger($row['id'], 'device_images.id', 1);
            if (isset($seenIds[$id])) {
                throw new ApiException("device_images.id {$id} が重複しています", 400);
            }
            $seenIds[$id] = true;
            $deviceId = $this->requireJsonInteger($row['device_id'], 'device_images.device_id', 1);

            if (!isset($deviceIds[$deviceId])) {
                throw new ApiException("device_images.device_id {$deviceId} の機器が存在しません", 400);
            }

            $countsByDevice[$deviceId] = ($countsByDevice[$deviceId] ?? 0) + 1;
            if ($countsByDevice[$deviceId] > $maxPerDevice) {
                throw new ApiException("機器ID {$deviceId} の画像が上限{$maxPerDevice}件を超えています", 400);
            }

            $storedName = (string)$row['stored_name'];
            if (preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/', $storedName) !== 1) {
                throw new ApiException('device_images.stored_nameが不正です: ' . $storedName, 400);
            }
            if (isset($seenStoredNames[$storedName])) {
                throw new ApiException('device_images.stored_nameが重複しています: ' . $storedName, 400);
            }
            $seenStoredNames[$storedName] = true;

            $mimeType = (string)$row['mime_type'];
            if (!in_array($mimeType, ['image/png', 'image/jpeg'], true)) {
                throw new ApiException('device_images.mime_typeが不正です', 400);
            }

            $fileSize = $this->requireJsonInteger($row['file_size'], 'device_images.file_size', 1);
            CapacityService::assertImageEntrySize($fileSize, $config, '機器画像ファイル');

            $imageWidth = $this->requireJsonInteger($row['image_width'], 'device_images.image_width', 1);
            $imageHeight = $this->requireJsonInteger($row['image_height'], 'device_images.image_height', 1);

            if ($imageWidth > $maxDim || $imageHeight > $maxDim || ($imageWidth * $imageHeight) > $maxPixels) {
                throw new ApiException('device_imagesの画像寸法が上限を超えています', 400);
            }

            $caption = $this->requireJsonString($row['caption'] ?? '', 'device_images.caption', $maxCaptionLen, true);
            $sortOrder = $this->requireJsonInteger($row['sort_order'], 'device_images.sort_order', 1, 3);
            $createdAt = $this->requireJsonString($row['created_at'], 'device_images.created_at', 50, false);
            $updatedAt = $this->requireJsonString($row['updated_at'], 'device_images.updated_at', 50, false);


            $result[] = [
                'id' => $id,
                'device_id' => $deviceId,
                'stored_name' => $storedName,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
                'sha256' => $this->validateImageDigest($row['sha256']),
                'image_width' => $imageWidth,
                'image_height' => $imageHeight,
                'caption' => $caption,
                'sort_order' => $sortOrder,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];
        }


        return $result;
    }

    public function validateBackupMonitorStatuses(array $statuses, array $deviceIds): array
    {
        $expectedKeys = ['device_id', 'status', 'last_checked_at', 'last_response_ms', 'last_error'];
        $result = [];
        $seenDeviceIds = [];

        foreach ($statuses as $row) {
            if (!is_array($row)) {
                throw new ApiException('device_monitor_statusの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($row, $expectedKeys, 'device_monitor_status');

            $deviceId = $this->requireJsonInteger($row['device_id'], 'device_monitor_status.device_id', 1);

            if (!isset($deviceIds[$deviceId])) {
                throw new ApiException('device_monitor_statusが存在しない機器を参照しています', 400);
            }

            if (isset($seenDeviceIds[$deviceId])) {
                throw new ApiException('device_monitor_status内で機器IDが重複しています', 400);
            }

            $seenDeviceIds[$deviceId] = true;
            $status = (string)$row['status'];

            if (!in_array($status, ['green', 'red', 'unknown'], true)) {
                throw new ApiException('device_monitor_status.statusが不正です', 400);
            }

            $result[] = [
                'device_id' => $deviceId,
                'status' => $status,
                'last_checked_at' => $this->validateBackupTimestamp($row['last_checked_at'] ?? null, 'last_checked_at', true),
                'last_response_ms' => $this->requireNullableJsonInteger($row['last_response_ms'] ?? null, 'last_response_ms', 0, 60000),
                'last_error' => $this->requireNullableJsonString($row['last_error'] ?? null, 'last_error', 1000),
            ];
        }

        return $result;
    }

    public function validateBackupPlacements(array $placements, array $deviceIds, array $viewsById): array
    {
        $expectedKeys = ['id', 'device_id', 'view_id', 'x', 'y'];
        $result = [];
        $seenPlacementIds = [];
        $seenPairs = [];

        foreach ($placements as $row) {
            if (!is_array($row)) {
                throw new ApiException('device_placementsの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($row, $expectedKeys, 'device_placements');

            $id = $this->requireJsonInteger($row['id'], 'device_placements.id', 1);

            if (isset($seenPlacementIds[$id])) {
                throw new ApiException('device_placements.idが重複しています', 400);
            }

            $seenPlacementIds[$id] = true;

            $deviceId = $this->requireJsonInteger($row['device_id'], 'device_placements.device_id', 1);
            $viewId = $this->requireJsonInteger($row['view_id'], 'device_placements.view_id', 1);

            if (!isset($deviceIds[$deviceId])) {
                throw new ApiException('device_placementsが存在しない機器を参照しています', 400);
            }

            if (!isset($viewsById[$viewId])) {
                throw new ApiException('device_placementsが存在しないビューを参照しています', 400);
            }

            $pairKey = $viewId . ':' . $deviceId;

            if (isset($seenPairs[$pairKey])) {
                throw new ApiException('同一ビュー内に同一機器の重複配置があります', 400);
            }

            $seenPairs[$pairKey] = true;

            $px = $this->requireJsonNumber($row['x'], 'device_placements.x');
            $py = $this->requireJsonNumber($row['y'], 'device_placements.y');
            if ($px < 0 || $py < 0) {
                throw new ApiException('device_placementsの座標は0以上にしてください', 400);
            }

            $result[] = [
                'id' => $id,
                'device_id' => $deviceId,
                'view_id' => $viewId,
                'x' => $px,
                'y' => $py,
            ];
        }

        return $result;
    }

    public function validateBackupLinks(
        array $links,
        array $deviceIds,
        array $viewsById,
        array $placements,
        array $systems = []
    ): array {
        if (!array_is_list($links)) { throw new ApiException('linksの一覧形式が不正です', 400); }
        $expectedKeys = ['id', 'view_id', 'from_id', 'to_id', 'system_id', 'label', 'from_port', 'to_port', 'vlan', 'memo', 'route_mode', 'manual_route'];
        $result = [];
        $seenLinkIds = [];
        $placementPairs = [];

        foreach ($placements as $p) {
            $placementPairs[$p['view_id'] . ':' . $p['device_id']] = true;
        }

        foreach ($links as $row) {
            if (!is_array($row)) {
                throw new ApiException('linksの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($row, $expectedKeys, 'links');

            $id = $this->requireJsonInteger($row['id'], 'links.id', 1);

            if (isset($seenLinkIds[$id])) {
                throw new ApiException('links.idが重複しています', 400);
            }

            $seenLinkIds[$id] = true;

            $viewId = $this->requireJsonInteger($row['view_id'], 'links.view_id', 1);
            $fromId = $this->requireJsonInteger($row['from_id'], 'links.from_id', 1);
            $toId = $this->requireJsonInteger($row['to_id'], 'links.to_id', 1);

            if (!isset($viewsById[$viewId])) {
                throw new ApiException('linksが存在しないビューを参照しています', 400);
            }

            if (!isset($deviceIds[$fromId]) || !isset($deviceIds[$toId])) {
                throw new ApiException('linksが存在しない機器を参照しています', 400);
            }

            if ($fromId === $toId) {
                throw new ApiException('同一機器間の接続は登録できません', 400);
            }

            if (!isset($placementPairs[$viewId . ':' . $fromId]) || !isset($placementPairs[$viewId . ':' . $toId])) {
                throw new ApiException('linksの機器が対象ビューに配置されていません', 400);
            }
            $route = LinkRoute::normalize($row);

            $result[] = [
                'id' => $id,
                'view_id' => $viewId,
                'from_id' => $fromId,
                'to_id' => $toId,
                'system_id' => LinkSystemService::normalizeSystemId($row['system_id'], $systems),
                'label' => $this->requireExactBackupString($row['label'], 'links.label', 100),
                'from_port' => $this->requireExactBackupString($row['from_port'], 'links.from_port', 50),
                'to_port' => $this->requireExactBackupString($row['to_port'], 'links.to_port', 50),
                'vlan' => $this->requireExactBackupString($row['vlan'], 'links.vlan', 100),
                'memo' => $this->requireExactBackupString($row['memo'], 'links.memo', 1000),
                'route_mode' => $route['route_mode'],
                'manual_route' => $route['manual_route'],
            ];
        }

        return $result;
    }

    /** Validate the shared Web/full connection contract for the source schema. */
    public function validateBackupConnectionTables(
        array $tables, array $deviceIds, array $viewsById, array $systems,
        int $schemaVersion = APP_DATABASE_SCHEMA_VERSION
    ): array
    {
        $result = [];
        $portOwners = $portNames = $occupied = $pairs = $unnamedPairs = $linkIds = $legacyIds = $routeKeys = [];
        $maxIds = ['device_ports' => 0, 'links' => 0];
        $id = static fn(mixed $value, string $field): int => ResourceId::parse($value, $field, ResourceId::MAX_RESTORE);
        $keys = [
            'device_ports' => ['id', 'device_id', 'name', 'memo', 'resource_revision'],
            'links' => ['id', 'from_id', 'to_id', 'from_port_id', 'to_port_id', 'system_id', 'label', 'memo', 'resource_revision'],
            'legacy_link_conflicts' => ['legacy_link_id', 'view_id', 'device_a_id', 'device_b_id', 'reason', 'payload'],
            'view_link_routes' => ['view_id', 'device_a_id', 'device_b_id', 'manual_route'],
            'resource_sequences' => ['name', 'value'],
        ];
        if ($schemaVersion >= 28) {
            $keys['device_ports'][] = 'vlan';
            $keys['legacy_link_vlans'] = ['link_id', 'vlan'];
        } else {
            $keys['links'][] = 'vlan';
        }
        $pendingVlanIds = [];
        foreach ($keys as $table => $columns) {
            $rows = $this->requireBackupTable($tables, $table);
            if (!array_is_list($rows)) { throw new ApiException("{$table}の一覧形式が不正です", 400); }
            $result[$table] = [];
            foreach ($rows as $row) {
                if (!is_array($row)) { throw new ApiException("{$table}の行形式が不正です", 400); }
                $this->requireExactBackupKeys($row, $columns, $table);
                if ($table === 'device_ports' || $table === 'links') {
                    $row['id'] = $id($row['id'], "$table.id");
                    $row['resource_revision'] = $this->requireJsonInteger($row['resource_revision'], "$table.resource_revision");
                    $maxIds[$table] = max($maxIds[$table], $row['id']);
                    $this->requireExactBackupString($row['memo'], "$table.memo", 1000);
                }
                switch ($table) {
                    case 'device_ports':
                        $deviceId = $row['device_id'] = $id($row['device_id'], 'device_ports.device_id');
                        $name = $this->requireExactBackupString($row['name'], 'device_ports.name', 50, false);
                        if ($schemaVersion >= 28 && !ConnectionSaveService::isValidPortVlan($row['vlan'])) {
                            throw new ApiException('device_ports.vlanは1行・200文字以内で入力してください', 400);
                        }
                        if ($schemaVersion >= 28 && trim($row['vlan']) !== $row['vlan']) {
                            throw new ApiException('device_ports.vlanの前後に空白を含めることはできません', 400);
                        }
                        if (!isset($deviceIds[$deviceId]) || LegacyLinkMigration::normalizePortName($name) !== $name
                            || isset($portOwners[$row['id']]) || isset($portNames[$deviceId][$name])) {
                            throw new ApiException('機器ポートの所属・名前・IDが不正です', 400);
                        }
                        $portOwners[$row['id']] = $deviceId;
                        $portNames[$deviceId][$name] = true;
                        break;
                    case 'links':
                        if (isset($linkIds[$row['id']])) { throw new ApiException('links.idが重複しています', 400); }
                        $linkIds[$row['id']] = true;
                        foreach (['from', 'to'] as $side) {
                            $deviceField = $side . '_id';
                            $portField = $side . '_port_id';
                            $deviceId = $row[$deviceField] = $id($row[$deviceField], "links.$deviceField");
                            if (!isset($deviceIds[$deviceId])) {
                                throw new ApiException('linksが存在しない機器を参照しています', 400);
                            }
                            if ($row[$portField] === null) { continue; }
                            $portId = $row[$portField] = $id($row[$portField], "links.$portField");
                            if (($portOwners[$portId] ?? null) !== $deviceId || isset($occupied[$portId])) {
                                throw new ApiException('接続ポートの所属または占有状態が不正です', 400);
                            }
                            $occupied[$portId] = true;
                        }
                        $a = min($row['from_id'], $row['to_id']);
                        $b = max($row['from_id'], $row['to_id']);
                        if ($a === $b) { throw new ApiException('同一機器間の接続は登録できません', 400); }
                        if ($row['from_port_id'] === null && $row['to_port_id'] === null) {
                            if (isset($unnamedPairs[$a][$b])) { throw new ApiException('ポート未指定の接続が重複しています', 400); }
                            $unnamedPairs[$a][$b] = true;
                        }
                        $pairs[$a][$b] = true;
                        $row['system_id'] = LinkSystemService::normalizeSystemId($row['system_id'], $systems);
                        $this->requireExactBackupString($row['label'], 'links.label', 100);
                        if ($schemaVersion < 28) {
                            $this->requireExactBackupString($row['vlan'], 'links.vlan', 100);
                        }
                        break;
                    case 'view_link_routes':
                    case 'legacy_link_conflicts':
                        $viewId = $row['view_id'] = $id($row['view_id'], "$table.view_id");
                        $a = $row['device_a_id'] = $id($row['device_a_id'], "$table.device_a_id");
                        $b = $row['device_b_id'] = $id($row['device_b_id'], "$table.device_b_id");
                        if ($a >= $b) { throw new ApiException("{$table}の機器ペアが不正です", 400); }
                        if ($table === 'view_link_routes') {
                            if (!isset($viewsById[$viewId], $deviceIds[$a], $deviceIds[$b], $pairs[$a][$b])
                                || ($viewsById[$viewId]['view_type'] ?? '') === 'rack' || isset($routeKeys[$viewId][$a][$b])) {
                                throw new ApiException('ビューの手動経路の参照または重複が不正です', 400);
                            }
                            $routeKeys[$viewId][$a][$b] = true;
                            $row['manual_route'] = LinkRoute::normalize(['route_mode' => 'manual', 'manual_route' => $row['manual_route']])['manual_route'];
                        } else {
                            $legacyId = $row['legacy_link_id'] = $id($row['legacy_link_id'], 'legacy_link_conflicts.legacy_link_id');
                            if (isset($legacyIds[$legacyId]) || isset($linkIds[$legacyId])) {
                                throw new ApiException('移行保留接続のIDが重複しています', 400);
                            }
                            $this->validateBackupLegacyConflict($row);
                            $legacyIds[$legacyId] = true;
                            $maxIds['links'] = max($maxIds['links'], $legacyId);
                            $pairs[$a][$b] = true;
                        }
                        break;
                    case 'resource_sequences':
                        $name = $row['name'];
                        $value = $row['value'];
                        if (!is_string($name) || !isset($maxIds[$name]) || !is_int($value)
                            || $value < $maxIds[$name] || $value > ResourceId::MAX_RESTORE) {
                            throw new ApiException('接続の採番状態が不正です', 400);
                        }
                        unset($maxIds[$name]);
                        break;
                    case 'legacy_link_vlans':
                        $linkId = $row['link_id'];
                        if (!is_int($linkId)) {
                            throw new ApiException('legacy_link_vlans.link_id は整数である必要があります', 400);
                        }
                        $id($linkId, 'legacy_link_vlans.link_id');
                        $vlan = $this->requireExactBackupString($row['vlan'], 'legacy_link_vlans.vlan', 100);
                        if (!self::hasLegacyVlan($vlan) || !isset($linkIds[$linkId]) || isset($pendingVlanIds[$linkId])) {
                            throw new ApiException('未移行VLANの値またはIDが不正です', 400);
                        }
                        $pendingVlanIds[$linkId] = true;
                        break;
                }
                $result[$table][] = $row;
            }
        }
        if ($maxIds !== []) { throw new ApiException('接続の採番状態が不足しています', 400); }
        return $result;
    }

    private function validateBackupLegacyConflict(array $row): void
    {
        $payload = $row['payload'];
        if (!is_array($payload) || !in_array($row['reason'], ['port_collision', 'ambiguous_pair', 'invalid_manual_route'], true)) {
            throw new ApiException('移行保留接続の形式が不正です', 400);
        }
        $this->requireExactBackupKeys($payload, ['id', 'view_id', 'from_id', 'to_id', 'system_id', 'label',
            'from_port', 'to_port', 'vlan', 'memo', 'route_mode', 'manual_route'], 'legacy_link_conflicts.payload');
        foreach (['id', 'view_id', 'from_id', 'to_id', 'system_id'] as $field) {
            if ($field === 'system_id' && $payload[$field] === null) { continue; }
            if (!is_int($payload[$field])) { throw new ApiException("payload.$fieldは整数である必要があります", 400); }
            ResourceId::parse($payload[$field], "payload.$field", ResourceId::MAX_RESTORE);
        }
        if ($payload['id'] !== $row['legacy_link_id'] || $payload['view_id'] !== $row['view_id']
            || min($payload['from_id'], $payload['to_id']) !== $row['device_a_id']
            || max($payload['from_id'], $payload['to_id']) !== $row['device_b_id']
            || !in_array($payload['route_mode'], ['auto', 'manual'], true)
            || !is_array($payload['manual_route']) || !array_is_list($payload['manual_route'])
            || count($payload['manual_route']) > LinkRoute::MAX_POINTS) {
            throw new ApiException('移行保留接続の元データが不正です', 400);
        }
        // A quarantined route can be invalid; keep its original points verbatim.
        foreach (['label' => 100, 'from_port' => 50, 'to_port' => 50, 'vlan' => 100, 'memo' => 1000] as $field => $length) {
            $this->requireExactBackupString($payload[$field], "payload.$field", $length);
        }
    }

    public function validateBackupLinkSystems(array $rows): array
    {
        $systems = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ApiException('link_systemsの行形式が不正です', 400);
            }
            $this->requireExactBackupKeys($row, ['id', 'name', 'color_key', 'resource_revision'], 'link_systems');
            $id = LinkSystemService::positiveInteger($row['id'], 'link_systems.id');
            if (isset($systems[$id])) {
                throw new ApiException('link_systems.idが重複しています', 400);
            }
            $systems[$id] = ['id' => $id] + LinkSystemService::normalizeFields($row) + [
                'resource_revision' => LinkSystemService::positiveInteger($row['resource_revision'], 'link_systems.resource_revision'),
            ];
        }
        return $systems;
    }

    public function validateBackupFloorPlans(
        array $floorPlans,
        array $viewsById,
        array $config = [],
        int $schemaVersion = APP_DATABASE_SCHEMA_VERSION
    ): array {
        $expectedKeys = [
            'view_id', 'stored_name', 'original_name', 'mime_type', 'file_size',
            'image_width', 'image_height', 'x', 'y', 'scale', 'opacity',
            'is_visible', 'revision', 'created_at', 'updated_at', 'sha256',
        ];
        if ($schemaVersion >= 23) {
            $expectedKeys[] = 'rotation';
        }
        $limits = CapacityService::limits($config);
        $maxWidth = max(1, (int)($config['max_floor_plan_width'] ?? 10000));
        $maxHeight = max(1, (int)($config['max_floor_plan_height'] ?? 10000));
        $maxPixels = max(1, (int)($config['max_floor_plan_pixels'] ?? 50000000));

        if (count($floorPlans) > $limits['floor_plans']['max_files']) {
            throw new ApiException(
                'フロア図面の登録数が上限を超えています',
                400
            );
        }

        $result = [];
        $seenViewIds = [];

        foreach ($floorPlans as $row) {
            if (!is_array($row)) {
                throw new ApiException('view_floor_plansの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($row, $expectedKeys, 'view_floor_plans');
            $viewId = $this->requireJsonInteger($row['view_id'], 'view_floor_plans.view_id', 1);

            if (!isset($viewsById[$viewId])) {
                throw new ApiException('view_floor_plansが存在しないビューを参照しています', 400);
            }

            if (($viewsById[$viewId]['view_type'] ?? '') !== 'floor') {
                throw new ApiException('floor以外のビューに図面情報が存在します', 400);
            }

            if (isset($seenViewIds[$viewId])) {
                throw new ApiException('view_floor_plans内でview_idが重複しています', 400);
            }

            $seenViewIds[$viewId] = true;
            $storedName = (string)$row['stored_name'];

            if (preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/', $storedName) !== 1) {
                throw new ApiException('view_floor_plans.stored_nameが不正です', 400);
            }

            $fileSize = $this->requireJsonInteger($row['file_size'], 'view_floor_plans.file_size', 1);

            CapacityService::assertImageEntrySize(
                (int)$fileSize,
                $config,
                '図面ファイル'
            );

            $mimeType = (string)$row['mime_type'];
            if (!in_array($mimeType, ['image/png', 'image/jpeg'], true)) {
                throw new ApiException('図面の画像形式が不正です', 400);
            }
            $declaredWidth = $this->requireJsonInteger(
                $row['image_width'],
                'view_floor_plans.image_width',
                1,
                $maxWidth
            );
            $declaredHeight = $this->requireJsonInteger(
                $row['image_height'],
                'view_floor_plans.image_height',
                1,
                $maxHeight
            );

            if ($declaredWidth * $declaredHeight > $maxPixels) {
                throw new ApiException('図面の総画素数が上限を超えています', 400);
            }
            $fpX     = $this->requireJsonNumber($row['x'], 'x');
            $fpY     = $this->requireJsonNumber($row['y'], 'y');
            $fpScale = $this->requireJsonNumber($row['scale'], 'scale');
            $fpOpacity = $this->requireJsonNumber($row['opacity'], 'opacity');
            $rotation = $schemaVersion >= 23 ? $row['rotation'] : 0;
            if ((!is_int($rotation) && !is_float($rotation)) ||
                !is_finite((float)$rotation) || $rotation < -180 || $rotation > 180) {
                throw new ApiException('view_floor_plans.rotationは-180から180の有限な数値で指定してください', 400);
            }
            $visibleValue = $row['is_visible'];

            if (!in_array($visibleValue, [0, 1, '0', '1', false, true], true)) {
                throw new ApiException('図面の表示設定が不正です', 400);
            }

            $isVisible = ($visibleValue === 1 || $visibleValue === '1' || $visibleValue === true) ? 1 : 0;

            if ($fpX < -100000 || $fpX > 100000 || $fpY < -100000 || $fpY > 100000) {
                throw new ApiException('図面位置は-100000から100000の範囲で指定してください', 400);
            }

            if ($fpScale < 0.05 || $fpScale > 2.0) {
                throw new ApiException('図面倍率は5%から200%の範囲で指定してください', 400);
            }

            if ($fpOpacity < 0.1 || $fpOpacity > 1.0) {
                throw new ApiException('図面の透明度は10%から100%の範囲で指定してください', 400);
            }

            $result[] = [
                'view_id' => $viewId,
                'stored_name' => $storedName,
                'original_name' => $this->requireJsonString($row['original_name'], 'original_name', 255, false),
                'mime_type' => $mimeType,
                'file_size' => (int)$fileSize,
                'image_width' => $declaredWidth,
                'image_height' => $declaredHeight,
                'x' => $fpX,
                ...($schemaVersion >= 23 ? ['rotation' => $rotation] : []),
                'y' => $fpY,
                'scale' => $fpScale,
                'opacity' => $fpOpacity,
                'is_visible' => $isVisible,
                'revision' => $this->requireJsonInteger($row['revision'], 'revision', 1),
                'created_at' => $this->validateBackupTimestamp((string)$row['created_at'], 'created_at', false),
                'updated_at' => $this->validateBackupTimestamp((string)$row['updated_at'], 'updated_at', false),
                'sha256' => $this->validateImageDigest($row['sha256']),
            ];
        }


        return $result;
    }

    public function validateBackupAppMeta(array $appMeta): array
    {
        $expectedKeys = ['meta_key', 'meta_value'];
        $meta = [];

        foreach ($appMeta as $row) {
            if (!is_array($row)) {
                throw new ApiException('app_metaの行形式が不正です', 400);
            }

            $this->requireExactBackupKeys($row, $expectedKeys, 'app_meta');

            $key = (string)($row['meta_key'] ?? '');
            $val = (string)($row['meta_value'] ?? '');

            if (in_array($key, ['data_revision', 'monitor_revision', 'last_saved_at', 'last_monitored_at'], true)) {
                $meta[$key] = $val;
            }
        }

        return $meta;
    }

    /** Validate suppression state against the devices and shared links it applies to. */
    public function validateBackupQualityNotApplicable(array $rows, array $devicesById, array $links): void
    {
        if (!array_is_list($rows)) {
            throw new ApiException('quality_not_applicableの一覧形式が不正です', 400);
        }
        if ($rows === []) { return; }

        $linksById = array_column($links, null, 'id');
        $deviceFields = $linkFields = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new ApiException('quality_not_applicableの行形式が不正です', 400);
            }
            $this->requireExactBackupKeys($row, ['device_id', 'link_id', 'field'], 'quality_not_applicable');
            $deviceId = $row['device_id'];
            $linkId = $row['link_id'];
            $field = $row['field'];
            if (!is_int($deviceId) || $deviceId < 1 || $deviceId > ResourceId::MAX_RESTORE || !isset($devicesById[$deviceId])) {
                throw new ApiException('quality_not_applicable.device_idが不正です', 400);
            }
            if ($linkId === null) {
                if (!in_array($field, QualityNotApplicable::DEVICE_FIELDS, true)
                    || !QualityNotApplicable::isMissing($devicesById[$deviceId], $field)) {
                    throw new ApiException('設定不要の機器項目が不正か、入力済みです', 400);
                }
                if (isset($deviceFields[$deviceId][$field])) {
                    throw new ApiException('設定不要の機器項目が重複しています', 400);
                }
                $deviceFields[$deviceId][$field] = true;
                continue;
            }
            if (!is_int($linkId) || $linkId < 1 || $linkId > ResourceId::MAX_RESTORE || !isset($linksById[$linkId])) {
                throw new ApiException('quality_not_applicable.link_idが不正です', 400);
            }
            $link = $linksById[$linkId];
            if (!in_array($field, QualityNotApplicable::LINK_FIELDS, true)
                || $link[$field === 'from_port' ? 'from_id' : 'to_id'] !== $deviceId
                || !QualityNotApplicable::isMissing($link, $field)) {
                throw new ApiException('設定不要の接続端点が不正か、ポートが指定済みです', 400);
            }
            if (isset($linkFields[$linkId][$field])) {
                throw new ApiException('設定不要の接続端点が重複しています', 400);
            }
            $linkFields[$linkId][$field] = true;
        }
    }

    public function validateCompleteBackupRestoreData(
        array $tables,
        array $config = [],
        int $schemaVersion = APP_DATABASE_SCHEMA_VERSION
    ): array
    {
        if (!BackupCompatibilityPolicy::isSupportedSchema($schemaVersion)) {
            throw new ApiException('未対応の構成スキーマです', 400);
        }
        $limits = CapacityService::limits($config);
        $this->requireExactBackupKeys($tables, array_merge(['views', 'devices', 'device_monitor_status',
            'device_placements', 'links', 'link_systems', 'canvas_notes', 'view_floor_plans', 'device_images', 'app_meta'],
            $schemaVersion >= 12 ? ['rack_settings', 'rack_mounts'] : [],
            $schemaVersion >= 15 ? ['rack_shelves', 'rack_shelf_devices'] : [],
            $schemaVersion >= 16 ? ['floor_rack_placements'] : [],
            $schemaVersion >= 17 ? ['device_ip_addresses'] : [],
            $schemaVersion >= 18 ? ['address_spaces', 'ip_segments'] : [],
            $schemaVersion >= 19 ? ['change_history'] : [],
            $schemaVersion >= 20 ? ['device_configs', 'device_config_states'] : [],
            $schemaVersion >= 24 ? ['buildings', 'floors'] : [],
            $schemaVersion >= 27 ? ['device_ports', 'view_link_routes', 'legacy_link_conflicts', 'resource_sequences'] : [],
            $schemaVersion >= 28 ? ['legacy_link_vlans'] : [],
            $schemaVersion >= 29 ? ['quality_not_applicable'] : []), 'テーブル');
        $this->validateRestoreIds($tables, $schemaVersion);
        $notes = $this->requireBackupTable($tables, 'canvas_notes');
        foreach ($notes as $row) {
            if (!is_array($row)) {
                throw new ApiException('canvas_notesの行形式が不正です', 400);
            }
            $this->requireExactBackupKeys($row, CanvasNote::COLUMNS, 'canvas_notes');
        }
        $views = $this->requireBackupTable($tables, 'views');
        $devices = $this->requireBackupTable($tables, 'devices');
        $monitorStatuses = $this->requireBackupTable($tables, 'device_monitor_status');
        $placements = $this->requireBackupTable($tables, 'device_placements');
        $links = $this->requireBackupTable($tables, 'links');
        $floorPlans = $this->requireBackupTable($tables, 'view_floor_plans');
        $deviceImages = $this->requireBackupTable($tables, 'device_images');
        $appMeta = $this->requireBackupTable($tables, 'app_meta');
        $validatedSystems = $this->validateBackupLinkSystems($this->requireBackupTable($tables, 'link_systems'));

        $validatedViews = $this->validateBackupViews($views, $config, $schemaVersion);
        if ($schemaVersion >= 24) {
            BuildingHierarchyService::validateBackupRows(
                $this->requireBackupTable($tables, 'buildings'),
                $this->requireBackupTable($tables, 'floors'),
                $views,
                $schemaVersion >= 26
            );
        }
        $validatedDevices = $this->validateBackupDevices($devices, $schemaVersion);
        if ($schemaVersion >= 25) {
            $floorIds = array_fill_keys(array_column($tables['floors'], 'id'), true);
            foreach ($validatedDevices as $device) { BuildingHierarchyService::normalizeFloorId($device['floor_id'], $floorIds); }
        }
        $deviceIds = array_fill_keys(array_keys($validatedDevices), true);

        $validatedStatuses = $this->validateBackupMonitorStatuses($monitorStatuses, $deviceIds);
        $validatedPlacements = $this->validateBackupPlacements($placements, $deviceIds, $validatedViews);
        $connections = $schemaVersion >= 27
            ? $this->validateBackupConnectionTables($tables, $deviceIds, $validatedViews, $validatedSystems, $schemaVersion)
            : ['links' => $this->validateBackupLinks($links, $deviceIds, $validatedViews, $validatedPlacements, $validatedSystems)];
        $notApplicableRows = $schemaVersion >= 29 ? $this->requireBackupTable($tables, 'quality_not_applicable') : [];
        $this->validateBackupQualityNotApplicable($notApplicableRows, $validatedDevices, $connections['links']);
        $validatedNotes = CanvasNote::normalizeRows($notes, $validatedViews);
        $validatedFloorPlans = $this->validateBackupFloorPlans(
            $floorPlans,
            $validatedViews,
            $config,
            $schemaVersion
        );
        $validatedDeviceImages = $this->validateBackupDeviceImages(
            $deviceImages,
            $deviceIds,
            $config
        );
        $validatedMeta = $this->validateBackupAppMeta($appMeta);
        $rackSettings = [];
        $rackMounts = [];
        $rackShelves = $schemaVersion >= 15 ? $this->requireBackupTable($tables, 'rack_shelves') : [];
        $rackShelfDevices = $schemaVersion >= 15 ? $this->requireBackupTable($tables, 'rack_shelf_devices') : [];
        foreach (['rack_shelves' => $rackShelves, 'rack_shelf_devices' => $rackShelfDevices] as $table => $rows) {
            $keys = $table === 'rack_shelves'
                ? ['id', 'view_id', 'name', 'face', 'start_u', 'height_u', 'depth']
                : ['device_id', 'shelf_id', 'sort_order'];
            foreach ($rows as $row) {
                if (!is_array($row)) { throw new ApiException("{$table}の行形式が不正です", 400); }
                $this->requireExactBackupKeys($row, $keys, $table);
                foreach ($table === 'rack_shelves' ? ['id', 'view_id'] : ['device_id', 'shelf_id'] as $field) {
                    ResourceId::parse($row[$field] ?? null, "{$table}.{$field}", ResourceId::MAX_RESTORE);
                }
            }
        }
        if ($schemaVersion >= 12) {
            $rackSettings = $this->requireBackupTable($tables, 'rack_settings');
            $rackMounts = $this->requireBackupTable($tables, 'rack_mounts');
            foreach ($rackSettings as $row) {
                if (!is_array($row)) { throw new ApiException('rack_settingsの行形式が不正です', 400); }
                $this->requireExactBackupKeys($row, ['view_id', 'total_u', 'location'], 'rack_settings');
            }
            foreach ($rackMounts as $row) {
                if (!is_array($row)) { throw new ApiException('rack_mountsの行形式が不正です', 400); }
                $this->requireExactBackupKeys($row, array_merge(
                    ['device_id', 'view_id', 'face', 'start_u', 'height_u', 'width_slot'],
                    $schemaVersion >= 14 ? ['depth'] : []
                ), 'rack_mounts');
            }
            [$rackSettings, $rackMounts, $rackShelves, $rackShelfDevices] = \Netarium\Services\Topology\RackLayout::validate(
                $rackSettings, $rackMounts, $validatedViews, $validatedDevices, $rackShelves, $rackShelfDevices
            );
            foreach (array_merge($validatedPlacements, $schemaVersion < 27 ? $connections['links'] : [], $validatedFloorPlans) as $row) {
                if (($validatedViews[$row['view_id']]['view_type'] ?? '') === 'rack') {
                    throw new ApiException('ラックビューにXY配置・配線・図面は保存できません', 400);
                }
            }
        }
        $floorRacks = $schemaVersion >= 16 ? $this->requireBackupTable($tables, 'floor_rack_placements') : [];
        foreach ($floorRacks as $row) {
            if (!is_array($row)) { throw new ApiException('ラック配置の行形式が不正です', 400); }
            $this->requireExactBackupKeys($row, ['floor_view_id', 'rack_view_id', 'x', 'y'], 'floor_rack_placements');
            foreach (['floor_view_id', 'rack_view_id'] as $field) {
                ResourceId::parse($row[$field], "floor_rack_placements.{$field}", ResourceId::MAX_RESTORE);
            }
        }
        $floorRacks = \Netarium\Services\Topology\FloorRackPlacement::normalizeRows($floorRacks, $validatedViews);


        return [
            'views' => array_values($validatedViews),
            'devices' => array_values($validatedDevices),
            'device_monitor_status' => $validatedStatuses,
            'device_placements' => $validatedPlacements,
            ...$connections,
            'link_systems' => array_values($validatedSystems),
            'canvas_notes' => $validatedNotes,
            'view_floor_plans' => $validatedFloorPlans,
            'device_images' => $validatedDeviceImages,
            'app_meta' => $validatedMeta,
            ...($schemaVersion >= 12 ? ['rack_settings' => $rackSettings, 'rack_mounts' => $rackMounts] : []),
            ...($schemaVersion >= 15 ? ['rack_shelves' => $rackShelves, 'rack_shelf_devices' => $rackShelfDevices] : []),
            ...($schemaVersion >= 16 ? ['floor_rack_placements' => $floorRacks] : []),
            ...($schemaVersion >= 17 ? ['device_ip_addresses' => $this->validateBackupDeviceIpAddresses(
                $this->requireBackupTable($tables, 'device_ip_addresses'), $validatedDevices, $schemaVersion
            )] : []),
            ...($schemaVersion >= 18 ? $this->validateBackupIpManagement(
                $this->requireBackupTable($tables, 'address_spaces'),
                $this->requireBackupTable($tables, 'ip_segments'),
                $validatedDevices, $this->requireBackupTable($tables, 'device_ip_addresses'), $schemaVersion
            ) : []),
            ...($schemaVersion >= 19 ? ['change_history' => ChangeHistoryService::validateBackupRows(
                $this->requireBackupTable($tables, 'change_history')
            )] : []),
            ...($schemaVersion >= 20 ? DeviceConfigService::validateBackupRows(
                $this->requireBackupTable($tables, 'device_configs'),
                $this->requireBackupTable($tables, 'device_config_states'),
                array_keys($validatedDevices),
                $limits['device_configs']['max_total_bytes'] ?? DeviceConfigService::DEFAULT_MAX_TOTAL_BYTES
            ) : []),
            ...($schemaVersion >= 24 ? [
                'buildings' => $tables['buildings'],
                'floors' => $tables['floors'],
            ] : []),
            ...($schemaVersion >= 29 ? ['quality_not_applicable' => $notApplicableRows] : []),
        ];
    }

    public function validateBackupSummary(array $tables, array $manifest): void
    {
        $mapping = ['views' => 'views', 'devices' => 'devices', 'placements' => 'device_placements',
            'links' => 'links', 'link_systems' => 'link_systems', 'canvas_notes' => 'canvas_notes',
            'floor_plans' => 'view_floor_plans', 'device_images' => 'device_images'];
        if ($manifest['schema_version'] >= 12) {
            $mapping += ['rack_settings' => 'rack_settings', 'rack_mounts' => 'rack_mounts'];
        }
        if ($manifest['schema_version'] >= 15) {
            $mapping += ['rack_shelves' => 'rack_shelves', 'rack_shelf_devices' => 'rack_shelf_devices'];
        }
        if ($manifest['schema_version'] >= 16) {
            $mapping += ['floor_rack_placements' => 'floor_rack_placements'];
        }
        if ($manifest['schema_version'] >= 17) {
            $mapping += ['device_ip_addresses' => 'device_ip_addresses'];
        }
        if ($manifest['schema_version'] >= 18) {
            $mapping += ['address_spaces' => 'address_spaces', 'ip_segments' => 'ip_segments'];
        }
        if ($manifest['schema_version'] >= 19) {
            $mapping += ['change_history' => 'change_history'];
        }
        if ($manifest['schema_version'] >= 20) {
            $mapping += ['device_configs' => 'device_configs', 'device_config_states' => 'device_config_states'];
        }
        if ($manifest['schema_version'] >= 24) {
            $mapping += ['buildings' => 'buildings', 'floors' => 'floors'];
        }
        if ($manifest['schema_version'] >= 27) {
            foreach (['device_ports', 'view_link_routes', 'legacy_link_conflicts', 'resource_sequences'] as $table) {
                $mapping[$table] = $table;
            }
        }
        if ($manifest['schema_version'] >= 28) {
            $mapping['legacy_link_vlans'] = 'legacy_link_vlans';
        }
        if ($manifest['schema_version'] >= 29) {
            $mapping['quality_not_applicable'] = 'quality_not_applicable';
        }
        foreach ($mapping as $key => $table) {
            if (($manifest['summary'][$key] ?? null) !== count($this->requireBackupTable($tables, $table))) {
                throw new ApiException('マニフェストの件数が一致しません: ' . $key, 400);
            }
        }
        if (($manifest['summary']['files'] ?? null) !== count($manifest['files'])
            || ($manifest['summary']['total_bytes'] ?? null) !== array_sum(array_column($manifest['files'], 'size'))) {
            throw new ApiException('マニフェストの合計が一致しません', 400);
        }
    }

    public function convertBackupRestoreData(array $tables, int $sourceSchemaVersion, array $config = []): array
    {
        // Validate the source contract without adding fields or rewriting metadata.
        $source = $this->validateCompleteBackupRestoreData($tables, $config, $sourceSchemaVersion);
        if ($sourceSchemaVersion === APP_DATABASE_SCHEMA_VERSION) { return $source; }
        if ($sourceSchemaVersion === 11) {
            $tables['rack_settings'] = [];
            $tables['rack_mounts'] = [];
        }
        if (in_array($sourceSchemaVersion, [12, 13], true)) {
            foreach ($tables['rack_mounts'] as &$mount) {
                $mount['depth'] = 'half';
            }
            unset($mount);
        }
        if ($sourceSchemaVersion < 15) {
            $tables['rack_shelves'] = [];
            $tables['rack_shelf_devices'] = [];
        }
        if ($sourceSchemaVersion < 16) {
            $tables['floor_rack_placements'] = [];
        }
        if ($sourceSchemaVersion < 17) {
            $tables['device_ip_addresses'] = [];
        }
        if ($sourceSchemaVersion < 18) {
            $tables['address_spaces'] = [];
            $tables['ip_segments'] = [];
            foreach ($tables['devices'] as &$device) { $device['ip_segment_id'] = null; }
            unset($device);
            foreach ($tables['device_ip_addresses'] as &$address) { $address['segment_id'] = null; }
            unset($address);
        }
        if ($sourceSchemaVersion < 19) {
            $tables['change_history'] = [];
        }
        if ($sourceSchemaVersion < 20) {
            $tables['device_configs'] = [];
            $tables['device_config_states'] = [];
        }
        if ($sourceSchemaVersion < 21) {
            foreach ($tables['address_spaces'] as &$space) { $space['ping_reachability'] = 'unset'; }
            unset($space);
        }
        if ($sourceSchemaVersion < 23) {
            foreach ($tables['view_floor_plans'] as &$floorPlan) { $floorPlan['rotation'] = 0; }
            unset($floorPlan);
        }
        if ($sourceSchemaVersion < 24) {
            $tables['buildings'] = [];
            $tables['floors'] = [];
            foreach ($tables['views'] as &$view) { $view['floor_id'] = null; }
            unset($view);
        }
        if ($sourceSchemaVersion < 25) {
            foreach ($tables['devices'] as &$device) { $device['floor_id'] = null; }
            unset($device);
            \Netarium\Services\Topology\LegacyHierarchyMigration::convert($tables);
        }
        if ($sourceSchemaVersion < 26 && APP_DATABASE_SCHEMA_VERSION >= 26) {
            foreach ($tables['buildings'] as &$building) { $building['building_view_enabled'] = 1; }
            unset($building);
        }
        if ($sourceSchemaVersion < 27 && APP_DATABASE_SCHEMA_VERSION >= 27) {
            foreach ($tables['views'] as &$view) { $view['show_connections'] = 1; }
            unset($view);
            $converted = LegacyLinkMigration::convert($source['links']);
            $counts = $converted['counts'];
            if ($counts['total'] !== count($source['links']) || $counts['converted'] + $counts['held'] !== $counts['total']
                || $counts['held'] !== count($converted['legacy_link_conflicts'])) {
                throw new RuntimeException('旧配線の移行件数が一致しません');
            }
            unset($converted['counts']);
            foreach (['device_ports', 'links'] as $table) {
                foreach ($converted[$table] as &$row) { $row['resource_revision'] = 1; }
                unset($row);
            }
            $tables = array_replace($tables, $converted);
            $tables['resource_sequences'] = [
                ['name' => 'device_ports', 'value' => max([0, ...array_column($tables['device_ports'], 'id')])],
                ['name' => 'links', 'value' => max([0, ...array_column($source['links'], 'id')])],
            ];
        }
        if ($sourceSchemaVersion < 28 && APP_DATABASE_SCHEMA_VERSION >= 28) {
            $linksWithVlan = $sourceSchemaVersion === 27 ? $source['links'] : $tables['links'];
            $tables['legacy_link_vlans'] = self::pendingLegacyLinkVlans($linksWithVlan);
            foreach ($tables['links'] as &$link) { unset($link['vlan']); }
            unset($link);
            foreach ($tables['device_ports'] as &$port) { $port['vlan'] = ''; }
            unset($port);
        }
        if ($sourceSchemaVersion < 29 && APP_DATABASE_SCHEMA_VERSION >= 29) {
            $tables['quality_not_applicable'] = [];
        }
        return $this->validateCompleteBackupRestoreData($tables, $config, APP_DATABASE_SCHEMA_VERSION);
    }

    private static function hasLegacyVlan(string $vlan): bool
    {
        // Match the explicit SQLite trim character set; preserve the original value.
        return trim($vlan, "\t\n\v\f\r ") !== '';
    }

    /** Build the v28 pending rows from already validated v27 connections. */
    public static function pendingLegacyLinkVlans(array $links): array
    {
        $pending = [];
        foreach ($links as $link) {
            if (self::hasLegacyVlan($link['vlan'])) {
                $pending[] = ['link_id' => $link['id'], 'vlan' => $link['vlan']];
            }
        }
        return $pending;
    }

    private function validateImageDigest(mixed $value): string
    {
        if (!is_string($value) || ($value !== '' && preg_match('/\A[a-f0-9]{64}\z/', $value) !== 1)) {
            throw new ApiException('画像のSHA-256が不正です', 400);
        }
        return $value;
    }

    private function resolveImageReferences(array &$data, array $config): array
    {
        $report = ['matched' => 0, 'missing' => 0, 'mismatched' => 0, 'unreferenced' => 0, 'items' => []];
        $fingerprints = [];
        foreach (['view_floor_plans' => 'floor_plan_directory', 'device_images' => 'device_image_directory'] as $table => $directoryKey) {
            $directory = (string)$config[$directoryKey];
            $matched = [];
            $referenced = [];
            foreach ($data[$table] as $row) {
                $name = $row['stored_name'];
                $path = $directory . DIRECTORY_SEPARATOR . $name;
                $reason = !is_file($path) ? 'missing' : 'mismatched';
                if ($row['sha256'] !== '' && $this->matchesImageAttributes($row, $path)) {
                    $hash = @hash_file('sha256', $path);
                    if (is_string($hash) && hash_equals($row['sha256'], $hash)) {
                        $reason = 'matched';
                        $matched[] = $row;
                        $referenced[$name] = true;
                    }
                }
                $report[$reason]++;
                if ($reason !== 'matched') {
                    $report['items'][] = [
                        'kind' => $table,
                        'id' => $row[$table === 'view_floor_plans' ? 'view_id' : 'device_id'],
                        'stored_name' => $name,
                        'reason' => $reason,
                    ];
                }
                $fingerprints[] = [$table, $name, $row['sha256'], $reason];
            }
            $data[$table] = $matched;
            // 認識できる保存名の実ファイルだけを数える。削除・移動はしない。
            foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
                if (preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/', $name) === 1
                    && is_file($directory . DIRECTORY_SEPARATOR . $name) && !isset($referenced[$name])) {
                    $report['unreferenced']++;
                }
            }
        }
        $report['fingerprint'] = hash('sha256', json_encode($fingerprints, JSON_THROW_ON_ERROR));
        return $report;
    }

    private function validateRestoreIds(array $tables, int $schemaVersion = APP_DATABASE_SCHEMA_VERSION): void
    {
        foreach ([
            'views' => ['id'],
            'devices' => ['id'],
            'device_placements' => ['id', 'device_id', 'view_id'],
            'links' => $schemaVersion < 27 ? ['id', 'view_id', 'from_id', 'to_id', 'system_id'] : ['id', 'from_id', 'to_id', 'system_id'],
            'link_systems' => ['id'],
            'canvas_notes' => ['id', 'view_id'],
            'device_images' => ['id', 'device_id'],
            'device_monitor_status' => ['device_id'],
            'view_floor_plans' => ['view_id'],
        ] as $table => $fields) {
            foreach ($this->requireBackupTable($tables, $table) as $row) {
                if (!is_array($row)) {
                    throw new ApiException("{$table}の行形式が不正です", 400);
                }
                foreach ($fields as $field) {
                    if ($table === 'links' && $field === 'system_id' && ($row[$field] ?? null) === null) {
                        continue;
                    }
                    ResourceId::parse($row[$field] ?? null, "{$table}.{$field}", ResourceId::MAX_RESTORE);
                }
            }
        }
        foreach (['buildings' => ['id'], 'floors' => ['id', 'building_id', 'representative_view_id'],
            'views' => ['floor_id'], 'devices' => ['floor_id']] as $table => $fields) {
            foreach ($tables[$table] ?? [] as $row) {
                if (!is_array($row)) { throw new ApiException("{$table}の行形式が不正です", 400); }
                foreach ($fields as $field) {
                    if (($row[$field] ?? null) !== null) {
                        ResourceId::parse($row[$field], "{$table}.{$field}", ResourceId::MAX_RESTORE);
                    }
                }
            }
        }
    }

    private function validateRestoreIdState(): void
    {
        $sequences = $this->db->query('SELECT name, value FROM resource_sequences')->fetchAll(PDO::FETCH_KEY_PAIR);
        $sqliteSequences = $this->db->query('SELECT name, seq FROM sqlite_sequence')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ([
            'devices' => 'devices', 'views' => 'views', 'placements' => 'device_placements',
            'links' => 'links', 'canvas_notes' => 'canvas_notes', 'link_systems' => 'link_systems',
            'device_ports' => 'device_ports',
            'device_images' => 'device_images',
            'rack_shelves' => 'rack_shelves',
            'address_spaces' => 'address_spaces', 'ip_segments' => 'ip_segments',
            'change_history' => 'change_history',
            'device_configs' => 'device_configs',
            'buildings' => 'buildings', 'floors' => 'floors',
        ] as $name => $table) {
            $counter = in_array($name, ['device_images', 'address_spaces', 'ip_segments', 'change_history', 'device_configs'], true)
                ? ($sqliteSequences[$name] ?? 0) : ($sequences[$name] ?? null);
            $currentMax = $this->db->query("SELECT COALESCE(MAX(id), 0) FROM {$table}")->fetchColumn();
            if (!is_int($counter) || $counter < 0 || $counter > ResourceId::MAX_RESTORE ||
                !is_int($currentMax) || $currentMax > ResourceId::MAX_RESTORE) {
                throw new ApiException("{$table}のIDに後続採番の余地がありません。管理者に連絡してください", 400);
            }
        }
    }

    public function getBackupRestoreSigningKey(): string
    {
        return hash(
            'sha256',
            __FILE__ . '|backup-restore|' . currentUserId() . '|' . currentUsername()
        );
    }

    public function createBackupRestoreSignature(
        string $token,
        string $userId,
        string $zipHash,
        int $dataRevision,
        int $monitorRevision,
        int $sourceDataRevision,
        int $sourceMonitorRevision,
        int $expiresAt,
        ?string $sourceQualityFingerprint = null
    ): string {
        $payload = implode('|', [
            $token,
            $userId,
            $zipHash,
            (string)$dataRevision,
            (string)$monitorRevision,
            (string)$sourceDataRevision,
            (string)$sourceMonitorRevision,
            (string)$expiresAt,
        ]);
        // 旧プレビューの署名は検証できるが、比較元の指紋がないため復元には使えない。
        if ($sourceQualityFingerprint !== null) {
            $payload .= '|' . $sourceQualityFingerprint;
        }
        return hash_hmac('sha256', $payload, $this->getBackupRestoreSigningKey());
    }

    public function previewBackupRestore(array $upload, array $config): array
    {
        $workspace = new RestoreWorkspace($config);
        try {
            $workspace->cleanupExpired();
            return $this->previewBackupRestoreLocked($upload, $config, $workspace);
        } finally {
            $workspace->release();
        }
    }

    private function previewBackupRestoreLocked(array $upload, array $config, RestoreWorkspace $workspace): array
    {
        $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($uploadError !== UPLOAD_ERR_OK) {
            $message = match ($uploadError) {
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE => 'バックアップZIPがアップロード上限を超えています',
                UPLOAD_ERR_PARTIAL => 'バックアップZIPのアップロードが完了しませんでした',
                UPLOAD_ERR_NO_FILE => '復元するバックアップZIPを選択してください',
                UPLOAD_ERR_NO_TMP_DIR => 'PHPのアップロード一時領域がありません',
                UPLOAD_ERR_CANT_WRITE => 'アップロードファイルを書き込めません',
                default => 'バックアップZIPをアップロードできませんでした',
            };

            throw new ApiException($message, 400);
        }

        $temporaryPath = (string)($upload['tmp_name'] ?? '');

        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new ApiException('アップロードされたZIPを確認できません', 400);
        }

        $limits = CapacityService::limits($config);
        $size = (int)($upload['size'] ?? 0);
        $maxBytes = $limits['backup']['max_zip_bytes'];

        if ($size <= 0 || $size > $maxBytes) {
            throw new ApiException(
                'バックアップZIPは' . CapacityService::formatBytes($maxBytes) . '以下にしてください',
                400
            );
        }

        $originalName = (new FloorPlanService($this->db))->sanitizeOriginalFilename(
            (string)($upload['name'] ?? 'backup.zip')
        );

        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip') {
            throw new ApiException('拡張子.zipのファイルを選択してください', 400);
        }

        $root = $this->prepareWritableDirectory(
            (string)$config['backup_restore_directory'],
            'バックアップ復元一時保存先'
        );
        // 移動・展開より先に、既存保持量と今回のZIP／展開量を検査する。
        $archiveSummary = $this->inspectBackupZip($temporaryPath, $config);
        $userId = (string)currentUserId();
        $lease = ['user_id' => $userId, 'expires_at' => time() + max(60, (int)($config['backup_restore_ttl_seconds'] ?? 600))];
        $leaseJson = json_encode($lease, JSON_THROW_ON_ERROR);
        $workspace->assertCanAdd($userId, (int)$archiveSummary['zip_bytes'] + $archiveSummary['uncompressed_bytes'] + strlen($leaseJson));
        CapacityService::requireFreeSpace(
            $root,
            (int)$archiveSummary['zip_bytes'] + $archiveSummary['uncompressed_bytes'] + $limits['workspace_reserve_bytes'],
            'バックアップ復元作業領域'
        );

        $token = bin2hex(random_bytes(32));
        $workDirectory = $root . DIRECTORY_SEPARATOR . $token;

        if (!mkdir($workDirectory, 0700, true)) {
            throw new ApiException('バックアップ復元作業領域を作成できません', 500);
        }

        try {
            if (file_put_contents($workDirectory . DIRECTORY_SEPARATOR . 'workspace.json', $leaseJson, LOCK_EX) !== strlen($leaseJson)) {
                throw new RuntimeException('復元作業領域の期限情報を書き込めません');
            }
            $uploadedZip = $workDirectory . DIRECTORY_SEPARATOR . 'upload.zip';

            if (!move_uploaded_file($temporaryPath, $uploadedZip)) {
                throw new ApiException('バックアップZIPを一時保存できません', 500);
            }


            CapacityService::requireFreeSpace(
                $workDirectory,
                $archiveSummary['uncompressed_bytes'] +
                $limits['workspace_reserve_bytes'],
                'バックアップ復元作業領域'
            );

            $extractDirectory = $workDirectory . DIRECTORY_SEPARATOR . 'extracted';

            if (!mkdir($extractDirectory, 0700, true)) {
                throw new RuntimeException('ZIP展開領域を作成できません');
            }

            $extractedFiles = $this->extractValidatedBackupZip($uploadedZip, $extractDirectory, $config);

            $manifestData = $this->readBackupJsonFile(
                $extractedFiles['manifest.json']['absolute_path'],
                'manifest.json'
            );

            $this->validateBackupManifest(
                $manifestData,
                $extractedFiles,
                (string)($config['application_version'] ?? '1.0.0')
            );

            $rawDoc = $this->readBackupJsonFile(
                $extractedFiles['data/netarium.json']['absolute_path'],
                'data/netarium.json'
            );

            $tables = $this->validateBackupDataDocument($rawDoc);
            $this->validateBackupSummary($tables, $manifestData);
            $validatedData = $this->convertBackupRestoreData($tables, $manifestData['schema_version'], $config);
            $this->validateRestoreIdState();
            $imageResolution = $this->resolveImageReferences($validatedData, $config);
            $incomingImageBytes = 0;

            foreach ($validatedData['view_floor_plans'] as $floorPlan) {
                $incomingImageBytes += (int)$floorPlan['file_size'];
            }
            foreach ($validatedData['device_images'] as $deviceImage) {
                $incomingImageBytes += (int)$deviceImage['file_size'];
            }

            $incomingImageUsage = CapacityService::imageUsage(
                count($validatedData['view_floor_plans']) + count($validatedData['device_images']),
                $incomingImageBytes,
                $config
            );
            $currentImageUsage = $this->getImageStorageUsage($config);
            $backupUsage = CapacityService::backupUsage(
                $archiveSummary['files'],
                $archiveSummary['uncompressed_bytes'],
                (int)$archiveSummary['zip_bytes'],
                $incomingImageUsage['files'],
                $incomingImageUsage['bytes'],
                $config
            );
            $capacityWarnings = array_values(array_unique(array_merge(
                $incomingImageUsage['warnings'],
                $currentImageUsage['warnings'],
                $backupUsage['warnings']
            )));

            $zipHash = hash_file('sha256', $uploadedZip);

            if ($zipHash === false) {
                throw new RuntimeException('ZIPハッシュを計算できません');
            }

            $ttl = max(60, (int)($config['backup_restore_ttl_seconds'] ?? 600));
            $expiresAt = time() + $ttl;
            $userId = (string)currentUserId();
            $sourceDataRevision = $this->appMetaRepo->getDataRevision();
            $sourceMonitorRevision = $this->appMetaRepo->getMonitorRevision();
            $sourceQualityFingerprint = $this->qualityNotApplicableFingerprint();
            $dataRevision = max(1, (int)($validatedData['app_meta']['data_revision'] ?? '1'));
            $monitorRevision = max(1, (int)($validatedData['app_meta']['monitor_revision'] ?? '1'));

            $signature = $this->createBackupRestoreSignature(
                $token,
                $userId,
                $zipHash,
                $dataRevision,
                $monitorRevision,
                $sourceDataRevision,
                $sourceMonitorRevision,
                $expiresAt,
                $sourceQualityFingerprint
            );

            $capacity = [
                'incoming_images' => $incomingImageUsage,
                'current_images' => $currentImageUsage,
                'backup' => $backupUsage,
                'warnings' => $capacityWarnings,
                'near_limit' => $capacityWarnings !== [],
            ];
            $previewMeta = [
                'token' => $token,
                'user_id' => $userId,
                'username' => currentUsername(),
                'original_name' => $originalName,
                'zip_size' => (int)$archiveSummary['zip_bytes'],
                'zip_hash' => $zipHash,
                'data_revision' => $dataRevision,
                'monitor_revision' => $monitorRevision,
                'source_data_revision' => $sourceDataRevision,
                'source_monitor_revision' => $sourceMonitorRevision,
                'source_quality_fingerprint' => $sourceQualityFingerprint,
                'expires_at' => $expiresAt,
                'signature' => $signature,
                'manifest' => $manifestData,
                'archive_summary' => $archiveSummary,
                'capacity' => $capacity,
                'image_resolution' => $imageResolution,
                'rack_removal' => $this->rackRemovalPreview($validatedData),
            ];

            $previewJson = json_encode(
                $previewMeta,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
            );
            // プレビュー情報も実バイト数を含める。上限を超える書込みは行わない。
            $finalLeaseJson = json_encode(['user_id' => $userId, 'expires_at' => $expiresAt], JSON_THROW_ON_ERROR);
            $workspace->assertCanAdd($userId, strlen($previewJson) + max(0, strlen($finalLeaseJson) - strlen($leaseJson)), 0);
            if (file_put_contents($workDirectory . DIRECTORY_SEPARATOR . 'workspace.json', $finalLeaseJson, LOCK_EX) !== strlen($finalLeaseJson) ||
                file_put_contents($workDirectory . DIRECTORY_SEPARATOR . 'preview.json', $previewJson, LOCK_EX) !== strlen($previewJson)) {
                throw new RuntimeException('復元プレビューを書き込めません');
            }

            return [
                'ok' => true,
                'restore_token' => $token,
                'expires_at' => date(DATE_ATOM, $expiresAt),
                'backup' => [
                    'name' => $originalName,
                    'created_at' => $manifestData['created_at'] ?? null,
                    'application_version' => $manifestData['application_version'] ?? null,
                    'counts' => [
                        'views' => count($validatedData['views']),
                        'buildings' => count($validatedData['buildings']),
                        'floors' => count($validatedData['floors']),
                        'devices' => count($validatedData['devices']),
                        'device_monitor_status' => count($validatedData['device_monitor_status']),
                        'device_placements' => count($validatedData['device_placements']),
                        'links' => count($validatedData['links']),
                        'device_ports' => count($validatedData['device_ports']),
                        'view_link_routes' => count($validatedData['view_link_routes']),
                        'legacy_link_conflicts' => count($validatedData['legacy_link_conflicts']),
                        'legacy_link_vlans' => count($validatedData['legacy_link_vlans']),
                        'quality_not_applicable' => count($validatedData['quality_not_applicable']),
                        'link_systems' => count($validatedData['link_systems']),
                        'canvas_notes' => count($validatedData['canvas_notes']),
                        'floor_plans' => count($validatedData['view_floor_plans']),
                        'device_images' => count($validatedData['device_images']),
                        'rack_settings' => count($validatedData['rack_settings']),
                        'rack_mounts' => count($validatedData['rack_mounts']),
                        'rack_shelves' => count($validatedData['rack_shelves']),
                        'rack_shelf_devices' => count($validatedData['rack_shelf_devices']),
                        'floor_rack_placements' => count($validatedData['floor_rack_placements']),
                    ],
                ],
                'capacity' => $capacity,
                'image_resolution' => $imageResolution,
                'rack_removal' => $previewMeta['rack_removal'],
                'can_restore' => true,
                'message' => $capacityWarnings === []
                    ? '検証に成功しました。内容を確認して復元を実行してください。'
                    : '検証に成功しました。容量上限に近いため、空き容量と運用条件を確認して復元してください。',
            ];
        } catch (Throwable $e) {
            $this->removeDirectoryTree($workDirectory);
            throw $e;
        }
    }

    public function rackRemovalPreview(array $incoming): array
    {
        $settings = array_fill_keys(array_column($incoming['rack_settings'], 'view_id'), true);
        $mounts = array_column($incoming['rack_mounts'], null, 'device_id');
        $removedSettings = [];
        $removedMounts = [];
        foreach ($this->db->query('SELECT view_id FROM rack_settings ORDER BY view_id') as $row) {
            if (!isset($settings[$row['view_id']])) { $removedSettings[] = (int)$row['view_id']; }
        }
        foreach ($this->db->query('SELECT device_id, view_id FROM rack_mounts ORDER BY device_id') as $row) {
            if (!isset($mounts[$row['device_id']]) || $mounts[$row['device_id']]['view_id'] !== (int)$row['view_id']) {
                $removedMounts[] = ['device_id' => (int)$row['device_id'], 'view_id' => (int)$row['view_id']];
            }
        }
        $incomingShelves = array_column($incoming['rack_shelves'] ?? [], null, 'id');
        $incomingMembers = array_column($incoming['rack_shelf_devices'] ?? [], null, 'device_id');
        $removedShelves = [];
        $removedMembers = [];
        foreach ($this->db->query('SELECT * FROM rack_shelves ORDER BY id') as $row) {
            if (!isset($incomingShelves[$row['id']]) || (int)$incomingShelves[$row['id']]['view_id'] !== (int)$row['view_id']) {
                $removedShelves[] = $row;
            }
        }
        foreach ($this->db->query('SELECT * FROM rack_shelf_devices ORDER BY device_id') as $row) {
            if (!isset($incomingMembers[$row['device_id']]) || (int)$incomingMembers[$row['device_id']]['shelf_id'] !== (int)$row['shelf_id']) {
                $removedMembers[] = $row;
            }
        }
        return ['rack_settings' => $removedSettings, 'rack_mounts' => $removedMounts,
            'rack_shelves' => $removedShelves, 'rack_shelf_devices' => $removedMembers];
    }

    public function loadBackupRestorePreview(string $directory, string $token): array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            throw new ApiException('復元トークンが不正です', 400);
        }

        $workDirectory = $directory . DIRECTORY_SEPARATOR . $token;
        $previewFile = $workDirectory . DIRECTORY_SEPARATOR . 'preview.json';

        if (!is_dir($workDirectory) || !is_file($previewFile)) {
            throw new ApiException('復元プレビューが見つからないか、期限切れです', 410);
        }

        $data = $this->readBackupJsonFile($previewFile, '復元プレビュー');
        $data['_work_dir'] = $workDirectory;

        return $data;
    }

    public function createPreRestoreBackup(array $config): array
    {
        $autoDirectory = $this->prepareWritableDirectory(
            (string)$config['backup_auto_directory'],
            '復元前自動バックアップ保存先'
        );

        $workRoot = $this->prepareBackupExportRoot((string)$config['backup_export_directory']);
        $workDirectory = $this->createBackupWorkDirectory($workRoot);
        $filename = 'pre-restore_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.zip';
        $zipPath = $autoDirectory . DIRECTORY_SEPARATOR . $filename;

        try {
            $result = $this->buildBackupZipFile($config, $workDirectory, $zipPath);

            return [
                'filename' => $filename,
                'path' => $zipPath,
                'size' => $result['zip_size'],
                'sha256' => $result['zip_sha256'],
            ];
        } catch (Throwable $e) {
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            throw $e;
        } finally {
            $this->removeDirectoryTree($workDirectory);
        }
    }





    public function cleanupAutomaticBackups(string $directory, int $keepCount, int $keepDays, string $preservePath): bool
    {
        if (!is_dir($directory)) {
            return true;
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . 'pre-restore_*.zip');

        if ($files === false) {
            return false;
        }

        if ($files === []) {
            return true;
        }

        $fileDetails = [];
        $cleanupSucceeded = true;
        $now = time();
        $cutoffTime = $now - ($keepDays * 86400);

        foreach ($files as $file) {
            $mtime = filemtime($file);

            if ($mtime === false) {
                $cleanupSucceeded = false;
                continue;
            }

            $fileDetails[] = [
                'path' => $file,
                'mtime' => $mtime,
            ];
        }

        usort(
            $fileDetails,
            static fn(array $a, array $b): int => (($b['path'] === $preservePath) <=> ($a['path'] === $preservePath))
                ?: ($b['mtime'] <=> $a['mtime']) ?: strcmp($b['path'], $a['path'])
        );

        $kept = 0;

        foreach ($fileDetails as $item) {
            $kept++;

            if ($item['path'] === $preservePath || ($kept <= $keepCount && $item['mtime'] >= $cutoffTime)) {
                continue;
            }

            if (!@unlink($item['path']) && is_file($item['path'])) {
                $cleanupSucceeded = false;
            }
        }

        return $cleanupSucceeded;
    }

    public function appendBackupRestoreLog(string $logFile, array $entry): bool
    {
        $parent = dirname($logFile);

        if (!is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent)) {
            error_log('[Backup Restore] Failed to create log directory: ' . $parent);
            return false;
        }

        $line = json_encode(
            $entry,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if (!is_string($line)) {
            error_log('[Backup Restore] Failed to encode restore log entry');
            return false;
        }

        return @file_put_contents(
            $logFile,
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        ) !== false;
    }


    public function replaceDatabaseFromBackup(
        array $backupData,
        int $dataRevision,
        int $monitorRevision,
        string $restoredAt
    ): void
    {
        $this->db->exec('DELETE FROM quality_not_applicable');
        $this->db->exec('DELETE FROM device_configs');
        $this->db->exec('DELETE FROM device_config_states');
        $this->db->exec('DELETE FROM device_ip_addresses');
        $this->db->exec('DELETE FROM rack_mounts');
        $this->db->exec('DELETE FROM rack_shelves');
        $this->db->exec('DELETE FROM rack_settings');
        $this->db->exec('DELETE FROM legacy_link_conflicts');
        $this->db->exec('DELETE FROM view_link_routes');
        $this->db->exec('DELETE FROM links');
        $this->db->exec('DELETE FROM device_ports');
        $this->db->exec('DELETE FROM link_systems');
        $this->db->exec('DELETE FROM device_placements');
        $this->db->exec('DELETE FROM canvas_notes');
        $this->db->exec('DELETE FROM view_floor_plans');
        $this->db->exec('UPDATE floors SET representative_view_id = NULL');
        $this->db->exec('DELETE FROM views');
        $this->db->exec('DELETE FROM floors');
        $this->db->exec('DELETE FROM buildings');
        $this->db->exec('DELETE FROM device_images');
        $this->db->exec('DELETE FROM device_monitor_status');
        $this->db->exec('DELETE FROM devices');
        $this->db->exec('DELETE FROM ip_segments');
        $this->db->exec('DELETE FROM address_spaces');
        $this->db->exec('DELETE FROM change_history');
        foreach (['address_spaces', 'ip_segments'] as $table) {
            foreach ($backupData[$table] as $row) {
                $fields = array_keys($row);
                $this->db->prepare("INSERT INTO {$table} (" . implode(', ', $fields)
                    . ') VALUES (:' . implode(', :', $fields) . ')')->execute($row);
            }
        }
        // Web構成ZIPが所有するキーだけを置換し、認証・環境の状態は保持する。
        $this->db->exec("DELETE FROM app_meta WHERE meta_key IN
            ('data_revision', 'monitor_revision', 'last_saved_at', 'last_monitored_at', 'legacy_hierarchy_migration', 'legacy_link_migration')");

        // 参照元を削除した後にマスタを復元。世代はtriggerで新規発行する。
        $systemStmt = $this->db->prepare('INSERT INTO link_systems (id, name, color_key) VALUES (:id, :name, :color_key)');
        foreach ($backupData['link_systems'] as $system) {
            $systemStmt->execute(['id' => $system['id'], 'name' => $system['name'], 'color_key' => $system['color_key']]);
        }

        // 代表ビューの循環参照は所属ビューの復元後に設定する。
        foreach (['buildings', 'floors'] as $table) {
            foreach ($backupData[$table] as $row) {
                if ($table === 'floors') { $row['representative_view_id'] = null; }
                $fields = array_keys($row);
                $this->db->prepare("INSERT INTO {$table} (" . implode(', ', $fields)
                    . ') VALUES (:' . implode(', :', $fields) . ')')->execute($row);
            }
        }
        $viewStmt = $this->db->prepare("
            INSERT INTO views (id, name, facility, floor, view_type, sort_order, memo, floor_id, show_connections)
            VALUES (:id, :name, :facility, :floor, :view_type, :sort_order, :memo, :floor_id, :show_connections)
        ");

        foreach ($backupData['views'] as $view) {
            $viewStmt->execute([
                ':id' => $view['id'],
                ':name' => $view['name'],
                ':facility' => $view['facility'],
                ':floor' => $view['floor'],
                ':view_type' => $view['view_type'],
                ':sort_order' => $view['sort_order'],
                ':memo' => $view['memo'],
                ':floor_id' => $view['floor_id'],
                ':show_connections' => $view['show_connections'],
            ]);
        }
        $representativeStmt = $this->db->prepare('UPDATE floors SET representative_view_id = :view_id WHERE id = :id');
        foreach ($backupData['floors'] as $floor) {
            if ($floor['representative_view_id'] !== null) {
                $representativeStmt->execute([':view_id' => $floor['representative_view_id'], ':id' => $floor['id']]);
            }
        }

        $deviceStmt = $this->db->prepare("
            INSERT INTO devices (
                id, name, type, ip, ip_segment_id, x, y, facility, floor, location,
                manufacturer, model, asset_number, serial_number, mac_address, memo,
                management_scheme, management_port, department, maintenance_vendor,
                install_date, maintenance_expiry, floor_id
            ) VALUES (
                :id, :name, :type, :ip, :ip_segment_id, :x, :y, :facility, :floor, :location,
                :manufacturer, :model, :asset_number, :serial_number, :mac_address, :memo,
                :management_scheme, :management_port, :department, :maintenance_vendor,
                :install_date, :maintenance_expiry, :floor_id
            )
        ");

        foreach ($backupData['devices'] as $dev) {
            $deviceStmt->execute([
                ':id' => $dev['id'],
                ':name' => $dev['name'],
                ':type' => $dev['type'],
                ':ip' => $dev['ip'],
                ':ip_segment_id' => $dev['ip_segment_id'],
                ':x' => $dev['x'],
                ':y' => $dev['y'],
                ':facility' => $dev['facility'],
                ':floor' => $dev['floor'],
                ':floor_id' => $dev['floor_id'],
                ':location' => $dev['location'],
                ':manufacturer' => $dev['manufacturer'],
                ':model' => $dev['model'],
                ':asset_number' => $dev['asset_number'],
                ':serial_number' => $dev['serial_number'],
                ':mac_address' => $dev['mac_address'],
                ':memo' => $dev['memo'],
                ':management_scheme' => $dev['management_scheme'] ?? '',
                ':management_port' => $dev['management_port'] ?? null,
                ':department' => $dev['department'] ?? '',
                ':maintenance_vendor' => $dev['maintenance_vendor'] ?? '',
                ':install_date' => $dev['install_date'] ?? '',
                ':maintenance_expiry' => $dev['maintenance_expiry'] ?? '',
            ]);
        }
        $rackSettingStmt = $this->db->prepare('INSERT INTO rack_settings (view_id, total_u, location) VALUES (:view_id, :total_u, :location)');
        foreach ($backupData['rack_settings'] as $row) { $rackSettingStmt->execute($row); }
        $rackMountStmt = $this->db->prepare('INSERT INTO rack_mounts (device_id, view_id, face, start_u, height_u, width_slot, depth) VALUES (:device_id, :view_id, :face, :start_u, :height_u, :width_slot, :depth)');
        foreach ($backupData['rack_mounts'] as $row) { $rackMountStmt->execute($row); }
        foreach (['rack_shelves', 'rack_shelf_devices', 'floor_rack_placements', 'device_ip_addresses', 'device_config_states', 'device_configs'] as $table) {
            foreach ($backupData[$table] as $row) {
                $fields = array_keys($row);
                $this->db->prepare("INSERT INTO {$table} (" . implode(', ', $fields)
                    . ') VALUES (:' . implode(', :', $fields) . ')')->execute($row);
            }
        }

        $statusStmt = $this->db->prepare("
            INSERT INTO device_monitor_status (
                device_id, status, last_checked_at, last_response_ms, last_error
            ) VALUES (
                :device_id, :status, :last_checked_at, :last_response_ms, :last_error
            )
        ");

        foreach ($backupData['device_monitor_status'] as $st) {
            $statusStmt->execute([
                ':device_id' => $st['device_id'],
                ':status' => $st['status'],
                ':last_checked_at' => $st['last_checked_at'],
                ':last_response_ms' => $st['last_response_ms'],
                ':last_error' => $st['last_error'],
            ]);
        }

        $placementStmt = $this->db->prepare("
            INSERT INTO device_placements (id, device_id, view_id, x, y)
            VALUES (:id, :device_id, :view_id, :x, :y)
        ");

        foreach ($backupData['device_placements'] as $pl) {
            $placementStmt->execute([
                ':id' => $pl['id'],
                ':device_id' => $pl['device_id'],
                ':view_id' => $pl['view_id'],
                ':x' => $pl['x'],
                ':y' => $pl['y'],
            ]);
        }

        // Restore IDs, but issue fresh resource revisions as for devices/views.
        $portStmt = $this->db->prepare('INSERT INTO device_ports (id, device_id, name, memo, vlan)
            VALUES (:id, :device_id, :name, :memo, :vlan)');
        foreach ($backupData['device_ports'] as $port) {
            unset($port['resource_revision']);
            $portStmt->execute($port);
        }
        $linkStmt = $this->db->prepare('INSERT INTO links (id, from_id, to_id, from_port_id, to_port_id, system_id, label, memo)
            VALUES (:id, :from_id, :to_id, :from_port_id, :to_port_id, :system_id, :label, :memo)');
        foreach ($backupData['links'] as $link) {
            unset($link['resource_revision']);
            $linkStmt->execute($link);
        }
        $notApplicableStmt = $this->db->prepare('INSERT INTO quality_not_applicable (device_id, link_id, field)
            VALUES (:device_id, :link_id, :field)');
        foreach ($backupData['quality_not_applicable'] as $row) {
            $notApplicableStmt->execute($row);
        }
        $routeStmt = $this->db->prepare('INSERT INTO view_link_routes (view_id, device_a_id, device_b_id, manual_route)
            VALUES (:view_id, :device_a_id, :device_b_id, :manual_route)');
        foreach ($backupData['view_link_routes'] as $route) {
            $route['manual_route'] = json_encode($route['manual_route'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $routeStmt->execute($route);
        }
        $conflictStmt = $this->db->prepare('INSERT INTO legacy_link_conflicts (legacy_link_id, view_id, device_a_id, device_b_id, reason, payload)
            VALUES (:legacy_link_id, :view_id, :device_a_id, :device_b_id, :reason, :payload)');
        foreach ($backupData['legacy_link_conflicts'] as $conflict) {
            $conflict['payload'] = json_encode($conflict['payload'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $conflictStmt->execute($conflict);
        }
        $sequenceStmt = $this->db->prepare('UPDATE resource_sequences SET value = MAX(value, CAST(:value AS INTEGER)) WHERE name = :name');
        foreach ($backupData['resource_sequences'] as $sequence) { $sequenceStmt->execute($sequence); }
        $vlanStmt = $this->db->prepare('INSERT INTO legacy_link_vlans (link_id, vlan) VALUES (:link_id, :vlan)');
        foreach ($backupData['legacy_link_vlans'] as $row) {
            $vlanStmt->execute($row);
        }

        $noteStmt = $this->db->prepare('INSERT INTO canvas_notes (' . implode(', ', CanvasNote::COLUMNS)
            . ') VALUES (:' . implode(', :', CanvasNote::COLUMNS) . ')');
        foreach ($backupData['canvas_notes'] as $note) {
            $noteStmt->execute($note);
        }

        $floorPlanStmt = $this->db->prepare("
            INSERT INTO view_floor_plans (
                view_id, stored_name, original_name, mime_type, file_size,
                image_width, image_height, x, y, scale, opacity, is_visible,
                revision, created_at, updated_at, sha256, rotation
            ) VALUES (
                :view_id, :stored_name, :original_name, :mime_type, :file_size,
                :image_width, :image_height, :x, :y, :scale, :opacity, :is_visible,
                :revision, :created_at, :updated_at, :sha256, :rotation
            )
        ");

        foreach ($backupData['view_floor_plans'] as $fpRow) {
            $viewId = $fpRow['view_id'];

            $floorPlanStmt->execute([
                ':view_id' => $viewId,
                ':stored_name' => $fpRow['stored_name'],
                ':original_name' => $fpRow['original_name'],
                ':mime_type' => $fpRow['mime_type'],
                ':file_size' => $fpRow['file_size'],
                ':sha256' => $fpRow['sha256'],
                ':image_width' => $fpRow['image_width'],
                ':image_height' => $fpRow['image_height'],
                ':x' => $fpRow['x'],
                ':y' => $fpRow['y'],
                ':scale' => $fpRow['scale'],
                ':opacity' => $fpRow['opacity'],
                ':rotation' => $fpRow['rotation'],
                ':is_visible' => $fpRow['is_visible'],
                ':revision' => $fpRow['revision'],
                ':created_at' => $fpRow['created_at'],
                ':updated_at' => $fpRow['updated_at'],
            ]);
        }

        $imageStmt = $this->db->prepare("
            INSERT INTO device_images (
                id, device_id, stored_name, mime_type, file_size,
                image_width, image_height, caption, sort_order,
                created_at, updated_at, sha256
            ) VALUES (
                :id, :device_id, :stored_name, :mime_type, :file_size,
                :image_width, :image_height, :caption, :sort_order,
                :created_at, :updated_at, :sha256
            )
        ");

        foreach ($backupData['device_images'] as $imgRow) {
            $imgId = (int)$imgRow['id'];
            $imageStmt->execute([
                ':id' => $imgId,
                ':device_id' => $imgRow['device_id'],
                ':stored_name' => $imgRow['stored_name'],
                ':mime_type' => $imgRow['mime_type'],
                ':file_size' => $imgRow['file_size'],
                ':sha256' => $imgRow['sha256'],
                ':image_width' => $imgRow['image_width'],
                ':image_height' => $imgRow['image_height'],
                ':caption' => $imgRow['caption'],
                ':sort_order' => $imgRow['sort_order'],
                ':created_at' => $imgRow['created_at'],
                ':updated_at' => $imgRow['updated_at'],
            ]);
        }

        $historyRows = $backupData['change_history'] ?? [];
        if ($historyRows !== []) {
            $historyStmt = $this->db->prepare("
                INSERT INTO change_history (
                    id, event_id, request_id, occurred_at, actor_user_id, actor_name,
                    target_type, target_id, target_name, operation, summary, changes_json
                ) VALUES (
                    :id, :event_id, :request_id, :occurred_at, :actor_user_id, :actor_name,
                    :target_type, :target_id, :target_name, :operation, :summary, :changes_json
                )
            ");
            foreach ($historyRows as $hRow) {
                $historyStmt->execute([
                    ':id' => $hRow['id'],
                    ':event_id' => $hRow['event_id'],
                    ':request_id' => $hRow['request_id'],
                    ':occurred_at' => $hRow['occurred_at'],
                    ':actor_user_id' => $hRow['actor_user_id'],
                    ':actor_name' => $hRow['actor_name'],
                    ':target_type' => $hRow['target_type'],
                    ':target_id' => $hRow['target_id'],
                    ':target_name' => $hRow['target_name'],
                    ':operation' => $hRow['operation'],
                    ':summary' => $hRow['summary'],
                    ':changes_json' => $hRow['changes_json'],
                ]);
            }
            (new ChangeHistoryService($this->db))->pruneExpired();
        }
        $this->db->exec('PRAGMA user_version = ' . APP_DATABASE_SCHEMA_VERSION);

        $metaStmt = $this->db->prepare("
            INSERT INTO app_meta (meta_key, meta_value)
            VALUES (:meta_key, :meta_value)
        ");

        $restoredMeta = $backupData['app_meta'];
        $restoredMeta['data_revision'] = (string)$dataRevision;
        $restoredMeta['monitor_revision'] = (string)$monitorRevision;
        $restoredMeta['last_saved_at'] = $restoredAt;

        foreach ($restoredMeta as $k => $v) {
            $metaStmt->execute([
                ':meta_key' => $k,
                ':meta_value' => (string)$v,
            ]);
        }
        (new \Netarium\Services\Monitoring\PingReachabilityMonitor($this->db))->reconcile([]);
    }

    public function commitBackupRestore(string $token, string $confirmation, array $config): array
    {
        $workspace = new RestoreWorkspace($config);
        try {
            $workspace->cleanupExpired();
            return $this->commitBackupRestoreLocked($token, $confirmation, $config);
        } finally {
            $workspace->release();
        }
    }

    private function commitBackupRestoreLocked(string $token, string $confirmation, array $config): array
    {
        if (!hash_equals((string)($config['backup_restore_confirmation'] ?? 'バックアップから復元'), $confirmation)) {
            throw new ApiException('確認文言が一致しません', 400);
        }
        $preview = $this->loadBackupRestorePreview((string)$config['backup_restore_directory'], $token);
        $workDir = (string)$preview['_work_dir'];
        $userId = (string)currentUserId();
        $sourceQualityFingerprint = $preview['source_quality_fingerprint'] ?? null;
        if ($sourceQualityFingerprint !== null && !is_string($sourceQualityFingerprint)) {
            throw new ApiException('復元プレビューを利用できません', 403);
        }
        $signature = $this->createBackupRestoreSignature(
            $token, (string)$preview['user_id'], (string)$preview['zip_hash'],
            (int)$preview['data_revision'], (int)$preview['monitor_revision'],
            (int)$preview['source_data_revision'], (int)$preview['source_monitor_revision'], (int)$preview['expires_at'],
            $sourceQualityFingerprint
        );
        if ((string)$preview['user_id'] !== $userId || !hash_equals($signature, (string)$preview['signature'])) {
            throw new ApiException('復元プレビューを利用できません', 403);
        }
        if ((int)$preview['expires_at'] < time()) {
            $this->removeDirectoryTree($workDir);
            throw new ApiException('復元プレビューの有効期限が切れました。再度アップロードしてください', 410);
        }
        if ($sourceQualityFingerprint === null) {
            throw new ApiException('この復元プレビューは利用できません。再度プレビューしてください', 409);
        }
        $currentDataRevision = $this->appMetaRepo->getDataRevision();
        $currentMonitorRevision = $this->appMetaRepo->getMonitorRevision();
        if ($currentDataRevision !== (int)$preview['source_data_revision']
            || $currentMonitorRevision !== (int)$preview['source_monitor_revision']
            || !hash_equals($sourceQualityFingerprint, $this->qualityNotApplicableFingerprint())) {
            throw new ApiException('プレビュー後に現行データが更新されています。再度プレビューしてください', 409);
        }
        $zipPath = $workDir . DIRECTORY_SEPARATOR . 'upload.zip';
        $hash = @hash_file('sha256', $zipPath);
        if (!is_string($hash) || !hash_equals((string)$preview['zip_hash'], $hash)) {
            throw new ApiException('構成情報ZIPの整合性を確認できません', 400);
        }
        $this->inspectBackupZip($zipPath, $config);
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new ApiException('構成情報ZIPを開けません', 400);
        }
        try {
            $manifest = json_decode((string)$zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $json = (string)$zip->getFromName('data/netarium.json');
            $this->validateBackupManifest($manifest, [
                'data/netarium.json' => ['size' => strlen($json), 'sha256' => hash('sha256', $json)],
                'manifest.json' => [],
            ], (string)$config['application_version']);
            $tables = $this->validateBackupDataDocument(Request::decodeJson($json));
            unset($json);
            $this->validateBackupSummary($tables, $manifest);
            $data = $this->convertBackupRestoreData($tables, $manifest['schema_version'], $config);
            unset($tables, $manifest);
        } finally {
            $zip->close();
        }
        $resolution = $this->resolveImageReferences($data, $config);
        if ($resolution !== ($preview['image_resolution'] ?? null)) {
            throw new ApiException('プレビュー後に画像の状態が変わりました。再度プレビューしてください', 409);
        }
        $this->validateRestoreIdState();
        $limits = CapacityService::limits($config);
        $estimate = $this->estimateBackupSource($config);
        $requiredBytes = $estimate['work_bytes'] + $limits['backup']['max_zip_bytes'] + $limits['workspace_reserve_bytes'];
        foreach (['backup_export_directory', 'backup_auto_directory'] as $key) {
            $this->prepareWritableDirectory((string)$config[$key], '構成情報退避先');
            CapacityService::requireFreeSpace((string)$config[$key], $requiredBytes, '構成情報退避先');
        }
        $preRestoreBackup = $this->createPreRestoreBackup($config);
        $restoredAt = date(DATE_ATOM);
        try {
            $this->db->beginTransaction();
            $this->db->exec("UPDATE resource_sequences SET value = value WHERE name = 'revision'");
            if ($this->appMetaRepo->getDataRevision() !== $currentDataRevision
                || $this->appMetaRepo->getMonitorRevision() !== $currentMonitorRevision) {
                throw new ApiException('復元直前に現行データが更新されました。再度プレビューしてください', 409);
            }
            $this->validateRestoreIds($data);
            $this->validateRestoreIdState();
            $this->replaceDatabaseFromBackup($data, $currentDataRevision + 1, $currentMonitorRevision + 1, $restoredAt);
            foreach (['links', 'device_ports', 'view_link_routes', 'legacy_link_conflicts', 'legacy_link_vlans', 'quality_not_applicable'] as $table) {
                if ((int)$this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== count($data[$table])) {
                    throw new RuntimeException("{$table}の復元件数が一致しません");
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof PDOException && Database::isBusy($e)) {
                throw new ApiException('別の更新処理が実行されています。再度復元してください', 409, ['reason' => 'operation_busy']);
            }
            throw $e;
        }
        // Web復元は物理画像・GC・認証セッションを変更しない。
        $errors = [];
        try {
            if (!$this->cleanupAutomaticBackups((string)$config['backup_auto_directory'],
                (int)($config['backup_auto_keep_count'] ?? 2), (int)($config['backup_auto_keep_days'] ?? 7), $preRestoreBackup['path'])) {
                $errors[] = 'automatic_backup_cleanup';
            }
        } catch (Throwable $e) {
            error_log('[Config Restore] ' . $e->getMessage());
            $errors[] = 'automatic_backup_cleanup';
        }
        if (!$this->appendBackupRestoreLog((string)$config['backup_restore_log_file'], [
            'restored_at' => $restoredAt, 'user_id' => $userId, 'username' => currentUsername(),
            'request_id' => \Netarium\Core\AuditLog::id(),
            'original_name' => $preview['original_name'], 'pre_restore_backup' => $preRestoreBackup['filename'],
        ])) {
            $errors[] = 'restore_log';
        }
        $this->removeDirectoryTree($workDir);
        if (is_dir($workDir)) {
            $errors[] = 'restore_work_directory_cleanup';
        }
        return [
            'ok' => true,
            'message' => '構成情報を復元しました',
            'pre_restore_backup' => $preRestoreBackup['filename'],
            'session_ended' => false,
            'redirect' => 'index.php',
            'image_resolution' => $resolution,
            'capacity' => $preview['capacity'],
            'post_processing_required' => $errors !== [],
            'post_processing_errors' => $errors,
        ];
    }
}

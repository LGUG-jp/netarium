<?php
declare(strict_types=1);

namespace Netarium\Core;

use PDO;
use PDOException;
use Throwable;

final class ApiDispatcher
{
    public static function run(bool $imageUpload = false): void
    {
        date_default_timezone_set('Asia/Tokyo');

        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        $config = Config::create();
        Request::setDefaultMaxBodyBytes((int)($config['api_max_request_bytes'] ?? Request::DEFAULT_MAX_BODY_BYTES));

        $actionMap = [
            'list_users' => \Netarium\Actions\Auth\ListUsersAction::class,
            'create_user' => \Netarium\Actions\Auth\CreateUserAction::class,
            'update_user' => \Netarium\Actions\Auth\UpdateUserAction::class,
            'delete_user' => \Netarium\Actions\Auth\DeleteUserAction::class,
            'restore_user' => \Netarium\Actions\Auth\RestoreUserAction::class,
            'reset_user_password' => \Netarium\Actions\Auth\ResetUserPasswordAction::class,
            'change_own_password' => \Netarium\Actions\Auth\ChangeOwnPasswordAction::class,
            'data_quality' => \Netarium\Actions\Quality\DataQualityAction::class,
            'set_quality_not_applicable' => \Netarium\Actions\Quality\SetQualityNotApplicableAction::class,
            'export_devices_csv' => \Netarium\Actions\Csv\ExportDevicesCsvAction::class,
            'download_devices_csv_template' => \Netarium\Actions\Csv\DownloadDevicesCsvTemplateAction::class,
            'preview_devices_csv_import' => \Netarium\Actions\Csv\PreviewDevicesCsvImportAction::class,
            'commit_devices_csv_import' => \Netarium\Actions\Csv\CommitDevicesCsvImportAction::class,
            'export_backup_zip' => \Netarium\Actions\Backup\ExportBackupZipAction::class,
            'preview_backup_restore' => \Netarium\Actions\Backup\PreviewBackupRestoreAction::class,
            'commit_backup_restore' => \Netarium\Actions\Backup\CommitBackupRestoreAction::class,
            'load' => \Netarium\Actions\Topology\LoadAction::class,
            'save' => \Netarium\Actions\Topology\SaveAction::class,
            'save_resources' => \Netarium\Actions\Topology\SaveResourcesAction::class,
            'save_connections' => \Netarium\Actions\Topology\SaveConnectionsAction::class,
            'copy_port_vlan' => \Netarium\Actions\Topology\CopyPortVlanAction::class,
            'complete_legacy_link_vlan' => \Netarium\Actions\Topology\CompleteLegacyLinkVlanAction::class,
            'resolve_legacy_link_conflict' => \Netarium\Actions\Topology\ResolveLegacyLinkConflictAction::class,
            'building_hierarchy' => \Netarium\Actions\Topology\BuildingHierarchyAction::class,
            'list_link_systems' => \Netarium\Actions\Topology\ListLinkSystemsAction::class,
            'create_link_system' => \Netarium\Actions\Topology\CreateLinkSystemAction::class,
            'update_link_system' => \Netarium\Actions\Topology\UpdateLinkSystemAction::class,
            'delete_link_system' => \Netarium\Actions\Topology\DeleteLinkSystemAction::class,
            'load_ip_management' => \Netarium\Actions\Topology\IpManagementAction::class,
            'load_ip_management_summary' => \Netarium\Actions\Topology\IpManagementAction::class,
            'create_ip_network' => \Netarium\Actions\Topology\IpManagementAction::class,
            'save_address_space' => \Netarium\Actions\Topology\IpManagementAction::class,
            'delete_address_space' => \Netarium\Actions\Topology\IpManagementAction::class,
            'save_ip_segment' => \Netarium\Actions\Topology\IpManagementAction::class,
            'delete_ip_segment' => \Netarium\Actions\Topology\IpManagementAction::class,
            'reclassify_ips' => \Netarium\Actions\Topology\IpManagementAction::class,
            'load_change_history' => \Netarium\Actions\Topology\ChangeHistoryAction::class,
            'load_device_configs' => \Netarium\Actions\Topology\DeviceConfigAction::class,
            'save_device_config' => \Netarium\Actions\Topology\DeviceConfigAction::class,
            'delete_device_configs' => \Netarium\Actions\Topology\DeviceConfigAction::class,
            'upload_floor_plan' => \Netarium\Actions\FloorPlan\UploadFloorPlanAction::class,
            'delete_floor_plan' => \Netarium\Actions\FloorPlan\DeleteFloorPlanAction::class,
            'update_floor_plan_settings' => \Netarium\Actions\FloorPlan\UpdateFloorPlanSettingsAction::class,
            'upload_device_image' => \Netarium\Actions\DeviceImage\UploadDeviceImageAction::class,
            'delete_device_image' => \Netarium\Actions\DeviceImage\DeleteDeviceImageAction::class,
            'update_device_images' => \Netarium\Actions\DeviceImage\UpdateDeviceImagesAction::class,
            'ping' => \Netarium\Actions\Monitoring\PingAction::class,
            'test_exec' => \Netarium\Actions\Monitoring\TestExecAction::class,
            'test_ping' => \Netarium\Actions\Monitoring\TestPingAction::class,
        ];

        if ($imageUpload) {
            $actionMap = array_intersect_key($actionMap, array_flip(['upload_floor_plan', 'upload_device_image']));
        } else {
            unset($actionMap['upload_floor_plan'], $actionMap['upload_device_image']);
        }

        $adminActions = [
            'list_users',
            'create_user',
            'update_user',
            'delete_user',
            'restore_user',
            'reset_user_password',
            'data_quality',
            'set_quality_not_applicable',
            'save',
            'save_resources',
            'save_connections',
            'copy_port_vlan',
            'complete_legacy_link_vlan',
            'resolve_legacy_link_conflict',
            'create_link_system',
            'update_link_system',
            'delete_link_system',
            'create_ip_network',
            'save_address_space', 'delete_address_space', 'save_ip_segment', 'delete_ip_segment', 'reclassify_ips',
            'load_change_history',
            'load_device_configs', 'save_device_config', 'delete_device_configs',
            'upload_floor_plan',
            'delete_floor_plan',
            'update_floor_plan_settings',
            'upload_device_image',
            'delete_device_image',
            'update_device_images',
            'export_devices_csv',
            'download_devices_csv_template',
            'preview_devices_csv_import',
            'commit_devices_csv_import',
            'export_backup_zip',
            'preview_backup_restore',
            'commit_backup_restore',
            'ping',
            'test_exec',
            'test_ping',
        ];

        $sharedOperationActions = [
            'list_users',
            'create_user',
            'update_user',
            'delete_user',
            'restore_user',
            'reset_user_password',
            'change_own_password',
            'data_quality',
            'set_quality_not_applicable',
            'export_devices_csv',
            'download_devices_csv_template',
            'preview_devices_csv_import',
            'commit_devices_csv_import',
            'export_backup_zip',
            'preview_backup_restore',
            'load',
            'save',
            'save_resources',
            'save_connections',
            'copy_port_vlan',
            'complete_legacy_link_vlan',
            'resolve_legacy_link_conflict',
            'building_hierarchy',
            'list_link_systems',
            'create_link_system',
            'update_link_system',
            'delete_link_system',
            'create_ip_network',
            'load_ip_management', 'save_address_space', 'delete_address_space', 'save_ip_segment', 'delete_ip_segment', 'reclassify_ips',
            'load_ip_management_summary',
            'load_change_history',
            'load_device_configs', 'save_device_config', 'delete_device_configs',
            'upload_floor_plan',
            'delete_floor_plan',
            'update_floor_plan_settings',
            'upload_device_image',
            'delete_device_image',
            'update_device_images',
            'ping',
            'test_exec',
            'test_ping',
        ];
        $auditedActionMap = [
            'create_user' => 'create_user',
            'update_user' => 'update_user',
            'delete_user' => 'delete_user',
            'restore_user' => 'restore_user',
            'reset_user_password' => 'reset_user_password',
            'change_own_password' => 'change_own_password',
            'set_quality_not_applicable' => 'quality.set_not_applicable',
            'save' => 'topology.save',
            'save_resources' => 'topology.save_resources',
            'save_connections' => 'topology.save_connections',
            'copy_port_vlan' => 'topology.copy_port_vlan',
            'complete_legacy_link_vlan' => 'topology.complete_legacy_link_vlan',
            'resolve_legacy_link_conflict' => 'topology.resolve_legacy_link_conflict',
            'create_link_system' => 'link_system.create',
            'update_link_system' => 'link_system.update',
            'delete_link_system' => 'link_system.delete',
            'create_ip_network' => 'ip_management.network_create',
            'save_address_space' => 'ip_management.space_save',
            'delete_address_space' => 'ip_management.space_delete',
            'save_ip_segment' => 'ip_management.segment_save',
            'delete_ip_segment' => 'ip_management.segment_delete',
            'reclassify_ips' => 'ip_management.reclassify',
            'save_device_config' => 'device_config.save',
            'delete_device_configs' => 'device_config.delete',
            'upload_floor_plan' => 'upload_floor_plan',
            'delete_floor_plan' => 'delete_floor_plan',
            'update_floor_plan_settings' => 'update_floor_plan_settings',
            'upload_device_image' => 'upload_device_image',
            'delete_device_image' => 'delete_device_image',
            'update_device_images' => 'update_device_images',
            'preview_devices_csv_import' => 'preview_devices_csv_import',
            'commit_devices_csv_import' => 'commit_devices_csv_import',
            'export_devices_csv' => 'export_devices_csv',
            'export_backup_zip' => 'export_backup_zip',
            'preview_backup_restore' => 'preview_backup_restore',
            'commit_backup_restore' => 'commit_backup_restore',
            'ping' => 'monitoring.ping',
        ];


        $operationGate = null;
        try {
            requireApiSession();

            $requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
            if ($requestMethod !== 'GET' && $requestMethod !== 'POST') {
                header('Allow: GET, POST');
                throw new ApiException('許可されていないHTTPメソッドです', 405);
            }

            if ($imageUpload) {
                $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
                $postMaxBytes = (int)ini_parse_quantity((string)ini_get('post_max_size'));
                $requestMaxBytes = (int)$config['image_upload_max_request_bytes'];
                if ($contentLength > $requestMaxBytes) {
                    $requestMaxMiB = $requestMaxBytes / (1024 * 1024);
                    throw new ApiException("画像の送信全体は{$requestMaxMiB}MiB以下にしてください（multipartを含む）", 413);
                }
                if ($requestMethod === 'POST' && $postMaxBytes > 0 && $contentLength > $postMaxBytes) {
                    throw new ApiException('PHPのpost_max_sizeが画像の送信容量に不足しています。管理者にPHP設定の確認を依頼してください', 413);
                }
            }

            if ($requestMethod === 'POST') {
                requireCsrfToken();
            }

            $action = $_GET['action'] ?? '';
            // User refresh also opens SQLite. Reject competing operations before that access.
            if (is_string($action) && isset($actionMap[$action])) {
                if ($action === 'commit_backup_restore') {
                    $operationGate = new OperationGate((string)$config['operation_lock_file']);
                    $operationGate->acquireExclusive();
                } elseif (in_array($action, $sharedOperationActions, true)) {
                    $operationGate = new OperationGate((string)$config['operation_lock_file']);
                    $operationGate->acquireShared();
                }
            }

            requireApiAuthentication(!$imageUpload && $action === 'change_own_password');

            if (!is_string($action) || !isset($actionMap[$action])) {
                throw new ApiException('不明なactionです', 404);
            }

            if (in_array($action, $adminActions, true) || ($action === 'building_hierarchy' && $requestMethod !== 'GET')) {
                requireAdminApiRole();
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $db = Database::open($config['db_file']);

            if ($action === 'building_hierarchy' && $requestMethod === 'POST') {
                AuditLog::begin($config, 'building_hierarchy.mutate', currentUserId(), $db);
            }
            if (isset($auditedActionMap[$action])) {
                AuditLog::begin(
                    $config,
                    $auditedActionMap[$action],
                    currentUserId(),
                    $db
                );
            }

            $actionClass = $actionMap[$action];
            /** @var \Netarium\Actions\ActionInterface $handler */
            $handler = new $actionClass();
            $handler->handle($db, $config);

        } catch (ApiException $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            if (AuditLog::id() !== null && !AuditLog::isFinished()) {
                AuditLog::finish('failure', [], $e->getHttpStatus(), $e->getHttpStatus() === 429 ? ['rate_limited'] : []);
            }
            $operationGate?->release();

            $payload = [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
            if ($e->getDetails() !== []) {
                $payload['details'] = $e->getDetails();
            }

            if (AuditLog::id() !== null) {
                $payload['request_id'] = AuditLog::id();
            }

            Response::json($payload, $e->getHttpStatus());
        } catch (Throwable $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }

            /*
             * 詳細はブラウザではなく、
             * WebサーバーまたはPHPのエラーログへ記録する。
             */
            $sensitiveConfigAction = in_array($action ?? '', ['load_device_configs', 'save_device_config', 'delete_device_configs'], true);
            error_log('[Netarium API] ' . get_class($e) . ($sensitiveConfigAction ? ': Config operation failed' : ': ' . $e->getMessage()));
            $isBusy = $e instanceof PDOException && Database::isBusy($e);
            $errorStatus = $isBusy ? 503 : 500;

            if (AuditLog::id() !== null && !AuditLog::isFinished()) {
                AuditLog::finish('failure', [], $errorStatus);
            }
            $operationGate?->release();

            $response = [
                'ok' => false,
                'error' => $isBusy
                    ? '現在、別の更新処理が実行されています。少し待ってから再度実行してください'
                    : 'サーバーエラーが発生しました',
            ];

            if (AuditLog::id() !== null) {
                $response['request_id'] = AuditLog::id();
            }

            if (!$sensitiveConfigAction && (bool)($config['expose_error_detail'] ?? false)) {
                $response['detail'] = $e->getMessage();
            }

            Response::json($response, $errorStatus);
        }
    }
}

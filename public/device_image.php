<?php
declare(strict_types=1);

// セッションや認証拒否のヘッダーに上書きされないよう、送信直前に適用する。
header_register_callback(static function (): void {
    header('Cache-Control: private, no-store');
});

require_once dirname(__DIR__) . '/bootstrap.php';

use Netarium\Core\ApiException;
use Netarium\Core\OperationGate;
use Netarium\Services\DeviceImage\DeviceImageService;

requirePageAuthentication();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$imageId = filter_input(
    INPUT_GET,
    'image_id',
    FILTER_VALIDATE_INT,
    [
        'options' => [
            'min_range' => 1,
        ],
    ]
);

if ($imageId === false || $imageId === null) {
    http_response_code(400);
    exit;
}

$size = (string)($_GET['size'] ?? '');

$operationGate = null;
try {
    $config = \Netarium\Core\Config::create();
    $operationGate = new OperationGate(
        (string)$config['operation_lock_file']
    );
    $operationGate->acquireShared();

    $db = authDatabase();

    $stmt = $db->prepare("
        SELECT
            id,
            device_id,
            stored_name,
            mime_type,
            file_size
        FROM device_images
        WHERE id = :id
    ");

    $stmt->execute([':id' => $imageId]);
    $imageRecord = $stmt->fetch();

    if (!$imageRecord) {
        http_response_code(404);
        exit;
    }

    $storedName = (string)$imageRecord['stored_name'];
    if (preg_match('/\A[a-f0-9]{32}\.(?:png|jpg)\z/', $storedName) !== 1) {
        error_log('[Device Image] Invalid stored name: ' . $storedName);
        http_response_code(404);
        exit;
    }

    $storageDirectory = (string)$config['device_image_directory'];
    $storageRealPath = realpath($storageDirectory);
    $filePath = $storageDirectory . DIRECTORY_SEPARATOR . $storedName;
    $fileRealPath = realpath($filePath);

    if (
        $storageRealPath === false ||
        $fileRealPath === false ||
        !is_file($fileRealPath) ||
        !is_readable($fileRealPath)
    ) {
        http_response_code(404);
        exit;
    }

    $storagePrefix = rtrim($storageRealPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strncmp($fileRealPath, $storagePrefix, strlen($storagePrefix)) !== 0) {
        error_log('[Device Image] Path traversal attempt: ' . $fileRealPath);
        http_response_code(404);
        exit;
    }

    $mimeType = (string)$imageRecord['mime_type'];
    if (!in_array($mimeType, ['image/png', 'image/jpeg'], true)) {
        http_response_code(404);
        exit;
    }

    $servePath = $fileRealPath;

    // サムネイル配信 (size=thumb)
    if ($size === 'thumb' && extension_loaded('gd')) {
        $thumbDir = (string)$config['device_image_thumb_directory'];
        if (!is_dir($thumbDir) && !is_link($thumbDir)) {
            @mkdir($thumbDir, 0755, true);
        }
        $thumbDirRealPath = is_link($thumbDir) ? false : realpath($thumbDir);
        $thumbName = 'thumb_320_' . $storedName;
        $thumbPath = $thumbDirRealPath !== false ? ($thumbDirRealPath . DIRECTORY_SEPARATOR . $thumbName) : '';
        if ($thumbDirRealPath !== false && is_link($thumbPath)) {
            error_log('[Device Image] Symlink thumbnail rejected: ' . $thumbPath);
            http_response_code(404);
            $operationGate->release();
            exit;
        }

        $hasValidThumb = $thumbPath !== '' && is_file($thumbPath) && is_readable($thumbPath) && (int)@filesize($thumbPath) > 0;

        if ($thumbDirRealPath !== false && !$hasValidThumb) {
            $srcInfo = @getimagesize($fileRealPath);
            if (!is_array($srcInfo) || !isset($srcInfo[0], $srcInfo[1])) {
                http_response_code(500);
                $operationGate->release();
                exit;
            }
            $srcW = (int)$srcInfo[0];
            $srcH = (int)$srcInfo[1];
            $maxDim = max(1, (int)($config['device_image_thumb_max_dimension'] ?? 320));
            $targetW = $srcW;
            $targetH = $srcH;
            if ($srcW > $maxDim || $srcH > $maxDim) {
                if ($srcW >= $srcH) {
                    $targetW = $maxDim;
                    $targetH = max(1, (int)round($srcH * ($maxDim / $srcW)));
                } else {
                    $targetH = $maxDim;
                    $targetW = max(1, (int)round($srcW * ($maxDim / $srcH)));
                }
            }
            DeviceImageService::assertGdMemoryBudget(
                $srcW,
                $srcH,
                (int)@filesize($fileRealPath),
                $targetW,
                $targetH,
                false,
                'サムネイル生成に必要なメモリが不足しています',
                503
            );

            $srcImage = $mimeType === 'image/jpeg' ? @imagecreatefromjpeg($fileRealPath) : @imagecreatefrompng($fileRealPath);
            if ($srcImage instanceof \GdImage && imagesx($srcImage) === $srcW && imagesy($srcImage) === $srcH) {
                $origW = $srcW;
                $origH = $srcH;

                if ($origW > $maxDim || $origH > $maxDim) {
                    $thumbImage = imagecreatetruecolor($targetW, $targetH);
                    if ($mimeType === 'image/png') {
                        imagealphablending($thumbImage, false);
                        imagesavealpha($thumbImage, true);
                    }
                    imagecopyresampled($thumbImage, $srcImage, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);
                    $srcImage = $thumbImage;
                    unset($thumbImage);
                }

                $tmpPath = $thumbPath . '.tmp.' . bin2hex(random_bytes(8));
                try {
                    if ($mimeType === 'image/jpeg') {
                        $written = @imagejpeg($srcImage, $tmpPath, 85);
                    } else {
                        imagealphablending($srcImage, false);
                        imagesavealpha($srcImage, true);
                        $written = @imagepng($srcImage, $tmpPath, 8);
                    }
                    clearstatcache(true, $tmpPath);
                    if ($written && is_file($tmpPath) && (int)@filesize($tmpPath) > 0) {
                        $stillExistsStmt = $db->prepare('SELECT 1 FROM device_images WHERE id = :id AND stored_name = :stored_name');
                        $stillExistsStmt->execute([':id' => $imageId, ':stored_name' => $storedName]);
                        if ($stillExistsStmt->fetchColumn() === false) {
                            throw new ApiException('画像が見つかりません', 404);
                        }
                        @rename($tmpPath, $thumbPath);
                    }
                } finally {
                    if (is_file($tmpPath)) {
                        @unlink($tmpPath);
                    }
                    unset($srcImage);
                }
            }
        }

        if ($thumbPath !== '' && !is_link($thumbPath)) {
            clearstatcache(true, $thumbPath);
            $thumbRealPath = realpath($thumbPath);
            $thumbPrefix = rtrim((string)$thumbDirRealPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (
                $thumbDirRealPath !== false &&
                $thumbRealPath !== false &&
                strncmp($thumbRealPath, $thumbPrefix, strlen($thumbPrefix)) === 0 &&
                is_file($thumbRealPath) &&
                is_readable($thumbRealPath) &&
                (int)@filesize($thumbRealPath) > 0
            ) {
                $servePath = $thumbRealPath;
            }
        }
    }

    $actualSize = filesize($servePath);
    if ($actualSize === false) {
        http_response_code(500);
        exit;
    }

    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . (string)$actualSize);
    header('Content-Disposition: inline');

    readfile($servePath);
    $operationGate->release();
    exit;

} catch (ApiException $e) {
    if (isset($operationGate) && $operationGate instanceof OperationGate) {
        $operationGate->release();
    }
    http_response_code($e->getHttpStatus());
    exit;
} catch (Throwable $e) {
    if (isset($operationGate) && $operationGate instanceof OperationGate) {
        $operationGate->release();
    }
    error_log('[Device Image] ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    exit;
}

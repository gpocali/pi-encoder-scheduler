<?php
/**
 * Handles safe in-place file replacement for an existing row in `assets`,
 * preserving the asset ID, original filename, display name, tags, and all
 * event/default associations.
 */
class AssetReplacer
{
    private PDO $pdo;
    private string $uploadsDir;
    private string $cacheDir;

    /** @var callable|null */
    private $fileMover;

    public function __construct(PDO $pdo, array $options = [])
    {
        $this->pdo = $pdo;
        $this->uploadsDir = rtrim((string) ($options['uploads_dir'] ?? '/uploads'), '/\\');
        $this->cacheDir = rtrim((string) ($options['cache_dir'] ?? ($this->uploadsDir . DIRECTORY_SEPARATOR . 'cache')), '/\\');
        $this->fileMover = isset($options['file_mover']) && is_callable($options['file_mover'])
            ? $options['file_mover']
            : null;
    }

    /**
     * Translate PHP upload error codes into user-friendly messages.
     */
    public static function formatUploadError(int $errorCode): string
    {
        switch ($errorCode) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'Uploaded file exceeds the maximum allowed upload size.';
            case UPLOAD_ERR_PARTIAL:
                return 'File upload was only partially completed. Please try again.';
            case UPLOAD_ERR_NO_FILE:
                return 'No file was uploaded.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'Server error: missing temporary upload directory.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Server error: failed to write uploaded file to disk.';
            case UPLOAD_ERR_EXTENSION:
                return 'File upload was stopped by a server extension.';
            default:
                return 'File upload failed.';
        }
    }

    /**
     * Build a unique, filesystem-safe disk filename matching api_upload.php conventions.
     */
    public static function buildSafeDiskFilename(string $uploadedFilename): string
    {
        $base = basename($uploadedFilename);
        $sanitized = preg_replace('/[^a-zA-Z0-9\._-]/', '', $base);
        if (!is_string($sanitized) || $sanitized === '' || trim($sanitized, '.') === '') {
            $sanitized = 'file';
        }
        return uniqid('asset_', true) . '_' . $sanitized;
    }

    /**
     * Detect MIME type from file contents, browser hint, and filename extension.
     */
    public static function detectMimeType(string $filePath, string $uploadedName = '', string $browserMime = ''): string
    {
        $imgInfo = @getimagesize($filePath);
        if (is_array($imgInfo) && !empty($imgInfo['mime'])) {
            return (string) $imgInfo['mime'];
        }

        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_file($finfo, $filePath);
                finfo_close($finfo);
                if (is_string($detected) && $detected !== '' && $detected !== 'application/octet-stream') {
                    return $detected;
                }
            }
        } elseif (function_exists('mime_content_type')) {
            $detected = @mime_content_type($filePath);
            if (is_string($detected) && $detected !== '' && $detected !== 'application/octet-stream') {
                return $detected;
            }
        }

        $trimmedBrowserMime = trim($browserMime);
        if ($trimmedBrowserMime !== '' && $trimmedBrowserMime !== 'application/octet-stream') {
            return $trimmedBrowserMime;
        }

        $extSource = $uploadedName !== '' ? $uploadedName : $filePath;
        $ext = strtolower(pathinfo($extSource, PATHINFO_EXTENSION));
        $map = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'mkv' => 'video/x-matroska',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }

    /**
     * Replace the underlying file for an existing asset ID in place.
     *
     * @param int      $assetId      Target asset ID.
     * @param array    $uploadedFile Entry from $_FILES (name, type, tmp_name, error, size).
     * @param int[]    $targetTagIds Tag IDs that will be associated with the asset (for quota checks).
     * @param int|null $actingUserId User performing the replacement (claimed if asset had uploaded_by = NULL).
     * @return array{success: bool, asset?: array<string, mixed>, error?: string}
     */
    public function replaceAssetFile(int $assetId, array $uploadedFile, array $targetTagIds = [], ?int $actingUserId = null): array
    {
        $existing = $this->fetchExistingAsset($assetId);
        if ($existing === null) {
            return ['success' => false, 'error' => 'Asset not found.'];
        }

        $errorCode = isset($uploadedFile['error']) ? (int) $uploadedFile['error'] : UPLOAD_ERR_NO_FILE;
        if ($errorCode !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => self::formatUploadError($errorCode)];
        }

        $tmpPath = (string) ($uploadedFile['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return ['success' => false, 'error' => 'Uploaded temporary file could not be found.'];
        }

        $actualSize = @filesize($tmpPath);
        $sizeBytes = $actualSize !== false ? (int) $actualSize : (int) ($uploadedFile['size'] ?? 0);
        if ($sizeBytes <= 0) {
            return ['success' => false, 'error' => 'Uploaded file is empty.'];
        }

        $newMd5 = @md5_file($tmpPath);
        if ($newMd5 === false || $newMd5 === '') {
            return ['success' => false, 'error' => 'Failed to read uploaded file.'];
        }

        $duplicate = $this->findDuplicateByMd5($newMd5, $assetId);
        if ($duplicate !== null) {
            $dupLabel = !empty($duplicate['display_name'])
                ? (string) $duplicate['display_name']
                : (string) ($duplicate['filename_original'] ?? ('#' . $duplicate['id']));
            return [
                'success' => false,
                'error' => 'This file already exists as another asset (' . $dupLabel . ').',
            ];
        }

        $uploadedName = (string) ($uploadedFile['name'] ?? '');
        $browserMime = (string) ($uploadedFile['type'] ?? '');
        $newMimeType = self::detectMimeType($tmpPath, $uploadedName, $browserMime);

        if (in_array($newMimeType, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) && @getimagesize($tmpPath) === false) {
            return ['success' => false, 'error' => 'Uploaded file does not appear to be a valid image.'];
        }

        $normalizedTagIds = array_values(array_unique(array_filter(array_map('intval', $targetTagIds), static function ($tid) {
            return $tid > 0;
        })));

        $quotaError = $this->checkTagQuotas($assetId, $normalizedTagIds, $sizeBytes);
        if ($quotaError !== null) {
            return ['success' => false, 'error' => $quotaError];
        }

        if (!is_dir($this->uploadsDir) && !@mkdir($this->uploadsDir, 0755, true) && !is_dir($this->uploadsDir)) {
            return ['success' => false, 'error' => 'Failed to create uploads directory.'];
        }

        $nameForDisk = $uploadedName !== '' ? $uploadedName : (string) ($existing['filename_original'] ?? 'file');
        $newDiskFilename = self::buildSafeDiskFilename($nameForDisk);
        $newDiskPath = $this->uploadsDir . DIRECTORY_SEPARATOR . $newDiskFilename;

        if (!$this->moveUploaded($tmpPath, $newDiskPath)) {
            return ['success' => false, 'error' => 'Failed to move uploaded file.'];
        }
        @chmod($newDiskPath, 0664);

        $claimOwnership = ($existing['uploaded_by'] === null && $actingUserId !== null && $actingUserId > 0);

        try {
            if ($claimOwnership) {
                $stmtUpd = $this->pdo->prepare(
                    "UPDATE assets SET filename_disk = ?, mime_type = ?, md5_hash = ?, size_bytes = ?, uploaded_by = ? WHERE id = ?"
                );
                $stmtUpd->execute([$newDiskFilename, $newMimeType, $newMd5, $sizeBytes, $actingUserId, $assetId]);
            } else {
                $stmtUpd = $this->pdo->prepare(
                    "UPDATE assets SET filename_disk = ?, mime_type = ?, md5_hash = ?, size_bytes = ? WHERE id = ?"
                );
                $stmtUpd->execute([$newDiskFilename, $newMimeType, $newMd5, $sizeBytes, $assetId]);
            }
        } catch (Throwable $e) {
            @unlink($newDiskPath);
            return ['success' => false, 'error' => 'Database error: ' . $e->getMessage()];
        }

        $oldDiskFilename = (string) ($existing['filename_disk'] ?? '');
        $oldMd5 = (string) ($existing['md5_hash'] ?? '');

        $this->cleanupOldFiles($oldDiskFilename, $newDiskFilename, $oldMd5, $newMd5);

        return [
            'success' => true,
            'asset' => [
                'id' => $assetId,
                'filename_disk' => $newDiskFilename,
                'filename_original' => (string) ($existing['filename_original'] ?? ''),
                'display_name' => $existing['display_name'] ?? ($existing['filename_original'] ?? ''),
                'mime_type' => $newMimeType,
                'md5_hash' => $newMd5,
                'size_bytes' => $sizeBytes,
                'uploaded_by' => $claimOwnership ? $actingUserId : $existing['uploaded_by'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchExistingAsset(int $assetId): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes
                 FROM assets WHERE id = ?"
            );
            $stmt->execute([$assetId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), "Unknown column 'display_name'") === false) {
                throw $e;
            }
            $stmt = $this->pdo->prepare(
                "SELECT id, filename_disk, filename_original, mime_type, md5_hash, uploaded_by, size_bytes
                 FROM assets WHERE id = ?"
            );
            $stmt->execute([$assetId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $row['display_name'] = $row['filename_original'] ?? '';
            return $row;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findDuplicateByMd5(string $md5, int $excludeAssetId): ?array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, display_name, filename_original FROM assets WHERE md5_hash = ? AND id != ? LIMIT 1"
            );
            $stmt->execute([$md5, $excludeAssetId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), "Unknown column 'display_name'") === false) {
                throw $e;
            }
            $stmt = $this->pdo->prepare(
                "SELECT id, filename_original FROM assets WHERE md5_hash = ? AND id != ? LIMIT 1"
            );
            $stmt->execute([$md5, $excludeAssetId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $row['display_name'] = $row['filename_original'] ?? '';
            return $row;
        }
    }

    /**
     * @param int[] $tagIds
     */
    private function checkTagQuotas(int $assetId, array $tagIds, int $newSizeBytes): ?string
    {
        foreach ($tagIds as $tid) {
            $stmtTag = $this->pdo->prepare("SELECT tag_name, storage_limit_mb FROM tags WHERE id = ?");
            $stmtTag->execute([$tid]);
            $tag = $stmtTag->fetch(PDO::FETCH_ASSOC);
            if (!is_array($tag)) {
                continue;
            }

            $limitMb = (int) ($tag['storage_limit_mb'] ?? 0);
            if ($limitMb <= 0) {
                continue;
            }

            $stmtUsage = $this->pdo->prepare(
                "SELECT COALESCE(SUM(a.size_bytes), 0)
                 FROM assets a
                 JOIN asset_tags at ON a.id = at.asset_id
                 WHERE at.tag_id = ? AND a.id != ?"
            );
            $stmtUsage->execute([$tid, $assetId]);
            $otherBytes = (float) ($stmtUsage->fetchColumn() ?: 0);

            if (($otherBytes + $newSizeBytes) > ($limitMb * 1024 * 1024)) {
                $tagName = (string) ($tag['tag_name'] ?? ("ID $tid"));
                return "Storage limit ({$limitMb} MB) reached for tag {$tagName}.";
            }
        }
        return null;
    }

    private function moveUploaded(string $tmpPath, string $destPath): bool
    {
        if ($this->fileMover !== null) {
            return (bool) call_user_func($this->fileMover, $tmpPath, $destPath);
        }
        return move_uploaded_file($tmpPath, $destPath);
    }

    private function cleanupOldFiles(string $oldDiskFilename, string $newDiskFilename, string $oldMd5, string $newMd5): void
    {
        if ($oldDiskFilename !== '' && $oldDiskFilename !== $newDiskFilename) {
            $stmtCountDisk = $this->pdo->prepare("SELECT COUNT(*) FROM assets WHERE filename_disk = ?");
            $stmtCountDisk->execute([$oldDiskFilename]);
            if ((int) $stmtCountDisk->fetchColumn() === 0) {
                $oldDiskPath = $this->uploadsDir . DIRECTORY_SEPARATOR . $oldDiskFilename;
                if (is_file($oldDiskPath)) {
                    @unlink($oldDiskPath);
                }
            }
        }

        if ($oldMd5 !== '' && $oldMd5 !== $newMd5) {
            $stmtCountMd5 = $this->pdo->prepare("SELECT COUNT(*) FROM assets WHERE md5_hash = ?");
            $stmtCountMd5->execute([$oldMd5]);
            if ((int) $stmtCountMd5->fetchColumn() === 0) {
                $oldCachePath = $this->cacheDir . DIRECTORY_SEPARATOR . $oldMd5 . '_1080p.jpg';
                if (is_file($oldCachePath)) {
                    @unlink($oldCachePath);
                }
            }
        }
    }
}

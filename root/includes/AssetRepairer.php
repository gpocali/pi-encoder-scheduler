<?php
/**
 * Scans all registered assets in the database and repairs problematic files,
 * metadata, permissions, and 1920x1080 cached preview snapshots.
 *
 * Extrapolated from upload/serving/snapshot logic in:
 * - root/admin/api_upload.php
 * - root/admin/serve_asset.php
 * - root/graphic/get_image.php
 */
class AssetRepairer
{
    private PDO $pdo;
    private string $uploadsDir;
    private string $cacheDir;
    private string $hofstraGraphicsDir;
    private string $longIslandNetsGraphicsDir;
    private bool $dryRun;
    private bool $rebuildCache;

    public function __construct(PDO $pdo, array $options = [])
    {
        $this->pdo = $pdo;
        $this->uploadsDir = rtrim((string) ($options['uploads_dir'] ?? '/uploads'), '/\\');
        $this->cacheDir = rtrim((string) ($options['cache_dir'] ?? ($this->uploadsDir . DIRECTORY_SEPARATOR . 'cache')), '/\\');
        $this->hofstraGraphicsDir = rtrim((string) ($options['hofstra_graphics_dir'] ?? (__DIR__ . '/../assets/hofstra_sports')), '/\\');
        $this->longIslandNetsGraphicsDir = rtrim((string) ($options['long_island_nets_graphics_dir'] ?? (__DIR__ . '/../assets/long_island_nets')), '/\\');
        $this->dryRun = !empty($options['dry_run']);
        $this->rebuildCache = !empty($options['rebuild_cache']);
    }

    /**
     * Scan all rows in `assets` and repair files, metadata, permissions, and preview snapshots.
     */
    public function repairAll(): array
    {
        if (!$this->dryRun) {
            if (!is_dir($this->cacheDir) && !mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
                throw new RuntimeException("Failed to create cache directory: {$this->cacheDir}");
            }
            $this->setDirectoryPermissions($this->cacheDir);
        }

        $hasDisplayName = true;
        try {
            $stmt = $this->pdo->query(
                "SELECT id, filename_disk, filename_original, display_name, mime_type, md5_hash, uploaded_by, size_bytes
                 FROM assets ORDER BY id ASC"
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'display_name') === false) {
                throw $e;
            }
            $hasDisplayName = false;
            $stmt = $this->pdo->query(
                "SELECT id, filename_disk, filename_original, mime_type, md5_hash, uploaded_by, size_bytes
                 FROM assets ORDER BY id ASC"
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $summary = [
            'scanned' => count($rows),
            'repaired_files' => 0,
            'repaired_metadata' => 0,
            'repaired_permissions' => 0,
            'generated_previews' => 0,
            'missing_files' => 0,
            'corrupt_files' => 0,
            'ok' => 0,
            'issues' => [],
            'actions' => [],
        ];

        foreach ($rows as $row) {
            $assetId = (int) $row['id'];
            $diskName = (string) ($row['filename_disk'] ?? '');
            $origName = (string) ($row['filename_original'] ?? '');
            $diskPath = $this->uploadsDir . DIRECTORY_SEPARATOR . $diskName;
            $assetHadIssue = false;

            $bundledPath = $this->findBundledGraphic($origName);

            // 1. Check disk file existence & bundled graphic auto-restore
            if ($diskName === '' || !is_file($diskPath)) {
                if ($bundledPath !== null && $diskName !== '') {
                    if (!$this->dryRun) {
                        $this->ensureUploadsDir();
                        if (!copy($bundledPath, $diskPath)) {
                            throw new RuntimeException("Failed restoring bundled graphic to $diskPath");
                        }
                        $this->setFilePermissions($diskPath);
                    }
                    $summary['repaired_files']++;
                    $summary['actions'][] = "Asset #$assetId ($origName): restored missing file from bundled graphics";
                    $assetHadIssue = true;
                } else {
                    $summary['missing_files']++;
                    $summary['issues'][] = "Asset #$assetId ($origName): file missing on disk ($diskPath)";
                    continue;
                }
            } elseif ($bundledPath !== null && $row['uploaded_by'] === null) {
                $curHdr = @file_get_contents($diskPath, false, null, 0, 8);
                $curMd5 = @md5_file($diskPath);
                $bundledMd5 = md5_file($bundledPath);
                if ($curHdr !== "\x89PNG\r\n\x1a\n" || ($bundledMd5 !== false && $curMd5 !== $bundledMd5)) {
                    $oldMd5 = (string) ($row['md5_hash'] ?? '');
                    if (!$this->dryRun) {
                        if (!copy($bundledPath, $diskPath)) {
                            throw new RuntimeException("Failed repairing bundled graphic at $diskPath");
                        }
                        $this->setFilePermissions($diskPath);
                        if ($oldMd5 !== '') {
                            $this->deleteStaleCache($oldMd5);
                        }
                    }
                    $summary['repaired_files']++;
                    $summary['actions'][] = "Asset #$assetId ($origName): replaced corrupted/outdated bundled graphic on disk";
                    $assetHadIssue = true;
                }
            }

            // During dry-run, if file didn't exist and was only virtually restored, skip inspecting missing diskPath
            if ($this->dryRun && !is_file($diskPath)) {
                continue;
            }

            // 2. Check & repair POSIX permissions
            if ($this->needsPermissionRepair($diskPath)) {
                if (!$this->dryRun) {
                    $this->setFilePermissions($diskPath);
                }
                $summary['repaired_permissions']++;
                $summary['actions'][] = "Asset #$assetId ($origName): fixed file permissions/ownership";
                $assetHadIssue = true;
            }

            // 3. Validate readability & detect true MIME type
            $detectedMime = $this->detectMimeType($diskPath, $origName);
            $dbMime = (string) ($row['mime_type'] ?? '');
            $looksLikeImage = (strpos($detectedMime, 'image/') === 0) || (strpos($dbMime, 'image/') === 0);

            if ($looksLikeImage && @getimagesize($diskPath) === false) {
                $summary['corrupt_files']++;
                $summary['issues'][] = "Asset #$assetId ($origName): unreadable/corrupted image file ($diskPath)";
                continue;
            }

            // 4. Compare & repair DB metadata (mime_type, size_bytes, md5_hash, display_name)
            $actualSize = filesize($diskPath);
            $actualMd5 = md5_file($diskPath);
            if ($actualSize === false || $actualMd5 === false) {
                $summary['corrupt_files']++;
                $summary['issues'][] = "Asset #$assetId ($origName): unable to stat or hash file ($diskPath)";
                continue;
            }

            $newMime = $dbMime;
            if ($newMime === '' || $newMime === 'application/octet-stream' || ($detectedMime !== 'application/octet-stream' && $newMime !== $detectedMime)) {
                $newMime = $detectedMime;
            }

            $dbSize = $row['size_bytes'] !== null ? (int) $row['size_bytes'] : null;
            $dbMd5 = (string) ($row['md5_hash'] ?? '');
            $dbDisplay = $hasDisplayName ? (string) ($row['display_name'] ?? '') : $origName;
            $newDisplay = ($hasDisplayName && trim($dbDisplay) === '') ? $origName : $dbDisplay;

            $metaChanged = ($newMime !== $dbMime)
                || ($dbSize !== (int) $actualSize)
                || ($dbMd5 !== $actualMd5)
                || ($hasDisplayName && $newDisplay !== $dbDisplay);

            if ($metaChanged) {
                if (!$this->dryRun) {
                    if ($dbMd5 !== '' && $dbMd5 !== $actualMd5) {
                        $this->deleteStaleCache($dbMd5);
                    }
                    if ($hasDisplayName) {
                        $stmtUpd = $this->pdo->prepare(
                            "UPDATE assets SET mime_type = ?, size_bytes = ?, md5_hash = ?, display_name = ? WHERE id = ?"
                        );
                        $stmtUpd->execute([$newMime, (int) $actualSize, $actualMd5, $newDisplay, $assetId]);
                    } else {
                        $stmtUpd = $this->pdo->prepare(
                            "UPDATE assets SET mime_type = ?, size_bytes = ?, md5_hash = ? WHERE id = ?"
                        );
                        $stmtUpd->execute([$newMime, (int) $actualSize, $actualMd5, $assetId]);
                    }
                }
                $summary['repaired_metadata']++;
                $summary['actions'][] = "Asset #$assetId ($origName): updated DB metadata (mime=$newMime, size=$actualSize)";
                $assetHadIssue = true;
            }

            // 5. Ensure 1920x1080 preview snapshot in cache/{md5}_1080p.jpg
            $cachePath = $this->cacheDir . DIRECTORY_SEPARATOR . $actualMd5 . '_1080p.jpg';
            $cacheMissingOrBad = !is_file($cachePath) || filesize($cachePath) === 0 || @getimagesize($cachePath) === false;

            if ($this->rebuildCache || $cacheMissingOrBad) {
                $isVideo = strpos($newMime, 'video/') === 0;
                $isSupportedImage = in_array($newMime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);

                if ($isSupportedImage || $isVideo) {
                    if ($this->dryRun) {
                        $summary['generated_previews']++;
                        $summary['actions'][] = "Asset #$assetId ($origName): would generate 1080p preview snapshot";
                        $assetHadIssue = true;
                    } else {
                        $ok = $isVideo
                            ? $this->generateVideoSnapshot($diskPath, $cachePath)
                            : $this->generateImageSnapshot($diskPath, $cachePath);
                        if ($ok) {
                            $this->setFilePermissions($cachePath);
                            $summary['generated_previews']++;
                            $summary['actions'][] = "Asset #$assetId ($origName): generated 1080p preview snapshot";
                            $assetHadIssue = true;
                        } else {
                            $reason = $isVideo ? 'ffmpeg unavailable or failed' : 'GD extension unavailable or image decode failed';
                            $summary['issues'][] = "Asset #$assetId ($origName): could not generate preview ($reason)";
                        }
                    }
                }
            }

            if (!$assetHadIssue) {
                $summary['ok']++;
            }
        }

        if (!$this->dryRun) {
            $this->cleanupStaleTempCacheFiles();
        }

        return $summary;
    }

    private function findBundledGraphic(string $origName): ?string
    {
        $base = basename($origName);
        if ($base === '' || substr($base, -4) !== '.png') {
            return null;
        }

        if (strpos($base, 'hofstra_') === 0) {
            $candidate = $this->hofstraGraphicsDir . DIRECTORY_SEPARATOR . $base;
        } elseif (strpos($base, 'long_island_nets_') === 0) {
            $candidate = $this->longIslandNetsGraphicsDir . DIRECTORY_SEPARATOR . $base;
        } else {
            return null;
        }

        if (!is_file($candidate)) {
            return null;
        }
        $hdr = @file_get_contents($candidate, false, null, 0, 8);
        if ($hdr !== "\x89PNG\r\n\x1a\n") {
            return null;
        }
        return $candidate;
    }

    private function ensureUploadsDir(): void
    {
        if (!is_dir($this->uploadsDir) && !mkdir($this->uploadsDir, 0775, true) && !is_dir($this->uploadsDir)) {
            throw new RuntimeException("Failed to create uploads directory: {$this->uploadsDir}");
        }
        $this->setDirectoryPermissions($this->uploadsDir);
    }

    private function needsPermissionRepair(string $path): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return false;
        }
        $perms = @fileperms($path);
        if ($perms === false) {
            return true;
        }
        if (($perms & 0004) === 0 || ($perms & 0040) === 0) {
            return true;
        }
        return false;
    }

    private function setFilePermissions(string $path): void
    {
        @chmod($path, 0664);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($path, 'nginx');
            @chgrp($path, 'nginx');
        }
    }

    private function setDirectoryPermissions(string $path): void
    {
        @chmod($path, 0775);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($path, 'nginx');
            @chgrp($path, 'nginx');
        }
    }

    private function deleteStaleCache(string $md5): void
    {
        $path = $this->cacheDir . DIRECTORY_SEPARATOR . $md5 . '_1080p.jpg';
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function cleanupStaleTempCacheFiles(): void
    {
        if (!is_dir($this->cacheDir)) {
            return;
        }
        $entries = @scandir($this->cacheDir);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $this->cacheDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($full)) {
                continue;
            }
            if (strpos($entry, '.tmp.') !== false || filesize($full) === 0) {
                @unlink($full);
            }
        }
    }

    private function detectMimeType(string $path, string $origName): string
    {
        $imgInfo = @getimagesize($path);
        if (is_array($imgInfo) && !empty($imgInfo['mime'])) {
            return (string) $imgInfo['mime'];
        }

        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_file($finfo, $path);
                finfo_close($finfo);
                if (is_string($detected) && $detected !== '' && $detected !== 'application/octet-stream') {
                    return $detected;
                }
            }
        }

        $ext = strtolower(pathinfo($origName !== '' ? $origName : $path, PATHINFO_EXTENSION));
        $map = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'mkv' => 'video/x-matroska',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }

    private function generateImageSnapshot(string $input, string $output): bool
    {
        if (!function_exists('imagecreatetruecolor')) {
            return false;
        }

        $info = @getimagesize($input);
        if (!$info || empty($info['mime'])) {
            return false;
        }

        switch ($info['mime']) {
            case 'image/jpeg':
                $src = function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($input) : false;
                break;
            case 'image/png':
                $src = function_exists('imagecreatefrompng') ? @imagecreatefrompng($input) : false;
                break;
            case 'image/gif':
                $src = function_exists('imagecreatefromgif') ? @imagecreatefromgif($input) : false;
                break;
            case 'image/webp':
                $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($input) : false;
                break;
            default:
                return false;
        }

        if (!$src) {
            return false;
        }

        $width = imagesx($src);
        $height = imagesy($src);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($src);
            return false;
        }

        $tw = 1920;
        $th = 1080;
        $srcRatio = $width / $height;
        $dstRatio = $tw / $th;

        $newW = $tw;
        $newH = $th;
        $dstX = 0;
        $dstY = 0;

        if ($srcRatio > $dstRatio) {
            $newH = $tw / $srcRatio;
            $dstY = ($th - $newH) / 2;
        } else {
            $newW = $th * $srcRatio;
            $dstX = ($tw - $newW) / 2;
        }

        $dst = imagecreatetruecolor($tw, $th);
        $black = imagecolorallocate($dst, 0, 0, 0);
        imagefill($dst, 0, 0, $black);
        imagecopyresampled($dst, $src, (int) $dstX, (int) $dstY, 0, 0, (int) $newW, (int) $newH, $width, $height);

        $tmpOutput = $output . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999) . '.jpg';
        $result = imagejpeg($dst, $tmpOutput, 90);

        imagedestroy($src);
        imagedestroy($dst);

        if (!$result || !is_file($tmpOutput) || filesize($tmpOutput) === 0) {
            @unlink($tmpOutput);
            return false;
        }

        if (!@rename($tmpOutput, $output)) {
            @unlink($tmpOutput);
            return false;
        }
        return true;
    }

    private function generateVideoSnapshot(string $input, string $output): bool
    {
        $cmdInput = escapeshellarg($input);
        $tmpOutput = $output . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999) . '.jpg';
        $cmdOutput = escapeshellarg($tmpOutput);
        $filter = "scale=1920:1080:force_original_aspect_ratio=decrease,pad=1920:1080:(ow-iw)/2:(oh-ih)/2";

        foreach (['00:00:01', '00:00:00'] as $seek) {
            if (is_file($tmpOutput)) {
                @unlink($tmpOutput);
            }
            $out = [];
            $ret = 1;
            $cmd = "ffmpeg -y -i $cmdInput -ss $seek -vframes 1 -vf \"$filter\" -q:v 2 $cmdOutput 2>&1";
            @exec($cmd, $out, $ret);
            if ($ret === 0 && is_file($tmpOutput) && filesize($tmpOutput) > 0) {
                if (@rename($tmpOutput, $output)) {
                    return true;
                }
                @unlink($tmpOutput);
                return false;
            }
        }

        if (is_file($tmpOutput)) {
            @unlink($tmpOutput);
        }
        return false;
    }
}

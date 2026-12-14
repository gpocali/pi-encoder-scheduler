<?php
require_once 'auth.php';
require_once '../db_connect.php';

// Allow access to logged-in users
if (!isset($_SESSION['user_id'])) {
    header("HTTP/1.1 403 Forbidden");
    exit;
}

if (!isset($_GET['id'])) {
    header("HTTP/1.1 400 Bad Request");
    exit;
}

$asset_id = (int)$_GET['id'];

$stmt = $pdo->prepare("SELECT filename_disk, mime_type, filename_original FROM assets WHERE id = ?");
$stmt->execute([$asset_id]);
$asset = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$asset) {
    header("HTTP/1.1 404 Not Found");
    exit;
}

$file_path = '/uploads/' . $asset['filename_disk'];

if (!file_exists($file_path)) {
    header("HTTP/1.1 404 Not Found");
    echo "File not found.";
    exit;
}

// Handle caching
$etag = md5_file($file_path);
$last_modified = filemtime($file_path);

header("Cache-Control: no-cache, must-revalidate");
header("Last-Modified: " . gmdate("D, d M Y H:i:s", $last_modified) . " GMT");
header("ETag: \"$etag\"");

$if_none_match = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
if ($if_none_match !== '') {
    foreach (explode(',', $if_none_match) as $candidate) {
        $tag = trim($candidate);
        if (stripos($tag, 'W/') === 0) {
            $tag = trim(substr($tag, 2));
        }
        $tag = trim($tag, "\"'");
        if ($tag === '*' || $tag === $etag) {
            header("HTTP/1.1 304 Not Modified");
            exit;
        }
    }
}

$safe_original_name = str_replace(["\r", "\n", '"'], '', (string) $asset['filename_original']);

// Send headers
header("Content-Type: " . $asset['mime_type']);
header("Content-Length: " . filesize($file_path));
header("Content-Disposition: inline; filename=\"" . $safe_original_name . "\"");

// Output file
readfile($file_path);
?>

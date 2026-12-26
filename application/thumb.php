<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';

releaseSessionLock();
sendSecurityHeaders();

$img = $_GET['img'] ?? '';
if (!is_string($img) || $img === '' || strlen($img) > 512) {
    http_response_code(400);
    header('Content-Type: image/svg+xml');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect fill="#18181B" width="100" height="100"/><text x="50" y="55" text-anchor="middle" fill="#71717A" font-size="12">No image</text></svg>';
    exit;
}

$img = urldecode($img);
if (preg_match('/\0|[\x01-\x1F\x7F]/', $img) || strpos($img, '\\') !== false || strpos($img, ':') !== false) {
    http_response_code(400);
    exit;
}
$img = str_replace(['..', '//'], '', $img);
$img = ltrim($img, '/');

// Block private subdirectories (JSON sync, character/scene cards)
$firstSeg = strtolower(strtok($img, '/'));
if (in_array($firstSeg, ['json', 'character_cards', 'scene_cards'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

$uploadDirReal = realpath(__DIR__ . '/../uploads/');
if ($uploadDirReal === false) {
    http_response_code(500);
    exit;
}
$uploadDirReal = rtrim($uploadDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

$realPath = realpath($uploadDirReal . str_replace('/', DIRECTORY_SEPARATOR, $img));
if ($realPath === false
    || strlen($realPath) <= strlen($uploadDirReal)
    || strncmp($realPath, $uploadDirReal, strlen($uploadDirReal)) !== 0
    || !is_file($realPath)) {
    http_response_code(404);
    header('Content-Type: image/svg+xml');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect fill="#18181B" width="100" height="100"/><text x="50" y="55" text-anchor="middle" fill="#71717A" font-size="12">Not found</text></svg>';
    exit;
}

$dbPath = str_replace(DIRECTORY_SEPARATOR, '/', substr($realPath, strlen($uploadDirReal)));
$resolvedFirst = strtolower(strtok($dbPath, '/'));
if (in_array($resolvedFirst, ['json', 'character_cards', 'scene_cards'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

$extension = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
$allowedImageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'];
if (!in_array($extension, $allowedImageExts, true)) {
    http_response_code(403);
    exit('Forbidden');
}

// Helper for ETag/Last-Modified 304 response
function _thumbServeFile(string $path, string $contentType, bool $isSvg = false): bool
{
    $stat = @stat($path);
    if (!$stat) {
        return false;
    }
    $mtime = (int)$stat['mtime'];
    $size = (int)$stat['size'];
    $etag = '"' . md5($path . ':' . $size . ':' . $mtime) . '"';
    $lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

    $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
    if (($ifNoneMatch !== '' && $ifNoneMatch === $etag)
        || ($ifModifiedSince !== '' && strtotime($ifModifiedSince) >= $mtime)) {
        header('ETag: ' . $etag);
        header('Last-Modified: ' . $lastModified);
        header('Cache-Control: public, max-age=31536000, immutable');
        http_response_code(304);
        return true;
    }

    header('Content-Type: ' . $contentType);
    header('Content-Length: ' . $size);
    header('ETag: ' . $etag);
    header('Last-Modified: ' . $lastModified);
    header('Cache-Control: public, max-age=31536000, immutable');
    if ($isSvg) {
        header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
    }
    readfile($path);
    return true;
}

// Non-resizable image formats (svg, bmp)
if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
    $mimeTypes = [
        'svg' => 'image/svg+xml',
        'bmp' => 'image/bmp',
    ];
    _thumbServeFile($realPath, $mimeTypes[$extension], $extension === 'svg');
    exit;
}

$thumbWidth = isset($_GET['w']) ? min(2000, max(1, (int)$_GET['w'])) : 350;
$thumbDir = dirname($realPath) . '/thumbs';
$thumbFilenameMd5 = md5($realPath) . '_thumb.jpg';
$thumbSavePath = $thumbDir . '/' . $thumbFilenameMd5;

// Serve cached 350px thumbnail immediately if default width requested
if ($thumbWidth === 350 && is_file($thumbSavePath)) {
    _thumbServeFile($thumbSavePath, 'image/jpeg');
    exit;
}

$image = loadImageResource($realPath, $extension);
if (!$image) {
    http_response_code(500);
    header('Content-Type: image/svg+xml');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect fill="#18181B" width="100" height="100"/><text x="50" y="55" text-anchor="middle" fill="#71717A" font-size="12">Load error</text></svg>';
    exit;
}

$origWidth = imagesx($image);
$origHeight = imagesy($image);
if ($origWidth <= 0 || $origHeight <= 0) {
    imagedestroy($image);
    http_response_code(500);
    exit;
}

// If image is already smaller than requested width, serve original directly
if ($origWidth <= $thumbWidth) {
    imagedestroy($image);
    $mimeMap = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'
    ];
    _thumbServeFile($realPath, $mimeMap[$extension]);
    exit;
}

$thumbHeight = min(2000, max(1, (int)($origHeight * ($thumbWidth / $origWidth))));
$thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
$white = imagecolorallocate($thumb, 255, 255, 255);
imagefill($thumb, 0, 0, $white);
imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $origWidth, $origHeight);

$quality = (int)getConfig('compression_quality', 85);

// Single-pass save & serve for default 350px thumb
if ($thumbWidth === 350) {
    if (!is_dir($thumbDir)) {
        @mkdir($thumbDir, 0755, true);
    }
    $tmpSave = $thumbSavePath . '.' . getmypid() . '.tmp';
    if (@imagejpeg($thumb, $tmpSave, $quality)) {
        @rename($tmpSave, $thumbSavePath);
        imagedestroy($thumb);
        imagedestroy($image);
        _thumbServeFile($thumbSavePath, 'image/jpeg');
        exit;
    }
    @unlink($tmpSave);
}

header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=31536000, immutable');
imagejpeg($thumb, null, $quality);
imagedestroy($thumb);
imagedestroy($image);

<?php
/**
 * 高性能文件下载/查看端点
 * - 严格路径白名单 + 禁止访问私有子目录 (json / character_cards / scene_cards)
 * - 数据库记录白名单校验（缓存命中零查询）
 * - ETag / Last-Modified / 304 Not Modified
 * - 零 functions.php 加载开销 + 非阻塞浏览量统计
 *
 * 100% PHP 7.4 compatible.
 */
require_once __DIR__ . '/config/security.php';

releaseSessionLock();
sendSecurityHeaders();

$path = $_GET['path'] ?? '';
if (!is_string($path) || $path === '' || strlen($path) > 512) {
    http_response_code(400);
    exit('Invalid path');
}

// 拒绝协议头、NULL 字节、UTF-8 控制字符
if (preg_match('/\0|[\x01-\x1F\x7F]/', $path)) {
    http_response_code(400);
    exit('Invalid path');
}

$path = urldecode($path);

if (preg_match('#(^|/|\\\\)([a-zA-Z]:|https?:|php:|file:|phar:)#i', $path)
    || strpos($path, '\\') !== false
    || strpos($path, "\0") !== false) {
    http_response_code(400);
    exit('Invalid path');
}

$path = ltrim($path, '/');

// 禁止直接读取私有子目录（JSON 同步、角色卡、场景卡）
$firstSegment = strtolower(strtok($path, '/'));
if (in_array($firstSegment, ['json', 'character_cards', 'scene_cards'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

$uploadDirReal = realpath(__DIR__ . '/uploads/');
if ($uploadDirReal === false) {
    http_response_code(500);
    exit('Upload directory missing');
}
$uploadDirReal = rtrim($uploadDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

$candidate = $uploadDirReal . str_replace('/', DIRECTORY_SEPARATOR, $path);
$filePath = realpath($candidate);

// 严格白名单：realpath 成功 + 必须以 uploads 根为前缀
if ($filePath === false
    || strlen($filePath) <= strlen($uploadDirReal)
    || strncmp($filePath, $uploadDirReal, strlen($uploadDirReal)) !== 0) {
    http_response_code(404);
    @include __DIR__ . '/404.php';
    exit;
}

// 再次校验解析后的相对路径不落入受限目录
$dbPath = str_replace(DIRECTORY_SEPARATOR, '/', substr($filePath, strlen($uploadDirReal)));
$resolvedFirst = strtolower(strtok($dbPath, '/'));
if (in_array($resolvedFirst, ['json', 'character_cards', 'scene_cards'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

if (!is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    @include __DIR__ . '/404.php';
    exit;
}

$stat = @lstat($filePath);
if ($stat === false) {
    http_response_code(404);
    exit;
}

$extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
$mimeTypes = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'gif' => 'image/gif',
    'webp' => 'image/webp', 'svg' => 'image/svg+xml',
    'bmp' => 'image/bmp',
    'mp4' => 'video/mp4', 'webm' => 'video/webm',
    'avi' => 'video/x-msvideo', 'mov' => 'video/quicktime',
    'wmv' => 'video/x-ms-wmv', 'mkv' => 'video/x-matroska',
    'm4v' => 'video/x-m4v',
];
if (!isset($mimeTypes[$extension])) {
    http_response_code(403);
    exit('Forbidden');
}
$mimeType = $mimeTypes[$extension];
$isVideo = in_array($extension, ['mp4', 'webm', 'avi', 'mov', 'wmv', 'mkv', 'm4v'], true);

// 校验该文件存在于数据库记录中（未删除），缓存 60 秒
$existsCacheKey = 'view_exists:' . ($isVideo ? 'v:' : 'i:') . md5($dbPath);
$recordExists = cacheRemember($existsCacheKey, 60, function () use ($dbPath, $isVideo) {
    $db = getDatabase();
    $table = $isVideo ? 'videos' : 'images';
    $stmt = $db->prepare("SELECT 1 FROM {$table} WHERE file_path = :path AND is_deleted = 0 LIMIT 1");
    $stmt->bindValue(':path', $dbPath, SQLITE3_TEXT);
    return $stmt->execute()->fetchArray(SQLITE3_NUM) !== false;
});

if (!$recordExists) {
    http_response_code(404);
    @include __DIR__ . '/404.php';
    exit;
}

$fileSize = (int)$stat['size'];
$mtime = (int)$stat['mtime'];
$etag = '"' . md5($filePath . ':' . $fileSize . ':' . $mtime) . '"';
$lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

// 缓存真实 MIME 校验结果
$mimeCacheKey = 'view_mime:' . md5($filePath . ':' . $mtime);
$realMime = cacheRemember($mimeCacheKey, 3600, function () use ($filePath) {
    return detectRealMime($filePath);
});

if ($realMime && $realMime !== $mimeType) {
    $compatible = false;
    if ($extension === 'svg' && strpos($realMime, 'svg') !== false) {
        $compatible = true;
    } elseif ($extension === 'm4v' && $realMime === 'video/mp4') {
        $compatible = true;
    } elseif ($extension === 'mp4' && $realMime === 'application/mp4') {
        $compatible = true;
    }
    if (!$compatible) {
        http_response_code(403);
        exit('Forbidden');
    }
}

// 条件请求命中：304 Not Modified（零文件 IO + 零数据库写入）
$ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
$ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
if (($ifNoneMatch !== '' && $ifNoneMatch === $etag)
    || ($ifModifiedSince !== '' && strtotime($ifModifiedSince) >= $mtime)) {
    header('ETag: ' . $etag);
    header('Last-Modified: ' . $lastModified);
    header('Cache-Control: public, max-age=31536000, immutable');
    http_response_code(304);
    exit;
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . $fileSize);
header('ETag: ' . $etag);
header('Last-Modified: ' . $lastModified);
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
if ($extension === 'svg') {
    header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
}
header('Content-Disposition: inline; filename="' . basename($filePath) . '"');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}

while (ob_get_level() > 0) {
    @ob_end_clean();
}

$fp = fopen($filePath, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit;
}
fpassthru($fp);
fclose($fp);

// PHP-FPM 下先刷新响应，客户端 0ms 等待
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

// 浏览量统计：APCu 可用时做内存聚合批量落库（每 10 次或 15 秒刷新一次），否则单条索引 UPDATE
$table = $isVideo ? 'videos' : 'images';
if (cacheApcuAvailable()) {
    $bufKey = cachePrefix() . 'vc:' . $table . ':' . md5($dbPath);
    $ok = false;
    $pending = apcu_inc($bufKey, 1, $ok);
    if (!$ok) {
        apcu_add($bufKey, 1, 300);
        $pending = 1;
    }
    if ($pending === 1 || ($pending % 10) === 0) {
        $delta = ($pending === 1) ? 1 : 10;
        if ($pending > 1) {
            apcu_dec($bufKey, $delta);
        } else {
            apcu_store($bufKey, 0, 300);
        }
        $db = getDatabase();
        $stmt = $db->prepare("UPDATE {$table} SET views = views + :delta WHERE file_path = :path AND is_deleted = 0");
        $stmt->bindValue(':delta', $delta, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $dbPath, SQLITE3_TEXT);
        @$stmt->execute();
    }
} else {
    $db = getDatabase();
    $stmt = $db->prepare("UPDATE {$table} SET views = views + 1 WHERE file_path = :path AND is_deleted = 0");
    $stmt->bindValue(':path', $dbPath, SQLITE3_TEXT);
    @$stmt->execute();
}

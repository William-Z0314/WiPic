<?php

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/security.php';

// 启动会话安全配置
secureSessionConfig();

function ensureSession(): void
{
    secureSessionConfig();
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function generateFilename(string $extension): string
{
    return bin2hex(random_bytes(16)) . '.' . $extension;
}

function getFileExtension(string $filename): string
{
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
}

function isAllowedFileType(string $extension): bool
{
    $allowed = array_map('strtolower', array_map('trim', explode(',', (string)getConfig('allowed_types', 'jpg,jpeg,png,gif,webp,bmp,svg'))));
    return in_array(strtolower(trim($extension)), $allowed, true);
}

function isAllowedVideoType(string $extension): bool
{
    $allowed = array_map('strtolower', array_map('trim', explode(',', (string)getConfig('allowed_video_types', 'mp4,webm,avi,mov,wmv,mkv,m4v'))));
    return in_array(strtolower(trim($extension)), $allowed, true);
}

function isImageFile(string $extension): bool
{
    $imageTypes = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'];
    return in_array(strtolower($extension), $imageTypes);
}

function isVideoFile(string $extension): bool
{
    $videoTypes = ['mp4', 'webm', 'avi', 'mov', 'wmv', 'mkv', 'm4v'];
    return in_array(strtolower($extension), $videoTypes);
}

function getMaxFileSize(): int
{
    return (int)getConfig('max_file_size', 10485760);
}

function getImageDimensions(string $filepath): array
{
    if (!file_exists($filepath)) {
        return ['width' => 0, 'height' => 0];
    }

    $info = getimagesize($filepath);
    if ($info === false) {
        return ['width' => 0, 'height' => 0];
    }

    return [
        'width' => $info[0] ?? 0,
        'height' => $info[1] ?? 0
    ];
}

/**
 * Load GD image resource using format-specific loader (lower memory than imagecreatefromstring).
 *
 * @return resource|GdImage|false
 */
function loadImageResource(string $filepath, string $extension)
{
    switch (strtolower($extension)) {
        case 'jpg':
        case 'jpeg':
            return function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($filepath) : false;
        case 'png':
            return function_exists('imagecreatefrompng') ? @imagecreatefrompng($filepath) : false;
        case 'gif':
            return function_exists('imagecreatefromgif') ? @imagecreatefromgif($filepath) : false;
        case 'webp':
            return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($filepath) : false;
        case 'bmp':
            return function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($filepath) : false;
        default:
            return false;
    }
}

function triggerAsyncThumbnail(string $filepath): void
{
    if (empty($filepath) || !file_exists($filepath)) {
        return;
    }

    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        return;
    }

    $realPath = realpath($filepath);
    if (!$realPath) {
        return;
    }

    $thumbDir = dirname($realPath) . '/thumbs';
    $thumbFilenameMd5 = md5($realPath) . '_thumb.jpg';
    $thumbSavePath = $thumbDir . '/' . $thumbFilenameMd5;

    if (file_exists($thumbSavePath)) {
        return;
    }

    $image = loadImageResource($realPath, $extension);
    if (!$image) {
        return;
    }

    $origWidth = imagesx($image);
    $origHeight = imagesy($image);
    $thumbWidth = 350;

    if ($origWidth <= $thumbWidth || $origWidth <= 0 || $origHeight <= 0) {
        imagedestroy($image);
        return;
    }

    if (!is_dir($thumbDir)) {
        @mkdir($thumbDir, 0755, true);
    }

    $thumbHeight = max(1, (int)($origHeight * ($thumbWidth / $origWidth)));
    $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);

    // Fill white background for transparent PNG/GIF/WebP when outputting JPEG
    $white = imagecolorallocate($thumb, 255, 255, 255);
    imagefill($thumb, 0, 0, $white);

    imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $origWidth, $origHeight);

    $quality = (int)getConfig('compression_quality', 85);
    @imagejpeg($thumb, $thumbSavePath, $quality);

    imagedestroy($thumb);
    imagedestroy($image);
}

function generateThumbnail(string $filepath, string $filename): ?string
{
    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));

    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        return null;
    }

    $realPath = realpath($filepath);
    if (!$realPath) {
        return null;
    }

    $thumbDir = dirname($realPath) . '/thumbs';
    if (!is_dir($thumbDir)) {
        @mkdir($thumbDir, 0755, true);
    }

    $thumbWidth = 350;
    $thumbFilenameMd5 = md5($realPath) . '_thumb.jpg';
    $thumbPath = $thumbDir . '/' . $thumbFilenameMd5;

    if (file_exists($thumbPath)) {
        return dirname($filepath) . '/thumbs/' . $thumbFilenameMd5;
    }

    $image = loadImageResource($realPath, $extension);
    if (!$image) {
        return null;
    }

    $origWidth = imagesx($image);
    $origHeight = imagesy($image);

    if ($origWidth <= $thumbWidth || $origWidth <= 0 || $origHeight <= 0) {
        imagedestroy($image);
        return null;
    }

    $thumbHeight = max(1, (int)($origHeight * ($thumbWidth / $origWidth)));
    $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);

    $white = imagecolorallocate($thumb, 255, 255, 255);
    imagefill($thumb, 0, 0, $white);

    imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $origWidth, $origHeight);

    $quality = (int)getConfig('compression_quality', 85);
    @imagejpeg($thumb, $thumbPath, $quality);

    imagedestroy($thumb);
    imagedestroy($image);

    return dirname($filepath) . '/thumbs/' . $thumbFilenameMd5;
}

function getThumbnailPath(string $filePath): ?string
{
    $baseDir = dirname(__DIR__) . '/uploads/';
    $fullPath = $baseDir . $filePath;
    $realPath = realpath($fullPath);

    if (!$realPath) {
        return null;
    }

    $thumbDir = dirname($realPath) . '/thumbs';
    $thumbFilenameMd5 = md5($realPath) . '_thumb.jpg';
    $thumbSavePath = $thumbDir . '/' . $thumbFilenameMd5;

    if (file_exists($thumbSavePath)) {
        return dirname($filePath) . '/thumbs/' . $thumbFilenameMd5;
    }

    return null;
}

function sanitizeFilename(string $filename): string
{
    $filename = preg_replace('/[^a-zA-Z0-9._-]/', '', $filename);
    return substr($filename, 0, 200);
}

function formatFileSize(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return round($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return round($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return round($bytes / 1024, 2) . ' KB';
    }
    return $bytes . ' B';
}

function logUpload(array $data): void
{
    $db = getDatabase();
    $stmt = $db->prepare('
        INSERT INTO upload_logs (user_id, username, filename, original_name, file_type, file_size, upload_ip, user_agent, status, error_message, created_at)
        VALUES (:user_id, :username, :filename, :original_name, :file_type, :file_size, :upload_ip, :user_agent, :status, :error_message, beijing_time())
    ');
    $stmt->bindValue(':user_id', $data['user_id'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':username', $data['username'] ?? 'guest', SQLITE3_TEXT);
    $stmt->bindValue(':filename', $data['filename'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':original_name', $data['original_name'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':file_type', $data['file_type'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':file_size', $data['file_size'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':upload_ip', $data['upload_ip'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':user_agent', $data['user_agent'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':status', $data['status'] ?? 'success', SQLITE3_TEXT);
    $stmt->bindValue(':error_message', $data['error_message'] ?? '', SQLITE3_TEXT);
    $stmt->execute();
}

function logActivity(string $actionType, array $data = []): void
{
    $db = getDatabase();
    $stmt = $db->prepare('
        INSERT INTO activity_logs (action_type, user_id, username, ip, user_agent, details, status, error_message, created_at)
        VALUES (:action_type, :user_id, :username, :ip, :user_agent, :details, :status, :error_message, beijing_time())
    ');
    $stmt->bindValue(':action_type', $actionType, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $data['user_id'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':username', $data['username'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':ip', $data['ip'] ?? getClientIP(), SQLITE3_TEXT);
    $stmt->bindValue(':user_agent', $data['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''), SQLITE3_TEXT);
    $stmt->bindValue(':details', $data['details'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':status', $data['status'] ?? 'success', SQLITE3_TEXT);
    $stmt->bindValue(':error_message', $data['error_message'] ?? '', SQLITE3_TEXT);
    $stmt->execute();
}

function getActivityLogs(int $page = 1, int $perPage = 50, array $filters = []): array
{
    $db = getDatabase();
    $offset = ($page - 1) * $perPage;
    $conditions = [];
    $params = [];

    if (!empty($filters['action_type'])) {
        $conditions[] = 'action_type = :action_type';
        $params[':action_type'] = $filters['action_type'];
    }
    if (!empty($filters['user_id'])) {
        $conditions[] = 'user_id = :user_id';
        $params[':user_id'] = (int)$filters['user_id'];
    }
    if (!empty($filters['date_from'])) {
        $conditions[] = 'created_at >= :date_from';
        $params[':date_from'] = $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
        $conditions[] = 'created_at <= :date_to';
        $params[':date_to'] = $filters['date_to'];
    }
    if (!empty($filters['ip'])) {
        $conditions[] = 'ip LIKE :ip';
        $params[':ip'] = '%' . $filters['ip'] . '%';
    }
    if (!empty($filters['search'])) {
        $conditions[] = '(username LIKE :search OR details LIKE :search OR ip LIKE :search OR action_type LIKE :search)';
        $params[':search'] = '%' . $filters['search'] . '%';
    }

    $where = '';
    if (!empty($conditions)) {
        $where = 'WHERE ' . implode(' AND ', $conditions);
    }

    $countStmt = $db->prepare('SELECT COUNT(*) as total FROM activity_logs ' . $where);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    $countResult = $countStmt->execute();
    $total = $countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

    $sql = 'SELECT * FROM activity_logs ' . $where . ' ORDER BY created_at DESC LIMIT :limit OFFSET :offset';
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $logs = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $logs[] = $row;
    }

    return [
        'data' => $logs,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => (int)$total,
            'total_pages' => ceil($total / $perPage)
        ]
    ];
}

function getUploadLogs(int $page = 1, int $perPage = 50): array
{
    $db = getDatabase();
    $offset = ($page - 1) * $perPage;

    $totalResult = $db->query('SELECT COUNT(*) as cnt FROM upload_logs');
    $total = $totalResult->fetchArray(SQLITE3_ASSOC)['cnt'];

    $stmt = $db->prepare('SELECT * FROM upload_logs ORDER BY created_at DESC LIMIT :limit OFFSET :offset');
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $data = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $data[] = $row;
    }

    return [
        'data' => $data,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => ceil($total / $perPage)
        ]
    ];
}

function getClientIP(): string
{
    return getTrustedClientIp();
}

function checkUploadPermission(string $type = 'image', ?int $overrideUserId = null): array
{
    $userId = $overrideUserId !== null ? $overrideUserId : (int)($_SESSION['user_id'] ?? 0);
    $isAdminSess = isset($_SESSION) && !empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;

    if (getConfig('login_required_upload', false)) {
        if ($userId <= 0 && !$isAdminSess) {
            return ['success' => false, 'error' => 'Login required to upload'];
        }
    }

    $ip = getClientIP();

    if (getConfig('enable_ip_blacklist', false)) {
        $blacklist = explode(',', (string)getConfig('ip_blacklist', ''));
        foreach ($blacklist as $blockedIP) {
            $blockedIP = trim($blockedIP);
            if (!empty($blockedIP) && ($ip === $blockedIP || ipInRange($ip, $blockedIP) || strpos($ip, $blockedIP) === 0)) {
                return ['success' => false, 'error' => 'Your IP is blocked'];
            }
        }
    }

    if (getConfig('enable_ip_whitelist', false)) {
        $whitelist = explode(',', (string)getConfig('ip_whitelist', ''));
        $inWhitelist = false;
        foreach ($whitelist as $allowedIP) {
            $allowedIP = trim($allowedIP);
            if (!empty($allowedIP) && ($ip === $allowedIP || ipInRange($ip, $allowedIP) || strpos($ip, $allowedIP) === 0)) {
                $inWhitelist = true;
                break;
            }
        }
        if (!$inWhitelist) {
            return ['success' => false, 'error' => 'Your IP is not in the whitelist'];
        }
    }

    $todayStart = date('Y-m-d 00:00:00');
    if ($userId > 0) {
        $group = getUserEffectiveGroup($userId);
        $maxUploadCount = (int)($group['max_upload_count'] ?? 0);
        if ($maxUploadCount > 0) {
            $db = getDatabase();
            if ($type === 'video') {
                $stmt = $db->prepare('SELECT COUNT(*) FROM videos WHERE user_id = :user_id AND is_deleted = 0 AND created_at >= :today_start');
            } else {
                $stmt = $db->prepare('SELECT COUNT(*) FROM images WHERE user_id = :user_id AND is_deleted = 0 AND created_at >= :today_start');
            }
            $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
            $stmt->bindValue(':today_start', $todayStart, SQLITE3_TEXT);
            $count = (int)$stmt->execute()->fetchArray()[0];
            if ($count >= $maxUploadCount) {
                return ['success' => false, 'error' => "Daily upload limit reached. Limit: {$maxUploadCount} files per day"];
            }
        }
    } elseif (!$isAdminSess) {
        $guestGroup = getUserEffectiveGroup(0);
        if ($type === 'video' && isset($guestGroup['allow_video_upload']) && empty($guestGroup['allow_video_upload'])) {
            return ['success' => false, 'error' => 'Guest group does not allow video upload'];
        }
        $dailyLimit = (int)getConfig('daily_upload_limit', 0);
        if ($dailyLimit <= 0 && !empty($guestGroup['max_upload_count'])) {
            $dailyLimit = (int)$guestGroup['max_upload_count'];
        }
        if ($dailyLimit > 0) {
            $db = getDatabase();
            if ($type === 'video') {
                $stmt = $db->prepare('SELECT COUNT(*) FROM videos WHERE upload_ip = :ip AND is_deleted = 0 AND created_at >= :today_start');
            } else {
                $stmt = $db->prepare('SELECT COUNT(*) FROM images WHERE upload_ip = :ip AND is_deleted = 0 AND created_at >= :today_start');
            }
            $stmt->bindValue(':ip', $ip, SQLITE3_TEXT);
            $stmt->bindValue(':today_start', $todayStart, SQLITE3_TEXT);
            $count = (int)$stmt->execute()->fetchArray()[0];
            if ($count >= $dailyLimit) {
                return ['success' => false, 'error' => "Daily upload limit reached. Limit: {$dailyLimit} files per day"];
            }
        }
    }

    return ['success' => true];
}

function getUserAlbums(int $userId): array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM albums WHERE user_id = :user_id ORDER BY is_default DESC, created_at DESC');
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $albums = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $albums[] = $row;
    }
    return $albums;
}

function getAlbum(int $albumId, int $userId = 0): ?array
{
    $db = getDatabase();
    if ($userId > 0) {
        $stmt = $db->prepare('SELECT * FROM albums WHERE id = :id AND user_id = :user_id');
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    } else {
        $stmt = $db->prepare('SELECT * FROM albums WHERE id = :id');
    }
    $stmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return $row;
    }
    return null;
}

function createAlbum(string $name, int $userId): array
{
    $db = getDatabase();
    $name = trim($name);
    if (empty($name)) {
        return ['result' => 'error', 'success' => false, 'error' => 'Album name cannot be empty'];
    }

    $stmt = $db->prepare('INSERT INTO albums (name, user_id) VALUES (:name, :user_id)');
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($result) {
        $albumId = $db->lastInsertRowID();
        return ['result' => 'success', 'success' => true, 'album_id' => $albumId];
    }
    return ['result' => 'error', 'success' => false, 'error' => 'Failed to create album'];
}

function renameAlbum(int $albumId, string $newName, int $userId): array
{
    $db = getDatabase();
    $newName = trim($newName);
    if (empty($newName)) {
        return ['success' => false, 'error' => 'Album name cannot be empty'];
    }

    $album = getAlbum($albumId, $userId);
    if (!$album) {
        return ['result' => 'error', 'success' => false, 'error' => 'Album not found'];
    }

    if ($album['is_default']) {
        return ['success' => false, 'error' => 'Cannot rename default album'];
    }

    $stmt = $db->prepare('UPDATE albums SET name = :name, updated_at = beijing_time() WHERE id = :id AND user_id = :user_id');
    $stmt->bindValue(':name', $newName, SQLITE3_TEXT);
    $stmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return ['success' => true];
}

function deleteAlbum(int $albumId, int $userId): array
{
    $db = getDatabase();

    $album = getAlbum($albumId, $userId);
    if (!$album) {
        return ['success' => false, 'error' => 'Album not found'];
    }

    if ($album['is_default']) {
        return ['success' => false, 'error' => 'Cannot delete default album'];
    }

    $defaultAlbum = getDefaultAlbum($userId);
    if (!$defaultAlbum) {
        return ['success' => false, 'error' => 'Default album not found'];
    }

    $moveStmt = $db->prepare('UPDATE images SET album_id = :default_id WHERE album_id = :album_id AND user_id = :user_id');
    $moveStmt->bindValue(':default_id', $defaultAlbum['id'], SQLITE3_INTEGER);
    $moveStmt->bindValue(':album_id', $albumId, SQLITE3_INTEGER);
    $moveStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $moveStmt->execute();

    $moveStmt2 = $db->prepare('UPDATE videos SET album_id = :default_id WHERE album_id = :album_id AND user_id = :user_id');
    $moveStmt2->bindValue(':default_id', $defaultAlbum['id'], SQLITE3_INTEGER);
    $moveStmt2->bindValue(':album_id', $albumId, SQLITE3_INTEGER);
    $moveStmt2->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $moveStmt2->execute();

    $stmt = $db->prepare('DELETE FROM albums WHERE id = :id AND user_id = :user_id AND is_default = 0');
    $stmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    updateAlbumCounts($userId);

    return ['success' => true];
}

function getDefaultAlbum(int $userId): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM albums WHERE user_id = :user_id AND is_default = 1');
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return $row;
    }

    $stmt = $db->prepare('SELECT * FROM albums WHERE user_id = :user_id ORDER BY created_at ASC LIMIT 1');
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $updateStmt = $db->prepare('UPDATE albums SET is_default = 1 WHERE id = :id');
        $updateStmt->bindValue(':id', $row['id'], SQLITE3_INTEGER);
        $updateStmt->execute();
        return $row;
    }

    $insertStmt = $db->prepare('INSERT INTO albums (name, user_id, is_default) VALUES (:name, :user_id, 1)');
    $insertStmt->bindValue(':name', '默认', SQLITE3_TEXT);
    $insertStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $insertStmt->execute();

    $stmt = $db->prepare('SELECT * FROM albums WHERE user_id = :user_id AND is_default = 1');
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    return $result->fetchArray(SQLITE3_ASSOC) ?: null;
}

function updateAlbumCounts(int $userId): void
{
    $db = getDatabase();
    $albums = getUserAlbums($userId);
    if (empty($albums)) {
        return;
    }

    $counts = [];
    $imgStmt = $db->prepare('SELECT album_id, COUNT(*) as cnt FROM images WHERE user_id = :user_id AND is_deleted = 0 GROUP BY album_id');
    $imgStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $res = $imgStmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $aid = (int)$row['album_id'];
        $counts[$aid] = ($counts[$aid] ?? 0) + (int)$row['cnt'];
    }

    $vidStmt = $db->prepare('SELECT album_id, COUNT(*) as cnt FROM videos WHERE user_id = :user_id AND is_deleted = 0 GROUP BY album_id');
    $vidStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $res = $vidStmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $aid = (int)$row['album_id'];
        $counts[$aid] = ($counts[$aid] ?? 0) + (int)$row['cnt'];
    }

    $db->exec('BEGIN IMMEDIATE');
    try {
        $updateStmt = $db->prepare('UPDATE albums SET image_count = :count WHERE id = :id');
        foreach ($albums as $album) {
            $aid = (int)$album['id'];
            $updateStmt->reset();
            $updateStmt->bindValue(':count', $counts[$aid] ?? 0, SQLITE3_INTEGER);
            $updateStmt->bindValue(':id', $aid, SQLITE3_INTEGER);
            $updateStmt->execute();
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
    }
}

function moveImagesToAlbum(array $imageIds, int $targetAlbumId, int $userId): array
{
    $db = getDatabase();

    $album = getAlbum($targetAlbumId, $userId);
    if (!$album) {
        return ['success' => false, 'error' => 'Target album not found'];
    }

    $cleanIds = array_values(array_filter(array_map('intval', $imageIds), function ($v) {
        return $v > 0;
    }));
    if (empty($cleanIds)) {
        return ['success' => true, 'updated' => 0];
    }

    $placeholders = implode(',', $cleanIds);
    $stmt = $db->prepare("UPDATE images SET album_id = :album_id WHERE id IN ({$placeholders}) AND user_id = :user_id");
    $stmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
    $updated = $db->changes();

    updateAlbumCounts($userId);

    return ['success' => true, 'updated' => $updated];
}

function moveVideosToAlbum(array $videoIds, int $targetAlbumId, int $userId): array
{
    $db = getDatabase();

    $album = getAlbum($targetAlbumId, $userId);
    if (!$album) {
        return ['success' => false, 'error' => 'Target album not found'];
    }

    $cleanIds = array_values(array_filter(array_map('intval', $videoIds), function ($v) {
        return $v > 0;
    }));
    if (empty($cleanIds)) {
        return ['success' => true, 'updated' => 0];
    }

    $placeholders = implode(',', $cleanIds);
    $stmt = $db->prepare("UPDATE videos SET album_id = :album_id WHERE id IN ({$placeholders}) AND user_id = :user_id");
    $stmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
    $updated = $db->changes();

    updateAlbumCounts($userId);

    return ['success' => true, 'updated' => $updated];
}

function ensureUserDefaultAlbum(int $userId): void
{
    getDefaultAlbum($userId);
}

function generateShareToken(): string
{
    return bin2hex(random_bytes(16));
}

function getAlbumByToken(string $token): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM albums WHERE share_token = :token');
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return $row;
    }
    return null;
}

function isAlbumShareValid(array $album): bool
{
    if (empty($album['share_token']) || $album['is_public'] != 1) {
        return false;
    }

    if (!empty($album['expires_at'])) {
        $expiresAt = strtotime($album['expires_at']);
        if ($expiresAt && $expiresAt < time()) {
            return false;
        }
    }

    return true;
}

function createOrUpdateShareLink(int $albumId, int $userId, bool $isPublic, ?string $password = null, ?string $expiresAt = null): array
{
    $db = getDatabase();

    $album = getAlbum($albumId, $userId);
    if (!$album) {
        return ['result' => 'error', 'success' => false, 'error' => 'Album not found'];
    }

    $shareToken = $album['share_token'];
    if (empty($shareToken)) {
        $shareToken = generateShareToken();
    }

    $hashedPassword = '';
    if ($isPublic && !empty($password)) {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
    }

    $stmt = $db->prepare('
        UPDATE albums SET
            share_token = :token,
            is_public = :is_public,
            password = :password,
            expires_at = :expires_at,
            updated_at = beijing_time()
        WHERE id = :id AND user_id = :user_id
    ');

    $stmt->bindValue(':token', $shareToken, SQLITE3_TEXT);
    $stmt->bindValue(':is_public', $isPublic ? 1 : 0, SQLITE3_INTEGER);
    $stmt->bindValue(':password', $hashedPassword, SQLITE3_TEXT);
    $stmt->bindValue(':expires_at', $expiresAt, SQLITE3_TEXT);
    $stmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return [
        'result' => 'success',
        'success' => true,
        'token' => $shareToken,
        'share_url' => rtrim(getConfig('site_url', 'http://localhost'), '/') . '/share.php?token=' . $shareToken
    ];
}

function disableShareLink(int $albumId, int $userId): array
{
    $db = getDatabase();

    $album = getAlbum($albumId, $userId);
    if (!$album) {
        return ['result' => 'error', 'success' => false, 'error' => 'Album not found'];
    }

    $stmt = $db->prepare('
        UPDATE albums SET
            is_public = 0,
            share_token = "",
            password = "",
            expires_at = NULL,
            updated_at = beijing_time()
        WHERE id = :id AND user_id = :user_id
    ');

    $stmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return ['result' => 'success', 'success' => true];
}

function verifyAlbumSharePassword(array $album, string $password): bool
{
    if (empty($album['password'])) {
        return true;
    }
    return password_verify($password, $album['password']);
}

function incrementShareViewCount(int $albumId): void
{
    $db = getDatabase();
    $stmt = $db->prepare('UPDATE albums SET view_count = view_count + 1 WHERE id = :id');
    $stmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
    $stmt->execute();
}

function getAlbumShareInfo(int $albumId, int $userId): array
{
    $album = getAlbum($albumId, $userId);
    if (!$album) {
        return ['result' => 'error', 'success' => false, 'error' => 'Album not found'];
    }

    $siteUrl = rtrim(getConfig('site_url', 'http://localhost'), '/');
    $isValid = isAlbumShareValid($album);

    return [
        'result' => 'success',
        'success' => true,
        'album' => [
            'id' => $album['id'],
            'name' => $album['name'],
            'share_token' => $album['share_token'],
            'is_public' => $album['is_public'] == 1,
            'is_protected' => !empty($album['password']),
            'expires_at' => $album['expires_at'],
            'view_count' => $album['view_count'],
            'is_valid' => $isValid,
            'share_url' => $isValid ? $siteUrl . '/share.php?token=' . $album['share_token'] : null
        ]
    ];
}

function copyAlbumToUser(int $albumId, int $targetUserId, int $targetAlbumId): array
{
    $db = getDatabase();

    $sourceAlbum = getAlbum($albumId);
    if (!$sourceAlbum || !isAlbumShareValid($sourceAlbum)) {
        return ['result' => 'error', 'success' => false, 'error' => 'Source album not found or not shared'];
    }

    $targetAlbum = getAlbum($targetAlbumId, $targetUserId);
    if (!$targetAlbum) {
        return ['result' => 'error', 'success' => false, 'error' => 'Target album not found'];
    }

    $copiedImages = 0;
    $copiedVideos = 0;
    $now = getBeijingTime();

    $db->exec('BEGIN IMMEDIATE');
    try {
        $imgFetch = $db->prepare('SELECT * FROM images WHERE album_id = :source_id AND user_id = :source_user AND is_deleted = 0');
        $imgFetch->bindValue(':source_id', $albumId, SQLITE3_INTEGER);
        $imgFetch->bindValue(':source_user', (int)$sourceAlbum['user_id'], SQLITE3_INTEGER);
        $imgRes = $imgFetch->execute();

        $imgInsert = $db->prepare('
            INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
            VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :width, :height, :md5, :sha256, :upload_ip, :target_user, :target_album, :delete_token, :created_at)
        ');
        while ($row = $imgRes->fetchArray(SQLITE3_ASSOC)) {
            $ext = getFileExtension($row['filename']);
            $imgInsert->reset();
            $imgInsert->bindValue(':filename', generateFilename($ext ?: 'jpg'), SQLITE3_TEXT);
            $imgInsert->bindValue(':original_name', $row['original_name'], SQLITE3_TEXT);
            $imgInsert->bindValue(':file_path', $row['file_path'], SQLITE3_TEXT);
            $imgInsert->bindValue(':file_size', (int)$row['file_size'], SQLITE3_INTEGER);
            $imgInsert->bindValue(':file_type', $row['file_type'], SQLITE3_TEXT);
            $imgInsert->bindValue(':width', (int)$row['width'], SQLITE3_INTEGER);
            $imgInsert->bindValue(':height', (int)$row['height'], SQLITE3_INTEGER);
            $imgInsert->bindValue(':md5', $row['md5'], SQLITE3_TEXT);
            $imgInsert->bindValue(':sha256', $row['sha256'], SQLITE3_TEXT);
            $imgInsert->bindValue(':upload_ip', $row['upload_ip'], SQLITE3_TEXT);
            $imgInsert->bindValue(':target_user', $targetUserId, SQLITE3_INTEGER);
            $imgInsert->bindValue(':target_album', $targetAlbumId, SQLITE3_INTEGER);
            $imgInsert->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
            $imgInsert->bindValue(':created_at', $now, SQLITE3_TEXT);
            $imgInsert->execute();
            $copiedImages += $db->changes();
        }

        $vidFetch = $db->prepare('SELECT * FROM videos WHERE album_id = :source_id AND user_id = :source_user AND is_deleted = 0');
        $vidFetch->bindValue(':source_id', $albumId, SQLITE3_INTEGER);
        $vidFetch->bindValue(':source_user', (int)$sourceAlbum['user_id'], SQLITE3_INTEGER);
        $vidRes = $vidFetch->execute();

        $vidInsert = $db->prepare('
            INSERT INTO videos (filename, original_name, file_path, file_size, file_type, duration, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
            VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :duration, :width, :height, :md5, :sha256, :upload_ip, :target_user, :target_album, :delete_token, :created_at)
        ');
        while ($row = $vidRes->fetchArray(SQLITE3_ASSOC)) {
            $ext = getFileExtension($row['filename']);
            $vidInsert->reset();
            $vidInsert->bindValue(':filename', generateFilename($ext ?: 'mp4'), SQLITE3_TEXT);
            $vidInsert->bindValue(':original_name', $row['original_name'], SQLITE3_TEXT);
            $vidInsert->bindValue(':file_path', $row['file_path'], SQLITE3_TEXT);
            $vidInsert->bindValue(':file_size', (int)$row['file_size'], SQLITE3_INTEGER);
            $vidInsert->bindValue(':file_type', $row['file_type'], SQLITE3_TEXT);
            $vidInsert->bindValue(':duration', (float)$row['duration'], SQLITE3_FLOAT);
            $vidInsert->bindValue(':width', (int)$row['width'], SQLITE3_INTEGER);
            $vidInsert->bindValue(':height', (int)$row['height'], SQLITE3_INTEGER);
            $vidInsert->bindValue(':md5', $row['md5'], SQLITE3_TEXT);
            $vidInsert->bindValue(':sha256', $row['sha256'], SQLITE3_TEXT);
            $vidInsert->bindValue(':upload_ip', $row['upload_ip'], SQLITE3_TEXT);
            $vidInsert->bindValue(':target_user', $targetUserId, SQLITE3_INTEGER);
            $vidInsert->bindValue(':target_album', $targetAlbumId, SQLITE3_INTEGER);
            $vidInsert->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
            $vidInsert->bindValue(':created_at', $now, SQLITE3_TEXT);
            $vidInsert->execute();
            $copiedVideos += $db->changes();
        }

        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['result' => 'error', 'success' => false, 'error' => 'Failed to copy album'];
    }

    updateAlbumCounts($targetUserId);
    cacheBumpVersion('images');
    cacheBumpVersion('videos');
    cacheBumpVersion('stats');

    return [
        'result' => 'success',
        'success' => true,
        'copied_images' => $copiedImages,
        'copied_videos' => $copiedVideos
    ];
}

function logApiRequest(array $data): void
{
    $db = getDatabase();
    $stmt = $db->prepare('
        INSERT INTO api_request_logs (
            api_endpoint, http_method, request_ip, user_agent, request_headers,
            request_body, request_params, response_code, response_body,
            response_time, user_id, api_key_id, api_key_name, created_at
        ) VALUES (
            :api_endpoint, :http_method, :request_ip, :user_agent, :request_headers,
            :request_body, :request_params, :response_code, :response_body,
            :response_time, :user_id, :api_key_id, :api_key_name, beijing_time()
        )
    ');

    $stmt->bindValue(':api_endpoint', $data['api_endpoint'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':http_method', $data['http_method'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':request_ip', $data['request_ip'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':user_agent', $data['user_agent'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':request_headers', $data['request_headers'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':request_body', $data['request_body'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':request_params', $data['request_params'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':response_code', $data['response_code'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':response_body', $data['response_body'] ?? '', SQLITE3_TEXT);
    $stmt->bindValue(':response_time', $data['response_time'] ?? 0, SQLITE3_FLOAT);
    $stmt->bindValue(':user_id', $data['user_id'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':api_key_id', $data['api_key_id'] ?? 0, SQLITE3_INTEGER);
    $stmt->bindValue(':api_key_name', $data['api_key_name'] ?? '', SQLITE3_TEXT);

    $stmt->execute();
}

function getApiRequestLogs(int $page = 1, int $perPage = 20, array $filters = []): array
{
    $db = getDatabase();
    $where = [];
    $params = [];

    if (!empty($filters['api_endpoint'])) {
        $where[] = 'api_endpoint LIKE :endpoint';
        $params[':endpoint'] = '%' . $filters['api_endpoint'] . '%';
    }

    if (!empty($filters['http_method'])) {
        $where[] = 'http_method = :method';
        $params[':method'] = $filters['http_method'];
    }

    if (!empty($filters['ip'])) {
        $where[] = 'request_ip LIKE :ip';
        $params[':ip'] = '%' . $filters['ip'] . '%';
    }

    if (!empty($filters['response_code'])) {
        $where[] = 'response_code = :code';
        $params[':code'] = $filters['response_code'];
    }

    if (!empty($filters['date_from'])) {
        $where[] = 'created_at >= :date_from';
        $params[':date_from'] = $filters['date_from'] . ' 00:00:00';
    }

    if (!empty($filters['date_to'])) {
        $where[] = 'created_at <= :date_to';
        $params[':date_to'] = $filters['date_to'] . ' 23:59:59';
    }

    $whereClause = '';
    if (!empty($where)) {
        $whereClause = 'WHERE ' . implode(' AND ', $where);
    }

    $countSql = "SELECT COUNT(*) as total FROM api_request_logs $whereClause";
    $countStmt = $db->prepare($countSql);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value, SQLITE3_TEXT);
    }
    $countResult = $countStmt->execute();
    $total = $countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

    $offset = ($page - 1) * $perPage;
    $sql = "SELECT * FROM api_request_logs $whereClause ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, SQLITE3_TEXT);
    }
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);

    $result = $stmt->execute();
    $logs = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $logs[] = $row;
    }

    return [
        'success' => true,
        'data' => $logs,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => (int)$total,
            'total_pages' => ceil($total / $perPage)
        ]
    ];
}

function getBeijingTime(): string
{
    return gmdate('Y-m-d H:i:s', time() + 8 * 3600);
}

function checkImageDimensions(string $filepath): array
{
    $minWidth = (int)getConfig('min_image_width', 0);
    $minHeight = (int)getConfig('min_image_height', 0);
    $maxWidth = (int)getConfig('max_image_width', 0);
    $maxHeight = (int)getConfig('max_image_height', 0);

    if ($minWidth == 0 && $minHeight == 0 && $maxWidth == 0 && $maxHeight == 0) {
        return ['success' => true];
    }

    $info = getImageDimensions($filepath);
    if ($info['width'] == 0 || $info['height'] == 0) {
        return ['success' => true];
    }

    if ($minWidth > 0 && $info['width'] < $minWidth) {
        return ['success' => false, 'error' => "Image width must be at least {$minWidth} pixels"];
    }
    if ($minHeight > 0 && $info['height'] < $minHeight) {
        return ['success' => false, 'error' => "Image height must be at least {$minHeight} pixels"];
    }
    if ($maxWidth > 0 && $info['width'] > $maxWidth) {
        return ['success' => false, 'error' => "Image width must not exceed {$maxWidth} pixels"];
    }
    if ($maxHeight > 0 && $info['height'] > $maxHeight) {
        return ['success' => false, 'error' => "Image height must not exceed {$maxHeight} pixels"];
    }

    return ['success' => true];
}

function _resolveWatermarkFont(): ?string
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }

    $candidates = [
        __DIR__ . '/../fonts/NotoSansSC-Regular.ttf',
        __DIR__ . '/../fonts/wqy-microhei.ttc',
        __DIR__ . '/../fonts/simhei.ttf',
        __DIR__ . '/../fonts/msyh.ttf',
        '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
        '/usr/share/fonts/truetype/wqy/wqy-zenhei.ttc',
        '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
        '/usr/share/fonts/truetype/noto/NotoSansCJK-Regular.ttc',
        '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf',
        '/System/Library/Fonts/PingFang.ttc',
        '/System/Library/Fonts/STHeiti Medium.ttc',
        '/System/Library/Fonts/Supplemental/Arial Unicode.ttf',
        'C:\Windows\Fonts\msyh.ttc',
        'C:\Windows\Fonts\simhei.ttf',
        'C:\Windows\Fonts\segouib.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
    ];

    foreach ($candidates as $path) {
        if (is_file($path) && is_readable($path)) {
            $cached = $path;
            return $cached;
        }
    }

    $cached = null;
    return null;
}

function _applyTextWatermarkToGd($image, string $text, int $fontSize, float $opacity, string $position): bool
{
    if (!$image || $text === '') {
        return false;
    }

    $width = imagesx($image);
    $height = imagesy($image);
    $opacity = max(0.05, min(1.0, $opacity));
    $fontSize = max(8, min(200, $fontSize));

    imagealphablending($image, true);
    imagesavealpha($image, true);

    $fontFile = _resolveWatermarkFont();
    $ttfSupported = function_exists('imagettftext') && function_exists('imagettfbbox') && $fontFile !== null;

    if (!$ttfSupported) {
        $gdFont = 5;
        $asciiText = preg_replace('/[^\x20-\x7E]/', '', $text);
        if ($asciiText === '') {
            $asciiText = 'WiPic';
        }
        $textWidth = imagefontwidth($gdFont) * strlen($asciiText);
        $textHeight = imagefontheight($gdFont);
        switch ($position) {
            case '右下':
                $x = max(4, $width - $textWidth - 12);
                $y = max(4, $height - $textHeight - 12);
                break;
            case '左下':
                $x = 12;
                $y = max(4, $height - $textHeight - 12);
                break;
            case '右上':
                $x = max(4, $width - $textWidth - 12);
                $y = 12;
                break;
            case '左上':
                $x = 12;
                $y = 12;
                break;
            case '居中':
            default:
                $x = max(4, (int)(($width - $textWidth) / 2));
                $y = max(4, (int)(($height - $textHeight) / 2));
                break;
        }
        $alpha = (int)round((1.0 - $opacity) * 127);
        $shadowColor = imagecolorallocatealpha($image, 0, 0, 0, min(127, $alpha + 20));
        $textColor = imagecolorallocatealpha($image, 255, 255, 255, $alpha);
        imagestring($image, $gdFont, $x + 1, $y + 1, $asciiText, $shadowColor);
        imagestring($image, $gdFont, $x, $y, $asciiText, $textColor);
        return true;
    }

    $angle = 0;
    $bbox = @imagettfbbox($fontSize, $angle, $fontFile, $text);
    if ($bbox === false) {
        return false;
    }

    $textWidth = abs($bbox[2] - $bbox[0]);
    $textHeight = abs($bbox[7] - $bbox[1]);
    $margin = max(12, (int)round(min($width, $height) * 0.02));

    switch ($position) {
        case '右下':
            $x = $width - $textWidth - $margin;
            $y = $height - $margin;
            break;
        case '左下':
            $x = $margin;
            $y = $height - $margin;
            break;
        case '右上':
            $x = $width - $textWidth - $margin;
            $y = $textHeight + $margin;
            break;
        case '左上':
            $x = $margin;
            $y = $textHeight + $margin;
            break;
        case '居中':
        default:
            $x = ($width - $textWidth) / 2;
            $y = ($height + $textHeight) / 2;
            break;
    }

    $x = max(4, (int)round($x));
    $y = max($textHeight + 4, (int)round($y));

    $alpha = (int)round((1.0 - $opacity) * 127);
    $shadowColor = imagecolorallocatealpha($image, 0, 0, 0, min(127, $alpha + 15));
    $textColor = imagecolorallocatealpha($image, 255, 255, 255, $alpha);

    if ($shadowColor === false || $textColor === false) {
        $shadowColor = imagecolorallocate($image, 0, 0, 0);
        $textColor = imagecolorallocate($image, 255, 255, 255);
    }

    @imagettftext($image, $fontSize, $angle, $x + 2, $y + 2, $shadowColor, $fontFile, $text);
    @imagettftext($image, $fontSize, $angle, $x, $y, $textColor, $fontFile, $text);
    return true;
}

function _applyImageWatermarkToGd($image, string $watermarkUrl): bool
{
    if (!$image || $watermarkUrl === '' || !_isSafeExternalUrl($watermarkUrl)) {
        return false;
    }

    $ctx = stream_context_create([
        'http' => [
            'timeout' => 5,
            'follow_location' => 0,
            'user_agent' => 'WiPic/1.0',
        ],
    ]);
    $watermarkContent = @file_get_contents($watermarkUrl, false, $ctx, 0, 5 * 1024 * 1024);
    if ($watermarkContent === false || $watermarkContent === '') {
        return false;
    }

    $watermark = @imagecreatefromstring($watermarkContent);
    if (!$watermark) {
        return false;
    }

    $width = imagesx($image);
    $height = imagesy($image);
    $wmWidth = imagesx($watermark);
    $wmHeight = imagesy($watermark);

    $maxWmWidth = max(32, (int)round($width * 0.3));
    if ($wmWidth > $maxWmWidth && $wmWidth > 0) {
        $ratio = $maxWmWidth / $wmWidth;
        $newWmW = $maxWmWidth;
        $newWmH = max(1, (int)round($wmHeight * $ratio));
        $scaled = imagecreatetruecolor($newWmW, $newWmH);
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        $trans = imagecolorallocatealpha($scaled, 0, 0, 0, 127);
        imagefill($scaled, 0, 0, $trans);
        imagecopyresampled($scaled, $watermark, 0, 0, 0, 0, $newWmW, $newWmH, $wmWidth, $wmHeight);
        imagedestroy($watermark);
        $watermark = $scaled;
        $wmWidth = $newWmW;
        $wmHeight = $newWmH;
    }

    imagealphablending($image, true);
    imagesavealpha($image, true);

    $position = (string)getConfig('watermark_position', '右下');
    $margin = max(10, (int)round(min($width, $height) * 0.02));
    switch ($position) {
        case '右下':
            $destX = $width - $wmWidth - $margin;
            $destY = $height - $wmHeight - $margin;
            break;
        case '左下':
            $destX = $margin;
            $destY = $height - $wmHeight - $margin;
            break;
        case '右上':
            $destX = $width - $wmWidth - $margin;
            $destY = $margin;
            break;
        case '左上':
            $destX = $margin;
            $destY = $margin;
            break;
        case '居中':
        default:
            $destX = (int)round(($width - $wmWidth) / 2);
            $destY = (int)round(($height - $wmHeight) / 2);
            break;
    }

    imagecopy($image, $watermark, max(0, $destX), max(0, $destY), 0, 0, $wmWidth, $wmHeight);
    imagedestroy($watermark);
    return true;
}

function _encodeGdImage($image, string $targetPath, string $extension, int $quality): bool
{
    $ext = strtolower($extension);
    $quality = max(1, min(100, $quality));

    if ($ext === 'png' || $ext === 'webp' || $ext === 'gif') {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }

    switch ($ext) {
        case 'jpg':
        case 'jpeg':
            imageinterlace($image, true);
            return @imagejpeg($image, $targetPath, $quality);
        case 'png':
            return @imagepng($image, $targetPath, 9, PNG_ALL_FILTERS);
        case 'webp':
            return function_exists('imagewebp') ? @imagewebp($image, $targetPath, $quality) : false;
        case 'gif':
            return @imagegif($image, $targetPath);
        case 'bmp':
            return function_exists('imagebmp') ? @imagebmp($image, $targetPath) : false;
        default:
            return false;
    }
}

function processUploadedImage(string $filepath, string $extension): array
{
    $ext = strtolower($extension);
    if ($ext === 'svg') {
        return ['success' => true, 'filepath' => $filepath, 'extension' => 'svg'];
    }

    $origSize = @filesize($filepath);
    $orientation = 1;
    if (($ext === 'jpg' || $ext === 'jpeg') && function_exists('exif_read_data')) {
        $exif = @exif_read_data($filepath);
        if (is_array($exif) && !empty($exif['Orientation'])) {
            $orientation = (int)$exif['Orientation'];
        }
    }

    $image = loadImageResource($filepath, $ext);
    if (!$image) {
        return ['success' => false, 'error' => '图片处理失败（疑似异常或损坏）'];
    }

    if ($orientation === 3) {
        $rotated = @imagerotate($image, 180, 0);
        if ($rotated) { imagedestroy($image); $image = $rotated; }
    } elseif ($orientation === 6) {
        $rotated = @imagerotate($image, -90, 0);
        if ($rotated) { imagedestroy($image); $image = $rotated; }
    } elseif ($orientation === 8) {
        $rotated = @imagerotate($image, 90, 0);
        if ($rotated) { imagedestroy($image); $image = $rotated; }
    }

    $watermarkApplied = false;
    if (getConfig('watermark_enabled', false) && in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        $wmUrl = trim((string)getConfig('watermark_image_url', ''));
        if ($wmUrl !== '') {
            $watermarkApplied = _applyImageWatermarkToGd($image, $wmUrl);
        } else {
            $watermarkApplied = _applyTextWatermarkToGd(
                $image,
                (string)getConfig('watermark_text', 'Wi-Pic 图床'),
                (int)getConfig('watermark_font_size', 20),
                (float)getConfig('watermark_opacity', 0.5),
                (string)getConfig('watermark_position', '右下')
            );
        }
    }

    $convertFormat = strtolower(trim((string)getConfig('convert_format', '')));
    $targetExt = $ext;
    if ($convertFormat !== '' && in_array($convertFormat, ['jpg', 'png', 'webp'], true) && $convertFormat !== $ext && in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'bmp'], true)) {
        if ($convertFormat !== 'webp' || function_exists('imagewebp')) {
            $targetExt = $convertFormat;
        }
    }

    $enableCompression = (bool)getConfig('enable_compression', false);
    $quality = $enableCompression
        ? (int)getConfig('compression_quality', 80)
        : (int)getConfig('image_quality', 85);

    $targetPath = ($targetExt !== $ext)
        ? preg_replace('/\.[^.]+$/', '.' . $targetExt, $filepath)
        : $filepath;
    $tmpPath = $targetPath . '.proc.tmp';

    $encoded = _encodeGdImage($image, $tmpPath, $targetExt, $quality);

    if ($encoded && $enableCompression && !$watermarkApplied && $targetExt === $ext && $origSize !== false && $origSize > 4096) {
        $newSize = @filesize($tmpPath);
        if ($newSize !== false && $newSize > $origSize && in_array($targetExt, ['jpg', 'jpeg', 'webp'], true) && $quality > 65) {
            $tmp2 = $targetPath . '.proc2.tmp';
            if (_encodeGdImage($image, $tmp2, $targetExt, max(60, $quality - 12))) {
                $size2 = @filesize($tmp2);
                if ($size2 !== false && $size2 < $newSize) {
                    @rename($tmp2, $tmpPath);
                } else {
                    @unlink($tmp2);
                }
            }
        }
    }

    imagedestroy($image);

    if (!$encoded || !is_file($tmpPath)) {
        @unlink($tmpPath);
        return ['success' => false, 'error' => '图片处理失败（编码错误）'];
    }

    if (!@rename($tmpPath, $targetPath)) {
        @unlink($tmpPath);
        return ['success' => false, 'error' => '图片保存失败'];
    }

    if ($targetPath !== $filepath && is_file($filepath)) {
        @unlink($filepath);
    }

    return [
        'success' => true,
        'filepath' => $targetPath,
        'extension' => $targetExt,
        'watermark_applied' => $watermarkApplied,
    ];
}

function applyWatermark(string $filepath): bool
{
    if (!getConfig('watermark_enabled', false)) {
        return true;
    }

    $watermarkImageUrl = trim((string)getConfig('watermark_image_url', ''));
    if ($watermarkImageUrl !== '') {
        return applyImageWatermark($filepath, $watermarkImageUrl);
    }

    $text = (string)getConfig('watermark_text', 'Wi-Pic 图床');
    $fontSize = (int)getConfig('watermark_font_size', 20);
    $opacity = (float)getConfig('watermark_opacity', 0.5);
    $position = (string)getConfig('watermark_position', '右下');

    return applyTextWatermark($filepath, $text, $fontSize, $opacity, $position);
}

function applyTextWatermark(string $filepath, string $text, int $fontSize, float $opacity, string $position): bool
{
    if (!file_exists($filepath)) {
        return false;
    }

    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return false;
    }

    $image = loadImageResource($filepath, $extension);
    if (!$image) {
        return false;
    }

    $ok = _applyTextWatermarkToGd($image, $text, $fontSize, $opacity, $position);
    if ($ok) {
        $tmp = $filepath . '.wm.tmp';
        $ok = _encodeGdImage($image, $tmp, $extension, (int)getConfig('image_quality', 85)) && @rename($tmp, $filepath);
        @unlink($tmp);
    }
    imagedestroy($image);
    return $ok;
}

function applyTextWatermarkWithImagick(string $filepath, string $text, int $fontSize, float $opacity, string $position): ?bool
{
    try {
        $image = new Imagick($filepath);
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();

        $fontPaths = [
            __DIR__ . '/../fonts/simhei.ttf',
            __DIR__ . '/../fonts/msyh.ttf',
            __DIR__ . '/../fonts/NotoSansSC-Regular.ttf',
            'C:\Windows\Fonts\simhei.ttf',
            'C:\Windows\Fonts\msyh.ttc',
            'C:\Windows\Fonts\segouib.ttf',
            '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf',
            '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
        ];
        $fontFile = null;
        foreach ($fontPaths as $path) {
            if (file_exists($path)) {
                $fontFile = $path;
                break;
            }
        }

        $draw = new ImagickDraw();
        if ($fontFile !== null) {
            $draw->setFont($fontFile);
        } else {
            $draw->setFont('Arial');
        }
        $draw->setFontSize($fontSize * 72 / 96);
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->setStrokeColor(new ImagickPixel('black'));
        $draw->setStrokeWidth(1);
        $draw->setTextAntialias(true);

        $metrics = $image->queryFontMetrics($draw, $text);
        $textWidth = $metrics['textWidth'];
        $textHeight = $metrics['textHeight'];

        switch ($position) {
            case '右下':
                $x = $width - $textWidth - 15;
                $y = $height - $textHeight - 15;
                break;
            case '左下':
                $x = 15;
                $y = $height - $textHeight - 15;
                break;
            case '右上':
                $x = $width - $textWidth - 15;
                $y = 15;
                break;
            case '左上':
                $x = 15;
                $y = 15;
                break;
            case '居中':
            default:
                $x = ($width - $textWidth) / 2;
                $y = ($height - $textHeight) / 2;
                break;
        }

        $x = max(0, $x);
        $y = max($textHeight, $y);

        $draw2 = new ImagickDraw();
        if ($fontFile !== null) {
            $draw2->setFont($fontFile);
        } else {
            $draw2->setFont('Arial');
        }
        $draw2->setFontSize($fontSize * 72 / 96);
        $draw2->setFillColor(new ImagickPixel('rgba(0, 0, 0, ' . (1 - $opacity) . ')'));
        $draw2->setTextAntialias(true);
        $image->annotateImage($draw2, (int)($x + 2), (int)($y + 2), 0, $text);

        $draw3 = new ImagickDraw();
        if ($fontFile !== null) {
            $draw3->setFont($fontFile);
        } else {
            $draw3->setFont('Arial');
        }
        $draw3->setFontSize($fontSize * 72 / 96);
        $draw3->setFillColor(new ImagickPixel('rgba(255, 255, 255, ' . (1 - $opacity) . ')'));
        $draw3->setTextAntialias(true);
        $image->annotateImage($draw3, (int)$x, (int)$y, 0, $text);

        $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
        switch ($extension) {
            case 'jpg':
            case 'jpeg':
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality((int)getConfig('image_quality', 85));
                break;
            case 'png':
                $image->setImageFormat('png');
                break;
            case 'webp':
                $image->setImageFormat('webp');
                $image->setImageCompressionQuality((int)getConfig('image_quality', 85));
                break;
        }

        $image->writeImage($filepath);
        $image->destroy();
        return true;
    } catch (Exception $e) {
        error_log('Imagick watermark error: ' . $e->getMessage());
        return null;
    }
}

function _isSafeExternalUrl(string $url): bool
{
    $parts = @parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return false;
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $host = strtolower($parts['host']);
    if ($host === 'localhost' || substr($host, -6) === '.local') {
        return false;
    }
    $ips = @gethostbynamel($host);
    if (empty($ips)) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

function applyImageWatermark(string $filepath, string $watermarkUrl): bool
{
    if (!file_exists($filepath) || empty($watermarkUrl)) {
        return false;
    }

    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return false;
    }

    $image = loadImageResource($filepath, $extension);
    if (!$image) {
        return false;
    }

    $ok = _applyImageWatermarkToGd($image, $watermarkUrl);
    if ($ok) {
        $tmp = $filepath . '.wm.tmp';
        $ok = _encodeGdImage($image, $tmp, $extension, (int)getConfig('image_quality', 85)) && @rename($tmp, $filepath);
        @unlink($tmp);
    }
    imagedestroy($image);
    return $ok;
}

function compressImage(string $filepath, int $quality = 80): bool
{
    if (!getConfig('enable_compression', false)) {
        return true;
    }

    if (!file_exists($filepath)) {
        return false;
    }

    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return false;
    }

    $image = loadImageResource($filepath, $extension);
    if (!$image) {
        return false;
    }

    $compQuality = (int)getConfig('compression_quality', $quality);
    $origSize = @filesize($filepath);
    $tmp = $filepath . '.comp.tmp';
    $ok = _encodeGdImage($image, $tmp, $extension, $compQuality);
    imagedestroy($image);

    if (!$ok || !is_file($tmp)) {
        @unlink($tmp);
        return false;
    }

    $newSize = @filesize($tmp);
    if ($origSize !== false && $newSize !== false && $newSize >= $origSize) {
        @unlink($tmp);
        return true;
    }

    if (!@rename($tmp, $filepath)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function convertImageFormat(string $filepath, string $targetFormat): bool
{
    $targetFormat = strtolower($targetFormat);
    if (empty($targetFormat) || !in_array($targetFormat, ['jpg', 'png', 'webp'])) {
        return true;
    }

    if (!file_exists($filepath)) {
        return false;
    }

    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if ($extension === $targetFormat) {
        return true;
    }

    switch ($extension) {
        case 'jpg':
        case 'jpeg':
            $image = imagecreatefromjpeg($filepath);
            break;
        case 'png':
            $image = imagecreatefrompng($filepath);
            break;
        case 'webp':
            $image = imagecreatefromwebp($filepath);
            break;
        default:
            return false;
    }

    if (!$image) {
        return false;
    }

    $newFilepath = preg_replace('/\.' . $extension . '$/', '.' . $targetFormat, $filepath);
    $quality = (int)getConfig('image_quality', 85);

    switch ($targetFormat) {
        case 'jpg':
        case 'jpeg':
            imagejpeg($image, $newFilepath, $quality);
            break;
        case 'png':
            imagepng($image, $newFilepath);
            break;
        case 'webp':
            imagewebp($image, $newFilepath, $quality);
            break;
    }

    imagedestroy($image);
    @unlink($filepath);

    return true;
}

function uploadImage(array $file, int $albumId = 0, ?int $overrideUserId = null): array
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'Upload failed with error code: ' . $file['error']];
    }

    $userId = $overrideUserId !== null ? $overrideUserId : (int)($_SESSION['user_id'] ?? 0);

    $permCheck = checkUploadPermission('image', $userId);
    if (!$permCheck['success']) {
        return $permCheck;
    }

    $groupLimitChecked = false;
    if ($userId > 0) {
        $storageCheck = checkUserUploadPermission($userId, 'image', (int)$file['size']);
        if (!$storageCheck['success']) {
            return $storageCheck;
        }
        $groupMaxFile = (int)($storageCheck['group']['max_file_size'] ?? 0);
        if ($groupMaxFile > 0) {
            $groupLimitChecked = true;
        }
    } else {
        $guestGroup = getUserEffectiveGroup(0);
        $guestMax = (int)($guestGroup['max_file_size'] ?? 0);
        $effectiveMax = $guestMax > 0 ? min($guestMax, getMaxFileSize()) : getMaxFileSize();
        if ((int)$file['size'] > $effectiveMax) {
            return ['success' => false, 'error' => 'File size exceeds maximum allowed size of ' . formatFileSize($effectiveMax)];
        }
        $groupLimitChecked = true;
    }

    if (!$groupLimitChecked) {
        $maxSize = getMaxFileSize();
        if ($file['size'] > $maxSize) {
            return ['success' => false, 'error' => 'File size exceeds maximum allowed size of ' . formatFileSize($maxSize)];
        }
    }

    $extension = getFileExtension($file['name']);
    if (!isAllowedFileType($extension)) {
        return ['success' => false, 'error' => 'File type not allowed. Allowed types: ' . getConfig('allowed_types', '')];
    }

    $ym = date('Y/m');
    $originalName = sanitizeFilename($file['name']);
    $filename = generateFilename($extension);
    $uploadPath = dirname(__DIR__) . '/uploads/' . $ym;

    if (!is_dir($uploadPath)) {
        mkdir($uploadPath, 0755, true);
    }

    $filepath = $uploadPath . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $filepath)) {
        return ['success' => false, 'error' => 'Failed to move uploaded file'];
    }

    // 【P0 安全加固】文件内容校验：严格匹配扩展名对应的真实 MIME + 二次渲染剥离 payload
    $realMime = detectRealMime($filepath);
    $expectedMimeMap = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
        'svg'  => ['image/svg+xml', 'text/xml', 'application/xml'],
    ];
    if ($extension === 'svg') {
        if (!isSvgSafe($filepath)) {
            @unlink($filepath);
            return ['success' => false, 'error' => 'SVG 内容包含不安全元素（script/事件/JS）'];
        }
    } else {
        $allowedForExt = $expectedMimeMap[$extension] ?? [];
        if (!$realMime || !in_array($realMime, $allowedForExt, true)) {
            @unlink($filepath);
            return ['success' => false, 'error' => '文件实际类型与扩展名不符，禁止上传'];
        }
        if (!isValidImageContent($filepath)) {
            @unlink($filepath);
            return ['success' => false, 'error' => '文件不是有效的图片'];
        }
    }

    $dimCheck = checkImageDimensions($filepath);
    if (!$dimCheck['success']) {
        @unlink($filepath);
        return $dimCheck;
    }

    // Single-pass sanitize + EXIF orientation + watermark + compression + format conversion
    if ($extension !== 'svg') {
        $proc = processUploadedImage($filepath, $extension);
        if (empty($proc['success'])) {
            @unlink($filepath);
            return ['success' => false, 'error' => $proc['error'] ?? '图片处理失败（疑似异常或损坏）'];
        }
        $filepath = $proc['filepath'];
        if ($proc['extension'] !== $extension) {
            $extension = $proc['extension'];
            $filename = basename($filepath);
        }
    }

    $actualSize = @filesize($filepath);
    if ($actualSize === false) {
        $actualSize = (int)$file['size'];
    }
    $md5 = md5_file($filepath);
    $sha256 = hash_file('sha256', $filepath);
    $dimensions = getImageDimensions($filepath);
    $uploadIP = getClientIP();
    $deleteToken = bin2hex(random_bytes(32));

    $db = getDatabase();
    if ($albumId > 0) {
        if ($userId <= 0 || !getAlbum($albumId, $userId)) {
            $albumId = 0;
        }
    }
    if ($albumId <= 0 && $userId > 0) {
        $defaultAlbum = getDefaultAlbum($userId);
        if ($defaultAlbum) {
            $albumId = (int)$defaultAlbum['id'];
        }
    }
    $relativePath = $ym . '/' . $filename;
    $stmt = $db->prepare('
        INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
        VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, beijing_time())
    ');

    $stmt->bindValue(':filename', $filename, SQLITE3_TEXT);
    $stmt->bindValue(':original_name', $originalName, SQLITE3_TEXT);
    $stmt->bindValue(':file_path', $relativePath, SQLITE3_TEXT);
    $stmt->bindValue(':file_size', (int)$actualSize, SQLITE3_INTEGER);
    $stmt->bindValue(':file_type', $extension, SQLITE3_TEXT);
    $stmt->bindValue(':width', $dimensions['width'], SQLITE3_INTEGER);
    $stmt->bindValue(':height', $dimensions['height'], SQLITE3_INTEGER);
    $stmt->bindValue(':md5', $md5, SQLITE3_TEXT);
    $stmt->bindValue(':sha256', $sha256, SQLITE3_TEXT);
    $stmt->bindValue(':upload_ip', $uploadIP, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':album_id', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':delete_token', $deleteToken, SQLITE3_TEXT);

    $result = $stmt->execute();

    if ($result === false) {
        @unlink($filepath);
        return ['success' => false, 'error' => 'Database insert failed'];
    }

    if ($albumId > 0) {
        $countStmt = $db->prepare('SELECT (SELECT COUNT(*) FROM images WHERE album_id = :a1 AND is_deleted = 0) + (SELECT COUNT(*) FROM videos WHERE album_id = :a2 AND is_deleted = 0) as cnt');
        $countStmt->bindValue(':a1', $albumId, SQLITE3_INTEGER);
        $countStmt->bindValue(':a2', $albumId, SQLITE3_INTEGER);
        $newCount = (int)($countStmt->execute()->fetchArray(SQLITE3_ASSOC)['cnt'] ?? 0);

        $updateStmt = $db->prepare('UPDATE albums SET image_count = :count WHERE id = :id');
        $updateStmt->bindValue(':count', $newCount, SQLITE3_INTEGER);
        $updateStmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
        $updateStmt->execute();
    }

    cacheBumpVersion('images');
    cacheBumpVersion('stats');

    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $siteUrl = rtrim((string)getConfig('site_url', $protocol . '://' . $host), '/');

    $username = 'guest';
    if ($userId > 0) {
        if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $userId && !empty($_SESSION['username'])) {
            $username = $_SESSION['username'];
        } else {
            $u = getUserById($userId);
            if ($u) {
                $username = $u['username'];
            }
        }
    }

    logUpload([
        'user_id' => $userId,
        'username' => $username,
        'filename' => $filename,
        'original_name' => $originalName,
        'file_type' => 'image',
        'file_size' => (int)$actualSize,
        'upload_ip' => $uploadIP,
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'status' => 'success'
    ]);

    return [
        'success' => true,
        'filename' => $filename,
        'original_name' => $originalName,
        'file_path' => $relativePath,
        'url' => $siteUrl . '/uploads/' . $relativePath,
        'markdown' => '![](' . $siteUrl . '/uploads/' . $relativePath . ')',
        'html' => '<img src="' . $siteUrl . '/uploads/' . $relativePath . '" alt="' . htmlspecialchars($originalName, ENT_QUOTES, 'UTF-8') . '"/>',
        'bbcode' => '[img]' . $siteUrl . '/uploads/' . $relativePath . '[/img]',
        'file_size' => (int)$actualSize,
        'dimensions' => $dimensions,
        'delete_token' => $deleteToken
    ];
}

function getVideoDuration(string $filepath): float
{
    if (!file_exists($filepath)) {
        return 0.0;
    }

    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));

    if (in_array($extension, ['mp4', 'm4v', 'mov'], true)) {
        return getMp4Duration($filepath);
    }

    if ($extension === 'webm') {
        return getWebmDuration($filepath);
    }

    return 0.0;
}

/**
 * Streaming MP4/MOV/M4V box parser (seeks over mdat; <64KB RAM even for 200MB files).
 */
function _parseMp4Boxes($handle, int $start, int $end, array &$meta, int $depth = 0): void
{
    if ($depth > 4) {
        return;
    }
    $pos = $start;
    $containers = ['moov', 'trak'];

    while ($pos + 8 <= $end) {
        if (fseek($handle, $pos, SEEK_SET) !== 0) {
            break;
        }
        $hdr = fread($handle, 8);
        if ($hdr === false || strlen($hdr) < 8) {
            break;
        }
        $size = unpack('N', substr($hdr, 0, 4))[1];
        $type = substr($hdr, 4, 4);
        $headerSize = 8;

        if ($size === 1) {
            $ext = fread($handle, 8);
            if ($ext === false || strlen($ext) < 8) {
                break;
            }
            $size = unpack('J', $ext)[1];
            $headerSize = 16;
        } elseif ($size === 0) {
            $size = $end - $pos;
        }

        if ($size < $headerSize || $pos + $size > $end) {
            break;
        }

        if (in_array($type, $containers, true)) {
            _parseMp4Boxes($handle, $pos + $headerSize, $pos + $size, $meta, $depth + 1);
        } elseif ($type === 'mvhd' && $meta['duration'] <= 0) {
            $bodyLen = min(40, $size - $headerSize);
            $body = fread($handle, $bodyLen);
            if ($body !== false && strlen($body) >= 20) {
                $version = ord($body[0]);
                if ($version === 0 && strlen($body) >= 20) {
                    $timescale = unpack('N', substr($body, 12, 4))[1];
                    $duration = unpack('N', substr($body, 16, 4))[1];
                    if ($timescale > 0) {
                        $meta['duration'] = $duration / $timescale;
                    }
                } elseif ($version === 1 && strlen($body) >= 32) {
                    $timescale = unpack('N', substr($body, 20, 4))[1];
                    $duration = unpack('J', substr($body, 24, 8))[1];
                    if ($timescale > 0) {
                        $meta['duration'] = $duration / $timescale;
                    }
                }
            }
        } elseif ($type === 'tkhd' && ($meta['width'] <= 0 || $meta['height'] <= 0)) {
            $bodyLen = min(96, $size - $headerSize);
            $body = fread($handle, $bodyLen);
            if ($body !== false && strlen($body) >= 84) {
                $version = ord($body[0]);
                $wOffset = ($version === 0) ? 76 : 88;
                $hOffset = ($version === 0) ? 80 : 92;
                if (strlen($body) >= $hOffset + 2) {
                    $w = unpack('n', substr($body, $wOffset, 2))[1] ?? 0;
                    $h = unpack('n', substr($body, $hOffset, 2))[1] ?? 0;
                    if ($w > 0 && $h > 0) {
                        $meta['width'] = (int)$w;
                        $meta['height'] = (int)$h;
                    }
                }
            }
        }

        $pos += $size;
    }
}

function getMp4Duration(string $filepath): float
{
    $handle = @fopen($filepath, 'rb');
    if (!$handle) {
        return 0.0;
    }
    $filesize = @filesize($filepath);
    if (!$filesize || $filesize < 8) {
        fclose($handle);
        return 0.0;
    }
    $meta = ['duration' => 0.0, 'width' => 0, 'height' => 0];
    _parseMp4Boxes($handle, 0, (int)$filesize, $meta);
    fclose($handle);
    return (float)$meta['duration'];
}

function getWebmDuration(string $filepath): float
{
    $handle = @fopen($filepath, 'rb');
    if (!$handle) {
        return 0.0;
    }
    // Only inspect header (up to 256KB) instead of reading whole video into RAM
    $data = fread($handle, 262144);
    fclose($handle);

    if ($data === false || strlen($data) < 16) {
        return 0.0;
    }

    // EBML Duration element ID is 0x4489
    $pos = strpos($data, "\x44\x89");
    if ($pos !== false && $pos + 11 <= strlen($data)) {
        $sizeByte = ord($data[$pos + 2]);
        if ($sizeByte === 0x84 && $pos + 7 <= strlen($data)) {
            $val = unpack('G', substr($data, $pos + 3, 4))[1];
            return $val > 0 ? ($val / 1000.0) : 0.0;
        }
        if ($sizeByte === 0x88 && $pos + 11 <= strlen($data)) {
            $val = unpack('E', substr($data, $pos + 3, 8))[1];
            return $val > 0 ? ($val / 1000.0) : 0.0;
        }
    }

    return 0.0;
}

function readEBMLSize(string $data, int &$bytesRead): int
{
    $bytesRead = 0;
    $size = 0;
    $len = strlen($data);

    for ($i = 0; $i < 4 && $i < $len; $i++) {
        $byte = ord($data[$i]);
        if ($i < 3) {
            $size = ($size << 7) | ($byte & 0x7F);
            if (($byte & 0x80) === 0) {
                $bytesRead = $i + 1;
                return $size;
            }
        } else {
            $size = ($size << 8) | $byte;
            $bytesRead = 4;
            return $size;
        }
    }

    return $size;
}

function getVideoMetadata(string $filepath): array
{
    $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    $meta = ['duration' => 0.0, 'width' => 0, 'height' => 0];

    if (in_array($extension, ['mp4', 'm4v', 'mov'], true)) {
        $handle = @fopen($filepath, 'rb');
        if ($handle) {
            $filesize = @filesize($filepath);
            if ($filesize && $filesize >= 8) {
                _parseMp4Boxes($handle, 0, (int)$filesize, $meta);
            }
            fclose($handle);
        }
    } elseif ($extension === 'webm') {
        $meta['duration'] = getWebmDuration($filepath);
    }

    return [
        'duration' => round((float)$meta['duration'], 2),
        'width' => (int)$meta['width'],
        'height' => (int)$meta['height']
    ];
}

function formatDuration(float $seconds): string
{
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    $secs = floor($seconds % 60);

    if ($hours > 0) {
        return sprintf('%d:%02d:%02d', $hours, $minutes, $secs);
    }
    return sprintf('%d:%02d', $minutes, $secs);
}

function uploadFile(array $file, int $albumId = 0, ?int $overrideUserId = null): array
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'Upload failed with error code: ' . $file['error']];
    }

    $extension = getFileExtension($file['name']);

    if (isVideoFile($extension)) {
        return uploadVideo($file, $albumId, $overrideUserId);
    }

    return uploadImage($file, $albumId, $overrideUserId);
}

function uploadVideo(array $file, int $albumId = 0, ?int $overrideUserId = null): array
{
    if (!getConfig('enable_video_upload', true)) {
        return ['success' => false, 'error' => 'Video upload is disabled'];
    }

    $userId = $overrideUserId !== null ? $overrideUserId : (int)($_SESSION['user_id'] ?? 0);

    $permCheck = checkUploadPermission('video', $userId);
    if (!$permCheck['success']) {
        return $permCheck;
    }

    $groupVideoLimitChecked = false;
    if ($userId > 0) {
        $storageCheck = checkUserUploadPermission($userId, 'video', (int)$file['size']);
        if (!$storageCheck['success']) {
            return $storageCheck;
        }
        $groupMaxVideo = (int)($storageCheck['group']['max_video_size'] ?? 0);
        if ($groupMaxVideo > 0) {
            $groupVideoLimitChecked = true;
        }
    }

    if (!$groupVideoLimitChecked) {
        $maxSize = (int)getConfig('max_video_size', 209715200);
        if ($file['size'] > $maxSize) {
            return ['success' => false, 'error' => 'Video file size exceeds maximum allowed size of ' . formatFileSize($maxSize)];
        }
    }

    $extension = getFileExtension($file['name']);
    if (!isAllowedVideoType($extension)) {
        return ['success' => false, 'error' => 'Video type not allowed. Allowed types: ' . getConfig('allowed_video_types', '')];
    }

    $ym = date('Y/m');
    $originalName = sanitizeFilename($file['name']);
    $filename = generateFilename($extension);
    $uploadPath = dirname(__DIR__) . '/uploads/videos/' . $ym;

    if (!is_dir($uploadPath)) {
        if (!@mkdir($uploadPath, 0755, true) && !is_dir($uploadPath)) {
            return ['success' => false, 'error' => 'Failed to create upload directory: permission denied or parent directory not writable'];
        }
    }

    $filepath = $uploadPath . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $filepath)) {
        return ['success' => false, 'error' => 'Failed to move uploaded file'];
    }

    // 【P0 安全加固】视频文件 MIME 内容校验（兼容无 fileinfo 环境）
    $realMime = detectRealMime($filepath);
    $expectedVideoMimes = [
        'mp4'  => ['video/mp4', 'application/mp4'],
        'm4v'  => ['video/x-m4v', 'video/mp4'],
        'webm' => ['video/webm', 'video/x-matroska'],
        'avi'  => ['video/x-msvideo', 'video/avi'],
        'mov'  => ['video/quicktime', 'video/mp4'],
        'wmv'  => ['video/x-ms-wmv', 'video/x-ms-asf'],
        'mkv'  => ['video/x-matroska', 'video/webm'],
    ];
    $allowedMimes = $expectedVideoMimes[$extension] ?? [];
    if (empty($allowedMimes) || !$realMime || !in_array($realMime, $allowedMimes, true)) {
        @unlink($filepath);
        return ['success' => false, 'error' => '视频实际类型与扩展名不符，禁止上传'];
    }

    $md5 = md5_file($filepath);
    $sha256 = hash_file('sha256', $filepath);
    $metadata = getVideoMetadata($filepath);
    $uploadIP = getClientIP();
    $deleteToken = bin2hex(random_bytes(32));

    $db = getDatabase();
    if ($albumId > 0) {
        if ($userId <= 0 || !getAlbum($albumId, $userId)) {
            $albumId = 0;
        }
    }
    if ($albumId <= 0 && $userId > 0) {
        $defaultAlbum = getDefaultAlbum($userId);
        if ($defaultAlbum) {
            $albumId = (int)$defaultAlbum['id'];
        }
    }
    $relativePath = 'videos/' . $ym . '/' . $filename;
    $stmt = $db->prepare('
        INSERT INTO videos (filename, original_name, file_path, file_size, file_type, duration, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
        VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :duration, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, beijing_time())
    ');

    $stmt->bindValue(':filename', $filename, SQLITE3_TEXT);
    $stmt->bindValue(':original_name', $originalName, SQLITE3_TEXT);
    $stmt->bindValue(':file_path', $relativePath, SQLITE3_TEXT);
    $stmt->bindValue(':file_size', (int)$file['size'], SQLITE3_INTEGER);
    $stmt->bindValue(':file_type', $extension, SQLITE3_TEXT);
    $stmt->bindValue(':duration', $metadata['duration'], SQLITE3_FLOAT);
    $stmt->bindValue(':width', $metadata['width'], SQLITE3_INTEGER);
    $stmt->bindValue(':height', $metadata['height'], SQLITE3_INTEGER);
    $stmt->bindValue(':md5', $md5, SQLITE3_TEXT);
    $stmt->bindValue(':sha256', $sha256, SQLITE3_TEXT);
    $stmt->bindValue(':upload_ip', $uploadIP, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':album_id', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':delete_token', $deleteToken, SQLITE3_TEXT);

    $result = $stmt->execute();

    if ($result === false) {
        @unlink($filepath);
        return ['success' => false, 'error' => 'Database insert failed'];
    }

    if ($albumId > 0) {
        $countStmt = $db->prepare('SELECT (SELECT COUNT(*) FROM images WHERE album_id = :a1 AND is_deleted = 0) + (SELECT COUNT(*) FROM videos WHERE album_id = :a2 AND is_deleted = 0) as cnt');
        $countStmt->bindValue(':a1', $albumId, SQLITE3_INTEGER);
        $countStmt->bindValue(':a2', $albumId, SQLITE3_INTEGER);
        $newCount = (int)($countStmt->execute()->fetchArray(SQLITE3_ASSOC)['cnt'] ?? 0);

        $updateStmt = $db->prepare('UPDATE albums SET image_count = :count WHERE id = :id');
        $updateStmt->bindValue(':count', $newCount, SQLITE3_INTEGER);
        $updateStmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
        $updateStmt->execute();
    }

    cacheBumpVersion('videos');
    cacheBumpVersion('stats');

    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $siteUrl = rtrim((string)getConfig('site_url', $protocol . '://' . $host), '/');

    $username = 'guest';
    if ($userId > 0) {
        if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $userId && !empty($_SESSION['username'])) {
            $username = $_SESSION['username'];
        } else {
            $u = getUserById($userId);
            if ($u) {
                $username = $u['username'];
            }
        }
    }

    logUpload([
        'user_id' => $userId,
        'username' => $username,
        'filename' => $filename,
        'original_name' => $originalName,
        'file_type' => 'video',
        'file_size' => (int)$file['size'],
        'upload_ip' => $uploadIP,
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'status' => 'success'
    ]);

    return [
        'success' => true,
        'filename' => $filename,
        'original_name' => $originalName,
        'type' => 'video',
        'file_path' => $relativePath,
        'url' => $siteUrl . '/uploads/' . $relativePath,
        'markdown' => '<video src="' . $siteUrl . '/uploads/' . $relativePath . '" controls></video>',
        'html' => '<video src="' . $siteUrl . '/uploads/' . $relativePath . '" controls></video>',
        'bbcode' => '[video]' . $siteUrl . '/uploads/' . $relativePath . '[/video]',
        'file_size' => (int)$file['size'],
        'duration' => $metadata['duration'],
        'duration_formatted' => formatDuration($metadata['duration']),
        'dimensions' => ['width' => $metadata['width'], 'height' => $metadata['height']],
        'delete_token' => $deleteToken
    ];
}

function getVideoByFilename(string $filename): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM videos WHERE filename = :filename AND is_deleted = 0');
    $stmt->bindValue(':filename', $filename, SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return $row;
    }

    return null;
}

function getVideoById(int $id): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM videos WHERE id = :id AND is_deleted = 0');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $video = $result->fetchArray(SQLITE3_ASSOC);
    return $video ?: null;
}

function getImageById(int $id): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM images WHERE id = :id AND is_deleted = 0');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $image = $result->fetchArray(SQLITE3_ASSOC);
    return $image ?: null;
}

function getImages(array $options = []): array
{
    $db = getDatabase();

    $page = max(1, (int)($options['page'] ?? 1));
    $perPage = min(100, max(1, (int)($options['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;
    $isPublic = $options['public_only'] ?? true;
    $userId = $options['user_id'] ?? null;
    $search = $options['search'] ?? '';
    $dateFrom = $options['date_from'] ?? '';
    $dateTo = $options['date_to'] ?? '';

    $whereClause = 'WHERE is_deleted = 0';
    if ($isPublic) {
        $whereClause .= ' AND is_public = 1';
    }
    if ($userId !== null && $userId !== '') {
        $whereClause .= ' AND user_id = :user_id';
    }
    if ($search !== '') {
        $whereClause .= ' AND (original_name LIKE :search OR filename LIKE :search)';
    }
    if ($dateFrom !== '') {
        $whereClause .= ' AND created_at >= :date_from';
    }
    if ($dateTo !== '') {
        $whereClause .= ' AND created_at <= :date_to';
    }
    if (!empty($options['album_id'])) {
        $whereClause .= ' AND album_id = :album_id';
    }

    $orderBy = $options['order_by'] ?? 'created_at';
    $orderDir = strtoupper($options['order_dir'] ?? 'DESC');
    $orderDir = in_array($orderDir, ['ASC', 'DESC']) ? $orderDir : 'DESC';
    $allowedOrders = ['created_at', 'views', 'file_size', 'filename'];
    if (!in_array($orderBy, $allowedOrders)) {
        $orderBy = 'created_at';
    }

    $isUnfilteredPublic = $isPublic
        && ($userId === null || $userId === '')
        && $search === ''
        && $dateFrom === ''
        && $dateTo === ''
        && empty($options['album_id']);

    if ($isUnfilteredPublic) {
        $total = (int)cacheRemember('img_pub_cnt:v' . cacheGetVersion('images'), 30, function () use ($db) {
            return (int)($db->querySingle('SELECT COUNT(*) FROM images WHERE is_deleted = 0 AND is_public = 1') ?? 0);
        });
    } else {
        $countStmt = $db->prepare("SELECT COUNT(*) as total FROM images $whereClause");
        if ($userId !== null && $userId !== '') {
            $countStmt->bindValue(':user_id', (int)$userId, SQLITE3_INTEGER);
        }
        if ($search !== '') {
            $countStmt->bindValue(':search', '%' . $search . '%', SQLITE3_TEXT);
        }
        if ($dateFrom !== '') {
            $countStmt->bindValue(':date_from', $dateFrom . ' 00:00:00', SQLITE3_TEXT);
        }
        if ($dateTo !== '') {
            $countStmt->bindValue(':date_to', $dateTo . ' 23:59:59', SQLITE3_TEXT);
        }
        if (!empty($options['album_id'])) {
            $countStmt->bindValue(':album_id', (int)$options['album_id'], SQLITE3_INTEGER);
        }
        $countResult = $countStmt->execute();
        $total = (int)($countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);
    }

    $selectCols = !empty($options['public_fields_only'])
        ? 'id, filename, original_name, file_path, file_size, file_type, width, height, md5, views, is_public, user_id, album_id, created_at, updated_at'
        : '*';

    $stmt = $db->prepare("
        SELECT {$selectCols} FROM images $whereClause
        ORDER BY $orderBy $orderDir
        LIMIT :limit OFFSET :offset
    ");
    if ($userId !== null && $userId !== '') {
        $stmt->bindValue(':user_id', (int)$userId, SQLITE3_INTEGER);
    }
    if ($search !== '') {
        $stmt->bindValue(':search', '%' . $search . '%', SQLITE3_TEXT);
    }
    if ($dateFrom !== '') {
        $stmt->bindValue(':date_from', $dateFrom . ' 00:00:00', SQLITE3_TEXT);
    }
    if ($dateTo !== '') {
        $stmt->bindValue(':date_to', $dateTo . ' 23:59:59', SQLITE3_TEXT);
    }
    if (!empty($options['album_id'])) {
        $stmt->bindValue(':album_id', (int)$options['album_id'], SQLITE3_INTEGER);
    }
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);

    $result = $stmt->execute();
    $images = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $images[] = $row;
    }

    return [
        'data' => $images,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int)ceil($total / $perPage)
        ]
    ];
}

function deleteFileFromDisk(string $relativePath): bool
{
    $baseReal = realpath(dirname(__DIR__) . '/uploads/');
    if ($baseReal === false) {
        return false;
    }
    $baseReal = rtrim($baseReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    $cleanRel = ltrim(str_replace(['\\', "\0"], ['/', ''], $relativePath), '/');
    $realPath = realpath($baseReal . $cleanRel);

    if ($realPath === false
        || strlen($realPath) <= strlen($baseReal)
        || strncmp($realPath, $baseReal, strlen($baseReal)) !== 0) {
        return false;
    }

    if (is_file($realPath)) {
        @unlink($realPath);
    }

    $thumbsDir = dirname($realPath) . '/thumbs';
    if (is_dir($thumbsDir)) {
        $thumbFilenameMd5 = md5($realPath) . '_thumb.jpg';
        $thumbPath = $thumbsDir . '/' . $thumbFilenameMd5;
        if (is_file($thumbPath)) {
            @unlink($thumbPath);
        }
    }

    return true;
}

function deleteImage(int $id): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT file_path, album_id FROM images WHERE id = :id AND is_deleted = 0');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);

    if (!$row) {
        return false;
    }

    $filePath = $row['file_path'];
    $albumId = (int)($row['album_id'] ?? 0);

    $updateStmt = $db->prepare('UPDATE images SET is_deleted = 1, updated_at = beijing_time() WHERE id = :id');
    $updateStmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $updateResult = $updateStmt->execute();

    if ($updateResult !== false) {
        // Only remove physical file if no other active row references it (protects share copies)
        $refStmt = $db->prepare('SELECT COUNT(*) FROM images WHERE file_path = :path AND is_deleted = 0');
        $refStmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $refCount = (int)($refStmt->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
        if ($refCount === 0) {
            deleteFileFromDisk($filePath);
            cacheDelete('view_exists:i:' . md5($filePath));
        }

        if ($albumId > 0) {
            $cntStmt = $db->prepare('SELECT (SELECT COUNT(*) FROM images WHERE album_id = :a1 AND is_deleted = 0) + (SELECT COUNT(*) FROM videos WHERE album_id = :a2 AND is_deleted = 0)');
            $cntStmt->bindValue(':a1', $albumId, SQLITE3_INTEGER);
            $cntStmt->bindValue(':a2', $albumId, SQLITE3_INTEGER);
            $newCount = (int)($cntStmt->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
            $albStmt = $db->prepare('UPDATE albums SET image_count = :cnt WHERE id = :id');
            $albStmt->bindValue(':cnt', $newCount, SQLITE3_INTEGER);
            $albStmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
            $albStmt->execute();
        }

        cacheBumpVersion('images');
        cacheBumpVersion('stats');
    }

    return $updateResult !== false;
}

function incrementViews(string $filename): void
{
    incrementImageViews($filename);
}

function incrementImageViews(string $path): array
{
    $db = getDatabase();
    $path = ltrim($path, '/');

    $stmt = $db->prepare('UPDATE images SET views = views + 1 WHERE file_path = :path AND is_deleted = 0');
    $stmt->bindValue(':path', $path, SQLITE3_TEXT);
    $stmt->execute();

    if ($db->changes() === 0) {
        return ['success' => false, 'error' => 'File not found in database', 'path' => $path];
    }

    return ['success' => true, 'path' => $path];
}

function incrementVideoViews(string $path): array
{
    $db = getDatabase();
    $path = ltrim($path, '/');

    $stmt = $db->prepare('UPDATE videos SET views = views + 1 WHERE file_path = :path AND is_deleted = 0');
    $stmt->bindValue(':path', $path, SQLITE3_TEXT);
    $stmt->execute();

    if ($db->changes() === 0) {
        return ['success' => false, 'error' => 'Video not found'];
    }

    return ['success' => true, 'path' => $path];
}

function deleteVideo(int $id): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT file_path, album_id FROM videos WHERE id = :id AND is_deleted = 0');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);

    if (!$row) {
        return false;
    }

    $filePath = $row['file_path'];
    $albumId = (int)($row['album_id'] ?? 0);

    $updateStmt = $db->prepare('UPDATE videos SET is_deleted = 1, deleted_at = beijing_time(), updated_at = beijing_time() WHERE id = :id');
    $updateStmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $updateResult = $updateStmt->execute();

    if ($updateResult !== false) {
        $refStmt = $db->prepare('SELECT COUNT(*) FROM videos WHERE file_path = :path AND is_deleted = 0');
        $refStmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $refCount = (int)($refStmt->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
        if ($refCount === 0) {
            deleteFileFromDisk($filePath);
            cacheDelete('view_exists:v:' . md5($filePath));
        }

        if ($albumId > 0) {
            $cntStmt = $db->prepare('SELECT (SELECT COUNT(*) FROM images WHERE album_id = :a1 AND is_deleted = 0) + (SELECT COUNT(*) FROM videos WHERE album_id = :a2 AND is_deleted = 0)');
            $cntStmt->bindValue(':a1', $albumId, SQLITE3_INTEGER);
            $cntStmt->bindValue(':a2', $albumId, SQLITE3_INTEGER);
            $newCount = (int)($cntStmt->execute()->fetchArray(SQLITE3_NUM)[0] ?? 0);
            $albStmt = $db->prepare('UPDATE albums SET image_count = :cnt WHERE id = :id');
            $albStmt->bindValue(':cnt', $newCount, SQLITE3_INTEGER);
            $albStmt->bindValue(':id', $albumId, SQLITE3_INTEGER);
            $albStmt->execute();
        }

        cacheBumpVersion('videos');
        cacheBumpVersion('stats');
    }

    return $updateResult !== false;
}

function getVideos(array $options = []): array
{
    $db = getDatabase();

    $page = max(1, (int)($options['page'] ?? 1));
    $perPage = min(100, max(1, (int)($options['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;
    $isPublic = $options['public_only'] ?? true;
    $userId = $options['user_id'] ?? null;
    $search = $options['search'] ?? '';
    $dateFrom = $options['date_from'] ?? '';
    $dateTo = $options['date_to'] ?? '';

    $whereClause = 'WHERE is_deleted = 0';
    if ($isPublic) {
        $whereClause .= ' AND is_public = 1';
    }
    if ($userId !== null && $userId !== '') {
        $whereClause .= ' AND user_id = :user_id';
    }
    if ($search !== '') {
        $whereClause .= ' AND (original_name LIKE :search OR filename LIKE :search)';
    }
    if ($dateFrom !== '') {
        $whereClause .= ' AND created_at >= :date_from';
    }
    if ($dateTo !== '') {
        $whereClause .= ' AND created_at <= :date_to';
    }
    if (!empty($options['album_id'])) {
        $whereClause .= ' AND album_id = :album_id';
    }

    $orderBy = $options['order_by'] ?? 'created_at';
    $orderDir = strtoupper($options['order_dir'] ?? 'DESC');
    $orderDir = in_array($orderDir, ['ASC', 'DESC']) ? $orderDir : 'DESC';
    $allowedOrders = ['created_at', 'views', 'file_size', 'duration'];
    if (!in_array($orderBy, $allowedOrders)) {
        $orderBy = 'created_at';
    }

    $isUnfilteredPublic = $isPublic
        && ($userId === null || $userId === '')
        && $search === ''
        && $dateFrom === ''
        && $dateTo === ''
        && empty($options['album_id']);

    if ($isUnfilteredPublic) {
        $total = (int)cacheRemember('vid_pub_cnt:v' . cacheGetVersion('videos'), 30, function () use ($db) {
            return (int)($db->querySingle('SELECT COUNT(*) FROM videos WHERE is_deleted = 0 AND is_public = 1') ?? 0);
        });
    } else {
        $countStmt = $db->prepare("SELECT COUNT(*) as total FROM videos $whereClause");
        if ($userId !== null && $userId !== '') {
            $countStmt->bindValue(':user_id', (int)$userId, SQLITE3_INTEGER);
        }
        if ($search !== '') {
            $countStmt->bindValue(':search', '%' . $search . '%', SQLITE3_TEXT);
        }
        if ($dateFrom !== '') {
            $countStmt->bindValue(':date_from', $dateFrom . ' 00:00:00', SQLITE3_TEXT);
        }
        if ($dateTo !== '') {
            $countStmt->bindValue(':date_to', $dateTo . ' 23:59:59', SQLITE3_TEXT);
        }
        if (!empty($options['album_id'])) {
            $countStmt->bindValue(':album_id', (int)$options['album_id'], SQLITE3_INTEGER);
        }
        $countResult = $countStmt->execute();
        $total = (int)($countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);
    }

    $stmt = $db->prepare("
        SELECT * FROM videos $whereClause
        ORDER BY $orderBy $orderDir
        LIMIT :limit OFFSET :offset
    ");
    if ($userId !== null && $userId !== '') {
        $stmt->bindValue(':user_id', (int)$userId, SQLITE3_INTEGER);
    }
    if ($search !== '') {
        $stmt->bindValue(':search', '%' . $search . '%', SQLITE3_TEXT);
    }
    if ($dateFrom !== '') {
        $stmt->bindValue(':date_from', $dateFrom . ' 00:00:00', SQLITE3_TEXT);
    }
    if ($dateTo !== '') {
        $stmt->bindValue(':date_to', $dateTo . ' 23:59:59', SQLITE3_TEXT);
    }
    if (!empty($options['album_id'])) {
        $stmt->bindValue(':album_id', (int)$options['album_id'], SQLITE3_INTEGER);
    }
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);

    $result = $stmt->execute();
    $videos = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $videos[] = $row;
    }

    return [
        'data' => $videos,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int)ceil($total / $perPage)
        ]
    ];
}

function getStats(): array
{
    $cacheKey = 'stats:v' . cacheGetVersion('stats') . ':' . date('Ymd');
    return cacheRemember($cacheKey, 15, function () {
        $db = getDatabase();
        $todayStart = date('Y-m-d 00:00:00');

        $imgStmt = $db->prepare('
            SELECT
                SUM(CASE WHEN is_deleted = 0 THEN 1 ELSE 0 END) AS total_images,
                COALESCE(SUM(views), 0) AS image_views,
                COALESCE(SUM(CASE WHEN is_deleted = 0 THEN file_size ELSE 0 END), 0) AS total_size,
                SUM(CASE WHEN is_deleted = 0 AND created_at >= :today THEN 1 ELSE 0 END) AS today_images
            FROM images
        ');
        $imgStmt->bindValue(':today', $todayStart, SQLITE3_TEXT);
        $imgRow = $imgStmt->execute()->fetchArray(SQLITE3_ASSOC) ?: [];

        $vidStmt = $db->prepare('
            SELECT
                COUNT(*) AS total_videos,
                COALESCE(SUM(views), 0) AS video_views,
                COALESCE(SUM(file_size), 0) AS video_size,
                SUM(CASE WHEN created_at >= :today THEN 1 ELSE 0 END) AS today_videos
            FROM videos
            WHERE is_deleted = 0
        ');
        $vidStmt->bindValue(':today', $todayStart, SQLITE3_TEXT);
        $vidRow = $vidStmt->execute()->fetchArray(SQLITE3_ASSOC) ?: [];

        $totalImages = (int)($imgRow['total_images'] ?? 0);
        $imageViews = (int)($imgRow['image_views'] ?? 0);
        $totalSize = (int)($imgRow['total_size'] ?? 0);
        $todayImages = (int)($imgRow['today_images'] ?? 0);

        $totalVideos = (int)($vidRow['total_videos'] ?? 0);
        $videoViews = (int)($vidRow['video_views'] ?? 0);
        $videoSize = (int)($vidRow['video_size'] ?? 0);
        $todayVideos = (int)($vidRow['today_videos'] ?? 0);

        return [
            'total_images' => $totalImages,
            'total_videos' => $totalVideos,
            'total_views' => $imageViews + $videoViews,
            'image_views' => $imageViews,
            'video_views' => $videoViews,
            'total_size' => $totalSize + $videoSize,
            'total_uploads' => $totalImages + $totalVideos,
            'today_uploads' => $todayImages + $todayVideos
        ];
    });
}

function checkApiKey(string $apiKey): bool
{
    if (empty($apiKey)) {
        return false;
    }

    $db = getDatabase();
    $stmt = $db->prepare('SELECT is_active FROM api_keys WHERE api_key = :api_key');
    $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return (bool)$row['is_active'];
    }

    return false;
}

function incrementApiUsage(string $apiKey): void
{
    $db = getDatabase();
    $stmt = $db->prepare('UPDATE api_keys SET request_count = request_count + 1, last_used_at = beijing_time() WHERE api_key = :api_key');
    $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
    $stmt->execute();
}

function generateApiKey(): string
{
    return bin2hex(random_bytes(24));
}

function createApiKey(string $name, int $userId = 0): array
{
    $apiKey = generateApiKey();
    $dailyLimit = 1000;
    if ($userId > 0) {
        $group = getUserEffectiveGroup($userId);
        if (!empty($group['daily_api_limit'])) {
            $dailyLimit = (int)$group['daily_api_limit'];
        }
    }

    $db = getDatabase();
    $stmt = $db->prepare('INSERT INTO api_keys (api_key, name, user_id, daily_limit, created_at) VALUES (:api_key, :name, :user_id, :daily_limit, beijing_time())');
    $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':daily_limit', $dailyLimit, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($result === false) {
        return ['success' => false, 'error' => 'Failed to create API key'];
    }

    return ['success' => true, 'api_key' => $apiKey, 'name' => $name, 'daily_limit' => $dailyLimit];
}

function getApiKeys(): array
{
    $db = getDatabase();
    $result = $db->query('SELECT * FROM api_keys ORDER BY created_at DESC');

    $keys = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $keys[] = $row;
    }

    return $keys;
}

function getApiKeysForUser(int $userId): array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM api_keys WHERE user_id = :user_id ORDER BY created_at DESC');
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $keys = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $keys[] = $row;
    }

    return $keys;
}

function deleteApiKey(int $id, int $userId = 0): bool
{
    $db = getDatabase();
    if ($userId > 0) {
        $stmt = $db->prepare('DELETE FROM api_keys WHERE id = :id AND user_id = :user_id');
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    } else {
        $stmt = $db->prepare('DELETE FROM api_keys WHERE id = :id');
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    }
    $result = $stmt->execute();

    return $result !== false;
}

function verifyApiKey(string $apiKey): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM api_keys WHERE api_key = :api_key');
    $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
    $result = $stmt->execute();
    $keyData = $result->fetchArray(SQLITE3_ASSOC);

    if (!$keyData) {
        return null;
    }

    if (!$keyData['is_active']) {
        return ['error' => $keyData['pause_message'] ?: 'API key has been suspended'];
    }

    if (!empty($keyData['expires_at']) && strtotime($keyData['expires_at']) < time()) {
        return ['error' => 'API key has expired'];
    }

    $today = date('Y-m-d');
    $lastUsedDay = !empty($keyData['last_used_at']) ? substr((string)$keyData['last_used_at'], 0, 10) : '';
    $effectiveDailyUsed = ($lastUsedDay === $today) ? (int)$keyData['daily_used'] : 0;

    if ((int)$keyData['daily_limit'] > 0 && $effectiveDailyUsed >= (int)$keyData['daily_limit']) {
        return ['error' => 'Daily limit exceeded. Limit: ' . $keyData['daily_limit']];
    }

    return $keyData;
}

function incrementApiKeyUsage(string $apiKey): void
{
    $db = getDatabase();
    $today = date('Y-m-d');

    $stmt = $db->prepare('
        UPDATE api_keys
        SET request_count = request_count + 1,
            daily_used = CASE WHEN substr(COALESCE(last_used_at, ""), 1, 10) = :today THEN daily_used + 1 ELSE 1 END,
            last_used_at = beijing_time()
        WHERE api_key = :api_key
    ');
    $stmt->bindValue(':today', $today, SQLITE3_TEXT);
    $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
    $stmt->execute();
}

function checkRateLimit(int $apiKeyId, ?int $rateLimitOverride = null): array
{
    $windowStart = date('Y-m-d H:i:00');

    if ($rateLimitOverride !== null) {
        $rateLimit = $rateLimitOverride;
    } else {
        $db = getDatabase();
        $stmt = $db->prepare('SELECT rate_limit FROM api_keys WHERE id = :id');
        $stmt->bindValue(':id', $apiKeyId, SQLITE3_INTEGER);
        $keyData = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        $rateLimit = (int)($keyData['rate_limit'] ?? 60);
    }
    if ($rateLimit <= 0) {
        return ['allowed' => true, 'remaining' => 999999, 'limit' => 0];
    }

    if (cacheApcuAvailable()) {
        $apcuKey = cachePrefix() . 'apirl:' . $apiKeyId . ':' . $windowStart;
        $ok = false;
        $currentCount = (int)(apcu_fetch($apcuKey, $ok) ?: 0);
        if ($currentCount >= $rateLimit) {
            return ['allowed' => false, 'remaining' => 0, 'limit' => $rateLimit];
        }
        return ['allowed' => true, 'remaining' => $rateLimit - $currentCount, 'limit' => $rateLimit];
    }

    $db = getDatabase();
    if (mt_rand(1, 100) === 1) {
        $oneHourAgo = date('Y-m-d H:i:00', strtotime('-1 hour'));
        $del = $db->prepare('DELETE FROM api_rate_limits WHERE window_start < :cutoff');
        $del->bindValue(':cutoff', $oneHourAgo, SQLITE3_TEXT);
        @$del->execute();
    }

    $stmt = $db->prepare('SELECT request_count FROM api_rate_limits WHERE api_key_id = :api_key_id AND window_start = :window_start');
    $stmt->bindValue(':api_key_id', $apiKeyId, SQLITE3_INTEGER);
    $stmt->bindValue(':window_start', $windowStart, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    $currentCount = $row ? (int)$row['request_count'] : 0;

    if ($currentCount >= $rateLimit) {
        return ['allowed' => false, 'remaining' => 0, 'limit' => $rateLimit];
    }

    return ['allowed' => true, 'remaining' => $rateLimit - $currentCount, 'limit' => $rateLimit];
}

function incrementRateLimit(int $apiKeyId): void
{
    $windowStart = date('Y-m-d H:i:00');

    if (cacheApcuAvailable()) {
        $apcuKey = cachePrefix() . 'apirl:' . $apiKeyId . ':' . $windowStart;
        if (!apcu_add($apcuKey, 1, 120)) {
            apcu_inc($apcuKey, 1);
        }
        return;
    }

    $db = getDatabase();
    $stmt = $db->prepare('
        INSERT INTO api_rate_limits (api_key_id, window_start, request_count)
        VALUES (:api_key_id, :window_start, 1)
        ON CONFLICT(api_key_id, window_start) DO UPDATE SET request_count = request_count + 1
    ');
    $stmt->bindValue(':api_key_id', $apiKeyId, SQLITE3_INTEGER);
    $stmt->bindValue(':window_start', $windowStart, SQLITE3_TEXT);
    $stmt->execute();
}

function getUserByUsername(string $username): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username, email, role, group_id, is_active, created_at FROM users WHERE username = :username');
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return $row;
    }
    return null;
}

function searchImages(string $query, ?int $userId = null): array
{
    $db = getDatabase();

    if ($userId !== null) {
        $stmt = $db->prepare('
            SELECT * FROM images
            WHERE is_deleted = 0 AND user_id = :user_id
            AND (original_name LIKE :query OR filename LIKE :query OR md5 LIKE :query)
            ORDER BY created_at DESC
            LIMIT 50
        ');
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':query', '%' . $query . '%', SQLITE3_TEXT);
    } else {
        $stmt = $db->prepare('
            SELECT * FROM images
            WHERE is_deleted = 0 AND is_public = 1
            AND (original_name LIKE :query OR filename LIKE :query OR md5 LIKE :query)
            ORDER BY created_at DESC
            LIMIT 50
        ');
        $stmt->bindValue(':query', '%' . $query . '%', SQLITE3_TEXT);
    }
    $result = $stmt->execute();

    $images = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $images[] = $row;
    }

    return $images;
}

function searchVideos(string $query, ?int $userId = null): array
{
    $db = getDatabase();

    if ($userId !== null) {
        $stmt = $db->prepare('
            SELECT * FROM videos
            WHERE is_deleted = 0 AND user_id = :user_id
            AND (original_name LIKE :query OR filename LIKE :query OR md5 LIKE :query)
            ORDER BY created_at DESC
            LIMIT 50
        ');
        $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
        $stmt->bindValue(':query', '%' . $query . '%', SQLITE3_TEXT);
    } else {
        $stmt = $db->prepare('
            SELECT * FROM videos
            WHERE is_deleted = 0 AND is_public = 1
            AND (original_name LIKE :query OR filename LIKE :query OR md5 LIKE :query)
            ORDER BY created_at DESC
            LIMIT 50
        ');
        $stmt->bindValue(':query', '%' . $query . '%', SQLITE3_TEXT);
    }
    $result = $stmt->execute();

    $videos = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $videos[] = $row;
    }

    return $videos;
}

function registerUser(string $username, string $password, string $inviteCode): array
{
    if (!getConfig('enable_registration', true)) {
        return ['success' => false, 'error' => 'Registration is currently disabled'];
    }

    $username = trim($username);
    $password = trim($password);

    if (strlen($username) < 3 || strlen($username) > 32) {
        return ['success' => false, 'error' => 'Username must be between 3 and 32 characters'];
    }

    if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        return ['success' => false, 'error' => 'Username can only contain letters, numbers and underscores'];
    }

    $pwErrors = validatePasswordStrength($password);
    if (!empty($pwErrors)) {
        return ['success' => false, 'error' => implode('; ', $pwErrors)];
    }

    $requireInvite = (bool)getConfig('require_invite', true);
    $defaultGroup = getDefaultUserGroup();
    $defaultGroupId = (int)($defaultGroup['id'] ?? 1);

    $db = getDatabase();
    $db->exec('BEGIN IMMEDIATE');

    try {
        if ($requireInvite) {
            if (empty($inviteCode)) {
                $db->exec('ROLLBACK');
                return ['success' => false, 'error' => 'Invitation code is required'];
            }
            $invStmt = $db->prepare('SELECT * FROM invitations WHERE code = :code AND is_used = 0');
            $invStmt->bindValue(':code', $inviteCode, SQLITE3_TEXT);
            $invite = $invStmt->execute()->fetchArray(SQLITE3_ASSOC);
            if (!$invite) {
                $db->exec('ROLLBACK');
                return ['success' => false, 'error' => 'Invalid or already used invitation code'];
            }
            if (!empty($invite['expires_at']) && strtotime($invite['expires_at']) < time()) {
                $db->exec('ROLLBACK');
                return ['success' => false, 'error' => 'Invitation code has expired'];
            }
        }

        $stmt = $db->prepare('SELECT id FROM users WHERE username = :username');
        $stmt->bindValue(':username', $username, SQLITE3_TEXT);
        if ($stmt->execute()->fetchArray(SQLITE3_ASSOC)) {
            $db->exec('ROLLBACK');
            return ['success' => false, 'error' => 'Username already exists'];
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare('INSERT INTO users (username, password, role, group_id, created_at) VALUES (:username, :password, :role, :group_id, beijing_time())');
        $stmt->bindValue(':username', $username, SQLITE3_TEXT);
        $stmt->bindValue(':password', $passwordHash, SQLITE3_TEXT);
        $stmt->bindValue(':role', 'user', SQLITE3_TEXT);
        $stmt->bindValue(':group_id', $defaultGroupId, SQLITE3_INTEGER);
        $result = $stmt->execute();

        if ($result === false) {
            $db->exec('ROLLBACK');
            return ['success' => false, 'error' => 'Failed to create user'];
        }

        $userId = (int)$db->lastInsertRowID();

        if ($requireInvite && !empty($inviteCode)) {
            $updateInvite = $db->prepare('UPDATE invitations SET is_used = 1, used_by = :used_by, used_at = beijing_time() WHERE code = :code AND is_used = 0');
            $updateInvite->bindValue(':used_by', $userId, SQLITE3_INTEGER);
            $updateInvite->bindValue(':code', $inviteCode, SQLITE3_TEXT);
            $updateInvite->execute();
            if ($db->changes() === 0) {
                $db->exec('ROLLBACK');
                return ['success' => false, 'error' => 'Invalid or already used invitation code'];
            }
        }

        $db->exec('COMMIT');
        cacheBumpVersion('stats');
        return ['success' => true, 'user_id' => $userId];
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['success' => false, 'error' => 'Failed to create user'];
    }
}

function loginUser(string $username, string $password): array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT * FROM users WHERE username = :username AND is_active = 1');
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $result = $stmt->execute();

    $user = $result->fetchArray(SQLITE3_ASSOC);
    if (!$user || !password_verify($password, $user['password'])) {
        return ['success' => false, 'error' => 'Invalid username or password'];
    }

    $updateStmt = $db->prepare('UPDATE users SET last_login_at = beijing_time() WHERE id = :id');
    $updateStmt->bindValue(':id', $user['id'], SQLITE3_INTEGER);
    $updateStmt->execute();

    ensureSession();
    // 防御 Session Fixation：登录成功后必须重生成会话 ID
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['role'] = $user['role'];
    // 记录登录时间戳用于后续不活动超时判断
    $_SESSION['login_at'] = time();
    $_SESSION['last_activity'] = time();

    return [
        'success' => true,
        'user' => [
            'id' => $user['id'],
            'username' => $user['username'],
            'role' => $user['role'],
            'password_change_required' => (bool)($user['password_change_required'] ?? false),
            'password_change_reason' => $user['password_change_reason'] ?? ''
        ]
    ];
}

function logoutUser(): void
{
    ensureSession();
    endSession();
}

function _hydrateAdminSessionUser(): void
{
    if (empty($_SESSION['is_admin']) || $_SESSION['is_admin'] !== true) {
        return;
    }
    if (!empty($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0) {
        return;
    }
    $admUser = (string)($_SESSION['admin_username'] ?? 'admin');
    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username, role FROM users WHERE username = :u LIMIT 1');
    $stmt->bindValue(':u', $admUser, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row && $admUser === 'admin' && function_exists('syncBuiltInAdminUser')) {
        syncBuiltInAdminUser($db);
        $stmt2 = $db->prepare('SELECT id, username, role FROM users WHERE username = :u LIMIT 1');
        $stmt2->bindValue(':u', $admUser, SQLITE3_TEXT);
        $row = $stmt2->execute()->fetchArray(SQLITE3_ASSOC);
    }
    if ($row) {
        $_SESSION['user_id'] = (int)$row['id'];
        $_SESSION['username'] = (string)$row['username'];
        $_SESSION['role'] = (string)($row['role'] ?: 'admin');
    }
}

function isLoggedIn(): bool
{
    if (session_status() === PHP_SESSION_NONE && empty($_COOKIE[session_name()])) {
        return false;
    }
    ensureSession();
    _hydrateAdminSessionUser();
    return isset($_SESSION['user_id']) && $_SESSION['user_id'] > 0;
}

function isUploadOnly(): bool
{
    if (!isLoggedIn()) {
        return false;
    }
    $db = getDatabase();
    $stmt = $db->prepare('SELECT role FROM users WHERE id = :id');
    $stmt->bindValue(':id', $_SESSION['user_id'], SQLITE3_INTEGER);
    $result = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    return $result && $result['role'] === 'upload_only';
}

function getCurrentUser(): ?array
{
    if (!isLoggedIn()) {
        return null;
    }

    return [
        'id' => $_SESSION['user_id'] ?? 0,
        'username' => $_SESSION['username'] ?? '',
        'role' => $_SESSION['role'] ?? 'guest'
    ];
}

function isAdmin(): bool
{
    $user = getCurrentUser();
    return $user && $user['role'] === 'admin';
}

function loginAdmin(string $username, string $password): array
{
    $db = getDatabase();

    // First check unified `users` table for any active admin account (including built-in `admin`)
    $uStmt = $db->prepare('SELECT * FROM users WHERE username = :username AND role = "admin" AND is_active = 1 LIMIT 1');
    $uStmt->bindValue(':username', $username, SQLITE3_TEXT);
    $user = $uStmt->execute()->fetchArray(SQLITE3_ASSOC);
    if ($user && password_verify($password, $user['password'])) {
        $upd = $db->prepare('UPDATE users SET last_login_at = beijing_time() WHERE id = :id');
        $upd->bindValue(':id', (int)$user['id'], SQLITE3_INTEGER);
        $upd->execute();

        ensureSession();
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = 'admin';
        $_SESSION['admin_id'] = (int)$user['id'];
        $_SESSION['admin_username'] = $user['username'];
        $_SESSION['is_admin'] = true;
        $_SESSION['login_at'] = time();
        $_SESSION['last_activity'] = time();

        return ['success' => true, 'admin' => ['id' => (int)$user['id'], 'username' => $user['username']]];
    }

    // Fallback: legacy admin_settings check (and auto-sync into `users`)
    $stmt = $db->prepare('SELECT * FROM admin_settings WHERE admin_username = :username LIMIT 1');
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $admin = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$admin || !password_verify($password, $admin['password_hash'])) {
        return ['success' => false, 'error' => 'Invalid credentials'];
    }

    syncBuiltInAdminUser($db);
    $uStmt2 = $db->prepare('SELECT id, username FROM users WHERE username = :username LIMIT 1');
    $uStmt2->bindValue(':username', $admin['admin_username'], SQLITE3_TEXT);
    $syncedUser = $uStmt2->execute()->fetchArray(SQLITE3_ASSOC);
    if ($syncedUser) {
        $syncPwd = $db->prepare('UPDATE users SET password = :p, role = "admin", is_active = 1, last_login_at = beijing_time(), updated_at = beijing_time() WHERE id = :id');
        $syncPwd->bindValue(':p', $admin['password_hash'], SQLITE3_TEXT);
        $syncPwd->bindValue(':id', (int)$syncedUser['id'], SQLITE3_INTEGER);
        $syncPwd->execute();
    }

    ensureSession();
    session_regenerate_id(true);
    if ($syncedUser) {
        $_SESSION['user_id'] = (int)$syncedUser['id'];
        $_SESSION['username'] = $syncedUser['username'];
        $_SESSION['role'] = 'admin';
    }
    $_SESSION['admin_id'] = $syncedUser ? (int)$syncedUser['id'] : (int)$admin['id'];
    $_SESSION['admin_username'] = $admin['admin_username'];
    $_SESSION['is_admin'] = true;
    $_SESSION['login_at'] = time();
    $_SESSION['last_activity'] = time();

    return ['success' => true, 'admin' => ['id' => (int)($_SESSION['admin_id']), 'username' => $admin['admin_username']]];
}

function isAdminLoggedIn(): bool
{
    if (session_status() === PHP_SESSION_NONE && empty($_COOKIE[session_name()])) {
        return false;
    }
    ensureSession();
    if (isset($_SESSION['is_admin']) && $_SESSION['is_admin'] === true) {
        return true;
    }
    if (isAdmin()) {
        $_SESSION['is_admin'] = true;
        return true;
    }
    return false;
}

function logoutAdmin(): void
{
    ensureSession();
    unset($_SESSION['admin_id']);
    unset($_SESSION['admin_username']);
    unset($_SESSION['is_admin']);
    if (empty($_SESSION)) {
        session_destroy();
    }
}

function createInvitation(int $createdBy = 0, int $validityDays = 365): array
{
    $code = generateInviteCode();
    $expiresAt = date('Y-m-d H:i:s', strtotime("+{$validityDays} days"));

    $db = getDatabase();
    $stmt = $db->prepare('INSERT INTO invitations (code, created_by, expires_at, created_at) VALUES (:code, :created_by, :expires_at, beijing_time())');
    $stmt->bindValue(':code', $code, SQLITE3_TEXT);
    $stmt->bindValue(':created_by', $createdBy, SQLITE3_INTEGER);
    $stmt->bindValue(':expires_at', $expiresAt, SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($result === false) {
        return ['success' => false, 'error' => 'Failed to create invitation'];
    }

    return ['success' => true, 'code' => $code, 'expires_at' => $expiresAt];
}

function useInvitation(string $code): array
{
    if (empty($code)) {
        return ['success' => false, 'error' => 'Invitation code is required'];
    }

    $db = getDatabase();

    $stmt = $db->prepare('SELECT * FROM invitations WHERE code = :code AND is_used = 0');
    $stmt->bindValue(':code', $code, SQLITE3_TEXT);
    $result = $stmt->execute();

    $invite = $result->fetchArray(SQLITE3_ASSOC);
    if (!$invite) {
        return ['success' => false, 'error' => 'Invalid or already used invitation code'];
    }

    if ($invite['expires_at'] && strtotime($invite['expires_at']) < time()) {
        return ['success' => false, 'error' => 'Invitation code has expired'];
    }

    return ['success' => true, 'invite' => $invite];
}

function markInvitationUsed(string $code, int $userId): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('UPDATE invitations SET is_used = 1, used_by = :used_by, used_at = beijing_time() WHERE code = :code AND is_used = 0');
    $stmt->bindValue(':code', $code, SQLITE3_TEXT);
    $stmt->bindValue(':used_by', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    return $db->changes() > 0;
}

function getInvitations(array $options = []): array
{
    $db = getDatabase();
    $page = max(1, (int)($options['page'] ?? 1));
    $perPage = min(50, max(1, (int)($options['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $countResult = $db->query('SELECT COUNT(*) as total FROM invitations');
    $total = $countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

    $stmt = $db->prepare('SELECT * FROM invitations ORDER BY created_at DESC LIMIT :limit OFFSET :offset');
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $invitations = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $invitations[] = $row;
    }

    return [
        'data' => $invitations,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => ceil($total / $perPage)
        ]
    ];
}

function deleteInvitation(int $id): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('DELETE FROM invitations WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();

    return $result !== false;
}

function getUsers(array $options = []): array
{
    $db = getDatabase();
    $page = max(1, (int)($options['page'] ?? 1));
    $perPage = min(50, max(1, (int)($options['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $countResult = $db->query('SELECT COUNT(*) as total FROM users');
    $total = (int)($countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);

    $stmt = $db->prepare('SELECT id, username, email, role, group_id, is_active, api_quota, upload_count, last_login_at, created_at FROM users ORDER BY created_at DESC LIMIT :limit OFFSET :offset');
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $users = [];
    $userIds = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $users[] = $row;
        $userIds[] = (int)$row['id'];
    }

    // Bulk load storage used for the page in 2 GROUP BY queries (eliminates N+1)
    $storageMap = [];
    if (!empty($userIds)) {
        $idList = implode(',', $userIds);
        $imgRes = $db->query("SELECT user_id, COALESCE(SUM(file_size), 0) AS sz FROM images WHERE is_deleted = 0 AND user_id IN ({$idList}) GROUP BY user_id");
        if ($imgRes !== false) {
            while ($r = $imgRes->fetchArray(SQLITE3_ASSOC)) {
                $uid = (int)$r['user_id'];
                $storageMap[$uid] = ($storageMap[$uid] ?? 0) + (int)$r['sz'];
            }
        }
        $vidRes = $db->query("SELECT user_id, COALESCE(SUM(file_size), 0) AS sz FROM videos WHERE is_deleted = 0 AND user_id IN ({$idList}) GROUP BY user_id");
        if ($vidRes !== false) {
            while ($r = $vidRes->fetchArray(SQLITE3_ASSOC)) {
                $uid = (int)$r['user_id'];
                $storageMap[$uid] = ($storageMap[$uid] ?? 0) + (int)$r['sz'];
            }
        }
    }

    $groupsById = [];
    $defaultGroup = null;
    foreach (getUserGroups() as $g) {
        $groupsById[(int)$g['id']] = $g;
        if (!empty($g['is_default'])) {
            $defaultGroup = $g;
        }
    }
    if (!$defaultGroup) {
        $defaultGroup = getDefaultUserGroup();
    }

    foreach ($users as &$row) {
        $uid = (int)$row['id'];
        $gid = (int)($row['group_id'] ?? 0);
        $group = $groupsById[$gid] ?? $defaultGroup;
        $row['storage_used'] = $storageMap[$uid] ?? 0;
        $row['storage_limit'] = $group['storage_size'] ?? 0;
        $row['group_name'] = $group['display_name'] ?? 'Unknown';
    }
    unset($row);

    return [
        'data' => $users,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int)ceil($total / $perPage)
        ]
    ];
}

function getUserById(int $id): ?array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username, email, role, group_id, is_active, api_quota, upload_count, last_login_at, created_at FROM users WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        return $row;
    }

    return null;
}

function updateUser(int $id, array $data): bool
{
    $allowedFields = ['username', 'email', 'role', 'group_id', 'is_active', 'api_quota'];
    $updates = [];
    $values = [];

    foreach ($data as $key => $value) {
        if (in_array($key, $allowedFields, true)) {
            $updates[] = "$key = :$key";
            $values[$key] = $value;
        }
    }

    if (empty($updates)) {
        return false;
    }

    $values['id'] = $id;
    $db = getDatabase();
    $sql = 'UPDATE users SET ' . implode(', ', $updates) . ', updated_at = beijing_time() WHERE id = :id';
    $stmt = $db->prepare($sql);

    foreach ($values as $key => $value) {
        if (in_array($key, ['id', 'group_id', 'is_active', 'api_quota'], true)) {
            $stmt->bindValue(":$key", (int)$value, SQLITE3_INTEGER);
        } else {
            $stmt->bindValue(":$key", (string)$value, SQLITE3_TEXT);
        }
    }

    $result = $stmt->execute();
    if ($result !== false) {
        cacheBumpVersion('stats');
    }
    return $result !== false;
}

function deleteUser(int $id): bool
{
    $db = getDatabase();
    $uStmt = $db->prepare('SELECT username FROM users WHERE id = :id LIMIT 1');
    $uStmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $u = $uStmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$u || strtolower((string)$u['username']) === 'admin') {
        return false;
    }

    $stmt = $db->prepare('DELETE FROM users WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();
    if ($result !== false) {
        cacheBumpVersion('stats');
    }
    return $result !== false;
}

function getUserGroups(): array
{
    return cacheRemember('user_groups:all', 300, function () {
        $db = getDatabase();
        $result = $db->query('SELECT * FROM user_groups ORDER BY priority ASC');
        $groups = [];
        if ($result !== false) {
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $groups[] = $row;
            }
        }
        return $groups;
    });
}

function getUserGroupByName(string $name): ?array
{
    foreach (getUserGroups() as $group) {
        if ($group['name'] === $name) {
            return $group;
        }
    }
    return null;
}

function getUserGroupById(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    foreach (getUserGroups() as $group) {
        if ((int)$group['id'] === $id) {
            return $group;
        }
    }
    return null;
}

function createUserGroup(array $data): array
{
    $db = getDatabase();

    $required = ['name', 'display_name'];
    foreach ($required as $field) {
        if (empty($data[$field])) {
            return ['success' => false, 'error' => ucfirst($field) . ' is required'];
        }
    }

    $stmt = $db->prepare('SELECT id FROM user_groups WHERE name = :name');
    $stmt->bindValue(':name', $data['name'], SQLITE3_TEXT);
    if ($stmt->execute()->fetchArray()) {
        return ['success' => false, 'error' => 'Group name already exists'];
    }

    $fields = ['name', 'display_name', 'storage_size', 'max_file_size', 'max_video_size', 'allow_video_upload', 'allow_video_convert', 'max_upload_count', 'daily_api_limit', 'priority', 'is_default'];
    $values = [];
    $placeholders = [];
    $fieldList = [];
    foreach ($fields as $field) {
        if (isset($data[$field])) {
            $placeholders[] = ':' . $field;
            $fieldList[] = $field;
            $values[$field] = $data[$field];
        }
    }

    $sql = 'INSERT INTO user_groups (' . implode(', ', $fieldList) . ') VALUES (' . implode(', ', $placeholders) . ')';
    $stmt = $db->prepare($sql);
    foreach ($values as $key => $value) {
        $stmt->bindValue(':' . $key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    $result = $stmt->execute();
    if ($result !== false) {
        cacheDelete('user_groups:all');
        return ['success' => true, 'id' => $db->lastInsertRowID()];
    }
    return ['success' => false, 'error' => 'Failed to create group'];
}

function updateUserGroup(int $id, array $data): bool
{
    $db = getDatabase();
    $updates = [];
    $values = [];
    foreach ($data as $key => $value) {
        if (in_array($key, ['display_name', 'storage_size', 'max_file_size', 'max_video_size', 'allow_video_upload', 'allow_video_convert', 'max_upload_count', 'daily_api_limit', 'priority', 'is_default'], true)) {
            $updates[] = "$key = :$key";
            $values[$key] = $value;
        }
    }
    if (empty($updates)) return false;
    $values['id'] = $id;
    $sql = 'UPDATE user_groups SET ' . implode(', ', $updates) . ' WHERE id = :id';
    $stmt = $db->prepare($sql);
    foreach ($values as $key => $value) {
        $stmt->bindValue(":$key", $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    $ok = $stmt->execute() !== false;
    if ($ok) {
        cacheDelete('user_groups:all');
    }
    return $ok;
}

function getDefaultUserGroup(): ?array
{
    foreach (getUserGroups() as $group) {
        if (!empty($group['is_default'])) {
            return $group;
        }
    }
    return getUserGroupByName('user');
}

function getUserEffectiveGroup(int $userId): array
{
    if ($userId > 0) {
        $user = getUserById($userId);
        if ($user && !empty($user['group_id'])) {
            $group = getUserGroupById((int)$user['group_id']);
            if ($group) {
                return $group;
            }
        }
        $defaultGroup = getDefaultUserGroup();
        if ($defaultGroup) {
            return $defaultGroup;
        }
    } else {
        $guestGroup = getUserGroupByName('guest');
        if ($guestGroup) {
            return $guestGroup;
        }
    }

    return [
        'id' => 0,
        'name' => $userId > 0 ? 'user' : 'guest',
        'display_name' => $userId > 0 ? 'User' : 'Guest',
        'storage_size' => 0,
        'max_file_size' => getMaxFileSize(),
        'max_video_size' => (int)getConfig('max_video_size', 209715200),
        'allow_video_upload' => $userId > 0 ? 1 : 0,
        'allow_video_convert' => 0,
        'max_upload_count' => $userId > 0 ? 10 : 3,
        'daily_api_limit' => $userId > 0 ? 1000 : 50,
    ];
}

function getUserStorageUsed(int $userId): int
{
    $db = getDatabase();
    $stmt = $db->prepare('
        SELECT
            (SELECT COALESCE(SUM(file_size), 0) FROM images WHERE user_id = :u1 AND is_deleted = 0)
            + (SELECT COALESCE(SUM(file_size), 0) FROM videos WHERE user_id = :u2 AND is_deleted = 0)
    ');
    $stmt->bindValue(':u1', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':u2', $userId, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_NUM);
    return (int)($row[0] ?? 0);
}

function checkUserUploadPermission(int $userId, string $fileType = 'image', int $fileSize = 0): array
{
    $user = getUserById($userId);
    if (!$user) {
        return ['success' => false, 'error' => 'User not found'];
    }

    $group = getUserEffectiveGroup($userId);

    $storageUsed = getUserStorageUsed($userId);
    $storageLimit = (int)($group['storage_size'] ?? 0);

    if ($storageLimit > 0 && ($storageUsed + $fileSize) > $storageLimit) {
        $available = max(0, $storageLimit - $storageUsed);
        return ['success' => false, 'error' => 'Storage limit exceeded. Available: ' . formatFileSize($available)];
    }

    if ($fileType === 'video') {
        if (empty($group['allow_video_upload'])) {
            return ['success' => false, 'error' => 'Your group does not allow video upload'];
        }
        $maxVideoSize = (int)($group['max_video_size'] ?? 0);
        if ($maxVideoSize > 0 && $fileSize > $maxVideoSize) {
            return ['success' => false, 'error' => 'Video file size exceeds limit: ' . formatFileSize($maxVideoSize)];
        }
    } else {
        $maxFileSize = (int)($group['max_file_size'] ?? 0);
        if ($maxFileSize > 0 && $fileSize > $maxFileSize) {
            return ['success' => false, 'error' => 'File size exceeds limit: ' . formatFileSize($maxFileSize)];
        }
    }

    return [
        'success' => true,
        'group' => $group,
        'storage_used' => $storageUsed,
        'storage_limit' => $storageLimit
    ];
}

function getAllowedDomains(array $options = []): array
{
    $db = getDatabase();
    $page = max(1, (int)($options['page'] ?? 1));
    $perPage = min(50, max(1, (int)($options['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $countResult = $db->query('SELECT COUNT(*) as total FROM allowed_domains');
    $total = $countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

    $stmt = $db->prepare('SELECT * FROM allowed_domains ORDER BY created_at DESC LIMIT :limit OFFSET :offset');
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $domains = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $domains[] = $row;
    }

    return [
        'data' => $domains,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => ceil($total / $perPage)
        ]
    ];
}

function addAllowedDomain(string $domain, int $userId = 0): array
{
    $domain = strtolower(trim($domain));
    if (!filter_var('http://' . $domain, FILTER_VALIDATE_URL) && !preg_match('/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $domain)) {
        return ['success' => false, 'error' => 'Invalid domain format'];
    }

    $db = getDatabase();
    $stmt = $db->prepare('SELECT id FROM allowed_domains WHERE domain = :domain');
    $stmt->bindValue(':domain', $domain, SQLITE3_TEXT);
    $result = $stmt->execute();

    if ($result->fetchArray(SQLITE3_ASSOC)) {
        return ['success' => false, 'error' => 'Domain already exists'];
    }

    $stmt = $db->prepare('INSERT INTO allowed_domains (domain, user_id) VALUES (:domain, :user_id)');
    $stmt->bindValue(':domain', $domain, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($result === false) {
        return ['success' => false, 'error' => 'Failed to add domain'];
    }

    return ['success' => true, 'domain' => $domain];
}

function deleteAllowedDomain(int $id): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('DELETE FROM allowed_domains WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();

    return $result !== false;
}

function toggleAllowedDomain(int $id): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('UPDATE allowed_domains SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();

    return $result !== false;
}

function getAdminApiKeys(array $options = []): array
{
    $db = getDatabase();
    $page = max(1, (int)($options['page'] ?? 1));
    $perPage = min(50, max(1, (int)($options['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $countResult = $db->query('SELECT COUNT(*) as total FROM api_keys');
    $total = $countResult->fetchArray(SQLITE3_ASSOC)['total'] ?? 0;

    $stmt = $db->prepare('SELECT * FROM api_keys ORDER BY created_at DESC LIMIT :limit OFFSET :offset');
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $result = $stmt->execute();

    $keys = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $keys[] = $row;
    }

    return [
        'data' => $keys,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => ceil($total / $perPage)
        ]
    ];
}

function createAdminApiKey(string $name, int $userId = 0, int $dailyLimit = 1000, array $permissions = [], int $jsonMaxRepos = 0, int $jsonMaxVersions = 0): array
{
    $apiKey = generateApiKey();
    $permissionsStr = implode(',', $permissions);

    $db = getDatabase();
    $stmt = $db->prepare('INSERT INTO api_keys (api_key, name, user_id, daily_limit, permissions, json_max_repos, json_max_versions, created_at) VALUES (:api_key, :name, :user_id, :daily_limit, :permissions, :json_max_repos, :json_max_versions, beijing_time())');
    $stmt->bindValue(':api_key', $apiKey, SQLITE3_TEXT);
    $stmt->bindValue(':name', $name, SQLITE3_TEXT);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $stmt->bindValue(':daily_limit', $dailyLimit, SQLITE3_INTEGER);
    $stmt->bindValue(':permissions', $permissionsStr, SQLITE3_TEXT);
    $stmt->bindValue(':json_max_repos', $jsonMaxRepos, SQLITE3_INTEGER);
    $stmt->bindValue(':json_max_versions', $jsonMaxVersions, SQLITE3_INTEGER);
    $result = $stmt->execute();

    if ($result === false) {
        return ['success' => false, 'error' => 'Failed to create API key'];
    }

    return ['success' => true, 'api_key' => $apiKey, 'name' => $name];
}

function updateAdminApiKey(int $id, array $data): bool
{
    $allowedFields = ['name', 'is_active', 'daily_limit'];
    $updates = [];
    $values = [];

    foreach ($data as $key => $value) {
        if (in_array($key, $allowedFields)) {
            $updates[] = "$key = :$key";
            $values[$key] = $value;
        }
    }

    if (empty($updates)) {
        return false;
    }

    $values['id'] = $id;
    $db = getDatabase();
    $sql = 'UPDATE api_keys SET ' . implode(', ', $updates) . ' WHERE id = :id';
    $stmt = $db->prepare($sql);

    foreach ($values as $key => $value) {
        if ($key === 'is_active' || $key === 'daily_limit') {
            $stmt->bindValue(":$key", (int)$value, SQLITE3_INTEGER);
        } else {
            $stmt->bindValue(":$key", $value, SQLITE3_TEXT);
        }
    }

    $result = $stmt->execute();
    return $result !== false;
}

function deleteAdminApiKey(int $id): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('DELETE FROM api_keys WHERE id = :id');
    $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
    $result = $stmt->execute();

    return $result !== false;
}

function changeAdminPassword(string $newPassword): bool
{
    $db = getDatabase();
    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $db->prepare('UPDATE admin_settings SET password_hash = :password, updated_at = beijing_time() WHERE admin_username = :username');
    $stmt->bindValue(':password', $hash, SQLITE3_TEXT);
    $stmt->bindValue(':username', 'admin', SQLITE3_TEXT);
    $result = $stmt->execute();

    $uStmt = $db->prepare('UPDATE users SET password = :password, updated_at = beijing_time() WHERE username = :username');
    $uStmt->bindValue(':password', $hash, SQLITE3_TEXT);
    $uStmt->bindValue(':username', 'admin', SQLITE3_TEXT);
    $uStmt->execute();

    return $result !== false;
}

function getAllStats(): array
{
    $cacheKey = 'all_stats:v' . cacheGetVersion('stats') . ':' . date('Ymd');
    return cacheRemember($cacheKey, 15, function () {
        $db = getDatabase();
        $stats = getStats();

        $userRow = $db->querySingle('SELECT COUNT(*) AS total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active FROM users', true) ?: [];
        $invRow = $db->querySingle('SELECT COUNT(*) AS total, SUM(CASE WHEN is_used = 1 THEN 1 ELSE 0 END) AS used FROM invitations', true) ?: [];
        $apiRow = $db->querySingle('SELECT COUNT(*) AS total_keys, COALESCE(SUM(request_count), 0) AS total_requests, SUM(CASE WHEN request_count > 0 THEN 1 ELSE 0 END) AS tokens_used FROM api_keys', true) ?: [];
        $domRow = $db->querySingle('SELECT COUNT(*) AS total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active FROM allowed_domains', true) ?: [];


        $totalInvites = (int)($invRow['total'] ?? 0);
        $usedInvites = (int)($invRow['used'] ?? 0);

        return [
            'images' => $stats,
            'videos' => [
                'total_videos' => (int)$stats['total_videos'],
                'video_views' => (int)$stats['video_views'],
                'video_size' => (int)$db->querySingle('SELECT COALESCE(SUM(file_size), 0) FROM videos WHERE is_deleted = 0')
            ],
            'users' => [
                'total' => (int)($userRow['total'] ?? 0),
                'active' => (int)($userRow['active'] ?? 0)
            ],
            'invitations' => [
                'total' => $totalInvites,
                'used' => $usedInvites,
                'available' => $totalInvites - $usedInvites
            ],
            'api' => [
                'total_keys' => (int)($apiRow['total_keys'] ?? 0),
                'total_requests' => (int)($apiRow['total_requests'] ?? 0),
                'tokens_used' => (int)($apiRow['tokens_used'] ?? 0)
            ],
            'domains' => [
                'total' => (int)($domRow['total'] ?? 0),
                'active' => (int)($domRow['active'] ?? 0)
            ]
        ];
    });
}

function changeUserPassword(int $userId, string $currentPassword, string $newPassword): array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT username, password FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);

    if (!$user) {
        return ['success' => false, 'error' => 'User not found'];
    }

    if (!password_verify($currentPassword, $user['password'])) {
        return ['success' => false, 'error' => 'Current password is incorrect'];
    }

    if (strlen($newPassword) < 6) {
        return ['success' => false, 'error' => 'New password must be at least 6 characters'];
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $db->prepare('UPDATE users SET password = :password, updated_at = beijing_time() WHERE id = :id');
    $stmt->bindValue(':password', $hash, SQLITE3_TEXT);
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    if (strtolower((string)$user['username']) === 'admin') {
        $admStmt = $db->prepare('UPDATE admin_settings SET password_hash = :password, updated_at = beijing_time() WHERE admin_username = :u');
        $admStmt->bindValue(':password', $hash, SQLITE3_TEXT);
        $admStmt->bindValue(':u', $user['username'], SQLITE3_TEXT);
        $admStmt->execute();
    }

    return ['success' => true];
}

function resetUserPassword(int $userId, string $newPassword): array
{
    if (strlen($newPassword) < 6) {
        return ['success' => false, 'error' => 'Password must be at least 6 characters'];
    }

    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);

    if (!$user) {
        return ['success' => false, 'error' => 'User not found'];
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $db->prepare('UPDATE users SET password = :password, updated_at = beijing_time() WHERE id = :id');
    $stmt->bindValue(':password', $hash, SQLITE3_TEXT);
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    if (strtolower((string)$user['username']) === 'admin') {
        $admStmt = $db->prepare('UPDATE admin_settings SET password_hash = :password, updated_at = beijing_time() WHERE admin_username = :u');
        $admStmt->bindValue(':password', $hash, SQLITE3_TEXT);
        $admStmt->bindValue(':u', $user['username'], SQLITE3_TEXT);
        $admStmt->execute();
    }

    return ['success' => true, 'username' => $user['username']];
}

function setPasswordChangeRequired(int $userId, bool $required, string $reason = ''): array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);

    if (!$user) {
        return ['success' => false, 'error' => 'User not found'];
    }

    $stmt = $db->prepare('UPDATE users SET password_change_required = :required, password_change_reason = :reason, updated_at = beijing_time() WHERE id = :id');
    $stmt->bindValue(':required', $required ? 1 : 0, SQLITE3_INTEGER);
    $stmt->bindValue(':reason', $reason, SQLITE3_TEXT);
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return ['success' => true, 'username' => $user['username'], 'required' => $required, 'reason' => $reason];
}

function getPasswordChangeStatus(int $userId): array
{
    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username, password_change_required, password_change_reason FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);

    if (!$user) {
        return ['success' => false, 'error' => 'User not found'];
    }

    return [
        'success' => true,
        'password_change_required' => (bool)$user['password_change_required'],
        'password_change_reason' => $user['password_change_reason'] ?? ''
    ];
}

function clearPasswordChangeRequired(int $userId): bool
{
    $db = getDatabase();
    $stmt = $db->prepare('UPDATE users SET password_change_required = 0, password_change_reason = "", updated_at = beijing_time() WHERE id = :id');
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();
    return $db->changes() > 0;
}

function changePasswordWithReason(int $userId, string $newPassword): array
{
    if (strlen($newPassword) < 6) {
        return ['success' => false, 'error' => 'Password must be at least 6 characters'];
    }

    $db = getDatabase();
    $stmt = $db->prepare('SELECT id, username FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);

    if (!$user) {
        return ['success' => false, 'error' => 'User not found'];
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $db->prepare('UPDATE users SET password = :password, password_change_required = 0, password_change_reason = "", updated_at = beijing_time() WHERE id = :id');
    $stmt->bindValue(':password', $hash, SQLITE3_TEXT);
    $stmt->bindValue(':id', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    return ['success' => true, 'username' => $user['username']];
}

function generateSecurePassword(int $length = 12, string $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789'): string
{
    $password = '';
    $charsLength = strlen($chars);
    for ($i = 0; $i < $length; $i++) {
        $password .= $chars[random_int(0, $charsLength - 1)];
    }
    return $password;
}

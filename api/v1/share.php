<?php
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/functions.php';

header('Content-Type: application/json; charset=utf-8');
sendSecurityHeaders(true);
sendCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

ensureSession();

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Verify a user is authorized to copy an item from its source album
 * (either owns the item, or item belongs to a valid + password-verified shared album).
 */
function _canCopySharedItem(array $item, int $userId, array $verifiedTokens, array &$albumCache): bool
{
    if ((int)($item['user_id'] ?? 0) === $userId) {
        return true;
    }
    $srcAlbumId = (int)($item['album_id'] ?? 0);
    if ($srcAlbumId <= 0) {
        return false;
    }
    if (!array_key_exists($srcAlbumId, $albumCache)) {
        $albumCache[$srcAlbumId] = getAlbum($srcAlbumId);
    }
    $srcAlbum = $albumCache[$srcAlbumId];
    if (!$srcAlbum || !isAlbumShareValid($srcAlbum)) {
        return false;
    }
    if (!empty($srcAlbum['password'])) {
        $tok = (string)($srcAlbum['share_token'] ?? '');
        if ($tok === '' || empty($verifiedTokens[$tok])) {
            return false;
        }
    }
    return true;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

if ($method === 'GET' && $action === 'info') {
    $token = (string)($_GET['token'] ?? '');
    $verified = !empty($_SESSION['share_verified'][$token]);
    releaseSessionLock();

    if ($token === '') {
        respond(['result' => 'error', 'code' => 400, 'error' => 'Token is required'], 400);
    }

    $album = getAlbumByToken($token);
    if (!$album) {
        respond(['result' => 'error', 'code' => 404, 'error' => 'Share link not found'], 404);
    }

    if (!isAlbumShareValid($album)) {
        respond(['result' => 'error', 'code' => 403, 'error' => 'Share link has expired or is disabled'], 403);
    }

    $isProtected = !empty($album['password']);
    $needsPassword = $isProtected && !$verified;

    $user = getUserById((int)$album['user_id']);
    $userName = $user ? $user['username'] : 'Unknown';

    respond([
        'result' => 'success',
        'code' => 200,
        'album' => [
            'id' => $album['id'],
            'name' => $album['name'],
            'user_name' => $userName,
            'view_count' => $album['view_count'],
            'image_count' => $album['image_count'],
            'is_protected' => $isProtected,
            'needs_password' => $needsPassword,
            'expires_at' => $album['expires_at']
        ]
    ]);
}

if ($method === 'GET' && $action === 'images') {
    $token = (string)($_GET['token'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 24;
    $verified = !empty($_SESSION['share_verified'][$token]);
    releaseSessionLock();

    if ($token === '') {
        respond(['result' => 'error', 'code' => 400, 'error' => 'Token is required'], 400);
    }

    $album = getAlbumByToken($token);
    if (!$album || !isAlbumShareValid($album)) {
        respond(['result' => 'error', 'code' => 403, 'error' => 'Share link not available'], 403);
    }

    if (!empty($album['password']) && !$verified) {
        respond(['result' => 'error', 'code' => 403, 'error' => 'Password required'], 403);
    }

    incrementShareViewCount((int)$album['id']);

    $db = getDatabase();
    $siteUrl = rtrim((string)getConfig('site_url', 'http://localhost'), '/');
    $albumId = (int)$album['id'];
    $offset = ($page - 1) * $perPage;

    $countStmt = $db->prepare('
        SELECT
            (SELECT COUNT(*) FROM images WHERE album_id = :a1 AND is_deleted = 0)
            + (SELECT COUNT(*) FROM videos WHERE album_id = :a2 AND is_deleted = 0) AS total
    ');
    $countStmt->bindValue(':a1', $albumId, SQLITE3_INTEGER);
    $countStmt->bindValue(':a2', $albumId, SQLITE3_INTEGER);
    $totalItems = (int)($countStmt->execute()->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);

    $stmt = $db->prepare('
        SELECT id, filename, original_name, file_path, file_size, width, height, 0 AS duration, created_at, "image" AS type
        FROM images WHERE album_id = :a1 AND is_deleted = 0
        UNION ALL
        SELECT id, filename, original_name, file_path, file_size, width, height, duration, created_at, "video" AS type
        FROM videos WHERE album_id = :a2 AND is_deleted = 0
        ORDER BY created_at DESC
        LIMIT :limit OFFSET :offset
    ');
    $stmt->bindValue(':a1', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':a2', $albumId, SQLITE3_INTEGER);
    $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
    $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
    $res = $stmt->execute();

    $paginatedItems = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $row['url'] = $siteUrl . '/uploads/' . ltrim($row['file_path'], '/');
        if ($row['type'] === 'image') {
            $row['thumb_url'] = $siteUrl . '/application/thumb.php?img=/' . urlencode($row['file_path']);
            unset($row['duration']);
        }
        $paginatedItems[] = $row;
    }

    respond([
        'result' => 'success',
        'code' => 200,
        'items' => $paginatedItems,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $totalItems,
            'total_pages' => (int)ceil($totalItems / $perPage)
        ]
    ]);
}

if ($method === 'POST' && $action === 'verify') {
    requireCsrfOrApiKey(false);
    enforceRateLimit(clientRateLimitKey('share_verify'), 20, 60);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    $token = (string)($input['token'] ?? '');
    $password = (string)($input['password'] ?? '');

    if ($token === '') {
        releaseSessionLock();
        respond(['result' => 'error', 'code' => 400, 'error' => 'Token is required'], 400);
    }

    $album = getAlbumByToken($token);
    if (!$album || !isAlbumShareValid($album)) {
        releaseSessionLock();
        respond(['result' => 'error', 'code' => 404, 'error' => 'Share link not found'], 404);
    }

    if (empty($album['password']) || verifyAlbumSharePassword($album, $password)) {
        $_SESSION['share_verified'][$token] = true;
        releaseSessionLock();
        respond(['result' => 'success', 'code' => 200]);
    }

    releaseSessionLock();
    respond(['result' => 'error', 'code' => 401, 'error' => 'Invalid password'], 401);
}

if ($method === 'POST') {
    requireCsrfOrApiKey(false);

    if (!isLoggedIn()) {
        releaseSessionLock();
        respond(['result' => 'error', 'code' => 401, 'error' => 'Please login first'], 401);
    }

    $userId = (int)$_SESSION['user_id'];
    $verifiedTokens = is_array($_SESSION['share_verified'] ?? null) ? $_SESSION['share_verified'] : [];
    releaseSessionLock();

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    if (isset($input['action'])) {
        switch ($input['action']) {
            case 'create':
            case 'update':
                $albumId = (int)($input['album_id'] ?? 0);
                $isPublic = (bool)($input['is_public'] ?? false);
                $password = $input['password'] ?? null;
                $expiresDays = $input['expires_days'] ?? null;

                if ($albumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid album ID'], 400);
                }

                $expiresAt = null;
                if ($isPublic && $expiresDays !== null && (int)$expiresDays > 0) {
                    $expiresAt = gmdate('Y-m-d H:i:s', time() + 8 * 3600 + (int)$expiresDays * 86400);
                } elseif ($isPublic && !empty($input['expires_at'])) {
                    $expiresAt = (string)$input['expires_at'];
                }

                $result = createOrUpdateShareLink($albumId, $userId, $isPublic, $password, $expiresAt);
                if (!$result['success']) {
                    respond($result, 400);
                }
                $result['code'] = 200;
                respond($result, 200);

            case 'disable':
                $albumId = (int)($input['album_id'] ?? 0);
                if ($albumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid album ID'], 400);
                }
                $result = disableShareLink($albumId, $userId);
                if (!$result['success']) {
                    respond($result, 400);
                }
                $result['code'] = 200;
                respond($result, 200);

            case 'info':
                $albumId = (int)($input['album_id'] ?? 0);
                if ($albumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid album ID'], 400);
                }
                $result = getAlbumShareInfo($albumId, $userId);
                if (!$result['success']) {
                    respond($result, 400);
                }
                $result['code'] = 200;
                respond($result, 200);

            case 'copy':
                $albumId = (int)($input['album_id'] ?? 0);
                $targetAlbumId = (int)($input['target_album_id'] ?? 0);

                if ($albumId <= 0 || $targetAlbumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid album ID'], 400);
                }

                $srcAlbum = getAlbum($albumId);
                if (!$srcAlbum || !isAlbumShareValid($srcAlbum)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Source album is not shared'], 403);
                }
                if (!empty($srcAlbum['password']) && empty($verifiedTokens[$srcAlbum['share_token'] ?? ''])) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Password verification required'], 403);
                }

                $result = copyAlbumToUser($albumId, $userId, $targetAlbumId);
                if (!$result['success']) {
                    respond($result, 400);
                }
                $result['code'] = 200;
                respond($result, 200);

            case 'copy_image':
                $imageId = (int)($input['image_id'] ?? 0);
                $targetAlbumId = (int)($input['target_album_id'] ?? 0);

                if ($imageId <= 0 || $targetAlbumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid parameters'], 400);
                }

                if (!getAlbum($targetAlbumId, $userId)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Target album not found or unauthorized'], 403);
                }

                $db = getDatabase();
                $fetchStmt = $db->prepare('SELECT * FROM images WHERE id = :id AND is_deleted = 0');
                $fetchStmt->bindValue(':id', $imageId, SQLITE3_INTEGER);
                $originalImage = $fetchStmt->execute()->fetchArray(SQLITE3_ASSOC);

                if (!$originalImage) {
                    respond(['result' => 'error', 'code' => 404, 'error' => 'Image not found'], 404);
                }

                $albumCache = [];
                if (!_canCopySharedItem($originalImage, $userId, $verifiedTokens, $albumCache)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Permission denied'], 403);
                }

                $extension = getFileExtension($originalImage['filename']);
                $newFilename = generateFilename($extension ?: 'jpg');

                $insertStmt = $db->prepare('
                    INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
                    VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, :created_at)
                ');
                $insertStmt->bindValue(':filename', $newFilename, SQLITE3_TEXT);
                $insertStmt->bindValue(':original_name', $originalImage['original_name'], SQLITE3_TEXT);
                $insertStmt->bindValue(':file_path', $originalImage['file_path'], SQLITE3_TEXT);
                $insertStmt->bindValue(':file_size', (int)$originalImage['file_size'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':file_type', $originalImage['file_type'], SQLITE3_TEXT);
                $insertStmt->bindValue(':width', (int)$originalImage['width'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':height', (int)$originalImage['height'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':md5', $originalImage['md5'], SQLITE3_TEXT);
                $insertStmt->bindValue(':sha256', $originalImage['sha256'], SQLITE3_TEXT);
                $insertStmt->bindValue(':upload_ip', $originalImage['upload_ip'], SQLITE3_TEXT);
                $insertStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $insertStmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
                $insertStmt->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
                $insertStmt->bindValue(':created_at', getBeijingTime(), SQLITE3_TEXT);
                $insertStmt->execute();

                if ($db->changes() > 0) {
                    updateAlbumCounts($userId);
                    cacheBumpVersion('images');
                    cacheBumpVersion('stats');
                    respond(['result' => 'success', 'code' => 200]);
                }
                respond(['result' => 'error', 'code' => 400, 'error' => 'Failed to copy image'], 400);

            case 'copy_images_batch':
                $imageIds = is_array($input['image_ids'] ?? null) ? $input['image_ids'] : [];
                $targetAlbumId = (int)($input['target_album_id'] ?? 0);

                if (empty($imageIds) || $targetAlbumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid parameters'], 400);
                }

                if (!getAlbum($targetAlbumId, $userId)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Target album not found or unauthorized'], 403);
                }

                $db = getDatabase();
                $albumCache = [];
                $copied = 0;
                $errors = [];
                $now = getBeijingTime();

                $db->exec('BEGIN IMMEDIATE');
                try {
                    $fetchStmt = $db->prepare('SELECT * FROM images WHERE id = :id AND is_deleted = 0');
                    $insertStmt = $db->prepare('
                        INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
                        VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, :created_at)
                    ');
                    foreach ($imageIds as $imgId) {
                        $fetchStmt->reset();
                        $fetchStmt->bindValue(':id', (int)$imgId, SQLITE3_INTEGER);
                        $originalImage = $fetchStmt->execute()->fetchArray(SQLITE3_ASSOC);
                        if (!$originalImage || !_canCopySharedItem($originalImage, $userId, $verifiedTokens, $albumCache)) {
                            continue;
                        }

                        $extension = getFileExtension($originalImage['filename']);
                        $newFilename = generateFilename($extension ?: 'jpg');

                        $insertStmt->reset();
                        $insertStmt->bindValue(':filename', $newFilename, SQLITE3_TEXT);
                        $insertStmt->bindValue(':original_name', $originalImage['original_name'], SQLITE3_TEXT);
                        $insertStmt->bindValue(':file_path', $originalImage['file_path'], SQLITE3_TEXT);
                        $insertStmt->bindValue(':file_size', (int)$originalImage['file_size'], SQLITE3_INTEGER);
                        $insertStmt->bindValue(':file_type', $originalImage['file_type'], SQLITE3_TEXT);
                        $insertStmt->bindValue(':width', (int)$originalImage['width'], SQLITE3_INTEGER);
                        $insertStmt->bindValue(':height', (int)$originalImage['height'], SQLITE3_INTEGER);
                        $insertStmt->bindValue(':md5', $originalImage['md5'], SQLITE3_TEXT);
                        $insertStmt->bindValue(':sha256', $originalImage['sha256'], SQLITE3_TEXT);
                        $insertStmt->bindValue(':upload_ip', $originalImage['upload_ip'], SQLITE3_TEXT);
                        $insertStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                        $insertStmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
                        $insertStmt->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
                        $insertStmt->bindValue(':created_at', $now, SQLITE3_TEXT);
                        $insertStmt->execute();
                        $copied += $db->changes();
                    }

                    $db->exec('COMMIT');
                    updateAlbumCounts($userId);
                    cacheBumpVersion('images');
                    cacheBumpVersion('stats');

                    respond(['result' => 'success', 'code' => 200, 'copied_images' => $copied, 'errors' => $errors]);
                } catch (Throwable $e) {
                    @$db->exec('ROLLBACK');
                    respond(['result' => 'error', 'code' => 500, 'error' => 'Copy failed'], 500);
                }

            case 'copy_video':
                $videoId = (int)($input['video_id'] ?? 0);
                $targetAlbumId = (int)($input['target_album_id'] ?? 0);

                if ($videoId <= 0 || $targetAlbumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid parameters'], 400);
                }

                if (!getAlbum($targetAlbumId, $userId)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Target album not found or unauthorized'], 403);
                }

                $db = getDatabase();
                $fetchStmt = $db->prepare('SELECT * FROM videos WHERE id = :id AND is_deleted = 0');
                $fetchStmt->bindValue(':id', $videoId, SQLITE3_INTEGER);
                $originalVideo = $fetchStmt->execute()->fetchArray(SQLITE3_ASSOC);

                if (!$originalVideo) {
                    respond(['result' => 'error', 'code' => 404, 'error' => 'Video not found'], 404);
                }

                $albumCache = [];
                if (!_canCopySharedItem($originalVideo, $userId, $verifiedTokens, $albumCache)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Permission denied'], 403);
                }

                $extension = getFileExtension($originalVideo['filename']);
                $newFilename = generateFilename($extension ?: 'mp4');

                $insertStmt = $db->prepare('
                    INSERT INTO videos (filename, original_name, file_path, file_size, file_type, duration, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
                    VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :duration, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, :created_at)
                ');
                $insertStmt->bindValue(':filename', $newFilename, SQLITE3_TEXT);
                $insertStmt->bindValue(':original_name', $originalVideo['original_name'], SQLITE3_TEXT);
                $insertStmt->bindValue(':file_path', $originalVideo['file_path'], SQLITE3_TEXT);
                $insertStmt->bindValue(':file_size', (int)$originalVideo['file_size'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':file_type', $originalVideo['file_type'], SQLITE3_TEXT);
                $insertStmt->bindValue(':duration', (float)$originalVideo['duration'], SQLITE3_FLOAT);
                $insertStmt->bindValue(':width', (int)$originalVideo['width'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':height', (int)$originalVideo['height'], SQLITE3_INTEGER);
                $insertStmt->bindValue(':md5', $originalVideo['md5'], SQLITE3_TEXT);
                $insertStmt->bindValue(':sha256', $originalVideo['sha256'], SQLITE3_TEXT);
                $insertStmt->bindValue(':upload_ip', $originalVideo['upload_ip'], SQLITE3_TEXT);
                $insertStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                $insertStmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
                $insertStmt->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
                $insertStmt->bindValue(':created_at', getBeijingTime(), SQLITE3_TEXT);
                $insertStmt->execute();

                if ($db->changes() > 0) {
                    updateAlbumCounts($userId);
                    cacheBumpVersion('videos');
                    cacheBumpVersion('stats');
                    respond(['result' => 'success', 'code' => 200]);
                }
                respond(['result' => 'error', 'code' => 400, 'error' => 'Failed to copy video'], 400);

            case 'copy_items_batch':
                $imageIds = is_array($input['image_ids'] ?? null) ? $input['image_ids'] : [];
                $videoIds = is_array($input['video_ids'] ?? null) ? $input['video_ids'] : [];
                $targetAlbumId = (int)($input['target_album_id'] ?? 0);

                if ((empty($imageIds) && empty($videoIds)) || $targetAlbumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid parameters'], 400);
                }

                if (!getAlbum($targetAlbumId, $userId)) {
                    respond(['result' => 'error', 'code' => 403, 'error' => 'Target album not found or unauthorized'], 403);
                }

                $db = getDatabase();
                $albumCache = [];
                $copiedImages = 0;
                $copiedVideos = 0;
                $errors = [];
                $now = getBeijingTime();

                $db->exec('BEGIN IMMEDIATE');
                try {
                    if (!empty($imageIds)) {
                        $fetchStmt = $db->prepare('SELECT * FROM images WHERE id = :id AND is_deleted = 0');
                        $insertStmt = $db->prepare('
                            INSERT INTO images (filename, original_name, file_path, file_size, file_type, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
                            VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, :created_at)
                        ');
                        foreach ($imageIds as $imgId) {
                            $fetchStmt->reset();
                            $fetchStmt->bindValue(':id', (int)$imgId, SQLITE3_INTEGER);
                            $originalImage = $fetchStmt->execute()->fetchArray(SQLITE3_ASSOC);
                            if (!$originalImage || !_canCopySharedItem($originalImage, $userId, $verifiedTokens, $albumCache)) {
                                continue;
                            }
                            $extension = getFileExtension($originalImage['filename']);
                            $insertStmt->reset();
                            $insertStmt->bindValue(':filename', generateFilename($extension ?: 'jpg'), SQLITE3_TEXT);
                            $insertStmt->bindValue(':original_name', $originalImage['original_name'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':file_path', $originalImage['file_path'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':file_size', (int)$originalImage['file_size'], SQLITE3_INTEGER);
                            $insertStmt->bindValue(':file_type', $originalImage['file_type'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':width', (int)$originalImage['width'], SQLITE3_INTEGER);
                            $insertStmt->bindValue(':height', (int)$originalImage['height'], SQLITE3_INTEGER);
                            $insertStmt->bindValue(':md5', $originalImage['md5'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':sha256', $originalImage['sha256'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':upload_ip', $originalImage['upload_ip'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                            $insertStmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
                            $insertStmt->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
                            $insertStmt->bindValue(':created_at', $now, SQLITE3_TEXT);
                            $insertStmt->execute();
                            $copiedImages += $db->changes();
                        }
                    }

                    if (!empty($videoIds)) {
                        $fetchStmt = $db->prepare('SELECT * FROM videos WHERE id = :id AND is_deleted = 0');
                        $insertStmt = $db->prepare('
                            INSERT INTO videos (filename, original_name, file_path, file_size, file_type, duration, width, height, md5, sha256, upload_ip, user_id, album_id, delete_token, created_at)
                            VALUES (:filename, :original_name, :file_path, :file_size, :file_type, :duration, :width, :height, :md5, :sha256, :upload_ip, :user_id, :album_id, :delete_token, :created_at)
                        ');
                        foreach ($videoIds as $vidId) {
                            $fetchStmt->reset();
                            $fetchStmt->bindValue(':id', (int)$vidId, SQLITE3_INTEGER);
                            $originalVideo = $fetchStmt->execute()->fetchArray(SQLITE3_ASSOC);
                            if (!$originalVideo || !_canCopySharedItem($originalVideo, $userId, $verifiedTokens, $albumCache)) {
                                continue;
                            }
                            $extension = getFileExtension($originalVideo['filename']);
                            $insertStmt->reset();
                            $insertStmt->bindValue(':filename', generateFilename($extension ?: 'mp4'), SQLITE3_TEXT);
                            $insertStmt->bindValue(':original_name', $originalVideo['original_name'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':file_path', $originalVideo['file_path'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':file_size', (int)$originalVideo['file_size'], SQLITE3_INTEGER);
                            $insertStmt->bindValue(':file_type', $originalVideo['file_type'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':duration', (float)$originalVideo['duration'], SQLITE3_FLOAT);
                            $insertStmt->bindValue(':width', (int)$originalVideo['width'], SQLITE3_INTEGER);
                            $insertStmt->bindValue(':height', (int)$originalVideo['height'], SQLITE3_INTEGER);
                            $insertStmt->bindValue(':md5', $originalVideo['md5'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':sha256', $originalVideo['sha256'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':upload_ip', $originalVideo['upload_ip'], SQLITE3_TEXT);
                            $insertStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
                            $insertStmt->bindValue(':album_id', $targetAlbumId, SQLITE3_INTEGER);
                            $insertStmt->bindValue(':delete_token', bin2hex(random_bytes(32)), SQLITE3_TEXT);
                            $insertStmt->bindValue(':created_at', $now, SQLITE3_TEXT);
                            $insertStmt->execute();
                            $copiedVideos += $db->changes();
                        }
                    }

                    $db->exec('COMMIT');
                    updateAlbumCounts($userId);
                    cacheBumpVersion('images');
                    cacheBumpVersion('videos');
                    cacheBumpVersion('stats');

                    respond(['result' => 'success', 'code' => 200, 'copied_images' => $copiedImages, 'copied_videos' => $copiedVideos, 'errors' => $errors]);
                } catch (Throwable $e) {
                    @$db->exec('ROLLBACK');
                    respond(['result' => 'error', 'code' => 500, 'error' => 'Copy failed'], 500);
                }

            default:
                respond(['result' => 'error', 'code' => 400, 'error' => 'Unknown action'], 400);
        }
    }

    respond(['result' => 'error', 'code' => 400, 'error' => 'Action is required'], 400);
}

respond(['result' => 'error', 'code' => 405, 'error' => 'Method not allowed'], 405);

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

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (!isLoggedIn()) {
        releaseSessionLock();
        respond(['result' => 'error', 'code' => 401, 'error' => 'Please login first'], 401);
    }

    $userId = (int)$_SESSION['user_id'];
    releaseSessionLock();
    $albums = getUserAlbums($userId);

    respond([
        'result' => 'success',
        'code' => 200,
        'albums' => $albums
    ]);
}

if ($method === 'POST') {
    requireCsrfOrApiKey(false);
    if (!isLoggedIn()) {
        releaseSessionLock();
        respond(['result' => 'error', 'code' => 401, 'error' => 'Please login first'], 401);
    }

    $userId = (int)$_SESSION['user_id'];
    releaseSessionLock();
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    if (isset($input['action'])) {
        switch ($input['action']) {
            case 'create':
                $name = trim((string)($input['name'] ?? ''));
                if ($name === '') {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Album name is required'], 400);
                }
                $result = createAlbum($name, $userId);
                respond($result, $result['success'] ? 200 : 400);

            case 'rename':
                $albumId = (int)($input['album_id'] ?? 0);
                $newName = trim((string)($input['name'] ?? ''));
                if ($albumId <= 0 || $newName === '') {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid parameters'], 400);
                }
                $result = renameAlbum($albumId, $newName, $userId);
                respond($result, $result['success'] ? 200 : 400);

            case 'delete':
                $albumId = (int)($input['album_id'] ?? 0);
                if ($albumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid album ID'], 400);
                }
                $result = deleteAlbum($albumId, $userId);
                respond($result, $result['success'] ? 200 : 400);

            case 'move':
                $targetAlbumId = (int)($input['target_album_id'] ?? 0);
                $imageIds = is_array($input['image_ids'] ?? null) ? $input['image_ids'] : [];
                $videoIds = is_array($input['video_ids'] ?? null) ? $input['video_ids'] : [];

                if ($targetAlbumId <= 0) {
                    respond(['result' => 'error', 'code' => 400, 'error' => 'Invalid target album'], 400);
                }

                $updated = 0;
                if (!empty($imageIds)) {
                    $imgResult = moveImagesToAlbum($imageIds, $targetAlbumId, $userId);
                    if ($imgResult['success']) {
                        $updated += $imgResult['updated'];
                    }
                }
                if (!empty($videoIds)) {
                    $vidResult = moveVideosToAlbum($videoIds, $targetAlbumId, $userId);
                    if ($vidResult['success']) {
                        $updated += $vidResult['updated'];
                    }
                }

                respond(['result' => 'success', 'code' => 200, 'updated' => $updated]);

            default:
                respond(['result' => 'error', 'code' => 400, 'error' => 'Unknown action'], 400);
        }
    }

    respond(['result' => 'error', 'code' => 400, 'error' => 'Action is required'], 400);
}

respond(['result' => 'error', 'code' => 405, 'error' => 'Method not allowed'], 405);

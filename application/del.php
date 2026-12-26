<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';

header('Content-Type: application/json; charset=utf-8');
sendSecurityHeaders(true);
releaseSessionLock();

$hash = $_GET['hash'] ?? '';
if (!is_string($hash) || $hash === '') {
    http_response_code(400);
    echo json_encode(['result' => 'error', 'code' => 400, 'error' => 'Hash is required']);
    exit;
}

$token = base64_decode($hash, true);
if ($token === false || strlen($token) < 32) {
    http_response_code(400);
    echo json_encode(['result' => 'error', 'code' => 400, 'error' => 'Invalid hash']);
    exit;
}

$db = getDatabase();

$stmt = $db->prepare('SELECT id FROM images WHERE delete_token = :token AND is_deleted = 0 LIMIT 1');
$stmt->bindValue(':token', $token, SQLITE3_TEXT);
$file = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

$isVideo = false;
if (!$file) {
    $stmt = $db->prepare('SELECT id FROM videos WHERE delete_token = :token AND is_deleted = 0 LIMIT 1');
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $file = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    $isVideo = true;
}

if (!$file) {
    http_response_code(404);
    echo json_encode(['result' => 'error', 'code' => 404, 'error' => 'File not found or already deleted']);
    exit;
}

$ok = $isVideo ? deleteVideo((int)$file['id']) : deleteImage((int)$file['id']);
if (!$ok) {
    http_response_code(500);
    echo json_encode(['result' => 'error', 'code' => 500, 'error' => 'Failed to delete file']);
    exit;
}

echo json_encode(['result' => 'success', 'code' => 200, 'message' => 'File deleted successfully']);

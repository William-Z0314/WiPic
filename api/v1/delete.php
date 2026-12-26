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

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST or DELETE']);
    exit;
}

ensureSession();
requireCsrfOrApiKey(false);

$loggedIn = isLoggedIn();
$currentUser = $loggedIn ? getCurrentUser() : null;
$isAdmin = isAdminLoggedIn();
releaseSessionLock();

if (!$loggedIn && !$isAdmin) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Login required']);
    exit;
}

$raw = file_get_contents('php://input');
$json = ($raw && strpos(ltrim($raw), '{') === 0) ? json_decode($raw, true) : null;
if (!is_array($json)) {
    $json = [];
}

$id = $_GET['id'] ?? $_POST['id'] ?? ($json['id'] ?? null);
$type = $_GET['type'] ?? $_POST['type'] ?? ($json['type'] ?? 'image');

if (empty($id)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'ID is required']);
    exit;
}

$id = (int)$id;

if ($type === 'video') {
    $item = getVideoById($id);
    if (!$item) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Video not found']);
        exit;
    }
} else {
    $item = getImageById($id);
    if (!$item) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Image not found']);
        exit;
    }
}

if (!$isAdmin && (int)$item['user_id'] !== (int)($currentUser['id'] ?? 0)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Permission denied']);
    exit;
}

if ($type === 'video') {
    if (deleteVideo($id)) {
        echo json_encode(['success' => true, 'message' => 'Video deleted successfully']);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to delete video']);
    }
} else {
    if (deleteImage($id)) {
        echo json_encode(['success' => true, 'message' => 'Image deleted successfully']);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to delete image']);
    }
}

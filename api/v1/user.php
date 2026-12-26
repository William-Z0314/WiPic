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

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = (string)($_GET['action'] ?? 'me');
    if ($action !== 'me' && $action !== 'quota') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        exit;
    }

    $userId = 0;
    $token = $_GET['token'] ?? $_SERVER['HTTP_X_API_KEY'] ?? null;
    if ($token !== null && $token !== '') {
        $keyData = verifyApiKey((string)$token);
        if (!$keyData || isset($keyData['error'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => $keyData['error'] ?? 'Invalid API key']);
            exit;
        }
        $userId = (int)($keyData['user_id'] ?? 0);
    } elseif (isLoggedIn()) {
        $u = getCurrentUser();
        $userId = (int)($u['id'] ?? 0);
        releaseSessionLock();
    }

    $group = getUserEffectiveGroup($userId);
    $storageUsed = $userId > 0 ? getUserStorageUsed($userId) : 0;
    $storageLimit = (int)($group['storage_size'] ?? 0);
    $userRow = $userId > 0 ? getUserById($userId) : null;

    echo json_encode([
        'success' => true,
        'user' => $userRow ? [
            'id' => (int)$userRow['id'],
            'username' => $userRow['username'],
            'role' => $userRow['role'],
            'group_id' => (int)($userRow['group_id'] ?? 0),
        ] : null,
        'group' => [
            'id' => (int)($group['id'] ?? 0),
            'name' => (string)($group['name'] ?? 'guest'),
            'display_name' => (string)($group['display_name'] ?? 'Guest'),
            'storage_size' => $storageLimit,
            'max_file_size' => (int)($group['max_file_size'] ?? 0),
            'max_video_size' => (int)($group['max_video_size'] ?? 0),
            'allow_video_upload' => !empty($group['allow_video_upload']),
            'max_upload_count' => (int)($group['max_upload_count'] ?? 0),
            'daily_api_limit' => (int)($group['daily_api_limit'] ?? 0),
        ],
        'storage' => [
            'used' => $storageUsed,
            'limit' => $storageLimit,
            'remaining' => $storageLimit > 0 ? max(0, $storageLimit - $storageUsed) : null,
            'used_formatted' => formatFileSize($storageUsed),
            'limit_formatted' => $storageLimit > 0 ? formatFileSize($storageLimit) : '不限',
        ],
        'client_ip' => getClientIP(),
    ]);
    exit;
}

ensureSession();
requireCsrfOrApiKey(false);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isLoggedIn()) {
        releaseSessionLock();
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Login required']);
        exit;
    }

    $currentUser = getCurrentUser();
    $userId = (int)$currentUser['id'];
    releaseSessionLock();

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }
    $action = $_POST['action'] ?? $_GET['action'] ?? ($input['action'] ?? '');

    if ($action === 'change_password') {
        $newPassword = (string)($_POST['new_password'] ?? ($input['new_password'] ?? ''));
        $status = getPasswordChangeStatus($userId);

        if (!empty($status['password_change_required'])) {
            $result = changePasswordWithReason($userId, $newPassword);
        } else {
            $currentPassword = (string)($_POST['current_password'] ?? ($input['current_password'] ?? ''));
            $result = changeUserPassword($userId, $currentPassword, $newPassword);
        }
        echo json_encode($result);
        exit;
    }

    if ($action === 'get_password_change_status') {
        $result = getPasswordChangeStatus($userId);
        echo json_encode($result);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed']);

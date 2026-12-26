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
requireCsrfOrApiKey(false);

if (!isLoggedIn()) {
    releaseSessionLock();
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Login required']);
    exit;
}

$currentUser = getCurrentUser();
$userId = (int)$currentUser['id'];
releaseSessionLock();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }
    $action = $_POST['action'] ?? $_GET['action'] ?? ($input['action'] ?? '');

    if ($action === 'change_password') {
        $currentPassword = $_POST['current_password'] ?? ($input['current_password'] ?? '');
        $newPassword = $_POST['new_password'] ?? ($input['new_password'] ?? '');

        $result = changeUserPassword($userId, (string)$currentPassword, (string)$newPassword);
        echo json_encode($result);
        exit;
    }

    if ($action === 'get_user_files') {
        $page = max(1, (int)($_GET['page'] ?? ($input['page'] ?? 1)));
        $perPage = min(50, max(10, (int)($_GET['per_page'] ?? ($input['per_page'] ?? 20))));
        $search = trim((string)($_GET['search'] ?? ($input['search'] ?? '')));
        $dateFrom = (string)($_GET['date_from'] ?? ($input['date_from'] ?? ''));
        $dateTo = (string)($_GET['date_to'] ?? ($input['date_to'] ?? ''));
        $offset = ($page - 1) * $perPage;

        $db = getDatabase();
        $where = 'is_deleted = 0 AND user_id = :user_id';
        $params = [':user_id' => $userId];
        if ($search !== '') {
            $where .= ' AND (original_name LIKE :search OR filename LIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($dateFrom !== '') {
            $where .= ' AND created_at >= :date_from';
            $params[':date_from'] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '') {
            $where .= ' AND created_at <= :date_to';
            $params[':date_to'] = $dateTo . ' 23:59:59';
        }

        $cntSql = "SELECT (SELECT COUNT(*) FROM images WHERE {$where}) + (SELECT COUNT(*) FROM videos WHERE {$where}) AS total";
        $cntStmt = $db->prepare($cntSql);
        foreach ($params as $k => $v) {
            $cntStmt->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $total = (int)($cntStmt->execute()->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);

        $sql = "
            SELECT id, filename, original_name, file_path, file_size, width, height, views, album_id, created_at, 'image' AS file_type
            FROM images WHERE {$where}
            UNION ALL
            SELECT id, filename, original_name, file_path, file_size, width, height, views, album_id, created_at, 'video' AS file_type
            FROM videos WHERE {$where}
            ORDER BY created_at DESC
            LIMIT :limit OFFSET :offset
        ";
        $stmt = $db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
        $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
        $res = $stmt->execute();

        $merged = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $merged[] = $row;
        }

        echo json_encode([
            'success' => true,
            'data' => $merged,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int)ceil($total / $perPage)
            ]
        ]);
        exit;
    }

    $name = trim((string)($_POST['name'] ?? ($input['name'] ?? '')));
    if ($name === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Name is required']);
        exit;
    }

    $result = createApiKey($name, $userId);
    echo json_encode($result);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $id = $_GET['id'] ?? $_POST['id'] ?? null;
    if (empty($id)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'ID is required']);
        exit;
    }

    $id = (int)$id;
    if (deleteApiKey($id, $userId)) {
        echo json_encode(['success' => true, 'message' => 'API key deleted successfully']);
    } else {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Failed to delete API key or unauthorized']);
    }
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed']);

<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
sendSecurityHeaders(true);

ensureSession();

if (!isAdminLoggedIn()) {
    releaseSessionLock();
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

// Read-only actions allow GET and immediately release session lock
$readOnlyActions = [
    'get_user_groups', 'get_user_group', 'get_files', 'get_api_usage',
    'get_activity_logs', 'get_api_request_logs',
];

$isReadOnly = in_array($action, $readOnlyActions, true);

if (!$isReadOnly) {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== 'POST' && $method !== 'DELETE') {
        releaseSessionLock();
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST or DELETE']);
        exit;
    }
    requireCsrfOrApiKey(false);
}

releaseSessionLock();

// Helper: parse JSON body safely once
$rawBody = file_get_contents('php://input');
$jsonBody = ($rawBody && strpos(ltrim($rawBody), '{') === 0) ? json_decode($rawBody, true) : null;
if (!is_array($jsonBody)) {
    $jsonBody = [];
}

switch ($action) {
    case 'create_invite':
        $validityDays = (int)($_POST['validity_days'] ?? ($jsonBody['validity_days'] ?? 365));
        $result = createInvitation(0, max(1, $validityDays));
        cacheBumpVersion('stats');
        echo json_encode($result);
        break;

    case 'delete_invite':
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? ($jsonBody['id'] ?? 0));
        if ($id > 0) {
            deleteInvitation($id);
            cacheBumpVersion('stats');
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'create_admin_api_key':
        $name = trim((string)($_POST['name'] ?? ($jsonBody['name'] ?? '')));
        $dailyLimit = (int)($_POST['daily_limit'] ?? ($jsonBody['daily_limit'] ?? 1000));
        $rawPerms = $_POST['api_permissions'] ?? ($jsonBody['api_permissions'] ?? ($jsonBody['permissions'] ?? []));
        $permissions = is_array($rawPerms) ? $rawPerms : ($rawPerms !== '' ? [$rawPerms] : []);
        $jsonMaxRepos = (int)($_POST['json_max_repos'] ?? ($jsonBody['json_max_repos'] ?? 0));
        $jsonMaxVersions = (int)($_POST['json_max_versions'] ?? ($jsonBody['json_max_versions'] ?? 0));
        if ($name === '') {
            echo json_encode(['success' => false, 'error' => 'Name is required']);
        } else {
            $result = createAdminApiKey($name, 0, $dailyLimit, $permissions, $jsonMaxRepos, $jsonMaxVersions);
            cacheBumpVersion('stats');
            echo json_encode($result);
        }
        break;

    case 'delete_api_key':
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? ($jsonBody['id'] ?? 0));
        if ($id > 0) {
            deleteAdminApiKey($id);
            cacheBumpVersion('stats');
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'update_api_key_permissions':
        $id = (int)($jsonBody['id'] ?? $_POST['id'] ?? 0);
        $permissions = is_array($jsonBody['permissions'] ?? null) ? $jsonBody['permissions'] : [];
        $jsonMaxRepos = (int)($jsonBody['json_max_repos'] ?? 0);
        $jsonMaxVersions = (int)($jsonBody['json_max_versions'] ?? 0);
        $dailyLimit = (int)($jsonBody['daily_limit'] ?? 1000);

        if ($id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
            break;
        }

        $db = getDatabase();
        $permissionsStr = implode(',', array_filter(array_map('trim', $permissions)));
        $stmt = $db->prepare('UPDATE api_keys SET permissions = :permissions, json_max_repos = :json_max_repos, json_max_versions = :json_max_versions, daily_limit = :daily_limit WHERE id = :id');
        $stmt->bindValue(':permissions', $permissionsStr, SQLITE3_TEXT);
        $stmt->bindValue(':json_max_repos', $jsonMaxRepos, SQLITE3_INTEGER);
        $stmt->bindValue(':json_max_versions', $jsonMaxVersions, SQLITE3_INTEGER);
        $stmt->bindValue(':daily_limit', $dailyLimit, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $result = $stmt->execute();

        echo json_encode(['success' => $result !== false]);
        break;

    case 'toggle_api_key':
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? ($jsonBody['id'] ?? 0));
        if ($id > 0) {
            $db = getDatabase();
            $stmt = $db->prepare('UPDATE api_keys SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = :id');
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->execute();
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'update_user':
        $data = $jsonBody;
        if (isset($data['user_id'])) {
            $id = (int)$data['user_id'];
            unset($data['user_id']);
            $targetUser = getUserById($id);
            if (!$targetUser) {
                echo json_encode(['success' => false, 'error' => 'User not found']);
                break;
            }
            if (strtolower((string)$targetUser['username']) === 'admin') {
                if (isset($data['role']) && $data['role'] !== 'admin') {
                    echo json_encode(['success' => false, 'error' => '不能降级主管理员账号角色']);
                    break;
                }
                if (isset($data['is_active']) && (int)$data['is_active'] !== 1) {
                    echo json_encode(['success' => false, 'error' => '不能禁用主管理员账号']);
                    break;
                }
                $data['role'] = 'admin';
                $data['is_active'] = 1;
            }
            $ok = updateUser($id, $data);
            echo json_encode(['success' => $ok]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid data']);
        }
        break;

    case 'delete_user':
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? ($jsonBody['id'] ?? 0));
        if ($id > 0) {
            $targetUser = getUserById($id);
            if (!$targetUser) {
                echo json_encode(['success' => false, 'error' => 'User not found']);
                break;
            }
            if (strtolower((string)$targetUser['username']) === 'admin') {
                echo json_encode(['success' => false, 'error' => '不能删除主管理员账号']);
                break;
            }
            $ok = deleteUser($id);
            echo json_encode(['success' => $ok, 'error' => $ok ? null : 'Failed to delete user']);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'reset_user_password':
        $userId = (int)($jsonBody['user_id'] ?? $_POST['user_id'] ?? 0);
        $newPassword = (string)($jsonBody['new_password'] ?? $_POST['new_password'] ?? '');
        if ($userId > 0) {
            $result = resetUserPassword($userId, $newPassword);
            echo json_encode($result);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid user ID']);
        }
        break;

    case 'set_password_change_required':
        $userId = (int)($jsonBody['user_id'] ?? $_POST['user_id'] ?? 0);
        $required = (bool)($jsonBody['required'] ?? false);
        $reason = (string)($jsonBody['reason'] ?? '');
        if ($userId > 0) {
            $result = setPasswordChangeRequired($userId, $required, $reason);
            echo json_encode($result);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid user ID']);
        }
        break;

    case 'save_settings':
        $allowedConfigKeys = [
            'site_name', 'site_url', 'max_file_size', 'allowed_types', 'upload_path',
            'enable_stats', 'enable_api', 'watermark_enabled', 'watermark_text',
            'watermark_image_url', 'watermark_font_size', 'watermark_opacity', 'watermark_position',
            'enable_compression', 'compression_quality', 'image_quality', 'convert_format',
            'auto_delete_days', 'require_invite', 'default_user_quota', 'enable_registration',
            'enable_guest_upload', 'login_required_upload', 'daily_upload_limit', 'upload_rate_limit_per_min',
            'min_image_width', 'min_image_height', 'max_image_width', 'max_image_height',
            'enable_ip_blacklist', 'ip_blacklist', 'enable_ip_whitelist', 'ip_whitelist',
            'enable_video_upload', 'allowed_video_types', 'max_video_size', 'video_thumbnail_enabled',
            'trusted_proxies', 'cors_allowed_origins', 'cors_allow_any_origin',
            'site_description', 'site_keywords', 'icp_number', 'footer_text', 'announcement'
        ];
        $saved = 0;
        foreach ($jsonBody as $key => $value) {
            if (is_string($key) && in_array($key, $allowedConfigKeys, true)) {
                setConfig($key, $value);
                $saved++;
            }
        }
        echo json_encode(['success' => true, 'saved' => $saved]);
        break;

    case 'change_password':
        $password = (string)($jsonBody['password'] ?? $_POST['password'] ?? '');
        $pwErrors = validatePasswordStrength($password);
        if (empty($pwErrors)) {
            changeAdminPassword($password);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => implode('; ', $pwErrors)]);
        }
        break;

    case 'get_user_groups':
        echo json_encode(['success' => true, 'groups' => getUserGroups()]);
        break;

    case 'get_user_group':
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $group = getUserGroupById($id);
        if ($group) {
            echo json_encode(['success' => true, 'group' => $group]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Group not found']);
        }
        break;

    case 'save_user_group':
        $data = $jsonBody;
        $id = isset($data['group_id']) ? (int)$data['group_id'] : 0;
        unset($data['group_id']);
        if ($id > 0) {
            $result = updateUserGroup($id, $data);
            echo json_encode(['success' => $result]);
        } else {
            $result = createUserGroup($data);
            echo json_encode(['success' => $result === true || !empty($result['success']), 'error' => $result['error'] ?? null]);
        }
        break;

    case 'get_files':
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 20)));
        $type = $_GET['type'] ?? 'all';
        $userId = (isset($_GET['user_id']) && $_GET['user_id'] !== '') ? (int)$_GET['user_id'] : null;
        $search = trim((string)($_GET['search'] ?? ''));
        $dateFrom = (string)($_GET['date_from'] ?? '');
        $dateTo = (string)($_GET['date_to'] ?? '');
        $offset = ($page - 1) * $perPage;

        $db = getDatabase();
        $where = 'is_deleted = 0';
        $params = [];
        if ($userId !== null && $userId > 0) {
            $where .= ' AND user_id = :user_id';
            $params[':user_id'] = $userId;
        }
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

        if ($type === 'image') {
            $cntSql = "SELECT COUNT(*) AS total FROM images WHERE {$where}";
            $dataSql = "SELECT id, filename, original_name, file_path, file_size, width, height, views, is_public, user_id, album_id, created_at, 'image' AS file_type FROM images WHERE {$where} ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
        } elseif ($type === 'video') {
            $cntSql = "SELECT COUNT(*) AS total FROM videos WHERE {$where}";
            $dataSql = "SELECT id, filename, original_name, file_path, file_size, width, height, views, is_public, user_id, album_id, created_at, 'video' AS file_type FROM videos WHERE {$where} ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
        } else {
            $cntSql = "SELECT (SELECT COUNT(*) FROM images WHERE {$where}) + (SELECT COUNT(*) FROM videos WHERE {$where}) AS total";
            $dataSql = "
                SELECT id, filename, original_name, file_path, file_size, width, height, views, is_public, user_id, album_id, created_at, 'image' AS file_type FROM images WHERE {$where}
                UNION ALL
                SELECT id, filename, original_name, file_path, file_size, width, height, views, is_public, user_id, album_id, created_at, 'video' AS file_type FROM videos WHERE {$where}
                ORDER BY created_at DESC
                LIMIT :limit OFFSET :offset
            ";
        }

        $cntStmt = $db->prepare($cntSql);
        foreach ($params as $k => $v) {
            $cntStmt->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $total = (int)($cntStmt->execute()->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);

        $stmt = $db->prepare($dataSql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $stmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
        $stmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
        $res = $stmt->execute();

        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        echo json_encode([
            'success' => true,
            'data' => $rows,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int)ceil($total / $perPage)
            ]
        ]);
        break;

    case 'delete_file':
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? ($jsonBody['id'] ?? 0));
        $type = (string)($_GET['file_type'] ?? $_POST['file_type'] ?? ($jsonBody['file_type'] ?? 'image'));
        if ($id > 0) {
            if ($type === 'video') {
                deleteVideo($id);
            } else {
                deleteImage($id);
            }
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'batch_delete_files':
        $ids = is_array($jsonBody['ids'] ?? null) ? $jsonBody['ids'] : [];
        $type = (string)($jsonBody['type'] ?? 'image');

        if (empty($ids)) {
            echo json_encode(['success' => false, 'error' => 'No files selected']);
            break;
        }

        $deleted = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                if ($type === 'video') {
                    if (deleteVideo($id)) $deleted++;
                } else {
                    if (deleteImage($id)) $deleted++;
                }
            }
        }

        echo json_encode(['success' => true, 'deleted' => $deleted]);
        break;

    case 'get_api_usage':
        $db = getDatabase();
        $result = $db->query('SELECT ak.id, ak.name, ak.api_key, ak.request_count, ak.last_used_at, ak.is_active, ak.daily_limit, ak.created_at,
                              u.username, u.email
                              FROM api_keys ak
                              LEFT JOIN users u ON ak.user_id = u.id
                              ORDER BY ak.request_count DESC');
        $keys = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $keys[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $keys]);
        break;

    case 'toggle_api_key_status':
        $id = (int)($_GET['id'] ?? $_POST['id'] ?? ($jsonBody['id'] ?? 0));
        $isActiveRaw = $_GET['is_active'] ?? $_POST['is_active'] ?? ($jsonBody['is_active'] ?? null);
        $isActive = ($isActiveRaw !== null && $isActiveRaw !== '') ? (int)$isActiveRaw : null;
        if ($id > 0) {
            $db = getDatabase();
            if ($isActive !== null) {
                $stmt = $db->prepare('UPDATE api_keys SET is_active = :is_active WHERE id = :id');
                $stmt->bindValue(':is_active', $isActive, SQLITE3_INTEGER);
            } else {
                $stmt = $db->prepare('UPDATE api_keys SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = :id');
            }
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->execute();
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'update_api_key_limit':
        $id = (int)($_POST['id'] ?? ($jsonBody['id'] ?? 0));
        $dailyLimit = (int)($_POST['daily_limit'] ?? ($jsonBody['daily_limit'] ?? 1000));
        if ($id > 0) {
            $db = getDatabase();
            $stmt = $db->prepare('UPDATE api_keys SET daily_limit = :daily_limit WHERE id = :id');
            $stmt->bindValue(':daily_limit', $dailyLimit, SQLITE3_INTEGER);
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->execute();
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
        }
        break;

    case 'get_activity_logs':
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 20)));
        $filters = [];
        if (!empty($_GET['action_type'])) $filters['action_type'] = $_GET['action_type'];
        if (!empty($_GET['search'])) $filters['search'] = $_GET['search'];
        if (!empty($_GET['date_from'])) $filters['date_from'] = $_GET['date_from'];
        if (!empty($_GET['date_to'])) $filters['date_to'] = $_GET['date_to'];
        echo json_encode(getActivityLogs($page, $perPage, $filters));
        break;

    case 'get_api_request_logs':
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 20)));
        $filters = [];
        if (!empty($_GET['api_endpoint'])) $filters['api_endpoint'] = $_GET['api_endpoint'];
        if (!empty($_GET['http_method'])) $filters['http_method'] = $_GET['http_method'];
        if (!empty($_GET['ip'])) $filters['ip'] = $_GET['ip'];
        if (!empty($_GET['response_code'])) $filters['response_code'] = (int)$_GET['response_code'];
        if (!empty($_GET['date_from'])) $filters['date_from'] = $_GET['date_from'];
        if (!empty($_GET['date_to'])) $filters['date_to'] = $_GET['date_to'];
        echo json_encode(getApiRequestLogs($page, $perPage, $filters));
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        break;
}

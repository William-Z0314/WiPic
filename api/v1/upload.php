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

$startTime = microtime(true);
$requestIp = getClientIP();
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
$requestHeaders = json_encode([
    'Content-Type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'X-API-Key' => isset($_SERVER['HTTP_X_API_KEY']) ? '***' : '',
    'User-Agent' => substr($userAgent, 0, 200)
]);

$token = $_POST['token'] ?? $_SERVER['HTTP_X_API_KEY'] ?? null;
$userId = null;
$apiKeyId = 0;
$apiKeyName = '';
$keyData = null;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    $response = ['result' => 'error', 'code' => 405, 'error' => 'Method not allowed'];
    echo json_encode($response);
    logApiRequest([
        'api_endpoint' => '/api/v1/upload.php',
        'http_method' => $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN',
        'request_ip' => $requestIp,
        'user_agent' => $userAgent,
        'request_headers' => $requestHeaders,
        'request_body' => '',
        'request_params' => json_encode(['token' => $token ? '***' : '']),
        'response_code' => 405,
        'response_body' => json_encode($response),
        'response_time' => round((microtime(true) - $startTime) * 1000, 2),
        'user_id' => 0,
        'api_key_id' => 0,
        'api_key_name' => ''
    ]);
    exit;
}

// Stateless API key authentication (no session start, no session pollution)
$isAdminSession = false;
if ($token !== null && $token !== '') {
    if (!getConfig('enable_api', true)) {
        http_response_code(403);
        $response = ['result' => 'error', 'code' => 403, 'error' => 'API upload is disabled'];
        echo json_encode($response);
        exit;
    }

    $keyData = verifyApiKey((string)$token);
    if (is_array($keyData) && isset($keyData['error'])) {
        $errCode = (stripos($keyData['error'], 'limit exceeded') !== false) ? 429 : 403;
        http_response_code($errCode);
        if ($errCode === 429) {
            header('Retry-After: 3600');
        }
        $response = ['result' => 'error', 'code' => $errCode, 'error' => $keyData['error']];
        echo json_encode($response);
        logApiRequest([
            'api_endpoint' => '/api/v1/upload.php',
            'http_method' => 'POST',
            'request_ip' => $requestIp,
            'user_agent' => $userAgent,
            'request_headers' => $requestHeaders,
            'request_body' => '',
            'request_params' => json_encode(['token' => '***']),
            'response_code' => $errCode,
            'response_body' => json_encode($response),
            'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            'user_id' => 0,
            'api_key_id' => 0,
            'api_key_name' => ''
        ]);
        exit;
    }
    if ($keyData === null) {
        http_response_code(401);
        $response = ['result' => 'error', 'code' => 401, 'error' => 'Invalid API key'];
        echo json_encode($response);
        logApiRequest([
            'api_endpoint' => '/api/v1/upload.php',
            'http_method' => 'POST',
            'request_ip' => $requestIp,
            'user_agent' => $userAgent,
            'request_headers' => $requestHeaders,
            'request_body' => '',
            'request_params' => json_encode(['token' => '***']),
            'response_code' => 401,
            'response_body' => json_encode($response),
            'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            'user_id' => 0,
            'api_key_id' => 0,
            'api_key_name' => ''
        ]);
        exit;
    }

    // Check scoped permissions (empty permissions = unrestricted user key)
    $permissions = array_values(array_filter(array_map('trim', explode(',', (string)($keyData['permissions'] ?? '')))));
    if (!empty($permissions) && !in_array('upload', $permissions, true)) {
        http_response_code(403);
        $response = ['result' => 'error', 'code' => 403, 'error' => 'This token does not have upload permission'];
        echo json_encode($response);
        exit;
    }

    $userId = (int)($keyData['user_id'] ?? 0);
    $apiKeyId = (int)($keyData['id'] ?? 0);
    $apiKeyName = (string)($keyData['name'] ?? '');

    // Enforce per-minute API key rate limit
    $keyRateLimit = isset($keyData['rate_limit']) ? (int)$keyData['rate_limit'] : 60;
    $rl = checkRateLimit($apiKeyId, $keyRateLimit);
    if ($rl['limit'] > 0) {
        header('X-RateLimit-Limit: ' . $rl['limit']);
        header('X-RateLimit-Remaining: ' . max(0, $rl['remaining'] - 1));
    }
    if (!$rl['allowed']) {
        http_response_code(429);
        header('Retry-After: 60');
        $response = ['result' => 'error', 'code' => 429, 'error' => 'API rate limit exceeded. Limit: ' . $rl['limit'] . '/min'];
        echo json_encode($response);
        logApiRequest([
            'api_endpoint' => '/api/v1/upload.php',
            'http_method' => 'POST',
            'request_ip' => $requestIp,
            'user_agent' => $userAgent,
            'request_headers' => $requestHeaders,
            'request_body' => '',
            'request_params' => json_encode(['token' => '***']),
            'response_code' => 429,
            'response_body' => json_encode($response),
            'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            'user_id' => $userId,
            'api_key_id' => $apiKeyId,
            'api_key_name' => $apiKeyName
        ]);
        exit;
    }
    incrementRateLimit($apiKeyId);
} else {
    // Browser/session upload: enforce CSRF, auto-hydrate legacy admin session, and release session lock
    ensureSession();
    requireCsrfOrApiKey(false);
    _hydrateAdminSessionUser();
    $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
    $isAdminSession = !empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;
    releaseSessionLock();

    if ($userId <= 0 && !$isAdminSession && !getConfig('enable_guest_upload', true)) {
        http_response_code(401);
        $response = ['result' => 'error', 'code' => 401, 'error' => 'Login required or invalid token'];
        echo json_encode($response);
        exit;
    }

    // Per-minute upload rate limit for browser/guest uploads (configurable, 0 = unlimited)
    $perMinLimit = (int)getConfig('upload_rate_limit_per_min', $userId > 0 ? 60 : 30);
    if ($perMinLimit > 0 && !$isAdminSession) {
        $rlKey = $userId > 0 ? userRateLimitKey('upload', $userId) : clientRateLimitKey('upload');
        $rl = rateLimitHit($rlKey, $perMinLimit, 60);
        header('X-RateLimit-Limit: ' . $rl['limit']);
        header('X-RateLimit-Remaining: ' . $rl['remaining']);
        if (!$rl['allowed']) {
            http_response_code(429);
            header('Retry-After: ' . $rl['retry_after']);
            $response = ['result' => 'error', 'code' => 429, 'error' => 'Upload rate limit exceeded. Please slow down'];
            echo json_encode($response);
            exit;
        }
    }
}

$file = null;
if (isset($_FILES['image'])) {
    $file = $_FILES['image'];
} elseif (isset($_FILES['file'])) {
    $file = $_FILES['file'];
}

$albumId = isset($_POST['album_id']) ? (int)$_POST['album_id'] : 0;

if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
    http_response_code(400);
    $response = ['result' => 'error', 'code' => 400, 'error' => 'No file uploaded'];
    echo json_encode($response);
    logApiRequest([
        'api_endpoint' => '/api/v1/upload.php',
        'http_method' => 'POST',
        'request_ip' => $requestIp,
        'user_agent' => $userAgent,
        'request_headers' => $requestHeaders,
        'request_body' => '',
        'request_params' => json_encode(['token' => $token ? '***' : '', 'has_file' => false]),
        'response_code' => 400,
        'response_body' => json_encode($response),
        'response_time' => round((microtime(true) - $startTime) * 1000, 2),
        'user_id' => $userId ?? 0,
        'api_key_id' => $apiKeyId,
        'api_key_name' => $apiKeyName
    ]);
    exit;
}

if ($file['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    $response = ['result' => 'error', 'code' => 400, 'error' => 'Upload failed with error code: ' . $file['error']];
    echo json_encode($response);
    logApiRequest([
        'api_endpoint' => '/api/v1/upload.php',
        'http_method' => 'POST',
        'request_ip' => $requestIp,
        'user_agent' => $userAgent,
        'request_headers' => $requestHeaders,
        'request_body' => '',
        'request_params' => json_encode(['token' => $token ? '***' : '', 'file_name' => $file['name'] ?? '', 'file_size' => $file['size'] ?? 0]),
        'response_code' => 400,
        'response_body' => json_encode($response),
        'response_time' => round((microtime(true) - $startTime) * 1000, 2),
        'user_id' => $userId ?? 0,
        'api_key_id' => $apiKeyId,
        'api_key_name' => $apiKeyName
    ]);
    exit;
}

if ($token !== null && $token !== '') {
    incrementApiKeyUsage((string)$token);
}

$result = uploadFile($file, $albumId, (int)$userId);

if ($result['success']) {
    $siteUrl = rtrim((string)getConfig('site_url', 'http://localhost'), '/');

    $response = [
        'result' => 'success',
        'code' => 200,
        'url' => $result['url'],
        'srcName' => htmlspecialchars($result['original_name'] ?? $result['filename'] ?? '', ENT_QUOTES, 'UTF-8')
    ];

    if (isset($result['type']) && $result['type'] === 'video') {
        $response['type'] = 'video';
        if (isset($result['duration'])) {
            $response['duration'] = $result['duration'];
            $response['duration_formatted'] = $result['duration_formatted'] ?? null;
        }
    } else {
        if (isset($result['dimensions'])) {
            $response['width'] = $result['dimensions']['width'] ?? 0;
            $response['height'] = $result['dimensions']['height'] ?? 0;
        }
        $response['thumb'] = $siteUrl . '/application/thumb.php?img=' . urlencode('/' . ($result['file_path'] ?? ''));
    }

    $response['file_size'] = $result['file_size'] ?? 0;

    $deleteToken = $result['delete_token'] ?? '';
    $response['del'] = $siteUrl . '/application/del.php?hash=' . base64_encode($deleteToken);

    echo json_encode($response);

    $responseTime = microtime(true) - $startTime;

    // Flush HTTP response to client before post-upload logging & async thumbnail generation
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        ignore_user_abort(true);
        set_time_limit(60);

        if (!isset($result['type']) || $result['type'] !== 'video') {
            $fullFilePath = dirname(__DIR__, 2) . '/uploads/' . ($result['file_path'] ?? '');
            if (is_file($fullFilePath)) {
                triggerAsyncThumbnail($fullFilePath);
            }
        }
    }

    logApiRequest([
        'api_endpoint' => '/api/v1/upload.php',
        'http_method' => 'POST',
        'request_ip' => $requestIp,
        'user_agent' => $userAgent,
        'request_headers' => $requestHeaders,
        'request_body' => '',
        'request_params' => json_encode(['token' => $token ? '***' : '', 'file_name' => $file['name'] ?? '', 'file_size' => $file['size'] ?? 0]),
        'response_code' => 200,
        'response_body' => json_encode($response),
        'response_time' => round($responseTime * 1000, 2),
        'user_id' => $userId ?? 0,
        'api_key_id' => $apiKeyId,
        'api_key_name' => $apiKeyName
    ]);
} else {
    $code = 400;
    if (stripos($result['error'], 'disabl') !== false || stripos($result['error'], 'not allowed') !== false || stripos($result['error'], 'blocked') !== false || stripos($result['error'], 'whitelist') !== false) {
        $code = 403;
    } elseif (stripos($result['error'], 'size exceeds') !== false || stripos($result['error'], 'storage limit') !== false) {
        $code = 413;
    } elseif (stripos($result['error'], 'daily upload limit') !== false || stripos($result['error'], 'rate limit') !== false) {
        $code = 429;
    }
    http_response_code($code);
    $response = ['result' => 'error', 'code' => $code, 'error' => $result['error']];
    echo json_encode($response);

    logApiRequest([
        'api_endpoint' => '/api/v1/upload.php',
        'http_method' => 'POST',
        'request_ip' => $requestIp,
        'user_agent' => $userAgent,
        'request_headers' => $requestHeaders,
        'request_body' => '',
        'request_params' => json_encode(['token' => $token ? '***' : '', 'file_name' => $file['name'] ?? '', 'file_size' => $file['size'] ?? 0]),
        'response_code' => $code,
        'response_body' => json_encode($response),
        'response_time' => round((microtime(true) - $startTime) * 1000, 2),
        'user_id' => $userId ?? 0,
        'api_key_id' => $apiKeyId,
        'api_key_name' => $apiKeyName
    ]);
}

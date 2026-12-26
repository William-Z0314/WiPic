<?php
/**
 * 集中式安全模块
 * - CSRF Token
 * - 客户端 IP 信任
 * - 限流（APCu 优先 + SQLite 原子 Upsert + 文件降级）
 * - 安全响应头
 * - 会话安全（HttpOnly / SameSite / Secure + releaseSessionLock 消除会话锁竞争）
 * - 文件真实 MIME 识别（支持无 fileinfo 环境的图片+视频 Magic Bytes 检测）
 *
 * 100% PHP 7.4 compatible.
 */

if (!defined('SECURITY_BOOTSTRAPPED')) {
    define('SECURITY_BOOTSTRAPPED', true);
}

require_once __DIR__ . '/database.php';

/* ============================================================
 * 会话安全（必须在 session_start 之前调用）
 * ============================================================ */

function secureSessionConfig(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
}

/**
 * 尽早释放 PHP 文件会话锁，防止同一用户的并发只读请求串行阻塞。
 * 调用后 $_SESSION 仍可读取，但不可再写入。
 */
function releaseSessionLock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function regenerateSession(bool $deleteOld = true): void
{
    secureSessionConfig();
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    session_regenerate_id($deleteOld);
}

function endSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        return;
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']);
    }
    session_destroy();
}

/* ============================================================
 * 安全响应头
 * ============================================================ */

function sendSecurityHeaders(bool $isApi = false): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-DNS-Prefetch-Control: off');
    header('X-Powered-By: Wi-Pic');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

    if (!$isApi) {
        header("Content-Security-Policy: default-src 'self'; "
            . "img-src 'self' data: blob: https:; "
            . "media-src 'self' data: blob: https:; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
            . "font-src 'self' data: https://fonts.gstatic.com; "
            . "script-src 'self' 'unsafe-inline'; "
            . "connect-src 'self'; "
            . "frame-ancestors 'self'; "
            . "base-uri 'self'");
    } else {
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    if ($isHttps) {
        header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
    }
}

/* ============================================================
 * CORS 白名单
 * ============================================================ */

function sendCorsHeaders(?string $allowedOrigin = null): void
{
    if (headers_sent()) {
        return;
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allow = [];

    if ($allowedOrigin) {
        $allow = [$allowedOrigin];
    } else {
        $cfg = getConfig('cors_allowed_origins', '');
        if (!empty($cfg)) {
            $allow = array_filter(array_map('trim', explode(',', (string)$cfg)));
        }
    }

    if (!empty($allow) && in_array($origin, $allow, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    } elseif (!empty($origin) && getConfig('cors_allow_any_origin', false)) {
        header('Access-Control-Allow-Origin: *');
    }

    header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-API-Key, X-CSRF-Token');
    header('Access-Control-Max-Age: 86400');
}

/* ============================================================
 * 客户端 IP（基于可信代理）
 * ============================================================ */

function _normalizeIpAddress(string $ip): string
{
    $ip = trim($ip);
    if (stripos($ip, '::ffff:') === 0) {
        $mapped = substr($ip, 7);
        if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $mapped;
        }
    }
    return $ip;
}

function getTrustedClientIp(): string
{
    $remote = _normalizeIpAddress((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    if (!filter_var($remote, FILTER_VALIDATE_IP)) {
        $remote = '0.0.0.0';
    }

    $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string)getConfig('trusted_proxies', '')))));
    if (empty($trustedProxies)) {
        return $remote;
    }

    if (!_isTrustedIpHelper($remote, $trustedProxies)) {
        return $remote;
    }

    // CDN-specific single-IP headers (only trusted when direct peer is a trusted proxy)
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $cdnHeader) {
        $candidate = _normalizeIpAddress((string)($_SERVER[$cdnHeader] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) && !_isTrustedIpHelper($candidate, $trustedProxies)) {
            return $candidate;
        }
    }

    // Standard X-Forwarded-For: walk right-to-left to pick the rightmost untrusted client IP
    $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff !== '') {
        $parts = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($parts as $rawIp) {
            $ip = _normalizeIpAddress($rawIp);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) && !_isTrustedIpHelper($ip, $trustedProxies)) {
                return $ip;
            }
        }
        $first = _normalizeIpAddress((string)end($parts));
        if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }

    $realIp = _normalizeIpAddress((string)($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP)) {
        return $realIp;
    }

    return $remote;
}

function _isTrustedIpHelper(string $ip, array $trustedProxies): bool
{
    foreach ($trustedProxies as $cidr) {
        if (ipInRange($ip, $cidr)) {
            return true;
        }
    }
    return false;
}

function isTrustedIp(string $ip, ?array $trustedProxies = null): bool
{
    if ($trustedProxies === null) {
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string)getConfig('trusted_proxies', '')))));
    }
    return _isTrustedIpHelper(_normalizeIpAddress($ip), $trustedProxies);
}

function ipInRange(string $ip, string $cidr): bool
{
    $ip = _normalizeIpAddress($ip);
    $cidr = trim($cidr);
    if ($cidr === '') {
        return false;
    }
    if (strpos($cidr, '/') === false) {
        $cidrNorm = _normalizeIpAddress($cidr);
        $ipBin = @inet_pton($ip);
        $cidrBin = @inet_pton($cidrNorm);
        return ($ipBin !== false && $cidrBin !== false) ? ($ipBin === $cidrBin) : ($ip === $cidrNorm);
    }

    list($subnet, $bitsStr) = explode('/', $cidr, 2);
    $subnet = _normalizeIpAddress($subnet);
    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $maxBits = strlen($ipBin) * 8;
    $bits = (int)$bitsStr;
    if ($bits < 0 || $bits > $maxBits) {
        return false;
    }
    if ($bits === 0) {
        return true;
    }

    $fullBytes = intdiv($bits, 8);
    $remBits = $bits % 8;
    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
        return false;
    }
    if ($remBits === 0) {
        return true;
    }
    $mask = (~((1 << (8 - $remBits)) - 1)) & 0xFF;
    return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
}

/* ============================================================
 * CSRF Token
 * ============================================================ */

function ensureCsrfSession(): void
{
    secureSessionConfig();
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function getCsrfToken(): string
{
    ensureCsrfSession();
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken(?string $token): bool
{
    ensureCsrfSession();
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Validate whether a presented API/upload token actually corresponds to an active key in DB.
 * Prevents CSRF bypass via arbitrary fake ?token=xxx query params.
 */
function _isValidCsrfBypassToken(string $token): bool
{
    if ($token === '' || strlen($token) > 256) {
        return false;
    }

    $cacheKey = 'csrf_tok_ok:' . hash('sha256', $token);
    $found = false;
    $cached = cacheGet($cacheKey, $found);
    if ($found) {
        return (bool)$cached;
    }

    try {
        $db = getDatabase();
        $now = time();

        $stmt = $db->prepare('SELECT is_active, expires_at FROM api_keys WHERE api_key = :k LIMIT 1');
        $stmt->bindValue(':k', $token, SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        if ($row) {
            $ok = !empty($row['is_active']) && (empty($row['expires_at']) || strtotime($row['expires_at']) >= $now);
            cacheSet($cacheKey, $ok, 15);
            return $ok;
        }
    } catch (Throwable $e) {
        return false;
    }

    return false;
}

/**
 * 对当前请求进行 CSRF 校验；失败时立即退出。
 * 仅当 $allowApiKey=true 且携带经数据库验证的有效 API Key / Upload Token 时才跳过 CSRF。
 */
function requireCsrfOrApiKey(bool $allowApiKey = true): void
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $rawJson = null;
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    $bodyToken = $_POST['csrf_token'] ?? null;

    if ($allowApiKey) {
        $apiToken = $_SERVER['HTTP_X_API_KEY'] ?? $_POST['token'] ?? $_POST['api_key'] ?? $_GET['token'] ?? null;
        if (empty($apiToken)) {
            $raw = file_get_contents('php://input');
            if ($raw && strpos(ltrim($raw), '{') === 0) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $rawJson = $decoded;
                    $apiToken = $decoded['upload_token'] ?? $decoded['api_key'] ?? $decoded['token'] ?? null;
                }
            }
        }
        if (!empty($apiToken) && is_string($apiToken) && _isValidCsrfBypassToken($apiToken)) {
            return;
        }
    }

    if (!$bodyToken) {
        if ($rawJson === null) {
            $raw = file_get_contents('php://input');
            if ($raw && strpos(ltrim($raw), '{') === 0) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $rawJson = $decoded;
                }
            }
        }
        if (is_array($rawJson) && !empty($rawJson['csrf_token'])) {
            $bodyToken = $rawJson['csrf_token'];
        }
    }

    $token = $headerToken ?: $bodyToken;
    if (!verifyCsrfToken($token)) {
        http_response_code(419);
        $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false)
            || (strpos($_SERVER['SCRIPT_NAME'] ?? '', 'api.php') !== false);
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'code' => 419, 'error' => 'CSRF token invalid or missing']);
        } else {
            echo '<h1>419 - CSRF token invalid or missing</h1>';
        }
        exit;
    }
}

/* ============================================================
 * 限流（APCu 优先 -> SQLite 原子 Upsert -> 文件降级）
 * ============================================================ */

function _rlFilePath(string $key): string
{
    $dir = sys_get_temp_dir() . '/wipic_rate_limit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $safe = preg_replace('/[^a-zA-Z0-9_]/', '_', $key);
    return $dir . '/' . $safe . '.json';
}

function _rlFileRead(string $key): int
{
    $path = _rlFilePath($key);
    if (!file_exists($path)) return 0;
    $content = @file_get_contents($path);
    if ($content === false) return 0;
    $data = @json_decode($content, true);
    if (!is_array($data)) return 0;
    $now = time();
    $window = $data['window'] ?? 0;
    if ($now - $window > ($data['windowSeconds'] ?? 60)) return 0;
    return (int)($data['count'] ?? 0);
}

function _rlFileWrite(string $key, int $count, int $windowSeconds): void
{
    $path = _rlFilePath($key);
    @file_put_contents($path, json_encode(['count' => $count, 'window' => time(), 'windowSeconds' => $windowSeconds]), LOCK_EX);
}

function rateLimitHit(string $key, int $maxAttempts, int $windowSeconds): array
{
    $now = time();
    $windowStart = $now - ($now % $windowSeconds);
    $resetAt = $windowStart + $windowSeconds;
    $retryAfter = max(1, $resetAt - $now);

    // Fast path: APCu in-memory atomic counter (zero SQLite I/O)
    if (cacheApcuAvailable()) {
        $apcuKey = cachePrefix() . 'rl:' . md5($key) . ':' . $windowStart;
        $ttl = $windowSeconds + 5;
        if (apcu_add($apcuKey, 1, $ttl)) {
            $attempts = 1;
        } else {
            $ok = false;
            $attempts = apcu_inc($apcuKey, 1, $ok);
            if (!$ok) {
                $attempts = 1;
                apcu_store($apcuKey, 1, $ttl);
            }
        }

        if ($attempts > $maxAttempts) {
            return [
                'allowed' => false,
                'remaining' => 0,
                'retry_after' => $retryAfter,
                'attempts' => $maxAttempts,
                'limit' => $maxAttempts,
            ];
        }

        return [
            'allowed' => true,
            'remaining' => max(0, $maxAttempts - $attempts),
            'retry_after' => 0,
            'attempts' => $attempts,
            'limit' => $maxAttempts,
        ];
    }

    // Fallback: SQLite atomic upsert + probabilistic GC (1% chance)
    $useFile = !class_exists('SQLite3');
    if (!$useFile) {
        try {
            $db = getDatabase();
            if (mt_rand(1, 100) === 1) {
                $cutoff = $now - max($windowSeconds, 3600);
                $cleanup = $db->prepare('DELETE FROM security_rate_limits WHERE window_start < :cutoff');
                $cleanup->bindValue(':cutoff', $cutoff, SQLITE3_INTEGER);
                @$cleanup->execute();
            }

            $stmt = $db->prepare('SELECT attempts FROM security_rate_limits WHERE key = :key AND window_start = :ws');
            $stmt->bindValue(':key', $key, SQLITE3_TEXT);
            $stmt->bindValue(':ws', $windowStart, SQLITE3_INTEGER);
            $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
            $attempts = $row ? (int)$row['attempts'] : 0;

            if ($attempts >= $maxAttempts) {
                return [
                    'allowed' => false,
                    'remaining' => 0,
                    'retry_after' => $retryAfter,
                    'attempts' => $attempts,
                    'limit' => $maxAttempts,
                ];
            }

            $upsert = $db->prepare('
                INSERT INTO security_rate_limits (key, attempts, window_start)
                VALUES (:key, 1, :ws)
                ON CONFLICT(key, window_start) DO UPDATE SET attempts = attempts + 1
            ');
            $upsert->bindValue(':key', $key, SQLITE3_TEXT);
            $upsert->bindValue(':ws', $windowStart, SQLITE3_INTEGER);
            $upsert->execute();
            $attempts++;

            return [
                'allowed' => true,
                'remaining' => max(0, $maxAttempts - $attempts),
                'retry_after' => 0,
                'attempts' => $attempts,
                'limit' => $maxAttempts,
            ];
        } catch (Throwable $e) {
            $useFile = true;
        }
    }

    $attempts = _rlFileRead($key) + 1;
    if ($attempts > $maxAttempts) {
        return [
            'allowed' => false,
            'remaining' => 0,
            'retry_after' => $retryAfter,
            'attempts' => $maxAttempts,
            'limit' => $maxAttempts,
        ];
    }
    _rlFileWrite($key, $attempts, $windowSeconds);
    return [
        'allowed' => true,
        'remaining' => max(0, $maxAttempts - $attempts),
        'retry_after' => 0,
        'attempts' => $attempts,
        'limit' => $maxAttempts,
    ];
}

function rateLimitIsBlocked(string $key, int $maxAttempts, int $windowSeconds): bool
{
    $now = time();
    $windowStart = $now - ($now % $windowSeconds);

    if (cacheApcuAvailable()) {
        $apcuKey = cachePrefix() . 'rl:' . md5($key) . ':' . $windowStart;
        $ok = false;
        $val = apcu_fetch($apcuKey, $ok);
        return $ok && ((int)$val >= $maxAttempts);
    }

    if (class_exists('SQLite3')) {
        try {
            $db = getDatabase();
            $cutoff = $now - $windowSeconds;
            $stmt = $db->prepare('SELECT SUM(attempts) as total FROM security_rate_limits WHERE key = :key AND window_start >= :cutoff');
            $stmt->bindValue(':key', $key, SQLITE3_TEXT);
            $stmt->bindValue(':cutoff', $cutoff, SQLITE3_INTEGER);
            $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
            $total = (int)($row['total'] ?? 0);
            return $total >= $maxAttempts;
        } catch (Throwable $e) {
            // fallback to file
        }
    }
    return _rlFileRead($key) >= $maxAttempts;
}

function clientRateLimitKey(string $action): string
{
    $ip = getTrustedClientIp();
    return $action . ':' . $ip;
}

function userRateLimitKey(string $action, int $userId): string
{
    return $action . ':user:' . $userId;
}

function enforceRateLimit(string $key, int $maxAttempts, int $windowSeconds): void
{
    $r = rateLimitHit($key, $maxAttempts, $windowSeconds);
    if (!$r['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . $r['retry_after']);
        $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false);
        if ($isApi) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'code' => 429, 'error' => 'Too many requests, slow down']);
        } else {
            echo '<h1>429 - Too many requests</h1><p>请稍后再试。</p>';
        }
        exit;
    }
}

/* ============================================================
 * 密码策略
 * ============================================================ */

function validatePasswordStrength(string $password): array
{
    $errors = [];
    if (strlen($password) < 8) {
        $errors[] = '密码至少 8 位';
    }
    if (!preg_match('/[A-Za-z]/', $password)) {
        $errors[] = '密码需包含字母';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = '密码需包含数字';
    }
    if (strlen($password) > 128) {
        $errors[] = '密码长度不可超过 128';
    }
    return $errors;
}

/* ============================================================
 * 文件上传内容校验（支持无 fileinfo 环境：图片 + 视频 Magic Bytes）
 * ============================================================ */

function detectRealMime(string $filepath): ?string
{
    if (!is_file($filepath) || !is_readable($filepath)) {
        return null;
    }

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($filepath);
        if (!empty($mime) && $mime !== 'application/octet-stream') {
            return $mime;
        }
    }

    if (function_exists('mime_content_type')) {
        $mime = @mime_content_type($filepath);
        if (!empty($mime) && $mime !== 'application/octet-stream') {
            return $mime;
        }
    }

    // Magic-bytes detection (works cleanly on Debian 13 PHP 7.4 without fileinfo)
    $fp = @fopen($filepath, 'rb');
    if ($fp === false) {
        return null;
    }
    $head = fread($fp, 512);
    fclose($fp);
    if ($head === false || strlen($head) < 4) {
        return null;
    }

    $b4 = bin2hex(substr($head, 0, 4));

    // Images
    if ($b4 === '89504e47') {
        return 'image/png';
    }
    if (strpos($b4, 'ffd8ff') === 0) {
        return 'image/jpeg';
    }
    if ($b4 === '47494638') {
        return 'image/gif';
    }
    if (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF') {
        $sub = substr($head, 8, 4);
        if ($sub === 'WEBP') {
            return 'image/webp';
        }
        if ($sub === 'AVI ') {
            return 'video/x-msvideo';
        }
    }
    if (substr($b4, 0, 4) === '424d') {
        return 'image/bmp';
    }

    // Videos: ISO Base Media (MP4 / M4V / MOV) - 'ftyp' at byte 4
    if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
        $brand = substr($head, 8, 4);
        if ($brand === 'qt  ') {
            return 'video/quicktime';
        }
        if (stripos($brand, 'M4V') === 0) {
            return 'video/x-m4v';
        }
        return 'video/mp4';
    }
    // MOV legacy atoms without ftyp ('moov', 'mdat', 'wide', 'free')
    if (strlen($head) >= 8 && in_array(substr($head, 4, 4), ['moov', 'mdat', 'wide', 'free'], true)) {
        return 'video/quicktime';
    }

    // EBML: WebM / MKV (1A 45 DF A3)
    if ($b4 === '1a45dfa3') {
        if (stripos($head, 'webm') !== false) {
            return 'video/webm';
        }
        return 'video/x-matroska';
    }

    // ASF / WMV (30 26 B2 75 8E 66 CF 11)
    if (strlen($head) >= 8 && bin2hex(substr($head, 0, 8)) === '3026b2758e66cf11') {
        return 'video/x-ms-wmv';
    }

    // SVG (allow UTF-8 BOM + leading whitespace/comments)
    $txt = ltrim($head, "\xEF\xBB\xBF \t\r\n");
    $lower = strtolower($txt);
    if (strpos($lower, '<svg') === 0 || (strpos($lower, '<?xml') === 0 && strpos($lower, '<svg') !== false)) {
        return 'image/svg+xml';
    }

    return null;
}

function isValidImageContent(string $filepath): bool
{
    $info = @getimagesize($filepath);
    if ($info === false) {
        return false;
    }
    $allowed = [
        IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF,
        IMAGETYPE_WEBP, IMAGETYPE_BMP,
    ];
    return in_array($info[2], $allowed, true);
}

function isSvgSafe(string $filepath): bool
{
    $content = @file_get_contents($filepath);
    if ($content === false) {
        return false;
    }
    if (stripos($content, '<script') !== false) {
        return false;
    }
    if (preg_match('/\son[a-z]+\s*=/i', $content)) {
        return false;
    }
    if (stripos($content, 'javascript:') !== false) {
        return false;
    }
    if (stripos($content, 'data:text/html') !== false) {
        return false;
    }
    if (preg_match('/<\s*(foreignObject|iframe|embed|object|!ENTITY)/i', $content)) {
        return false;
    }
    if (stripos($content, '<?xml') === false && stripos($content, '<svg') === false) {
        return false;
    }
    return true;
}

/**
 * 强制二次渲染图片以剥离可能嵌入的恶意 payload。
 * 成功返回 true；失败返回 false（调用者应删除原文件）。
 */
function sanitizeImageInPlace(string $filepath, string $extension): bool
{
    $ext = strtolower($extension);
    if ($ext === 'svg') {
        return isSvgSafe($filepath);
    }

    try {
        $img = false;
        switch ($ext) {
            case 'jpg':
            case 'jpeg':
                $img = function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($filepath) : false;
                break;
            case 'png':
                $img = function_exists('imagecreatefrompng') ? @imagecreatefrompng($filepath) : false;
                break;
            case 'gif':
                $img = function_exists('imagecreatefromgif') ? @imagecreatefromgif($filepath) : false;
                break;
            case 'webp':
                $img = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($filepath) : false;
                break;
            case 'bmp':
                $img = function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($filepath) : false;
                break;
            default:
                return false;
        }
        if (!$img) {
            return false;
        }

        $tmp = $filepath . '.sanitize.tmp';
        $ok = false;
        if ($ext === 'png' || $ext === 'webp') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        } elseif ($ext === 'gif') {
            imagesavealpha($img, true);
        }

        switch ($ext) {
            case 'jpg':
            case 'jpeg':
                $ok = imagejpeg($img, $tmp, 90);
                break;
            case 'png':
                $ok = imagepng($img, $tmp, 6);
                break;
            case 'gif':
                $ok = imagegif($img, $tmp);
                break;
            case 'webp':
                $ok = function_exists('imagewebp') ? imagewebp($img, $tmp, 90) : false;
                break;
            case 'bmp':
                $ok = function_exists('imagebmp') ? imagebmp($img, $tmp) : false;
                break;
        }
        imagedestroy($img);
        if (!$ok) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $filepath)) {
            @unlink($tmp);
            return false;
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

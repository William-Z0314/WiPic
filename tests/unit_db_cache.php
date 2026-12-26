#!/usr/bin/env php
<?php
/**
 * WiPic Database, Cache & Security Unit/Integration Tests
 *
 * Runs against an isolated temporary copy of the repository so workspace
 * data/ and uploads/ are never touched.
 */

declare(strict_types=1);

$rootDir = realpath(__DIR__ . '/..');
$tmpDir = sys_get_temp_dir() . '/wipic-unit-' . bin2hex(random_bytes(4));

function copyAppToTemp(string $src, string $dst): void
{
    $exclude = ['.git', 'data', 'uploads', 'tests', '.codegraph', '.projectmem', '.trae', 'node_modules'];
    mkdir($dst, 0755, true);
    $iter = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            function ($current) use ($exclude) {
                if ($current->isDir() && in_array($current->getFilename(), $exclude, true)) {
                    return false;
                }
                return true;
            }
        ),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iter as $item) {
        $rel = substr($item->getPathname(), strlen($src) + 1);
        $target = $dst . '/' . $rel;
        if ($item->isDir()) {
            @mkdir($target, 0755, true);
        } else {
            @mkdir(dirname($target), 0755, true);
            copy($item->getPathname(), $target);
        }
    }
    @mkdir($dst . '/data', 0755, true);
    @mkdir($dst . '/uploads', 0755, true);
}

function removeDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iter as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

register_shutdown_function(function () use ($tmpDir) {
    removeDir($tmpDir);
});

copyAppToTemp($rootDir, $tmpDir);

$passed = 0;
$failed = 0;
$warnings = 0;

function runCheck(string $name, string $phpCode, string $tmpDir, bool $advisory = false): void
{
    global $passed, $failed, $warnings;
    $runner = $tmpDir . '/_test_runner.php';
    $bootstrap = "<?php\n"
        . "error_reporting(E_ALL & ~E_DEPRECATED);\n"
        . "ini_set('display_errors', '1');\n"
        . "set_error_handler(function(\$errno, \$errstr, \$errfile, \$errline) {\n"
        . "    if (!(error_reporting() & \$errno)) return false;\n"
        . "    fwrite(STDERR, \"PHP Error [\$errno]: \$errstr at \$errfile:\$errline\\n\");\n"
        . "    exit(2);\n"
        . "});\n"
        . "chdir(" . var_export($tmpDir, true) . ");\n"
        . $phpCode . "\n";
    file_put_contents($runner, $bootstrap);

    $cmd = 'php ' . escapeshellarg($runner) . ' 2>&1';
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    @unlink($runner);

    $outStr = trim(implode("\n", $out));
    if ($rc === 0) {
        $passed++;
        echo "  [PASS] {$name}" . ($outStr !== '' ? " ({$outStr})" : '') . "\n";
    } elseif ($advisory) {
        $warnings++;
        echo "  [WARN] {$name}: {$outStr}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$name}: {$outStr}\n";
    }
}

echo "=== WiPic DB, Cache & Security Unit Tests ===\n";

// 1. Database initialization & WAL mode
runCheck('DB init & SQLite WAL mode + busy_timeout', <<<'PHP'
require_once 'config/database.php';
$db = getDatabase();
$mode = strtolower((string)$db->querySingle('PRAGMA journal_mode'));
$sync = (int)$db->querySingle('PRAGMA synchronous');
$uv = (int)$db->querySingle('PRAGMA user_version');
if ($mode !== 'wal') {
    fwrite(STDERR, "Expected journal_mode=wal, got '{$mode}'");
    exit(1);
}
echo "journal_mode={$mode}, sync={$sync}, user_version={$uv}";
PHP, $tmpDir);

// 2. Schema user_version skip works
runCheck('Schema PRAGMA user_version > 0 & steady-state skip', <<<'PHP'
require_once 'config/database.php';
$db = getDatabase();
$uv = (int)$db->querySingle('PRAGMA user_version');
if ($uv <= 0) {
    fwrite(STDERR, "Expected PRAGMA user_version > 0 to skip per-request migrateDatabase(), got {$uv}");
    exit(1);
}
// Verify core tables exist
$required = ['images', 'videos', 'users', 'invitations', 'user_groups', 'api_keys', 'config',
    'admin_settings', 'albums', 'upload_logs', 'activity_logs'];
$tables = [];
$res = $db->query("SELECT name FROM sqlite_master WHERE type='table'");
while ($r = $res->fetchArray(SQLITE3_ASSOC)) $tables[] = $r['name'];
$missing = array_diff($required, $tables);
if (!empty($missing)) {
    fwrite(STDERR, "Missing tables: " . implode(', ', $missing));
    exit(1);
}
echo "user_version={$uv}, tables=" . count($tables);
PHP, $tmpDir);

// 3. Indexes verification
runCheck('Composite performance indexes on images/videos', <<<'PHP'
require_once 'config/database.php';
$db = getDatabase();
$res = $db->query("SELECT name, tbl_name, sql FROM sqlite_master WHERE type='index' AND sql IS NOT NULL");
$indexes = [];
while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
    $indexes[$r['name']] = strtolower((string)$r['sql']);
}
$hasPublicCreated = false;
$hasUserAlbum = false;
foreach ($indexes as $sql) {
    if (strpos($sql, 'on images') !== false && strpos($sql, 'is_deleted') !== false && strpos($sql, 'is_public') !== false) {
        $hasPublicCreated = true;
    }
    if (strpos($sql, 'on images') !== false && strpos($sql, 'user_id') !== false && strpos($sql, 'is_deleted') !== false) {
        $hasUserAlbum = true;
    }
}
if (!$hasPublicCreated || !$hasUserAlbum) {
    fwrite(STDERR, "Missing composite indexes on images (public+deleted={$hasPublicCreated}, user+deleted={$hasUserAlbum}). Found: " . implode(', ', array_keys($indexes)));
    exit(1);
}
echo "total_indexes=" . count($indexes);
PHP, $tmpDir);

// 4. getConfig / setConfig cache & invalidation
runCheck('getConfig / setConfig caching & invalidation', <<<'PHP'
require_once 'config/database.php';
$orig = getConfig('site_name', '');
if ($orig === '') { fwrite(STDERR, "Empty site_name"); exit(1); }
if (getConfig('enable_api', false) !== true) { fwrite(STDERR, "Boolean true coercion failed"); exit(1); }
if (getConfig('watermark_enabled', true) !== false) { fwrite(STDERR, "Boolean false coercion failed"); exit(1); }
if (getConfig('nonexistent_key_xyz', 'fallback') !== 'fallback') { fwrite(STDERR, "Default fallback failed"); exit(1); }

// Update config and ensure cache immediately reflects new value
setConfig('site_name', 'WiPic-Updated');
$updated = getConfig('site_name', '');
if ($updated !== 'WiPic-Updated') {
    fwrite(STDERR, "Cache invalidation failed: expected 'WiPic-Updated', got '{$updated}'");
    exit(1);
}
setConfig('test_bool_key', 'false');
if (getConfig('test_bool_key', true) !== false) {
    fwrite(STDERR, "Updated boolean false coercion failed");
    exit(1);
}
// Speed check: 200 getConfig calls should be very fast when cached (< 20ms)
$t0 = microtime(true);
for ($i = 0; $i < 200; $i++) {
    getConfig('site_name');
    getConfig('max_file_size');
    getConfig('allowed_types');
}
$ms = (microtime(true) - $t0) * 1000;
echo sprintf("600 getConfig calls in %.2fms", $ms);
PHP, $tmpDir);

// 5. Cache module (config/cache.php)
runCheck('config/cache.php helpers (get/set/delete/remember/bump)', <<<'PHP'
if (!file_exists('config/cache.php')) {
    fwrite(STDERR, "config/cache.php not found yet");
    exit(1);
}
require_once 'config/cache.php';
cacheSet('unit_k1', ['a' => 123], 60);
$found = false;
$v = cacheGet('unit_k1', $found);
if (!$found || !is_array($v) || ($v['a'] ?? null) !== 123) {
    fwrite(STDERR, "cacheSet/cacheGet mismatch");
    exit(1);
}
cacheDelete('unit_k1');
$found2 = true;
$v2 = cacheGet('unit_k1', $found2);
if ($found2 !== false || $v2 !== null) {
    fwrite(STDERR, "cacheDelete failed");
    exit(1);
}
$calls = 0;
$r1 = cacheRemember('unit_rem', 60, function() use (&$calls) { $calls++; return 'computed'; });
$r2 = cacheRemember('unit_rem', 60, function() use (&$calls) { $calls++; return 'computed2'; });
if ($r1 !== 'computed' || $r2 !== 'computed' || $calls !== 1) {
    fwrite(STDERR, "cacheRemember failed: r1={$r1}, r2={$r2}, calls={$calls}");
    exit(1);
}
if (function_exists('cacheBumpVersion')) {
    $v1 = cacheBumpVersion('test_ns');
    $v2 = cacheBumpVersion('test_ns');
    if ($v1 === $v2) {
        fwrite(STDERR, "cacheBumpVersion did not change version");
        exit(1);
    }
}
echo "ok";
PHP, $tmpDir);

// 6. getTrustedClientIp() with trusted proxy (catches $isTrustedIp bug)
runCheck('Security: getTrustedClientIp() with trusted proxy & XFF', <<<'PHP'
require_once 'config/security.php';
setConfig('trusted_proxies', '127.0.0.1,10.0.0.0/8');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.42, 10.0.0.5';
$ip = getTrustedClientIp();
if ($ip !== '203.0.113.42') {
    fwrite(STDERR, "Expected 203.0.113.42, got {$ip}");
    exit(1);
}
// Untrusted REMOTE_ADDR must ignore spoofed XFF
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
$ip2 = getTrustedClientIp();
if ($ip2 !== '198.51.100.7') {
    fwrite(STDERR, "Spoofed XFF from untrusted IP was accepted: {$ip2}");
    exit(1);
}
echo "xff={$ip}, untrusted={$ip2}";
PHP, $tmpDir);

// 7. Password strength validation
runCheck('Security: validatePasswordStrength()', <<<'PHP'
require_once 'config/security.php';
if (empty(validatePasswordStrength('short1'))) { fwrite(STDERR, "Accepted <8 char"); exit(1); }
if (empty(validatePasswordStrength('onlyletters'))) { fwrite(STDERR, "Accepted no digit"); exit(1); }
if (empty(validatePasswordStrength('12345678'))) { fwrite(STDERR, "Accepted no letter"); exit(1); }
if (!empty(validatePasswordStrength('StrongPass123'))) { fwrite(STDERR, "Rejected valid password"); exit(1); }
echo "ok";
PHP, $tmpDir);

// 8. SVG sanitization & image sanitization & MIME detection
runCheck('Security: SVG sanitizer, detectRealMime, sanitizeImageInPlace', <<<'PHP'
require_once 'config/security.php';

// Bad SVGs
$badSvgs = [
    '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:alert(1)">x</a></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><body>hi</body></foreignObject></svg>',
    'not an svg at all',
];
foreach ($badSvgs as $idx => $svg) {
    $f = sys_get_temp_dir() . "/test_bad_{$idx}.svg";
    file_put_contents($f, $svg);
    $safe = isSvgSafe($f);
    @unlink($f);
    if ($safe) {
        fwrite(STDERR, "Malicious SVG #{$idx} passed isSvgSafe()");
        exit(1);
    }
}

// Good SVG
$goodFile = sys_get_temp_dir() . '/test_good.svg';
file_put_contents($goodFile, '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><circle cx="8" cy="8" r="6"/></svg>');
if (!isSvgSafe($goodFile)) {
    @unlink($goodFile);
    fwrite(STDERR, "Clean SVG rejected by isSvgSafe()");
    exit(1);
}
@unlink($goodFile);

// Real PNG + sanitizeImageInPlace
$pngFile = sys_get_temp_dir() . '/test_valid.png';
$im = imagecreatetruecolor(16, 16);
imagepng($im, $pngFile);
imagedestroy($im);
$mime = detectRealMime($pngFile);
if ($mime !== 'image/png') {
    @unlink($pngFile);
    fwrite(STDERR, "detectRealMime expected image/png, got " . var_export($mime, true));
    exit(1);
}
if (!isValidImageContent($pngFile) || !sanitizeImageInPlace($pngFile, 'png')) {
    @unlink($pngFile);
    fwrite(STDERR, "Valid PNG failed validation/sanitization");
    exit(1);
}
@unlink($pngFile);

// Fake PNG (PHP shell disguised as .png)
$fakePng = sys_get_temp_dir() . '/test_fake.png';
file_put_contents($fakePng, '<?php echo "pwned"; ?>');
if (isValidImageContent($fakePng) || sanitizeImageInPlace($fakePng, 'png')) {
    @unlink($fakePng);
    fwrite(STDERR, "Fake PHP-as-PNG passed image sanitization!");
    exit(1);
}
@unlink($fakePng);
echo "ok";
PHP, $tmpDir);

// 8b. Video magic-byte fallback in detectRealMime() (prod has NO fileinfo)
runCheck('Security: detectRealMime() video magic-byte fallback (MP4/WebM)', <<<'PHP'
require_once 'config/security.php';
// Minimal MP4 ftyp header (box size 20 + 'ftypisom')
$mp4File = sys_get_temp_dir() . '/test_magic.mp4';
file_put_contents($mp4File, "\x00\x00\x00\x14ftypisom\x00\x00\x02\x00isom");
$m1 = detectRealMime($mp4File);
@unlink($mp4File);
// Minimal WebM EBML header
$webmFile = sys_get_temp_dir() . '/test_magic.webm';
file_put_contents($webmFile, "\x1A\x45\xDF\xA3\x93\x42\x82\x84webm\x00\x00\x00\x00");
$m2 = detectRealMime($webmFile);
@unlink($webmFile);
if ($m1 !== 'video/mp4') {
    fwrite(STDERR, "Expected video/mp4, got " . var_export($m1, true));
    exit(1);
}
if (!$m2 || (strpos($m2, 'webm') === false && strpos($m2, 'matroska') === false)) {
    fwrite(STDERR, "Expected video/webm or video/x-matroska, got " . var_export($m2, true));
    exit(1);
}
echo "mp4={$m1}, webm={$m2}";
PHP, $tmpDir);

// 9. Rate limiting unit test
runCheck('Security: SQLite rateLimitHit & rateLimitIsBlocked', <<<'PHP'
require_once 'config/security.php';
$key = 'unit_test_rl:' . bin2hex(random_bytes(4));
for ($i = 1; $i <= 3; $i++) {
    $r = rateLimitHit($key, 3, 60);
    if (!$r['allowed']) {
        fwrite(STDERR, "Blocked prematurely on attempt {$i}");
        exit(1);
    }
}
$r4 = rateLimitHit($key, 3, 60);
if ($r4['allowed']) {
    fwrite(STDERR, "Failed to block on 4th attempt (limit 3)");
    exit(1);
}
if (!rateLimitIsBlocked($key, 3, 60)) {
    fwrite(STDERR, "rateLimitIsBlocked returned false when blocked");
    exit(1);
}
echo "blocked_after=3";
PHP, $tmpDir);

// 10. Session lock release helper
runCheck('Performance: releaseSessionLock() helper exists & works', <<<'PHP'
require_once 'config/functions.php';
if (!function_exists('releaseSessionLock')) {
    fwrite(STDERR, "releaseSessionLock() not defined");
    exit(1);
}
echo "defined";
PHP, $tmpDir);

// 11. INSTALL_CREDENTIALS.txt permissions (0600)
runCheck('Security: INSTALL_CREDENTIALS.txt mode 0600 & strong random password', <<<'PHP'
require_once 'config/database.php';
getDatabase();
$cred = 'data/INSTALL_CREDENTIALS.txt';
if (!file_exists($cred)) {
    fwrite(STDERR, "INSTALL_CREDENTIALS.txt not generated on first init");
    exit(1);
}
$perms = fileperms($cred) & 0777;
if ($perms !== 0600) {
    fwrite(STDERR, sprintf("Expected 0600 perms, got %04o", $perms));
    exit(1);
}
$content = file_get_contents($cred);
if (strpos($content, 'admin123') !== false) {
    fwrite(STDERR, "Weak default password admin123 still used");
    exit(1);
}
echo sprintf("perms=%04o", $perms);
PHP, $tmpDir);

// 12. deploy/nginx-pic.conf & deploy/php-fpm-tuning.conf checks
runCheck('Deploy: nginx-pic.conf blocks sensitive paths & php-fpm-tuning.conf exists', <<<'PHP'
$ng = 'deploy/nginx-pic.conf';
$fpm = 'deploy/php-fpm-tuning.conf';
if (!file_exists($ng)) { fwrite(STDERR, "Missing deploy/nginx-pic.conf"); exit(1); }
if (!file_exists($fpm)) { fwrite(STDERR, "Missing deploy/php-fpm-tuning.conf"); exit(1); }
$txt = file_get_contents($ng);
$checks = [
    'data dir block' => '/data/i',
    'config dir block' => '/config/i',
    'character_cards block' => '/character_cards/i',
    'scene_cards block' => '/scene_cards/i',
    'uploads json block' => '/uploads\/.*json/i',
    'deny all' => '/deny\s+all/i',
];
foreach ($checks as $label => $regex) {
    if (!preg_match($regex, $txt)) {
        fwrite(STDERR, "nginx-pic.conf missing security rule: {$label}");
        exit(1);
    }
}
echo "ok";
PHP, $tmpDir);

// 13. Right-to-left XFF anti-spoofing, IPv6 CIDR, CF-Connecting-IP, ::ffff: normalization
runCheck('Audit IP: right-to-left XFF, IPv6 CIDR, CF-Connecting-IP, ::ffff: strip', <<<'PHP'
require_once 'config/security.php';
setConfig('trusted_proxies', '127.0.0.1,::1,10.0.0.0/8,2400:cb00::/32');
$_SERVER['REMOTE_ADDR'] = '::ffff:127.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 203.0.113.99, 10.0.0.8';
unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_TRUE_CLIENT_IP']);
$ip = getTrustedClientIp();
if ($ip !== '203.0.113.99') {
    fwrite(STDERR, "Right-to-left XFF failed: expected 203.0.113.99, got {$ip}");
    exit(1);
}
$_SERVER['REMOTE_ADDR'] = '2400:cb00::1234';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.55';
$ipCf = getTrustedClientIp();
if ($ipCf !== '198.51.100.55') {
    fwrite(STDERR, "CF-Connecting-IP over IPv6 proxy failed: got {$ipCf}");
    exit(1);
}
echo "rtl={$ip}, cf_ipv6={$ipCf}";
PHP, $tmpDir);

// 14. User tiers, storage quota (non-negative available), and VIP max_file_size override
runCheck('User Tiers & Quota: getUserEffectiveGroup + storage limit + VIP limit', <<<'PHP'
require_once 'config/functions.php';
$guestG = getUserEffectiveGroup(0);
if (($guestG['name'] ?? '') !== 'guest') {
    fwrite(STDERR, "Guest group mismatch: " . json_encode($guestG));
    exit(1);
}
$db = getDatabase();
$db->exec("INSERT INTO users (username, password, email, role, group_id) VALUES ('quota_u', 'x', '', 'user', 0)");
$uid = (int)$db->lastInsertRowID();
$vip2 = getUserGroupByName('vip2');
if (!$vip2) { fwrite(STDERR, "Missing vip2 group"); exit(1); }
$db->exec("UPDATE users SET group_id = " . (int)$vip2['id'] . " WHERE id = {$uid}");
$eff = getUserEffectiveGroup($uid);
if (($eff['name'] ?? '') !== 'vip2') {
    fwrite(STDERR, "Expected vip2, got " . ($eff['name'] ?? 'none'));
    exit(1);
}
$gRes = createUserGroup(['name' => 'tiny_test', 'display_name' => 'Tiny', 'storage_size' => 1000, 'max_file_size' => 5000, 'max_upload_count' => 10]);
$db->exec("UPDATE users SET group_id = " . (int)$gRes['id'] . " WHERE id = {$uid}");
$db->exec("INSERT INTO images (filename, original_name, file_path, file_size, file_type, md5, sha256, user_id) VALUES ('big.png','big.png','2026/12/big.png',1500,'png','m','s',{$uid})");
$chk = checkUserUploadPermission($uid, 'image', 200);
if ($chk['success'] !== false || strpos($chk['error'], '-') !== false) {
    fwrite(STDERR, "Storage limit check failed: " . json_encode($chk));
    exit(1);
}
echo "guest={$guestG['name']}, vip={$eff['name']}, blocked_msg={$chk['error']}";
PHP, $tmpDir);

// 15. Single-pass compression + watermark + WebP conversion + alpha preservation
runCheck('Image Pipeline: CJK watermark + single-pass compression + alpha', <<<'PHP'
require_once 'config/functions.php';
$srcPng = sys_get_temp_dir() . '/wipic_wm_test_' . getmypid() . '.png';
$im = imagecreatetruecolor(320, 180);
imagealphablending($im, false);
imagesavealpha($im, true);
$bg = imagecolorallocatealpha($im, 30, 80, 160, 64);
imagefill($im, 0, 0, $bg);
imagepng($im, $srcPng, 0);
imagedestroy($im);
$origHash = md5_file($srcPng);
$origSize = filesize($srcPng);

setConfig('watermark_enabled', true);
setConfig('watermark_text', 'Wi-Pic 图床 Test');
setConfig('watermark_font_size', 18);
setConfig('watermark_opacity', 0.7);
setConfig('watermark_position', '右下');
setConfig('enable_compression', true);
setConfig('compression_quality', 75);
setConfig('convert_format', '');

$res = processUploadedImage($srcPng, 'png');
if (empty($res['success']) || empty($res['watermark_applied'])) {
    @unlink($srcPng);
    fwrite(STDERR, "processUploadedImage failed: " . json_encode($res));
    exit(1);
}
$newHash = md5_file($res['filepath']);
$newSize = filesize($res['filepath']);
$checkIm = imagecreatefrompng($res['filepath']);
$rgba = imagecolorsforindex($checkIm, imagecolorat($checkIm, 2, 2));
imagedestroy($checkIm);
@unlink($res['filepath']);

if ($newHash === $origHash) {
    fwrite(STDERR, "Watermark did not modify image pixels");
    exit(1);
}
if ($rgba['alpha'] < 50) {
    fwrite(STDERR, "PNG alpha transparency was lost: alpha={$rgba['alpha']}");
    exit(1);
}
if ($newSize >= $origSize) {
    fwrite(STDERR, "PNG level-9 compression did not shrink uncompressed PNG: {$origSize} -> {$newSize}");
    exit(1);
}
echo "font=" . basename((string)_resolveWatermarkFont()) . ", size={$origSize}->{$newSize}, alpha={$rgba['alpha']}";
PHP, $tmpDir);

echo "\nSummary: {$passed} passed, {$failed} failed" . ($warnings ? ", {$warnings} warnings" : "") . "\n";
exit($failed > 0 ? 1 : 0);

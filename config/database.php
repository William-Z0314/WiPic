<?php

date_default_timezone_set('Asia/Shanghai');

if (!defined('DB_PATH')) {
    define('DB_PATH', __DIR__ . '/../data/images.db');
}

if (!defined('DB_SCHEMA_VERSION')) {
    define('DB_SCHEMA_VERSION', 5);
}

require_once __DIR__ . '/cache.php';

/**
 * Apply high-concurrency SQLite connection PRAGMAs and register UDFs.
 */
function configureSqliteConnection(SQLite3 $db, bool $enableWal = false): void
{
    $db->busyTimeout(5000);

    $pragmas = 'PRAGMA synchronous=NORMAL;'
        . 'PRAGMA temp_store=MEMORY;'
        . 'PRAGMA cache_size=-32000;'
        . 'PRAGMA mmap_size=134217728;';

    if ($enableWal) {
        $pragmas = 'PRAGMA journal_mode=WAL;' . $pragmas;
    }

    @$db->exec($pragmas);

    $db->createFunction('beijing_time', function () {
        return gmdate('Y-m-d H:i:s', time() + 8 * 3600);
    });
}

function initDatabase(): void
{
    $dir = dirname(DB_PATH);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $db = new SQLite3(DB_PATH);
    configureSqliteConnection($db, true);

    $db->exec('
        CREATE TABLE IF NOT EXISTS images (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            filename TEXT NOT NULL UNIQUE,
            original_name TEXT NOT NULL,
            file_path TEXT NOT NULL,
            file_size INTEGER NOT NULL,
            file_type TEXT NOT NULL,
            width INTEGER DEFAULT 0,
            height INTEGER DEFAULT 0,
            md5 TEXT NOT NULL,
            sha256 TEXT NOT NULL,
            upload_ip TEXT DEFAULT "",
            views INTEGER DEFAULT 0,
            is_public INTEGER DEFAULT 1,
            is_deleted INTEGER DEFAULT 0,
            user_id INTEGER DEFAULT 0,
            album_id INTEGER DEFAULT 0,
            delete_token TEXT DEFAULT "",
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS videos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            filename TEXT NOT NULL UNIQUE,
            original_name TEXT NOT NULL,
            file_path TEXT NOT NULL,
            file_size INTEGER NOT NULL,
            file_type TEXT NOT NULL,
            duration REAL DEFAULT 0,
            width INTEGER DEFAULT 0,
            height INTEGER DEFAULT 0,
            md5 TEXT NOT NULL,
            sha256 TEXT NOT NULL,
            upload_ip TEXT DEFAULT "",
            views INTEGER DEFAULT 0,
            is_public INTEGER DEFAULT 1,
            is_deleted INTEGER DEFAULT 0,
            user_id INTEGER DEFAULT 0,
            album_id INTEGER DEFAULT 0,
            delete_token TEXT DEFAULT "",
            deleted_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password TEXT NOT NULL,
            email TEXT DEFAULT "",
            role TEXT DEFAULT "user",
            group_id INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1,
            api_quota INTEGER DEFAULT 1000,
            upload_count INTEGER DEFAULT 0,
            password_change_required INTEGER DEFAULT 0,
            password_change_reason TEXT DEFAULT "",
            last_login_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS invitations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            created_by INTEGER DEFAULT 0,
            used_by INTEGER DEFAULT 0,
            used_at DATETIME,
            expires_at DATETIME,
            is_used INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS user_groups (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            display_name TEXT NOT NULL,
            storage_size INTEGER DEFAULT 104857600,
            max_file_size INTEGER DEFAULT 10485760,
            max_video_size INTEGER DEFAULT 209715200,
            allow_video_upload INTEGER DEFAULT 0,
            allow_video_convert INTEGER DEFAULT 0,
            max_upload_count INTEGER DEFAULT 10,
            daily_api_limit INTEGER DEFAULT 1000,
            priority INTEGER DEFAULT 0,
            is_default INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS api_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            api_key TEXT NOT NULL UNIQUE,
            user_id INTEGER DEFAULT 0,
            name TEXT NOT NULL,
            is_active INTEGER DEFAULT 1,
            request_count INTEGER DEFAULT 0,
            daily_limit INTEGER DEFAULT 1000,
            daily_used INTEGER DEFAULT 0,
            pause_message TEXT DEFAULT "",
            permissions TEXT DEFAULT "",
            rate_limit INTEGER DEFAULT 60,
            expires_at DATETIME,
            json_max_repos INTEGER DEFAULT 0,
            json_max_versions INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS config (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS allowed_domains (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain TEXT NOT NULL UNIQUE,
            user_id INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS admin_settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            admin_username TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $defaultConfig = [
        'site_name' => 'Wi-Pic 图床',
        'site_url' => 'http://localhost',
        'max_file_size' => '10485760',
        'allowed_types' => 'jpg,jpeg,png,gif,webp,bmp,svg',
        'upload_path' => '../uploads',
        'enable_stats' => 'true',
        'enable_api' => 'true',
        'watermark_enabled' => 'false',
        'watermark_text' => 'Wi-Pic 图床',
        'compression_quality' => '85',
        'auto_delete_days' => '0',
        'require_invite' => 'true',
        'default_user_quota' => '1000',
        'enable_registration' => 'true',
        'enable_video_upload' => 'true',
        'allowed_video_types' => 'mp4,webm,avi,mov,wmv,mkv,m4v',
        'max_video_size' => '209715200',
        'video_thumbnail_enabled' => 'true'
    ];

    $db->exec('BEGIN IMMEDIATE');
    try {
        $stmt = $db->prepare('INSERT OR IGNORE INTO config (key, value) VALUES (:key, :value)');
        foreach ($defaultConfig as $key => $value) {
            $stmt->reset();
            $stmt->bindValue(':key', $key, SQLITE3_TEXT);
            $stmt->bindValue(':value', $value, SQLITE3_TEXT);
            $stmt->execute();
        }

        $adminExists = $db->querySingle("SELECT COUNT(*) FROM admin_settings WHERE admin_username = 'admin'");
        if (!$adminExists) {
            $randomPassword = bin2hex(random_bytes(8));
            $stmt = $db->prepare('INSERT INTO admin_settings (admin_username, password_hash) VALUES (:username, :password)');
            $stmt->bindValue(':username', 'admin', SQLITE3_TEXT);
            $stmt->bindValue(':password', password_hash($randomPassword, PASSWORD_DEFAULT), SQLITE3_TEXT);
            $stmt->execute();

            $credFile = dirname(DB_PATH) . '/INSTALL_CREDENTIALS.txt';
            @file_put_contents(
                $credFile,
                "Wi-Pic 图床 首次安装凭证\n"
                . "======================\n"
                . "管理员用户名: admin\n"
                . "管理员初始密码: {$randomPassword}\n"
                . "生成时间: " . date('Y-m-d H:i:s') . "\n"
                . "======================\n"
                . "请立即登录后台并修改此密码，然后删除本文件！\n",
                LOCK_EX
            );
            @chmod($credFile, 0600);

            $inviteStmt = $db->prepare('INSERT INTO invitations (code, created_by, expires_at) VALUES (:code, :created_by, :expires_at)');
            $inviteStmt->bindValue(':code', generateInviteCode(), SQLITE3_TEXT);
            $inviteStmt->bindValue(':created_by', 0, SQLITE3_INTEGER);
            $inviteStmt->bindValue(':expires_at', date('Y-m-d H:i:s', strtotime('+1 year')), SQLITE3_TEXT);
            $inviteStmt->execute();

            $defaultGroups = [
                ['name' => 'guest', 'display_name' => 'Guest', 'storage_size' => 52428800, 'max_file_size' => 2097152, 'max_video_size' => 0, 'allow_video_upload' => 0, 'allow_video_convert' => 0, 'max_upload_count' => 3, 'daily_api_limit' => 50, 'priority' => 0, 'is_default' => 0],
                ['name' => 'user', 'display_name' => 'User', 'storage_size' => 209715200, 'max_file_size' => 10485760, 'max_video_size' => 0, 'allow_video_upload' => 0, 'allow_video_convert' => 0, 'max_upload_count' => 10, 'daily_api_limit' => 500, 'priority' => 1, 'is_default' => 1],
                ['name' => 'vip1', 'display_name' => 'VIP1', 'storage_size' => 524288000, 'max_file_size' => 20971520, 'max_video_size' => 104857600, 'allow_video_upload' => 1, 'allow_video_convert' => 0, 'max_upload_count' => 20, 'daily_api_limit' => 2000, 'priority' => 2, 'is_default' => 0],
                ['name' => 'vip2', 'display_name' => 'VIP2', 'storage_size' => 1073741824, 'max_file_size' => 52428800, 'max_video_size' => 209715200, 'allow_video_upload' => 1, 'allow_video_convert' => 1, 'max_upload_count' => 50, 'daily_api_limit' => 5000, 'priority' => 3, 'is_default' => 0],
                ['name' => 'vip3', 'display_name' => 'VIP3', 'storage_size' => 5368709120, 'max_file_size' => 104857600, 'max_video_size' => 524288000, 'allow_video_upload' => 1, 'allow_video_convert' => 1, 'max_upload_count' => 100, 'daily_api_limit' => 20000, 'priority' => 4, 'is_default' => 0],
                ['name' => 'svip', 'display_name' => 'SVIP', 'storage_size' => 0, 'max_file_size' => 524287700480, 'max_video_size' => 0, 'allow_video_upload' => 1, 'allow_video_convert' => 1, 'max_upload_count' => 999, 'daily_api_limit' => 999999, 'priority' => 99, 'is_default' => 0],
            ];

            $groupStmt = $db->prepare('INSERT OR IGNORE INTO user_groups (name, display_name, storage_size, max_file_size, max_video_size, allow_video_upload, allow_video_convert, max_upload_count, daily_api_limit, priority, is_default) VALUES (:name, :display_name, :storage_size, :max_file_size, :max_video_size, :allow_video_upload, :allow_video_convert, :max_upload_count, :daily_api_limit, :priority, :is_default)');
            foreach ($defaultGroups as $group) {
                $groupStmt->reset();
                foreach ($group as $key => $value) {
                    $groupStmt->bindValue(':' . $key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
                }
                $groupStmt->execute();
            }
        }

        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
    }

    migrateDatabase($db);
    $db->close();
}

function generateInviteCode(int $length = 16): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $code = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $code;
}

/**
 * Get singleton SQLite3 connection.
 * Steady-state executes ZERO schema/migration queries (gated by APCu + PRAGMA user_version).
 */
function getDatabase(): SQLite3
{
    static $db = null;
    static $boundPath = null;

    if ($db !== null && $boundPath === DB_PATH) {
        return $db;
    }

    if ($db !== null) {
        @$db->close();
        $db = null;
    }

    $schemaCacheKey = 'schema_ready_v' . DB_SCHEMA_VERSION;
    $schemaReady = false;
    $dbExists = is_file(DB_PATH) && filesize(DB_PATH) > 0;

    if ($dbExists) {
        $found = false;
        $cached = cacheGet($schemaCacheKey, $found);
        if ($found && $cached === true) {
            $schemaReady = true;
        }
    }

    if (!$dbExists) {
        initDatabase();
        $dbExists = true;
    }

    $db = new SQLite3(DB_PATH);
    $boundPath = DB_PATH;
    configureSqliteConnection($db, false);

    if (!$schemaReady) {
        $currentVersion = (int)$db->querySingle('PRAGMA user_version');
        if ($currentVersion < DB_SCHEMA_VERSION) {
            $hasAdmin = $db->querySingle("SELECT 1 FROM sqlite_master WHERE type='table' AND name='admin_settings'");
            if (!$hasAdmin) {
                $db->close();
                $db = null;
                initDatabase();
                $db = new SQLite3(DB_PATH);
                configureSqliteConnection($db, false);
            } else {
                migrateDatabase($db);
            }
        }
        cacheSet($schemaCacheKey, true, 3600);
    }

    return $db;
}

/**
 * Create all missing tables, columns, and composite indexes, enable WAL mode,
 * and bump PRAGMA user_version so steady-state requests skip migration completely.
 */
function migrateDatabase(SQLite3 $db): void
{
    @$db->exec('PRAGMA journal_mode=WAL');

    $result = $db->query('PRAGMA table_info(users)');
    $columns = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $columns[] = $row['name'];
    }

    if (!in_array('group_id', $columns, true)) {
        $db->exec('ALTER TABLE users ADD COLUMN group_id INTEGER DEFAULT 0');
    }
    if (!in_array('role', $columns, true)) {
        $db->exec('ALTER TABLE users ADD COLUMN role TEXT DEFAULT "user"');
    }
    if (!in_array('password_change_required', $columns, true)) {
        $db->exec('ALTER TABLE users ADD COLUMN password_change_required INTEGER DEFAULT 0');
    }
    if (!in_array('password_change_reason', $columns, true)) {
        $db->exec('ALTER TABLE users ADD COLUMN password_change_reason TEXT DEFAULT ""');
    }

    $result = $db->query('PRAGMA table_info(images)');
    $imageColumns = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $imageColumns[] = $row['name'];
    }
    if (!in_array('delete_token', $imageColumns, true)) {
        $db->exec('ALTER TABLE images ADD COLUMN delete_token TEXT DEFAULT ""');
    }
    if (!in_array('album_id', $imageColumns, true)) {
        $db->exec('ALTER TABLE images ADD COLUMN album_id INTEGER DEFAULT 0');
    }

    $result = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='videos'");
    if (!$result->fetchArray()) {
        $db->exec('
            CREATE TABLE IF NOT EXISTS videos (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                filename TEXT NOT NULL UNIQUE,
                original_name TEXT NOT NULL,
                file_path TEXT NOT NULL,
                file_size INTEGER NOT NULL,
                file_type TEXT NOT NULL,
                duration REAL DEFAULT 0,
                width INTEGER DEFAULT 0,
                height INTEGER DEFAULT 0,
                md5 TEXT NOT NULL,
                sha256 TEXT NOT NULL,
                upload_ip TEXT DEFAULT "",
                views INTEGER DEFAULT 0,
                is_public INTEGER DEFAULT 1,
                is_deleted INTEGER DEFAULT 0,
                user_id INTEGER DEFAULT 0,
                album_id INTEGER DEFAULT 0,
                delete_token TEXT DEFAULT "",
                deleted_at DATETIME,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ');
    } else {
        $result = $db->query('PRAGMA table_info(videos)');
        $videoColumns = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $videoColumns[] = $row['name'];
        }
        if (!in_array('delete_token', $videoColumns, true)) {
            $db->exec('ALTER TABLE videos ADD COLUMN delete_token TEXT DEFAULT ""');
        }
        if (!in_array('deleted_at', $videoColumns, true)) {
            $db->exec('ALTER TABLE videos ADD COLUMN deleted_at DATETIME');
        }
        if (!in_array('album_id', $videoColumns, true)) {
            $db->exec('ALTER TABLE videos ADD COLUMN album_id INTEGER DEFAULT 0');
        }
    }

    $result = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='albums'");
    if (!$result->fetchArray()) {
        $db->exec('
            CREATE TABLE IF NOT EXISTS albums (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                user_id INTEGER NOT NULL,
                cover_image_id INTEGER DEFAULT 0,
                is_default INTEGER DEFAULT 0,
                image_count INTEGER DEFAULT 0,
                share_token TEXT DEFAULT "",
                is_public INTEGER DEFAULT 0,
                password TEXT DEFAULT "",
                expires_at DATETIME,
                view_count INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ');
    } else {
        $albumResult = $db->query('PRAGMA table_info(albums)');
        $albumColumns = [];
        while ($row = $albumResult->fetchArray(SQLITE3_ASSOC)) {
            $albumColumns[] = $row['name'];
        }
        if (!in_array('image_count', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN image_count INTEGER DEFAULT 0');
        }
        if (!in_array('is_default', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN is_default INTEGER DEFAULT 0');
        }
        if (!in_array('share_token', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN share_token TEXT DEFAULT ""');
        }
        if (!in_array('is_public', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN is_public INTEGER DEFAULT 0');
        }
        if (!in_array('password', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN password TEXT DEFAULT ""');
        }
        if (!in_array('expires_at', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN expires_at DATETIME');
        }
        if (!in_array('view_count', $albumColumns, true)) {
            $db->exec('ALTER TABLE albums ADD COLUMN view_count INTEGER DEFAULT 0');
        }
    }

    $result = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='user_groups'");
    if (!$result->fetchArray()) {
        $db->exec('
            CREATE TABLE IF NOT EXISTS user_groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                display_name TEXT NOT NULL,
                storage_size INTEGER DEFAULT 104857600,
                max_file_size INTEGER DEFAULT 10485760,
                max_video_size INTEGER DEFAULT 209715200,
                allow_video_upload INTEGER DEFAULT 0,
                allow_video_convert INTEGER DEFAULT 0,
                max_upload_count INTEGER DEFAULT 10,
                daily_api_limit INTEGER DEFAULT 1000,
                priority INTEGER DEFAULT 0,
                is_default INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ');
    }
    $groupCount = (int)$db->querySingle('SELECT COUNT(*) FROM user_groups');
    if ($groupCount === 0) {
        $db->exec("INSERT OR IGNORE INTO user_groups (name, display_name, storage_size, max_file_size, max_video_size, allow_video_upload, allow_video_convert, max_upload_count, daily_api_limit, priority, is_default) VALUES
            ('guest', 'Guest', 52428800, 5242880, 0, 0, 0, 5, 100, 0, 0),
            ('user', 'User', 209715200, 10485760, 0, 0, 0, 10, 1000, 1, 1),
            ('vip1', 'VIP1', 524288000, 52428800, 209715200, 1, 0, 20, 5000, 2, 0),
            ('vip2', 'VIP2', 1073741824, 104857600, 524288000, 1, 1, 50, 10000, 3, 0),
            ('vip3', 'VIP3', 5368709120, 209715200, 1073741824, 1, 1, 100, 50000, 4, 0),
            ('svip', 'SVIP', 5368709120, 524287700480, 0, 1, 1, 999, 999999, 99, 0)
        ");
    }

    $db->exec('
        CREATE TABLE IF NOT EXISTS upload_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER DEFAULT 0,
            username TEXT DEFAULT "",
            filename TEXT NOT NULL,
            original_name TEXT NOT NULL,
            file_type TEXT NOT NULL,
            file_size INTEGER DEFAULT 0,
            upload_ip TEXT DEFAULT "",
            user_agent TEXT DEFAULT "",
            status TEXT DEFAULT "success",
            error_message TEXT DEFAULT "",
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS activity_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            action_type TEXT NOT NULL,
            user_id INTEGER DEFAULT 0,
            username TEXT DEFAULT "",
            ip TEXT DEFAULT "",
            user_agent TEXT DEFAULT "",
            details TEXT DEFAULT "",
            status TEXT DEFAULT "success",
            error_message TEXT DEFAULT "",
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS api_request_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            api_endpoint TEXT NOT NULL,
            http_method TEXT NOT NULL,
            request_ip TEXT DEFAULT "",
            user_agent TEXT DEFAULT "",
            request_headers TEXT DEFAULT "",
            request_body TEXT DEFAULT "",
            request_params TEXT DEFAULT "",
            response_code INTEGER DEFAULT 0,
            response_body TEXT DEFAULT "",
            response_time REAL DEFAULT 0,
            user_id INTEGER DEFAULT 0,
            api_key_id INTEGER DEFAULT 0,
            api_key_name TEXT DEFAULT "",
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS api_rate_limits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            api_key_id INTEGER NOT NULL,
            window_start DATETIME NOT NULL,
            request_count INTEGER DEFAULT 0,
            FOREIGN KEY (api_key_id) REFERENCES api_keys(id)
        )
    ');

    $db->exec('
        CREATE TABLE IF NOT EXISTS security_rate_limits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            key TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 1,
            window_start INTEGER NOT NULL,
            UNIQUE(key, window_start)
        )
    ');

    $columns = $db->query('PRAGMA table_info(api_keys)');
    $existingColumns = [];
    while ($col = $columns->fetchArray(SQLITE3_ASSOC)) {
        $existingColumns[] = $col['name'];
    }
    if (!in_array('permissions', $existingColumns, true)) {
        $db->exec("ALTER TABLE api_keys ADD COLUMN permissions TEXT DEFAULT ''");
    }
    if (!in_array('rate_limit', $existingColumns, true)) {
        $db->exec('ALTER TABLE api_keys ADD COLUMN rate_limit INTEGER DEFAULT 60');
    }
    if (!in_array('expires_at', $existingColumns, true)) {
        $db->exec('ALTER TABLE api_keys ADD COLUMN expires_at DATETIME');
    }
    if (!in_array('json_max_repos', $existingColumns, true)) {
        $db->exec('ALTER TABLE api_keys ADD COLUMN json_max_repos INTEGER DEFAULT 0');
    }
    if (!in_array('json_max_versions', $existingColumns, true)) {
        $db->exec('ALTER TABLE api_keys ADD COLUMN json_max_versions INTEGER DEFAULT 0');
    }

    // Drop legacy removed modules (character cards, scene cards, JSON sync)
    foreach ([
        'character_card_tokens', 'character_card_permissions', 'character_card_upload_tokens', 'character_cards',
        'scene_card_tokens', 'scene_card_permissions', 'scene_card_upload_tokens', 'scene_cards',
        'json_sync_conflicts', 'json_sync_devices', 'json_sync_files',
        'token_user_mapping', 'auto_register_tokens'
    ] as $legacyTable) {
        @$db->exec('DROP TABLE IF EXISTS ' . $legacyTable);
    }

    // Deduplicate api_rate_limits before adding unique composite index
    @$db->exec('
        DELETE FROM api_rate_limits
        WHERE id NOT IN (
            SELECT MIN(id) FROM api_rate_limits GROUP BY api_key_id, window_start
        )
    ');

    // Create all standard + high-performance composite indexes
    $indexes = [
        // images
        'CREATE INDEX IF NOT EXISTS idx_filename ON images(filename)',
        'CREATE INDEX IF NOT EXISTS idx_file_path ON images(file_path)',
        'CREATE INDEX IF NOT EXISTS idx_created_at ON images(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_user_id ON images(user_id)',
        'CREATE INDEX IF NOT EXISTS idx_images_public_created ON images(is_deleted, is_public, created_at DESC)',
        'CREATE INDEX IF NOT EXISTS idx_images_user_album ON images(user_id, is_deleted, album_id, created_at DESC)',
        'CREATE INDEX IF NOT EXISTS idx_images_album_deleted ON images(album_id, is_deleted, created_at DESC)',
        'CREATE INDEX IF NOT EXISTS idx_images_md5 ON images(md5)',
        'CREATE INDEX IF NOT EXISTS idx_images_delete_token ON images(delete_token)',
        'CREATE INDEX IF NOT EXISTS idx_images_ip_created ON images(upload_ip, created_at)',
        // videos
        'CREATE INDEX IF NOT EXISTS idx_videos_filename ON videos(filename)',
        'CREATE INDEX IF NOT EXISTS idx_videos_file_path ON videos(file_path)',
        'CREATE INDEX IF NOT EXISTS idx_videos_created_at ON videos(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_videos_user_id ON videos(user_id)',
        'CREATE INDEX IF NOT EXISTS idx_videos_public_created ON videos(is_deleted, is_public, created_at DESC)',
        'CREATE INDEX IF NOT EXISTS idx_videos_user_album ON videos(user_id, is_deleted, album_id, created_at DESC)',
        'CREATE INDEX IF NOT EXISTS idx_videos_album_deleted ON videos(album_id, is_deleted, created_at DESC)',
        'CREATE INDEX IF NOT EXISTS idx_videos_md5 ON videos(md5)',
        'CREATE INDEX IF NOT EXISTS idx_videos_delete_token ON videos(delete_token)',
        'CREATE INDEX IF NOT EXISTS idx_videos_ip_created ON videos(upload_ip, created_at)',
        // albums
        'CREATE INDEX IF NOT EXISTS idx_albums_user_id ON albums(user_id)',
        'CREATE INDEX IF NOT EXISTS idx_albums_share_token ON albums(share_token)',
        // api_keys & rate limits
        'CREATE INDEX IF NOT EXISTS idx_api_keys_user_id ON api_keys(user_id)',
        'CREATE UNIQUE INDEX IF NOT EXISTS idx_api_rate_limits_unique ON api_rate_limits(api_key_id, window_start)',
        'CREATE INDEX IF NOT EXISTS idx_rate_key ON security_rate_limits(key)',
        'CREATE INDEX IF NOT EXISTS idx_rate_window ON security_rate_limits(window_start)',
        // invitations
        'CREATE INDEX IF NOT EXISTS idx_invitations_code_used ON invitations(code, is_used)',
        // logs
        'CREATE INDEX IF NOT EXISTS idx_upload_logs_user_id ON upload_logs(user_id)',
        'CREATE INDEX IF NOT EXISTS idx_upload_logs_created_at ON upload_logs(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_upload_logs_ip ON upload_logs(upload_ip)',
        'CREATE INDEX IF NOT EXISTS idx_activity_logs_action ON activity_logs(action_type)',
        'CREATE INDEX IF NOT EXISTS idx_activity_logs_user_id ON activity_logs(user_id)',
        'CREATE INDEX IF NOT EXISTS idx_activity_logs_created_at ON activity_logs(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_api_request_logs_endpoint ON api_request_logs(api_endpoint)',
        'CREATE INDEX IF NOT EXISTS idx_api_request_logs_ip ON api_request_logs(request_ip)',
        'CREATE INDEX IF NOT EXISTS idx_api_request_logs_user_id ON api_request_logs(user_id)',
        'CREATE INDEX IF NOT EXISTS idx_api_request_logs_created_at ON api_request_logs(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_api_request_logs_response_code ON api_request_logs(response_code)',
    ];

    foreach ($indexes as $sql) {
        $db->exec($sql);
    }

    syncBuiltInAdminUser($db);

    $db->exec('PRAGMA user_version = ' . (int)DB_SCHEMA_VERSION);
}

/**
 * Ensure the built-in admin account from admin_settings is also present in `users`
 * so admin permissions, user groups, quotas, albums, and profile management work uniformly.
 */
function syncBuiltInAdminUser(SQLite3 $db): void
{
    $adminRow = $db->querySingle("SELECT admin_username, password_hash FROM admin_settings WHERE admin_username = 'admin' LIMIT 1", true);
    if (!$adminRow || empty($adminRow['password_hash'])) {
        return;
    }

    $username = (string)$adminRow['admin_username'];
    $passwordHash = (string)$adminRow['password_hash'];

    $svipGroupId = (int)$db->querySingle("SELECT id FROM user_groups WHERE name = 'svip' LIMIT 1");
    if ($svipGroupId <= 0) {
        $svipGroupId = (int)$db->querySingle('SELECT id FROM user_groups ORDER BY priority DESC LIMIT 1');
    }

    $stmt = $db->prepare('SELECT id, role, group_id, is_active FROM users WHERE username = :u LIMIT 1');
    $stmt->bindValue(':u', $username, SQLITE3_TEXT);
    $existing = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    if (!$existing) {
        $ins = $db->prepare('
            INSERT INTO users (username, password, email, role, group_id, is_active, api_quota, created_at, updated_at)
            VALUES (:u, :p, "", "admin", :gid, 1, 999999, beijing_time(), beijing_time())
        ');
        $ins->bindValue(':u', $username, SQLITE3_TEXT);
        $ins->bindValue(':p', $passwordHash, SQLITE3_TEXT);
        $ins->bindValue(':gid', $svipGroupId, SQLITE3_INTEGER);
        $ins->execute();
    } else {
        $updates = [];
        if (($existing['role'] ?? '') !== 'admin') {
            $updates[] = 'role = "admin"';
        }
        if (empty($existing['is_active'])) {
            $updates[] = 'is_active = 1';
        }
        if ((int)($existing['group_id'] ?? 0) <= 0 && $svipGroupId > 0) {
            $updates[] = 'group_id = ' . (int)$svipGroupId;
        }
        if (!empty($updates)) {
            $db->exec('UPDATE users SET ' . implode(', ', $updates) . ', updated_at = beijing_time() WHERE id = ' . (int)$existing['id']);
        }
    }
}

/**
 * Bulk-load all config key/value pairs in 1 query, cached in L1 + APCu.
 */
function getAllConfig(): array
{
    return cacheRemember('config:all', 300, function () {
        $db = getDatabase();
        $result = $db->query('SELECT key, value FROM config');
        $map = [];
        if ($result !== false) {
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $map[$row['key']] = $row['value'];
            }
        }
        return $map;
    });
}

function getConfig(string $key, $default = null)
{
    $all = getAllConfig();

    if (array_key_exists($key, $all)) {
        $value = $all[$key];
        if ($value === 'true') return true;
        if ($value === 'false') return false;
        if (is_numeric($value)) return $value;
        return $value;
    }

    return $default;
}

function setConfig(string $key, $value): bool
{
    $db = getDatabase();
    $strValue = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
    $stmt = $db->prepare('INSERT OR REPLACE INTO config (key, value) VALUES (:key, :value)');
    $stmt->bindValue(':key', $key, SQLITE3_TEXT);
    $stmt->bindValue(':value', $strValue, SQLITE3_TEXT);
    $ok = $stmt->execute() !== false;
    if ($ok) {
        cacheDelete('config:all');
    }
    return $ok;
}

<?php
/**
 * WiPic (Wi-Pic 图床) Shared Layout & SVG Icon Helpers
 * PHP 7.4+ compatible.
 */

if (!function_exists('wipic_site_name')) {
    function wipic_site_name(): string
    {
        if (function_exists('getConfig')) {
            $name = trim((string)getConfig('site_name', 'Wi-Pic 图床'));
            if ($name !== '') {
                return $name;
            }
        }
        return 'Wi-Pic 图床';
    }
}

if (!function_exists('wipic_e')) {
    function wipic_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('wipic_asset_version')) {
    function wipic_asset_version(): string
    {
        static $ver = null;
        if ($ver !== null) {
            return $ver;
        }
        $cssPath = dirname(__DIR__) . '/assets/css/app.css';
        $jsPath = dirname(__DIR__) . '/assets/js/app.js';
        $t1 = is_file($cssPath) ? (int)@filemtime($cssPath) : 1;
        $t2 = is_file($jsPath) ? (int)@filemtime($jsPath) : 1;
        $ver = (string)max($t1, $t2);
        return $ver;
    }
}

if (!function_exists('wipic_icon')) {
    /**
     * Render a crisp minimal inline SVG icon (Lucide-inspired, 1.75 stroke).
     */
    function wipic_icon(string $name, int $size = 18, string $class = ''): string
    {
        $paths = [
            'logo' => '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5" fill="currentColor" stroke="none"/><path d="M21 15l-5-5L5 21"/>',
            'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>',
            'moon' => '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
            'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
            'cloud-upload' => '<path d="M16 16l-4-4-4 4"/><path d="M12 12v9"/><path d="M20.39 18.39A5 5 0 0 0 18 9h-1.26A8 8 0 1 0 3 16.3"/>',
            'image' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>',
            'video' => '<rect x="2" y="5" width="14" height="14" rx="2"/><polygon points="22 7 16 12 22 17 22 7"/>',
            'grid' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            'list' => '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
            'folder' => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
            'search' => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'copy' => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
            'check' => '<polyline points="20 6 9 17 4 12"/>',
            'check-circle' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
            'trash' => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
            'eye' => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
            'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'external-link' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
            'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'share' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>',
            'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
            'users' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'log-in' => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/>',
            'log-out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
            'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
            'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
            'key' => '<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
            'code' => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>',
            'terminal' => '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>',
            'layers' => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
            'sliders' => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
            'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'x' => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'menu' => '<line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>',
            'chevron-left' => '<polyline points="15 18 9 12 15 6"/>',
            'chevron-right' => '<polyline points="9 18 15 12 9 6"/>',
            'chevron-down' => '<polyline points="6 9 12 15 18 9"/>',
            'arrow-left' => '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
            'arrow-right' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
            'alert-triangle' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'info' => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
            'file-json' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><path d="M10 13a1 1 0 0 0-1 1v1a1 1 0 0 1-1 1 1 1 0 0 1 1 1v1a1 1 0 0 0 1 1"/><path d="M14 13a1 1 0 0 1 1 1v1a1 1 0 0 0 1 1 1 1 0 0 0-1 1v1a1 1 0 0 1-1 1"/>',
            'database' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
            'hard-drive' => '<line x1="22" y1="12" x2="2" y2="12"/><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/><line x1="6" y1="16" x2="6.01" y2="16"/><line x1="10" y1="16" x2="10.01" y2="16"/>',
            'bar-chart' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
            'clock' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
            'lock' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
            'unlock' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
            'refresh' => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
            'play' => '<polygon points="5 3 19 12 5 21 5 3"/>',
            'filter' => '<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>',
            'home' => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
            'edit' => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
            'maximize' => '<polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/>',
            'globe' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
            'zap' => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
            'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
            'card' => '<rect x="3" y="4" width="18" height="16" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/>',
        ];

        $inner = $paths[$name] ?? $paths['info'];
        $cls = 'icon' . ($class !== '' ? ' ' . wipic_e($class) : '');
        return '<svg class="' . $cls . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
    }
}

if (!function_exists('wipic_render_head')) {
    /**
     * Render <!DOCTYPE html>, <head> with zero-flash theme script, shared app.css, and open <body>.
     *
     * Options:
     * - base_path: string (default '', use '../' for admin/*)
     * - csrf_token: string (optional, outputs meta + window.__CSRF_TOKEN__)
     * - extra_css: string (optional inline <style> block content)
     * - body_class: string (optional)
     */
    function wipic_render_head(string $title, array $options = []): void
    {
        $basePath = (string)($options['base_path'] ?? '');
        $csrfToken = isset($options['csrf_token']) ? (string)$options['csrf_token'] : '';
        $extraCss = (string)($options['extra_css'] ?? '');
        $bodyClass = trim((string)($options['body_class'] ?? ''));
        $ver = wipic_asset_version();

        echo "<!DOCTYPE html>\n";
        echo "<html lang=\"zh-CN\">\n";
        echo "<head>\n";
        echo "    <meta charset=\"UTF-8\">\n";
        echo "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n";
        echo "    <title>" . wipic_e($title) . "</title>\n";
        if ($csrfToken !== '') {
            echo "    <meta name=\"csrf-token\" content=\"" . wipic_e($csrfToken) . "\">\n";
        }
        // Zero-flash theme initialization before stylesheet paint
        echo "    <script>(function(){try{var t=localStorage.getItem('wipic-theme')||localStorage.getItem('theme');if(t!=='dark'&&t!=='light'){t=(window.matchMedia&&window.matchMedia('(prefers-color-scheme:dark)').matches)?'dark':'light';}document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','light');}})();</script>\n";
        echo "    <link rel=\"stylesheet\" href=\"" . wipic_e($basePath . 'assets/css/app.css?v=' . $ver) . "\">\n";
        if ($csrfToken !== '') {
            echo "    <script>window.__CSRF_TOKEN__ = " . json_encode($csrfToken) . ";</script>\n";
        }
        if ($extraCss !== '') {
            echo "    <style>\n" . $extraCss . "\n    </style>\n";
        }
        echo "</head>\n";
        echo $bodyClass !== '' ? '<body class="' . wipic_e($bodyClass) . "\">\n" : "<body>\n";
    }
}

if (!function_exists('wipic_render_navbar')) {
    /**
     * Render sticky studio top navbar + mobile navigation drawer.
     *
     * @param string $active Active nav key: 'index'|'upload'|'square'|'manage'|'api'|'profile'
     * @param array  $options ['logged_in' => bool, 'user' => ?array, 'base_path' => string]
     */
    function wipic_render_navbar(string $active = '', array $options = []): void
    {
        $basePath = (string)($options['base_path'] ?? '');
        $loggedIn = !empty($options['logged_in']);
        $user = isset($options['user']) && is_array($options['user']) ? $options['user'] : null;
        $isAdmin = !empty($options['is_admin'])
            || ($user && (($user['role'] ?? '') === 'admin'))
            || (isset($_SESSION) && !empty($_SESSION['is_admin']) && $_SESSION['is_admin'] === true)
            || (isset($_SESSION) && (($_SESSION['role'] ?? '') === 'admin'));
        $username = $user
            ? (string)($user['username'] ?? '')
            : ($isAdmin ? (string)($_SESSION['admin_username'] ?? 'admin') : '');
        $initial = $username !== '' ? strtoupper(substr($username, 0, 1)) : 'U';

        $items = [
            'index'  => ['label' => '首页', 'href' => $basePath . 'index.php'],
            'upload' => ['label' => '上传', 'href' => $basePath . 'upload.php'],
            'square' => ['label' => '广场', 'href' => $basePath . 'square.php'],
            'manage' => ['label' => '管理', 'href' => $basePath . 'manage.php'],
            'api'    => ['label' => 'API',  'href' => $basePath . 'api.php'],
        ];
        ?>
<header class="topbar">
    <div class="container container-lg topbar-inner">
        <div class="topbar-left">
            <a href="<?php echo wipic_e($basePath . 'index.php'); ?>" class="brand">
                <span class="brand-mark"><?php echo wipic_icon('logo', 16); ?></span>
                <span><?php echo wipic_e(wipic_site_name()); ?></span>
            </a>
            <ul class="nav-links">
                <?php foreach ($items as $key => $item): ?>
                    <li><a href="<?php echo wipic_e($item['href']); ?>" class="nav-link<?php echo $active === $key ? ' active' : ''; ?>"><?php echo wipic_e($item['label']); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="topbar-actions">
            <button type="button" class="icon-btn" data-theme-toggle title="切换主题" aria-label="切换主题">
                <span class="theme-icon-sun"><?php echo wipic_icon('sun', 16); ?></span>
                <span class="theme-icon-moon"><?php echo wipic_icon('moon', 16); ?></span>
            </button>
            <?php if ($isAdmin): ?>
                <a href="<?php echo wipic_e($basePath . 'admin/index.php'); ?>" class="btn btn-primary btn-sm" title="进入管理后台">
                    <?php echo wipic_icon('shield', 14); ?>
                    <span>管理后台</span>
                </a>
            <?php endif; ?>
            <?php if ($loggedIn && $user): ?>
                <a href="<?php echo wipic_e($basePath . 'profile.php'); ?>" class="user-pill" title="个人中心">
                    <span class="user-avatar"><?php echo wipic_e($initial); ?></span>
                    <span><?php echo wipic_e($username); ?></span>
                </a>
                <a href="<?php echo wipic_e($basePath . 'logout.php'); ?>" class="btn btn-secondary btn-sm">退出</a>
            <?php elseif ($isAdmin): ?>
                <a href="<?php echo wipic_e($basePath . 'admin/index.php'); ?>" class="user-pill" title="管理员">
                    <span class="user-avatar"><?php echo wipic_e($initial); ?></span>
                    <span><?php echo wipic_e($username); ?></span>
                </a>
                <a href="<?php echo wipic_e($basePath . 'logout.php'); ?>" class="btn btn-secondary btn-sm">退出</a>
            <?php else: ?>
                <a href="<?php echo wipic_e($basePath . 'login.php'); ?>" class="btn btn-secondary btn-sm">登录</a>
                <a href="<?php echo wipic_e($basePath . 'register.php'); ?>" class="btn btn-primary btn-sm">注册</a>
            <?php endif; ?>
            <button type="button" class="icon-btn mobile-menu-btn" data-mobile-menu-toggle aria-label="菜单">
                <?php echo wipic_icon('menu', 18); ?>
            </button>
        </div>
    </div>
</header>
<div class="mobile-drawer" id="wipicMobileDrawer">
    <div class="mobile-drawer-panel">
        <?php foreach ($items as $key => $item): ?>
            <a href="<?php echo wipic_e($item['href']); ?>" class="nav-link<?php echo $active === $key ? ' active' : ''; ?>"><?php echo wipic_e($item['label']); ?></a>
        <?php endforeach; ?>
        <div class="mobile-drawer-divider"></div>
        <?php if ($isAdmin): ?>
            <a href="<?php echo wipic_e($basePath . 'admin/index.php'); ?>" class="nav-link">管理后台</a>
        <?php endif; ?>
        <?php if ($loggedIn && $user): ?>
            <a href="<?php echo wipic_e($basePath . 'profile.php'); ?>" class="nav-link<?php echo $active === 'profile' ? ' active' : ''; ?>">个人中心 (<?php echo wipic_e($username); ?>)</a>
            <a href="<?php echo wipic_e($basePath . 'logout.php'); ?>" class="nav-link text-danger">退出登录</a>
        <?php elseif ($isAdmin): ?>
            <a href="<?php echo wipic_e($basePath . 'logout.php'); ?>" class="nav-link text-danger">退出登录 (<?php echo wipic_e($username); ?>)</a>
        <?php else: ?>
            <a href="<?php echo wipic_e($basePath . 'login.php'); ?>" class="nav-link">登录</a>
            <a href="<?php echo wipic_e($basePath . 'register.php'); ?>" class="nav-link">注册账号</a>
        <?php endif; ?>
    </div>
</div>
        <?php
    }
}

if (!function_exists('wipic_render_footer')) {
    /**
     * Render compact site footer + shared app.js and close </body></html>.
     *
     * Options:
     * - base_path: string (default '')
     * - show_footer: bool (default true)
     * - extra_scripts: string (optional inline <script> or tags appended after app.js)
     */
    function wipic_render_footer(array $options = []): void
    {
        $basePath = (string)($options['base_path'] ?? '');
        $showFooter = array_key_exists('show_footer', $options) ? (bool)$options['show_footer'] : true;
        $extraScripts = (string)($options['extra_scripts'] ?? '');
        $ver = wipic_asset_version();

        if ($showFooter): ?>
<footer class="site-footer">
    <div class="container container-lg footer-inner">
        <span>&copy; 2023-2026 <?php echo wipic_e(wipic_site_name()); ?> · 简洁稳定的图片与媒体托管服务</span>
        <div class="footer-links">
            <a href="<?php echo wipic_e($basePath . 'upload.php'); ?>">上传</a>
            <a href="<?php echo wipic_e($basePath . 'square.php'); ?>">广场</a>
            <a href="<?php echo wipic_e($basePath . 'manage.php'); ?>">管理</a>
            <a href="<?php echo wipic_e($basePath . 'api.php'); ?>">API 文档</a>
        </div>
    </div>
</footer>
        <?php endif;
        echo '<script src="' . wipic_e($basePath . 'assets/js/app.js?v=' . $ver) . "\"></script>\n";
        if ($extraScripts !== '') {
            echo $extraScripts . "\n";
        }
        echo "</body>\n</html>\n";
    }
}

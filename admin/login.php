<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../includes/layout.php';

sendSecurityHeaders();
ensureSession();
ensureCsrfSession();

if (isAdminLoggedIn()) {
    header('Location: /admin/index.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfOrApiKey();

    $rlKey = clientRateLimitKey('admin_login');
    if (rateLimitIsBlocked($rlKey, 10, 300)) {
        $error = '尝试次数过多，请 5 分钟后再试';
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if ($username === '' || $password === '') {
            $error = '请输入用户名和密码';
        } else {
            $result = loginAdmin($username, $password);
            if ($result['success']) {
                regenerateSession(true);
                header('Location: /admin/index.php');
                exit;
            } else {
                rateLimitHit($rlKey, 10, 300);
                $error = $result['error'] ?? '用户名或密码错误';
            }
        }
    }
}

wipic_render_head('管理员登录 - ' . wipic_site_name(), [
    'base_path' => '../',
    'csrf_token' => getCsrfToken(),
]);
?>
<main class="auth-page">
    <div class="auth-topbar">
        <a href="../index.php" class="btn btn-ghost btn-sm">
            <?php echo wipic_icon('arrow-left', 15); ?>
            <span>返回首页</span>
        </a>
        <button type="button" class="icon-btn" data-theme-toggle title="切换主题" aria-label="切换主题">
            <span class="theme-icon-sun"><?php echo wipic_icon('sun', 16); ?></span>
            <span class="theme-icon-moon"><?php echo wipic_icon('moon', 16); ?></span>
        </button>
    </div>

    <div class="auth-card">
        <div class="auth-header">
            <a href="../index.php" class="brand">
                <span class="brand-mark"><?php echo wipic_icon('shield', 16); ?></span>
                <span><?php echo wipic_e(wipic_site_name()); ?> · 管理后台</span>
            </a>
            <h1>管理员登录</h1>
            <p>请使用管理员凭据访问系统控制台</p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo wipic_icon('alert-triangle', 16); ?>
                <span><?php echo wipic_e($error); ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="">
            <?php echo csrfField(); ?>
            <div class="form-group">
                <label class="form-label" for="adminUsername">用户名</label>
                <input type="text" class="form-control" id="adminUsername" name="username" placeholder="请输入管理员用户名" value="<?php echo wipic_e($_POST['username'] ?? ''); ?>" required autofocus autocomplete="username">
            </div>

            <div class="form-group">
                <label class="form-label" for="adminPassword">密码</label>
                <input type="password" class="form-control" id="adminPassword" name="password" placeholder="请输入密码" required autocomplete="current-password">
            </div>

            <button type="submit" class="btn btn-primary btn-block mt-4">
                <?php echo wipic_icon('log-in', 16); ?>
                <span>登录控制台</span>
            </button>
        </form>

        <div class="auth-footer">
            <a href="../login.php">用户登录</a>
            <a href="../index.php">返回前台首页</a>
        </div>
    </div>
</main>
<?php
wipic_render_footer([
    'base_path' => '../',
    'show_footer' => false,
]);

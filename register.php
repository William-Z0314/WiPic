<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();
ensureSession();
ensureCsrfSession();

if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$error = '';
$success = '';
$usernameVal = '';
$inviteVal = '';
$requireInvite = (bool)getConfig('require_invite', true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfOrApiKey();

    $rlKey = clientRateLimitKey('register');
    if (rateLimitIsBlocked($rlKey, 5, 600)) {
        $error = '注册尝试过多，请稍后再试';
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $inviteCode = trim((string)($_POST['invite_code'] ?? ''));
        $usernameVal = $username;
        $inviteVal = $inviteCode;

        if ($username === '' || $password === '') {
            $error = '请填写所有必填字段';
        } else {
            $pwErrors = validatePasswordStrength($password);
            if (!empty($pwErrors)) {
                $error = implode('；', $pwErrors);
            } else {
                $result = registerUser($username, $password, $inviteCode);
                if ($result['success']) {
                    $success = '注册成功，即将跳转到登录页...';
                    $usernameVal = '';
                    $inviteVal = '';
                    rateLimitHit($rlKey, 5, 600);
                    header('Refresh: 2; URL=login.php');
                } else {
                    $error = $result['error'] ?? '注册失败';
                    rateLimitHit($rlKey, 5, 600);
                }
            }
        }
    }
}

$csrfToken = getCsrfToken();

wipic_render_head('注册 - ' . wipic_site_name(), [
    'csrf_token' => $csrfToken,
]);
?>

<div class="auth-topbar">
    <a href="index.php" class="btn btn-ghost btn-sm">
        <?php echo wipic_icon('arrow-left', 15); ?>
        <span>返回首页</span>
    </a>
    <button type="button" class="icon-btn" data-theme-toggle title="切换主题" aria-label="切换主题">
        <span class="theme-icon-sun"><?php echo wipic_icon('sun', 16); ?></span>
        <span class="theme-icon-moon"><?php echo wipic_icon('moon', 16); ?></span>
    </button>
</div>

<main class="auth-page">
    <div class="auth-card">
        <div class="auth-header">
            <a href="index.php" class="brand">
                <span class="brand-mark"><?php echo wipic_icon('logo', 16); ?></span>
                <span><?php echo wipic_e(wipic_site_name()); ?></span>
            </a>
            <h1>创建账号</h1>
            <p>注册以管理个人相册、文件与 API 密钥</p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo wipic_icon('alert-triangle', 16); ?>
                <div><?php echo wipic_e($error); ?></div>
            </div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="status">
                <?php echo wipic_icon('check-circle', 16); ?>
                <div><?php echo wipic_e($success); ?></div>
            </div>
        <?php endif; ?>

        <?php if ($requireInvite): ?>
            <div class="alert alert-info">
                <?php echo wipic_icon('key', 16); ?>
                <div>当前站点开启了邀请制注册，请填写有效邀请码。</div>
            </div>
        <?php endif; ?>

        <form method="POST" action="register.php" novalidate id="registerForm">
            <?php echo csrfField(); ?>
            <div class="form-group">
                <label for="regUsername" class="form-label">用户名 <span class="req">*</span></label>
                <input type="text" id="regUsername" name="username" class="form-control"
                    value="<?php echo wipic_e($usernameVal); ?>"
                    placeholder="3-32 个字符，字母/数字/下划线"
                    minlength="3" maxlength="32" pattern="[A-Za-z0-9_]{3,32}"
                    autocomplete="username" required autofocus>
            </div>

            <div class="form-group">
                <label for="regPassword" class="form-label">密码 <span class="req">*</span></label>
                <input type="password" id="regPassword" name="password" class="form-control"
                    placeholder="至少 8 位，需同时包含字母和数字"
                    minlength="8" autocomplete="new-password" required>
                <p class="form-hint">至少 8 位字符，必须同时包含英文字母与数字。</p>
            </div>

            <?php if ($requireInvite): ?>
                <div class="form-group">
                    <label for="regInvite" class="form-label">邀请码 <span class="req">*</span></label>
                    <input type="text" id="regInvite" name="invite_code" class="form-control mono"
                        value="<?php echo wipic_e($inviteVal); ?>"
                        placeholder="请输入邀请码" required>
                    <p class="form-hint">如无邀请码，请联系站点管理员获取。</p>
                </div>
            <?php endif; ?>

            <button type="submit" class="btn btn-primary btn-block">注册账号</button>
        </form>

        <div class="auth-footer">
            <span>已有账号？</span>
            <a href="login.php">返回登录</a>
        </div>
    </div>
</main>

<?php
wipic_render_footer(['show_footer' => false]);

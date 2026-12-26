<?php

require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();
ensureSession();
ensureCsrfSession();

$forcePasswordChange = isset($_GET['force_password_change'])
    && $_GET['force_password_change'] == '1'
    && !empty($_SESSION['password_change_required']);

$alreadyAdmin = isAdminLoggedIn();
$alreadyUser = isLoggedIn();
if ($alreadyUser && !$alreadyAdmin && !$forcePasswordChange) {
    header('Location: index.php');
    exit;
}

/**
 * 校验本地安全跳转路径，防止开放重定向
 */
function sanitizeLocalRedirect(string $target): string
{
    $target = trim($target);
    if ($target === '' || strpos($target, '//') === 0 || strpos($target, '\\') !== false) {
        return 'index.php';
    }
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*:#', $target)) {
        return 'index.php';
    }
    if (preg_match('/[\r\n]/', $target)) {
        return 'index.php';
    }
    return $target;
}

$redirectParam = sanitizeLocalRedirect((string)($_GET['redirect'] ?? $_POST['redirect'] ?? ''));
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfOrApiKey();

    $rlKey = clientRateLimitKey('login');
    if (rateLimitIsBlocked($rlKey, 10, 300)) {
        $error = '尝试次数过多，请 5 分钟后再试';
        logActivity('login', [
            'user_id' => 0,
            'username' => $_POST['username'] ?? '',
            'status' => 'error',
            'error_message' => 'rate_limited',
        ]);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $error]);
        exit;
    }

    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = '请输入用户名和密码';
        logActivity('login', [
            'user_id' => 0,
            'username' => $username,
            'status' => 'error',
            'error_message' => $error,
        ]);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $error]);
        exit;
    }

    $result = loginUser($username, $password);
    if ($result['success']) {
        $isAdminAccount = (($result['user']['role'] ?? '') === 'admin');
        if ($isAdminAccount) {
            $_SESSION['is_admin'] = true;
            $_SESSION['admin_username'] = $result['user']['username'];
        }

        logActivity('login', [
            'user_id' => $result['user']['id'] ?? 0,
            'username' => $username,
            'status' => 'success',
        ]);

        $response = [
            'success' => true,
            'is_admin' => $isAdminAccount,
            'username' => (string)($result['user']['username'] ?? $username),
            'redirect' => $redirectParam,
            'admin_redirect' => 'admin/index.php',
            'password_change_required' => !empty($result['user']['password_change_required']),
            'password_change_reason' => (string)($result['user']['password_change_reason'] ?? ''),
        ];

        if ($response['password_change_required']) {
            $_SESSION['temp_user_id'] = $result['user']['id'];
            $_SESSION['temp_username'] = $result['user']['username'];
            $_SESSION['password_change_required'] = true;
            $_SESSION['password_change_reason'] = $response['password_change_reason'];
            $response['redirect'] = 'login.php?force_password_change=1';
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response);
        exit;
    }

    $adminResult = loginAdmin($username, $password);
    if ($adminResult['success']) {
        logActivity('admin_login', [
            'user_id' => 0,
            'username' => $adminResult['admin']['username'] ?? $username,
            'status' => 'success',
        ]);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'is_admin' => true,
            'username' => (string)($adminResult['admin']['username'] ?? $username),
            'redirect' => $redirectParam,
            'admin_redirect' => 'admin/index.php',
            'password_change_required' => false,
            'password_change_reason' => '',
        ]);
        exit;
    }

    $error = $result['error'] ?? '用户名或密码错误';
    logActivity('login', [
        'user_id' => 0,
        'username' => $username,
        'status' => 'error',
        'error_message' => $error,
    ]);
    rateLimitHit($rlKey, 10, 300);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $error]);
    exit;
}

$passwordChangeReason = $forcePasswordChange ? (string)($_SESSION['password_change_reason'] ?? '') : '';
$adminDisplayName = $alreadyAdmin
    ? (string)($_SESSION['admin_username'] ?? ($_SESSION['username'] ?? 'admin'))
    : '';
$csrfToken = getCsrfToken();

wipic_render_head('登录 - ' . wipic_site_name(), [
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
            <h1 id="formTitle"><?php echo $forcePasswordChange ? '请修改密码' : ($alreadyAdmin ? '管理员已登录' : '登录账号'); ?></h1>
            <p id="formSubtitle"><?php echo $forcePasswordChange ? '完成密码更新后即可继续使用' : ($alreadyAdmin ? '请选择进入管理后台或返回主站' : '支持普通用户与管理员统一登录'); ?></p>
        </div>

        <div id="errorMessage" class="alert alert-danger hidden" role="alert"></div>
        <div id="successMessage" class="alert alert-success hidden" role="status"></div>

        <?php if ($forcePasswordChange): ?>
            <div class="alert alert-warning">
                <?php echo wipic_icon('alert-triangle', 16); ?>
                <div>
                    <div style="font-weight: 600; margin-bottom: 4px;">管理员要求你修改密码</div>
                    <?php if ($passwordChangeReason !== ''): ?>
                        <div class="text-xs" style="color: var(--text-secondary);">原因：<?php echo wipic_e($passwordChangeReason); ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <form id="passwordChangeForm">
                <div class="form-group">
                    <label for="changePasswordUsername" class="form-label">用户名</label>
                    <input type="text" id="changePasswordUsername" class="form-control" value="<?php echo wipic_e($_SESSION['temp_username'] ?? ($_SESSION['username'] ?? '')); ?>" readonly>
                </div>
                <div class="form-group">
                    <label for="newPassword" class="form-label">新密码</label>
                    <input type="password" id="newPassword" class="form-control" placeholder="请输入新密码（至少 8 位，包含字母与数字）" minlength="6" required autofocus>
                </div>
                <div class="form-group">
                    <label for="confirmPassword" class="form-label">确认新密码</label>
                    <input type="password" id="confirmPassword" class="form-control" placeholder="请再次输入新密码" minlength="6" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block" id="changePwdSubmit">确认修改密码</button>
            </form>
        <?php else: ?>
            <div id="adminChoicePanel" class="<?php echo $alreadyAdmin ? '' : 'hidden'; ?>">
                <div class="alert alert-info" style="margin-bottom: 16px;">
                    <?php echo wipic_icon('shield', 16); ?>
                    <div>
                        <div style="font-weight: 600;">欢迎回来，<span id="adminChoiceName"><?php echo wipic_e($adminDisplayName); ?></span></div>
                        <div class="text-xs" style="color: var(--text-secondary);">检测到管理员权限，请选择要进入的界面</div>
                    </div>
                </div>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <a id="enterAdminBtn" href="admin/index.php" class="btn btn-primary btn-block">
                        <?php echo wipic_icon('shield', 16); ?>
                        <span>进入管理后台</span>
                    </a>
                    <a id="enterSiteBtn" href="<?php echo wipic_e($redirectParam); ?>" class="btn btn-secondary btn-block">
                        <?php echo wipic_icon('home', 16); ?>
                        <span>进入图床首页</span>
                    </a>
                    <a href="logout.php" class="btn btn-ghost btn-block btn-sm" style="margin-top: 4px;">退出当前账号</a>
                </div>
            </div>

            <form id="loginForm" method="POST" action="login.php" class="<?php echo $alreadyAdmin ? 'hidden' : ''; ?>">
                <?php echo csrfField(); ?>
                <?php if ($redirectParam !== 'index.php'): ?>
                    <input type="hidden" name="redirect" value="<?php echo wipic_e($redirectParam); ?>">
                <?php endif; ?>
                <div class="form-group">
                    <label for="loginUsername" class="form-label">用户名</label>
                    <input type="text" name="username" id="loginUsername" class="form-control" placeholder="请输入用户名或管理员账号" autocomplete="username" required <?php echo $alreadyAdmin ? '' : 'autofocus'; ?>>
                </div>
                <div class="form-group">
                    <label for="loginPassword" class="form-label">密码</label>
                    <input type="password" name="password" id="loginPassword" class="form-control" placeholder="请输入密码" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block" id="loginSubmit">登录</button>
            </form>

            <div id="authFooter" class="auth-footer<?php echo $alreadyAdmin ? ' hidden' : ''; ?>">
                <span>还没有账号？</span>
                <a href="register.php">立即注册</a>
            </div>
        <?php endif; ?>
    </div>
</main>

<?php
$extraScripts = <<<JS
<script>
(function() {
    function showError(msg) {
        var err = document.getElementById('errorMessage');
        var ok = document.getElementById('successMessage');
        if (err) { err.textContent = msg; err.classList.remove('hidden'); }
        if (ok) ok.classList.add('hidden');
    }
    function showSuccess(msg) {
        var err = document.getElementById('errorMessage');
        var ok = document.getElementById('successMessage');
        if (ok) { ok.textContent = msg; ok.classList.remove('hidden'); }
        if (err) err.classList.add('hidden');
    }

    var loginForm = document.getElementById('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            var submitBtn = document.getElementById('loginSubmit');
            if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = '登录中...'; }

            try {
                var formData = new FormData(loginForm);
                var csrf = WiPic.csrfToken();
                var res = await fetch('login.php', {
                    method: 'POST',
                    credentials: 'include',
                    headers: csrf ? { 'X-CSRF-Token': csrf } : {},
                    body: formData
                });
                var result = await res.json();
                if (result && result.success) {
                    if (result.password_change_required) {
                        window.location.href = 'login.php?force_password_change=1';
                        return;
                    }
                    if (result.is_admin) {
                        var choicePanel = document.getElementById('adminChoicePanel');
                        var footerEl = document.getElementById('authFooter');
                        var titleEl = document.getElementById('formTitle');
                        var subEl = document.getElementById('formSubtitle');
                        var nameEl = document.getElementById('adminChoiceName');
                        var adminBtn = document.getElementById('enterAdminBtn');
                        var siteBtn = document.getElementById('enterSiteBtn');
                        var errEl = document.getElementById('errorMessage');
                        if (errEl) errEl.classList.add('hidden');
                        if (nameEl) nameEl.textContent = result.username || 'admin';
                        if (adminBtn && result.admin_redirect) adminBtn.setAttribute('href', result.admin_redirect);
                        if (siteBtn && result.redirect) siteBtn.setAttribute('href', result.redirect);
                        if (titleEl) titleEl.textContent = '管理员登录成功';
                        if (subEl) subEl.textContent = '请选择进入管理后台或返回主站';
                        loginForm.classList.add('hidden');
                        if (footerEl) footerEl.classList.add('hidden');
                        if (choicePanel) choicePanel.classList.remove('hidden');
                        return;
                    }
                    window.location.href = result.redirect || 'index.php';
                    return;
                }
                showError((result && result.error) || '登录失败');
            } catch (err) {
                showError('服务异常，请重试');
            } finally {
                if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = '登录'; }
            }
        });
    }

    var pwdForm = document.getElementById('passwordChangeForm');
    if (pwdForm) {
        pwdForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            var newPassword = document.getElementById('newPassword').value;
            var confirmPassword = document.getElementById('confirmPassword').value;

            if (newPassword.length < 6) {
                showError('密码长度至少为 6 位');
                return;
            }
            if (newPassword !== confirmPassword) {
                showError('两次输入的密码不一致');
                return;
            }

            var submitBtn = document.getElementById('changePwdSubmit');
            if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = '提交中...'; }

            try {
                var csrf = WiPic.csrfToken();
                var headers = { 'Content-Type': 'application/json' };
                if (csrf) headers['X-CSRF-Token'] = csrf;

                var res = await fetch('api/v1/user.php', {
                    method: 'POST',
                    credentials: 'include',
                    headers: headers,
                    body: JSON.stringify({
                        action: 'change_password',
                        new_password: newPassword,
                        csrf_token: csrf
                    })
                });
                var result = await res.json();
                if (result && result.success) {
                    showSuccess('密码修改成功，正在跳转...');
                    setTimeout(function() { window.location.href = 'index.php'; }, 1200);
                    return;
                }
                showError((result && result.error) || '修改失败');
            } catch (err) {
                showError('网络错误，请重试');
            } finally {
                if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = '确认修改密码'; }
            }
        });
    }
})();
</script>
JS;

wipic_render_footer([
    'show_footer'   => false,
    'extra_scripts' => $extraScripts,
]);

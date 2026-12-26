<?php
require_once __DIR__ . '/includes/layout.php';

if (!headers_sent() && http_response_code() === 200) {
    http_response_code(404);
}

$extraCss = <<<CSS
.error-card {
    width: 100%;
    max-width: 440px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    padding: 36px 28px;
    text-align: center;
    box-shadow: var(--shadow-sm);
}
.error-code {
    font-family: var(--font-mono);
    font-size: 48px;
    font-weight: 700;
    letter-spacing: -0.04em;
    color: var(--text);
    line-height: 1;
    margin-bottom: 12px;
}
.error-title {
    font-size: 17px;
    font-weight: 600;
    color: var(--text);
    margin-bottom: 6px;
}
.error-desc {
    font-size: 13.5px;
    color: var(--text-secondary);
    margin-bottom: 24px;
}
CSS;

wipic_render_head('404 - 资源不存在 · ' . wipic_site_name(), [
    'base_path' => '/',
    'extra_css' => $extraCss,
]);
?>

<div class="auth-topbar">
    <button type="button" class="icon-btn" data-theme-toggle title="切换主题" aria-label="切换主题">
        <span class="theme-icon-sun"><?php echo wipic_icon('sun', 16); ?></span>
        <span class="theme-icon-moon"><?php echo wipic_icon('moon', 16); ?></span>
    </button>
</div>

<main class="auth-page">
    <div class="error-card">
        <div class="empty-icon" style="margin-bottom: 18px;">
            <?php echo wipic_icon('image', 22); ?>
        </div>
        <div class="error-code">404</div>
        <h1 class="error-title">图片或资源不存在</h1>
        <p class="error-desc">请求的页面或媒体资源已被删除、移动，或链接地址有误。</p>
        <div class="flex items-center gap-2" style="justify-content: center;">
            <a href="/index.php" class="btn btn-primary btn-sm">
                <?php echo wipic_icon('home', 15); ?>
                <span>返回首页</span>
            </a>
            <a href="/square.php" class="btn btn-secondary btn-sm">
                <?php echo wipic_icon('grid', 15); ?>
                <span>浏览广场</span>
            </a>
        </div>
    </div>
</main>

<?php
wipic_render_footer(['base_path' => '/', 'show_footer' => false]);

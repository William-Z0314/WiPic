<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();

$loggedIn = isLoggedIn();
$currentUser = $loggedIn ? getCurrentUser() : null;

$page = max(1, (int)($_GET['page'] ?? 1));
$orderBy = (string)($_GET['order_by'] ?? 'created_at');
$orderDir = strtoupper((string)($_GET['order_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
if (!in_array($orderBy, ['created_at', 'views', 'file_size'], true)) {
    $orderBy = 'created_at';
}

$result = getImages([
    'page'        => $page,
    'per_page'    => 24,
    'public_only' => true,
    'order_by'    => $orderBy,
    'order_dir'   => $orderDir,
]);
$images = $result['data'];
$totalImages = (int)$result['pagination']['total'];
$totalPages = (int)$result['pagination']['total_pages'];
$stats = getStats();
$siteUrl = rtrim(getConfig('site_url', 'http://localhost'), '/');

if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}

wipic_render_head('图片广场 - ' . wipic_site_name());
wipic_render_navbar('square', [
    'logged_in' => $loggedIn,
    'user'      => $currentUser,
]);
?>

<main class="page-main">
    <div class="container container-lg">
        <div class="page-header">
            <div>
                <h1 class="page-title">图片广场</h1>
                <p class="page-subtitle">浏览社区公开分享的图片资源</p>
            </div>
            <div class="page-actions">
                <a href="upload.php" class="btn btn-primary btn-sm">
                    <?php echo wipic_icon('upload', 15); ?>
                    <span>上传图片</span>
                </a>
            </div>
        </div>

        <div class="stats-strip stats-strip-3 mb-6">
            <div class="stat-card">
                <div class="stat-label"><span>公开图片</span><?php echo wipic_icon('image', 14); ?></div>
                <div class="stat-value"><?php echo number_format($totalImages); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>总浏览量</span><?php echo wipic_icon('eye', 14); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_views'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>总存储占用</span><?php echo wipic_icon('hard-drive', 14); ?></div>
                <div class="stat-value"><?php echo wipic_e(formatFileSize((int)($stats['total_size'] ?? 0))); ?></div>
            </div>
        </div>

        <div class="toolbar">
            <div class="toolbar-group">
                <span class="text-sm text-secondary">第 <?php echo $page; ?> / <?php echo max(1, $totalPages); ?> 页 · 共 <?php echo number_format($totalImages); ?> 张图片</span>
            </div>
            <div class="toolbar-group">
                <select class="form-select form-select-sm" id="squareSort" style="width: auto;" aria-label="排序方式">
                    <option value="created_at-DESC" <?php echo $orderBy === 'created_at' && $orderDir === 'DESC' ? 'selected' : ''; ?>>最新上传</option>
                    <option value="views-DESC" <?php echo $orderBy === 'views' && $orderDir === 'DESC' ? 'selected' : ''; ?>>最多浏览</option>
                    <option value="file_size-DESC" <?php echo $orderBy === 'file_size' && $orderDir === 'DESC' ? 'selected' : ''; ?>>最大文件</option>
                    <option value="created_at-ASC" <?php echo $orderBy === 'created_at' && $orderDir === 'ASC' ? 'selected' : ''; ?>>最早上传</option>
                </select>
                <div class="flex items-center gap-1">
                    <button type="button" class="icon-btn active" data-view="grid" title="网格视图" aria-label="网格视图"><?php echo wipic_icon('grid', 15); ?></button>
                    <button type="button" class="icon-btn" data-view="list" title="列表视图" aria-label="列表视图"><?php echo wipic_icon('list', 15); ?></button>
                </div>
            </div>
        </div>

        <?php if (empty($images)): ?>
            <div class="empty-state">
                <div class="empty-icon"><?php echo wipic_icon('image', 22); ?></div>
                <h3>暂无公开图片</h3>
                <p>成为第一个向社区分享图片的用户</p>
                <a href="upload.php" class="btn btn-primary btn-sm">立即上传</a>
            </div>
        <?php else: ?>
            <div class="media-grid" id="galleryGrid">
                <?php foreach ($images as $image):
                    $imageUrl = $siteUrl . '/uploads/' . $image['file_path'];
                    $thumbUrl = $siteUrl . '/application/thumb.php?img=' . urlencode('/' . $image['file_path']);
                    $origName = (string)($image['original_name'] ?? $image['filename'] ?? '');
                    $sizeStr = formatFileSize((int)($image['file_size'] ?? 0));
                    $viewsStr = number_format((int)($image['views'] ?? 0));
                    $dateStr = date('Y-m-d H:i', strtotime((string)$image['created_at']));
                    $dimStr = (!empty($image['width']) && !empty($image['height']))
                        ? ((int)$image['width'] . '×' . (int)$image['height'])
                        : '';
                ?>
                    <article class="media-card"
                        data-filename="<?php echo wipic_e($image['filename']); ?>"
                        data-url="<?php echo wipic_e($imageUrl); ?>"
                        data-name="<?php echo wipic_e($origName); ?>"
                        data-size="<?php echo wipic_e($sizeStr); ?>"
                        data-views="<?php echo wipic_e($viewsStr); ?>"
                        data-date="<?php echo wipic_e($dateStr); ?>"
                        data-dim="<?php echo wipic_e($dimStr); ?>">
                        <div class="media-thumb js-open-lightbox">
                            <img src="<?php echo wipic_e($thumbUrl); ?>" alt="<?php echo wipic_e($origName); ?>" loading="lazy">
                            <div class="media-hover-bar">
                                <button type="button" class="media-action-btn js-open-lightbox" title="查看大图" aria-label="查看大图"><?php echo wipic_icon('eye', 14); ?></button>
                                <button type="button" class="media-action-btn js-copy-url" title="复制直链" aria-label="复制直链"><?php echo wipic_icon('copy', 14); ?></button>
                                <button type="button" class="media-action-btn js-copy-md" title="复制 Markdown" aria-label="复制 Markdown"><?php echo wipic_icon('code', 14); ?></button>
                            </div>
                        </div>
                        <div class="media-body">
                            <div style="min-width: 0; flex: 1;">
                                <div class="media-name" title="<?php echo wipic_e($origName); ?>"><?php echo wipic_e($origName); ?></div>
                                <div class="media-meta-list mt-2">
                                    <span><?php echo wipic_e($sizeStr); ?></span>
                                    <?php if ($dimStr !== ''): ?><span><?php echo wipic_e($dimStr); ?></span><?php endif; ?>
                                    <span class="media-meta-item"><?php echo wipic_icon('eye', 12); ?><?php echo wipic_e($viewsStr); ?></span>
                                </div>
                            </div>
                            <div class="media-list-extra">
                                <button type="button" class="btn btn-secondary btn-sm js-copy-url">复制链接</button>
                                <button type="button" class="btn btn-ghost btn-sm js-open-lightbox">预览</button>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="分页导航">
                    <?php if ($page > 1): ?>
                        <a class="page-link" href="?page=<?php echo $page - 1; ?>&order_by=<?php echo urlencode($orderBy); ?>&order_dir=<?php echo urlencode($orderDir); ?>">上一页</a>
                    <?php endif; ?>
                    <?php
                    $start = max(1, $page - 2);
                    $end = min($totalPages, $page + 2);
                    for ($i = $start; $i <= $end; $i++): ?>
                        <?php if ($i === $page): ?>
                            <span class="page-link current"><?php echo $i; ?></span>
                        <?php else: ?>
                            <a class="page-link" href="?page=<?php echo $i; ?>&order_by=<?php echo urlencode($orderBy); ?>&order_dir=<?php echo urlencode($orderDir); ?>"><?php echo $i; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="page-link" href="?page=<?php echo $page + 1; ?>&order_by=<?php echo urlencode($orderBy); ?>&order_dir=<?php echo urlencode($orderDir); ?>">下一页</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<?php
$extraScripts = <<<JS
<script>
(function() {
    var grid = document.getElementById('galleryGrid');
    var sortSelect = document.getElementById('squareSort');

    if (sortSelect) {
        sortSelect.addEventListener('change', function() {
            var parts = sortSelect.value.split('-');
            var url = new URL(window.location.href);
            url.searchParams.set('order_by', parts[0]);
            url.searchParams.set('order_dir', parts[1]);
            url.searchParams.set('page', '1');
            window.location.href = url.toString();
        });
    }

    document.querySelectorAll('[data-view]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var view = btn.getAttribute('data-view');
            document.querySelectorAll('[data-view]').forEach(function(b) { b.classList.remove('active'); });
            btn.classList.add('active');
            if (grid) {
                grid.classList.toggle('list-view', view === 'list');
            }
        });
    });

    if (grid) {
        grid.addEventListener('click', function(e) {
            var card = e.target.closest('.media-card');
            if (!card) return;

            if (e.target.closest('.js-copy-url')) {
                e.stopPropagation();
                WiPic.copy(card.getAttribute('data-url'));
                return;
            }
            if (e.target.closest('.js-copy-md')) {
                e.stopPropagation();
                var links = WiPic.formatLinks(card.getAttribute('data-url'), card.getAttribute('data-name'));
                WiPic.copy(links.markdown);
                return;
            }
            if (e.target.closest('.js-open-lightbox')) {
                WiPic.lightbox.open({
                    url: card.getAttribute('data-url'),
                    type: 'image',
                    title: card.getAttribute('data-name'),
                    meta: [
                        card.getAttribute('data-dim'),
                        card.getAttribute('data-size'),
                        '浏览: ' + card.getAttribute('data-views'),
                        card.getAttribute('data-date')
                    ]
                });
            }
        });
    }
})();
</script>
JS;

wipic_render_footer(['extra_scripts' => $extraScripts]);

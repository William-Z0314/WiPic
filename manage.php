<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();
ensureSession();
if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

$currentUser = getCurrentUser();
$csrfToken = getCsrfToken();

ensureUserDefaultAlbum($currentUser['id']);
$userAlbums = getUserAlbums($currentUser['id']);

$page = max(1, (int)($_GET['page'] ?? 1));
$search = trim((string)($_GET['search'] ?? ''));
$orderBy = (string)($_GET['order_by'] ?? 'created_at');
$orderDir = strtoupper((string)($_GET['order_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
if (!in_array($orderBy, ['created_at', 'views', 'file_size'], true)) {
    $orderBy = 'created_at';
}
$albumFilter = isset($_GET['album_id']) ? (int)$_GET['album_id'] : 0;
$perPage = 20;
$offset = ($page - 1) * $perPage;

// 直接通过 SQLite UNION ALL 分页，避免 getImages/getVideos 的 100 条截断限制
$db = getDatabase();
$whereParts = ['is_deleted = 0', 'user_id = :user_id'];
if ($albumFilter > 0) {
    $whereParts[] = 'album_id = :album_id';
}
if ($search !== '') {
    $whereParts[] = '(filename LIKE :search OR original_name LIKE :search OR md5 LIKE :search)';
}
$whereSql = implode(' AND ', $whereParts);

$unionSql = "
    SELECT id, filename, original_name, file_path, file_size, file_type, width, height, views, album_id, created_at, NULL AS duration, 'image' AS media_type
    FROM images WHERE {$whereSql}
    UNION ALL
    SELECT id, filename, original_name, file_path, file_size, file_type, width, height, views, album_id, created_at, duration, 'video' AS media_type
    FROM videos WHERE {$whereSql}
";

$countStmt = $db->prepare("SELECT COUNT(*) AS cnt FROM ({$unionSql})");
$countStmt->bindValue(':user_id', (int)$currentUser['id'], SQLITE3_INTEGER);
if ($albumFilter > 0) {
    $countStmt->bindValue(':album_id', $albumFilter, SQLITE3_INTEGER);
}
if ($search !== '') {
    $countStmt->bindValue(':search', '%' . $search . '%', SQLITE3_TEXT);
}
$countRow = $countStmt->execute()->fetchArray(SQLITE3_ASSOC);
$totalImages = (int)($countRow['cnt'] ?? 0);
$totalPages = (int)ceil($totalImages / $perPage);

$listStmt = $db->prepare("SELECT * FROM ({$unionSql}) ORDER BY {$orderBy} {$orderDir}, id DESC LIMIT :limit OFFSET :offset");
$listStmt->bindValue(':user_id', (int)$currentUser['id'], SQLITE3_INTEGER);
if ($albumFilter > 0) {
    $listStmt->bindValue(':album_id', $albumFilter, SQLITE3_INTEGER);
}
if ($search !== '') {
    $listStmt->bindValue(':search', '%' . $search . '%', SQLITE3_TEXT);
}
$listStmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
$listStmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
$listRes = $listStmt->execute();
$images = [];
while ($row = $listRes->fetchArray(SQLITE3_ASSOC)) {
    $images[] = $row;
}

$albumMap = [];
foreach ($userAlbums as $alb) {
    $albumMap[(int)$alb['id']] = $alb['name'];
}

$siteUrl = rtrim(getConfig('site_url', 'http://localhost'), '/');

if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}

wipic_render_head('文件管理 - ' . wipic_site_name(), [
    'csrf_token' => $csrfToken,
]);
wipic_render_navbar('manage', [
    'logged_in' => true,
    'user'      => $currentUser,
]);
?>

<main class="page-main">
    <div class="container container-lg">
        <div class="page-header">
            <div>
                <h1 class="page-title">文件管理</h1>
                <p class="page-subtitle">共 <?php echo number_format($totalImages); ?> 个文件 · 支持搜索、相册筛选与批量移动</p>
            </div>
            <div class="page-actions">
                <a href="profile.php" class="btn btn-secondary btn-sm">
                    <?php echo wipic_icon('folder', 15); ?>
                    <span>相册管理</span>
                </a>
                <a href="upload.php" class="btn btn-primary btn-sm">
                    <?php echo wipic_icon('upload', 15); ?>
                    <span>上传文件</span>
                </a>
            </div>
        </div>

        <form class="toolbar" method="GET" action="manage.php">
            <div class="search-box">
                <span class="search-icon"><?php echo wipic_icon('search', 15); ?></span>
                <input type="text" name="search" class="form-control form-control-sm" placeholder="搜索文件名或 MD5..." value="<?php echo wipic_e($search); ?>">
            </div>

            <div class="toolbar-group">
                <select name="album_id" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                    <option value="0">全部相册</option>
                    <?php foreach ($userAlbums as $album): ?>
                        <option value="<?php echo (int)$album['id']; ?>" <?php echo $albumFilter === (int)$album['id'] ? 'selected' : ''; ?>>
                            <?php echo wipic_e($album['name']); ?> (<?php echo (int)($album['image_count'] ?? 0); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="order_by" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                    <option value="created_at" <?php echo $orderBy === 'created_at' ? 'selected' : ''; ?>>按上传时间</option>
                    <option value="views" <?php echo $orderBy === 'views' ? 'selected' : ''; ?>>按浏览量</option>
                    <option value="file_size" <?php echo $orderBy === 'file_size' ? 'selected' : ''; ?>>按文件大小</option>
                </select>

                <select name="order_dir" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                    <option value="DESC" <?php echo $orderDir === 'DESC' ? 'selected' : ''; ?>>降序</option>
                    <option value="ASC" <?php echo $orderDir === 'ASC' ? 'selected' : ''; ?>>升序</option>
                </select>

                <button type="submit" class="btn btn-primary btn-sm">筛选</button>
                <?php if ($search !== '' || $albumFilter > 0): ?>
                    <a href="manage.php" class="btn btn-ghost btn-sm">重置</a>
                <?php endif; ?>

                <div class="flex items-center gap-1" style="margin-left: 4px;">
                    <button type="button" class="icon-btn active" data-view-mode="grid" title="网格视图" aria-label="网格视图"><?php echo wipic_icon('grid', 15); ?></button>
                    <button type="button" class="icon-btn" data-view-mode="list" title="列表视图" aria-label="列表视图"><?php echo wipic_icon('list', 15); ?></button>
                </div>
            </div>
        </form>

        <div class="batch-bar" id="batchActions">
            <div class="flex items-center gap-3">
                <span style="font-weight: 600; color: var(--accent);">已选择 <span id="selectedCount">0</span> 个文件</span>
                <button type="button" class="btn btn-ghost btn-sm" id="selectAllPageBtn">全选本页</button>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" class="btn btn-secondary btn-sm" id="openMoveBtn">
                    <?php echo wipic_icon('folder', 14); ?>
                    <span>移动到相册</span>
                </button>
                <button type="button" class="btn btn-ghost btn-sm" id="clearSelectBtn">取消选择</button>
            </div>
        </div>

        <?php if (empty($images)): ?>
            <div class="empty-state">
                <div class="empty-icon"><?php echo wipic_icon('image', 22); ?></div>
                <h3>暂无文件</h3>
                <p><?php echo $search !== '' ? '没有匹配当前搜索条件的文件' : '上传你的第一张图片或视频开始使用'; ?></p>
                <a href="upload.php" class="btn btn-primary btn-sm">上传文件</a>
            </div>
        <?php else: ?>
            <div class="media-grid" id="manageGrid">
                <?php foreach ($images as $item):
                    $isVideo = (($item['media_type'] ?? '') === 'video') || isset($item['duration']) || (isset($item['file_type']) && strpos((string)$item['file_type'], 'video') !== false);
                    $itemType = $isVideo ? 'video' : 'image';
                    $itemId = (int)$item['id'];
                    $fullUrl = $siteUrl . '/uploads/' . $item['file_path'];
                    $thumbUrl = $isVideo ? $fullUrl : ($siteUrl . '/application/thumb.php?img=' . urlencode('/' . $item['file_path']));
                    $origName = (string)($item['original_name'] ?? $item['filename'] ?? '');
                    $albumName = $albumMap[(int)($item['album_id'] ?? 0)] ?? '默认';
                    $dimOrDur = ($isVideo && isset($item['duration']))
                        ? formatDuration($item['duration'])
                        : ((int)($item['width'] ?? 0) . '×' . (int)($item['height'] ?? 0));
                    $sizeStr = formatFileSize((int)($item['file_size'] ?? 0));
                    $dateStr = date('Y-m-d', strtotime((string)$item['created_at']));
                    $viewsStr = number_format((int)($item['views'] ?? 0));
                ?>
                    <article class="media-card"
                        data-id="<?php echo $itemId; ?>"
                        data-type="<?php echo $itemType; ?>"
                        data-filename="<?php echo wipic_e($item['filename']); ?>"
                        data-name="<?php echo wipic_e($origName); ?>"
                        data-url="<?php echo wipic_e($fullUrl); ?>"
                        data-size="<?php echo wipic_e($sizeStr); ?>"
                        data-dim="<?php echo wipic_e($dimOrDur); ?>"
                        data-views="<?php echo wipic_e($viewsStr); ?>"
                        data-date="<?php echo wipic_e($dateStr); ?>"
                        data-album="<?php echo wipic_e($albumName); ?>">
                        <div class="media-thumb js-preview-trigger">
                            <input type="checkbox" class="media-check js-item-check" aria-label="选择 <?php echo wipic_e($origName); ?>">
                            <?php if ($isVideo): ?>
                                <video src="<?php echo wipic_e($thumbUrl); ?>" preload="metadata" muted></video>
                                <span class="media-type-badge"><?php echo wipic_icon('play', 11); ?><span><?php echo wipic_e($dimOrDur); ?></span></span>
                            <?php else: ?>
                                <img src="<?php echo wipic_e($thumbUrl); ?>" alt="<?php echo wipic_e($origName); ?>" loading="lazy">
                            <?php endif; ?>
                            <div class="media-hover-bar">
                                <button type="button" class="media-action-btn js-preview-btn" title="预览" aria-label="预览"><?php echo wipic_icon('eye', 14); ?></button>
                                <button type="button" class="media-action-btn js-copy-url-btn" title="复制直链" aria-label="复制直链"><?php echo wipic_icon('copy', 14); ?></button>
                                <button type="button" class="media-action-btn js-copy-md-btn" title="复制 Markdown" aria-label="复制 Markdown"><?php echo wipic_icon('code', 14); ?></button>
                                <button type="button" class="media-action-btn danger js-delete-btn" title="删除" aria-label="删除"><?php echo wipic_icon('trash', 14); ?></button>
                            </div>
                        </div>
                        <div class="media-body">
                            <div style="min-width: 0; flex: 1;">
                                <div class="media-name" title="<?php echo wipic_e($origName); ?>"><?php echo wipic_e($origName); ?></div>
                                <div class="media-meta-list mt-2">
                                    <span class="media-meta-item"><?php echo wipic_icon('folder', 12); ?><?php echo wipic_e($albumName); ?></span>
                                    <span class="media-meta-item"><?php echo wipic_e($sizeStr); ?></span>
                                    <span class="media-meta-item"><?php echo wipic_e($dimOrDur); ?></span>
                                    <span class="media-meta-item"><?php echo wipic_icon('eye', 12); ?><?php echo wipic_e($viewsStr); ?></span>
                                    <span class="media-meta-item"><?php echo wipic_e($dateStr); ?></span>
                                </div>
                            </div>
                            <div class="media-list-extra">
                                <button type="button" class="btn btn-secondary btn-sm js-copy-url-btn">复制</button>
                                <button type="button" class="btn btn-ghost btn-sm js-preview-btn">预览</button>
                                <button type="button" class="btn btn-danger-soft btn-sm js-delete-btn">删除</button>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="分页导航">
                    <?php
                    $baseQuery = 'search=' . urlencode($search) . '&order_by=' . urlencode($orderBy) . '&order_dir=' . urlencode($orderDir) . '&album_id=' . $albumFilter;
                    if ($page > 1): ?>
                        <a class="page-link" href="?page=<?php echo $page - 1; ?>&<?php echo $baseQuery; ?>">上一页</a>
                    <?php endif;
                    $start = max(1, $page - 2);
                    $end = min($totalPages, $page + 2);
                    for ($i = $start; $i <= $end; $i++): ?>
                        <?php if ($i === $page): ?>
                            <span class="page-link current"><?php echo $i; ?></span>
                        <?php else: ?>
                            <a class="page-link" href="?page=<?php echo $i; ?>&<?php echo $baseQuery; ?>"><?php echo $i; ?></a>
                        <?php endif; ?>
                    <?php endfor;
                    if ($page < $totalPages): ?>
                        <a class="page-link" href="?page=<?php echo $page + 1; ?>&<?php echo $baseQuery; ?>">下一页</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<div class="modal-backdrop" id="moveModal" role="dialog" aria-modal="true" aria-labelledby="moveModalTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="moveModalTitle">移动到相册</h3>
            <button type="button" class="icon-btn icon-btn-ghost" data-modal-close aria-label="关闭"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label for="targetAlbum" class="form-label">目标相册</label>
                <select id="targetAlbum" class="form-select">
                    <?php foreach ($userAlbums as $album): ?>
                        <option value="<?php echo (int)$album['id']; ?>"><?php echo wipic_e($album['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary btn-sm" data-modal-close>取消</button>
            <button type="button" class="btn btn-primary btn-sm" id="confirmMoveBtn">确认移动</button>
        </div>
    </div>
</div>

<?php
$extraScripts = <<<JS
<script>
(function() {
    var grid = document.getElementById('manageGrid');
    var batchBar = document.getElementById('batchActions');
    var selectedCountEl = document.getElementById('selectedCount');
    var selectedItems = { image: [], video: [] };

    document.querySelectorAll('[data-view-mode]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var mode = btn.getAttribute('data-view-mode');
            document.querySelectorAll('[data-view-mode]').forEach(function(b) { b.classList.remove('active'); });
            btn.classList.add('active');
            if (grid) {
                grid.classList.toggle('list-view', mode === 'list');
            }
        });
    });

    function updateBatchUI() {
        var total = selectedItems.image.length + selectedItems.video.length;
        if (batchBar) batchBar.classList.toggle('show', total > 0);
        if (selectedCountEl) selectedCountEl.textContent = String(total);
    }

    function setCardSelected(card, checked) {
        var id = parseInt(card.getAttribute('data-id'), 10);
        var type = card.getAttribute('data-type') || 'image';
        var list = selectedItems[type];
        var idx = list.indexOf(id);
        if (checked && idx === -1) list.push(id);
        if (!checked && idx !== -1) list.splice(idx, 1);
        card.classList.toggle('selected', checked);
        var cb = card.querySelector('.js-item-check');
        if (cb) cb.checked = checked;
    }

    function openCardPreview(card) {
        var url = card.getAttribute('data-url');
        var type = card.getAttribute('data-type');
        var name = card.getAttribute('data-name');
        WiPic.lightbox.open({
            url: url,
            type: type,
            title: name,
            meta: [
                '相册: ' + (card.getAttribute('data-album') || '默认'),
                card.getAttribute('data-dim'),
                card.getAttribute('data-size'),
                '浏览: ' + card.getAttribute('data-views'),
                card.getAttribute('data-date')
            ]
        });
    }

    async function deleteCard(card) {
        var id = card.getAttribute('data-id');
        var type = card.getAttribute('data-type') || 'image';
        var name = card.getAttribute('data-name') || card.getAttribute('data-filename');
        var label = type === 'video' ? '视频' : '图片';
        if (!confirm('确定要删除' + label + ' "' + name + '" 吗？此操作不可撤销。')) return;

        var url = 'api/v1/delete.php?id=' + encodeURIComponent(id) + (type === 'video' ? '&type=video' : '');
        var csrf = WiPic.csrfToken();
        try {
            var res = await fetch(url, {
                method: 'POST',
                credentials: 'include',
                headers: csrf ? { 'X-CSRF-Token': csrf } : {}
            });
            var data = await res.json();
            if (data && data.success) {
                setCardSelected(card, false);
                updateBatchUI();
                card.remove();
                WiPic.toast(label + '已删除', 'success');
            } else {
                WiPic.toast((data && data.error) || '删除失败', 'error');
            }
        } catch (err) {
            WiPic.toast('网络错误，删除失败', 'error');
        }
    }

    if (grid) {
        grid.addEventListener('change', function(e) {
            var cb = e.target.closest('.js-item-check');
            if (!cb) return;
            var card = cb.closest('.media-card');
            if (card) {
                setCardSelected(card, cb.checked);
                updateBatchUI();
            }
        });

        grid.addEventListener('click', function(e) {
            if (e.target.closest('.js-item-check')) return;
            var card = e.target.closest('.media-card');
            if (!card) return;

            if (e.target.closest('.js-copy-url-btn')) {
                e.stopPropagation();
                WiPic.copy(card.getAttribute('data-url'));
                return;
            }
            if (e.target.closest('.js-copy-md-btn')) {
                e.stopPropagation();
                var links = WiPic.formatLinks(card.getAttribute('data-url'), card.getAttribute('data-name'));
                WiPic.copy(links.markdown);
                return;
            }
            if (e.target.closest('.js-delete-btn')) {
                e.stopPropagation();
                deleteCard(card);
                return;
            }
            if (e.target.closest('.js-preview-btn') || e.target.closest('.js-preview-trigger')) {
                openCardPreview(card);
            }
        });
    }

    var selectAllBtn = document.getElementById('selectAllPageBtn');
    if (selectAllBtn) {
        selectAllBtn.addEventListener('click', function() {
            document.querySelectorAll('#manageGrid .media-card').forEach(function(card) {
                setCardSelected(card, true);
            });
            updateBatchUI();
        });
    }

    var clearBtn = document.getElementById('clearSelectBtn');
    if (clearBtn) {
        clearBtn.addEventListener('click', function() {
            selectedItems.image = [];
            selectedItems.video = [];
            document.querySelectorAll('#manageGrid .media-card').forEach(function(card) {
                card.classList.remove('selected');
                var cb = card.querySelector('.js-item-check');
                if (cb) cb.checked = false;
            });
            updateBatchUI();
        });
    }

    var openMoveBtn = document.getElementById('openMoveBtn');
    if (openMoveBtn) {
        openMoveBtn.addEventListener('click', function() {
            WiPic.modal.open('moveModal');
        });
    }

    var confirmMoveBtn = document.getElementById('confirmMoveBtn');
    if (confirmMoveBtn) {
        confirmMoveBtn.addEventListener('click', async function() {
            var targetAlbumId = parseInt(document.getElementById('targetAlbum').value, 10);
            if (!targetAlbumId || targetAlbumId <= 0) {
                WiPic.toast('请选择目标相册', 'error');
                return;
            }
            if (!selectedItems.image.length && !selectedItems.video.length) {
                WiPic.toast('请先选择要移动的文件', 'error');
                return;
            }
            var csrf = WiPic.csrfToken();
            var headers = { 'Content-Type': 'application/json' };
            if (csrf) headers['X-CSRF-Token'] = csrf;

            try {
                var res = await fetch('api/v1/album.php', {
                    method: 'POST',
                    credentials: 'include',
                    headers: headers,
                    body: JSON.stringify({
                        action: 'move',
                        target_album_id: targetAlbumId,
                        image_ids: selectedItems.image,
                        video_ids: selectedItems.video,
                        csrf_token: csrf
                    })
                });
                var data = await res.json();
                var ok = data && (data.result === 'success' || data.success === true || data.code === 200);
                if (ok) {
                    WiPic.toast('已移动 ' + (data.updated || 0) + ' 个文件到目标相册', 'success');
                    WiPic.modal.close('moveModal');
                    setTimeout(function() { location.reload(); }, 450);
                } else {
                    WiPic.toast((data && data.error) || '移动失败', 'error');
                }
            } catch (err) {
                WiPic.toast('网络错误，请重试', 'error');
            }
        });
    }
})();
</script>
JS;

wipic_render_footer(['extra_scripts' => $extraScripts]);

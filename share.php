<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();
ensureSession();
ensureCsrfSession();

$token = trim((string)($_GET['token'] ?? ''));
$password = (string)($_POST['password'] ?? '');
$error = '';

$loggedIn = isLoggedIn();
$currentUser = $loggedIn ? getCurrentUser() : null;
$csrfToken = getCsrfToken();

function share_render_error(int $status, string $title, string $desc, bool $loggedIn, ?array $currentUser): void
{
    http_response_code($status);
    wipic_render_head($title . ' - ' . wipic_site_name());
    wipic_render_navbar('', ['logged_in' => $loggedIn, 'user' => $currentUser]);
    echo '<main class="page-main"><div class="container container-sm"><div class="empty-state">';
    echo '<div class="empty-icon">' . wipic_icon('alert-triangle', 22) . '</div>';
    echo '<h3>' . wipic_e($title) . '</h3>';
    echo '<p>' . wipic_e($desc) . '</p>';
    echo '<a href="index.php" class="btn btn-secondary btn-sm">返回首页</a>';
    echo '</div></div></main>';
    wipic_render_footer();
    exit;
}

if ($token === '') {
    share_render_error(400, '缺少分享凭证', '链接参数不完整，请核对分享链接。', $loggedIn, $currentUser);
}

$album = getAlbumByToken($token);
if (!$album) {
    share_render_error(404, '分享链接不存在', '该相册分享链接无效或已被取消分享。', $loggedIn, $currentUser);
}

if (!isAlbumShareValid($album)) {
    share_render_error(403, '分享链接已失效', '此分享链接已过期或已被关闭访问。', $loggedIn, $currentUser);
}

$needsPassword = !empty($album['password']);
$verified = false;

if ($needsPassword) {
    if (isset($_SESSION['share_verified'][$token]) && $_SESSION['share_verified'][$token] === true) {
        $verified = true;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireCsrfOrApiKey();
        $rlKey = clientRateLimitKey('share_pwd_' . substr(hash('sha256', $token), 0, 12));
        if (rateLimitIsBlocked($rlKey, 10, 300)) {
            $error = '密码尝试次数过多，请 5 分钟后再试';
        } elseif ($password !== '' && verifyAlbumSharePassword($album, $password)) {
            $_SESSION['share_verified'][$token] = true;
            $verified = true;
        } else {
            rateLimitHit($rlKey, 10, 300);
            $error = '访问密码错误，请重试';
        }
    }
} else {
    $verified = true;
}

if ($verified) {
    incrementShareViewCount($album['id']);
}
if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}

$user = getUserById($album['user_id']);
$userName = $user ? $user['username'] : 'Unknown';
$siteUrl = rtrim((string)getConfig('site_url', 'http://localhost'), '/');

$userAlbums = [];
if ($loggedIn && $currentUser) {
    ensureUserDefaultAlbum($currentUser['id']);
    $userAlbums = getUserAlbums($currentUser['id']);
}

$extraCss = <<<CSS
.share-banner {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    padding: 20px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}
.share-meta {
    display: flex;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
    font-size: 13px;
    color: var(--text-muted);
    margin-top: 6px;
}
.share-meta span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.share-lightbox-nav {
    position: fixed;
    top: 50%;
    transform: translateY(-50%);
    width: 40px;
    height: 40px;
    border-radius: var(--radius-full);
    border: 1px solid rgba(255, 255, 255, 0.18);
    background: rgba(15, 23, 42, 0.72);
    color: #F4F4F5;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    z-index: 510;
    transition: background-color 0.15s ease;
}
.share-lightbox-nav:hover {
    background: var(--accent);
}
.share-lightbox-nav.prev { left: 16px; }
.share-lightbox-nav.next { right: 16px; }
.video-duration-tag {
    position: absolute;
    bottom: 8px;
    right: 8px;
    padding: 2px 6px;
    border-radius: var(--radius-xs);
    background: rgba(9, 9, 11, 0.78);
    color: #FFFFFF;
    font-size: 11px;
    font-family: var(--font-mono);
    pointer-events: none;
}
.video-play-center {
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    width: 40px;
    height: 40px;
    border-radius: var(--radius-full);
    background: rgba(9, 9, 11, 0.72);
    color: #FFFFFF;
    display: flex;
    align-items: center;
    justify-content: center;
    pointer-events: none;
}
CSS;

wipic_render_head($album['name'] . ' - ' . $userName . ' 分享的相册 - ' . wipic_site_name(), [
    'csrf_token' => $csrfToken,
    'extra_css' => $extraCss,
]);
wipic_render_navbar('', [
    'logged_in' => $loggedIn,
    'user' => $currentUser,
]);
?>
<main class="page-main">
    <div class="container container-lg">
        <?php if ($needsPassword && !$verified): ?>
            <div style="max-width: 400px; margin: 40px auto;">
                <div class="auth-card">
                    <div class="auth-header">
                        <div class="flex items-center gap-2 mb-3">
                            <span class="badge badge-warning"><?php echo wipic_icon('lock', 12); ?> 加密相册</span>
                        </div>
                        <h1><?php echo wipic_e($album['name']); ?></h1>
                        <p>由 <?php echo wipic_e($userName); ?> 分享 · 请输入访问密码查看内容</p>
                    </div>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger" role="alert">
                            <?php echo wipic_icon('alert-triangle', 16); ?>
                            <span><?php echo wipic_e($error); ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="">
                        <input type="hidden" name="csrf_token" value="<?php echo wipic_e($csrfToken); ?>">
                        <div class="form-group">
                            <label class="form-label" for="sharePwdInput">访问密码</label>
                            <input type="password" class="form-control" id="sharePwdInput" name="password" placeholder="请输入访问密码" required autofocus>
                        </div>
                        <button type="submit" class="btn btn-primary btn-block mt-4">
                            <?php echo wipic_icon('unlock', 15); ?>
                            <span>验证访问</span>
                        </button>
                    </form>
                </div>
            </div>
        <?php else: ?>
            <div class="share-banner">
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h1 class="page-title"><?php echo wipic_e($album['name']); ?></h1>
                        <span class="badge badge-accent">公开分享</span>
                    </div>
                    <div class="share-meta">
                        <span><?php echo wipic_icon('user', 14); ?> 分享者：<?php echo wipic_e($userName); ?></span>
                        <span><?php echo wipic_icon('image', 14); ?> <?php echo number_format((int)$album['image_count']); ?> 个文件</span>
                        <span><?php echo wipic_icon('eye', 14); ?> <?php echo number_format((int)$album['view_count']); ?> 次浏览</span>
                    </div>
                </div>
                <div class="page-actions">
                    <button type="button" class="btn btn-secondary btn-sm" data-copy="<?php echo wipic_e($siteUrl . '/share.php?token=' . urlencode($token)); ?>">
                        <?php echo wipic_icon('link', 14); ?>
                        <span>复制分享链接</span>
                    </button>
                </div>
            </div>

            <div id="batchToolbar" class="batch-bar">
                <div class="flex items-center gap-3 flex-wrap">
                    <label class="flex items-center gap-2 text-sm" style="cursor: pointer;">
                        <input type="checkbox" id="selectAllCheckbox" onchange="toggleSelectAll()">
                        <span>全选当前页</span>
                    </label>
                    <span id="selectedCount" class="badge badge-accent">已选择 0 项</span>
                </div>
                <div class="flex items-center gap-2 flex-wrap">
                    <?php if ($loggedIn): ?>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openBatchCopyModal()">
                            <?php echo wipic_icon('folder', 14); ?>
                            <span>复制到相册</span>
                        </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="downloadSelected()">
                        <?php echo wipic_icon('download', 14); ?>
                        <span>批量下载</span>
                    </button>
                    <button type="button" class="btn btn-ghost btn-sm" onclick="clearSelection()">
                        <?php echo wipic_icon('x', 14); ?>
                        <span>取消</span>
                    </button>
                </div>
            </div>

            <div class="media-grid" id="galleryGrid">
                <div class="empty-state">
                    <p style="margin: 0;">正在加载相册内容...</p>
                </div>
            </div>

            <nav id="pagination" class="pagination" aria-label="分页导航"></nav>
        <?php endif; ?>
    </div>
</main>

<div id="copyModal" class="modal-backdrop">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">复制到我的相册</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeCopyModal()" aria-label="关闭"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <div class="modal-body">
            <?php if (!$loggedIn): ?>
                <div class="alert alert-info" style="margin-bottom: 0;">
                    <?php echo wipic_icon('info', 16); ?>
                    <span>请先 <a href="login.php">登录账号</a> 后再保存到个人相册。</span>
                </div>
            <?php else: ?>
                <div class="form-group">
                    <label class="flex items-center gap-2 text-sm mb-3" style="cursor: pointer;">
                        <input type="radio" name="copyMode" value="existing" id="copyModeExisting" checked onchange="toggleCopyMode()">
                        <span>复制到现有相册</span>
                    </label>
                    <select id="targetAlbumSelect" class="form-select">
                        <?php foreach ($userAlbums as $alb): ?>
                            <option value="<?php echo (int)$alb['id']; ?>"><?php echo wipic_e($alb['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="flex items-center gap-2 text-sm mb-3" style="cursor: pointer;">
                        <input type="radio" name="copyMode" value="new" id="copyModeNew" onchange="toggleCopyMode()">
                        <span>复制到新建相册</span>
                    </label>
                    <input type="text" id="newAlbumName" class="form-control" placeholder="输入新相册名称" style="display: none;">
                </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary btn-sm" onclick="closeCopyModal()">取消</button>
            <?php if ($loggedIn): ?>
                <button type="button" class="btn btn-primary btn-sm" onclick="confirmCopy()">确认复制</button>
            <?php else: ?>
                <a href="login.php" class="btn btn-primary btn-sm">前往登录</a>
            <?php endif; ?>
        </div>
    </div>
</div>

<div id="lightbox" class="lightbox-backdrop" role="dialog" aria-modal="true" onclick="closeLightbox(event)">
    <div class="lightbox-bar" onclick="event.stopPropagation()">
        <div class="lightbox-title" id="lightboxTitle">预览</div>
        <div class="lightbox-actions">
            <button type="button" class="lightbox-btn" onclick="downloadCurrentImage()">
                <?php echo wipic_icon('download', 14); ?> <span>下载</span>
            </button>
            <?php if ($loggedIn): ?>
                <button type="button" class="lightbox-btn" onclick="openCopyModal()">
                    <?php echo wipic_icon('folder', 14); ?> <span>保存到相册</span>
                </button>
            <?php endif; ?>
            <button type="button" class="lightbox-btn" onclick="closeLightbox()">
                <?php echo wipic_icon('x', 14); ?> <span>关闭</span>
            </button>
        </div>
    </div>
    <button type="button" class="share-lightbox-nav prev" onclick="prevImage(event)" aria-label="上一项"><?php echo wipic_icon('chevron-left', 20); ?></button>
    <div class="lightbox-stage" onclick="closeLightbox(event)">
        <img id="lightboxImg" src="" alt="" style="display: none;" onclick="event.stopPropagation()">
        <video id="lightboxVideo" src="" controls style="display: none;" onclick="event.stopPropagation()"></video>
    </div>
    <button type="button" class="share-lightbox-nav next" onclick="nextImage(event)" aria-label="下一项"><?php echo wipic_icon('chevron-right', 20); ?></button>
</div>

<?php
$tokenJson = json_encode($token);
$albumIdInt = (int)$album['id'];
$verifiedBool = $verified ? 'true' : 'false';
$loggedInBool = $loggedIn ? 'true' : 'false';
$iconDownload = wipic_icon('download', 14);
$iconFolder = wipic_icon('folder', 14);
$iconPlay = wipic_icon('play', 18);

$extraScripts = "<script>\n"
    . "const shareToken = " . $tokenJson . ";\n"
    . "const albumId = " . $albumIdInt . ";\n"
    . "const shareVerified = " . $verifiedBool . ";\n"
    . "const isLoggedIn = " . $loggedInBool . ";\n"
    . "const ICON_DOWNLOAD = " . json_encode($iconDownload) . ";\n"
    . "const ICON_FOLDER = " . json_encode($iconFolder) . ";\n"
    . "const ICON_PLAY = " . json_encode($iconPlay) . ";\n"
    . <<<'JS'
let currentImages = [];
let currentIndex = 0;
let selectedImages = [];
let pendingCopyId = null;
let pendingCopyType = null;
let isBatchCopy = false;

function esc(s) {
    return window.WiPic ? WiPic.escapeHtml(s) : String(s == null ? '' : s);
}

async function loadImages(page = 1) {
    if (!shareVerified) return;
    const grid = document.getElementById('galleryGrid');
    if (!grid) return;
    try {
        const response = await fetch('api/v1/share.php?action=images&token=' + encodeURIComponent(shareToken) + '&page=' + encodeURIComponent(page));
        const data = await response.json();
        if (data.result !== 'success') {
            grid.innerHTML = '<div class="empty-state"><h3>无法加载内容</h3><p>' + esc(data.error || '请刷新页面重试') + '</p></div>';
            return;
        }
        currentImages = Array.isArray(data.items) ? data.items : [];
        renderGallery(currentImages);
        renderPagination(data.pagination, page);
    } catch (err) {
        grid.innerHTML = '<div class="empty-state"><h3>加载失败</h3><p>请检查网络连接后刷新页面</p></div>';
    }
}

function renderGallery(items) {
    const grid = document.getElementById('galleryGrid');
    if (!grid) return;
    if (!items || items.length === 0) {
        grid.innerHTML = '<div class="empty-state"><h3>相册为空</h3><p>此分享相册暂时还没有文件。</p></div>';
        return;
    }

    grid.innerHTML = items.map(function (item, idx) {
        const type = item.type === 'video' ? 'video' : 'image';
        const key = type + '_' + item.id;
        const isSel = selectedImages.includes(key);
        const name = esc(item.original_name || '未命名文件');
        const sizeStr = WiPic.formatBytes(item.file_size || 0);
        const dimStr = (item.width && item.height) ? (item.width + '×' + item.height) : '-';

        const mediaHtml = type === 'video'
            ? '<video src="' + esc(item.url) + '" preload="metadata" muted></video>'
              + '<span class="media-type-badge">视频</span>'
              + '<div class="video-play-center">' + ICON_PLAY + '</div>'
              + '<span class="video-duration-tag">' + esc(formatDuration(item.duration)) + '</span>'
            : '<img src="' + esc(item.thumb_url || item.url) + '" alt="' + name + '" loading="lazy">';

        const copyBtn = isLoggedIn
            ? '<button type="button" class="media-action-btn" data-action="copy" data-idx="' + idx + '" title="复制到我的相册">' + ICON_FOLDER + '</button>'
            : '';

        return '<div class="media-card ' + (isSel ? 'selected' : '') + '" data-id="' + Number(item.id) + '" data-type="' + type + '" data-idx="' + idx + '">'
            + '<div class="media-thumb" data-action="preview" data-idx="' + idx + '">'
            + '<input type="checkbox" class="media-check" data-action="select" data-id="' + Number(item.id) + '" data-type="' + type + '" ' + (isSel ? 'checked' : '') + '>'
            + mediaHtml
            + '<div class="media-hover-bar">'
            + '<button type="button" class="media-action-btn" data-action="download" data-idx="' + idx + '" title="下载">' + ICON_DOWNLOAD + '</button>'
            + copyBtn
            + '</div>'
            + '</div>'
            + '<div class="media-body">'
            + '<div class="media-name" title="' + name + '">' + name + '</div>'
            + '<div class="media-meta"><span>' + esc(dimStr) + '</span><span>' + esc(sizeStr) + '</span></div>'
            + '</div>'
            + '</div>';
    }).join('');
}

document.addEventListener('click', function (e) {
    const grid = document.getElementById('galleryGrid');
    if (!grid || !grid.contains(e.target)) return;

    const actionEl = e.target.closest('[data-action]');
    if (!actionEl) return;

    const action = actionEl.getAttribute('data-action');
    if (action === 'select') {
        e.stopPropagation();
        toggleSelectImage(parseInt(actionEl.getAttribute('data-id'), 10), actionEl.getAttribute('data-type'));
        return;
    }

    const idx = parseInt(actionEl.getAttribute('data-idx'), 10);
    const item = currentImages[idx];
    if (!item) return;

    if (action === 'download') {
        e.stopPropagation();
        downloadMedia(item.url, item.original_name || 'download');
    } else if (action === 'copy') {
        e.stopPropagation();
        openCopySingleModal(item.id, item.type === 'video' ? 'video' : 'image');
    } else if (action === 'preview') {
        if (e.ctrlKey || e.metaKey || e.shiftKey) {
            toggleSelectImage(item.id, item.type === 'video' ? 'video' : 'image');
        } else {
            openLightbox(idx);
        }
    }
});

function renderPagination(pagination, currentPage) {
    const pagDiv = document.getElementById('pagination');
    if (!pagDiv || !pagination || pagination.total_pages <= 1) {
        if (pagDiv) pagDiv.innerHTML = '';
        return;
    }
    const base = '?token=' + encodeURIComponent(shareToken) + '&page=';
    let html = '';
    if (currentPage > 1) {
        html += '<a class="page-link" href="' + base + (currentPage - 1) + '">上一页</a>';
    }
    for (let i = 1; i <= pagination.total_pages; i++) {
        if (i === currentPage) {
            html += '<span class="page-link current">' + i + '</span>';
        } else if (i === 1 || i === pagination.total_pages || (i >= currentPage - 2 && i <= currentPage + 2)) {
            html += '<a class="page-link" href="' + base + i + '">' + i + '</a>';
        } else if (i === currentPage - 3 || i === currentPage + 3) {
            html += '<span class="page-link">...</span>';
        }
    }
    if (currentPage < pagination.total_pages) {
        html += '<a class="page-link" href="' + base + (currentPage + 1) + '">下一页</a>';
    }
    pagDiv.innerHTML = html;
}

function toggleSelectImage(itemId, type) {
    const key = type + '_' + itemId;
    const idx = selectedImages.indexOf(key);
    if (idx === -1) selectedImages.push(key);
    else selectedImages.splice(idx, 1);
    updateBatchToolbar();
    updateGallerySelection();
}

function toggleSelectAll() {
    const cb = document.getElementById('selectAllCheckbox');
    if (cb && cb.checked) {
        selectedImages = currentImages.map(function (item) {
            return (item.type === 'video' ? 'video' : 'image') + '_' + item.id;
        });
    } else {
        selectedImages = [];
    }
    updateBatchToolbar();
    updateGallerySelection();
}

function updateBatchToolbar() {
    const toolbar = document.getElementById('batchToolbar');
    const countSpan = document.getElementById('selectedCount');
    const selectAllCheckbox = document.getElementById('selectAllCheckbox');
    if (!toolbar) return;
    if (selectedImages.length > 0) {
        toolbar.classList.add('show');
        if (countSpan) countSpan.textContent = '已选择 ' + selectedImages.length + ' 项';
        if (selectAllCheckbox) selectAllCheckbox.checked = selectedImages.length === currentImages.length;
    } else {
        toolbar.classList.remove('show');
    }
}

function updateGallerySelection() {
    document.querySelectorAll('#galleryGrid .media-card').forEach(function (card) {
        const key = card.dataset.type + '_' + card.dataset.id;
        const checked = selectedImages.includes(key);
        card.classList.toggle('selected', checked);
        const cb = card.querySelector('.media-check');
        if (cb) cb.checked = checked;
    });
}

function clearSelection() {
    selectedImages = [];
    updateBatchToolbar();
    updateGallerySelection();
}

function openLightbox(index) {
    currentIndex = index;
    const item = currentImages[index];
    if (!item) return;
    const img = document.getElementById('lightboxImg');
    const video = document.getElementById('lightboxVideo');
    const title = document.getElementById('lightboxTitle');
    if (title) title.textContent = item.original_name || '预览';

    if (item.type === 'video') {
        video.src = item.url;
        video.style.display = 'block';
        img.style.display = 'none';
    } else {
        video.pause();
        video.src = '';
        img.src = item.url;
        img.style.display = 'block';
        video.style.display = 'none';
    }
    document.getElementById('lightbox').classList.add('open');
    document.body.style.overflow = 'hidden';
}

function closeLightbox(event) {
    if (event && event.target !== event.currentTarget) return;
    const video = document.getElementById('lightboxVideo');
    if (video) {
        video.pause();
        video.src = '';
    }
    document.getElementById('lightbox').classList.remove('open');
    document.body.style.overflow = '';
}

function prevImage(event) {
    if (event) event.stopPropagation();
    if (!currentImages.length) return;
    currentIndex = (currentIndex - 1 + currentImages.length) % currentImages.length;
    openLightbox(currentIndex);
}

function nextImage(event) {
    if (event) event.stopPropagation();
    if (!currentImages.length) return;
    currentIndex = (currentIndex + 1) % currentImages.length;
    openLightbox(currentIndex);
}

function downloadMedia(url, filename) {
    fetch(url)
        .then(function (r) { return r.blob(); })
        .then(function (blob) {
            const a = document.createElement('a');
            const objUrl = URL.createObjectURL(blob);
            a.href = objUrl;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            setTimeout(function () { URL.revokeObjectURL(objUrl); }, 2000);
        })
        .catch(function () {
            window.open(url, '_blank');
        });
}

function downloadCurrentImage() {
    const item = currentImages[currentIndex];
    if (item) downloadMedia(item.url, item.original_name || 'download');
}

function downloadSelected() {
    if (selectedImages.length === 0) {
        WiPic.toast('请先选择要下载的内容', 'error');
        return;
    }
    let idx = 0;
    selectedImages.forEach(function (key) {
        const parts = key.split('_');
        const type = parts[0];
        const id = parseInt(parts[1], 10);
        const item = currentImages.find(function (i) {
            return (i.type === 'video' ? 'video' : 'image') === type && Number(i.id) === id;
        });
        if (item) {
            const delay = idx * 450;
            idx++;
            setTimeout(function () {
                downloadMedia(item.url, item.original_name || 'download');
            }, delay);
        }
    });
    WiPic.toast('已开始下载 ' + idx + ' 个文件', 'success');
}

function toggleCopyMode() {
    const checked = document.querySelector('input[name="copyMode"]:checked');
    const mode = checked ? checked.value : 'existing';
    const select = document.getElementById('targetAlbumSelect');
    const input = document.getElementById('newAlbumName');
    if (!select || !input) return;
    if (mode === 'existing') {
        select.style.display = 'block';
        input.style.display = 'none';
    } else {
        select.style.display = 'none';
        input.style.display = 'block';
        input.focus();
    }
}

function resetCopyModalState() {
    const ex = document.getElementById('copyModeExisting');
    const nw = document.getElementById('copyModeNew');
    const sel = document.getElementById('targetAlbumSelect');
    const inp = document.getElementById('newAlbumName');
    if (ex) ex.checked = true;
    if (nw) nw.checked = false;
    if (sel) sel.style.display = 'block';
    if (inp) { inp.style.display = 'none'; inp.value = ''; }
}

function openCopySingleModal(itemId, type) {
    pendingCopyId = itemId;
    pendingCopyType = type;
    isBatchCopy = false;
    resetCopyModalState();
    WiPic.modal.open('copyModal');
}

function openBatchCopyModal() {
    pendingCopyId = null;
    pendingCopyType = null;
    isBatchCopy = true;
    resetCopyModalState();
    WiPic.modal.open('copyModal');
}

function openCopyModal() {
    const item = currentImages[currentIndex];
    if (!item) return;
    pendingCopyId = item.id;
    pendingCopyType = item.type === 'video' ? 'video' : 'image';
    isBatchCopy = false;
    resetCopyModalState();
    WiPic.modal.open('copyModal');
}

function closeCopyModal() {
    WiPic.modal.close('copyModal');
    pendingCopyId = null;
    pendingCopyType = null;
    isBatchCopy = false;
}

async function confirmCopy() {
    const checked = document.querySelector('input[name="copyMode"]:checked');
    const mode = checked ? checked.value : 'existing';
    let targetAlbumId = null;
    let newAlbumName = null;

    if (mode === 'existing') {
        targetAlbumId = parseInt(document.getElementById('targetAlbumSelect').value, 10);
        if (isNaN(targetAlbumId) || targetAlbumId <= 0) {
            WiPic.toast('请选择目标相册', 'error');
            return;
        }
    } else {
        newAlbumName = document.getElementById('newAlbumName').value.trim();
        if (!newAlbumName) {
            WiPic.toast('请输入新相册名称', 'error');
            return;
        }
    }

    if (!pendingCopyId && !isBatchCopy) {
        WiPic.toast('请选择要复制的文件', 'error');
        return;
    }

    const headers = {
        'Content-Type': 'application/json',
        'X-CSRF-Token': WiPic.csrfToken()
    };

    try {
        if (newAlbumName) {
            const createRes = await fetch('api/v1/album.php', {
                method: 'POST',
                credentials: 'include',
                headers: headers,
                body: JSON.stringify({ action: 'create', name: newAlbumName })
            });
            const createData = await createRes.json();
            if (!createData.success && createData.result !== 'success') {
                WiPic.toast(createData.error || '创建相册失败', 'error');
                return;
            }
            targetAlbumId = createData.album_id;
        }

        let body;
        if (isBatchCopy) {
            const imageIds = [];
            const videoIds = [];
            selectedImages.forEach(function (key) {
                const parts = key.split('_');
                if (parts[0] === 'image') imageIds.push(parseInt(parts[1], 10));
                else if (parts[0] === 'video') videoIds.push(parseInt(parts[1], 10));
            });
            body = {
                action: 'copy_items_batch',
                token: shareToken,
                image_ids: imageIds,
                video_ids: videoIds,
                target_album_id: targetAlbumId
            };
        } else if (pendingCopyType === 'video') {
            body = {
                action: 'copy_video',
                token: shareToken,
                video_id: pendingCopyId,
                target_album_id: targetAlbumId
            };
        } else {
            body = {
                action: 'copy_image',
                token: shareToken,
                image_id: pendingCopyId,
                target_album_id: targetAlbumId
            };
        }

        const response = await fetch('api/v1/share.php', {
            method: 'POST',
            credentials: 'include',
            headers: headers,
            body: JSON.stringify(body)
        });
        const data = await response.json();

        if (data.result === 'success' || data.success) {
            const copiedCount = (data.copied_images || 0) + (data.copied_videos || 0);
            WiPic.toast(isBatchCopy ? ('已复制 ' + copiedCount + ' 个文件到目标相册') : '已复制到目标相册', 'success');
            closeCopyModal();
            clearSelection();
        } else {
            WiPic.toast(data.error || '复制失败', 'error');
        }
    } catch (err) {
        WiPic.toast('复制失败: ' + err.message, 'error');
    }
}

function formatDuration(seconds) {
    if (!seconds) return '0:00';
    const s = Math.floor(Number(seconds));
    const hrs = Math.floor(s / 3600);
    const mins = Math.floor((s % 3600) / 60);
    const secs = s % 60;
    if (hrs > 0) {
        return hrs + ':' + String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0');
    }
    return mins + ':' + String(secs).padStart(2, '0');
}

document.addEventListener('keydown', function (e) {
    const lb = document.getElementById('lightbox');
    if (lb && lb.classList.contains('open')) {
        if (e.key === 'Escape') closeLightbox();
        if (e.key === 'ArrowLeft') prevImage(e);
        if (e.key === 'ArrowRight') nextImage(e);
    }
});

if (shareVerified) {
    const urlParams = new URLSearchParams(window.location.search);
    const page = parseInt(urlParams.get('page'), 10) || 1;
    loadImages(page);
}
</script>
JS;

wipic_render_footer([
    'extra_scripts' => $extraScripts,
]);

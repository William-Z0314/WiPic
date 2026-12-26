<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();
ensureSession();

$loggedIn = isLoggedIn();
$isAdminSess = isAdminLoggedIn();
$currentUser = $loggedIn ? getCurrentUser() : null;
$csrfToken = getCsrfToken();

$stats = getStats();
$effectiveUserId = ($loggedIn && $currentUser) ? (int)$currentUser['id'] : 0;
$userGroup = getUserEffectiveGroup($effectiveUserId);
$groupMaxImg = (int)($userGroup['max_file_size'] ?? 0);
$groupMaxVid = (int)($userGroup['max_video_size'] ?? 0);
$effectiveMaxImgBytes = $effectiveUserId > 0
    ? ($groupMaxImg > 0 ? $groupMaxImg : getMaxFileSize())
    : ($groupMaxImg > 0 ? min($groupMaxImg, getMaxFileSize()) : getMaxFileSize());
$effectiveMaxVidBytes = $groupMaxVid > 0 ? $groupMaxVid : (int)getConfig('max_video_size', 209715200);

$maxImageSize = formatFileSize($effectiveMaxImgBytes);
$maxVideoSize = formatFileSize($effectiveMaxVidBytes);
$allowedTypes = getConfig('allowed_types', 'jpg,jpeg,png,gif,webp,bmp,svg');
$allowedVideoTypes = getConfig('allowed_video_types', 'mp4,webm,avi,mov,wmv,mkv,m4v');
$enableVideo = (bool)getConfig('enable_video_upload', true) && ($isAdminSess || !empty($userGroup['allow_video_upload']));
$enableGuestUpload = (bool)getConfig('enable_guest_upload', true);
$canUpload = $loggedIn || $isAdminSess || $enableGuestUpload;
$maxUploadCount = (int)($userGroup['max_upload_count'] ?? 10);

$userAlbums = [];
if ($loggedIn && $currentUser) {
    ensureUserDefaultAlbum($currentUser['id']);
    $userAlbums = getUserAlbums($currentUser['id']);
}

if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}

$extraCss = <<<CSS
.studio-hero {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}
.studio-hero h1 {
    font-size: 24px;
    font-weight: 600;
    letter-spacing: -0.025em;
    line-height: 1.3;
}
.studio-hero p {
    font-size: 13.5px;
    color: var(--text-secondary);
    margin-top: 4px;
}
.studio-dropzone {
    padding: 48px 24px;
}
.quick-entries {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    margin-top: 24px;
}
.quick-entry {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 14px 16px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    color: var(--text);
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.quick-entry:hover {
    border-color: var(--border-strong);
    box-shadow: var(--shadow-sm);
    color: var(--text);
}
.quick-entry-icon {
    width: 34px;
    height: 34px;
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    border: 1px solid var(--border);
    color: var(--accent);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.quick-entry h3 {
    font-size: 13.5px;
    font-weight: 600;
    margin-bottom: 2px;
}
.quick-entry p {
    font-size: 12px;
    color: var(--text-muted);
    line-height: 1.45;
}
.format-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 10px;
}
@media (max-width: 900px) {
    .quick-entries {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (max-width: 560px) {
    .quick-entries {
        grid-template-columns: 1fr;
    }
}
CSS;

wipic_render_head(wipic_site_name() . ' - 简洁稳定的图片与媒体托管', [
    'csrf_token' => $csrfToken,
    'extra_css'  => $extraCss,
]);
wipic_render_navbar('index', [
    'logged_in' => $loggedIn,
    'user'      => $currentUser,
]);
?>

<main class="page-main">
    <div class="container container-sm">
        <div class="studio-hero">
            <div>
                <h1>图片与媒体托管工作台</h1>
                <p>拖拽、点击或直接粘贴（Ctrl+V）即可极速上传，即时生成多格式直链。</p>
            </div>
            <div class="page-actions">
                <a href="upload.php" class="btn btn-secondary btn-sm">
                    <?php echo wipic_icon('layers', 15); ?>
                    <span>批量工作台</span>
                </a>
                <a href="square.php" class="btn btn-secondary btn-sm">
                    <?php echo wipic_icon('globe', 15); ?>
                    <span>图片广场</span>
                </a>
                <a href="api.php" class="btn btn-ghost btn-sm">
                    <?php echo wipic_icon('code', 15); ?>
                    <span>API</span>
                </a>
            </div>
        </div>

        <?php if ($canUpload): ?>
            <div class="upload-options">
                <div class="upload-options-group">
                    <?php if (!empty($userAlbums)): ?>
                        <label for="homeAlbum" class="text-xs text-muted flex items-center gap-1">
                            <?php echo wipic_icon('folder', 14); ?>
                            <span>相册</span>
                        </label>
                        <select id="homeAlbum" class="form-select form-select-sm" style="width: auto; min-width: 150px;">
                            <?php foreach ($userAlbums as $album): ?>
                                <option value="<?php echo (int)$album['id']; ?>"><?php echo wipic_e($album['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <span class="badge badge-neutral">
                            <?php echo wipic_icon('globe', 12); ?>
                            <span><?php echo $loggedIn ? '默认存储空间' : '游客快速上传'; ?></span>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="upload-options-group">
                    <span class="text-xs text-muted">默认链接格式</span>
                    <div class="tabs" id="homeFormatTabs">
                        <button type="button" class="tab-btn active" data-format="direct">URL</button>
                        <button type="button" class="tab-btn" data-format="markdown">Markdown</button>
                        <button type="button" class="tab-btn" data-format="html">HTML</button>
                        <button type="button" class="tab-btn" data-format="bbcode">BBCode</button>
                    </div>
                </div>
            </div>

            <div class="dropzone studio-dropzone" id="homeDropzone" tabindex="0" role="button" aria-label="选择或拖拽文件上传">
                <div class="dropzone-icon">
                    <?php echo wipic_icon('cloud-upload', 22); ?>
                </div>
                <div class="dropzone-title">拖拽文件到此处，或点击选择文件</div>
                <div class="dropzone-desc">支持剪贴板直接粘贴截图（Ctrl+V / Cmd+V），自动生成多种外链格式</div>
                <div class="dropzone-meta">
                    <span>支持格式：<strong><?php echo wipic_e(strtoupper(str_replace(',', ' / ', $allowedTypes))); ?></strong><?php if ($enableVideo): ?> 及视频<?php endif; ?></span>
                    <span>单图上限：<strong><?php echo wipic_e($maxImageSize); ?></strong></span>
                    <?php if ($enableVideo): ?>
                        <span>单视频上限：<strong><?php echo wipic_e($maxVideoSize); ?></strong></span>
                    <?php endif; ?>
                    <span>单次上限：<strong><?php echo $maxUploadCount; ?> 个</strong></span>
                </div>
            </div>
            <input type="file" id="homeFileInput" multiple accept="image/*<?php echo $enableVideo ? ',video/*' : ''; ?>" class="hidden">

            <div class="card mt-4 hidden" id="homeProgressCard">
                <div class="card-body">
                    <div class="flex items-center justify-between mb-3 text-sm">
                        <span id="homeProgressLabel">正在上传...</span>
                        <span class="text-muted mono text-xs" id="homeProgressCount">0 / 0</span>
                    </div>
                    <div class="progress">
                        <div class="progress-fill" id="homeProgressBar"></div>
                    </div>
                </div>
            </div>

            <div class="upload-results" id="homeResults"></div>
        <?php else: ?>
            <div class="card">
                <div class="card-body" style="padding: 36px 24px; text-align: center;">
                    <div class="dropzone-icon"><?php echo wipic_icon('lock', 20); ?></div>
                    <h2 style="font-size: 16px; font-weight: 600; margin-bottom: 6px;">请先登录后上传文件</h2>
                    <p class="text-sm text-secondary mb-4">当前站点已关闭游客上传，登录或注册账号即可使用完整上传与相册管理功能。</p>
                    <div class="flex items-center justify-center gap-2" style="justify-content: center;">
                        <a href="login.php" class="btn btn-primary">立即登录</a>
                        <a href="register.php" class="btn btn-secondary">注册账号</a>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="stats-strip mt-6">
            <div class="stat-card">
                <div class="stat-label">
                    <span>图片总数</span>
                    <?php echo wipic_icon('image', 14); ?>
                </div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_images'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">
                    <span>视频总数</span>
                    <?php echo wipic_icon('video', 14); ?>
                </div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_videos'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">
                    <span>累计访问</span>
                    <?php echo wipic_icon('eye', 14); ?>
                </div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_views'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">
                    <span>存储用量</span>
                    <?php echo wipic_icon('hard-drive', 14); ?>
                </div>
                <div class="stat-value"><?php echo wipic_e(formatFileSize((int)($stats['total_size'] ?? 0))); ?></div>
            </div>
        </div>

        <div class="quick-entries">
            <a href="upload.php" class="quick-entry">
                <span class="quick-entry-icon"><?php echo wipic_icon('upload', 17); ?></span>
                <div>
                    <h3>批量上传</h3>
                    <p>多文件队列与进度监控</p>
                </div>
            </a>
            <a href="manage.php" class="quick-entry">
                <span class="quick-entry-icon"><?php echo wipic_icon('folder', 17); ?></span>
                <div>
                    <h3>文件管理</h3>
                    <p>相册归类、搜索与批量操作</p>
                </div>
            </a>
            <a href="square.php" class="quick-entry">
                <span class="quick-entry-icon"><?php echo wipic_icon('grid', 17); ?></span>
                <div>
                    <h3>图片广场</h3>
                    <p>浏览社区公开分享的媒体</p>
                </div>
            </a>
            <a href="api.php" class="quick-entry">
                <span class="quick-entry-icon"><?php echo wipic_icon('terminal', 17); ?></span>
                <div>
                    <h3>开发者 API</h3>
                    <p>PicGo / curl / 接口集成</p>
                </div>
            </a>
        </div>
    </div>
</main>

<?php
$maxUploadCountJs = (int)$maxUploadCount;
$enableVideoJs = $enableVideo ? 'true' : 'false';
$extraScripts = <<<JS
<script>
(function() {
    var dropzone = document.getElementById('homeDropzone');
    var fileInput = document.getElementById('homeFileInput');
    if (!dropzone || !fileInput) return;

    var progressCard = document.getElementById('homeProgressCard');
    var progressBar = document.getElementById('homeProgressBar');
    var progressLabel = document.getElementById('homeProgressLabel');
    var progressCount = document.getElementById('homeProgressCount');
    var resultsEl = document.getElementById('homeResults');
    var albumSelect = document.getElementById('homeAlbum');
    var formatTabs = document.getElementById('homeFormatTabs');

    var maxFiles = {$maxUploadCountJs};
    var allowVideo = {$enableVideoJs};
    var activeFormat = 'direct';

    if (formatTabs) {
        formatTabs.addEventListener('click', function(e) {
            var btn = e.target.closest('[data-format]');
            if (!btn) return;
            activeFormat = btn.getAttribute('data-format');
            formatTabs.querySelectorAll('.tab-btn').forEach(function(b) { b.classList.remove('active'); });
            btn.classList.add('active');
            document.querySelectorAll('.js-primary-link-input').forEach(function(input) {
                var val = input.getAttribute('data-' + activeFormat) || input.getAttribute('data-direct') || '';
                input.value = val;
            });
        });
    }

    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function(ev) {
        dropzone.addEventListener(ev, function(e) { e.preventDefault(); e.stopPropagation(); });
    });
    ['dragenter', 'dragover'].forEach(function(ev) {
        dropzone.addEventListener(ev, function() { dropzone.classList.add('dragover'); });
    });
    ['dragleave', 'drop'].forEach(function(ev) {
        dropzone.addEventListener(ev, function() { dropzone.classList.remove('dragover'); });
    });

    dropzone.addEventListener('drop', function(e) {
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
            handleFiles(e.dataTransfer.files);
        }
    });
    dropzone.addEventListener('click', function() { fileInput.click(); });
    dropzone.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileInput.click(); }
    });
    fileInput.addEventListener('change', function(e) {
        if (e.target.files && e.target.files.length) {
            handleFiles(e.target.files);
            fileInput.value = '';
        }
    });

    document.addEventListener('paste', function(e) {
        var tag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea') return;
        var items = e.clipboardData && e.clipboardData.items;
        if (!items) return;
        var pasted = [];
        for (var i = 0; i < items.length; i++) {
            if (items[i].kind === 'file') {
                var f = items[i].getAsFile();
                if (f) pasted.push(f);
            }
        }
        if (pasted.length) handleFiles(pasted);
    });

    function isValidFile(file) {
        if (file.type && file.type.indexOf('image/') === 0) return true;
        if (allowVideo && file.type && file.type.indexOf('video/') === 0) return true;
        return /\.(jpe?g|png|gif|webp|bmp|svg|mp4|webm|mov|avi|mkv|m4v|wmv)$/i.test(file.name || '');
    }

    async function handleFiles(fileList) {
        var files = Array.prototype.slice.call(fileList).filter(isValidFile).slice(0, maxFiles);
        if (!files.length) {
            WiPic.toast('请选择有效的图片' + (allowVideo ? '或视频' : '') + '文件', 'error');
            return;
        }
        progressCard.classList.remove('hidden');
        progressBar.style.width = '0%';
        progressLabel.textContent = '正在上传 ' + files.length + ' 个文件...';
        progressCount.textContent = '0 / ' + files.length;

        var completed = 0;
        var progressMap = new Array(files.length).fill(0);

        function refreshOverall() {
            var sum = progressMap.reduce(function(a, b) { return a + b; }, 0);
            progressBar.style.width = Math.min(100, (sum / files.length) * 100).toFixed(1) + '%';
            progressCount.textContent = completed + ' / ' + files.length;
        }

        await Promise.all(files.map(function(file, idx) {
            return uploadSingle(file, function(ratio) {
                progressMap[idx] = ratio;
                refreshOverall();
            }).then(function() {
                progressMap[idx] = 1;
                completed++;
                refreshOverall();
            });
        }));

        progressLabel.textContent = '上传完成';
        setTimeout(function() { progressCard.classList.add('hidden'); }, 1400);
    }

    function uploadSingle(file, onProgress) {
        return new Promise(function(resolve) {
            var xhr = new XMLHttpRequest();
            var formData = new FormData();
            formData.append('file', file);
            if (albumSelect && albumSelect.value) formData.append('album_id', albumSelect.value);
            var csrf = WiPic.csrfToken();
            if (csrf) formData.append('csrf_token', csrf);

            var start = performance.now();
            var loadedBytes = 0;

            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable && e.total > 0) {
                    loadedBytes = e.loaded;
                    onProgress(e.loaded / e.total);
                }
            });
            xhr.addEventListener('load', function() {
                var elapsed = (performance.now() - start) / 1000;
                try {
                    var data = JSON.parse(xhr.responseText);
                    if (data.result === 'success') {
                        data._elapsed = elapsed;
                        data._speed = elapsed > 0 ? loadedBytes / elapsed : 0;
                        renderResultCard(data);
                    } else {
                        renderErrorCard(file.name, data.error || '上传失败');
                    }
                } catch (err) {
                    renderErrorCard(file.name, '响应解析失败');
                }
                resolve();
            });
            xhr.addEventListener('error', function() {
                renderErrorCard(file.name, '网络连接异常');
                resolve();
            });
            xhr.open('POST', 'api/v1/upload.php');
            if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);
            xhr.send(formData);
        });
    }

    function renderResultCard(data) {
        var name = data.srcName || data.original_name || data.filename || 'file';
        var isVideo = data.type === 'video';
        var links = WiPic.formatLinks(data.url, name);
        var card = document.createElement('div');
        card.className = 'result-card';

        var thumbHtml = isVideo
            ? '<div class="result-thumb"><video src="' + WiPic.escapeHtml(data.url) + '" muted preload="metadata"></video></div>'
            : '<div class="result-thumb"><img src="' + WiPic.escapeHtml(data.thumb || data.url) + '" alt="' + WiPic.escapeHtml(name) + '"></div>';

        var metaParts = [];
        if (data.width && data.height) metaParts.push(data.width + '×' + data.height);
        if (isVideo && data.duration_formatted) metaParts.push(data.duration_formatted);
        if (data.file_size) metaParts.push(WiPic.formatBytes(data.file_size));
        if (data._speed) metaParts.push(WiPic.formatSpeed(data._speed));
        if (data._elapsed) metaParts.push(data._elapsed.toFixed(2) + 's');

        var primaryVal = links[activeFormat] || links.direct;

        card.innerHTML =
            thumbHtml +
            '<div style="min-width:0;">' +
                '<div class="result-head">' +
                    '<div class="result-name">' + WiPic.escapeHtml(name) + '</div>' +
                    '<span class="badge badge-success">上传成功</span>' +
                '</div>' +
                '<div class="result-meta">' + metaParts.map(function(m) { return '<span>' + WiPic.escapeHtml(m) + '</span>'; }).join('') + '</div>' +
                '<div class="result-links">' +
                    '<div class="copy-row">' +
                        '<span class="copy-row-label">直链</span>' +
                        '<input type="text" class="copy-input js-primary-link-input" readonly ' +
                            'value="' + WiPic.escapeHtml(primaryVal) + '" ' +
                            'data-direct="' + WiPic.escapeHtml(links.direct) + '" ' +
                            'data-markdown="' + WiPic.escapeHtml(links.markdown) + '" ' +
                            'data-html="' + WiPic.escapeHtml(links.html) + '" ' +
                            'data-bbcode="' + WiPic.escapeHtml(links.bbcode) + '">' +
                        '<button type="button" class="btn btn-primary btn-sm js-copy-row">复制</button>' +
                    '</div>' +
                    '<div class="flex items-center gap-2 flex-wrap mt-2">' +
                        '<button type="button" class="btn btn-secondary btn-sm" data-copy="' + WiPic.escapeHtml(links.direct) + '">URL</button>' +
                        '<button type="button" class="btn btn-secondary btn-sm" data-copy="' + WiPic.escapeHtml(links.markdown) + '">Markdown</button>' +
                        '<button type="button" class="btn btn-secondary btn-sm" data-copy="' + WiPic.escapeHtml(links.html) + '">HTML</button>' +
                        '<button type="button" class="btn btn-secondary btn-sm" data-copy="' + WiPic.escapeHtml(links.bbcode) + '">BBCode</button>' +
                        (data.del ? '<button type="button" class="btn btn-ghost btn-sm" data-copy="' + WiPic.escapeHtml(data.del) + '">复制删除链接</button>' : '') +
                    '</div>' +
                '</div>' +
            '</div>';

        card.querySelector('.js-copy-row').addEventListener('click', function() {
            var input = card.querySelector('.js-primary-link-input');
            if (input) WiPic.copy(input.value, this);
        });
        card.querySelector('.js-primary-link-input').addEventListener('click', function() {
            this.select();
        });

        resultsEl.insertBefore(card, resultsEl.firstChild);
    }

    function renderErrorCard(filename, error) {
        var card = document.createElement('div');
        card.className = 'result-card is-error';
        card.innerHTML =
            '<div class="flex items-center justify-between gap-2">' +
                '<span class="result-name text-danger">' + WiPic.escapeHtml(filename) + '</span>' +
                '<span class="badge badge-danger">上传失败</span>' +
            '</div>' +
            '<p class="text-xs text-secondary mt-2">' + WiPic.escapeHtml(error) + '</p>';
        resultsEl.insertBefore(card, resultsEl.firstChild);
    }
})();
</script>
JS;

wipic_render_footer(['extra_scripts' => $extraScripts]);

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
.queue-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 16px;
}
.queue-item {
    display: grid;
    grid-template-columns: 44px minmax(0, 1fr) auto;
    align-items: center;
    gap: 12px;
    padding: 10px 12px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius);
}
.queue-thumb {
    width: 44px;
    height: 44px;
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    border: 1px solid var(--border);
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--text-muted);
}
.queue-thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.queue-info {
    min-width: 0;
}
.queue-name {
    font-size: 13px;
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.queue-sub {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 11.5px;
    color: var(--text-muted);
    margin: 3px 0 6px;
}
.batch-copy-card {
    margin-top: 20px;
}
CSS;

wipic_render_head('批量上传 - ' . wipic_site_name(), [
    'csrf_token' => $csrfToken,
    'extra_css'  => $extraCss,
]);
wipic_render_navbar('upload', [
    'logged_in' => $loggedIn,
    'user'      => $currentUser,
]);
?>

<main class="page-main">
    <div class="container container-sm">
        <div class="page-header">
            <div>
                <h1 class="page-title">上传文件</h1>
                <p class="page-subtitle">单次最多上传 <?php echo $maxUploadCount; ?> 个文件<?php echo $enableVideo ? '（图片或视频）' : '（图片）'; ?>，支持拖拽、多选与剪贴板粘贴</p>
            </div>
            <div class="page-actions">
                <?php if ($loggedIn): ?>
                    <a href="manage.php" class="btn btn-secondary btn-sm">
                        <?php echo wipic_icon('folder', 15); ?>
                        <span>我的文件</span>
                    </a>
                <?php endif; ?>
                <a href="api.php" class="btn btn-ghost btn-sm">
                    <?php echo wipic_icon('code', 15); ?>
                    <span>API 上传</span>
                </a>
            </div>
        </div>

        <div class="stats-strip mb-6">
            <div class="stat-card">
                <div class="stat-label"><span>图片总数</span><?php echo wipic_icon('image', 14); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_images'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>视频总数</span><?php echo wipic_icon('video', 14); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_videos'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>总访问量</span><?php echo wipic_icon('eye', 14); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_views'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>存储用量</span><?php echo wipic_icon('hard-drive', 14); ?></div>
                <div class="stat-value"><?php echo wipic_e(formatFileSize((int)($stats['total_size'] ?? 0))); ?></div>
            </div>
        </div>

        <?php if (!$canUpload): ?>
            <div class="alert alert-warning">
                <?php echo wipic_icon('lock', 16); ?>
                <div>当前已关闭游客上传，请先 <a href="login.php">登录账号</a> 或 <a href="register.php">注册</a> 后再上传。</div>
            </div>
        <?php endif; ?>

        <div class="upload-options">
            <div class="upload-options-group">
                <?php if (!empty($userAlbums)): ?>
                    <label for="uploadAlbum" class="text-xs text-muted flex items-center gap-1">
                        <?php echo wipic_icon('folder', 14); ?>
                        <span>目标相册</span>
                    </label>
                    <select id="uploadAlbum" class="form-select form-select-sm" style="width: auto; min-width: 170px;">
                        <?php foreach ($userAlbums as $album): ?>
                            <option value="<?php echo (int)$album['id']; ?>">
                                <?php echo wipic_e($album['name']); ?><?php echo isset($album['is_public']) ? ($album['is_public'] ? ' (公开)' : ' (私有)') : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <span class="badge badge-neutral">
                        <?php echo wipic_icon('globe', 12); ?>
                        <span><?php echo $loggedIn ? '默认相册' : '游客公共存储'; ?></span>
                    </span>
                <?php endif; ?>

                <label class="switch" title="单文件上传成功后自动复制选中格式链接">
                    <input type="checkbox" id="autoCopyToggle">
                    <span class="switch-track"></span>
                    <span>上传后自动复制</span>
                </label>
            </div>

            <div class="upload-options-group">
                <div class="tabs" id="formatTabs">
                    <button type="button" class="tab-btn active" data-format="direct">URL</button>
                    <button type="button" class="tab-btn" data-format="markdown">Markdown</button>
                    <button type="button" class="tab-btn" data-format="html">HTML</button>
                    <button type="button" class="tab-btn" data-format="bbcode">BBCode</button>
                </div>
            </div>
        </div>

        <div class="dropzone" id="uploadZone" tabindex="0" role="button" aria-label="选择或拖拽文件上传">
            <div class="dropzone-icon"><?php echo wipic_icon('cloud-upload', 22); ?></div>
            <div class="dropzone-title">拖拽文件到此处上传，或点击浏览本地文件</div>
            <div class="dropzone-desc">支持 Ctrl+V / Cmd+V 直接粘贴剪贴板图片 · 支持 <?php echo wipic_e(str_replace(',', ', ', $allowedTypes)); ?><?php if ($enableVideo): ?>, <?php echo wipic_e(str_replace(',', ', ', $allowedVideoTypes)); ?><?php endif; ?></div>
            <div class="dropzone-meta">
                <span>图片上限：<strong><?php echo wipic_e($maxImageSize); ?></strong></span>
                <?php if ($enableVideo): ?>
                    <span>视频上限：<strong><?php echo wipic_e($maxVideoSize); ?></strong></span>
                <?php endif; ?>
                <span>单次最多：<strong><?php echo $maxUploadCount; ?> 个</strong></span>
            </div>
        </div>

        <input type="file" id="fileInput" multiple accept="image/*<?php echo $enableVideo ? ',video/*' : ''; ?>" class="hidden">

        <div class="card mt-4 hidden" id="uploadProgressContainer">
            <div class="card-body">
                <div class="flex items-center justify-between mb-3 text-sm">
                    <span id="progressText" style="font-weight: 500;">上传中...</span>
                    <span id="progressCount" class="mono text-xs text-muted">0 / 0</span>
                </div>
                <div class="progress">
                    <div class="progress-fill" id="progressBar"></div>
                </div>
                <div class="queue-list" id="uploadQueue"></div>
            </div>
        </div>

        <div class="card batch-copy-card hidden" id="batchCopyCard">
            <div class="card-header">
                <span class="card-title">批量链接复制 (<span id="batchSuccessCount">0</span>)</span>
                <div class="flex items-center gap-2 flex-wrap">
                    <button type="button" class="btn btn-primary btn-sm" id="copyAllCurrentBtn">复制全部当前格式</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-batch-format="direct">全部 URL</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-batch-format="markdown">全部 Markdown</button>
                    <button type="button" class="btn btn-ghost btn-sm" id="clearResultsBtn">清空列表</button>
                </div>
            </div>
        </div>

        <div class="upload-results" id="resultsContainer"></div>
    </div>
</main>

<?php
$maxUploadCountJs = (int)$maxUploadCount;
$enableVideoJs = $enableVideo ? 'true' : 'false';
$extraScripts = <<<JS
<script>
(function() {
    var uploadZone = document.getElementById('uploadZone');
    var fileInput = document.getElementById('fileInput');
    var resultsContainer = document.getElementById('resultsContainer');
    var progressContainer = document.getElementById('uploadProgressContainer');
    var progressBar = document.getElementById('progressBar');
    var progressText = document.getElementById('progressText');
    var progressCount = document.getElementById('progressCount');
    var uploadQueue = document.getElementById('uploadQueue');
    var batchCopyCard = document.getElementById('batchCopyCard');
    var batchSuccessCount = document.getElementById('batchSuccessCount');
    var formatTabs = document.getElementById('formatTabs');
    var autoCopyToggle = document.getElementById('autoCopyToggle');

    var maxFiles = {$maxUploadCountJs};
    var allowVideo = {$enableVideoJs};
    var currentFormat = 'direct';
    var uploadedItems = [];

    if (formatTabs) {
        formatTabs.addEventListener('click', function(e) {
            var btn = e.target.closest('[data-format]');
            if (!btn) return;
            currentFormat = btn.getAttribute('data-format');
            formatTabs.querySelectorAll('.tab-btn').forEach(function(b) { b.classList.remove('active'); });
            btn.classList.add('active');
            document.querySelectorAll('.js-result-format-input').forEach(function(inp) {
                inp.value = inp.getAttribute('data-' + currentFormat) || inp.getAttribute('data-direct') || '';
            });
        });
    }

    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function(ev) {
        uploadZone.addEventListener(ev, function(e) { e.preventDefault(); e.stopPropagation(); });
    });
    ['dragenter', 'dragover'].forEach(function(ev) {
        uploadZone.addEventListener(ev, function() { uploadZone.classList.add('dragover'); });
    });
    ['dragleave', 'drop'].forEach(function(ev) {
        uploadZone.addEventListener(ev, function() { uploadZone.classList.remove('dragover'); });
    });

    uploadZone.addEventListener('drop', function(e) {
        if (e.dataTransfer && e.dataTransfer.files.length > 0) {
            uploadFiles(e.dataTransfer.files);
        }
    });
    uploadZone.addEventListener('click', function() { fileInput.click(); });
    uploadZone.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileInput.click(); }
    });
    fileInput.addEventListener('change', function(e) {
        if (e.target.files.length > 0) {
            uploadFiles(e.target.files);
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
        if (pasted.length) uploadFiles(pasted);
    });

    document.getElementById('copyAllCurrentBtn').addEventListener('click', function() {
        copyAllFormat(currentFormat, this);
    });
    document.querySelectorAll('[data-batch-format]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            copyAllFormat(btn.getAttribute('data-batch-format'), btn);
        });
    });
    document.getElementById('clearResultsBtn').addEventListener('click', function() {
        uploadedItems = [];
        resultsContainer.innerHTML = '';
        uploadQueue.innerHTML = '';
        batchCopyCard.classList.add('hidden');
        progressContainer.classList.add('hidden');
    });

    function copyAllFormat(fmt, btn) {
        if (!uploadedItems.length) return;
        var text = uploadedItems.map(function(it) { return it.links[fmt] || it.links.direct; }).join('\\n');
        WiPic.copy(text, btn);
    }

    function isValidFile(file) {
        if (file.type && file.type.indexOf('image/') === 0) return true;
        if (allowVideo && file.type && file.type.indexOf('video/') === 0) return true;
        return /\.(jpe?g|png|gif|webp|bmp|svg|mp4|webm|mov|avi|mkv|m4v|wmv)$/i.test(file.name || '');
    }

    async function uploadFiles(files) {
        var allFiles = Array.prototype.slice.call(files);
        var validFiles = allFiles.filter(isValidFile).slice(0, maxFiles);
        if (validFiles.length === 0) {
            WiPic.toast('请选择有效的图片' + (allowVideo ? '或视频' : '') + '文件', 'error');
            return;
        }
        if (allFiles.length > maxFiles) {
            WiPic.toast('单次最多上传 ' + maxFiles + ' 个文件，已自动截取前 ' + maxFiles + ' 个', 'info');
        }

        progressContainer.classList.remove('hidden');
        uploadQueue.innerHTML = '';
        progressBar.style.width = '0%';
        progressText.textContent = '上传中...';
        progressCount.textContent = '0 / ' + validFiles.length;

        var completed = 0;
        var ratios = new Array(validFiles.length).fill(0);
        var totalFiles = validFiles.length;

        function refreshOverall() {
            var sum = ratios.reduce(function(a, b) { return a + b; }, 0);
            progressBar.style.width = Math.min(100, (sum / totalFiles) * 100).toFixed(1) + '%';
            progressCount.textContent = completed + ' / ' + totalFiles;
        }

        var queueNodes = validFiles.map(function(file) {
            var row = document.createElement('div');
            row.className = 'queue-item';
            var thumb = document.createElement('div');
            thumb.className = 'queue-thumb';
            if (file.type && file.type.indexOf('image/') === 0) {
                var img = document.createElement('img');
                img.src = URL.createObjectURL(file);
                img.onload = function() { URL.revokeObjectURL(img.src); };
                thumb.appendChild(img);
            } else {
                thumb.textContent = 'VID';
                thumb.classList.add('mono', 'text-xs');
            }
            var info = document.createElement('div');
            info.className = 'queue-info';
            info.innerHTML =
                '<div class="queue-name">' + WiPic.escapeHtml(file.name) + '</div>' +
                '<div class="queue-sub"><span>' + WiPic.formatBytes(file.size) + '</span><span class="js-q-pct">0%</span></div>' +
                '<div class="progress"><div class="progress-fill js-q-bar"></div></div>';
            var status = document.createElement('span');
            status.className = 'badge badge-neutral js-q-status';
            status.textContent = '排队中';

            row.appendChild(thumb);
            row.appendChild(info);
            row.appendChild(status);
            uploadQueue.appendChild(row);
            return {
                row: row,
                pct: info.querySelector('.js-q-pct'),
                bar: info.querySelector('.js-q-bar'),
                status: status
            };
        });

        await Promise.all(validFiles.map(function(file, idx) {
            var q = queueNodes[idx];
            q.status.textContent = '上传中';
            q.status.className = 'badge badge-accent js-q-status';

            return uploadFileWithProgress(file, function(ratio) {
                ratios[idx] = ratio;
                var pctText = Math.round(ratio * 100) + '%';
                q.pct.textContent = pctText;
                q.bar.style.width = pctText;
                refreshOverall();
            }).then(function(ok) {
                ratios[idx] = 1;
                completed++;
                q.pct.textContent = ok ? '100%' : '失败';
                q.bar.style.width = '100%';
                q.bar.classList.add(ok ? 'success' : 'danger');
                q.status.textContent = ok ? '完成' : '失败';
                q.status.className = 'badge ' + (ok ? 'badge-success' : 'badge-danger') + ' js-q-status';
                refreshOverall();
            });
        }));

        progressText.textContent = '上传完成 (' + completed + ' / ' + totalFiles + ')';
        if (autoCopyToggle && autoCopyToggle.checked && uploadedItems.length > 0) {
            var latest = uploadedItems[uploadedItems.length - 1];
            WiPic.copy(latest.links[currentFormat] || latest.links.direct);
        }
    }

    function uploadFileWithProgress(file, onProgress) {
        return new Promise(function(resolve) {
            var xhr = new XMLHttpRequest();
            var formData = new FormData();
            formData.append('file', file);

            var albumSelect = document.getElementById('uploadAlbum');
            if (albumSelect && albumSelect.value) {
                formData.append('album_id', albumSelect.value);
            }
            var csrf = WiPic.csrfToken();
            if (csrf) {
                formData.append('csrf_token', csrf);
            }

            var startTime = performance.now();
            var uploadedSize = 0;

            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable && e.total > 0) {
                    uploadedSize = e.loaded;
                    onProgress(e.loaded / e.total);
                }
            });

            xhr.addEventListener('load', function() {
                var elapsed = (performance.now() - startTime) / 1000;
                try {
                    var data = JSON.parse(xhr.responseText);
                    if (data.result === 'success') {
                        data._uploadTime = elapsed;
                        data._uploadSpeed = elapsed > 0 ? uploadedSize / elapsed : 0;
                        addResultItem(data);
                        resolve(true);
                        return;
                    }
                    addErrorItem(file.name, data.error || '上传失败');
                } catch (err) {
                    addErrorItem(file.name, '响应解析失败');
                }
                resolve(false);
            });

            xhr.addEventListener('error', function() {
                addErrorItem(file.name, '网络错误');
                resolve(false);
            });

            xhr.open('POST', 'api/v1/upload.php');
            if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);
            xhr.send(formData);
        });
    }

    function addResultItem(data) {
        var name = data.srcName || data.original_name || data.filename || 'file';
        var isVideo = data.type === 'video';
        var links = WiPic.formatLinks(data.url, name);
        uploadedItems.push({ data: data, links: links });

        batchCopyCard.classList.remove('hidden');
        batchSuccessCount.textContent = String(uploadedItems.length);

        var card = document.createElement('div');
        card.className = 'result-card';

        var thumbHtml = isVideo
            ? '<div class="result-thumb"><video src="' + WiPic.escapeHtml(data.url) + '" controls preload="metadata"></video></div>'
            : '<div class="result-thumb"><img src="' + WiPic.escapeHtml(data.thumb || data.url) + '" alt="' + WiPic.escapeHtml(name) + '"></div>';

        var meta = [];
        if (isVideo && data.duration_formatted) meta.push('时长 ' + data.duration_formatted);
        if (data.width && data.height) meta.push(data.width + '×' + data.height);
        if (data.file_size) meta.push(WiPic.formatBytes(data.file_size));
        if (data._uploadSpeed) meta.push(WiPic.formatSpeed(data._uploadSpeed));
        if (data._uploadTime) meta.push(data._uploadTime.toFixed(2) + 's');

        var primaryVal = links[currentFormat] || links.direct;

        var rows =
            '<div class="copy-row">' +
                '<span class="copy-row-label">当前格式</span>' +
                '<input type="text" class="copy-input js-result-format-input" readonly ' +
                    'value="' + WiPic.escapeHtml(primaryVal) + '" ' +
                    'data-direct="' + WiPic.escapeHtml(links.direct) + '" ' +
                    'data-markdown="' + WiPic.escapeHtml(links.markdown) + '" ' +
                    'data-html="' + WiPic.escapeHtml(links.html) + '" ' +
                    'data-bbcode="' + WiPic.escapeHtml(links.bbcode) + '">' +
                '<button type="button" class="btn btn-primary btn-sm js-copy-primary">复制</button>' +
            '</div>' +
            '<div class="copy-row">' +
                '<span class="copy-row-label">Markdown</span>' +
                '<input type="text" class="copy-input" readonly value="' + WiPic.escapeHtml(links.markdown) + '">' +
                '<button type="button" class="btn btn-secondary btn-sm" data-copy="' + WiPic.escapeHtml(links.markdown) + '">复制</button>' +
            '</div>';

        if (isVideo && data.thumb) {
            rows +=
                '<div class="copy-row">' +
                    '<span class="copy-row-label">缩略图</span>' +
                    '<input type="text" class="copy-input" readonly value="' + WiPic.escapeHtml(data.thumb) + '">' +
                    '<button type="button" class="btn btn-secondary btn-sm" data-copy="' + WiPic.escapeHtml(data.thumb) + '">复制</button>' +
                '</div>';
        }
        if (data.del) {
            rows +=
                '<div class="copy-row">' +
                    '<span class="copy-row-label">删除链接</span>' +
                    '<input type="text" class="copy-input" readonly value="' + WiPic.escapeHtml(data.del) + '">' +
                    '<button type="button" class="btn btn-ghost btn-sm" data-copy="' + WiPic.escapeHtml(data.del) + '">复制</button>' +
                '</div>';
        }

        card.innerHTML =
            thumbHtml +
            '<div style="min-width:0;">' +
                '<div class="result-head">' +
                    '<div class="result-name">' + WiPic.escapeHtml(name) + '</div>' +
                    '<div class="flex items-center gap-1">' +
                        '<button type="button" class="btn btn-ghost btn-sm" data-copy="' + WiPic.escapeHtml(links.html) + '">HTML</button>' +
                        '<button type="button" class="btn btn-ghost btn-sm" data-copy="' + WiPic.escapeHtml(links.bbcode) + '">BBCode</button>' +
                        '<span class="badge badge-success">成功</span>' +
                    '</div>' +
                '</div>' +
                '<div class="result-meta">' + meta.map(function(m) { return '<span>' + WiPic.escapeHtml(m) + '</span>'; }).join('') + '</div>' +
                '<div class="result-links">' + rows + '</div>' +
            '</div>';

        card.querySelector('.js-copy-primary').addEventListener('click', function() {
            var input = card.querySelector('.js-result-format-input');
            if (input) WiPic.copy(input.value, this);
        });
        card.querySelectorAll('.copy-input').forEach(function(inp) {
            inp.addEventListener('click', function() { this.select(); });
        });

        resultsContainer.insertBefore(card, resultsContainer.firstChild);
    }

    function addErrorItem(filename, error) {
        var card = document.createElement('div');
        card.className = 'result-card is-error';
        card.innerHTML =
            '<div class="flex items-center justify-between gap-2">' +
                '<div class="result-name text-danger">' + WiPic.escapeHtml(filename) + '</div>' +
                '<span class="badge badge-danger">上传失败</span>' +
            '</div>' +
            '<p class="text-xs text-secondary mt-2">' + WiPic.escapeHtml(error) + '</p>';
        resultsContainer.insertBefore(card, resultsContainer.firstChild);
    }
})();
</script>
JS;

wipic_render_footer(['extra_scripts' => $extraScripts]);

<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();
ensureSession();
ensureCsrfSession();

if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

$currentUser = getCurrentUser();
$csrfToken = getCsrfToken();
if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}
$userId = (int)$currentUser['id'];
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;
$search = trim((string)($_GET['search'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));

$db = getDatabase();

// Accurate global user stats (all files, not just current page)
$imgStatsStmt = $db->prepare('SELECT COUNT(*) as cnt, COALESCE(SUM(file_size), 0) as total_size FROM images WHERE user_id = :uid AND is_deleted = 0');
$imgStatsStmt->bindValue(':uid', $userId, SQLITE3_INTEGER);
$imgStatsRow = $imgStatsStmt->execute()->fetchArray(SQLITE3_ASSOC);

$vidStatsStmt = $db->prepare('SELECT COUNT(*) as cnt, COALESCE(SUM(file_size), 0) as total_size FROM videos WHERE user_id = :uid AND is_deleted = 0');
$vidStatsStmt->bindValue(':uid', $userId, SQLITE3_INTEGER);
$vidStatsRow = $vidStatsStmt->execute()->fetchArray(SQLITE3_ASSOC);

$stats = [
    'total_images' => (int)($imgStatsRow['cnt'] ?? 0),
    'total_videos' => (int)($vidStatsRow['cnt'] ?? 0),
    'total_size'   => (int)($imgStatsRow['total_size'] ?? 0) + (int)($vidStatsRow['total_size'] ?? 0),
];

// Filtered merged files with true SQL pagination (no dropped items across images & videos)
$whereParts = ['user_id = :uid', 'is_deleted = 0'];
$params = [':uid' => [$userId, SQLITE3_INTEGER]];
if ($search !== '') {
    $whereParts[] = '(original_name LIKE :search OR filename LIKE :search)';
    $params[':search'] = ['%' . $search . '%', SQLITE3_TEXT];
}
if ($dateFrom !== '') {
    $whereParts[] = 'date(created_at) >= :date_from';
    $params[':date_from'] = [$dateFrom, SQLITE3_TEXT];
}
if ($dateTo !== '') {
    $whereParts[] = 'date(created_at) <= :date_to';
    $params[':date_to'] = [$dateTo, SQLITE3_TEXT];
}
$whereSql = implode(' AND ', $whereParts);

$unionSql = "
    SELECT id, filename, original_name, file_path, file_size, album_id, created_at, 'image' AS media_type
    FROM images WHERE {$whereSql}
    UNION ALL
    SELECT id, filename, original_name, file_path, file_size, album_id, created_at, 'video' AS media_type
    FROM videos WHERE {$whereSql}
";

$countStmt = $db->prepare("SELECT COUNT(*) AS total FROM ({$unionSql})");
foreach ($params as $k => $v) {
    $countStmt->bindValue($k, $v[0], $v[1]);
}
$totalFiltered = (int)($countStmt->execute()->fetchArray(SQLITE3_ASSOC)['total'] ?? 0);
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$filesStmt = $db->prepare("SELECT * FROM ({$unionSql}) ORDER BY created_at DESC LIMIT :limit OFFSET :offset");
foreach ($params as $k => $v) {
    $filesStmt->bindValue($k, $v[0], $v[1]);
}
$filesStmt->bindValue(':limit', $perPage, SQLITE3_INTEGER);
$filesStmt->bindValue(':offset', $offset, SQLITE3_INTEGER);
$filesResult = $filesStmt->execute();
$mergedFiles = [];
while ($row = $filesResult->fetchArray(SQLITE3_ASSOC)) {
    $mergedFiles[] = $row;
}

$userApiKeys = getApiKeysForUser($userId);

ensureUserDefaultAlbum($userId);
$userAlbums = getUserAlbums($userId);
$albumMap = [];
foreach ($userAlbums as $alb) {
    $albumMap[(int)$alb['id']] = $alb['name'];
}

$siteUrl = rtrim((string)getConfig('site_url', 'http://localhost'), '/');
$initial = strtoupper(substr((string)($currentUser['username'] ?? 'U'), 0, 1));

$extraCss = <<<CSS
.profile-layout {
    display: grid;
    grid-template-columns: 300px minmax(0, 1fr);
    gap: 20px;
    align-items: start;
}
.profile-side {
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.profile-main {
    display: flex;
    flex-direction: column;
    gap: 20px;
    min-width: 0;
}
.profile-identity {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 16px;
}
.profile-avatar-lg {
    width: 48px;
    height: 48px;
    border-radius: var(--radius-full);
    background: var(--accent);
    color: var(--accent-fg);
    font-size: 19px;
    font-weight: 600;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.profile-stats-row {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
    padding-top: 14px;
    border-top: 1px solid var(--border);
    text-align: center;
}
.profile-stat-val {
    font-size: 16px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    color: var(--text);
}
.profile-stat-lbl {
    font-size: 11.5px;
    color: var(--text-muted);
    margin-top: 2px;
}
.albums-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.album-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface-2);
    transition: border-color 0.15s ease;
}
.album-row:hover {
    border-color: var(--border-strong);
}
.album-row-main {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    flex: 1;
}
.album-row-info {
    min-width: 0;
    flex: 1;
}
.album-row-name {
    font-size: 13.5px;
    font-weight: 500;
    color: var(--text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.album-row-meta {
    font-size: 11.5px;
    color: var(--text-muted);
    display: flex;
    align-items: center;
    gap: 6px;
    margin-top: 2px;
}
.album-row-actions {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
}
.api-key-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.api-key-item {
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 14px;
    background: var(--surface-2);
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.api-key-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.api-key-meta {
    display: flex;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
    font-size: 12px;
    color: var(--text-muted);
}
.api-key-meta span {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.filter-inline {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.filter-inline .form-control {
    flex: 1;
    min-width: 140px;
}
@media (max-width: 960px) {
    .profile-layout {
        grid-template-columns: 1fr;
    }
}
CSS;

wipic_render_head('个人中心 - ' . wipic_site_name(), [
    'csrf_token' => $csrfToken,
    'extra_css' => $extraCss,
]);
wipic_render_navbar('profile', [
    'logged_in' => true,
    'user' => $currentUser,
]);
?>
<main class="page-main">
    <div class="container container-lg">
        <div class="page-header">
            <div>
                <h1 class="page-title">个人中心</h1>
                <p class="page-subtitle">管理个人账户、相册分享、API 密钥与已上传文件</p>
            </div>
            <div class="page-actions">
                <a href="upload.php" class="btn btn-primary btn-sm">
                    <?php echo wipic_icon('upload', 14); ?>
                    <span>上传文件</span>
                </a>
                <a href="manage.php" class="btn btn-secondary btn-sm">
                    <?php echo wipic_icon('grid', 14); ?>
                    <span>媒体库管理</span>
                </a>
            </div>
        </div>

        <div class="profile-layout">
            <aside class="profile-side">
                <div class="card">
                    <div class="card-body">
                        <div class="profile-identity">
                            <div class="profile-avatar-lg"><?php echo wipic_e($initial); ?></div>
                            <div style="min-width: 0;">
                                <div style="font-size: 16px; font-weight: 600;" class="truncate"><?php echo wipic_e($currentUser['username']); ?></div>
                                <div class="text-xs text-muted truncate"><?php echo wipic_e($currentUser['email'] ?? '未绑定邮箱'); ?></div>
                            </div>
                        </div>

                        <div class="profile-stats-row">
                            <div>
                                <div class="profile-stat-val"><?php echo number_format($stats['total_images']); ?></div>
                                <div class="profile-stat-lbl">图片</div>
                            </div>
                            <div>
                                <div class="profile-stat-val"><?php echo number_format($stats['total_videos']); ?></div>
                                <div class="profile-stat-lbl">视频</div>
                            </div>
                            <div>
                                <div class="profile-stat-val"><?php echo wipic_e(formatFileSize($stats['total_size'])); ?></div>
                                <div class="profile-stat-lbl">已用空间</div>
                            </div>
                        </div>

                        <div class="mt-4">
                            <button type="button" class="btn btn-secondary btn-sm btn-block" onclick="openChangePasswordModal()">
                                <?php echo wipic_icon('lock', 14); ?>
                                <span>修改登录密码</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">相册管理</h3>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openCreateAlbumModal()">
                            <?php echo wipic_icon('plus', 14); ?>
                            <span>新建</span>
                        </button>
                    </div>
                    <div class="card-body">
                        <div id="albumsList" class="albums-list">
                            <?php foreach ($userAlbums as $album): ?>
                                <?php
                                $hasShare = !empty($album['share_token']) && !empty($album['is_public']);
                                ?>
                                <div class="album-row" data-album-id="<?php echo (int)$album['id']; ?>">
                                    <div class="album-row-main">
                                        <span class="text-muted"><?php echo wipic_icon('folder', 16); ?></span>
                                        <div class="album-row-info">
                                            <div class="album-row-name" title="<?php echo wipic_e($album['name']); ?>"><?php echo wipic_e($album['name']); ?></div>
                                            <div class="album-row-meta">
                                                <span><?php echo (int)($album['image_count'] ?? 0); ?> 个文件</span>
                                                <?php if ($hasShare): ?>
                                                    <span class="badge badge-accent">已分享</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="album-row-actions">
                                        <button type="button" class="icon-btn" onclick="openShareModal(<?php echo (int)$album['id']; ?>)" title="分享设置">
                                            <?php echo wipic_icon('share', 14); ?>
                                        </button>
                                        <?php if (empty($album['is_default'])): ?>
                                            <button type="button" class="icon-btn" data-rename-id="<?php echo (int)$album['id']; ?>" data-rename-name="<?php echo wipic_e($album['name']); ?>" onclick="openRenameAlbumModal(this.dataset.renameId, this.dataset.renameName)" title="重命名">
                                                <?php echo wipic_icon('edit', 14); ?>
                                            </button>
                                            <button type="button" class="icon-btn text-danger" onclick="deleteAlbum(<?php echo (int)$album['id']; ?>)" title="删除相册">
                                                <?php echo wipic_icon('trash', 14); ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </aside>

            <div class="profile-main">
                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">API 密钥</h3>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openCreateKeyModal()">
                            <?php echo wipic_icon('plus', 14); ?>
                            <span>创建密钥</span>
                        </button>
                    </div>
                    <div class="card-body">
                        <?php if (empty($userApiKeys)): ?>
                            <div class="empty-state" style="padding: 28px 16px; border: none;">
                                <p style="margin-bottom: 0;">暂无 API 密钥，点击右上角创建后即可通过 API 上传。</p>
                            </div>
                        <?php else: ?>
                            <div class="api-key-list">
                                <?php foreach ($userApiKeys as $key): ?>
                                    <div class="api-key-item">
                                        <div class="api-key-top">
                                            <strong class="text-sm"><?php echo wipic_e($key['name']); ?></strong>
                                            <button type="button" class="btn btn-danger-soft btn-sm" onclick="deleteApiKey(<?php echo (int)$key['id']; ?>)">
                                                <?php echo wipic_icon('trash', 13); ?>
                                                <span>删除</span>
                                            </button>
                                        </div>
                                        <div class="copy-row">
                                            <input type="text" class="copy-input" value="<?php echo wipic_e($key['api_key']); ?>" readonly aria-label="API Key">
                                            <button type="button" class="btn btn-secondary btn-sm" data-copy="<?php echo wipic_e($key['api_key']); ?>">
                                                <?php echo wipic_icon('copy', 13); ?>
                                                <span>复制</span>
                                            </button>
                                        </div>
                                        <div class="api-key-meta">
                                            <span><?php echo wipic_icon('clock', 13); ?> 创建于 <?php echo date('Y-m-d', strtotime($key['created_at'])); ?></span>
                                            <span><?php echo wipic_icon('bar-chart', 13); ?> 调用 <?php echo number_format((int)$key['request_count']); ?> 次</span>
                                            <?php if (!empty($key['last_used_at'])): ?>
                                                <span>最后使用 <?php echo date('Y-m-d H:i', strtotime($key['last_used_at'])); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h3 class="card-title">我的文件 <span class="text-xs text-muted" style="font-weight: 400;">(<?php echo number_format($totalFiltered); ?>)</span></h3>
                        <a href="upload.php" class="btn btn-primary btn-sm">
                            <?php echo wipic_icon('upload', 13); ?>
                            <span>上传新文件</span>
                        </a>
                    </div>
                    <div class="card-body">
                        <form class="filter-inline mb-4" onsubmit="applyFilters(); return false;">
                            <input type="text" class="form-control form-control-sm" id="searchInput" placeholder="搜索文件名..." value="<?php echo wipic_e($search); ?>">
                            <input type="date" class="form-control form-control-sm" id="dateFrom" value="<?php echo wipic_e($dateFrom); ?>" aria-label="开始日期">
                            <input type="date" class="form-control form-control-sm" id="dateTo" value="<?php echo wipic_e($dateTo); ?>" aria-label="结束日期">
                            <button type="submit" class="btn btn-secondary btn-sm">
                                <?php echo wipic_icon('filter', 13); ?>
                                <span>筛选</span>
                            </button>
                            <?php if ($search !== '' || $dateFrom !== '' || $dateTo !== ''): ?>
                                <button type="button" class="btn btn-ghost btn-sm" onclick="resetFilters()">重置</button>
                            <?php endif; ?>
                        </form>

                        <?php if (empty($mergedFiles)): ?>
                            <div class="empty-state" style="border: none; padding: 40px 16px;">
                                <div class="empty-icon"><?php echo wipic_icon('folder', 22); ?></div>
                                <h3>暂无匹配文件</h3>
                                <p>上传图片或视频后将展示在这里。</p>
                                <a href="upload.php" class="btn btn-primary btn-sm">开始上传</a>
                            </div>
                        <?php else: ?>
                            <div class="media-grid">
                                <?php foreach ($mergedFiles as $file): ?>
                                    <?php
                                    $isVideo = ($file['media_type'] ?? '') === 'video';
                                    $filePath = (string)($file['file_path'] ?? '');
                                    $fileUrl = $siteUrl . '/uploads/' . $filePath;
                                    $thumbUrl = $siteUrl . '/application/thumb.php?img=' . urlencode('/' . $filePath);
                                    $displayName = (string)($file['original_name'] ?? $file['filename'] ?? '');
                                    $albumName = (string)($albumMap[(int)($file['album_id'] ?? 0)] ?? '默认');
                                    ?>
                                    <div class="media-card">
                                        <div class="media-thumb" data-preview-url="<?php echo wipic_e($fileUrl); ?>" data-preview-type="<?php echo $isVideo ? 'video' : 'image'; ?>" data-preview-title="<?php echo wipic_e($displayName); ?>" onclick="openPreviewFromEl(this)">
                                            <?php if ($isVideo): ?>
                                                <video src="<?php echo wipic_e($fileUrl); ?>" preload="metadata" muted></video>
                                                <span class="media-type-badge">视频</span>
                                            <?php else: ?>
                                                <img src="<?php echo wipic_e($thumbUrl); ?>" alt="<?php echo wipic_e($displayName); ?>" loading="lazy">
                                            <?php endif; ?>
                                            <div class="media-hover-bar" onclick="event.stopPropagation()">
                                                <button type="button" class="media-action-btn" data-copy="<?php echo wipic_e($fileUrl); ?>" title="复制链接">
                                                    <?php echo wipic_icon('copy', 14); ?>
                                                </button>
                                                <button type="button" class="media-action-btn" data-preview-url="<?php echo wipic_e($fileUrl); ?>" data-preview-type="<?php echo $isVideo ? 'video' : 'image'; ?>" data-preview-title="<?php echo wipic_e($displayName); ?>" onclick="openPreviewFromEl(this)" title="查看大图">
                                                    <?php echo wipic_icon('maximize', 14); ?>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="media-body">
                                            <div class="media-name" title="<?php echo wipic_e($displayName); ?>"><?php echo wipic_e($displayName); ?></div>
                                            <div class="media-meta">
                                                <span class="truncate"><?php echo wipic_e($albumName); ?> · <?php echo wipic_e(formatFileSize($file['file_size'] ?? 0)); ?></span>
                                                <span><?php echo date('Y-m-d', strtotime($file['created_at'] ?? 'now')); ?></span>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <?php if ($totalPages > 1): ?>
                                <nav class="pagination" aria-label="分页导航">
                                    <?php if ($page > 1): ?>
                                        <button type="button" class="page-link" onclick="goToPage(<?php echo $page - 1; ?>)">上一页</button>
                                    <?php endif; ?>
                                    <?php
                                        $start = max(1, $page - 2);
                                        $end = min($totalPages, $page + 2);
                                        if ($start > 1):
                                    ?>
                                        <button type="button" class="page-link" onclick="goToPage(1)">1</button>
                                        <?php if ($start > 2): ?><span class="page-link">...</span><?php endif; ?>
                                    <?php endif; ?>
                                    <?php for ($i = $start; $i <= $end; $i++): ?>
                                        <button type="button" class="page-link<?php echo $i === $page ? ' current' : ''; ?>" onclick="goToPage(<?php echo $i; ?>)"><?php echo $i; ?></button>
                                    <?php endfor; ?>
                                    <?php if ($end < $totalPages): ?>
                                        <?php if ($end < $totalPages - 1): ?><span class="page-link">...</span><?php endif; ?>
                                        <button type="button" class="page-link" onclick="goToPage(<?php echo $totalPages; ?>)"><?php echo $totalPages; ?></button>
                                    <?php endif; ?>
                                    <?php if ($page < $totalPages): ?>
                                        <button type="button" class="page-link" onclick="goToPage(<?php echo $page + 1; ?>)">下一页</button>
                                    <?php endif; ?>
                                </nav>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<div class="modal-backdrop" id="passwordModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">修改密码</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closePasswordModal()" aria-label="关闭"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="passwordForm">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="pwdCurrent">当前密码</label>
                    <input type="password" class="form-control" id="pwdCurrent" name="current_password" required autocomplete="current-password">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pwdNew">新密码</label>
                    <input type="password" class="form-control" id="pwdNew" name="new_password" required minlength="6" placeholder="至少6位" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pwdConfirm">确认新密码</label>
                    <input type="password" class="form-control" id="pwdConfirm" name="confirm_password" required minlength="6" placeholder="再次输入新密码" autocomplete="new-password">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closePasswordModal()">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">保存密码</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="createKeyModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">创建 API 密钥</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeCreateKeyModal()" aria-label="关闭"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label class="form-label" for="keyName">密钥名称</label>
                <input type="text" class="form-control" id="keyName" placeholder="例如：个人博客、PicGo">
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary btn-sm" onclick="closeCreateKeyModal()">取消</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="createApiKey()">创建</button>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="albumModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="albumModalTitle">新建相册</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeAlbumModal()" aria-label="关闭"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="editAlbumId">
            <div class="form-group">
                <label class="form-label" for="albumName">相册名称</label>
                <input type="text" class="form-control" id="albumName" placeholder="请输入相册名称">
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary btn-sm" onclick="closeAlbumModal()">取消</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="saveAlbum()">保存</button>
        </div>
    </div>
</div>

<div class="modal-backdrop" id="shareModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="shareModalTitle">分享设置</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeShareModal()" aria-label="关闭"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="shareAlbumId">
            <div class="form-group">
                <label class="switch">
                    <input type="checkbox" id="shareEnabled" onchange="toggleSharePassword()">
                    <span class="switch-track"></span>
                    <span>启用相册公开分享链接</span>
                </label>
            </div>
            <div id="shareSettings" style="display: none;">
                <div class="form-group">
                    <label class="switch">
                        <input type="checkbox" id="sharePasswordEnabled" onchange="togglePasswordField()">
                        <span class="switch-track"></span>
                        <span>设置访问密码</span>
                    </label>
                </div>
                <div id="passwordField" class="form-group" style="display: none;">
                    <input type="password" class="form-control" id="sharePassword" placeholder="输入新的访问密码">
                </div>
                <div class="form-group">
                    <label class="form-label" for="shareExpires">有效期</label>
                    <select id="shareExpires" class="form-select" onchange="toggleCustomDate()">
                        <option value="0">永久有效</option>
                        <option value="7">7 天</option>
                        <option value="30">30 天</option>
                        <option value="90">90 天</option>
                        <option value="custom">自定义日期</option>
                    </select>
                </div>
                <div id="customDateField" class="form-group" style="display: none;">
                    <input type="date" class="form-control" id="shareExpiresDate">
                </div>
                <div id="shareUrlField" class="form-group" style="display: none;">
                    <label class="form-label" for="shareUrl">分享链接</label>
                    <div class="input-group">
                        <input type="text" class="form-control mono" id="shareUrl" readonly>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="copyShareUrl()">复制</button>
                    </div>
                </div>
                <div id="shareStats" class="text-xs text-muted mt-2" style="display: none;">
                    浏览次数：<strong id="shareViewCount">0</strong>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary btn-sm" onclick="closeShareModal()">取消</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="saveShareSettings()">保存设置</button>
        </div>
    </div>
</div>

<?php
$extraScripts = <<<'HTML'
<script>
function jsonHeaders() {
    return {
        'Content-Type': 'application/json',
        'X-CSRF-Token': WiPic.csrfToken()
    };
}

function openPreviewFromEl(el) {
    WiPic.lightbox.open({
        url: el.dataset.previewUrl,
        type: el.dataset.previewType || 'image',
        title: el.dataset.previewTitle || '预览'
    });
}

function openChangePasswordModal() {
    WiPic.modal.open('passwordModal');
}

function closePasswordModal() {
    WiPic.modal.close('passwordModal');
    document.getElementById('passwordForm').reset();
}

function openCreateKeyModal() {
    WiPic.modal.open('createKeyModal');
    document.getElementById('keyName').focus();
}

function closeCreateKeyModal() {
    WiPic.modal.close('createKeyModal');
    document.getElementById('keyName').value = '';
}

function openCreateAlbumModal() {
    document.getElementById('albumModalTitle').textContent = '新建相册';
    document.getElementById('editAlbumId').value = '';
    document.getElementById('albumName').value = '';
    WiPic.modal.open('albumModal');
    document.getElementById('albumName').focus();
}

function openRenameAlbumModal(id, name) {
    document.getElementById('albumModalTitle').textContent = '重命名相册';
    document.getElementById('editAlbumId').value = id;
    document.getElementById('albumName').value = name;
    WiPic.modal.open('albumModal');
    document.getElementById('albumName').focus();
}

function closeAlbumModal() {
    WiPic.modal.close('albumModal');
    document.getElementById('albumName').value = '';
    document.getElementById('editAlbumId').value = '';
}

async function openShareModal(albumId) {
    document.getElementById('shareAlbumId').value = albumId;
    document.getElementById('shareSettings').style.display = 'none';
    document.getElementById('shareUrlField').style.display = 'none';
    document.getElementById('shareStats').style.display = 'none';
    document.getElementById('shareEnabled').checked = false;
    document.getElementById('sharePasswordEnabled').checked = false;
    document.getElementById('passwordField').style.display = 'none';
    document.getElementById('sharePassword').value = '';
    document.getElementById('shareExpires').value = '0';
    document.getElementById('customDateField').style.display = 'none';
    document.getElementById('shareExpiresDate').value = '';

    try {
        const response = await fetch('api/v1/share.php', {
            method: 'POST',
            credentials: 'include',
            headers: jsonHeaders(),
            body: JSON.stringify({ action: 'info', album_id: albumId })
        });
        const data = await response.json();

        if (data.result === 'success' && data.album) {
            const album = data.album;
            document.getElementById('shareModalTitle').textContent = '分享设置 · ' + album.name;
            document.getElementById('shareEnabled').checked = !!album.is_public;
            document.getElementById('sharePasswordEnabled').checked = !!album.is_protected;
            document.getElementById('shareViewCount').textContent = album.view_count || 0;

            if (album.is_public) {
                document.getElementById('shareSettings').style.display = 'block';
                if (album.is_protected) {
                    document.getElementById('passwordField').style.display = 'block';
                }
                if (album.share_url) {
                    document.getElementById('shareUrl').value = album.share_url;
                    document.getElementById('shareUrlField').style.display = 'block';
                }
                document.getElementById('shareStats').style.display = 'block';
            }
        } else {
            document.getElementById('shareModalTitle').textContent = '分享设置';
        }
    } catch (error) {
        WiPic.toast('加载分享信息失败', 'error');
    }

    WiPic.modal.open('shareModal');
}

function closeShareModal() {
    WiPic.modal.close('shareModal');
}

function toggleSharePassword() {
    const enabled = document.getElementById('shareEnabled').checked;
    document.getElementById('shareSettings').style.display = enabled ? 'block' : 'none';
    if (!enabled) {
        document.getElementById('shareUrlField').style.display = 'none';
        document.getElementById('shareStats').style.display = 'none';
    }
}

function togglePasswordField() {
    const enabled = document.getElementById('sharePasswordEnabled').checked;
    document.getElementById('passwordField').style.display = enabled ? 'block' : 'none';
}

function toggleCustomDate() {
    const value = document.getElementById('shareExpires').value;
    document.getElementById('customDateField').style.display = value === 'custom' ? 'block' : 'none';
}

async function saveShareSettings() {
    const albumId = parseInt(document.getElementById('shareAlbumId').value, 10);
    const enabled = document.getElementById('shareEnabled').checked;
    const passwordEnabled = document.getElementById('sharePasswordEnabled').checked;
    const password = document.getElementById('sharePassword').value;
    const expiresVal = document.getElementById('shareExpires').value;
    const expiresDays = parseInt(expiresVal, 10);
    let expiresAt = null;
    if (expiresVal === 'custom') {
        expiresAt = document.getElementById('shareExpiresDate').value;
    }

    if (!enabled) {
        try {
            const response = await fetch('api/v1/share.php', {
                method: 'POST',
                credentials: 'include',
                headers: jsonHeaders(),
                body: JSON.stringify({ action: 'disable', album_id: albumId })
            });
            const data = await response.json();
            if (data.result === 'success' || data.success) {
                WiPic.toast('已关闭分享', 'success');
                closeShareModal();
                setTimeout(function () { location.reload(); }, 500);
            } else {
                WiPic.toast(data.error || '操作失败', 'error');
            }
        } catch (error) {
            WiPic.toast('操作失败', 'error');
        }
        return;
    }

    const body = {
        action: 'create',
        album_id: albumId,
        is_public: true,
        expires_days: (!isNaN(expiresDays) && expiresDays > 0) ? expiresDays : null
    };
    if (passwordEnabled && password) body.password = password;
    if (expiresAt) body.expires_at = expiresAt;

    try {
        const response = await fetch('api/v1/share.php', {
            method: 'POST',
            credentials: 'include',
            headers: jsonHeaders(),
            body: JSON.stringify(body)
        });
        const data = await response.json();
        if (data && (data.result === 'success' || data.success === true)) {
            const shareUrl = data.share_url || document.getElementById('shareUrl').value;
            if (shareUrl) {
                document.getElementById('shareUrl').value = shareUrl;
                document.getElementById('shareUrlField').style.display = 'block';
                WiPic.copy(shareUrl);
            } else {
                WiPic.toast('分享设置已保存', 'success');
            }
            closeShareModal();
            setTimeout(function () { location.reload(); }, 600);
        } else {
            WiPic.toast((data && data.error) || '保存失败', 'error');
        }
    } catch (error) {
        WiPic.toast('保存失败', 'error');
    }
}

function copyShareUrl() {
    const url = document.getElementById('shareUrl').value;
    if (!url) {
        WiPic.toast('分享链接不存在', 'error');
        return;
    }
    WiPic.copy(url);
}

async function saveAlbum() {
    const editId = document.getElementById('editAlbumId').value;
    const name = document.getElementById('albumName').value.trim();
    if (!name) {
        WiPic.toast('请输入相册名称', 'error');
        return;
    }
    const action = editId ? 'rename' : 'create';
    const body = { action: action, name: name };
    if (editId) body.album_id = parseInt(editId, 10);

    try {
        const response = await fetch('api/v1/album.php', {
            method: 'POST',
            credentials: 'include',
            headers: jsonHeaders(),
            body: JSON.stringify(body)
        });
        const data = await response.json();
        if (data.success) {
            WiPic.toast(editId ? '相册已重命名' : '相册已创建', 'success');
            closeAlbumModal();
            setTimeout(function () { location.reload(); }, 500);
        } else {
            WiPic.toast(data.error || '操作失败', 'error');
        }
    } catch (error) {
        WiPic.toast('操作失败', 'error');
    }
}

async function deleteAlbum(id) {
    if (!confirm('确定要删除这个相册吗？相册内的文件将移动到“默认”相册。')) return;
    try {
        const response = await fetch('api/v1/album.php', {
            method: 'POST',
            credentials: 'include',
            headers: jsonHeaders(),
            body: JSON.stringify({ action: 'delete', album_id: id })
        });
        const data = await response.json();
        if (data.success) {
            WiPic.toast('相册已删除', 'success');
            setTimeout(function () { location.reload(); }, 500);
        } else {
            WiPic.toast(data.error || '删除失败', 'error');
        }
    } catch (error) {
        WiPic.toast('删除失败', 'error');
    }
}

async function createApiKey() {
    const name = document.getElementById('keyName').value.trim();
    if (!name) {
        WiPic.toast('请输入密钥名称', 'error');
        return;
    }
    const formData = new FormData();
    formData.append('name', name);
    formData.append('csrf_token', WiPic.csrfToken());

    try {
        const response = await fetch('api/v1/key.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'X-CSRF-Token': WiPic.csrfToken() },
            body: formData
        });
        const data = await response.json();
        if (data.success) {
            WiPic.toast('API 密钥创建成功', 'success');
            closeCreateKeyModal();
            setTimeout(function () { location.reload(); }, 500);
        } else {
            WiPic.toast(data.error || '创建失败', 'error');
        }
    } catch (error) {
        WiPic.toast('创建失败', 'error');
    }
}

async function deleteApiKey(id) {
    if (!confirm('确定要删除这个 API 密钥吗？此操作不可恢复。')) return;
    try {
        const response = await fetch('api/v1/key.php?id=' + encodeURIComponent(id), {
            method: 'DELETE',
            credentials: 'include',
            headers: { 'X-CSRF-Token': WiPic.csrfToken() }
        });
        const data = await response.json();
        if (data.success) {
            WiPic.toast('密钥已删除', 'success');
            setTimeout(function () { location.reload(); }, 500);
        } else {
            WiPic.toast(data.error || '删除失败', 'error');
        }
    } catch (error) {
        WiPic.toast('删除失败', 'error');
    }
}

document.getElementById('passwordForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const formData = new FormData(e.target);
    const data = {};
    formData.forEach(function (value, key) { data[key] = value; });

    if (data.new_password !== data.confirm_password) {
        WiPic.toast('两次密码输入不一致', 'error');
        return;
    }
    if (data.new_password.length < 6) {
        WiPic.toast('密码长度至少6位', 'error');
        return;
    }

    try {
        const response = await fetch('api/v1/key.php', {
            method: 'POST',
            credentials: 'include',
            headers: jsonHeaders(),
            body: JSON.stringify({
                action: 'change_password',
                current_password: data.current_password,
                new_password: data.new_password
            })
        });
        const result = await response.json();
        if (result.success) {
            WiPic.toast('密码修改成功', 'success');
            closePasswordModal();
        } else {
            WiPic.toast(result.error || '修改失败', 'error');
        }
    } catch (error) {
        WiPic.toast('修改失败', 'error');
    }
});

function applyFilters() {
    goToPage(1);
}

function resetFilters() {
    window.location.href = 'profile.php';
}

function goToPage(page) {
    const search = document.getElementById('searchInput').value.trim();
    const dateFrom = document.getElementById('dateFrom').value;
    const dateTo = document.getElementById('dateTo').value;
    const params = new URLSearchParams({ page: String(page) });
    if (search) params.set('search', search);
    if (dateFrom) params.set('date_from', dateFrom);
    if (dateTo) params.set('date_to', dateTo);
    window.location.href = 'profile.php?' + params.toString();
}
</script>
HTML;

wipic_render_footer([
    'extra_scripts' => $extraScripts,
]);

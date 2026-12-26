<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../includes/layout.php';

sendSecurityHeaders();
ensureSession();
ensureCsrfSession();

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

if (!isAdminLoggedIn()) {
    header('Location: /admin/login.php');
    exit;
}

$csrfToken = getCsrfToken();
if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}

$currentPage = (string)($_GET['page'] ?? 'dashboard');

// Lazy-load only the data required by the active tab
$stats = null;
$users = null;
$invitations = null;
$apiKeys = null;
$allGroups = null;

if ($currentPage === 'dashboard') {
    $stats = getAllStats();
} elseif ($currentPage === 'users') {
    $users = getUsers(['page' => 1, 'per_page' => 20]);
    $allGroups = getUserGroups();
} elseif ($currentPage === 'invitations') {
    $invitations = getInvitations(['page' => 1, 'per_page' => 20]);
} elseif ($currentPage === 'api-keys') {
    $apiKeys = getAdminApiKeys(['page' => 1, 'per_page' => 20]);
} elseif ($currentPage === 'files') {
    $users = getUsers(['page' => 1, 'per_page' => 100]);
}

$navGroups = [
    '概览' => [
        'dashboard' => ['label' => '仪表盘', 'icon' => 'bar-chart'],
    ],
    '用户与文件' => [
        'users' => ['label' => '用户列表', 'icon' => 'users'],
        'user-groups' => ['label' => '用户分级', 'icon' => 'shield'],
        'invitations' => ['label' => '邀请码', 'icon' => 'key'],
        'files' => ['label' => '全部文件', 'icon' => 'folder'],
    ],
    'API 管理' => [
        'api-keys' => ['label' => 'API 密钥', 'icon' => 'key'],
        'api-audit' => ['label' => 'API 审计', 'icon' => 'bar-chart'],
        'api-request-logs' => ['label' => 'API 请求日志', 'icon' => 'terminal'],
    ],
    '系统配置' => [
        'settings' => ['label' => '基本设置', 'icon' => 'settings'],
        'watermark' => ['label' => '水印与压缩', 'icon' => 'image'],
        'upload-limits' => ['label' => '上传限制', 'icon' => 'sliders'],
        'activity-logs' => ['label' => '活动日志', 'icon' => 'clock'],
    ],
];

$extraCss = <<<CSS
.admin-grid-2 {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}
.admin-grid-3 {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}
.admin-stats-6 {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}
.setting-card {
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 14px 16px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.setting-card h4 {
    font-size: 13.5px;
    font-weight: 600;
    color: var(--text);
}
.setting-card p {
    font-size: 12px;
    color: var(--text-muted);
    margin-top: 2px;
}
.perm-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
}
.perm-chip {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 6px 12px;
    border-radius: var(--radius-full);
    border: 1px solid var(--border);
    background: var(--surface-2);
    font-size: 12.5px;
    font-weight: 500;
    color: var(--text-secondary);
    cursor: pointer;
    user-select: none;
    transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;
}
.perm-chip input {
    display: none;
}
.perm-chip .chip-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--border-strong);
    transition: background-color 0.15s ease;
}
.perm-chip.active {
    border-color: var(--accent-border);
    background: var(--accent-soft);
    color: var(--accent);
}
.perm-chip.active .chip-dot {
    background: var(--accent);
}
.size-input-group {
    display: flex;
    gap: 8px;
}
.size-input-group .form-control { flex: 1; }
.size-input-group .form-select { width: 84px; flex-shrink: 0; }
.code-pill {
    font-family: var(--font-mono);
    font-size: 12px;
    background: var(--surface-2);
    border: 1px solid var(--border);
    padding: 2px 7px;
    border-radius: var(--radius-xs);
    color: var(--text);
    word-break: break-all;
}
.groups-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(268px, 1fr));
    gap: 14px;
}
.group-card {
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.group-card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.group-card-rows {
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 12.5px;
}
.group-card-row {
    display: flex;
    justify-content: space-between;
    color: var(--text-secondary);
}
.group-card-row strong {
    color: var(--text);
    font-weight: 500;
}
.admin-section {
    margin-bottom: 20px;
}
.admin-section:last-child {
    margin-bottom: 0;
}
.admin-topbar {
    display: none;
    height: var(--topbar-h);
    padding: 0 16px;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    align-items: center;
    justify-content: space-between;
    position: sticky;
    top: 0;
    z-index: 80;
}
.json-out {
    background: var(--code-bg);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 12px 14px;
    font-family: var(--font-mono);
    font-size: 12.5px;
    max-height: 320px;
    overflow: auto;
    white-space: pre-wrap;
    word-break: break-word;
}
.thumb-mini {
    width: 48px;
    height: 48px;
    object-fit: cover;
    border-radius: var(--radius-sm);
    border: 1px solid var(--border);
    background: var(--surface-2);
}
@media (max-width: 960px) {
    .admin-topbar {
        display: flex;
    }
    .sidebar {
        display: none;
    }
    .sidebar.mobile-open {
        display: flex;
        position: fixed;
        inset: var(--topbar-h) 0 0 0;
        width: 100%;
        height: calc(100vh - var(--topbar-h));
        z-index: 90;
    }
    .admin-grid-2,
    .admin-grid-3,
    .admin-stats-6 {
        grid-template-columns: 1fr;
    }
}
CSS;

wipic_render_head('管理后台 - ' . wipic_site_name(), [
    'base_path' => '../',
    'csrf_token' => $csrfToken,
    'extra_css' => $extraCss,
]);
?>
<div class="admin-topbar">
    <a href="?page=dashboard" class="brand">
        <span class="brand-mark"><?php echo wipic_icon('shield', 16); ?></span>
        <span>Wi-Pic 控制台</span>
    </a>
    <div class="flex items-center gap-2">
        <button type="button" class="icon-btn" data-theme-toggle title="切换主题" aria-label="切换主题">
            <span class="theme-icon-sun"><?php echo wipic_icon('sun', 15); ?></span>
            <span class="theme-icon-moon"><?php echo wipic_icon('moon', 15); ?></span>
        </button>
        <button type="button" class="icon-btn" onclick="document.getElementById('adminSidebar').classList.toggle('mobile-open')" aria-label="菜单">
            <?php echo wipic_icon('menu', 17); ?>
        </button>
    </div>
</div>

<div class="app-shell">
    <aside class="sidebar" id="adminSidebar">
        <div class="sidebar-header">
            <a href="?page=dashboard" class="brand">
                <span class="brand-mark"><?php echo wipic_icon('shield', 16); ?></span>
                <span>Wi-Pic 控制台</span>
            </a>
            <button type="button" class="icon-btn" data-theme-toggle title="切换主题" aria-label="切换主题">
                <span class="theme-icon-sun"><?php echo wipic_icon('sun', 15); ?></span>
                <span class="theme-icon-moon"><?php echo wipic_icon('moon', 15); ?></span>
            </button>
        </div>

        <nav class="sidebar-nav" aria-label="后台导航">
            <?php foreach ($navGroups as $groupTitle => $items): ?>
                <div>
                    <div class="sidebar-section-title"><?php echo wipic_e($groupTitle); ?></div>
                    <ul class="sidebar-list">
                        <?php foreach ($items as $pageKey => $meta): ?>
                            <li>
                                <a href="?page=<?php echo wipic_e($pageKey); ?>" class="sidebar-link<?php echo $currentPage === $pageKey ? ' active' : ''; ?>">
                                    <?php echo wipic_icon($meta['icon'], 16); ?>
                                    <span><?php echo wipic_e($meta['label']); ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
            <a href="../index.php" class="sidebar-link">
                <?php echo wipic_icon('home', 16); ?>
                <span>返回前台</span>
            </a>
            <a href="logout.php" class="sidebar-link text-danger">
                <?php echo wipic_icon('log-out', 16); ?>
                <span>退出登录</span>
            </a>
        </div>
    </aside>

    <div class="app-main">
        <div class="app-content">
            <?php if ($currentPage === 'dashboard'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">仪表盘</h1>
                        <p class="page-subtitle">系统资源、用户活跃与媒体资产总览</p>
                    </div>
                    <div class="page-actions">
                        <a href="?page=files" class="btn btn-secondary btn-sm"><?php echo wipic_icon('folder', 14); ?> 文件管理</a>
                        <a href="?page=settings" class="btn btn-primary btn-sm"><?php echo wipic_icon('settings', 14); ?> 系统设置</a>
                    </div>
                </div>

                <div class="admin-stats-6">
                    <div class="stat-card">
                        <div class="stat-label"><span>图片总数</span><?php echo wipic_icon('image', 15); ?></div>
                        <div class="stat-value"><?php echo number_format((int)($stats['images']['total_images'] ?? 0)); ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label"><span>视频总数</span><?php echo wipic_icon('video', 15); ?></div>
                        <div class="stat-value"><?php echo number_format((int)($stats['videos']['total_videos'] ?? 0)); ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label"><span>注册用户</span><?php echo wipic_icon('users', 15); ?></div>
                        <div class="stat-value"><?php echo number_format((int)($stats['users']['total'] ?? 0)); ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label"><span>API 密钥</span><?php echo wipic_icon('key', 15); ?></div>
                        <div class="stat-value"><?php echo number_format((int)($stats['api']['total_keys'] ?? 0)); ?></div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-label"><span>Token 已使用</span><?php echo wipic_icon('bar-chart', 15); ?></div>
                        <div class="stat-value"><?php echo number_format((int)($stats['api']['tokens_used'] ?? 0)); ?></div>
                    </div>
                </div>

                <div class="card admin-section">
                    <div class="card-header"><h2 class="card-title">运行指标</h2></div>
                    <div class="card-body">
                        <div class="admin-grid-3">
                            <div class="stat-card">
                                <div class="stat-label">今日上传</div>
                                <div class="stat-value"><?php echo number_format((int)($stats['images']['today_uploads'] ?? 0)); ?></div>
                                <div class="stat-meta">张图片</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">活跃用户</div>
                                <div class="stat-value"><?php echo number_format((int)($stats['users']['active'] ?? 0)); ?></div>
                                <div class="stat-meta">正常状态账号</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">可用邀请码</div>
                                <div class="stat-value"><?php echo number_format((int)($stats['invitations']['available'] ?? 0)); ?></div>
                                <div class="stat-meta">待使用</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">API 请求总数</div>
                                <div class="stat-value"><?php echo number_format((int)($stats['api']['total_requests'] ?? 0)); ?></div>
                                <div class="stat-meta">累计调用</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">图片存储用量</div>
                                <div class="stat-value"><?php echo wipic_e(formatFileSize($stats['images']['total_size'] ?? 0)); ?></div>
                                <div class="stat-meta">磁盘占用</div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-label">已绑定域名</div>
                                <div class="stat-value"><?php echo number_format((int)($stats['domains']['active'] ?? 0)); ?> / <?php echo number_format((int)($stats['domains']['total'] ?? 0)); ?></div>
                                <div class="stat-meta">启用 / 总数</div>
                            </div>
                        </div>
                    </div>
                </div>


            <?php elseif ($currentPage === 'users'): ?>
                <?php
                $groupMap = [];
                foreach ($allGroups as $g) {
                    $groupMap[$g['id']] = $g['display_name'];
                }
                ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">用户管理</h1>
                        <p class="page-subtitle">共 <?php echo number_format((int)($users['pagination']['total'] ?? 0)); ?> 名注册用户</p>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>用户名</th>
                                <th>角色</th>
                                <th>用户分级</th>
                                <th>存储占用</th>
                                <th>API 配额</th>
                                <th>上传数</th>
                                <th>状态</th>
                                <th>注册时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users['data'] as $user): ?>
                                <?php
                                $used = (int)($user['storage_used'] ?? 0);
                                $limit = (int)($user['storage_limit'] ?? 0);
                                $usedStr = formatFileSize($used);
                                if ($limit > 0) {
                                    $pct = min(100, round($used / $limit * 100, 1));
                                    $storageDisplay = $usedStr . ' / ' . formatFileSize($limit) . ' (' . $pct . '%)';
                                } else {
                                    $storageDisplay = $usedStr . ' / 不限';
                                }
                                ?>
                                <tr>
                                    <td class="mono text-muted">#<?php echo (int)$user['id']; ?></td>
                                    <td>
                                        <strong><?php echo wipic_e($user['username']); ?></strong>
                                        <?php if (strtolower((string)$user['username']) === 'admin'): ?>
                                            <span class="badge badge-accent" style="margin-left: 6px;">主管理员</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?php echo $user['role'] === 'admin' ? 'badge-warning' : 'badge-neutral'; ?>"><?php echo wipic_e($user['role']); ?></span></td>
                                    <td><?php echo wipic_e($groupMap[$user['group_id']] ?? '默认'); ?></td>
                                    <td class="text-xs"><?php echo wipic_e($storageDisplay); ?></td>
                                    <td class="mono"><?php echo number_format((int)$user['api_quota']); ?></td>
                                    <td class="mono"><?php echo number_format((int)$user['upload_count']); ?></td>
                                    <td><span class="badge <?php echo !empty($user['is_active']) ? 'badge-success' : 'badge-danger'; ?>"><?php echo !empty($user['is_active']) ? '正常' : '禁用'; ?></span></td>
                                    <td class="text-xs text-muted"><?php echo date('Y-m-d', strtotime($user['created_at'])); ?></td>
                                    <td>
                                        <div class="flex items-center gap-1 flex-wrap">
                                            <button type="button" class="btn btn-secondary btn-sm" data-user="<?php echo wipic_e(json_encode($user)); ?>" onclick="editUser(JSON.parse(this.dataset.user))">编辑</button>
                                            <button type="button" class="btn btn-secondary btn-sm" data-uid="<?php echo (int)$user['id']; ?>" data-uname="<?php echo wipic_e($user['username']); ?>" onclick="showResetPasswordModal({id: Number(this.dataset.uid), username: this.dataset.uname})">改密</button>
                                            <?php if (strtolower((string)$user['username']) !== 'admin'): ?>
                                                <?php if (empty($user['password_change_required'])): ?>
                                                    <button type="button" class="btn btn-secondary btn-sm" data-uid="<?php echo (int)$user['id']; ?>" data-uname="<?php echo wipic_e($user['username']); ?>" onclick="showRemindPasswordModal({id: Number(this.dataset.uid), username: this.dataset.uname})">提醒改密</button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-ghost btn-sm" data-uid="<?php echo (int)$user['id']; ?>" data-uname="<?php echo wipic_e($user['username']); ?>" onclick="cancelRemindPassword(Number(this.dataset.uid), this.dataset.uname)">取消提醒</button>
                                                <?php endif; ?>
                                                <button type="button" class="btn btn-danger-soft btn-sm" data-uid="<?php echo (int)$user['id']; ?>" data-uname="<?php echo wipic_e($user['username']); ?>" onclick="deleteUser(Number(this.dataset.uid), this.dataset.uname)">删除</button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($currentPage === 'invitations'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">邀请码管理</h1>
                        <p class="page-subtitle">生成并管理新用户注册邀请码</p>
                    </div>
                    <div class="page-actions">
                        <button type="button" class="btn btn-primary btn-sm" onclick="showCreateInviteModal()">
                            <?php echo wipic_icon('plus', 14); ?> 生成邀请码
                        </button>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>邀请码</th>
                                <th>状态</th>
                                <th>创建时间</th>
                                <th>过期时间</th>
                                <th>使用时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($invitations['data'])): ?>
                                <tr><td colspan="6" style="text-align:center; padding:40px; color:var(--text-muted);">暂无邀请码</td></tr>
                            <?php else: ?>
                                <?php foreach ($invitations['data'] as $invite): ?>
                                    <tr>
                                        <td><code class="code-pill"><?php echo wipic_e($invite['code']); ?></code></td>
                                        <td><span class="badge <?php echo !empty($invite['is_used']) ? 'badge-neutral' : 'badge-success'; ?>"><?php echo !empty($invite['is_used']) ? '已使用' : '可用'; ?></span></td>
                                        <td class="text-xs text-muted"><?php echo date('Y-m-d H:i', strtotime($invite['created_at'])); ?></td>
                                        <td class="text-xs text-muted"><?php echo !empty($invite['expires_at']) ? date('Y-m-d H:i', strtotime($invite['expires_at'])) : '永不过期'; ?></td>
                                        <td class="text-xs text-muted"><?php echo !empty($invite['used_at']) ? date('Y-m-d H:i', strtotime($invite['used_at'])) : '-'; ?></td>
                                        <td>
                                            <div class="flex items-center gap-2">
                                                <?php if (empty($invite['is_used'])): ?>
                                                    <button type="button" class="btn btn-secondary btn-sm" data-copy="<?php echo wipic_e($invite['code']); ?>">复制</button>
                                                <?php endif; ?>
                                                <button type="button" class="btn btn-danger-soft btn-sm" onclick="deleteInvite(<?php echo (int)$invite['id']; ?>)">删除</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($currentPage === 'api-keys'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">API 密钥管理</h1>
                        <p class="page-subtitle">管理系统与用户的 API 访问凭证及权限配额</p>
                    </div>
                    <div class="page-actions">
                        <button type="button" class="btn btn-primary btn-sm" onclick="showCreateApiKeyModal()">
                            <?php echo wipic_icon('plus', 14); ?> 创建密钥
                        </button>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>名称</th>
                                <th>API 密钥</th>
                                <th>权限</th>
                                <th>同步配额</th>
                                <th>日限额</th>
                                <th>请求数</th>
                                <th>状态</th>
                                <th>创建时间</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($apiKeys['data'] as $key): ?>
                                <?php
                                $permMap = [
                                    'upload' => '上传',
                                ];
                                $permList = array_filter(array_map('trim', explode(',', (string)($key['permissions'] ?? ''))));
                                $permsLabel = array_map(function ($p) use ($permMap) { return $permMap[$p] ?? $p; }, $permList);
                                $permStr = !empty($permsLabel) ? implode(', ', $permsLabel) : '-';
                                $quotaStr = '-';
                                if (in_array('json_sync', $permList, true)) {
                                    $repos = (!empty($key['json_max_repos']) && $key['json_max_repos'] > 0) ? $key['json_max_repos'] : '不限';
                                    $versions = (!empty($key['json_max_versions']) && $key['json_max_versions'] > 0) ? $key['json_max_versions'] : '不限';
                                    $quotaStr = $repos . ' 仓 / ' . $versions . ' 版';
                                }
                                ?>
                                <tr>
                                    <td><strong><?php echo wipic_e($key['name']); ?></strong></td>
                                    <td>
                                        <div class="flex items-center gap-2">
                                            <code class="code-pill"><?php echo wipic_e($key['api_key']); ?></code>
                                            <button type="button" class="icon-btn" data-copy="<?php echo wipic_e($key['api_key']); ?>" title="复制"><?php echo wipic_icon('copy', 13); ?></button>
                                        </div>
                                    </td>
                                    <td class="text-xs"><?php echo wipic_e($permStr); ?></td>
                                    <td class="text-xs text-muted"><?php echo wipic_e($quotaStr); ?></td>
                                    <td class="mono"><?php echo number_format((int)$key['daily_limit']); ?></td>
                                    <td class="mono"><?php echo number_format((int)$key['request_count']); ?></td>
                                    <td><span class="badge <?php echo !empty($key['is_active']) ? 'badge-success' : 'badge-danger'; ?>"><?php echo !empty($key['is_active']) ? '启用' : '禁用'; ?></span></td>
                                    <td class="text-xs text-muted"><?php echo date('Y-m-d H:i', strtotime($key['created_at'])); ?></td>
                                    <td>
                                        <div class="flex items-center gap-1">
                                            <button type="button" class="btn btn-secondary btn-sm"
                                                data-id="<?php echo (int)$key['id']; ?>"
                                                data-name="<?php echo wipic_e($key['name']); ?>"
                                                data-perms="<?php echo wipic_e($key['permissions'] ?? ''); ?>"
                                                data-repos="<?php echo (int)($key['json_max_repos'] ?? 0); ?>"
                                                data-versions="<?php echo (int)($key['json_max_versions'] ?? 0); ?>"
                                                data-limit="<?php echo (int)$key['daily_limit']; ?>"
                                                onclick="editApiKey(Number(this.dataset.id), this.dataset.name, this.dataset.perms, Number(this.dataset.repos), Number(this.dataset.versions), Number(this.dataset.limit))">编辑</button>
                                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleApiKey(<?php echo (int)$key['id']; ?>)"><?php echo !empty($key['is_active']) ? '禁用' : '启用'; ?></button>
                                            <button type="button" class="btn btn-danger-soft btn-sm" onclick="deleteApiKey(<?php echo (int)$key['id']; ?>)">删除</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($currentPage === 'settings'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">基本设置</h1>
                        <p class="page-subtitle">站点信息、文件限制与全局功能开关</p>
                    </div>
                </div>

                <div class="card admin-section">
                    <div class="card-header"><h2 class="card-title">系统参数</h2></div>
                    <div class="card-body">
                        <form id="settingsForm">
                            <div class="admin-grid-2 mb-4">
                                <div class="form-group">
                                    <label class="form-label">站点名称</label>
                                    <input type="text" class="form-control" name="site_name" value="<?php echo wipic_e(getConfig('site_name', 'Wi-Pic 图床')); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">站点 URL</label>
                                    <input type="text" class="form-control" name="site_url" value="<?php echo wipic_e(getConfig('site_url', 'http://localhost')); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">最大图片大小</label>
                                    <div class="size-input-group">
                                        <input type="number" class="form-control" name="max_file_size" id="maxFileSize" value="10" step="0.01">
                                        <select class="form-select" name="max_file_size_unit" id="maxFileSizeUnit">
                                            <option value="KB">KB</option>
                                            <option value="MB" selected>MB</option>
                                            <option value="GB">GB</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">允许的图片格式</label>
                                    <input type="text" class="form-control" name="allowed_types" value="<?php echo wipic_e(getConfig('allowed_types', 'jpg,jpeg,png,gif,webp')); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">默认用户 API 配额</label>
                                    <input type="number" class="form-control" name="default_user_quota" value="<?php echo wipic_e(getConfig('default_user_quota', 1000)); ?>">
                                </div>
                            </div>

                            <h3 class="card-title mb-3">功能开关</h3>
                            <div class="admin-grid-2 mb-6">
                                <div class="setting-card">
                                    <div><h4>启用注册</h4><p>允许新用户注册账号</p></div>
                                    <label class="switch"><input type="checkbox" name="enable_registration" <?php echo getConfig('enable_registration', true) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>需要邀请码</h4><p>注册时必须提供有效邀请码</p></div>
                                    <label class="switch"><input type="checkbox" name="require_invite" <?php echo getConfig('require_invite', true) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>启用 API</h4><p>开启 REST API 接口访问</p></div>
                                    <label class="switch"><input type="checkbox" name="enable_api" <?php echo getConfig('enable_api', true) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>启用视频上传</h4><p>允许上传视频媒体文件</p></div>
                                    <label class="switch"><input type="checkbox" name="enable_video_upload" <?php echo getConfig('enable_video_upload', true) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>视频缩略图</h4><p>为上传视频自动生成预览图</p></div>
                                    <label class="switch"><input type="checkbox" name="video_thumbnail_enabled" <?php echo getConfig('video_thumbnail_enabled', true) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                            </div>

                            <h3 class="card-title mb-3">视频设置</h3>
                            <div class="admin-grid-2 mb-4">
                                <div class="form-group">
                                    <label class="form-label">允许的视频格式</label>
                                    <input type="text" class="form-control" name="allowed_video_types" value="<?php echo wipic_e(getConfig('allowed_video_types', 'mp4,webm,avi,mov,wmv,mkv,m4v')); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">最大视频大小</label>
                                    <div class="size-input-group">
                                        <input type="number" class="form-control" name="max_video_size" id="maxVideoSize" value="200" step="0.01">
                                        <select class="form-select" name="max_video_size_unit" id="maxVideoSizeUnit">
                                            <option value="KB">KB</option>
                                            <option value="MB" selected>MB</option>
                                            <option value="GB">GB</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">保存设置</button>
                        </form>
                    </div>
                </div>

                <div class="card admin-section">
                    <div class="card-header"><h2 class="card-title">修改管理员密码</h2></div>
                    <div class="card-body">
                        <form id="passwordForm" style="max-width: 440px;">
                            <div class="form-group">
                                <label class="form-label">新密码</label>
                                <input type="password" class="form-control" name="new_password" placeholder="至少 6 位" required minlength="6">
                            </div>
                            <div class="form-group">
                                <label class="form-label">确认新密码</label>
                                <input type="password" class="form-control" name="confirm_password" placeholder="再次输入新密码" required minlength="6">
                            </div>
                            <button type="submit" class="btn btn-primary">更新密码</button>
                        </form>
                    </div>
                </div>

            <?php elseif ($currentPage === 'watermark'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">水印与压缩</h1>
                        <p class="page-subtitle">配置自动水印、图片压缩质量与格式转换</p>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <form id="watermarkForm">
                            <div class="admin-grid-2 mb-6">
                                <div class="setting-card">
                                    <div><h4>启用水印</h4><p>上传图片时自动添加文字或图片水印</p></div>
                                    <label class="switch"><input type="checkbox" name="watermark_enabled" <?php echo getConfig('watermark_enabled', false) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>启用压缩</h4><p>上传时按目标质量自动压缩图片</p></div>
                                    <label class="switch"><input type="checkbox" name="enable_compression" <?php echo getConfig('enable_compression', false) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                            </div>

                            <h3 class="card-title mb-3">文字与图片水印</h3>
                            <div class="admin-grid-2 mb-4">
                                <div class="form-group">
                                    <label class="form-label">水印文字</label>
                                    <input type="text" class="form-control" name="watermark_text" value="<?php echo wipic_e(getConfig('watermark_text', 'Wi-Pic 图床')); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">水印位置</label>
                                    <?php $wmPos = getConfig('watermark_position', '右下'); ?>
                                    <select class="form-select" name="watermark_position">
                                        <option value="右下" <?php echo $wmPos === '右下' ? 'selected' : ''; ?>>右下</option>
                                        <option value="左下" <?php echo $wmPos === '左下' ? 'selected' : ''; ?>>左下</option>
                                        <option value="右上" <?php echo $wmPos === '右上' ? 'selected' : ''; ?>>右上</option>
                                        <option value="左上" <?php echo $wmPos === '左上' ? 'selected' : ''; ?>>左上</option>
                                        <option value="居中" <?php echo $wmPos === '居中' ? 'selected' : ''; ?>>居中</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">字体大小 (px)</label>
                                    <input type="number" class="form-control" name="watermark_font_size" value="<?php echo wipic_e(getConfig('watermark_font_size', 20)); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">透明度 (0.1 - 1.0)</label>
                                    <input type="number" class="form-control" name="watermark_opacity" value="<?php echo wipic_e(getConfig('watermark_opacity', 0.5)); ?>" step="0.1" min="0.1" max="1">
                                </div>
                            </div>

                            <div class="form-group mb-6">
                                <label class="form-label">水印图片 URL（留空则使用文字水印）</label>
                                <input type="text" class="form-control" name="watermark_image_url" value="<?php echo wipic_e(getConfig('watermark_image_url', '')); ?>" placeholder="https://...">
                            </div>

                            <h3 class="card-title mb-3">质量与格式转换</h3>
                            <div class="admin-grid-3 mb-4">
                                <div class="form-group">
                                    <label class="form-label">图片质量 (1-100)</label>
                                    <input type="number" class="form-control" name="image_quality" value="<?php echo wipic_e(getConfig('image_quality', 85)); ?>" min="1" max="100">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">压缩质量 (1-100)</label>
                                    <input type="number" class="form-control" name="compression_quality" value="<?php echo wipic_e(getConfig('compression_quality', 80)); ?>" min="1" max="100">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">目标格式</label>
                                    <?php $fmt = getConfig('convert_format', ''); ?>
                                    <select class="form-select" name="convert_format">
                                        <option value="">不转换</option>
                                        <option value="jpg" <?php echo $fmt === 'jpg' ? 'selected' : ''; ?>>JPG</option>
                                        <option value="png" <?php echo $fmt === 'png' ? 'selected' : ''; ?>>PNG</option>
                                        <option value="webp" <?php echo $fmt === 'webp' ? 'selected' : ''; ?>>WebP</option>
                                    </select>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">保存设置</button>
                        </form>
                    </div>
                </div>

            <?php elseif ($currentPage === 'upload-limits'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">上传限制</h1>
                        <p class="page-subtitle">配置访问控制、IP 名单、每日频控及分辨率约束</p>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <form id="uploadLimitsForm">
                            <div class="admin-grid-3 mb-6">
                                <div class="setting-card">
                                    <div><h4>仅登录上传</h4><p>禁止未登录游客上传</p></div>
                                    <label class="switch"><input type="checkbox" name="login_required_upload" <?php echo getConfig('login_required_upload', false) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>IP 黑名单</h4><p>拦截黑名单内 IP</p></div>
                                    <label class="switch"><input type="checkbox" name="enable_ip_blacklist" <?php echo getConfig('enable_ip_blacklist', false) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                                <div class="setting-card">
                                    <div><h4>IP 白名单</h4><p>仅放行白名单内 IP</p></div>
                                    <label class="switch"><input type="checkbox" name="enable_ip_whitelist" <?php echo getConfig('enable_ip_whitelist', false) ? 'checked' : ''; ?>><span class="switch-track"></span></label>
                                </div>
                            </div>

                            <div class="admin-grid-2 mb-4">
                                <div class="form-group">
                                    <label class="form-label">IP 黑名单（逗号分隔）</label>
                                    <input type="text" class="form-control" name="ip_blacklist" value="<?php echo wipic_e(getConfig('ip_blacklist', '')); ?>" placeholder="192.168.1.1,10.0.0.1">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">IP 白名单（逗号分隔）</label>
                                    <input type="text" class="form-control" name="ip_whitelist" value="<?php echo wipic_e(getConfig('ip_whitelist', '')); ?>" placeholder="192.168.1.1,10.0.0.1">
                                </div>
                            </div>

                            <div class="admin-grid-2 mb-4">
                                <div class="form-group">
                                    <label class="form-label">每日最大上传次数（0 为不限制）</label>
                                    <input type="number" class="form-control" name="daily_upload_limit" value="<?php echo wipic_e(getConfig('daily_upload_limit', 0)); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">每分钟上传速率限制（0 为不限制）</label>
                                    <input type="number" class="form-control" name="upload_rate_limit_per_min" value="<?php echo wipic_e(getConfig('upload_rate_limit_per_min', 30)); ?>" min="0">
                                </div>
                            </div>

                            <div class="form-group mb-6">
                                <label class="form-label">可信代理 / CDN IP 段（逗号分隔，支持 IPv4/IPv6 CIDR）</label>
                                <input type="text" class="form-control mono" name="trusted_proxies" value="<?php echo wipic_e(getConfig('trusted_proxies', '')); ?>" placeholder="例如：127.0.0.1,::1,10.0.0.0/8（留空则直接取 REMOTE_ADDR）">
                                <div class="text-xs text-muted mt-1">
                                    当前审计识别 IP：<code><?php echo wipic_e(getClientIP()); ?></code> · 直连 REMOTE_ADDR：<code><?php echo wipic_e($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); ?></code>
                                </div>
                            </div>

                            <h3 class="card-title mb-3">图片分辨率限制（像素，0 为不限制）</h3>
                            <div class="admin-grid-2 mb-4">
                                <div class="form-group">
                                    <label class="form-label">最小宽度</label>
                                    <input type="number" class="form-control" name="min_image_width" value="<?php echo wipic_e(getConfig('min_image_width', 0)); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">最小高度</label>
                                    <input type="number" class="form-control" name="min_image_height" value="<?php echo wipic_e(getConfig('min_image_height', 0)); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">最大宽度</label>
                                    <input type="number" class="form-control" name="max_image_width" value="<?php echo wipic_e(getConfig('max_image_width', 0)); ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">最大高度</label>
                                    <input type="number" class="form-control" name="max_image_height" value="<?php echo wipic_e(getConfig('max_image_height', 0)); ?>">
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">保存设置</button>
                        </form>
                    </div>
                </div>

            <?php elseif ($currentPage === 'files'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">全部文件</h1>
                        <p class="page-subtitle">检索、预览与批量管理所有用户上传的图片和视频</p>
                    </div>
                    <div class="page-actions">
                        <span id="fileCount" class="badge badge-neutral">共 0 个文件</span>
                        <button type="button" class="btn btn-danger btn-sm" id="batchDeleteBtn" style="display: none;" onclick="batchDeleteFiles()">
                            <?php echo wipic_icon('trash', 13); ?> 批量删除 (<span id="selectedCount">0</span>)
                        </button>
                    </div>
                </div>

                <form id="fileFilterForm" class="toolbar" onsubmit="loadFiles(1); return false;">
                    <div class="toolbar-group" style="flex: 1;">
                        <select class="form-select form-select-sm" name="type" id="filterType" style="width: 110px;">
                            <option value="all">全部类型</option>
                            <option value="image">图片</option>
                            <option value="video">视频</option>
                        </select>
                        <select class="form-select form-select-sm" name="user_id" id="filterUser" style="width: 140px;">
                            <option value="">全部用户</option>
                            <?php if (!empty($users['data'])): ?>
                                <?php foreach ($users['data'] as $u): ?>
                                    <option value="<?php echo (int)$u['id']; ?>"><?php echo wipic_e($u['username']); ?></option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                        <div class="search-box">
                            <span class="search-icon"><?php echo wipic_icon('search', 14); ?></span>
                            <input type="text" class="form-control form-control-sm" name="search" id="filterSearch" placeholder="搜索文件名...">
                        </div>
                        <input type="date" class="form-control form-control-sm" name="date_from" id="filterDateFrom" style="width: 145px;" aria-label="开始日期">
                        <input type="date" class="form-control form-control-sm" name="date_to" id="filterDateTo" style="width: 145px;" aria-label="结束日期">
                    </div>
                    <div class="toolbar-group">
                        <button type="submit" class="btn btn-primary btn-sm">筛选</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="resetFileFilter()">重置</button>
                    </div>
                </form>

                <div class="table-wrap">
                    <table class="table" id="filesTable">
                        <thead>
                            <tr>
                                <th style="width: 36px;"><input type="checkbox" id="selectAll" onchange="toggleSelectAll()"></th>
                                <th>预览</th>
                                <th>文件名</th>
                                <th>类型</th>
                                <th>上传人</th>
                                <th>大小</th>
                                <th>尺寸</th>
                                <th>浏览</th>
                                <th>上传时间</th>
                                <th>IP</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody id="filesTableBody">
                            <tr><td colspan="11" style="text-align:center; padding:40px; color:var(--text-muted);">加载中...</td></tr>
                        </tbody>
                    </table>
                </div>
                <nav class="pagination" id="filesPagination"></nav>

            <?php elseif ($currentPage === 'api-audit'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">API 审计</h1>
                        <p class="page-subtitle">监控 API 密钥调用频率并管理限额状态</p>
                    </div>
                </div>

                <div class="card admin-section" id="editApiKeyStatusCard" style="display: none;">
                    <div class="card-header">
                        <h2 class="card-title">调整密钥限额与状态</h2>
                        <button type="button" class="icon-btn icon-btn-ghost" onclick="closeEditApiKeyStatus()"><?php echo wipic_icon('x', 15); ?></button>
                    </div>
                    <div class="card-body">
                        <form id="editApiKeyStatusForm">
                            <input type="hidden" name="id" id="editApiKeyStatusId">
                            <div class="admin-grid-3 mb-4">
                                <div class="form-group">
                                    <label class="form-label">每日限额（0 为不限）</label>
                                    <input type="number" class="form-control" name="daily_limit" id="editApiKeyStatusDailyLimit">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">状态</label>
                                    <select class="form-select" name="is_active" id="editApiKeyIsActive">
                                        <option value="1">启用</option>
                                        <option value="0">暂停</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">暂停提示</label>
                                    <input type="text" class="form-control" name="pause_message" id="editApiKeyStatusPauseMessage" placeholder="可选提示信息">
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm">保存</button>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="closeEditApiKeyStatus()">取消</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="table" id="apiAuditTable">
                        <thead>
                            <tr>
                                <th>密钥名称</th>
                                <th>所属用户</th>
                                <th>累计调用</th>
                                <th>日限额</th>
                                <th>最后使用</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody id="apiAuditTableBody">
                            <tr><td colspan="7" style="text-align:center; padding:40px; color:var(--text-muted);">加载中...</td></tr>
                        </tbody>
                    </table>
                </div>

            <?php elseif ($currentPage === 'user-groups'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">用户分级管理</h1>
                        <p class="page-subtitle">配置各等级用户的存储配额、上传权限与 API 限制</p>
                    </div>
                    <div class="page-actions">
                        <button type="button" class="btn btn-primary btn-sm" onclick="createGroup()">
                            <?php echo wipic_icon('plus', 14); ?> 创建等级
                        </button>
                    </div>
                </div>

                <div class="groups-grid" id="groupsGrid"></div>

                <div class="modal-backdrop" id="groupModal">
                    <div class="modal-dialog modal-dialog-lg">
                        <div class="modal-header">
                            <h3 class="modal-title" id="groupModalTitle">编辑用户组</h3>
                            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeGroupModal()"><?php echo wipic_icon('x', 16); ?></button>
                        </div>
                        <form id="groupForm">
                            <div class="modal-body">
                                <input type="hidden" name="group_id" id="editGroupId">
                                <div class="admin-grid-2">
                                    <div class="form-group">
                                        <label class="form-label">组标识（英文）</label>
                                        <input type="text" class="form-control" name="name" id="editGroupName" placeholder="vip1" required>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">显示名称</label>
                                        <input type="text" class="form-control" name="display_name" id="editGroupDisplayName" placeholder="VIP 1" required>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">存储空间 (MB)</label>
                                        <input type="number" class="form-control" name="storage_size_mb" id="editGroupStorageSize">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">单图上限 (MB)</label>
                                        <input type="number" class="form-control" name="max_file_size_mb" id="editGroupMaxFileSize">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">单视频上限 (MB)</label>
                                        <input type="number" class="form-control" name="max_video_size_mb" id="editGroupMaxVideoSize">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">单次最大上传数</label>
                                        <input type="number" class="form-control" name="max_upload_count" id="editGroupMaxUploadCount">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">每日 API 次数</label>
                                        <input type="number" class="form-control" name="daily_api_limit" id="editGroupDailyApiLimit">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">优先级</label>
                                        <input type="number" class="form-control" name="priority" id="editGroupPriority">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">允许上传视频</label>
                                        <select class="form-select" name="allow_video_upload" id="editGroupAllowVideo">
                                            <option value="0">不允许</option>
                                            <option value="1">允许</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">允许视频转码</label>
                                        <select class="form-select" name="allow_video_convert" id="editGroupAllowConvert">
                                            <option value="0">不允许</option>
                                            <option value="1">允许</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">设为默认组</label>
                                        <select class="form-select" name="is_default" id="editGroupIsDefault">
                                            <option value="0">否</option>
                                            <option value="1">是</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary btn-sm" onclick="closeGroupModal()">取消</button>
                                <button type="submit" class="btn btn-primary btn-sm">保存</button>
                            </div>
                        </form>
                    </div>
                </div>

            <?php elseif ($currentPage === 'activity-logs'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">活动日志</h1>
                        <p class="page-subtitle">审计用户登录与 API 上传操作记录</p>
                    </div>
                </div>

                <div class="toolbar">
                    <div class="toolbar-group" style="flex: 1;">
                        <select class="form-select form-select-sm" id="logTypeFilter" style="width: 130px;" onchange="loadActivityLogs(1)">
                            <option value="">全部类型</option>
                            <option value="login">登录</option>
                            <option value="api_upload">API 上传</option>
                        </select>
                        <input type="text" class="form-control form-control-sm" id="logSearchInput" placeholder="搜索用户名或 IP..." style="max-width: 220px;" onkeyup="debounceLoadActivityLogs()">
                        <input type="date" class="form-control form-control-sm" id="logDateFrom" style="width: 145px;" onchange="loadActivityLogs(1)">
                        <input type="date" class="form-control form-control-sm" id="logDateTo" style="width: 145px;" onchange="loadActivityLogs(1)">
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="loadActivityLogs(1)">筛选</button>
                </div>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>时间</th>
                                <th>类型</th>
                                <th>用户</th>
                                <th>IP 地址</th>
                                <th>状态</th>
                                <th>详情</th>
                            </tr>
                        </thead>
                        <tbody id="activityLogsBody">
                            <tr><td colspan="6" style="text-align:center; padding:40px; color:var(--text-muted);">加载中...</td></tr>
                        </tbody>
                    </table>
                </div>
                <nav class="pagination" id="activityLogsPagination"></nav>

            <?php elseif ($currentPage === 'api-request-logs'): ?>
                <div class="page-header">
                    <div>
                        <h1 class="page-title">API 请求日志</h1>
                        <p class="page-subtitle">排查接口请求参数、状态码与响应耗时</p>
                    </div>
                </div>

                <div class="toolbar">
                    <div class="toolbar-group" style="flex: 1;">
                        <select class="form-select form-select-sm" id="logMethodFilter" style="width: 110px;" onchange="loadApiRequestLogs(1)">
                            <option value="">全部方法</option>
                            <option value="POST">POST</option>
                            <option value="GET">GET</option>
                            <option value="DELETE">DELETE</option>
                        </select>
                        <input type="text" class="form-control form-control-sm" id="logEndpointInput" placeholder="API 端点" style="width: 150px;" onkeyup="debounceLoadApiReqLogs()">
                        <input type="text" class="form-control form-control-sm" id="logIpInput" placeholder="IP 地址" style="width: 130px;" onkeyup="debounceLoadApiReqLogs()">
                        <select class="form-select form-select-sm" id="logCodeFilter" style="width: 120px;" onchange="loadApiRequestLogs(1)">
                            <option value="">全部状态码</option>
                            <option value="200">200</option>
                            <option value="400">400</option>
                            <option value="401">401</option>
                            <option value="403">403</option>
                            <option value="405">405</option>
                            <option value="413">413</option>
                            <option value="500">500</option>
                        </select>
                        <input type="date" class="form-control form-control-sm" id="logDateFrom" style="width: 140px;" onchange="loadApiRequestLogs(1)">
                        <input type="date" class="form-control form-control-sm" id="logDateTo" style="width: 140px;" onchange="loadApiRequestLogs(1)">
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="loadApiRequestLogs(1)">筛选</button>
                </div>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>时间</th>
                                <th>文件名</th>
                                <th>大小</th>
                                <th>文件 URL</th>
                                <th>IP</th>
                                <th>状态码</th>
                                <th>耗时</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody id="apiRequestLogsBody">
                            <tr><td colspan="8" style="text-align:center; padding:40px; color:var(--text-muted);">加载中...</td></tr>
                        </tbody>
                    </table>
                </div>
                <nav class="pagination" id="apiRequestLogsPagination"></nav>

            <?php else: ?>
                <div class="empty-state">
                    <div class="empty-icon"><?php echo wipic_icon('alert-triangle', 22); ?></div>
                    <h3>页面未找到</h3>
                    <p>未知管理视图：<code><?php echo wipic_e($currentPage); ?></code></p>
                    <a href="?page=dashboard" class="btn btn-primary btn-sm">返回仪表盘</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Shared Admin Modals -->
<div class="modal-backdrop" id="userModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">编辑用户</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('userModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="userForm">
            <div class="modal-body">
                <input type="hidden" name="user_id" id="editUserId">
                <div class="form-group">
                    <label class="form-label">用户名</label>
                    <input type="text" class="form-control" name="username" id="editUsername" readonly>
                </div>
                <div class="admin-grid-2">
                    <div class="form-group">
                        <label class="form-label">角色</label>
                        <select class="form-select" name="role" id="editRole">
                            <option value="user">普通用户</option>
                            <option value="admin">管理员</option>
                            <option value="upload_only">仅上传</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">用户分级</label>
                        <select class="form-select" name="group_id" id="editUserGroupId">
                            <?php if (is_array($allGroups)): foreach ($allGroups as $g): ?>
                                <option value="<?php echo (int)$g['id']; ?>"><?php echo wipic_e($g['display_name']); ?></option>
                            <?php endforeach; endif; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">状态</label>
                        <select class="form-select" name="is_active" id="editIsActive">
                            <option value="1">正常</option>
                            <option value="0">禁用</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">API 配额</label>
                        <input type="number" class="form-control" name="api_quota" id="editApiQuota">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('userModal')">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">保存</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="resetPasswordModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">重置用户密码</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('resetPasswordModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="resetPasswordForm">
            <div class="modal-body">
                <input type="hidden" name="user_id" id="resetPasswordUserId">
                <div class="form-group">
                    <label class="form-label">用户名</label>
                    <input type="text" class="form-control" id="resetPasswordUsername" readonly>
                </div>
                <div class="form-group">
                    <label class="form-label">新密码</label>
                    <input type="password" class="form-control" name="new_password" id="resetPasswordNew" minlength="6" required placeholder="至少 6 位">
                </div>
                <div class="form-group">
                    <label class="form-label">确认密码</label>
                    <input type="password" class="form-control" id="resetPasswordConfirm" minlength="6" required placeholder="再次输入新密码">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('resetPasswordModal')">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">确认修改</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="remindPasswordModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">提醒用户修改密码</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('remindPasswordModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="remindPasswordForm">
            <div class="modal-body">
                <input type="hidden" name="user_id" id="remindPasswordUserId">
                <div class="form-group">
                    <label class="form-label">用户名</label>
                    <input type="text" class="form-control" id="remindPasswordUsername" readonly>
                </div>
                <div class="form-group">
                    <label class="form-label">改密原因</label>
                    <textarea class="form-textarea" id="remindPasswordReason" rows="3" required placeholder="例如：密码强度不足，请立即更换"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('remindPasswordModal')">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">发送提醒</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="inviteModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">生成邀请码</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('inviteModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="inviteForm">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">有效期（天）</label>
                    <input type="number" class="form-control" name="validity_days" value="365" min="1">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('inviteModal')">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">生成</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="apiKeyModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">创建 API 密钥</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('apiKeyModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="apiKeyForm">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">密钥名称</label>
                    <input type="text" class="form-control" name="name" placeholder="例如：我的应用" required>
                </div>
                <div class="form-group">
                    <label class="form-label">权限</label>
                    <div class="perm-chips">
                        <label class="perm-chip" onclick="togglePermChip(this)">
                            <input type="checkbox" name="api_permissions" value="upload"><span class="chip-dot"></span>图片上传
                        </label>
                    </div>
                </div>
                <div id="apiKeyJsonSyncQuotaFields" style="display: none;">
                    <div class="admin-grid-2">
                        <div class="form-group">
                            <label class="form-label">最大仓库数 (0=不限)</label>
                            <input type="number" class="form-control" id="apiKeyJsonMaxRepos" name="json_max_repos" value="0" min="0">
                        </div>
                        <div class="form-group">
                            <label class="form-label">每仓最大版本数 (0=不限)</label>
                            <input type="number" class="form-control" id="apiKeyJsonMaxVersions" name="json_max_versions" value="0" min="0">
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">每日请求限制</label>
                    <input type="number" class="form-control" name="daily_limit" value="1000" min="1">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('apiKeyModal')">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">创建</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="editApiKeyModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">编辑 API 密钥权限</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('editApiKeyModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <form id="editApiKeyPermForm">
            <div class="modal-body">
                <input type="hidden" id="editApiKeyId" name="id">
                <div class="form-group">
                    <label class="form-label">密钥名称</label>
                    <input type="text" class="form-control" id="editApiKeyName" readonly>
                </div>
                <div class="form-group">
                    <label class="form-label">权限</label>
                    <div class="perm-chips">
                        <label class="perm-chip" onclick="togglePermChip(this)">
                            <input type="checkbox" name="edit_permissions" value="upload"><span class="chip-dot"></span>图片上传
                        </label>
                    </div>
                </div>
                <div id="editApiKeyJsonSyncQuotaFields" style="display: none;">
                    <div class="admin-grid-2">
                        <div class="form-group">
                            <label class="form-label">最大仓库数 (0=不限)</label>
                            <input type="number" class="form-control" id="editApiKeyJsonMaxRepos" name="json_max_repos" value="0" min="0">
                        </div>
                        <div class="form-group">
                            <label class="form-label">每仓最大版本数 (0=不限)</label>
                            <input type="number" class="form-control" id="editApiKeyJsonMaxVersions" name="json_max_versions" value="0" min="0">
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">每日请求限制</label>
                    <input type="number" class="form-control" id="editApiKeyDailyLimit" name="daily_limit" value="1000" min="1">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('editApiKeyModal')">取消</button>
                <button type="submit" class="btn btn-primary btn-sm">保存</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-backdrop" id="logDetailModal">
    <div class="modal-dialog modal-dialog-lg" style="max-width: 820px;">
        <div class="modal-header">
            <h3 class="modal-title">请求详情</h3>
            <button type="button" class="icon-btn icon-btn-ghost" onclick="closeModal('logDetailModal')"><?php echo wipic_icon('x', 16); ?></button>
        </div>
        <div class="modal-body" id="logDetailContent"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('logDetailModal')">关闭</button>
        </div>
    </div>
</div>

<?php
$maxFileSizeBytes = (int)getConfig('max_file_size', 10485760);
$maxVideoSizeBytes = (int)getConfig('max_video_size', 209715200);

$extraScripts = "<script>\n"
    . "const CONFIG_MAX_FILE_BYTES = " . $maxFileSizeBytes . ";\n"
    . "const CONFIG_MAX_VIDEO_BYTES = " . $maxVideoSizeBytes . ";\n"
    . <<<'JS'
function esc(text) {
    return window.WiPic ? WiPic.escapeHtml(text) : String(text == null ? '' : text);
}

function showModal(id) { WiPic.modal.open(id); }
function openModal(id) { WiPic.modal.open(id); }
function closeModal(id) { WiPic.modal.close(id); }

async function adminMutate(url, payload, opts) {
    const options = opts || {};
    const method = options.method || 'POST';
    const headers = { 'X-CSRF-Token': WiPic.csrfToken() };
    let body;

    if (payload instanceof FormData) {
        if (!payload.has('csrf_token')) payload.append('csrf_token', WiPic.csrfToken());
        body = payload;
    } else if (payload instanceof URLSearchParams) {
        body = payload;
    } else if (payload !== undefined && payload !== null) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(payload);
    }

    const res = await fetch(url, {
        method: method,
        credentials: 'include',
        headers: headers,
        body: body
    });
    return res.json();
}

function formatDate(dateStr) {
    if (!dateStr) return '-';
    const s = String(dateStr).trim();
    // Database already stores Asia/Shanghai local time (YYYY-MM-DD HH:MM:SS)
    if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/.test(s) && !s.endsWith('Z') && !/[+-]\d{2}:?\d{2}$/.test(s)) {
        return s.replace('T', ' ').slice(0, 16);
    }
    const d = new Date(s);
    if (isNaN(d.getTime())) return s;
    return d.toLocaleString('zh-CN', {
        timeZone: 'Asia/Shanghai',
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit'
    });
}

function formatBytes(bytes) {
    return WiPic.formatBytes(bytes);
}

function convertToBytes(value, unit) {
    switch (unit) {
        case 'GB': return Math.round(value * 1073741824);
        case 'MB': return Math.round(value * 1048576);
        case 'KB': return Math.round(value * 1024);
        default: return Math.round(value);
    }
}

function initSizeInput(inputId, selectId, bytes) {
    const input = document.getElementById(inputId);
    const select = document.getElementById(selectId);
    if (!input || !select || !bytes) return;
    let unit = 'MB';
    let value = bytes;
    if (bytes >= 1073741824) { unit = 'GB'; value = Math.round(bytes / 1073741824 * 100) / 100; }
    else if (bytes >= 1048576) { unit = 'MB'; value = Math.round(bytes / 1048576 * 100) / 100; }
    else if (bytes >= 1024) { unit = 'KB'; value = Math.round(bytes / 1024 * 100) / 100; }
    else { unit = 'KB'; value = bytes; }
    input.value = value;
    select.value = unit;
}

initSizeInput('maxFileSize', 'maxFileSizeUnit', CONFIG_MAX_FILE_BYTES);
initSizeInput('maxVideoSize', 'maxVideoSizeUnit', CONFIG_MAX_VIDEO_BYTES);

function renderPagination(containerId, pagination, onPageChange) {
    const container = document.getElementById(containerId);
    if (!container) return;
    container.innerHTML = '';
    if (!pagination || pagination.total_pages <= 1) return;

    const currentPage = Number(pagination.current_page) || 1;
    const totalPages = Number(pagination.total_pages) || 1;

    function addBtn(label, page, isCurrent) {
        const el = document.createElement(isCurrent ? 'span' : 'button');
        el.className = 'page-link' + (isCurrent ? ' current' : '');
        el.textContent = label;
        if (!isCurrent) {
            el.type = 'button';
            el.addEventListener('click', function () { onPageChange(page); });
        }
        container.appendChild(el);
    }

    function addDots() {
        const sp = document.createElement('span');
        sp.className = 'page-link';
        sp.textContent = '...';
        container.appendChild(sp);
    }

    if (currentPage > 1) addBtn('上一页', currentPage - 1, false);
    const start = Math.max(1, currentPage - 2);
    const end = Math.min(totalPages, currentPage + 2);
    if (start > 1) {
        addBtn('1', 1, false);
        if (start > 2) addDots();
    }
    for (let i = start; i <= end; i++) {
        addBtn(String(i), i, i === currentPage);
    }
    if (end < totalPages) {
        if (end < totalPages - 1) addDots();
        addBtn(String(totalPages), totalPages, false);
    }
    if (currentPage < totalPages) addBtn('下一页', currentPage + 1, false);
}

/* Perm chips */
function togglePermChip(label) {
    const input = label.querySelector('input[type="checkbox"]');
    if (!input) return;
    input.checked = !input.checked;
    label.classList.toggle('active', input.checked);
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

function updateJsonSyncQuotaVisibility() {
    const assetChecked = document.querySelector('input[name="permissions"][value="json_sync"]')?.checked;
    const assetFields = document.getElementById('jsonSyncQuotaFields');
    if (assetFields) assetFields.style.display = assetChecked ? 'block' : 'none';

    const apiChecked = document.querySelector('input[name="api_permissions"][value="json_sync"]')?.checked;
    const apiFields = document.getElementById('apiKeyJsonSyncQuotaFields');
    if (apiFields) apiFields.style.display = apiChecked ? 'block' : 'none';

    const editChecked = document.querySelector('input[name="edit_permissions"][value="json_sync"]')?.checked;
    const editFields = document.getElementById('editApiKeyJsonSyncQuotaFields');
    if (editFields) editFields.style.display = editChecked ? 'block' : 'none';
}

document.querySelectorAll('.perm-chip input[type="checkbox"]').forEach(function (cb) {
    cb.closest('.perm-chip')?.classList.toggle('active', cb.checked);
    cb.addEventListener('change', updateJsonSyncQuotaVisibility);
});
updateJsonSyncQuotaVisibility();

/* Users */
function editUser(user) {
    document.getElementById('editUserId').value = user.id;
    document.getElementById('editUsername').value = user.username;
    document.getElementById('editRole').value = user.role;
    document.getElementById('editIsActive').value = user.is_active;
    document.getElementById('editApiQuota').value = user.api_quota;
    const grp = document.getElementById('editUserGroupId');
    if (grp) grp.value = user.group_id || 0;
    showModal('userModal');
}

function showResetPasswordModal(user) {
    document.getElementById('resetPasswordUserId').value = user.id;
    document.getElementById('resetPasswordUsername').value = user.username;
    document.getElementById('resetPasswordNew').value = '';
    document.getElementById('resetPasswordConfirm').value = '';
    showModal('resetPasswordModal');
}

function showRemindPasswordModal(user) {
    document.getElementById('remindPasswordUserId').value = user.id;
    document.getElementById('remindPasswordUsername').value = user.username;
    document.getElementById('remindPasswordReason').value = '';
    showModal('remindPasswordModal');
}

async function cancelRemindPassword(id, username) {
    if (!confirm('确定要取消对用户 ' + username + ' 的改密提醒吗？')) return;
    const result = await adminMutate('api.php?action=set_password_change_required', { user_id: id, required: false, reason: '' });
    if (result.success) { WiPic.toast('已取消改密提醒', 'success'); location.reload(); }
    else WiPic.toast(result.error || '操作失败', 'error');
}

async function deleteUser(id, username) {
    if (!confirm('确定要删除用户 ' + username + ' 吗？')) return;
    const result = await adminMutate('api.php?action=delete_user&id=' + encodeURIComponent(id), { id: id });
    if (result.success) { WiPic.toast('用户已删除', 'success'); location.reload(); }
    else WiPic.toast(result.error || '删除失败', 'error');
}

document.getElementById('userForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(e.target).entries());
    const result = await adminMutate('api.php?action=update_user', data);
    if (result.success) { WiPic.toast('保存成功', 'success'); location.reload(); }
    else WiPic.toast(result.error || '保存失败', 'error');
});

document.getElementById('resetPasswordForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const pwd = document.getElementById('resetPasswordNew').value;
    const cfm = document.getElementById('resetPasswordConfirm').value;
    if (pwd.length < 6) { WiPic.toast('密码长度至少 6 位', 'error'); return; }
    if (pwd !== cfm) { WiPic.toast('两次输入密码不一致', 'error'); return; }
    const userId = parseInt(document.getElementById('resetPasswordUserId').value, 10);
    const result = await adminMutate('api.php?action=reset_user_password', { user_id: userId, new_password: pwd });
    if (result.success) { WiPic.toast('密码已重置', 'success'); closeModal('resetPasswordModal'); }
    else WiPic.toast(result.error || '修改失败', 'error');
});

document.getElementById('remindPasswordForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const userId = parseInt(document.getElementById('remindPasswordUserId').value, 10);
    const reason = document.getElementById('remindPasswordReason').value.trim();
    if (!reason) { WiPic.toast('请输入改密原因', 'error'); return; }
    const result = await adminMutate('api.php?action=set_password_change_required', { user_id: userId, required: true, reason: reason });
    if (result.success) { WiPic.toast('已发送改密提醒', 'success'); closeModal('remindPasswordModal'); location.reload(); }
    else WiPic.toast(result.error || '操作失败', 'error');
});

/* Invitations & API Keys */
function showCreateInviteModal() { showModal('inviteModal'); }
function showCreateApiKeyModal() { showModal('apiKeyModal'); }

async function deleteInvite(id) {
    if (!confirm('确定要删除这个邀请码吗？')) return;
    const r = await adminMutate('api.php?action=delete_invite&id=' + encodeURIComponent(id), { id: id });
    if (r.success) location.reload(); else WiPic.toast(r.error || '删除失败', 'error');
}

async function deleteApiKey(id) {
    if (!confirm('确定要删除这个 API 密钥吗？')) return;
    const r = await adminMutate('api.php?action=delete_api_key&id=' + encodeURIComponent(id), { id: id });
    if (r.success) location.reload(); else WiPic.toast(r.error || '删除失败', 'error');
}

async function toggleApiKey(id) {
    const r = await adminMutate('api.php?action=toggle_api_key&id=' + encodeURIComponent(id), { id: id });
    if (r.success) location.reload(); else WiPic.toast(r.error || '操作失败', 'error');
}

function editApiKey(id, name, permissions, jsonMaxRepos, jsonMaxVersions, dailyLimit) {
    document.getElementById('editApiKeyId').value = id;
    document.getElementById('editApiKeyName').value = name;
    document.getElementById('editApiKeyDailyLimit').value = dailyLimit;
    document.getElementById('editApiKeyJsonMaxRepos').value = jsonMaxRepos;
    document.getElementById('editApiKeyJsonMaxVersions').value = jsonMaxVersions;

    const permArr = permissions ? permissions.split(',').map(function (s) { return s.trim(); }) : [];
    document.querySelectorAll('input[name="edit_permissions"]').forEach(function (cb) {
        cb.checked = permArr.includes(cb.value);
        cb.closest('.perm-chip')?.classList.toggle('active', cb.checked);
    });
    updateJsonSyncQuotaVisibility();
    showModal('editApiKeyModal');
}

document.getElementById('inviteForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const r = await adminMutate('api.php?action=create_invite', new FormData(e.target));
    if (r.success) { WiPic.copy(r.code); setTimeout(function () { location.reload(); }, 600); }
    else WiPic.toast(r.error || '生成失败', 'error');
});

document.getElementById('apiKeyForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    // Ensure array syntax for multiple permissions if needed
    const r = await adminMutate('api.php?action=create_admin_api_key', fd);
    if (r.success) { WiPic.copy(r.api_key); setTimeout(function () { location.reload(); }, 600); }
    else WiPic.toast(r.error || '创建失败', 'error');
});

document.getElementById('editApiKeyPermForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const permissions = Array.from(document.querySelectorAll('input[name="edit_permissions"]:checked')).map(function (cb) { return cb.value; });
    const r = await adminMutate('api.php?action=update_api_key_permissions', {
        id: parseInt(document.getElementById('editApiKeyId').value, 10),
        permissions: permissions,
        json_max_repos: parseInt(document.getElementById('editApiKeyJsonMaxRepos').value, 10) || 0,
        json_max_versions: parseInt(document.getElementById('editApiKeyJsonMaxVersions').value, 10) || 0,
        daily_limit: parseInt(document.getElementById('editApiKeyDailyLimit').value, 10) || 1000
    });
    if (r.success) { WiPic.toast('保存成功', 'success'); location.reload(); }
    else WiPic.toast(r.error || '保存失败', 'error');
});

/* Settings / Watermark / Limits */
async function submitSettingsForm(form, checkboxNames, transformFn) {
    const fd = new FormData(form);
    const data = {};
    fd.forEach(function (value, key) {
        if (key.endsWith('_unit')) return;
        data[key] = value;
    });
    if (transformFn) transformFn(data, fd);
    checkboxNames.forEach(function (name) {
        const cb = form.querySelector('[name="' + name + '"]');
        if (cb) data[name] = cb.checked ? 'true' : 'false';
    });
    const r = await adminMutate('api.php?action=save_settings', data);
    if (r.success) { WiPic.toast('设置已保存', 'success'); setTimeout(function () { location.reload(); }, 500); }
    else WiPic.toast(r.error || '保存失败', 'error');
}

document.getElementById('settingsForm')?.addEventListener('submit', function (e) {
    e.preventDefault();
    submitSettingsForm(
        e.target,
        ['enable_registration', 'require_invite', 'enable_api', 'enable_video_upload', 'video_thumbnail_enabled'],
        function (data, fd) {
            data.max_file_size = convertToBytes(parseFloat(fd.get('max_file_size')) || 0, fd.get('max_file_size_unit') || 'MB');
            data.max_video_size = convertToBytes(parseFloat(fd.get('max_video_size')) || 0, fd.get('max_video_size_unit') || 'MB');
        }
    );
});

document.getElementById('passwordForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(e.target).entries());
    if (data.new_password !== data.confirm_password) { WiPic.toast('两次密码输入不一致', 'error'); return; }
    if (data.new_password.length < 6) { WiPic.toast('密码长度至少 6 位', 'error'); return; }
    const r = await adminMutate('api.php?action=change_password', { password: data.new_password });
    if (r.success) { WiPic.toast('管理员密码已更新', 'success'); e.target.reset(); }
    else WiPic.toast(r.error || '修改失败', 'error');
});

document.getElementById('watermarkForm')?.addEventListener('submit', function (e) {
    e.preventDefault();
    submitSettingsForm(e.target, ['watermark_enabled', 'enable_compression']);
});

document.getElementById('uploadLimitsForm')?.addEventListener('submit', function (e) {
    e.preventDefault();
    submitSettingsForm(e.target, ['login_required_upload', 'enable_ip_blacklist', 'enable_ip_whitelist']);
});

/* User Groups */
async function loadUserGroups() {
    const grid = document.getElementById('groupsGrid');
    if (!grid) return;
    try {
        const data = await fetch('api.php?action=get_user_groups').then(function (r) { return r.json(); });
        grid.innerHTML = (data.groups || []).map(function (group) {
            return '<div class="group-card">'
                + '<div class="group-card-head">'
                + '<strong>' + esc(group.display_name) + '</strong>'
                + (group.is_default == 1 ? '<span class="badge badge-accent">默认</span>' : '<span class="badge badge-neutral">' + esc(group.name) + '</span>')
                + '</div>'
                + '<div class="group-card-rows">'
                + '<div class="group-card-row"><span>存储空间</span><strong>' + esc(formatBytes(group.storage_size)) + '</strong></div>'
                + '<div class="group-card-row"><span>单图上限</span><strong>' + esc(formatBytes(group.max_file_size)) + '</strong></div>'
                + '<div class="group-card-row"><span>单视频上限</span><strong>' + esc(formatBytes(group.max_video_size)) + '</strong></div>'
                + '<div class="group-card-row"><span>视频上传</span><strong>' + (group.allow_video_upload == 1 ? '允许' : '禁止') + '</strong></div>'
                + '<div class="group-card-row"><span>每次上传</span><strong>' + Number(group.max_upload_count) + ' 个</strong></div>'
                + '<div class="group-card-row"><span>每日 API</span><strong>' + Number(group.daily_api_limit) + ' 次</strong></div>'
                + '</div>'
                + '<button type="button" class="btn btn-secondary btn-sm btn-block" onclick="editGroup(' + Number(group.id) + ')">编辑配置</button>'
                + '</div>';
        }).join('');
    } catch (err) {
        grid.innerHTML = '<div class="empty-state"><p>加载用户组失败</p></div>';
    }
}

async function editGroup(id) {
    const data = await fetch('api.php?action=get_user_group&id=' + encodeURIComponent(id)).then(function (r) { return r.json(); });
    if (!data.group) return;
    const g = data.group;
    document.getElementById('editGroupId').value = g.id;
    document.getElementById('editGroupName').value = g.name;
    document.getElementById('editGroupDisplayName').value = g.display_name;
    document.getElementById('editGroupStorageSize').value = Math.round(g.storage_size / 1048576);
    document.getElementById('editGroupMaxFileSize').value = Math.round(g.max_file_size / 1048576);
    document.getElementById('editGroupMaxVideoSize').value = Math.round(g.max_video_size / 1048576);
    document.getElementById('editGroupMaxUploadCount').value = g.max_upload_count;
    document.getElementById('editGroupDailyApiLimit').value = g.daily_api_limit;
    document.getElementById('editGroupAllowVideo').value = g.allow_video_upload;
    document.getElementById('editGroupAllowConvert').value = g.allow_video_convert;
    document.getElementById('editGroupIsDefault').value = g.is_default;
    document.getElementById('editGroupPriority').value = g.priority;
    document.getElementById('groupModalTitle').textContent = '编辑用户组';
    showModal('groupModal');
}

function createGroup() {
    document.getElementById('groupForm').reset();
    document.getElementById('editGroupId').value = '';
    document.getElementById('editGroupStorageSize').value = '200';
    document.getElementById('editGroupMaxFileSize').value = '10';
    document.getElementById('editGroupMaxVideoSize').value = '200';
    document.getElementById('editGroupMaxUploadCount').value = '10';
    document.getElementById('editGroupDailyApiLimit').value = '1000';
    document.getElementById('groupModalTitle').textContent = '创建用户组';
    showModal('groupModal');
}

function closeGroupModal() { closeModal('groupModal'); }

document.getElementById('groupForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(e.target).entries());
    data.storage_size = Math.round((parseFloat(data.storage_size_mb) || 0) * 1048576);
    data.max_file_size = Math.round((parseFloat(data.max_file_size_mb) || 0) * 1048576);
    data.max_video_size = Math.round((parseFloat(data.max_video_size_mb) || 0) * 1048576);
    delete data.storage_size_mb;
    delete data.max_file_size_mb;
    delete data.max_video_size_mb;
    const r = await adminMutate('api.php?action=save_user_group', data);
    if (r.success) { WiPic.toast('保存成功', 'success'); closeGroupModal(); loadUserGroups(); }
    else WiPic.toast(r.error || '保存失败', 'error');
});

/* Files */
async function loadFiles(page = 1) {
    const tbody = document.getElementById('filesTableBody');
    if (!tbody) return;
    const params = new URLSearchParams({
        action: 'get_files',
        page: String(page),
        type: document.getElementById('filterType')?.value || 'all',
        search: document.getElementById('filterSearch')?.value || ''
    });
    const uid = document.getElementById('filterUser')?.value;
    const df = document.getElementById('filterDateFrom')?.value;
    const dt = document.getElementById('filterDateTo')?.value;
    if (uid) params.set('user_id', uid);
    if (df) params.set('date_from', df);
    if (dt) params.set('date_to', dt);

    try {
        const data = await fetch('api.php?' + params.toString()).then(function (r) { return r.json(); });
        const countSpan = document.getElementById('fileCount');
        if (!data.data || data.data.length === 0) {
            tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:40px; color:var(--text-muted);">暂无文件</td></tr>';
            if (countSpan) countSpan.textContent = '共 0 个文件';
            document.getElementById('filesPagination').innerHTML = '';
            return;
        }
        if (countSpan) countSpan.textContent = '共 ' + Number(data.pagination?.total || data.data.length) + ' 个文件';

        tbody.innerHTML = data.data.map(function (file) {
            const isVideo = file.file_type === 'video';
            const relUrl = '../uploads/' + file.file_path;
            const thumbUrl = '../application/thumb.php?img=' + encodeURIComponent('/' + file.file_path);
            const preview = isVideo
                ? '<video src="' + esc(relUrl) + '" class="thumb-mini" muted></video>'
                : '<img src="' + esc(thumbUrl) + '" class="thumb-mini" loading="lazy">';
            const dims = (file.width && file.height) ? (file.width + '×' + file.height) : '-';
            const uname = file.username || (file.user_id == 0 ? '游客' : '用户#' + file.user_id);
            const badge = isVideo ? '<span class="badge badge-info">视频</span>' : '<span class="badge badge-success">图片</span>';
            const fname = esc(file.original_name || file.filename || '');

            return '<tr data-id="' + Number(file.id) + '" data-type="' + (isVideo ? 'video' : 'image') + '">'
                + '<td><input type="checkbox" class="file-checkbox" onchange="updateBatchDeleteButton()"></td>'
                + '<td>' + preview + '</td>'
                + '<td><div class="truncate" style="max-width:160px;" title="' + fname + '">' + fname + '</div></td>'
                + '<td>' + badge + '</td>'
                + '<td>' + esc(uname) + '</td>'
                + '<td class="mono text-xs">' + esc(formatBytes(file.file_size || 0)) + '</td>'
                + '<td class="mono text-xs">' + esc(dims) + '</td>'
                + '<td class="mono text-xs">' + Number(file.views || 0) + '</td>'
                + '<td class="text-xs text-muted">' + esc(formatDate(file.created_at)) + '</td>'
                + '<td class="mono text-xs text-muted">' + esc(file.ip || file.upload_ip || '-') + '</td>'
                + '<td><div class="flex gap-1">'
                + '<a href="' + esc(relUrl) + '" target="_blank" class="btn btn-secondary btn-sm">查看</a>'
                + '<button type="button" class="btn btn-danger-soft btn-sm" onclick="deleteFile(' + Number(file.id) + ', \'' + (isVideo ? 'video' : 'image') + '\')">删除</button>'
                + '</div></td></tr>';
        }).join('');

        const selAll = document.getElementById('selectAll');
        if (selAll) selAll.checked = false;
        updateBatchDeleteButton();
        renderPagination('filesPagination', data.pagination, function (p) { loadFiles(p); });
    } catch (err) {
        tbody.innerHTML = '<tr><td colspan="11" style="text-align:center; padding:40px; color:var(--danger);">加载失败</td></tr>';
    }
}

function resetFileFilter() {
    document.getElementById('filterType').value = 'all';
    document.getElementById('filterUser').value = '';
    document.getElementById('filterSearch').value = '';
    document.getElementById('filterDateFrom').value = '';
    document.getElementById('filterDateTo').value = '';
    loadFiles(1);
}

async function deleteFile(id, type) {
    if (!confirm('确定要删除这个文件吗？')) return;
    const data = await adminMutate('api.php?action=delete_file&id=' + encodeURIComponent(id) + '&file_type=' + encodeURIComponent(type), { id: id, file_type: type });
    if (data.success) { WiPic.toast('已删除', 'success'); loadFiles(); }
    else WiPic.toast(data.error || '删除失败', 'error');
}

function toggleSelectAll() {
    const checked = document.getElementById('selectAll').checked;
    document.querySelectorAll('.file-checkbox').forEach(function (cb) { cb.checked = checked; });
    updateBatchDeleteButton();
}

function updateBatchDeleteButton() {
    const checked = document.querySelectorAll('.file-checkbox:checked');
    const btn = document.getElementById('batchDeleteBtn');
    const cnt = document.getElementById('selectedCount');
    if (btn) btn.style.display = checked.length > 0 ? 'inline-flex' : 'none';
    if (cnt) cnt.textContent = String(checked.length);
}

async function batchDeleteFiles() {
    const checked = document.querySelectorAll('.file-checkbox:checked');
    if (checked.length === 0) return;
    if (!confirm('确定要删除选中的 ' + checked.length + ' 个文件吗？此操作不可恢复。')) return;

    const imageIds = [];
    const videoIds = [];
    checked.forEach(function (cb) {
        const tr = cb.closest('tr');
        if (tr.dataset.type === 'video') videoIds.push(parseInt(tr.dataset.id, 10));
        else imageIds.push(parseInt(tr.dataset.id, 10));
    });

    let deleted = 0;
    if (imageIds.length > 0) {
        const r = await adminMutate('api.php?action=batch_delete_files', { ids: imageIds, type: 'image' });
        if (r.success) deleted += Number(r.deleted || 0);
    }
    if (videoIds.length > 0) {
        const r = await adminMutate('api.php?action=batch_delete_files', { ids: videoIds, type: 'video' });
        if (r.success) deleted += Number(r.deleted || 0);
    }
    WiPic.toast('成功删除 ' + deleted + ' 个文件', 'success');
    loadFiles();
}

/* API Audit */
async function loadApiAudit() {
    const tbody = document.getElementById('apiAuditTableBody');
    if (!tbody) return;
    const data = await fetch('api.php?action=get_api_usage').then(function (r) { return r.json(); });
    if (!data.data || data.data.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:40px; color:var(--text-muted);">暂无 API 密钥</td></tr>';
        return;
    }
    tbody.innerHTML = data.data.map(function (key) {
        const active = Number(key.is_active) === 1;
        return '<tr>'
            + '<td><strong>' + esc(key.name) + '</strong></td>'
            + '<td>' + esc(key.username || (key.user_id == 0 ? '系统' : '用户#' + key.user_id)) + '</td>'
            + '<td class="mono">' + Number(key.request_count || 0) + '</td>'
            + '<td class="mono">' + esc(key.daily_limit || '无限制') + '</td>'
            + '<td class="text-xs text-muted">' + esc(key.last_used_at ? formatDate(key.last_used_at) : '从未使用') + '</td>'
            + '<td><span class="badge ' + (active ? 'badge-success' : 'badge-danger') + '">' + (active ? '正常' : '已暂停') + '</span></td>'
            + '<td><div class="flex gap-1">'
            + '<button type="button" class="btn btn-secondary btn-sm" onclick="editApiKeyStatus(' + Number(key.id) + ', ' + (active ? 1 : 0) + ', ' + Number(key.daily_limit || 0) + ')">编辑</button>'
            + '<button type="button" class="btn btn-secondary btn-sm" onclick="toggleApiKeyStatus(' + Number(key.id) + ', ' + (active ? 0 : 1) + ')">' + (active ? '暂停' : '启用') + '</button>'
            + '</div></td></tr>';
    }).join('');
}

function editApiKeyStatus(id, isActive, dailyLimit) {
    document.getElementById('editApiKeyStatusId').value = id;
    document.getElementById('editApiKeyIsActive').value = isActive ? '1' : '0';
    document.getElementById('editApiKeyStatusDailyLimit').value = dailyLimit || 0;
    document.getElementById('editApiKeyStatusCard').style.display = 'block';
}

function closeEditApiKeyStatus() {
    document.getElementById('editApiKeyStatusCard').style.display = 'none';
}

async function toggleApiKeyStatus(id, newStatus) {
    const r = await adminMutate('api.php?action=toggle_api_key_status&id=' + encodeURIComponent(id) + '&is_active=' + encodeURIComponent(newStatus), { id: id, is_active: newStatus });
    if (r.success) loadApiAudit(); else WiPic.toast(r.error || '操作失败', 'error');
}

document.getElementById('editApiKeyStatusForm')?.addEventListener('submit', async function (e) {
    e.preventDefault();
    const fd = new FormData(e.target);
    const r = await adminMutate('api.php?action=update_api_key_limit', new URLSearchParams({
        id: fd.get('id'),
        daily_limit: fd.get('daily_limit'),
        is_active: fd.get('is_active')
    }));
    if (r.success) { WiPic.toast('保存成功', 'success'); closeEditApiKeyStatus(); loadApiAudit(); }
    else WiPic.toast(r.error || '保存失败', 'error');
});

/* Activity Logs */
let actLogTimer = null;
function debounceLoadActivityLogs() {
    clearTimeout(actLogTimer);
    actLogTimer = setTimeout(function () { loadActivityLogs(1); }, 300);
}

async function loadActivityLogs(page = 1) {
    const tbody = document.getElementById('activityLogsBody');
    if (!tbody) return;
    const params = new URLSearchParams({ action: 'get_activity_logs', page: String(page), per_page: '20' });
    const t = document.getElementById('logTypeFilter')?.value;
    const s = document.getElementById('logSearchInput')?.value;
    const df = document.getElementById('logDateFrom')?.value;
    const dt = document.getElementById('logDateTo')?.value;
    if (t) params.set('action_type', t);
    if (s) params.set('search', s);
    if (df) params.set('date_from', df);
    if (dt) params.set('date_to', dt);

    const data = await fetch('api.php?' + params.toString()).then(function (r) { return r.json(); });
    if (!data.data || data.data.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:40px; color:var(--text-muted);">暂无日志记录</td></tr>';
        document.getElementById('activityLogsPagination').innerHTML = '';
        return;
    }
    const typeMap = {
        login: '<span class="badge badge-info">登录</span>',
        api_upload: '<span class="badge badge-warning">API 上传</span>'
    };
    tbody.innerHTML = data.data.map(function (log) {
        const badge = log.status === 'success' ? '<span class="badge badge-success">成功</span>' : '<span class="badge badge-danger">失败</span>';
        return '<tr>'
            + '<td class="text-xs text-muted">' + esc(formatDate(log.created_at)) + '</td>'
            + '<td>' + (typeMap[log.action_type] || esc(log.action_type)) + '</td>'
            + '<td>' + esc(log.username || (log.user_id == 0 ? '系统' : '用户#' + log.user_id)) + '</td>'
            + '<td class="mono text-xs">' + esc(log.ip || '-') + '</td>'
            + '<td>' + badge + '</td>'
            + '<td class="text-xs truncate" style="max-width:240px;">' + esc(log.error_message || log.details || '-') + '</td>'
            + '</tr>';
    }).join('');
    renderPagination('activityLogsPagination', data.pagination, function (p) { loadActivityLogs(p); });
}

/* API Request Logs */
let apiReqLogCache = [];
let apiReqTimer = null;
function debounceLoadApiReqLogs() {
    clearTimeout(apiReqTimer);
    apiReqTimer = setTimeout(function () { loadApiRequestLogs(1); }, 300);
}

async function loadApiRequestLogs(page = 1) {
    const tbody = document.getElementById('apiRequestLogsBody');
    if (!tbody) return;
    const params = new URLSearchParams({ action: 'get_api_request_logs', page: String(page), per_page: '20' });
    const m = document.getElementById('logMethodFilter')?.value;
    const ep = document.getElementById('logEndpointInput')?.value;
    const ip = document.getElementById('logIpInput')?.value;
    const code = document.getElementById('logCodeFilter')?.value;
    const df = document.getElementById('logDateFrom')?.value;
    const dt = document.getElementById('logDateTo')?.value;
    if (m) params.set('http_method', m);
    if (ep) params.set('api_endpoint', ep);
    if (ip) params.set('ip', ip);
    if (code) params.set('response_code', code);
    if (df) params.set('date_from', df);
    if (dt) params.set('date_to', dt);

    const data = await fetch('api.php?' + params.toString()).then(function (r) { return r.json(); });
    apiReqLogCache = Array.isArray(data.data) ? data.data : [];
    if (apiReqLogCache.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; padding:40px; color:var(--text-muted);">暂无请求日志</td></tr>';
        document.getElementById('apiRequestLogsPagination').innerHTML = '';
        return;
    }
    tbody.innerHTML = apiReqLogCache.map(function (log, idx) {
        const codeNum = Number(log.response_code || 0);
        const cls = codeNum >= 200 && codeNum < 300 ? 'badge-success' : (codeNum >= 500 ? 'badge-warning' : 'badge-danger');
        let fileName = '-';
        let fileSize = '-';
        let urlCell = '-';
        try {
            const p = JSON.parse(log.request_params || '{}');
            fileName = p.file_name || p.filename || '-';
            if (p.file_size) fileSize = formatBytes(p.file_size);
        } catch (e) {}
        try {
            const r = JSON.parse(log.response_body || '{}');
            if (r.url) {
                const short = r.url.length > 36 ? r.url.slice(0, 36) + '...' : r.url;
                urlCell = '<a href="' + esc(r.url) + '" target="_blank" rel="noopener">' + esc(short) + '</a>';
            }
        } catch (e) {}
        return '<tr>'
            + '<td class="text-xs text-muted">' + esc(formatDate(log.created_at)) + '</td>'
            + '<td class="text-xs truncate" style="max-width:130px;">' + esc(fileName) + '</td>'
            + '<td class="mono text-xs">' + esc(fileSize) + '</td>'
            + '<td class="text-xs truncate" style="max-width:170px;">' + urlCell + '</td>'
            + '<td class="mono text-xs">' + esc(log.request_ip || '-') + '</td>'
            + '<td><span class="badge ' + cls + '">' + codeNum + '</span></td>'
            + '<td class="mono text-xs">' + Number(log.response_time || 0) + ' ms</td>'
            + '<td><button type="button" class="btn btn-secondary btn-sm" onclick="showLogDetail(' + idx + ')">详情</button></td>'
            + '</tr>';
    }).join('');
    renderPagination('apiRequestLogsPagination', data.pagination, function (p) { loadApiRequestLogs(p); });
}

function showLogDetail(idx) {
    const log = apiReqLogCache[idx];
    if (!log) return;
    const content = document.getElementById('logDetailContent');
    content.innerHTML = '<div class="admin-grid-3 mb-4 text-sm">'
        + '<div><strong>ID：</strong>' + Number(log.id) + '</div>'
        + '<div><strong>时间：</strong>' + esc(formatDate(log.created_at)) + '</div>'
        + '<div><strong>状态码：</strong>' + Number(log.response_code) + '</div>'
        + '<div><strong>方法：</strong>' + esc(log.http_method) + '</div>'
        + '<div><strong>端点：</strong><code>' + esc(log.api_endpoint) + '</code></div>'
        + '<div><strong>耗时：</strong>' + Number(log.response_time) + ' ms</div>'
        + '<div><strong>用户：</strong>' + esc(log.user_id || '游客') + '</div>'
        + '<div><strong>密钥：</strong>' + esc(log.api_key_name || '无') + '</div>'
        + '<div><strong>IP：</strong><code>' + esc(log.request_ip || '-') + '</code></div>'
        + '</div>'
        + '<div class="mb-3"><div class="text-xs text-muted mb-2">User-Agent</div><pre class="json-out">' + esc(log.user_agent || '-') + '</pre></div>'
        + '<div class="mb-3"><div class="text-xs text-muted mb-2">请求头</div><pre class="json-out">' + esc(log.request_headers || '{}') + '</pre></div>'
        + '<div class="mb-3"><div class="text-xs text-muted mb-2">请求参数</div><pre class="json-out">' + esc(log.request_params || '{}') + '</pre></div>'
        + '<div><div class="text-xs text-muted mb-2">响应内容</div><pre class="json-out">' + esc(log.response_body || '{}') + '</pre></div>';
    showModal('logDetailModal');
}

/* Bootstrap active page loaders */
if (document.getElementById('groupsGrid')) loadUserGroups();
if (document.getElementById('filesTable')) loadFiles(1);
if (document.getElementById('apiAuditTable')) loadApiAudit();
if (document.getElementById('activityLogsBody')) loadActivityLogs(1);
if (document.getElementById('apiRequestLogsBody')) loadApiRequestLogs(1);
</script>
JS;

wipic_render_footer([
    'base_path' => '../',
    'show_footer' => false,
    'extra_scripts' => $extraScripts,
]);

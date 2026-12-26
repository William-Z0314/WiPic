<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';
require_once __DIR__ . '/includes/layout.php';

sendSecurityHeaders();

$isLoggedIn = isLoggedIn();
$currentUser = $isLoggedIn ? getCurrentUser() : null;
if (function_exists('releaseSessionLock')) {
    releaseSessionLock();
}
$stats = getStats();
$siteUrl = rtrim((string)getConfig('site_url', 'http://localhost'), '/');
$siteUrlEsc = wipic_e($siteUrl);
$maxFileSizeStr = formatFileSize((int)getConfig('max_file_size', 10485760));

$extraCss = <<<CSS
.docs-layout {
    display: grid;
    grid-template-columns: 220px minmax(0, 1fr);
    gap: 24px;
    align-items: start;
}
.docs-toc {
    position: sticky;
    top: calc(var(--topbar-h) + 20px);
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    padding: 14px 10px;
    max-height: calc(100vh - var(--topbar-h) - 40px);
    overflow-y: auto;
}
.docs-toc-title {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--text-muted);
    padding: 0 10px 8px;
}
.docs-toc ul {
    list-style: none;
    display: flex;
    flex-direction: column;
    gap: 2px;
}
.docs-toc a {
    display: block;
    padding: 6px 10px;
    border-radius: var(--radius-sm);
    font-size: 13px;
    color: var(--text-secondary);
    transition: background-color 0.15s ease, color 0.15s ease;
}
.docs-toc a:hover {
    background: var(--surface-2);
    color: var(--text);
}
.docs-toc a.sub {
    padding-left: 22px;
    font-size: 12.5px;
}
.docs-body {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 28px;
}
.docs-section {
    scroll-margin-top: calc(var(--topbar-h) + 20px);
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.docs-section-title {
    font-size: 18px;
    font-weight: 600;
    letter-spacing: -0.015em;
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--text);
    padding-bottom: 10px;
    border-bottom: 1px solid var(--border);
}
.docs-subheading {
    font-size: 13.5px;
    font-weight: 600;
    color: var(--text);
    margin-top: 6px;
}
.docs-prose {
    font-size: 13.5px;
    color: var(--text-secondary);
    line-height: 1.65;
}
.docs-prose code {
    background: var(--surface-2);
    border: 1px solid var(--border);
    padding: 1px 6px;
    border-radius: var(--radius-xs);
    font-size: 12px;
    color: var(--text);
}
.docs-list {
    margin-left: 20px;
    font-size: 13.5px;
    color: var(--text-secondary);
    line-height: 1.85;
}
.endpoint-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    overflow: hidden;
}
.endpoint-head {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 12px 16px;
    background: var(--surface-2);
    border-bottom: 1px solid var(--border);
}
.endpoint-path {
    font-family: var(--font-mono);
    font-size: 13px;
    font-weight: 500;
    color: var(--text);
    word-break: break-all;
}
.endpoint-desc {
    margin-left: auto;
    font-size: 12.5px;
    color: var(--text-muted);
}
.endpoint-body {
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.method-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 2px 8px;
    border-radius: var(--radius-xs);
    font-family: var(--font-mono);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}
.method-get { background: var(--info-soft); color: var(--info); }
.method-post { background: var(--success-soft); color: var(--success); }
.method-delete { background: var(--danger-soft); color: var(--danger); }
.method-info { background: var(--accent-soft); color: var(--accent); }
.code-block .code-pre {
    white-space: pre;
    overflow-x: auto;
}
@media (max-width: 900px) {
    .docs-layout {
        grid-template-columns: 1fr;
    }
    .docs-toc {
        position: static;
        max-height: none;
    }
    .endpoint-desc {
        margin-left: 0;
        width: 100%;
    }
}
CSS;

function api_render_code(string $label, string $code): void
{
    echo '<div class="code-block">';
    echo '<div class="code-header">';
    echo '<span>' . wipic_e($label) . '</span>';
    echo '<button type="button" class="btn btn-ghost btn-sm" data-copy-code>';
    echo wipic_icon('copy', 13) . ' <span>复制</span>';
    echo '</button>';
    echo '</div>';
    echo '<pre class="code-pre"><code>' . wipic_e($code) . '</code></pre>';
    echo '</div>';
}

wipic_render_head('API 文档 - ' . wipic_site_name(), [
    'extra_css' => $extraCss,
]);
wipic_render_navbar('api', [
    'logged_in' => $isLoggedIn,
    'user' => $currentUser,
]);
?>
<main class="page-main">
    <div class="container container-lg">
        <div class="page-header">
            <div>
                <h1 class="page-title">API 参考文档</h1>
                <p class="page-subtitle">RESTful HTTP 接口，支持图片/视频上传、列表查询与文件管理</p>
            </div>
            <div class="page-actions">
                <?php if ($isLoggedIn): ?>
                    <a href="profile.php" class="btn btn-primary btn-sm">
                        <?php echo wipic_icon('key', 14); ?>
                        <span>管理 API 密钥</span>
                    </a>
                <?php else: ?>
                    <a href="login.php" class="btn btn-primary btn-sm">
                        <?php echo wipic_icon('log-in', 14); ?>
                        <span>登录获取密钥</span>
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="stats-strip mb-6">
            <div class="stat-card">
                <div class="stat-label"><span>图片总数</span><?php echo wipic_icon('image', 15); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_images'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>总访问量</span><?php echo wipic_icon('eye', 15); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_views'] ?? 0)); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>单文件上限</span><?php echo wipic_icon('hard-drive', 15); ?></div>
                <div class="stat-value"><?php echo wipic_e($maxFileSizeStr); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label"><span>累计上传</span><?php echo wipic_icon('upload', 15); ?></div>
                <div class="stat-value"><?php echo number_format((int)($stats['total_uploads'] ?? 0)); ?></div>
            </div>
        </div>

        <div class="docs-layout">
            <aside class="docs-toc" aria-label="文档目录">
                <div class="docs-toc-title">目录</div>
                <ul>
                    <li><a href="#overview">API 概览</a></li>
                    <li><a href="#authentication">认证方式</a></li>
                    <li><a href="#upload" class="sub">上传文件</a></li>
                    <li><a href="#list" class="sub">获取列表</a></li>
                    <li><a href="#delete" class="sub">删除文件</a></li>
                    <li><a href="#errors">错误码</a></li>
                    <li><a href="#examples">完整示例</a></li>
                </ul>
            </aside>

            <div class="docs-body">
                <section id="overview" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('book', 18); ?> API 概览</h2>
                    <div class="endpoint-card">
                        <div class="endpoint-head">
                            <span class="method-badge method-info">BASE URL</span>
                            <span class="endpoint-path"><?php echo $siteUrlEsc; ?>/api/v1</span>
                            <button type="button" class="btn btn-secondary btn-sm" style="margin-left: auto;" data-copy="<?php echo $siteUrlEsc; ?>/api/v1">
                                <?php echo wipic_icon('copy', 13); ?> <span>复制</span>
                            </button>
                        </div>
                        <div class="endpoint-body">
                            <p class="docs-prose"><?php echo wipic_e(wipic_site_name()); ?> API 基于 RESTful 架构设计，所有接口响应均采用 UTF-8 编码的 <strong>JSON</strong> 格式。</p>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr><th>请求头</th><th>说明</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr><td><code>Content-Type</code></td><td><code>application/json</code> 或 <code>multipart/form-data</code>（文件上传）</td></tr>
                                        <tr><td><code>X-API-Key</code></td><td>API 密钥（可选，部分接口必填）</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <section id="authentication" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('key', 18); ?> 认证方式</h2>
                    <p class="docs-prose">受保护接口（如文件上传、管理接口）支持以下三种认证方式：</p>

                    <h3 class="docs-subheading">方式一：token 参数（兼容 EasyImages2.0）</h3>
                    <p class="docs-prose">在 POST 表单中添加 <code>token</code> 字段：</p>
                    <?php api_render_code('cURL', "curl -X POST \"{$siteUrl}/api/v1/upload.php\" \\\n  -F \"image=@image.png\" \\\n  -F \"token=your-api-key\""); ?>

                    <h3 class="docs-subheading">方式二：X-API-Key 请求头</h3>
                    <p class="docs-prose">在 HTTP 请求头中添加 <code>X-API-Key</code>：</p>
                    <?php api_render_code('cURL', "curl -X POST \"{$siteUrl}/api/v1/upload.php\" \\\n  -H \"X-API-Key: your-api-key\" \\\n  -F \"file=@image.png\""); ?>

                    <h3 class="docs-subheading">方式三：浏览器会话认证</h3>
                    <p class="docs-prose">在浏览器登录 <?php echo wipic_e(wipic_site_name()); ?> 后，前台页面发起的同源请求会自动携带会话凭证与 CSRF Token。</p>

                    <h3 class="docs-subheading">获取 API 密钥</h3>
                    <ol class="docs-list">
                        <li>登录账号后进入 <a href="profile.php">个人中心</a></li>
                        <li>在「API 密钥」卡片中点击「创建密钥」</li>
                        <li>填写密钥名称并复制生成的 API Key</li>
                    </ol>
                </section>

                <section id="upload" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('upload', 18); ?> 上传文件（图片 / 视频）</h2>
                    <div class="endpoint-card">
                        <div class="endpoint-head">
                            <span class="method-badge method-post">POST</span>
                            <span class="endpoint-path">/api/v1/upload.php</span>
                            <span class="endpoint-desc">上传图片或视频文件到图床</span>
                        </div>
                        <div class="endpoint-body">
                            <h3 class="docs-subheading">请求参数 (multipart/form-data)</h3>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr><th>参数</th><th>类型</th><th>必填</th><th>说明</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr><td><code>image</code> / <code>file</code></td><td>File</td><td><span class="badge badge-danger">必填</span></td><td>要上传的文件（字段名支持 <code>image</code> 或 <code>file</code>）</td></tr>
                                        <tr><td><code>token</code></td><td>string</td><td><span class="badge badge-neutral">可选</span></td><td>API 密钥（可替代 <code>X-API-Key</code> 请求头）</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="docs-prose">支持图片格式：<code>jpg, jpeg, png, gif, webp, bmp, svg</code> · 支持视频格式：<code>mp4, webm, avi, mov, wmv, mkv, m4v</code></p>

                            <h3 class="docs-subheading">cURL 示例</h3>
                            <?php api_render_code('cURL', "# 使用 image 字段名\ncurl -X POST \"{$siteUrl}/api/v1/upload.php\" \\\n  -F \"image=@/path/to/file.jpg\" \\\n  -F \"token=your-api-key\"\n\n# 使用 file 字段名 + X-API-Key 头\ncurl -X POST \"{$siteUrl}/api/v1/upload.php\" \\\n  -H \"X-API-Key: your-api-key\" \\\n  -F \"file=@/path/to/video.mp4\""); ?>

                            <h3 class="docs-subheading">HTML 表单示例</h3>
                            <?php api_render_code('HTML', "<form action=\"{$siteUrl}/api/v1/upload.php\" method=\"post\" enctype=\"multipart/form-data\">\n  <input type=\"file\" name=\"image\" accept=\"image/*\" required>\n  <input type=\"text\" name=\"token\" placeholder=\"API密钥\" required>\n  <input type=\"submit\" value=\"上传\">\n</form>"); ?>

                            <h3 class="docs-subheading">JavaScript (fetch) 示例</h3>
                            <?php api_render_code('JavaScript', "const formData = new FormData();\nformData.append('image', fileInput.files[0]);\nformData.append('token', 'your-api-key');\n\nconst res = await fetch('{$siteUrl}/api/v1/upload.php', {\n  method: 'POST',\n  body: formData\n});\nconst data = await res.json();\nconsole.log(data.url, data.thumb, data.del);"); ?>

                            <h3 class="docs-subheading">响应示例（图片）</h3>
                            <?php api_render_code('JSON (200 OK)', "{\n  \"result\": \"success\",\n  \"code\": 200,\n  \"url\": \"{$siteUrl}/uploads/2024/04/10gwv0y.webp\",\n  \"srcName\": \"example.jpg\",\n  \"thumb\": \"{$siteUrl}/application/thumb.php?img=/uploads/2024/04/10gwv0y.webp\",\n  \"width\": 1920,\n  \"height\": 1080,\n  \"file_size\": 102456,\n  \"del\": \"{$siteUrl}/application/del.php?hash=...\"\n}"); ?>

                            <h3 class="docs-subheading">响应示例（视频）</h3>
                            <?php api_render_code('JSON (200 OK)', "{\n  \"result\": \"success\",\n  \"code\": 200,\n  \"url\": \"{$siteUrl}/uploads/videos/2024/04/b2c3d4.mp4\",\n  \"srcName\": \"video.mp4\",\n  \"type\": \"video\",\n  \"duration\": 125.5,\n  \"duration_formatted\": \"2:05\",\n  \"file_size\": 5242880,\n  \"del\": \"{$siteUrl}/application/del.php?hash=...\"\n}"); ?>

                            <h3 class="docs-subheading">错误响应</h3>
                            <?php api_render_code('JSON (4xx / 5xx)', "{\n  \"result\": \"error\",\n  \"code\": 400,\n  \"error\": \"No file uploaded\"\n}"); ?>
                        </div>
                    </div>
                </section>

                <section id="list" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('list', 18); ?> 获取文件列表</h2>
                    <div class="endpoint-card">
                        <div class="endpoint-head">
                            <span class="method-badge method-get">GET</span>
                            <span class="endpoint-path">/api/v1/list.php</span>
                            <span class="endpoint-desc">分页获取公开的图片和视频列表</span>
                        </div>
                        <div class="endpoint-body">
                            <h3 class="docs-subheading">查询参数</h3>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr><th>参数</th><th>类型</th><th>说明</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr><td><code>page</code></td><td>int</td><td>页码，从 1 开始（默认：1）</td></tr>
                                        <tr><td><code>per_page</code></td><td>int</td><td>每页数量，范围 1-100（默认：20）</td></tr>
                                        <tr><td><code>order_by</code></td><td>string</td><td>排序字段：<code>created_at</code>, <code>views</code>, <code>file_size</code>（默认：created_at）</td></tr>
                                        <tr><td><code>order_dir</code></td><td>string</td><td>排序方向：<code>ASC</code>, <code>DESC</code>（默认：DESC）</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <?php api_render_code('cURL', "curl \"{$siteUrl}/api/v1/list.php?page=1&per_page=10&order_by=created_at&order_dir=DESC\""); ?>
                            <?php api_render_code('JSON (200 OK)', "{\n  \"success\": true,\n  \"data\": [\n    {\n      \"id\": 1,\n      \"filename\": \"a1b2c3d4e5f6.png\",\n      \"original_name\": \"image.png\",\n      \"file_path\": \"2024/04/a1b2c3d4e5f6.png\",\n      \"file_size\": 102456,\n      \"width\": 1920,\n      \"height\": 1080,\n      \"views\": 42,\n      \"created_at\": \"2024-04-16 12:00:00\"\n    }\n  ],\n  \"pagination\": {\n    \"current_page\": 1,\n    \"per_page\": 20,\n    \"total\": 100,\n    \"total_pages\": 5\n  }\n}"); ?>
                        </div>
                    </div>
                </section>

                <section id="delete" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('trash', 18); ?> 删除文件</h2>
                    <div class="endpoint-card">
                        <div class="endpoint-head">
                            <span class="method-badge method-get">GET</span>
                            <span class="endpoint-path">/application/del.php?hash={hash}</span>
                            <span class="endpoint-desc">通过上传返回的删除凭证删除文件</span>
                        </div>
                        <div class="endpoint-body">
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr><th>参数</th><th>类型</th><th>必填</th><th>说明</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr><td><code>hash</code></td><td>string</td><td><span class="badge badge-danger">必填</span></td><td>上传成功后返回的 <code>del</code> 链接中的 hash 参数</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <?php api_render_code('cURL', "curl \"{$siteUrl}/application/del.php?hash=bW8vWG4vcG8yM2pLQzRJUGI0dHlTZkN4L2grVmtwUTFhd1A4czJsbHlMST0=\""); ?>
                            <?php api_render_code('JSON (200 OK)', "{\n  \"result\": \"success\",\n  \"code\": 200,\n  \"message\": \"File deleted successfully\"\n}"); ?>
                        </div>
                    </div>
                </section>

                <section id="errors" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('info', 18); ?> 错误码</h2>
                    <p class="docs-prose">所有错误响应均包含 <code>result: "error"</code> 或 <code>success: false</code> 与 <code>code</code> 状态码。</p>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr><th>状态码</th><th>错误消息</th><th>说明</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><span class="badge badge-warning">400</span></td><td><code>No file uploaded</code></td><td>未检测到上传文件</td></tr>
                                <tr><td><span class="badge badge-warning">400</span></td><td><code>Invalid file type</code></td><td>不支持的文件格式</td></tr>
                                <tr><td><span class="badge badge-warning">400</span></td><td><code>File too large</code></td><td>文件大小超出限制</td></tr>
                                <tr><td><span class="badge badge-danger">401</span></td><td><code>Login required or invalid token</code></td><td>未提供有效登录态或 API 密钥</td></tr>
                                <tr><td><span class="badge badge-danger">401</span></td><td><code>Invalid API key</code></td><td>API 密钥无效或已禁用</td></tr>
                                <tr><td><span class="badge badge-danger">403</span></td><td><code>Video upload disabled</code></td><td>未开启视频上传权限</td></tr>
                                <tr><td><span class="badge badge-neutral">404</span></td><td><code>File not found</code></td><td>目标文件不存在</td></tr>
                                <tr><td><span class="badge badge-neutral">405</span></td><td><code>Method not allowed</code></td><td>不支持当前 HTTP 请求方法</td></tr>
                                <tr><td><span class="badge badge-warning">413</span></td><td><code>File too large</code></td><td>请求体积过大</td></tr>
                                <tr><td><span class="badge badge-danger">419</span></td><td><code>CSRF token invalid or missing</code></td><td>会话 POST 请求缺少有效 CSRF Token</td></tr>
                                <tr><td><span class="badge badge-danger">500</span></td><td><code>Upload failed</code></td><td>服务器内部处理失败</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section id="examples" class="docs-section">
                    <h2 class="docs-section-title"><?php echo wipic_icon('code', 18); ?> 完整代码示例</h2>
                    <h3 class="docs-subheading">Python (requests)</h3>
                    <?php api_render_code('Python', "import requests\n\nupload_url = '{$siteUrl}/api/v1/upload.php'\ntoken = 'your-api-key'\n\nwith open('./example.png', 'rb') as f:\n    resp = requests.post(upload_url, files={'image': ('example.png', f)}, data={'token': token})\n    result = resp.json()\n\nif result.get('result') == 'success':\n    print('URL:', result['url'])\n    print('Thumb:', result['thumb'])\n    print('Delete:', result['del'])\nelse:\n    print('Error:', result.get('error'))\n\n# 获取文件列表\nlist_resp = requests.get('{$siteUrl}/api/v1/list.php', params={'page': 1, 'per_page': 10}).json()\nprint('Total:', list_resp['pagination']['total'])"); ?>
                </section>
            </div>
        </div>
    </div>
</main>
<?php
$extraScripts = <<<'HTML'
<script>
document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-copy-code]');
    if (!btn) return;
    var block = btn.closest('.code-block');
    var code = block ? block.querySelector('pre code') : null;
    if (code && window.WiPic) {
        WiPic.copy(code.textContent, btn);
    }
});
</script>
HTML;

wipic_render_footer([
    'extra_scripts' => $extraScripts,
]);

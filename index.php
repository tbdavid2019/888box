<?php
session_start();
require_once 'config/database.php';
require_once 'config/theme_helper.php';
require_once 'config/turnstile.php';
$db = Database::getInstance();
$pdo = $db->getConnection();

// 獲取統計數據
$stats = [
    'image' => (int)$pdo->query("SELECT COUNT(*) FROM images WHERE is_video = 0 AND is_audio = 0 AND is_file = 0")->fetchColumn(),
    'video' => (int)$pdo->query("SELECT COUNT(*) FROM images WHERE is_video = 1")->fetchColumn(),
    'audio' => (int)$pdo->query("SELECT COUNT(*) FROM images WHERE is_audio = 1")->fetchColumn(),
    'file'  => (int)$pdo->query("SELECT COUNT(*) FROM images WHERE is_file = 1")->fetchColumn(),
];

// Compute base URL for reuse in meta tags and Link headers.
// Reverse proxies terminate TLS before PHP, so also honor the forwarded scheme.
$forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';
$scheme  = $isHttps ? 'https' : 'http';
$host    = $_SERVER['HTTP_HOST'] ?? 'box.david888.com';
$base    = $scheme . '://' . $host;

// RFC 8288 Link headers — AI agent 發現資源
if (!headers_sent()) {
    header('Link: <' . $base . '/.well-known/api-catalog>; rel="api-catalog"', false);
    header('Link: <' . $base . '/skill.php>; rel="service-doc"', false);
    header('Link: <' . $base . '/llms.txt>; rel="help"; type="text/markdown"', false);
    header('Link: <' . $base . '/sitemap.xml>; rel="sitemap"; type="application/xml"', false);
    header('Link: <' . $base . '/mcp.php>; rel="mcp-server"', false);
    header('Link: <' . $base . '/.well-known/mcp/server-card.json>; rel="mcp-server-card"', false);
    header('Link: <' . $base . '/.well-known/agent-skills/index.json>; rel="agent-skills"', false);
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>888 BOX｜個人檔案中心</title>
    <meta name="description" content="888 BOX 是專業、高效、安全的個人檔案中心，支援圖片、影片、音訊與文件託管，提供 WebP 壓縮、Podcast RSS 同步與線上閱讀功能。">

    <!-- Canonical URL -->
    <link rel="canonical" href="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>">

    <!-- LLMs.txt for AI Agents -->
    <link rel="help" type="text/markdown" href="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>/llms.txt" title="LLM Context Documentation">

    <!-- Search engine favicon (PNG + ICO required by Google) -->
    <link rel="icon" type="image/svg+xml" href="/static/favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="/static/favicon-32x32.png">
    <link rel="icon" href="/static/favicon.ico" sizes="any">

    <!-- Apple touch icon -->
    <link rel="apple-touch-icon" sizes="180x180" href="/static/apple-touch-icon.png">

    <!-- Web app manifest -->
    <link rel="manifest" href="/static/site.webmanifest?v=7">
    <script defer src="/static/js/pwa.js?v=3"></script>

    <!-- Open Graph -->
    <meta property="og:title" content="888 BOX｜個人檔案中心">
    <meta property="og:description" content="專業、高效、安全的個人檔案中心，支援圖片、影片、音訊與文件託管。">
    <meta property="og:image" content="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>/static/og-image.png?v=30f0c30">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:url" content="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:site_name" content="888 BOX">
    <meta property="og:locale" content="zh_TW">
    <meta property="og:type" content="website">

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="888 BOX｜個人檔案中心">
    <meta name="twitter:description" content="專業、高效、安全的個人檔案中心，支援圖片、影片、音訊與文件託管。">
    <meta name="twitter:image" content="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>/static/og-image.png?v=30f0c30">

    <!-- Browser theme color -->
    <meta name="theme-color" content="#ffb010">

    <!-- Structured data (JSON-LD) -->
    <script type="application/ld+json">
    <?= json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => '888 BOX',
        'url' => $base,
        'description' => '專業、高效、安全的個人檔案中心，支援圖片、影片、音訊與文件託管。',
        'potentialAction' => [
            '@type' => 'SearchAction',
            'target' => [
                '@type' => 'EntryPoint',
                'urlTemplate' => $base . '/api.php?action=search&q={search_term_string}',
            ],
            'query-input' => 'required name=search_term_string',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
    </script>

    <link rel="stylesheet" href="/static/css/portal.css?v=<?php echo time(); ?>">
    <?php renderThemeStyles($pdo); ?>
    <?php renderTurnstileScript($pdo, 'upload'); ?>
    <?php renderTurnstileJsHelper($pdo, 'upload'); ?>
    <style>
        .stats-badge {
            background: #fff2d1;
            border: 1px solid #9b8350;
            color: var(--text-primary);
            padding: 2px 8px;
            border-radius: 8px;
            font-size: 0.78rem;
            margin-top: 10px;
            display: inline-block;
        }

        .portal-footer {
            margin-top: 60px;
            color: var(--text-secondary);
            font-size: 0.85rem;
        }

        .portal-footer a {
            color: var(--link-color);
            text-decoration: none;
            font-weight: bold;
        }
    </style>
    <link rel="stylesheet" href="/static/css/theme-888.css?v=3">
    <?php renderCustomTrackingCode($pdo); ?>
</head>
<body>
    <?php renderLanguageSwitcher(); ?>
    <div class="header">
        <h1 class="brand-lockup" aria-label="888 BOX">
            <div class="brand-wordmark" aria-hidden="true">
                <span>888</span>
                <span class="brand-box-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"/><path d="M10 12h4"/></svg>
                </span>
                <span>BOX</span>
            </div>
        </h1>
        <p>專業、高效、安全的個人檔案中心</p>
    </div>

    <!-- 跨類型全能智慧上傳面板 -->
    <div class="universal-upload-panel" id="universalUploadPanel">
        <div class="dropzone-box" id="universalDropzone" role="button" tabindex="0" aria-label="拖曳或點擊選擇要上傳的檔案">
            <input type="file" id="universalFileInput" multiple style="display: none;">
            <div class="dropzone-icon">
                <i data-lucide="upload-cloud"></i>
            </div>
            <div class="dropzone-text">
                <h2>拖曳任何檔案至此，或點擊選擇檔案</h2>
                <p>自動辨識圖片、影片、音訊與文件格式並完成託管</p>
            </div>
        </div>

        <?php renderTurnstileWidget($pdo, 'upload', 'upload', 'margin: 12px auto; display: flex; justify-content: center;'); ?>

        <!-- 佇列與上傳結果展示區 -->
        <div id="uploadQueueContainer" class="upload-queue-container" style="display: none;">
            <div class="queue-header">
                <h3><i data-lucide="layers"></i> 上傳與處理列表</h3>
                <button type="button" class="btn-clear-queue" onclick="clearUploadQueue()"><i data-lucide="trash-2"></i> 清除紀錄</button>
            </div>
            <div id="uploadQueueList" class="upload-queue-list"></div>
        </div>
    </div>

    <div class="bento-grid">
        <!-- 圖片中心 -->
        <a href="/upload_image.php" class="card card-images">
            <div>
                <div class="card-icon"><i data-lucide="image"></i></div>
                <h2 class="card-title">圖片</h2>
                <p class="card-desc">支援 WebP 高效壓縮與瀑布流展示</p>
                <div class="stats-badge"><?= $stats['image'] ?> 份資產</div>
            </div>
        </a>

        <!-- 影片中心 -->
        <a href="/upload_video.php" class="card card-videos">
            <div>
                <div class="card-icon"><i data-lucide="clapperboard"></i></div>
                <h2 class="card-title">影片</h2>
                <p class="card-desc">自動提取 MetaData 與 Podcast RSS 同步</p>
                <div class="stats-badge"><?= $stats['video'] ?> 部影片</div>
            </div>
        </a>

        <!-- 文件中心 -->
        <a href="/upload_file.php" class="card card-files">
            <div>
                <div class="card-icon"><i data-lucide="folder-archive"></i></div>
                <h2 class="card-title">文件</h2>
                <p class="card-desc">支援 ZIP, PDF, Word 及 EPUB 線上閱讀</p>
                <div class="stats-badge"><?= $stats['file'] ?> 份文件</div>
            </div>
        </a>

        <!-- 聲音大廳 -->
        <a href="/upload_audio.php" class="card card-audios">
            <div>
                <div class="card-icon"><i data-lucide="mic"></i></div>
                <h2 class="card-title">音訊</h2>
                <p class="card-desc">支援 MP3/WAV 上傳與 Podcast RSS 訂閱</p>
                <div class="stats-badge"><?= $stats['audio'] ?> 首音訊</div>
            </div>
        </a>
    </div>


    <footer class="portal-footer">
        &copy; <?= date('Y') ?> 888 BOX. All rights reserved. <br>
        Created by <a href="https://david888.com" target="_blank" rel="noopener noreferrer">DAVID888</a> | 
        <a href="/skill.php" target="_blank" rel="noopener noreferrer" style="display: inline-flex; align-items: center; gap: 4px;"><i data-lucide="bot" style="width: 15px; height: 15px;"></i> AI Agent Skills</a>
    </footer>

    <script src="/static/js/lucide.min.js"></script>
    <?php renderI18nAssets('portal'); ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.lucide) lucide.createIcons();
            initUniversalDropzone();
        });

        function detectFileType(file) {
            const mime = file.type || '';
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            
            if (mime.startsWith('image/') || ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'].includes(ext)) {
                return { category: 'image', label: '圖片', icon: 'image' };
            }
            if (mime.startsWith('video/') || ['mp4', 'webm', 'mov', 'mkv', 'avi'].includes(ext)) {
                return { category: 'video', label: '影片', icon: 'clapperboard' };
            }
            if (mime.startsWith('audio/') || ['mp3', 'wav', 'aac', 'ogg', 'm4a', 'flac'].includes(ext)) {
                return { category: 'audio', label: '音訊', icon: 'mic' };
            }
            return { category: 'file', label: '文件', icon: 'folder-archive' };
        }

        function formatBytes(bytes) {
            if (bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
        }

        function initUniversalDropzone() {
            const dropzone = document.getElementById('universalDropzone');
            const fileInput = document.getElementById('universalFileInput');
            if (!dropzone || !fileInput) return;

            dropzone.addEventListener('click', (e) => {
                if (e.target !== fileInput) fileInput.click();
            });
            dropzone.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    fileInput.click();
                }
            });

            ['dragenter', 'dragover'].forEach(eventName => {
                dropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.add('dragover');
                });
            });

            ['dragleave', 'drop'].forEach(eventName => {
                dropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.remove('dragover');
                });
            });

            dropzone.addEventListener('drop', (e) => {
                const files = e.dataTransfer.files;
                if (files && files.length > 0) {
                    handleFiles(files);
                }
            });

            fileInput.addEventListener('change', (e) => {
                if (e.target.files && e.target.files.length > 0) {
                    handleFiles(e.target.files);
                    fileInput.value = '';
                }
            });

            window.addEventListener('paste', (e) => {
                if (e.clipboardData && e.clipboardData.files && e.clipboardData.files.length > 0) {
                    handleFiles(e.clipboardData.files);
                }
            });
        }

        function handleFiles(files) {
            const container = document.getElementById('uploadQueueContainer');
            const list = document.getElementById('uploadQueueList');
            if (!container || !list) return;

            container.style.display = 'block';

            Array.from(files).forEach(file => {
                uploadSingleFile(file, list);
            });
        }

        function clearUploadQueue() {
            const list = document.getElementById('uploadQueueList');
            const container = document.getElementById('uploadQueueContainer');
            if (list) list.innerHTML = '';
            if (container) container.style.display = 'none';
        }

        function uploadSingleFile(file, list) {
            const fileInfo = detectFileType(file);
            const itemId = 'queue-' + Math.random().toString(36).substr(2, 9);
            
            const itemEl = document.createElement('div');
            itemEl.className = 'queue-item';
            itemEl.id = itemId;

            const infoEl = document.createElement('div');
            infoEl.className = 'queue-item-info';

            const badgeEl = document.createElement('span');
            badgeEl.className = `type-badge ${fileInfo.category}`;
            const badgeIcon = document.createElement('i');
            badgeIcon.setAttribute('data-lucide', fileInfo.icon);
            badgeIcon.style.width = '12px';
            badgeIcon.style.height = '12px';
            badgeEl.appendChild(badgeIcon);
            badgeEl.appendChild(document.createTextNode(' ' + fileInfo.label));

            const nameEl = document.createElement('span');
            nameEl.className = 'queue-item-name';
            nameEl.setAttribute('title', file.name);
            nameEl.textContent = file.name;

            const sizeEl = document.createElement('span');
            sizeEl.className = 'queue-item-size';
            sizeEl.textContent = `(${formatBytes(file.size)})`;

            infoEl.appendChild(badgeEl);
            infoEl.appendChild(nameEl);
            infoEl.appendChild(sizeEl);

            const actionsWrap = document.createElement('div');
            actionsWrap.className = 'queue-item-actions';
            const statusSpan = document.createElement('span');
            statusSpan.className = 'status-text';
            statusSpan.style.fontSize = '0.82rem';
            statusSpan.textContent = '上傳中 0%...';
            actionsWrap.appendChild(statusSpan);

            const progressBarEl = document.createElement('div');
            progressBarEl.className = 'queue-progress-bar';
            const progressFillEl = document.createElement('div');
            progressFillEl.className = 'queue-progress-fill';
            progressFillEl.style.width = '0%';
            progressBarEl.appendChild(progressFillEl);

            itemEl.appendChild(infoEl);
            itemEl.appendChild(actionsWrap);
            itemEl.appendChild(progressBarEl);

            list.prepend(itemEl);
            if (window.lucide) lucide.createIcons();

            const formData = new FormData();
            formData.append('file', file);

            const turnstileToken = window.turnstileUploadToken || (window.turnstile ? window.turnstile.getResponse() : '');
            if (turnstileToken) {
                formData.append('cf-turnstile-response', turnstileToken);
            }

            const xhr = new XMLHttpRequest();
            xhr.open('POST', '/api.php?action=upload', true);

            const fillEl = itemEl.querySelector('.queue-progress-fill');
            const statusEl = itemEl.querySelector('.status-text');

            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable) {
                    const percent = Math.round((e.loaded / e.total) * 100);
                    if (fillEl) fillEl.style.width = percent + '%';
                    if (statusEl) statusEl.textContent = `上傳中 ${percent}%...`;
                }
            };

            xhr.onload = () => {
                if (window.turnstile) {
                    try { window.turnstile.reset(); } catch(e) {}
                    window.turnstileUploadToken = '';
                }
                try {
                    const response = JSON.parse(xhr.responseText);
                    if (xhr.status === 200 && response.result === 'success') {
                        const data = response.data || {};
                        const pageUrl = data.share_url || data.page_url || data.url || '#';
                        
                        if (fillEl) fillEl.style.width = '100%';
                        
                        const actionsEl = itemEl.querySelector('.queue-item-actions');
                        if (actionsEl) {
                            actionsEl.innerHTML = '';
                            const safeUrl = (typeof pageUrl === 'string' && /^(https?:\/\/|\/)/i.test(pageUrl)) ? pageUrl : '#';

                            const copyBtn = document.createElement('button');
                            copyBtn.type = 'button';
                            copyBtn.className = 'btn-queue-action btn-queue-copy';
                            copyBtn.innerHTML = '<i data-lucide="copy" style="width: 13px; height: 13px;"></i><span>複製連結</span>';
                            copyBtn.addEventListener('click', () => copyText(safeUrl, copyBtn));

                            const viewLink = document.createElement('a');
                            viewLink.href = safeUrl;
                            viewLink.target = '_blank';
                            viewLink.rel = 'noopener noreferrer';
                            viewLink.className = 'btn-queue-action btn-queue-view';
                            viewLink.innerHTML = '<i data-lucide="external-link" style="width: 13px; height: 13px;"></i><span>查看</span>';

                            actionsEl.appendChild(copyBtn);
                            actionsEl.appendChild(viewLink);
                            if (window.lucide) lucide.createIcons();
                        }
                        refreshStats();
                    } else {
                        if (statusEl) {
                            statusEl.classList.add('is-error');
                            statusEl.textContent = '失敗: ' + (response.message || '上傳失敗');
                        }
                    }
                } catch (e) {
                    if (statusEl) {
                        statusEl.classList.add('is-error');
                        statusEl.textContent = '解析回應失敗';
                    }
                }
            };

            xhr.onerror = () => {
                if (window.turnstile) {
                    try { window.turnstile.reset(); } catch(e) {}
                    window.turnstileUploadToken = '';
                }
                if (statusEl) {
                    statusEl.classList.add('is-error');
                    statusEl.textContent = '網路上傳失敗';
                }
            };

            xhr.send(formData);
        }

        function copyText(text, btn) {
            navigator.clipboard.writeText(text).then(() => {
                const span = btn.querySelector('span');
                if (span) {
                    const originalText = span.textContent;
                    span.textContent = '已複製!';
                    setTimeout(() => span.textContent = originalText, 2000);
                }
            }).catch(() => {
                alert('複製失敗，請手動複製: ' + text);
            });
        }

        function refreshStats() {
            fetch('/api.php?action=stats')
                .then(res => res.json())
                .then(res => {
                    if (res.result === 'success' && res.data) {
                        const s = res.data;
                        const badges = document.querySelectorAll('.stats-badge');
                        if (badges[0] && s.image !== undefined) badges[0].textContent = `${s.image} 份資產`;
                        if (badges[1] && s.video !== undefined) badges[1].textContent = `${s.video} 部影片`;
                        if (badges[2] && s.file !== undefined) badges[2].textContent = `${s.file} 份文件`;
                        if (badges[3] && s.audio !== undefined) badges[3].textContent = `${s.audio} 首音訊`;
                    }
                })
                .catch(() => {});
        }
    </script>

    <!-- WebMCP — AI agent 工具提供（navigator.modelContext API） -->
    <script>
    (function() {
        if (typeof navigator === 'undefined' || !navigator.modelContext) return;

        const BASE_URL = window.location.origin;

        navigator.modelContext.provideContext({
            tools: [
                {
                    name: 'upload_image',
                    description: 'Upload an image to 888box. Supports JPG, PNG, WebP, GIF, SVG. Returns a token-based share URL and direct CDN URL.',
                    inputSchema: {
                        type: 'object',
                        properties: {
                            file_url: { type: 'string', description: 'URL of the image to upload (remote ingestion)' },
                            title: { type: 'string', description: 'Optional title' }
                        }
                    },
                    execute: async ({ file_url, title }) => {
                        const fd = new FormData();
                        if (file_url) fd.append('url', file_url);
                        if (title) fd.append('title', title);
                        const r = await fetch(BASE_URL + '/api.php?action=upload', { method: 'POST', body: fd });
                        return r.json();
                    }
                },
                {
                    name: 'list_assets',
                    description: 'List stored assets on 888box with optional type filter and pagination.',
                    inputSchema: {
                        type: 'object',
                        properties: {
                            type:  { type: 'string', enum: ['all', 'image', 'video', 'audio', 'file'], default: 'all' },
                            page:  { type: 'integer', minimum: 1, default: 1 },
                            limit: { type: 'integer', minimum: 1, maximum: 100, default: 20 }
                        }
                    },
                    execute: async ({ type = 'all', page = 1, limit = 20 }) => {
                        const r = await fetch(`${BASE_URL}/api.php?action=list&type=${type}&page=${page}&limit=${limit}`);
                        return r.json();
                    }
                },
                {
                    name: 'search_assets',
                    description: 'Search assets on 888box by keyword across title, path, and URL.',
                    inputSchema: {
                        type: 'object',
                        required: ['query'],
                        properties: {
                            query: { type: 'string', description: 'Search keyword' },
                            type:  { type: 'string', enum: ['all', 'image', 'video', 'audio', 'file'], default: 'all' }
                        }
                    },
                    execute: async ({ query, type = 'all' }) => {
                        const r = await fetch(`${BASE_URL}/api.php?action=search&q=${encodeURIComponent(query)}&type=${type}`);
                        return r.json();
                    }
                },
                {
                    name: 'get_stats',
                    description: 'Get 888box site statistics: total count of images, videos, audio files, and documents.',
                    inputSchema: { type: 'object', properties: {} },
                    execute: async () => {
                        const r = await fetch(BASE_URL + '/api.php?action=stats');
                        return r.json();
                    }
                },
                {
                    name: 'create_asset_seal',
                    description: 'Create a timed, DMS, or ephemeral Seal using the asset manage_token returned by upload.',
                    inputSchema: {
                        type: 'object',
                        required: ['asset_id', 'manage_token', 'mode'],
                        properties: {
                            asset_id: { type: 'integer' },
                            manage_token: { type: 'string' },
                            mode: { type: 'string', enum: ['timed', 'dms', 'ephemeral'] },
                            unlock_at: { type: 'string' },
                            pulse_interval: { type: 'integer' },
                            max_views: { type: 'integer' }
                        }
                    },
                    execute: async (args) => {
                        const payload = { ...args };
                        if (payload.mode === 'timed' && payload.unlock_at) {
                            payload.unlock_at = String(Math.floor(new Date(payload.unlock_at).getTime() / 1000));
                        }
                        const body = new URLSearchParams(payload);
                        const r = await fetch(`${BASE_URL}/api.php?action=seal_create`, { method: 'POST', body });
                        return r.json();
                    }
                },
                {
                    name: 'get_asset_seal',
                    description: 'Read the current Seal status for an asset using its manage_token.',
                    inputSchema: {
                        type: 'object',
                        required: ['asset_id', 'manage_token'],
                        properties: { asset_id: { type: 'integer' }, manage_token: { type: 'string' } }
                    },
                    execute: async ({ asset_id, manage_token }) => {
                        const body = new URLSearchParams({ asset_id, manage_token });
                        const r = await fetch(`${BASE_URL}/api.php?action=seal_capability_status`, { method: 'POST', body });
                        return r.json();
                    }
                }
            ]
        });
    })();
    </script>

    <!-- Webtalk Chat Widget -->
    <script async src="https://webtalk.david888.com/webtalk-chat.js" data-webtalk-scope="origin"></script>
</body>
</html>

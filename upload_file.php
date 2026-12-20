<?php
/** @deprecated Use api.php?action=upload instead */
session_start();
require_once 'config/database.php';
require_once 'config/theme_helper.php';
require_once 'config/turnstile.php';


try {
    $db = Database::getInstance();
    $pdo = $db->getConnection();
    $config = Database::getConfig($pdo);
    
    // 檢查是否需要登入限制
    if ($config && 
        isset($config['login_restriction']) && 
        filter_var($config['login_restriction'], FILTER_VALIDATE_BOOLEAN) && 
        (!isset($_SESSION['loggedin']) || !$_SESSION['loggedin'])) {
        header('Location: /admin');
        exit();
    }
} catch (Exception $e) {
    die($e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>888 BOX 文件</title>
    <link rel="shortcut icon" href="/static/favicon.svg">
    <link rel="apple-touch-icon" sizes="180x180" href="/static/apple-touch-icon.png">
    <link rel="manifest" href="/static/site.webmanifest">
    <meta name="theme-color" content="#ffb010">
    <script defer src="/static/js/pwa.js?v=3"></script>
    <link rel="stylesheet" href="static/css/video_ui.css?v=<?php echo time(); ?>"> <!-- 重用影片中心的 CSS 以保持風格一致 -->
    <link rel="stylesheet" href="static/css/seal-user-controls.css?v=<?php echo time(); ?>">

    <style>
        .file-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 68px;
            height: 68px;
            border-radius: 16px;
            margin-bottom: 20px;
            background: #e0f2fe;
            border: 1px solid #075985;
            color: #075985;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .file-icon svg, .file-icon i {
            width: 34px;
            height: 34px;
            stroke-width: 2.2px;
        }
        .upload-panel:hover .file-icon {
            transform: scale(1.06);
        }
    </style>
    <?php renderThemeStyles($pdo); ?>
    <link rel="stylesheet" href="/static/css/theme-888.css?v=3">
    <?php renderTurnstileScript($pdo, 'upload'); ?>
    <?php renderTurnstileJsHelper($pdo, 'upload'); ?>
    <?php renderCustomTrackingCode($pdo); ?>
</head>
<body>
    <?php renderSiteHeader('文件', [
        ['label' => '首頁', 'href' => '/', 'icon' => 'home'],
        ['label' => '管理後台', 'href' => '/admin/file.php', 'target' => '_blank', 'icon' => 'settings'],
    ], 'file'); ?>

    <main class="video-main">
        <div class="upload-panel" id="dropZone" role="button" tabindex="0" aria-label="拖曳或點擊選擇文件">
            <div id="uploadPrompt">
                <div class="file-icon"><i data-lucide="file-up"></i></div>
                <h2>拖曳檔案至此</h2>
                <p>支援 ZIP, PDF, Word, Excel, Visio, EPUB 等格式</p>
                <input type="file" id="fileInput" multiple style="display:none;">
            </div>
            
            <div id="queueArea" style="display:none; text-align: left;">
                <h3 style="margin-top:0; margin-bottom:20px; border-bottom:1px solid var(--border); padding-bottom:10px;">檔案上傳佇列</h3>
                <div id="fileList"></div>
                
                <?php renderTurnstileWidget($pdo, 'upload', 'upload', 'margin-top: 15px; display: flex; justify-content: center;'); ?>

                <div class="action-buttons" style="margin-top: 30px;">
                    <button id="cancelBtn" class="btn secondary">清空列表</button>
                    <button id="uploadBtn" class="btn primary">開始上傳</button>
                </div>
            </div>

            <section class="session-stats-panel">
                <div class="session-stats-header">
                    <h3>本機上傳統計</h3>
                    <span class="session-stats-note">僅限此裝置瀏覽器</span>
                </div>
                <div class="session-stats-grid">
                    <div class="session-stat-card">
                        <span class="session-stat-label">本批成功</span>
                        <strong id="fileSessionCount" class="session-stat-value">0 / 0</strong>
                    </div>
                    <div class="session-stat-card">
                        <span class="session-stat-label">今日上傳</span>
                        <strong id="fileDailyCount" class="session-stat-value">0</strong>
                    </div>
                    <div class="session-stat-card">
                        <span class="session-stat-label">累計上傳</span>
                        <strong id="fileTotalCount" class="session-stat-value">0</strong>
                    </div>
                </div>
            </section>
        </div>

        <div class="info-notify" style="margin-top: 20px;">
            <p>💡 您可以為上傳的每個檔案單獨設置存取密碼。</p>
        </div>

        <section id="fileHistorySection" class="history-panel" hidden>
            <div class="history-header">
                <h3>最近上傳</h3>
                <button type="button" id="clearFileHistoryBtn" class="history-clear-btn">清除紀錄</button>
            </div>
            <div id="fileHistoryEmpty" class="history-empty">目前還沒有最近上傳紀錄</div>
            <div id="fileHistoryList" class="history-list"></div>
        </section>
    </main>

    <footer style="margin-top: 40px; padding: 20px; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
        <?php if (($_ENV['DEMO_MODE'] ?? 'false') === 'true'): ?>
        <div class="notice error" style="padding: 10px; margin: 0 auto 20px auto; max-width: 800px; border-radius: 8px; border: 1px solid #991b1b; font-size: 0.95rem; font-weight: bold;">⚠️ 示範站點 - 所有檔案皆為公開可見且可能被刪除</div>
        <?php endif; ?>
        
        <div>
            <span>© <?php echo date('Y'); ?> 888 BOX</span> |
            <span>Created by <a href="https://david888.com" target="_blank" rel="noopener noreferrer" style="text-decoration: none; font-weight: bold;">DAVID888</a></span> | 
            <a href="javascript:void(0);" onclick="forceClearCache()" style="text-decoration: none;">清除快取並重整</a> | 
            <a href="/skill.php" target="_blank" rel="noopener noreferrer" style="text-decoration: none;">AI Agent Skills</a>
        </div>
        <div style="margin-top: 10px; font-size: 0.8rem; max-width: 800px; margin-left: auto; margin-right: auto; line-height: 1.5;">
            本站不保證內容、時效與穩定性。請嚴格遵守相關法律法規，尊重版權、著作權等權利；內容均由使用者自行上傳，本站對所有檔案合法性概不負責，亦不承擔任何法律責任。
        </div>
    </footer>

    <!-- 重用或修改影片上傳的 JS 邏輯 -->
    <script src="static/js/upload_history.js?v=<?php echo time(); ?>"></script>
    <script src="static/js/upload_stats.js?v=<?php echo time(); ?>"></script>
    <script src="static/js/seal-user-controls.js?v=<?php echo time(); ?>"></script>
    <script src="static/js/file_app.js?v=<?php echo time(); ?>"></script>
    <script src="/static/js/lucide.min.js"></script>
    <?php renderI18nAssets('upload-file'); ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.lucide) lucide.createIcons();
            const dropZone = document.getElementById('dropZone');
            const fileInput = document.getElementById('fileInput');
            dropZone?.addEventListener('keydown', (e) => {
                if ((e.key === 'Enter' || e.key === ' ') && e.target === dropZone) {
                    e.preventDefault();
                    fileInput?.click();
                }
            });
        });

        function forceClearCache() {
            if ('caches' in window) {
                caches.keys().then(function(names) {
                    for (let name of names) caches.delete(name);
                });
            }
            window.location.reload();
        }
    </script>
    <!-- Webtalk Chat Widget -->
    <script async src="https://webtalk.david888.com/webtalk-chat.js" data-webtalk-scope="origin"></script>
</body>
</html>

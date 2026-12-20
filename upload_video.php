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
    <title>888 BOX 影片</title>
    <link rel="shortcut icon" href="/static/favicon.svg">
    <link rel="apple-touch-icon" sizes="180x180" href="/static/apple-touch-icon.png">
    <link rel="manifest" href="/static/site.webmanifest">
    <meta name="theme-color" content="#ffb010">
    <script defer src="/static/js/pwa.js?v=3"></script>
    <link rel="stylesheet" href="static/css/video_ui.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="static/css/seal-user-controls.css?v=<?php echo time(); ?>">
    <?php renderThemeStyles($pdo); ?>
    <?php renderTurnstileScript($pdo, 'upload'); ?>
    <?php renderTurnstileJsHelper($pdo, 'upload'); ?>
    <link rel="stylesheet" href="/static/css/theme-888.css?v=3">
    <?php renderCustomTrackingCode($pdo); ?>
</head>
<body>
    <?php renderSiteHeader('影片', [
        ['label' => '清除快取並重整', 'href' => 'javascript:void(0);', 'onclick' => 'forceClearCache()', 'icon' => 'refresh-cw'],
        ['label' => '首頁', 'href' => '/', 'icon' => 'home'],
        ['label' => '管理後台', 'href' => '/admin/video.php', 'target' => '_blank', 'icon' => 'settings'],
    ], 'video'); ?>

    <main class="video-main">
        <div class="upload-panel" id="dropZone" role="button" tabindex="0" aria-label="拖曳或點擊選擇影片檔案">
            <div id="uploadPrompt">
                <div class="icon-upload"><i data-lucide="video"></i></div>
                <h2>拖曳多部影片檔案至此</h2>
                <p>或點擊選擇檔案 (支援 mp4, webm, mov, mkv)</p>
                <input type="file" id="videoInput" accept="video/*" multiple style="display:none;">
            </div>
            
            <div id="queueArea" style="display:none; text-align: left;">
                <h3 style="margin-top:0; margin-bottom:20px; border-bottom:1px solid var(--border); padding-bottom:10px;">影片上傳佇列 (依序上傳)</h3>
                
                <div class="metadata-form" style="margin-bottom: 25px; background: rgba(255,255,255,0.05); padding: 20px; border-radius: 12px; border: 1px solid var(--border);">
                    <div style="margin-bottom:15px;">
                        <label for="batchTitle" style="display:block; margin-bottom:5px; font-weight:bold;">統一影片標題 (留空則使用檔名)</label>
                        <input type="text" id="batchTitle" placeholder="例如：我的精彩影片" style="width:100%; padding:10px; border-radius:6px; border:1px solid var(--border); background:var(--surface-deep); color:var(--text-main);">
                    </div>
                    <div style="margin-bottom:15px;">
                        <label for="batchDesc" style="display:block; margin-bottom:5px; font-weight:bold;">統一影片描述</label>
                        <textarea id="batchDesc" rows="3" placeholder="請輸入影片描述..." style="width:100%; padding:10px; border-radius:6px; border:1px solid var(--border); background:var(--surface-deep); color:var(--text-main);"></textarea>
                    </div>
                    <div>
                        <label for="batchPass" style="display:block; margin-bottom:5px; font-weight:bold;">存取密碼 (選填)</label>
                        <input type="password" id="batchPass" placeholder="設定密碼後，Podcast RSS 將會排除此影片" style="width:100%; padding:10px; border-radius:6px; border:1px solid var(--border); background:var(--surface-deep); color:var(--text-main);" autocomplete="new-password">
                    </div>
                    <?php renderTurnstileWidget($pdo, 'upload', 'upload', 'margin-top: 15px; display: flex; justify-content: center;'); ?>
                </div>

                <div class="action-buttons action-buttons-top">
                    <button type="button" class="btn secondary" data-video-action="clear">清空列表</button>
                    <button type="button" class="btn primary" data-video-action="upload">開始依序上傳</button>
                </div>

                <div id="fileList"></div>

                <div class="action-buttons action-buttons-bottom">
                    <button type="button" class="btn secondary" data-video-action="clear">清空列表</button>
                    <button type="button" class="btn primary" data-video-action="upload">開始依序上傳</button>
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
                        <strong id="videoSessionCount" class="session-stat-value">0 / 0</strong>
                    </div>
                    <div class="session-stat-card">
                        <span class="session-stat-label">今日上傳</span>
                        <strong id="videoDailyCount" class="session-stat-value">0</strong>
                    </div>
                    <div class="session-stat-card">
                        <span class="session-stat-label">累計上傳</span>
                        <strong id="videoTotalCount" class="session-stat-value">0</strong>
                    </div>
                </div>
            </section>
        </div>

        <div class="rss-notify" style="margin-top: 20px;">
            <p>🚀 上傳的影片將會自動加入至 Podcast 訂閱中！</p>
            <a href="/storage/podcast.xml" target="_blank" class="rss-link">🎧 點此查看 Podcast RSS 連結 (XML)</a>
        </div>

        <section id="videoHistorySection" class="history-panel" hidden>
            <div class="history-header">
                <h3>最近上傳</h3>
                <button type="button" id="clearVideoHistoryBtn" class="history-clear-btn">清除紀錄</button>
            </div>
            <div id="videoHistoryEmpty" class="history-empty">目前還沒有最近上傳紀錄</div>
            <div id="videoHistoryList" class="history-list"></div>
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

    <script src="static/js/upload_history.js?v=<?php echo time(); ?>"></script>
    <script src="static/js/upload_stats.js?v=<?php echo time(); ?>"></script>
    <script src="static/js/seal-user-controls.js?v=<?php echo time(); ?>"></script>
    <script src="static/js/video_app.js?v=<?php echo time(); ?>"></script>
    <script src="/static/js/lucide.min.js"></script>
    <?php renderI18nAssets('upload-video'); ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.lucide) lucide.createIcons();
            const dropZone = document.getElementById('dropZone');
            const videoInput = document.getElementById('videoInput');
            dropZone?.addEventListener('keydown', (e) => {
                if ((e.key === 'Enter' || e.key === ' ') && e.target === dropZone) {
                    e.preventDefault();
                    videoInput?.click();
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

<?php
session_start();
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
if (!isset($_SESSION['loggedin']) || !$_SESSION['loggedin']) {
    header('Location: /admin/login.php');
    exit;
}

require_once '../config/database.php';
require_once '../config/security.php';
require_once '../config/seal.php';
require_once '../config/theme_helper.php';
require_once '../config/admin_ui.php';

require_once 'pagination.php';

$db = Database::getInstance();
$pdo = $db->getConnection();
$auth = verifyActiveAdminSession($pdo);
if (!$auth['ok']) {
    http_response_code($auth['status']);
    header('Location: /admin/login.php');
    exit;
}
$adminCsrfToken = ensureAdminCsrfToken();
$sealCsrfToken = ensureSealCsrfToken();
$config = Database::getConfig($pdo);
$activeSeals = getActiveSealMap($pdo);

// 分頁設定
$items_per_page = (int)($pdo->query("SELECT value FROM configs WHERE `key` = 'per_page'")->fetchColumn() ?: 20);
$countStmt = $pdo->query("SELECT COUNT(id) FROM images WHERE is_file = 1");
$total_rows = (int)($countStmt->fetchColumn() ?: 0);
$total_pages = max(1, ceil($total_rows / $items_per_page));
$current_page = min(max(1, (int)($_GET['page'] ?? 1)), $total_pages);
$offset = ($current_page - 1) * $items_per_page;

// 撈取當前分頁文件 (排除圖片、影片和音訊，即 is_file = 1)
$stmt = $pdo->prepare("SELECT * FROM images WHERE is_file = 1 ORDER BY id DESC LIMIT ? OFFSET ?");
$stmt->execute([$items_per_page, $offset]);
$files = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pagination_html = renderPagination($current_page, $total_pages);
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>文件管理後台 - 888 BOX</title>
    <link rel="shortcut icon" href="/static/favicon.svg">
    <link rel="stylesheet" href="/static/css/admin.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="/static/css/admin/seal-controls.css?v=<?php echo time(); ?>">
    <meta name="admin-csrf-token" content="<?= htmlspecialchars($adminCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="seal-csrf-token" content="<?= htmlspecialchars($sealCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <?php renderThemeStyles($pdo); ?>
    <style>
        body { background: radial-gradient(circle at top, rgba(122, 162, 247, 0.14), transparent 32%), linear-gradient(180deg, #1f2335 0%, #1a1b26 42%, #16161e 100%); color: #c0caf5; font-family: var(--font-ui); margin: 0; padding: 20px; }
        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; border-bottom: 1px solid #414868; padding-bottom: 20px; }
        .header h1 { margin: 0; font-size: 24px; color: #c0caf5; }
        .nav-links a { color: #7dcfff; text-decoration: none; margin-left: 15px; font-weight: bold; }
        .nav-links a:hover { text-decoration: underline; }
        .file-list { max-width: 1200px; margin: 0 auto; }
        .file-item { background: rgba(36, 40, 59, 0.94); border: 1px solid #414868; border-radius: 12px; padding: 20px; margin-bottom: 15px; display: flex; align-items: center; gap: 20px; transition: border-color 0.2s; }
        .file-item:hover { border-color: #7aa2f7; }
        .file-icon { font-size: 2rem; width: 60px; height: 60px; background: rgba(26, 27, 38, 0.72); display: flex; align-items: center; justify-content: center; border-radius: 12px; }
        .file-info { flex: 1; min-width: 0; }
        .file-info h3 { margin: 0 0 5px 0; font-size: 18px; color: #c0caf5; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .file-info p { margin: 0; font-size: 14px; color: #7f88b2; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; margin-left: 5px; }
        .badge-report { background: #f7768e; color: #1a1b26; }
        .badge-pass { background: #e0af68; color: #1a1b26; }
        .actions { display: flex; gap: 10px; }
        .btn { padding: 8px 16px; border-radius: 6px; border: none; cursor: pointer; font-weight: bold; transition: opacity 0.2s; }
        .btn:hover { opacity: 0.8; }
        .btn-view { background: #7aa2f7; color: #1a1b26; }
        .btn-seal { background: #bb9af7; color: #1a1b26; }
        .btn-delete { background: #f7768e; color: #1a1b26; }
        .empty-state { text-align: center; color: #7f88b2; padding: 100px; font-size: 1.2rem; }
    </style>
    <link rel="stylesheet" href="/static/css/theme-888.css?v=3">
    <?php renderCustomTrackingCode($pdo); ?>
</head>
<body>
    <?php renderAdminHeader('file', '文件管理', [
        ['label' => '上傳文件', 'href' => '/upload_file.php', 'variant' => 'primary'],
    ]); ?>

    <div class="admin-toolbar-row" style="max-width: 1200px;">
        <div class="admin-stats-badge">
            <i data-lucide="file-text"></i>
            <span>共 <?= number_format($total_rows) ?> 份文件 · 顯示第 <?= $total_rows > 0 ? ($offset + 1) : 0 ?> - <?= min($offset + $items_per_page, $total_rows) ?> 筆 · 第 <?= $current_page ?> / <?= $total_pages ?> 頁</span>
        </div>
    </div>

    <div class="file-list">
        <?php if (empty($files)): ?>
            <div class="empty-state">尚未上傳任何文件</div>
        <?php else: ?>
            <?php foreach ($files as $file): ?>
                <?php $activeSeal = $activeSeals[(int)$file['id']] ?? null; ?>
                <div class="file-item" id="file-<?= $file['id'] ?>">
                    <div class="file-icon"><i data-lucide="file-text" style="width: 28px; height: 28px;"></i></div>
                    <div class="file-info">
                        <h3>
                            <?= htmlspecialchars($file['title'] ?: basename($file['path'])) ?>
                            <?php if ($file['report_count'] > 0): ?>
                                <span class="badge badge-report">被檢舉 <?= $file['report_count'] ?> 次</span>
                            <?php endif; ?>
                            <?php if (!empty($file['password'])): ?>
                                <span class="badge badge-pass">密碼保護</span>
                            <?php endif; ?>
                            <?php if ($activeSeal): ?><span class="badge badge-seal">Seal</span><?php endif; ?>
                        </h3>
                        <p>
                            大小: <?= number_format($file['size'] / 1024 / 1024, 2) ?> MB | 
                            MIME: <?= htmlspecialchars($file['mime_type'] ?: '未知') ?> | 
                            時間: <?= htmlspecialchars((string)$file['created_at']) ?> |
                            瀏覽: <?= (int)$file['view_count'] ?> 次
                        </p>
                    </div>
                    <div class="actions">
                        <?php $fileShareUrl = htmlspecialchars(buildAssetShareUrl($file, $config), ENT_QUOTES, 'UTF-8'); ?>
                        <a href="<?= $fileShareUrl ?>" target="_blank" rel="noopener noreferrer" class="btn btn-view" style="text-decoration:none; display:inline-flex; align-items:center;">預覽/分享</a>
                        <button type="button" class="btn btn-seal" data-seal-id="<?= (int)$file['id'] ?>" data-seal-title="<?= htmlspecialchars($file['title'] ?: basename($file['path']), ENT_QUOTES, 'UTF-8') ?>">設定 Seal</button>
                        <button type="button" class="btn btn-delete" data-delete-id="<?= (int)$file['id'] ?>" data-delete-path="<?= htmlspecialchars((string)$file['path'], ENT_QUOTES, 'UTF-8') ?>">刪除</button>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="rightside">
        <a class="top-link" id="scroll-to-top" title="回到頂部">
            <i data-lucide="arrow-up" class="icon"></i>
        </a>
        <span id="current-total-pages" title="點擊跳轉頁碼"><?= $current_page ?>/<?= $total_pages ?></span>
    </div>
    <div id="pagination" class="pagination"><?= $pagination_html ?></div>

    <?php renderAdminFooter(); ?>
    <script src="/static/js/admin/seal-controls.js?v=<?php echo time(); ?>"></script>
    <script>
        const adminCsrfToken = document.querySelector('meta[name="admin-csrf-token"]')?.getAttribute('content') || '';

        document.querySelectorAll('[data-seal-id]').forEach((btn) => {
            btn.addEventListener('click', () => {
                window.SealControls.openStandalone(Number(btn.dataset.sealId), btn.dataset.sealTitle || '');
            });
        });

        document.querySelectorAll('[data-delete-id]').forEach((btn) => {
            btn.addEventListener('click', () => {
                deleteFile(Number(btn.dataset.deleteId), btn.dataset.deletePath || '');
            });
        });

        function deleteFile(id, path) {
            if (!confirm('確定要永久刪除此文件嗎？')) return;
            
            const formData = new FormData();
            formData.append('id', id);
            formData.append('path', path);
            if (adminCsrfToken) formData.append('csrf_token', adminCsrfToken);
            
            fetch('/api_delete_file.php', {
                method: 'POST',
                headers: adminCsrfToken ? { 'X-CSRF-Token': adminCsrfToken } : {},
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.result === 'success') {
                    const el = document.getElementById('file-' + id);
                    if (el) {
                        el.style.opacity = '0';
                        setTimeout(() => el.remove(), 300);
                    }
                } else {
                    window.UI?.showNotification('刪除失敗：' + data.message, 'error');
                }
            })
            .catch(() => window.UI?.showNotification('網路錯誤', 'error'));
        }
    </script>
    <script src="/static/js/admin/pagination.js?v=<?php echo time(); ?>"></script>
    <script src="/static/js/lucide.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (window.lucide) lucide.createIcons();
        });
    </script>
</body>
</html>

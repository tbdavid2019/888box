<?php
ob_start();
session_start();
error_reporting(0);
ini_set('display_errors', '0');

if (!isset($_SESSION['loggedin']) || !$_SESSION['loggedin']) {
    ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['result' => 'error', 'message' => '未登入，無權限'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once 'vendor/autoload.php';
require_once 'config/database.php';
require_once 'config/storage.php';
require_once 'config/security.php';

$db = Database::getInstance();
$pdo = $db->getConnection();
$auth = verifyActiveAdminSession($pdo);
if (!$auth['ok']) {
    ob_end_clean();
    http_response_code($auth['status']);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['result' => 'error', 'message' => $auth['message']], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = Database::getConfig($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyAdminCsrfToken()) {
        ob_end_clean();
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['result' => 'error', 'message' => 'CSRF 驗證失敗，請重新整理頁面後再試'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    
    if ($id <= 0) {
        ob_end_clean();
        echo json_encode(['result' => 'error', 'message' => '參數錯誤'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    
    try {
        // 取得記錄與 storage 類型
        $stmt = $pdo->prepare("SELECT id, path, storage FROM images WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Exception("找不到該影片記錄");
        }
        $storage = $row['storage'];
        $path = $row['path'];
        
        // 刪除實體檔案
        StorageHelper::delete($storage, $config, $path);
        
        // 嘗試刪除縮圖
        $thumbPath = preg_replace('/\.[^.]+$/', '_thumb.jpg', $path);
        try {
            StorageHelper::delete($storage, $config, $thumbPath);
        } catch(Exception $e) {
            // 縮圖可能不存在，忽略錯誤
        }
        
        // 從資料庫刪除
        $stmt = $pdo->prepare("DELETE FROM images WHERE id = ?");
        $stmt->execute([$id]);
        
        // 重建 RSS (撈取所有剩下的影片)
        require_once 'config/video_logic.php';
        rebuildVideoRSS($pdo, $config);
        
        ob_end_clean();
        echo json_encode(['result' => 'success', 'message' => '刪除成功'], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        ob_end_clean();
        echo json_encode(['result' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
} else {
    ob_end_clean();
    echo json_encode(['result' => 'error', 'message' => '只支援 POST 請求'], JSON_UNESCAPED_UNICODE);
}

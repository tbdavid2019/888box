<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['loggedin']) || !$_SESSION['loggedin']) {
    echo json_encode(['result' => 'error', 'message' => '未登入'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once 'config/database.php';
require_once 'config/storage.php';
require_once 'config/security.php';

try {
    $db = Database::getInstance();
    $pdo = $db->getConnection();
    $auth = verifyActiveAdminSession($pdo);
    if (!$auth['ok']) {
        http_response_code($auth['status']);
        echo json_encode(['result' => 'error', 'message' => $auth['message']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['result' => 'error', 'message' => '只支援 POST 請求'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!verifyAdminCsrfToken()) {
        http_response_code(403);
        echo json_encode(['result' => 'error', 'message' => 'CSRF 驗證失敗，請重新整理頁面後再試'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $config = Database::getConfig($pdo);
    $id = (int)($_POST['id'] ?? 0);

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['result' => 'error', 'message' => '缺少 ID'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stmt = $pdo->prepare("SELECT id, path, storage FROM images WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['result' => 'error', 'message' => '找不到該檔案記錄'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 1. Delete from storage
    StorageHelper::delete($row['storage'], $config, $row['path']);

    // 2. Delete from database
    $stmt = $pdo->prepare("DELETE FROM images WHERE id = ?");
    $stmt->execute([$id]);

    echo json_encode(['result' => 'success'], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    error_log('api_delete_file error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['result' => 'error', 'message' => '刪除失敗，請稍後再試'], JSON_UNESCAPED_UNICODE);
}

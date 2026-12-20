<?php
session_start();
require_once 'config/database.php';
require_once 'config/theme_helper.php';
require_once 'config/upload.php';
require_once 'config/seal.php';

const TEXT_PREVIEW_EXTENSIONS = ['txt', 'md', 'json', 'csv', 'log', 'yaml', 'yml'];
const TEXT_PREVIEW_MAX_BYTES = 2 * 1024 * 1024;
const EPUB_PREVIEW_MAX_BYTES = 25 * 1024 * 1024;


function outputInlinePdf($asset, $config) {
    $fileName = basename($asset['path'] ?: ($asset['title'] ?: 'document.pdf'));
    $fileSize = (int)($asset['size'] ?? 0);

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . addcslashes($fileName, '"\\') . '"');
    header('X-Content-Type-Options: nosniff');
    if ($fileSize > 0) {
        header('Content-Length: ' . $fileSize);
    }

    $storage = $asset['storage'] ?? 'local';
    if ($storage === 'local') {
        $localPath = __DIR__ . '/' . ltrim($asset['path'], '/');
        if (!is_file($localPath)) {
            http_response_code(404);
            exit('PDF 檔案不存在');
        }

        readfile($localPath);
        exit;
    }

    $url = resolveAssetOriginUrl($asset, $config);
    if (!$url) {
        http_response_code(404);
        exit('PDF 連結不存在');
    }

    if (function_exists('curl_init')) {
        $output = fopen('php://output', 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $output,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
        ]);
        $success = curl_exec($ch);
        $hasError = ($success === false);
        curl_close($ch);
        fclose($output);

        if ($hasError) {
            http_response_code(502);
            exit('PDF 預覽載入失敗');
        }

        exit;
    }

    $content = @file_get_contents($url);
    if ($content === false) {
        http_response_code(502);
        exit('PDF 預覽載入失敗');
    }

    echo $content;
    exit;
}

function outputInlineAsset($asset, $config, $inlineMode) {
    $fileName = basename($asset['path'] ?: ($asset['title'] ?: 'document'));
    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $fileSize = (int)($asset['size'] ?? 0);

    if ($inlineMode === 'text') {
        if (!in_array($extension, TEXT_PREVIEW_EXTENSIONS, true)) {
            http_response_code(415);
            exit('此檔案不支援文字預覽');
        }

        if ($fileSize > TEXT_PREVIEW_MAX_BYTES) {
            http_response_code(413);
            exit('文字檔超過預覽大小限制');
        }

        $contentType = 'text/plain; charset=UTF-8';
        $errorMessage = '文字預覽載入失敗';
    } elseif ($inlineMode === 'epub') {
        if ($extension !== 'epub') {
            http_response_code(415);
            exit('此檔案不支援 EPUB 預覽');
        }

        $contentType = 'application/epub+zip';
        $errorMessage = 'EPUB 預覽載入失敗';
    } else {
        http_response_code(400);
        exit('未知的預覽模式');
    }

    header('Content-Type: ' . $contentType);
    header('Content-Disposition: inline; filename="' . addcslashes($fileName, '"\\') . '"');
    header('X-Content-Type-Options: nosniff');
    if ($fileSize > 0) {
        header('Content-Length: ' . $fileSize);
    }

    $storage = $asset['storage'] ?? 'local';
    if ($storage === 'local') {
        $localPath = __DIR__ . '/' . ltrim($asset['path'], '/');
        if (!is_file($localPath)) {
            http_response_code(404);
            exit('預覽檔案不存在');
        }

        readfile($localPath);
        exit;
    }

    $url = resolveAssetOriginUrl($asset, $config);
    if (!$url) {
        http_response_code(404);
        exit('預覽連結不存在');
    }

    if (function_exists('curl_init')) {
        $output = fopen('php://output', 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $output,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
        ]);
        $success = curl_exec($ch);
        $hasError = ($success === false);
        curl_close($ch);
        fclose($output);

        if ($hasError) {
            http_response_code(502);
            exit($errorMessage);
        }

        exit;
    }

    $content = @file_get_contents($url);
    if ($content === false) {
        http_response_code(502);
        exit($errorMessage);
    }

    echo $content;
    exit;
}

$token = trim($_GET['token'] ?? '');
$id = trim($_GET['id'] ?? '');
$inlineMode = $_GET['inline'] ?? '';

if (empty($token)) {
    http_response_code(404);
    exit("缺少資源 Token");
}

// 嚴格檢驗 Token 格式（必須為 6~32 位元之 Hex 字串，杜絕 % 或 _ 萬用字元枚舉）
if (!preg_match('/^[a-fA-F0-9]{6,32}$/', $token)) {
    http_response_code(404);
    exit("資源不存在或 Token 格式無效");
}

try {
    $db = Database::getInstance();
    $pdo = $db->getConnection();
    $config = Database::getConfig($pdo);
    
    // 1. 撈取資源：優先用 share_token，支援完整 Token 與短 Token (如 /v/498dd84a)
    $stmt = $pdo->prepare("SELECT * FROM images WHERE share_token = ? OR share_token LIKE ? LIMIT 1");
    $stmt->execute([$token, $token . '%']);
    $asset = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$asset) {
        http_response_code(404);
        exit("找不到該資源");
    }

    cleanupExpiredSeals($pdo);
    $activeSeal = getActiveSealForAsset($pdo, (int)$asset['id']);
    $sealState = $activeSeal ? getSealState($activeSeal) : null;
    $sealLocked = $sealState === 'locked';
    $sealExhausted = $sealState === 'exhausted';

    // 內部統一用 id 作會話鍵（已知專屬）
    $id = $asset['id'];
    
    // 2. 處理密碼驗證
    $isAuthorized = empty($asset['password']);
    if (!$isAuthorized && isset($_SESSION['auth_asset_' . $id])) {
        $isAuthorized = true;
    }
    
    if (!$isAuthorized && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if (password_verify($_POST['password'], $asset['password'])) {
            $_SESSION['auth_asset_' . $id] = true;
            $isAuthorized = true;
        } else {
            $error = "密碼錯誤";
        }
    }

    if ($sealLocked || $sealExhausted) {
        $isAuthorized = false;
    }

    if (($sealLocked || $sealExhausted) && ($inlineMode !== '' || isset($_GET['pdf_inline']))) {
        http_response_code($sealExhausted ? 410 : 423);
        exit('此 Seal 尚未開放或已達使用上限');
    }
    
    // 3. 只接受瀏覽器首次標記後的 POST 計數請求。
    $isViewRecordingRequest = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_view']);
    if ($isViewRecordingRequest) {
        header('Content-Type: application/json; charset=utf-8');

        if (!$isAuthorized || isset($_GET['pdf_inline']) || $inlineMode !== '') {
            http_response_code(403);
            echo json_encode(['success' => false], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->prepare("UPDATE images SET view_count = view_count + 1 WHERE id = ?")->execute([$id]);
        echo json_encode([
            'success' => true,
            'view_count' => (int)$asset['view_count'] + 1,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($isAuthorized && $activeSeal && (isset($_GET['pdf_inline']) || $inlineMode !== '')) {
        $sealDecision = getSealAccessDecision($pdo, $asset);
        if (!$sealDecision['allowed']) {
            http_response_code((int)($sealDecision['code'] ?? 403));
            exit('此 Seal 尚未開放或已達使用上限');
        }
        scheduleEphemeralAssetDeletion($pdo, $asset, $sealDecision);
    }

    if ($isAuthorized && isset($_GET['pdf_inline'])) {
        outputInlinePdf($asset, $config);
    }

    if ($isAuthorized && $inlineMode !== '') {
        outputInlineAsset($asset, $config, $inlineMode);
    }
    
} catch (Exception $e) {
    error_log('View page error: ' . $e->getMessage());
    http_response_code(500);
    exit('載入資源發生錯誤，請稍後再試');
}

// 判定資源類型
$url = $activeSeal
    ? ($sealState === 'unlocked' ? buildSealedAssetDeliveryUrl($asset) : '')
    : getAssetPublicUrl($asset, $config);
$shareUrl = buildAssetShareUrl($asset, $config);
$shareUrl = $activeSeal ? buildSealUrl($activeSeal['seal_token'], $config) : $shareUrl;
$mime = $asset['mime_type'] ?: '';
$ext = strtolower(pathinfo($asset['path'] ?: $url, PATHINFO_EXTENSION));

$type = 'other';
if ($asset['is_audio'] == 1 || strpos($mime, 'audio/') !== false || in_array($ext, ['mp3', 'wav', 'aac', 'ogg', 'm4a', 'flac'])) {
    $type = 'audio';
} elseif ($asset['is_video'] == 1 || strpos($mime, 'video/') !== false || in_array($ext, ['mp4', 'webm', 'mov', 'mkv'])) {
    $type = 'video';
} elseif (strpos($mime, 'image/') !== false || in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'])) {
    $type = 'image';
} elseif ($ext === 'pdf') {
    $type = 'pdf';
} elseif ($ext === 'epub') {
    $type = 'epub';
} elseif (in_array($ext, TEXT_PREVIEW_EXTENSIONS, true)) {
    $type = 'text';
}
$shareUrlParts = parse_url($shareUrl);
$siteUrl = '';
if (!empty($shareUrlParts['scheme']) && !empty($shareUrlParts['host'])) {
    $siteUrl = $shareUrlParts['scheme'] . '://' . $shareUrlParts['host'];
    if (!empty($shareUrlParts['port'])) {
        $siteUrl .= ':' . $shareUrlParts['port'];
    }
}
$siteUrl = $siteUrl ?: 'https://' . ($_SERVER['HTTP_HOST'] ?? 'box.aiurl.tw');
$assetTitle = trim($asset['title'] ?: '資源檢視');
$metaDescription = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($asset['description'] ?? ''))));
if ($metaDescription === '') {
    $metaDescription = '公開分享資源「' . $assetTitle . '」，由 888 BOX 提供檔案預覽與下載。';
}
if (function_exists('mb_substr')) {
    $metaDescription = mb_substr($metaDescription, 0, 160);
} else {
    $metaDescription = substr($metaDescription, 0, 160);
}
$defaultOgImage = $siteUrl . '/static/og-image.png?v=30f0c30';
$ogImage = $defaultOgImage;
if ((!$activeSeal || $sealState === 'unlocked')
    && $type === 'image'
    && empty($asset['password'])
    && preg_match('/\.(jpe?g|png|gif|webp)$/i', $asset['path'] ?? '')) {
    $ogImage = $url;
}
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'WebPage',
    'name' => $assetTitle . ' - 888 BOX',
    'description' => $metaDescription,
    'url' => $shareUrl,
    'image' => $ogImage,
    'inLanguage' => 'zh-Hant',
    'isPartOf' => [
        '@type' => 'WebSite',
        'name' => '888 BOX',
        'url' => $siteUrl,
    ],
];
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= htmlspecialchars($assetTitle) ?> - 888 BOX</title>
    <meta name="description" content="<?= htmlspecialchars($metaDescription) ?>">
    <link rel="canonical" href="<?= htmlspecialchars($shareUrl) ?>">
    <link rel="icon" href="/static/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="/static/favicon-32x32.png">
    <link rel="shortcut icon" href="/static/favicon.svg">
    <link rel="apple-touch-icon" sizes="180x180" href="/static/apple-touch-icon.png">
    <link rel="manifest" href="/static/site.webmanifest">
    <meta property="og:type" content="article">
    <meta property="og:title" content="<?= htmlspecialchars($assetTitle . ' - 888 BOX') ?>">
    <meta property="og:description" content="<?= htmlspecialchars($metaDescription) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($shareUrl) ?>">
    <meta property="og:image" content="<?= htmlspecialchars($ogImage) ?>">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="<?= htmlspecialchars($assetTitle) ?>">
    <meta property="og:site_name" content="888 BOX">
    <meta property="og:locale" content="zh_TW">
    <meta property="og:locale:alternate" content="en_US">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= htmlspecialchars($assetTitle . ' - 888 BOX') ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($metaDescription) ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage) ?>">
    <meta name="twitter:image:alt" content="<?= htmlspecialchars($assetTitle) ?>">
    <script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <meta name="theme-color" content="#ffb010">
    <script defer src="/static/js/pwa.js?v=3"></script>
    <link rel="stylesheet" href="/static/css/portal.css">
    <?php renderThemeStyles($pdo); ?>
    <style>
        body {
            padding:
                max(32px, env(safe-area-inset-top))
                max(20px, env(safe-area-inset-right))
                max(56px, env(safe-area-inset-bottom))
                max(20px, env(safe-area-inset-left));
        }

        .view-container {
            --share-nav-clearance: 34px;
            --share-font-sm: 0.82rem;
            --share-font-md: 0.94rem;
            --share-font-lg: clamp(1.75rem, 3.4vw, 2.4rem);
            --share-surface: linear-gradient(145deg, rgba(255, 255, 255, 0.065), rgba(255, 255, 255, 0.025));
            --share-border: var(--border, rgba(255, 255, 255, 0.12));
            --share-shadow: rgba(4, 6, 14, 0.28);
            --share-nav-surface: rgba(14, 17, 28, 0.88);
            --share-nav-border: rgba(255, 255, 255, 0.16);
            --share-text-strong: var(--text-white, #fff);
            --share-text-muted: var(--text-secondary, rgba(255, 255, 255, 0.62));
            --share-action: var(--accent-cyan, #7dcfff);
            --share-action-ink: #10111a;
            --share-upload-action: var(--accent-blue, #4f86df);
            --share-action-soft: rgba(125, 207, 255, 0.1);
            --share-action-border: rgba(125, 207, 255, 0.25);
            --share-focus: rgba(125, 207, 255, 0.45);
            --share-subtle-surface: rgba(255, 255, 255, 0.045);
            --share-subtle-border: rgba(255, 255, 255, 0.08);
            --share-viewer-surface: #080a11;
            width: min(100%, 980px);
            margin: 88px auto 20px;
            padding: clamp(22px, 4vw, 48px);
            background: var(--share-surface);
            border: 1px solid var(--share-border);
            border-radius: 28px;
            box-shadow: 0 24px 70px var(--share-shadow);
            backdrop-filter: blur(20px);
        }

        .asset-header {
            display: grid;
            gap: 12px;
            padding-top: var(--share-nav-clearance);
            margin-bottom: 24px;
        }

        .asset-header-top {
            position: fixed;
            top: 0;
            left: 0;
            transform: none;
            width: 100%;
            box-sizing: border-box;
            z-index: 1000;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            padding: 12px clamp(18px, 4vw, 48px);
            background: var(--share-nav-surface);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border: 1px solid var(--share-nav-border);
            border-width: 0 0 1px;
            border-radius: 0;
            box-shadow: 0 10px 28px rgba(0, 0, 0, 0.3);
        }

        .asset-breadcrumb {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: var(--share-font-sm);
            font-weight: 600;
        }

        .header-actions {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            flex: 0 0 auto;
        }

        .language-switcher {
            display: inline-flex;
            align-items: center;
            gap: 2px;
            padding: 3px;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 10px;
        }

        .language-switcher button {
            min-width: 32px;
            min-height: 30px;
            padding: 5px 7px;
            color: var(--share-text-muted);
            background: transparent;
            border: 0;
            border-radius: 7px;
            cursor: pointer;
            font: inherit;
            font-size: 0.75rem;
            font-weight: 700;
            line-height: 1;
        }

        .language-switcher button:hover,
        .language-switcher button.is-active {
            color: #08111f !important;
            background: #7dcfff !important;
            border: 1px solid #f8fafc;
            box-shadow: 0 0 0 2px rgba(125, 207, 255, 0.26), 0 4px 12px rgba(0, 0, 0, 0.24);
        }

        .language-switcher button:focus-visible {
            outline: 2px solid var(--share-focus);
            outline-offset: 2px;
        }

        .breadcrumb-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: var(--share-action);
            text-decoration: none;
            padding: 5px 12px;
            background: var(--share-action-soft);
            border: 1px solid var(--share-action-border);
            border-radius: 999px;
            transition: all 0.2s ease;
        }

        .breadcrumb-link:hover {
            background: rgba(125, 207, 255, 0.22);
            border-color: rgba(125, 207, 255, 0.5);
            transform: translateY(-1px);
        }

        .breadcrumb-link svg {
            width: 14px;
            height: 14px;
        }

        .breadcrumb-sep {
            color: rgba(255, 255, 255, 0.3);
            font-size: 0.75rem;
        }

        .breadcrumb-tag {
            color: var(--share-text-muted);
            font-size: var(--share-font-sm);
        }

        .btn-header-upload {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 15px;
            font-size: var(--share-font-sm);
            font-weight: 700;
            color: #f8fafc !important;
            background: #080d16;
            border: 1px solid rgba(255, 255, 255, 0.3);
            border-radius: 999px;
            text-decoration: none;
            transition: all 0.2s ease;
            box-shadow: 0 5px 16px rgba(0, 0, 0, 0.32);
        }

        .btn-header-upload:hover {
            transform: translateY(-1px) scale(1.02);
            color: #ffffff !important;
            background: #111827;
            border-color: rgba(125, 207, 255, 0.7);
            box-shadow: 0 7px 20px rgba(0, 0, 0, 0.42);
        }

        .btn-header-upload svg {
            width: 14px;
            height: 14px;
        }

        /* 檔案上傳引導 CTA 橫幅 */
        .user-guide-cta {
            margin-top: 24px;
            padding: 18px 22px;
            background: linear-gradient(135deg, rgba(122, 162, 247, 0.1) 0%, rgba(187, 154, 247, 0.08) 100%);
            border: 1px solid rgba(122, 162, 247, 0.25);
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }

        .cta-left {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
            flex: 1;
        }

        .cta-icon-box {
            width: 44px;
            height: 44px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            background: rgba(122, 162, 247, 0.18);
            border: 1px solid rgba(122, 162, 247, 0.3);
            color: #7aa2f7;
            flex: 0 0 auto;
        }

        .cta-icon-box svg {
            width: 22px;
            height: 22px;
        }

        .cta-text-content strong {
            display: block;
            color: #fff;
            font-size: 0.92rem;
            margin-bottom: 3px;
        }

        .cta-text-content p {
            margin: 0;
            color: var(--text-secondary, rgba(255, 255, 255, 0.65));
            font-size: 0.78rem;
            line-height: 1.4;
        }

        .btn-cta-upload {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            font-size: 0.84rem;
            font-weight: 700;
            color: var(--share-text-strong);
            background: var(--share-upload-action);
            border-radius: 12px;
            text-decoration: none;
            transition: all 0.2s ease;
            white-space: nowrap;
            box-shadow: 0 4px 14px rgba(122, 162, 247, 0.25);
        }

        .btn-cta-upload:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 22px rgba(122, 162, 247, 0.4);
            filter: brightness(1.08);
        }

        .btn-cta-upload svg {
            width: 16px;
            height: 16px;
        }

        .portal-footer {
            margin-top: 30px;
            margin-bottom: 20px;
            text-align: center;
            color: var(--text-secondary, rgba(255, 255, 255, 0.5));
            font-size: 0.8rem;
            line-height: 1.6;
        }

        .portal-footer a {
            color: var(--accent-cyan, rgba(125, 207, 255, 0.85));
            text-decoration: none;
            font-weight: 600;
        }

        .portal-footer a:hover {
            text-decoration: underline;
            color: var(--share-action);
        }

        .asset-title {
            max-width: 760px;
            margin: 0;
            color: var(--share-text-strong);
            font-size: var(--share-font-lg);
            font-weight: 700;
            line-height: 1.2;
            letter-spacing: -0.025em;
            overflow-wrap: anywhere;
        }

        .asset-meta {
            display: flex;
            gap: 8px !important;
            align-items: center;
            flex-wrap: wrap;
            margin: 4px 0 0;
            padding: 0;
            border: 0;
            color: var(--share-text-muted) !important;
            font-size: var(--share-font-sm);
        }

        .meta-item {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 10px;
            color: inherit !important;
            background: var(--share-subtle-surface);
            border: 1px solid var(--share-subtle-border);
            border-radius: 8px;
        }

        .meta-item svg {
            width: 14px;
            height: 14px;
            color: var(--accent-blue, #7aa2f7);
        }

        .viewer-box {
            width: 100%;
            min-height: clamp(260px, 48vw, 520px);
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 10px;
            background: var(--share-viewer-surface);
            border: 1px solid var(--share-subtle-border);
            border-radius: 18px;
            overflow: hidden;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
        }

        /* 嵌入與分享代碼面板 */
        .embed-panel {
            margin-top: 20px;
            padding: 18px 20px;
            background: var(--share-subtle-surface);
            border: 1px solid var(--share-subtle-border);
            border-radius: 16px;
            backdrop-filter: blur(12px);
        }

        .embed-header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
        }

        .embed-title-text {
            margin: 0;
            font-size: 0.88rem;
            font-weight: 700;
            color: var(--text-primary, #c0caf5);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .embed-title-text svg {
            width: 16px;
            height: 16px;
            color: var(--share-action);
        }

        .embed-tabs {
            display: flex;
            gap: 6px;
            margin-bottom: 10px;
            overflow-x: auto;
            padding-bottom: 2px;
        }

        .embed-tab {
            padding: 5px 12px;
            font-size: 0.76rem;
            font-weight: 600;
            color: var(--text-secondary, rgba(255, 255, 255, 0.6));
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        .embed-tab:hover {
            background: rgba(255, 255, 255, 0.1);
            color: #fff;
        }

        .embed-tab.active {
            background: rgba(125, 207, 255, 0.15);
            border-color: rgba(125, 207, 255, 0.4);
            color: #7dcfff;
        }

        .embed-input-box {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .embed-input-box input {
            flex: 1;
            min-width: 0;
            padding: 9px 12px;
            font-size: 0.8rem;
            font-family: monospace;
            color: #c0caf5;
            background: rgba(10, 12, 20, 0.7);
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 9px;
            outline: none;
        }

        .embed-input-box input:focus {
            border-color: var(--accent-cyan, #7dcfff);
        }

        .btn-copy-embed {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 9px 15px;
            font-size: 0.78rem;
            font-weight: 700;
            color: var(--share-action-ink);
            background: var(--share-action);
            border: none;
            border-radius: 9px;
            cursor: pointer;
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        .btn-copy-embed,
        .btn-copy-embed * {
            color: var(--share-action-ink) !important;
        }

        .btn-copy-embed:hover {
            background: #9ece6a;
            transform: translateY(-1px);
        }

        .btn-copy-embed svg {
            width: 14px;
            height: 14px;
        }

        .viewer-box img {
            max-width: 100%;
            max-height: min(72vh, 720px);
            height: auto;
            display: block;
            object-fit: contain;
        }

        .viewer-box video {
            width: 100%;
            max-height: min(72vh, 720px);
        }

.viewer-box iframe, .viewer-box object, .viewer-box embed, #epub-viewer {
    width: 100%;
    height: 600px;
    border: none;
    display: block;
}

.text-preview {
    width: 100%;
    height: min(68vh, 640px);
    overflow: auto;
    padding: clamp(18px, 3vw, 30px);
    color: #c0caf5;
    background: #0d1019;
    border-radius: 12px;
    box-sizing: border-box;
}

.text-preview pre {
    margin: 0;
    color: inherit;
    font-family: '888box JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: clamp(0.8rem, 1.8vw, 0.94rem);
    line-height: 1.7;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.preview-message,
.epub-status {
    max-width: 460px;
    margin: 0;
    color: var(--text-secondary, rgba(255, 255, 255, 0.62));
    text-align: center;
    line-height: 1.7;
}

.epub-preview {
    position: relative;
    width: 100%;
    min-height: 600px;
    background: #fff;
}

.epub-status {
    position: absolute;
    inset: 50% auto auto 50%;
    z-index: 1;
    width: min(86%, 420px);
    padding: 12px 16px;
    color: #172554 !important;
    background: rgba(255, 255, 255, 0.92);
    border: 1px solid rgba(51, 65, 85, 0.16);
    border-radius: 10px;
    transform: translate(-50%, -50%);
}

.epub-preview.is-ready .epub-status {
    display: none;
}

        .password-gate {
            text-align: center;
            padding: 60px 20px;
        }

        .password-gate input {
            padding: 12px;
            border-radius: 8px;
            border: 1px solid #444;
            background: #222;
            color: #fff;
            width: 240px;
            margin-bottom: 20px;
        }

        .password-gate button {
            padding: 12px 30px;
            border-radius: 8px;
            border: none;
            background: #007aff;
            color: #fff;
            font-weight: bold;
            cursor: pointer;
        }

        .asset-description {
            margin-top: 20px;
            padding: 16px 18px;
            background: rgba(255, 255, 255, 0.035);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 12px;
        }

        .description-label {
            display: block;
            margin-bottom: 6px;
            color: var(--text-secondary, rgba(255, 255, 255, 0.58)) !important;
            font-size: 0.76rem;
            letter-spacing: 0.12em;
        }

        .description-copy {
            color: var(--text-primary, #c0caf5) !important;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .asset-primary-actions {
            display: grid;
            width: min(100%, 560px);
            margin-inline: auto;
        }

        .btn-download {
            width: 100%;
            min-height: 66px;
            display: inline-flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 12px 16px;
            color: var(--share-action-ink);
            background: var(--share-action);
            text-decoration: none;
            border-radius: 14px;
            font-weight: bold;
            box-shadow: 0 8px 18px rgba(125, 207, 255, 0.24);
            transition: transform 0.2s ease, filter 0.2s ease;
            animation: download-attention-nudge 460ms cubic-bezier(0.16, 1, 0.3, 1) 900ms 1 both;
        }

        .btn-download:hover {
            filter: brightness(1.08);
            transform: translateY(-2px);
        }

        @keyframes download-attention-nudge {
            0%, 100% { transform: translateX(0); }
            22% { transform: translateX(-5px); }
            45% { transform: translateX(4px); }
            66% { transform: translateX(-2px); }
            82% { transform: translateX(1px); }
        }

        @media (prefers-reduced-motion: reduce) {
            .btn-download {
                animation: none;
            }
        }

        .download-icon {
            width: 40px;
            height: 40px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            color: currentColor;
            background: rgba(16, 17, 26, 0.1);
            border-radius: 10px;
        }

        .download-copy {
            min-width: 0;
            display: grid;
            flex: 1;
            gap: 3px;
        }

        .download-copy strong {
            color: inherit !important;
            font-size: 1rem;
        }

        .download-copy small {
            color: rgba(16, 17, 26, 0.65) !important;
            font-size: 0.75rem;
            font-weight: 400;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .btn-download,
        .btn-download * {
            color: var(--share-action-ink) !important;
        }

        .btn-download .download-copy small {
            color: rgba(16, 17, 26, 0.68) !important;
        }

        .report-panel {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            width: fit-content;
            max-width: 100%;
            margin: 18px auto 0;
            padding: 7px 0;
            color: var(--share-text-muted);
        }

        .report-copy {
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .report-copy strong,
        .report-copy small {
            display: block;
            color: inherit !important;
        }

        .report-copy strong {
            margin-bottom: 3px;
            font-size: 0.78rem;
        }

        .report-copy small {
            color: var(--text-secondary, rgba(255, 255, 255, 0.56)) !important;
            font-size: 0.68rem;
            line-height: 1.4;
        }

        .report-icon {
            width: 34px;
            height: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            color: var(--share-text-muted) !important;
            background: rgba(255, 255, 255, 0.06);
            border-radius: 9px;
        }

        .btn-report {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex: 0 0 auto;
            padding: 9px 11px;
            color: var(--share-text-muted) !important;
            background: transparent;
            border: 1px solid rgba(255, 255, 255, 0.16);
            border-radius: 9px;
            cursor: pointer;
            font: inherit;
            font-size: 0.72rem;
            transition: background 0.2s ease, border-color 0.2s ease, transform 0.2s ease;
        }

        .btn-report:hover {
            color: var(--share-action) !important;
            background: rgba(125, 207, 255, 0.08);
            border-color: rgba(125, 207, 255, 0.48);
            transform: translateY(-1px);
        }

        .btn-report:focus-visible,
        .btn-download:focus-visible {
            outline: 3px solid var(--share-focus);
            outline-offset: 3px;
        }

        .btn-report:disabled {
            cursor: wait;
            opacity: 0.65;
            transform: none;
        }

        .report-toast {
            position: fixed;
            z-index: 20;
            left: 50%;
            bottom: 24px;
            width: min(calc(100% - 32px), 420px);
            padding: 13px 16px;
            color: var(--text-primary, #c0caf5) !important;
            background: rgba(22, 24, 36, 0.94);
            border: 1px solid var(--border, rgba(255, 255, 255, 0.16));
            border-radius: 12px;
            box-shadow: 0 16px 36px rgba(0, 0, 0, 0.28);
            opacity: 0;
            transform: translate(-50%, 12px);
            transition: opacity 0.2s ease, transform 0.2s ease;
        }

        .report-toast.is-visible {
            opacity: 1;
            transform: translate(-50%, 0);
        }

        .report-toast.is-error {
            border-color: rgba(255, 99, 99, 0.42);
        }

        #epub-viewer {
            width: 100%;
            height: 600px;
            background: #fff;
            color: #000;
        }

        @media (max-width: 680px) {
            body {
                padding:
                    max(12px, env(safe-area-inset-top))
                    max(12px, env(safe-area-inset-right))
                    max(40px, env(safe-area-inset-bottom))
                    max(12px, env(safe-area-inset-left));
            }

            .view-container {
                --share-nav-clearance: 54px;
                margin: 76px auto 8px;
                border-radius: 20px;
            }

            .asset-header-top {
                top: 0;
                width: 100%;
                flex-wrap: nowrap;
                padding: max(8px, env(safe-area-inset-top)) 10px 8px;
            }

            .header-actions {
                gap: 5px;
            }

            .language-switcher button {
                min-width: 30px;
                min-height: 30px;
                padding-inline: 5px;
            }

            .asset-breadcrumb {
                min-width: 0;
                white-space: nowrap;
            }

            .breadcrumb-link {
                min-height: 36px;
                padding: 5px 9px;
            }

            .breadcrumb-sep,
            .breadcrumb-tag,
            .btn-header-upload span {
                display: none;
            }

            .btn-header-upload {
                min-width: 36px;
                min-height: 36px;
                justify-content: center;
                padding: 8px 10px;
            }

            .asset-primary-actions {
                grid-template-columns: 1fr;
            }

            .report-panel {
                align-items: flex-start;
            }
        }
        
        /* Audio Preview Specific Styles */
        .audio-preview-container {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            width: 100%;
            padding: 40px;
            background: #111;
            border-radius: 12px;
        }
        .cd-disk {
            width: 180px;
            height: 180px;
            border-radius: 50%;
            background: radial-gradient(circle, #333 15%, #000 40%, #222 75%, #000 100%);
            border: 5px solid #222;
            box-shadow: 0 10px 25px rgba(0,0,0,0.5), inset 0 0 10px rgba(255,255,255,0.2);
            position: relative;
            margin-bottom: 30px;
            animation: spin 8s linear infinite;
            animation-play-state: paused;
            transition: transform 0.5s;
        }
        .cd-disk::before {
            content: '';
            position: absolute;
            top: 5%; left: 5%; right: 5%; bottom: 5%;
            border-radius: 50%;
            border: 2px dashed rgba(255,255,255,0.08);
        }
        .cd-disk::after {
            content: '';
            position: absolute;
            top: 20%; left: 20%; right: 20%; bottom: 20%;
            border-radius: 50%;
            border: 1px dashed rgba(255,255,255,0.05);
        }
        .cd-center {
            position: absolute;
            top: 50%; left: 50%;
            transform: translate(-50%, -50%);
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: #1a1b26;
            border: 4px solid var(--accent-blue, #7aa2f7);
            box-shadow: 0 0 5px rgba(0,0,0,0.5);
            z-index: 2;
        }
        @keyframes spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        #audioPlayer {
            width: 100%;
            max-width: 400px;
            border-radius: 30px;
        }
    </style>
    <link rel="stylesheet" href="/static/css/theme-888.css?v=3">
    <?php renderCustomTrackingCode($pdo); ?>
</head>
<body>
    <div class="asset-header-top">
        <nav class="asset-breadcrumb" aria-label="麵包屑導覽">
            <a href="/" class="breadcrumb-link" title="返回 888 BOX" data-i18n-aria="portalLabel">
                <i data-lucide="box"></i>
                <span data-i18n="portal">888 BOX</span>
            </a>
            <span class="breadcrumb-sep">/</span>
            <span class="breadcrumb-tag" data-i18n="publicResource">公開資源</span>
        </nav>
        <div class="header-actions">
            <div class="language-switcher" role="group" aria-label="Language" data-i18n-aria="languageLabel">
                <button type="button" data-language="zh-Hant" aria-pressed="true">繁</button>
                <button type="button" data-language="en" aria-pressed="false">EN</button>
            </div>
            <a href="/" class="btn-header-upload" title="前往免費上傳與託管檔案" aria-label="前往免費上傳與託管檔案" data-i18n-aria="uploadLabel">
                <i data-lucide="upload-cloud"></i>
                <span data-i18n="uploadLabel">我也要上傳檔案</span>
            </a>
        </div>
    </div>
    <div class="view-container">
        <?php if ($sealLocked): ?>
            <div class="password-gate seal-gate">
                <div style="margin-bottom: 20px; display: flex; justify-content: center;"><i data-lucide="hourglass" style="width: 52px; height: 52px; color: #7aa2f7;"></i></div>
                <h2 style="margin-bottom: 12px;">此 Seal 尚未解鎖</h2>
                <p>預計解鎖時間：<?= htmlspecialchars(date('Y-m-d H:i:s', (int)$activeSeal['unlock_at'])) ?></p>
                <p id="seal-countdown" data-unlock-at="<?= (int)$activeSeal['unlock_at'] ?>">正在計算剩餘時間…</p>
            </div>
        <?php elseif ($sealExhausted): ?>
            <div class="password-gate seal-gate">
                <div style="margin-bottom: 20px; display: flex; justify-content: center;"><i data-lucide="flame" class="seal-burned-icon" style="width: 52px; height: 52px;"></i></div>
                <h2 style="margin-bottom: 12px;">此 Seal 已達瀏覽上限</h2>
                <p>內容已停止提供。</p>
            </div>
        <?php elseif (!$isAuthorized): ?>
            <div class="password-gate">
                <div style="margin-bottom: 20px; display: flex; justify-content: center;"><i data-lucide="lock" style="width: 52px; height: 52px; color: #7aa2f7;"></i></div>
                <h2 style="margin-bottom: 20px;" data-i18n="passwordProtected">此資源受密碼保護</h2>
                <form method="POST">
                    <input type="password" name="password" data-i18n-placeholder="passwordPlaceholder" placeholder="請輸入存取密碼" required autofocus>
                    <?php if (isset($error)): ?>
                        <p class="status-error" style="padding: 8px 12px; border-radius: 8px; border: 1px solid #991b1b; margin-bottom: 15px; display: inline-block;" data-i18n="passwordError"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?><br>
                    <button type="submit" data-i18n="verifyAndEnter">驗證並進入</button>
                </form>
            </div>
        <?php else: ?>
            <?php 
            $customTitle = trim($asset['title'] ?? '');
            $hasTitle = ($customTitle !== '');
            ?>
            <div class="asset-header">
                <?php if ($hasTitle): ?>
                    <h1 class="asset-title"><?= htmlspecialchars($customTitle) ?></h1>
                <?php endif; ?>
                <div class="asset-primary-actions">
                    <a href="<?= htmlspecialchars($url) ?>" download="<?= htmlspecialchars(basename($asset['path'])) ?>" class="btn-download">
                        <span class="download-icon"><i data-lucide="download"></i></span>
                        <span class="download-copy">
                            <strong data-i18n="download">立即下載</strong>
                            <small><?= htmlspecialchars(basename($asset['path'])) ?></small>
                        </span>
                        <i data-lucide="arrow-up-right"></i>
                    </a>
                </div>
                <div class="asset-meta">
                    <span class="meta-item"><i data-lucide="clock"></i><span data-i18n="time">時間</span> <?= $asset['created_at'] ?></span>
                    <?php if ($type === 'image'): ?>
                        <span class="meta-item" id="meta-dimensions" style="display: none;"><i data-lucide="maximize-2"></i><span data-i18n="dimensions">尺寸</span> <span id="image-dimensions"></span></span>
                    <?php endif; ?>
                    <span class="meta-item"><i data-lucide="hard-drive"></i><span data-i18n="size">大小</span> <?= number_format($asset['size'] / 1024 / 1024, 2) ?> MB</span>
                    <span class="meta-item"><i data-lucide="eye"></i><span data-i18n="views">瀏覽</span> <span id="view-count"><?= $asset['view_count'] ?></span> <span data-i18n="times">次</span></span>
                </div>
            </div>

            <div class="viewer-box">
                <?php if ($type === 'image'): ?>
                    <img src="<?= htmlspecialchars($url) ?>" alt="<?= htmlspecialchars($customTitle ?: basename($asset['path']), ENT_QUOTES, 'UTF-8') ?>">
                <?php elseif ($type === 'video'): ?>
                    <video src="<?= htmlspecialchars($url) ?>" controls preload="metadata"></video>
                <?php elseif ($type === 'audio'): ?>
                    <div class="audio-preview-container">
                        <div class="cd-disk" id="cdDisk">
                            <div class="cd-center"></div>
                        </div>
                        <audio id="audioPlayer" src="<?= htmlspecialchars($url) ?>" controls preload="metadata"></audio>
                    </div>
                    <script>
                        document.addEventListener('DOMContentLoaded', () => {
                            const audio = document.getElementById('audioPlayer');
                            const cd = document.getElementById('cdDisk');
                            if (audio && cd) {
                                audio.addEventListener('play', () => {
                                    cd.style.animationPlayState = 'running';
                                });
                                audio.addEventListener('pause', () => {
                                    cd.style.animationPlayState = 'paused';
                                });
                                audio.addEventListener('ended', () => {
                                    cd.style.animationPlayState = 'paused';
                                });
                            }
                        });
                    </script>
                <?php elseif ($type === 'pdf'): ?>
                    <embed src="/view.php?token=<?= urlencode((string)($asset['share_token'] ?? '')) ?>&pdf_inline=1" type="application/pdf" width="100%" height="600px" title="<?= htmlspecialchars($customTitle ?: basename($asset['path']), ENT_QUOTES, 'UTF-8') ?>">
                <?php elseif ($type === 'text'): ?>
                    <div class="text-preview" role="region" aria-label="文字檔預覽">
                        <?php if ((int)$asset['size'] > TEXT_PREVIEW_MAX_BYTES): ?>
                        <p class="preview-message" data-i18n="textTooLarge">此文字檔超過 2 MB 預覽限制，請使用下方下載按鈕取得完整內容。</p>
                        <?php else: ?>
                            <pre id="text-viewer" tabindex="0" aria-live="polite" data-i18n="loadingText">正在載入文字內容…</pre>
                            <script>
                                (async () => {
                                    const viewer = document.getElementById('text-viewer');
                                    if (!viewer) return;

                                    try {
                                        const response = await fetch(<?= json_encode('/view.php?token=' . urlencode((string)($asset['share_token'] ?? '')) . '&inline=text') ?>, {
                                            credentials: 'same-origin'
                                        });
                                        if (!response.ok) throw new Error('Text preview request failed');
                                        const text = await response.text();
                                        viewer.textContent = text;
                                    } catch (error) {
                                        console.error('文字預覽載入失敗', error);
                                        viewer.textContent = window.shareText ? window.shareText('textPreviewFailed') : '文字預覽載入失敗，請使用下方下載按鈕。';
                                    }
                                })();
                            </script>
                        <?php endif; ?>
                    </div>
                <?php elseif ($type === 'epub'): ?>
                    <div class="epub-preview" id="epub-preview">
                        <?php if ((int)$asset['size'] > EPUB_PREVIEW_MAX_BYTES): ?>
                            <p class="epub-status" id="epub-status" role="status" data-i18n="largeEpub">此 EPUB 含有大型媒體，瀏覽器預覽可能無法順利開啟。請使用「立即下載」以閱讀完整內容。</p>
                        <?php else: ?>
                            <div class="epub-status" id="epub-status" role="status" data-i18n="loadingEpub">正在載入 EPUB 閱讀器…</div>
                            <div id="epub-viewer"></div>
                        <?php endif; ?>
                    </div>
                    <?php if ((int)$asset['size'] <= EPUB_PREVIEW_MAX_BYTES): ?>
                        <script src="https://cdn.jsdelivr.net/npm/epubjs@0.3.88/dist/epub.min.js"></script>
                        <script>
                            (() => {
                                const preview = document.getElementById('epub-preview');
                                const status = document.getElementById('epub-status');
                                const showFailure = () => {
                                    if (status) status.textContent = window.shareText ? window.shareText('epubFailed') : 'EPUB 預覽載入失敗，請使用「立即下載」。';
                                };

                                if (typeof ePub !== 'function') {
                                    showFailure();
                                    return;
                                }

                                try {
                                    const book = ePub(<?= json_encode('/view.php?token=' . urlencode((string)($asset['share_token'] ?? '')) . '&inline=epub') ?>);
                                    const rendition = book.renderTo('epub-viewer', {
                                        width: '100%',
                                        height: '600px',
                                        flow: 'scrolled',
                                        manager: 'default'
                                    });
                                    book.ready
                                        .then(() => rendition.display())
                                        .then(() => preview && preview.classList.add('is-ready'))
                                        .catch(showFailure);
                                } catch (error) {
                                    console.error('EPUB 預覽載入失敗', error);
                                    showFailure();
                                }
                            })();
                        </script>
                    <?php endif; ?>
                <?php else: ?>
                    <div style="text-align: center;">
                        <p class="preview-message" data-i18n="previewUnsupported">此類型檔案暫不支援直接預覽</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- 嵌入與外鏈代碼面板 -->
            <div class="embed-panel">
                <div class="embed-header-row">
                    <h3 class="embed-title-text"><i data-lucide="code-2"></i> <span data-i18n="embedTitle">嵌入與外鏈代碼</span></h3>
                </div>
                <div class="embed-tabs">
                    <button type="button" class="embed-tab active" data-type="share" onclick="selectEmbedType('share', this)" data-i18n="shareUrl">分享頁網址</button>
                    <button type="button" class="embed-tab" data-type="url" onclick="selectEmbedType('url', this)" data-i18n="directUrl">直連網址</button>
                    <button type="button" class="embed-tab" data-type="markdown" onclick="selectEmbedType('markdown', this)">Markdown</button>
                    <button type="button" class="embed-tab" data-type="html" onclick="selectEmbedType('html', this)">HTML</button>
                    <button type="button" class="embed-tab" data-type="bbcode" onclick="selectEmbedType('bbcode', this)">BBCode</button>
                </div>
                <div class="embed-input-box">
                    <input type="text" id="embedCodeInput" readonly value="<?= htmlspecialchars($shareUrl) ?>">
                    <button type="button" class="btn-copy-embed" id="btnCopyEmbed" onclick="copyEmbedCode(this)">
                        <i data-lucide="copy"></i>
                        <span data-i18n="copy">複製</span>
                    </button>
                </div>
            </div>

            <?php if (!empty($asset['description'])): ?>
                <div class="asset-description">
                    <span class="description-label" data-i18n="description">資源說明</span>
                    <p class="description-copy"><?= nl2br(htmlspecialchars($asset['description'])) ?></p>
                </div>
            <?php endif; ?>

            <!-- 引導使用者上傳與託管的 CTA 橫幅 -->
            <div class="user-guide-cta">
                <div class="cta-left">
                    <div class="cta-icon-box">
                        <i data-lucide="sparkles"></i>
                    </div>
                    <div class="cta-text-content">
                        <strong data-i18n="ctaTitle">想要託管或分享你的圖片、影片與文件？</strong>
                        <p data-i18n="ctaText">888 BOX 提供免費、高效、安全的檔案中心，任何人皆可免登入直接上傳！</p>
                    </div>
                </div>
                <a href="/" class="btn-cta-upload">
                    <i data-lucide="plus-circle"></i>
                    <span data-i18n="goUpload">前往免費上傳</span>
                </a>
            </div>

            <div class="report-panel report-panel-footer">
                <div class="report-copy">
                    <span class="report-icon"><i data-lucide="flag"></i></span>
                    <span>
                        <strong data-i18n="reportTitle">內容有問題？</strong>
                        <small data-i18n="reportDescription">發現不當內容，請通知管理員</small>
                    </span>
                </div>
                <button type="button" class="btn-report" onclick="reportAsset(<?= $id ?>, this)">
                    <span data-i18n="report">舉報</span> <i data-lucide="chevron-right"></i>
                </button>
            </div>
        <?php endif; ?>
    </div>

    <footer class="portal-footer">
        &copy; <?= date('Y') ?> 888 BOX. All rights reserved. <br>
        Created by <a href="https://david888.com" target="_blank">DAVID888</a> | 
        <a href="/skill.php" target="_blank" style="display: inline-flex; align-items: center; gap: 4px;"><i data-lucide="bot" style="width: 15px; height: 15px;"></i> AI Agent Skills</a>
    </footer>

    <script src="/static/js/lucide.min.js"></script>
    <script>
        const sealCountdown = document.getElementById('seal-countdown');
        if (sealCountdown) {
            const unlockAt = Number(sealCountdown.dataset.unlockAt) * 1000;
            const updateSealCountdown = () => {
                const remaining = Math.max(0, unlockAt - Date.now());
                const totalSeconds = Math.ceil(remaining / 1000);
                const days = Math.floor(totalSeconds / 86400);
                const hours = Math.floor((totalSeconds % 86400) / 3600);
                const minutes = Math.floor((totalSeconds % 3600) / 60);
                const seconds = totalSeconds % 60;
                sealCountdown.textContent = `${days} 天 ${hours} 小時 ${minutes} 分 ${seconds} 秒`;
                if (remaining <= 0) window.location.reload();
            };
            updateSealCountdown();
            window.setInterval(updateSealCountdown, 1000);
        }
        <?php
        $embedLabel = $customTitle ?: ($type === 'image' ? 'image' : basename($asset['path']));
        $escapedEmbedLabel = htmlspecialchars($customTitle ?: 'image', ENT_QUOTES, 'UTF-8');
        $escapedEmbedUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        if ($type === 'image') {
            $embedMarkdown = '![' . $embedLabel . '](' . $url . ')';
            $embedHtml = '<img src="' . $url . '" alt="' . $escapedEmbedLabel . '">';
            $embedBbcode = '[img]' . $url . '[/img]';
        } elseif ($type === 'video') {
            $embedMarkdown = '[' . $embedLabel . '](' . $url . ')';
            $embedHtml = '<video src="' . $escapedEmbedUrl . '" controls preload="metadata"></video>';
            $embedBbcode = '[url=' . $url . ']' . $embedLabel . '[/url]';
        } elseif ($type === 'audio') {
            $embedMarkdown = '[' . $embedLabel . '](' . $url . ')';
            $embedHtml = '<audio src="' . $escapedEmbedUrl . '" controls preload="metadata"></audio>';
            $embedBbcode = '[url=' . $url . ']' . $embedLabel . '[/url]';
        } else {
            $embedMarkdown = '[' . $embedLabel . '](' . $url . ')';
            $embedHtml = '<a href="' . $escapedEmbedUrl . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($embedLabel, ENT_QUOTES, 'UTF-8') . '</a>';
            $embedBbcode = '[url=' . $url . ']' . $embedLabel . '[/url]';
        }
        ?>
        const embedTemplates = {
            share: <?= json_encode($shareUrl) ?>,
            url: <?= json_encode($url) ?>,
            markdown: <?= json_encode($embedMarkdown) ?>,
            html: <?= json_encode($embedHtml) ?>,
            bbcode: <?= json_encode($embedBbcode) ?>
        };
        const shareTranslations = {
            'zh-Hant': {
                portal: '888 BOX', publicResource: '公開資源', languageLabel: '語言', portalLabel: '返回 888 BOX', uploadLabel: '我也要上傳檔案', download: '立即下載', time: '時間', dimensions: '尺寸', size: '大小', views: '瀏覽', times: '次',
                passwordProtected: '此資源受密碼保護', passwordPlaceholder: '請輸入存取密碼', verifyAndEnter: '驗證並進入', passwordError: '密碼錯誤',
                textTooLarge: '此文字檔超過 2 MB 預覽限制，請使用下方下載按鈕取得完整內容。', loadingText: '正在載入文字內容…',
                largeEpub: '此 EPUB 含有大型媒體，瀏覽器預覽可能無法順利開啟。請使用「立即下載」以閱讀完整內容。', loadingEpub: '正在載入 EPUB 閱讀器…',
                epubFailed: 'EPUB 預覽載入失敗，請使用「立即下載」。', textPreviewFailed: '文字預覽載入失敗，請使用下方下載按鈕。', previewUnsupported: '此類型檔案暫不支援直接預覽',
                embedTitle: '嵌入與外鏈代碼', shareUrl: '分享頁網址', directUrl: '直連網址', copy: '複製', copied: '已複製嵌入代碼！', copyFailed: '複製失敗，請手動複製',
                description: '資源說明', ctaTitle: '想要託管或分享你的圖片、影片與文件？', ctaText: '888 BOX 提供免費、高效、安全的檔案中心，任何人皆可免登入直接上傳！', goUpload: '前往免費上傳',
                reportTitle: '內容有問題？', reportDescription: '發現不當內容，請通知管理員', report: '舉報', reportConfirm: '確定要舉報此資源嗎？管理員將會收到通知。', reporting: '送出中…',
                reportReceived: '已收到您的舉報，感謝您的回饋。', reportFailed: '舉報失敗：', networkError: '網路錯誤，請稍後再試', uploadAria: '前往免費上傳與託管檔案'
            },
            en: {
                portal: '888 BOX', publicResource: 'Public Resource', languageLabel: 'Language', portalLabel: 'Return to 888 BOX', uploadLabel: 'Upload files', download: 'Download', time: 'Time', dimensions: 'Dimensions', size: 'Size', views: 'Views', times: '',
                passwordProtected: 'This resource is password protected', passwordPlaceholder: 'Enter access password', verifyAndEnter: 'Verify and enter', passwordError: 'Incorrect password',
                textTooLarge: 'This text file exceeds the 2 MB preview limit. Use the download button below to get the complete file.', loadingText: 'Loading text…',
                largeEpub: 'This EPUB contains large media and may not preview reliably in a browser. Use “Download” to read the complete file.', loadingEpub: 'Loading EPUB reader…',
                epubFailed: 'EPUB preview failed. Use “Download” instead.', textPreviewFailed: 'Text preview failed. Use the download button below.', previewUnsupported: 'Direct preview is not supported for this file type',
                embedTitle: 'Embed & external link code', shareUrl: 'Share page URL', directUrl: 'Direct URL', copy: 'Copy', copied: 'Embed code copied!', copyFailed: 'Copy failed. Please copy it manually.',
                description: 'Description', ctaTitle: 'Want to host or share your images, videos, and files?', ctaText: '888 BOX provides a free, fast, and secure file center. Anyone can upload without signing in.', goUpload: 'Upload for free',
                reportTitle: 'Something wrong?', reportDescription: 'Found inappropriate content? Notify an administrator.', report: 'Report', reportConfirm: 'Report this resource? An administrator will be notified.', reporting: 'Sending…',
                reportReceived: 'Your report was received. Thank you for your feedback.', reportFailed: 'Report failed: ', networkError: 'Network error. Please try again later.', uploadAria: 'Go to free file hosting and upload'
            }
        };
        const shareLanguageStorageKey = '888box:share-language:v1';
        let shareLanguage = 'zh-Hant';
        try {
            const storedLanguage = localStorage.getItem(shareLanguageStorageKey);
            if (storedLanguage === 'en' || storedLanguage === 'zh-Hant') {
                shareLanguage = storedLanguage;
            } else if (Array.from(navigator.languages || [navigator.language]).some(language => /^zh/i.test(language))) {
                shareLanguage = 'zh-Hant';
            } else {
                shareLanguage = 'en';
            }
        } catch (error) {
            shareLanguage = /^zh/i.test(navigator.language || '') ? 'zh-Hant' : 'en';
        }

        function shareText(key) {
            return shareTranslations[shareLanguage][key] || shareTranslations['zh-Hant'][key] || '';
        }

        function applyShareLanguage(language) {
            if (!shareTranslations[language]) return;
            shareLanguage = language;
            document.documentElement.lang = language;
            document.querySelectorAll('[data-i18n]').forEach(element => {
                element.textContent = shareText(element.dataset.i18n);
            });
            document.querySelectorAll('[data-i18n-placeholder]').forEach(element => {
                element.placeholder = shareText(element.dataset.i18nPlaceholder);
            });
            document.querySelectorAll('[data-i18n-aria]').forEach(element => {
                element.setAttribute('aria-label', shareText(element.dataset.i18nAria));
            });
            document.querySelectorAll('[data-language]').forEach(button => {
                const isActive = button.dataset.language === language;
                button.classList.toggle('is-active', isActive);
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
            try {
                localStorage.setItem(shareLanguageStorageKey, language);
            } catch (error) {
                console.warn('無法儲存語言偏好', error);
            }
            window.dispatchEvent(new CustomEvent('boxlanguagechange', { detail: { language } }));
            window.BOX_PWA?.applyLanguage(language);
        }
        window.shareText = shareText;
        const viewMarkerKey = '888box:view-counted:v1:' + <?= json_encode((string)$asset['share_token']) ?>;
        const viewRecordUrl = <?= json_encode('/view.php?token=' . urlencode((string)$asset['share_token'])) ?>;

        function recordFirstDeviceView() {
            if (!document.getElementById('view-count')) return;

            try {
                if (localStorage.getItem(viewMarkerKey)) return;
                localStorage.setItem(viewMarkerKey, '1');
            } catch (error) {
                console.warn('無法儲存裝置瀏覽記號', error);
                return;
            }

            fetch(viewRecordUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'record_view=1'
            })
            .then(response => response.ok ? response.json() : Promise.reject(new Error('View count request failed')))
            .then(data => {
                const viewCount = document.getElementById('view-count');
                if (data.success && viewCount) viewCount.textContent = data.view_count;
            })
            .catch(error => {
                console.warn('瀏覽次數記錄失敗', error);
                try {
                    localStorage.removeItem(viewMarkerKey);
                } catch (storageError) {
                    console.warn('無法移除裝置瀏覽記號', storageError);
                }
            });
        }

        function selectEmbedType(type, btn) {
            document.querySelectorAll('.embed-tab').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            const input = document.getElementById('embedCodeInput');
            if (input && embedTemplates[type]) {
                input.value = embedTemplates[type];
            }
        }

        function copyEmbedCode(btn) {
            const input = document.getElementById('embedCodeInput');
            if (!input) return;
            input.select();
            navigator.clipboard.writeText(input.value).then(() => {
                showReportToast(shareText('copied'));
                const span = btn.querySelector('span');
                if (span) {
                    const originalText = span.textContent;
                    span.textContent = shareLanguage === 'en' ? 'Copied!' : '已複製!';
                    setTimeout(() => span.textContent = originalText, 2000);
                }
            }).catch(() => {
                showReportToast(shareText('copyFailed'), true);
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (window.lucide) lucide.createIcons();
            document.querySelectorAll('[data-language]').forEach(button => {
                button.addEventListener('click', () => applyShareLanguage(button.dataset.language));
            });
            applyShareLanguage(shareLanguage);
            recordFirstDeviceView();

            const img = document.querySelector('.viewer-box img');
            if (img) {
                const updateDimensions = () => {
                    if (img.naturalWidth && img.naturalHeight) {
                        const metaDim = document.getElementById('meta-dimensions');
                        const dimSpan = document.getElementById('image-dimensions');
                        if (metaDim && dimSpan) {
                            dimSpan.textContent = `${img.naturalWidth} × ${img.naturalHeight} px`;
                            metaDim.style.display = 'inline-flex';
                        }
                    }
                };
                if (img.complete) {
                    updateDimensions();
                } else {
                    img.addEventListener('load', updateDimensions);
                }
            }
        });

        function showReportToast(message, isError = false) {
            const toast = document.createElement('div');
            toast.className = 'report-toast' + (isError ? ' is-error' : ' is-success');
            toast.setAttribute('role', 'status');
            toast.textContent = message;
            document.body.appendChild(toast);

            requestAnimationFrame(() => toast.classList.add('is-visible'));
            setTimeout(() => {
                toast.classList.remove('is-visible');
                setTimeout(() => toast.remove(), 220);
            }, 3600);
        }

        function reportAsset(id, button) {
            if (!confirm(shareText('reportConfirm'))) return;

            const originalContent = button.innerHTML;
            button.disabled = true;
            button.textContent = shareText('reporting');

            fetch('/api_report.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'id=' + id
            })
            .then(res => res.json().then(data => ({ ok: res.ok, data })))
            .then(data => {
                if (data.ok && data.data.result === 'success') {
                    showReportToast(data.data.message || shareText('reportReceived'));
                } else {
                    showReportToast(shareText('reportFailed') + (data.data.message || (shareLanguage === 'en' ? 'Please try again later.' : '請稍後再試')), true);
                }
            })
            .catch(() => showReportToast(shareText('networkError'), true))
            .finally(() => {
                button.disabled = false;
                button.innerHTML = originalContent;
                if (window.lucide) lucide.createIcons();
            });
        }
    </script>
    <!-- Webtalk Chat Widget -->
    <script async src="https://webtalk.david888.com/webtalk-chat.js" data-webtalk-scope="origin"></script>
</body>
</html>

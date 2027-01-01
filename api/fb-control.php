<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require_login();
verify_csrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../facebook-watcher.php');
    exit;
}

$rootDir = dirname(__DIR__);
$connectorDir = $rootDir . DIRECTORY_SEPARATOR . 'facebook-connector';
$envFile = $connectorDir . DIRECTORY_SEPARATOR . '.env';
$envExample = $connectorDir . DIRECTORY_SEPARATOR . '.env.example';

$action = (string)($_POST['action'] ?? '');

if ($action === 'save_config') {
    $pageUrl = trim((string)($_POST['fb_page_url'] ?? ''));
    $pollSeconds = max(15, min(86400, (int)($_POST['poll_seconds'] ?? 120)));

    if ($pageUrl === '' || !filter_var($pageUrl, FILTER_VALIDATE_URL)) {
        $_SESSION['fb_flash'] = 'Please enter a valid Facebook Page URL.';
        header('Location: ../facebook-watcher.php');
        exit;
    }

    if (!is_file($envFile) && is_file($envExample)) {
        copy($envExample, $envFile);
    }

    $lines = is_file($envFile) ? file($envFile, FILE_IGNORE_NEW_LINES) : [];
    $updated = [];
    $seenUrl = false;
    $seenPoll = false;

    foreach ($lines as $line) {
        if (str_starts_with($line, 'FB_PAGE_URL=')) {
            $updated[] = 'FB_PAGE_URL=' . $pageUrl;
            $seenUrl = true;
        } elseif (str_starts_with($line, 'POLL_SECONDS=')) {
            $updated[] = 'POLL_SECONDS=' . $pollSeconds;
            $seenPoll = true;
        } else {
            $updated[] = $line;
        }
    }

    if (!$seenUrl) {
        $updated[] = 'FB_PAGE_URL=' . $pageUrl;
    }
    if (!$seenPoll) {
        $updated[] = 'POLL_SECONDS=' . $pollSeconds;
    }

    file_put_contents($envFile, implode(PHP_EOL, $updated) . PHP_EOL);

    $destinationId = (int)($_POST['destination_id'] ?? 0);
    if ($destinationId > 0) {
        $srcStmt = $pdo->prepare("SELECT id FROM sources WHERE source_type = 'facebook_page' AND external_id = ? LIMIT 1");
        $srcStmt->execute([$pageUrl]);
        $sourceId = (int)$srcStmt->fetchColumn();
        if ($sourceId <= 0) {
            $insSrc = $pdo->prepare("INSERT INTO sources (name, source_type, external_id, enabled, monitoring_enabled, exclude_link_posts) VALUES (?, 'facebook_page', ?, 1, 1, 1)");
            $insSrc->execute(['Facebook Page Watcher', $pageUrl]);
            $sourceId = (int)$pdo->lastInsertId();
        }
        $pdo->prepare('DELETE FROM source_destination_routes WHERE source_id = ?')->execute([$sourceId]);
        $pdo->prepare('INSERT INTO source_destination_routes (source_id, destination_id, enabled) VALUES (?, ?, 1)')->execute([$sourceId, $destinationId]);
    }

    $_SESSION['fb_flash'] = 'Facebook watcher settings and destination route saved.';
    header('Location: ../facebook-watcher.php');
    exit;
}

if ($action === 'start') {
    $bat = $rootDir . DIRECTORY_SEPARATOR . 'start-facebook-connector.bat';
    $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath ' . escapeshellarg($bat) . ' -WindowStyle Hidden"';
    exec($cmd);
    usleep(500000);
    $_SESSION['fb_flash'] = 'Facebook connector start requested.';
    header('Location: ../facebook-watcher.php');
    exit;
}

if ($action === 'stop') {
    $bat = $rootDir . DIRECTORY_SEPARATOR . 'stop-facebook-connector.bat';
    $out = [];
    $code = 0;
    exec('cmd /c "' . $bat . '" 2>&1', $out, $code);
    $_SESSION['fb_flash'] = $out ? implode(' ', $out) : ($code === 0 ? 'Facebook connector stopped.' : 'Failed to stop Facebook connector.');
    header('Location: ../facebook-watcher.php');
    exit;
}

if ($action === 'save_ai') {
    $enabled = !empty($_POST['ai_dedupe_enabled']) ? '1' : '0';
    $keys = trim((string)($_POST['ai_gemini_keys'] ?? ''));

    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['ai_dedupe_enabled', $enabled]);
    $stmt->execute(['ai_gemini_keys', $keys]);

    $_SESSION['fb_flash'] = $enabled === '1'
        ? 'AI duplicate checker turned ON and API keys saved.'
        : 'AI duplicate checker turned OFF and API keys saved.';
    header('Location: ../facebook-watcher.php');
    exit;
}

if ($action === 'add_page') {
    $pageUrl = rtrim(trim((string)($_POST['fb_page_url'] ?? '')), '/');
    $pageName = trim((string)($_POST['fb_page_name'] ?? ''));
    $destinationId = (int)($_POST['destination_id'] ?? 0);

    if ($pageUrl === '' || !filter_var($pageUrl, FILTER_VALIDATE_URL)) {
        $_SESSION['fb_flash'] = 'Please enter a valid Facebook Page URL.';
        header('Location: ../facebook-watcher.php');
        exit;
    }
    if ($pageName === '') {
        $parsed = parse_url($pageUrl, PHP_URL_PATH);
        $pageName = trim((string)$parsed, '/') ?: 'Facebook Page';
    }

    $srcStmt = $pdo->prepare("SELECT id FROM sources WHERE source_type = 'facebook_page' AND external_id = ? LIMIT 1");
    $srcStmt->execute([$pageUrl]);
    $sourceId = (int)$srcStmt->fetchColumn();
    if ($sourceId <= 0) {
        $insSrc = $pdo->prepare("INSERT INTO sources (name, source_type, external_id, enabled, monitoring_enabled, exclude_link_posts) VALUES (?, 'facebook_page', ?, 1, 1, 1)");
        $insSrc->execute([$pageName, $pageUrl]);
        $sourceId = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("UPDATE sources SET name = ?, enabled = 1, monitoring_enabled = 1 WHERE id = ?")->execute([$pageName, $sourceId]);
    }

    $pdo->prepare('DELETE FROM source_destination_routes WHERE source_id = ?')->execute([$sourceId]);
    if ($destinationId > 0) {
        $pdo->prepare('INSERT INTO source_destination_routes (source_id, destination_id, enabled) VALUES (?, ?, 1)')->execute([$sourceId, $destinationId]);
    }

    $_SESSION['fb_flash'] = 'Facebook Page added and route saved.';
    header('Location: ../facebook-watcher.php');
    exit;
}

if ($action === 'remove_page') {
    $sourceId = (int)($_POST['source_id'] ?? 0);
    if ($sourceId > 0) {
        $pdo->prepare("DELETE FROM sources WHERE id = ? AND source_type = 'facebook_page'")->execute([$sourceId]);
        $_SESSION['fb_flash'] = 'Facebook Page removed.';
    }
    header('Location: ../facebook-watcher.php');
    exit;
}

if ($action === 'clear') {
    $pdo->exec('DELETE FROM fb_posts WHERE is_seed = 0');
    $_SESSION['fb_flash'] = 'Cleared all fetched Facebook posts.';
    header('Location: ../facebook-watcher.php');
    exit;
}

$_SESSION['fb_flash'] = 'Unknown action.';
header('Location: ../facebook-watcher.php');

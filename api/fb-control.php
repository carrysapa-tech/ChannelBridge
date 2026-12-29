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
    $_SESSION['fb_flash'] = 'Facebook watcher settings saved to facebook-connector/.env.';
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

$_SESSION['fb_flash'] = 'Unknown action.';
header('Location: ../facebook-watcher.php');

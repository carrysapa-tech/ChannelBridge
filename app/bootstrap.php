<?php
declare(strict_types=1);
session_start();
$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Missing config.php. Copy config.example.php to config.php and configure it.');
}
$config = require $configFile;
date_default_timezone_set($config['timezone'] ?? 'UTC');
try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $config['db']['host'], $config['db']['name'], $config['db']['charset'] ?? 'utf8mb4');
    $pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Database connection failed. Check config.php and import database.sql.');
}
function h(?string $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function log_event(PDO $pdo, string $level, string $message, array $context=[]): void {
    $s=$pdo->prepare('INSERT INTO activity_logs(level,message,context_json) VALUES(?,?,?)');
    $s->execute([$level,$message,json_encode($context, JSON_UNESCAPED_SLASHES)]);
}
function encrypt_facebook_access_token(string $token): string {
    global $config;
    $appKey = (string)($config['app_key'] ?? '');
    if (strlen($appKey) < 32 || str_starts_with($appKey, 'CHANGE-THIS')) {
        throw new RuntimeException('Configure a strong APP_KEY before saving a Facebook access token.');
    }
    $key = hash('sha256', "ChannelBridge Facebook token v1\0".$appKey, true);
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'ChannelBridge Facebook source token v1', 16);
    if ($ciphertext === false) throw new RuntimeException('Facebook access token could not be encrypted.');
    return 'cb1:'.base64_encode($iv.$tag.$ciphertext);
}
function decrypt_facebook_access_token(string $storedToken): string {
    if (!str_starts_with($storedToken, 'cb1:')) return $storedToken;
    global $config;
    $appKey = (string)($config['app_key'] ?? '');
    if (strlen($appKey) < 32 || str_starts_with($appKey, 'CHANGE-THIS')) {
        throw new RuntimeException('Configure the APP_KEY used to encrypt this Facebook access token.');
    }
    $payload = base64_decode(substr($storedToken, 4), true);
    if ($payload === false || strlen($payload) < 29) throw new RuntimeException('Stored Facebook access token has an invalid encrypted format.');
    $key = hash('sha256', "ChannelBridge Facebook token v1\0".$appKey, true);
    $token = openssl_decrypt(
        substr($payload, 28),
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        substr($payload, 0, 12),
        substr($payload, 12, 16),
        'ChannelBridge Facebook source token v1'
    );
    if ($token === false) throw new RuntimeException('Facebook access token could not be decrypted. Confirm APP_KEY has not changed.');
    return $token;
}
function require_login(): void {
    if (empty($_SESSION['admin_id'])) { header('Location: login.php'); exit; }
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400); exit('Invalid request token. Refresh and try again.');
    }
}
function whatsapp_connector_request(array $payload): array {
    global $config;
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for the WhatsApp connector.');
    $secret = (string)($config['connector']['secret'] ?? '');
    if (strlen($secret) < 32 || str_starts_with($secret, 'CHANGE-THIS')) {
        throw new RuntimeException('Configure a strong connector secret in config.php and whatsapp-connector/.env.');
    }
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $timestamp = (string)time();
    $nonce = bin2hex(random_bytes(32));
    $signature = hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, $secret);
    $connectorBaseUrl = rtrim((string)($config['connector']['url'] ?? 'http://127.0.0.1:3080'), '/');
    $connectorUrlParts = parse_url($connectorBaseUrl);
    $connectorHost = strtolower(trim((string)($connectorUrlParts['host'] ?? ''), '[]'));
    $connectorIsLocal = in_array($connectorHost, ['localhost', '127.0.0.1', '::1'], true);
    $connectorScheme = strtolower((string)($connectorUrlParts['scheme'] ?? ''));
    if (!in_array($connectorScheme, ['http', 'https'], true) || (!$connectorIsLocal && $connectorScheme !== 'https')) {
        throw new RuntimeException('Use HTTPS for the hosted WhatsApp connector URL.');
    }
    $url = $connectorBaseUrl.'/admin/command';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-ChannelBridge-Timestamp: '.$timestamp,
            'X-ChannelBridge-Nonce: '.$nonce,
            'X-ChannelBridge-Signature: '.$signature,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false) throw new RuntimeException('WhatsApp connector is unavailable: '.$error);
    $decoded = json_decode($response, true);
    if ($status < 200 || $status >= 300) {
        $connectorError = is_array($decoded) && is_string($decoded['error'] ?? null)
            ? trim($decoded['error'])
            : '';
        throw new RuntimeException($connectorError !== '' ? $connectorError : 'WhatsApp connector returned HTTP '.$status.'.');
    }
    if (!is_array($decoded) || empty($decoded['ok'])) {
        throw new RuntimeException(is_array($decoded) ? (string)($decoded['error'] ?? 'Connector request failed.') : 'Invalid connector response.');
    }
    return $decoded;
}

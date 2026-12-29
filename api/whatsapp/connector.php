<?php
declare(strict_types=1);
require dirname(__DIR__, 2).'/app/bootstrap.php';
require dirname(__DIR__, 2).'/app/whatsapp.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required.']);
    exit;
}
$body = file_get_contents('php://input');
if ($body === false || strlen($body) > 41943040) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Request body is too large.']);
    exit;
}
try {
    whatsapp_verify_connector($pdo, $body);
    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new InvalidArgumentException('Invalid request body.');
    $result = whatsapp_handle_connector($pdo, $data);
    echo json_encode(['ok' => true] + $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (WhatsAppAuthException $e) {
    if (http_response_code() < 400) http_response_code(401);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (JsonException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON request.']);
} catch (Throwable $e) {
    error_log('ChannelBridge WhatsApp connector endpoint failed: '.$e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Connector request could not be completed.']);
}

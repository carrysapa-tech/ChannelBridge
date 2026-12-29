<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__).'/app/bootstrap.php';
whatsapp_connector_request(['action' => 'shutdown']);
echo "Shutdown requested.\n";

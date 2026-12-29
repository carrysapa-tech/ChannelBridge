<?php
// Copy this file to config.php and update the values.
return [
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'channelbridge',
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    // Generate a long random value, e.g. bin2hex(random_bytes(32))
    'app_key' => 'CHANGE-THIS-TO-A-LONG-RANDOM-SECRET',
    'graph_api_version' => 'v27.0',
    'timezone' => 'Africa/Lagos',
    'connector' => [
        'url' => 'http://127.0.0.1:3080',
        // Use the same random 64-character value in whatsapp-connector/.env.
        'secret' => 'CHANGE-THIS-TO-A-DIFFERENT-RANDOM-SECRET',
    ],
];

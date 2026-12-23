<?php

// Security: nothing to probe once the shop is installed (this printed the PHP version).
if (is_file(dirname(__DIR__).'/storage/app/installed.lock')) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'ok' => true,
    'php' => PHP_VERSION,
]);

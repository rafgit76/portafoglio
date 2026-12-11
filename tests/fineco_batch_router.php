<?php

// Only the isolated PHP development server uses this file; it is never published.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { return false; }
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/fineco_import_api.php') {
    http_response_code(404);
    return true;
}
if (($_SERVER['HTTP_X_FIXTURE_PLAINTEXT'] ?? '') !== '1') { $_SERVER['HTTPS'] = 'on'; }
require $_SERVER['DOCUMENT_ROOT'] . '/fineco_import_api.php';

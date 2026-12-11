<?php

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

require_once __DIR__ . '/lib/fineco_batch_import.php';

function fineco_api_respond(int $status, array $response): void
{
    $json = fineco_batch_json($response);
    http_response_code($status);
    echo $json;
}

try {
    if (!in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)) {
        throw new FinecoBatchFailure(403, 'https_required', 'Usa esclusivamente HTTPS.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new FinecoBatchFailure(405, 'method_not_allowed', 'Usa POST.');
    }
    $digest = app_config()['fineco_import']['key_sha256'] ?? '';
    if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
        throw new FinecoBatchFailure(503, 'api_disabled', 'API Fineco non attivata.');
    }
    $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/iD', $authorization, $match) || !hash_equals($digest, hash('sha256', $match[1]))) {
        header('WWW-Authenticate: Bearer realm="Fineco import"');
        throw new FinecoBatchFailure(401, 'unauthorized', 'Chiave di import mancante o non valida.');
    }
    unset($authorization, $match);
    if (!preg_match('/^multipart\/form-data\s*;/i', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))) {
        throw new FinecoBatchFailure(415, 'multipart_required', 'Invia i tre XLS con multipart/form-data.');
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 7 * 1024 * 1024) {
        throw new FinecoBatchFailure(413, 'request_too_large', 'Richiesta oltre il limite di 7 MiB.');
    }
    $date = $_POST['snapshot_date'] ?? null;
    if (!is_string($date) || !preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        throw new FinecoBatchFailure(422, 'invalid_date', 'La data dello snapshot deve essere valida e nel formato AAAA-MM-GG.');
    }
    $manifest = $_POST['manifest'] ?? null;
    if (array_diff(array_keys($_POST), ['snapshot_date', 'manifest']) !== []
        || array_diff(array_keys($_FILES), FINECO_BATCH_ROLES) !== [] || (array_key_exists('manifest', $_POST)
        && (!is_string($manifest) || $manifest === '' || strlen($manifest) > FINECO_BATCH_MANIFEST_LIMIT))) {
        throw new FinecoBatchFailure(422, 'invalid_fields', 'Campi inattesi o manifest non valido.');
    }
    $files = [];
    foreach (FINECO_BATCH_ROLES as $role) {
        $file = $_FILES[$role] ?? [];
        if (in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new FinecoBatchFailure(413, 'file_too_large', 'Il file supera il limite consentito.', $role);
        }
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new FinecoBatchFailure(422, 'missing_upload', 'File richiesto mancante o incompleto.', $role);
        }
        $size = filesize($file['tmp_name']);
        if ($size > FINECO_BATCH_FILE_LIMIT) {
            throw new FinecoBatchFailure(413, 'file_too_large', 'Ogni XLS ha un limite di 2 MiB.', $role);
        }
        if ($size < 512 || !is_string($file['name'] ?? null) || !preg_match('/^[^\/\\\\\x00-\x1f]{1,190}\.xls$/iD', $file['name'])
            || file_get_contents($file['tmp_name'], false, null, 0, 8) !== hex2bin('d0cf11e0a1b11ae1')) {
            throw new FinecoBatchFailure(422, 'invalid_format', 'Atteso un Excel XLS binario originale di Fineco.', $role);
        }
        $hash = hash_file('sha256', $file['tmp_name']);
        if ($hash === false) {
            throw new FinecoBatchFailure(422, 'unreadable_upload', 'Impossibile verificare il file ricevuto.', $role);
        }
        $files[$role] = ['name' => $file['name'], 'path' => $file['tmp_name'], 'size' => $size, 'sha256' => $hash];
    }
    if (count(array_unique(array_column($files, 'sha256'))) !== 3) {
        throw new FinecoBatchFailure(422, 'duplicate_files', 'I tre ruoli devono avere file distinti.');
    }
    require_once __DIR__ . '/vendor/autoload.php';
    $result = fineco_batch_import(db(), $date, $files, $manifest);
    fineco_api_respond($result['replayed'] ? 200 : 201, $result);
} catch (FinecoBatchFailure $error) {
    fineco_api_respond($error->http, ['ok' => false, 'error' => $error->reason, 'message' => $error->getMessage(), 'role' => $error->role]);
} catch (Throwable $error) {
    $schemaMissing = $error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1146;
    fineco_api_respond($schemaMissing ? 503 : 500, [
        'ok' => false, 'error' => $schemaMissing ? 'schema_not_ready' : 'import_failed',
        'message' => $schemaMissing ? 'Migrazione batch non applicata.' : 'Importazione non confermata. Conserva i file; puoi ripetere lo stesso invio.',
    ]);
}

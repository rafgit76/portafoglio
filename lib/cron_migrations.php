<?php
// Solo diagnostica. Nessuna migrazione e nessun comando ricevuto dall'esterno.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
umask(0077);

function cron_diagnostic(): string
{
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 90000) {
        return 'PHP_VERSION';
    }
    if (!extension_loaded('pdo_mysql')) {
        return 'PDO_MYSQL';
    }
    if (!is_readable(__DIR__ . '/../config/config.php')) {
        return 'CONFIG';
    }

    $stage = 'CONFIG';
    try {
        require_once __DIR__ . '/db.php';
        $name = app_config()['db']['database'] ?? '';
        // Vincolo sul nome dell'archivio previsto, verificato prima della connessione.
        $expected = 'fce2b66df31d1f0e2d8a9ec288d415888bb35530b8ab57697b3040b9647a57df';
        if (!is_string($name) || hash('sha256', $name) !== $expected) {
            return 'DB_TARGET';
        }

        $stage = 'DB_CONNECT';
        $pdo = db();
        $stage = 'DB_TARGET';
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $name) {
            return $stage;
        }

        $stage = 'DB_SELECT';
        $pdo->query('SELECT 1 FROM pf_snapshots LIMIT 0');
        return 'OK';
    } catch (Throwable $error) {
        // I messaggi di PDO possono contenere dati di connessione.
        return $stage;
    }
}

$result = cron_diagnostic();
$report = json_encode([
    'utc' => gmdate('Y-m-d\TH:i:s\Z'),
    'php' => PHP_VERSION,
    'pdo_mysql' => extension_loaded('pdo_mysql'),
    'result' => $result,
]) . PHP_EOL;

$dir = realpath(__DIR__ . '/../storage');
$tmp = $dir ? @tempnam($dir, '.diagnostic-') : false;
if (!$tmp || dirname($tmp) !== $dir
    || @file_put_contents($tmp, $report) !== strlen($report)
    || !@rename($tmp, $dir . '/cron_diagnostic.json')) {
    if ($tmp) {
        @unlink($tmp);
    }
    echo "STORAGE ", $report;
    exit(1);
}

echo $report;
exit($result === 'OK' ? 0 : 1);

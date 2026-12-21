<?php
// Esegue la CLI su una configurazione fittizia, senza contattare MySQL.
$root = sys_get_temp_dir() . '/pf-cron-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir("$root/lib");
mkdir("$root/storage");
mkdir("$root/config");
touch("$root/config/config.php");
$script = "$root/lib/cron_migrations.php";
$status = "$root/storage/cron_diagnostic.json";
try {
    $source = file_get_contents(__DIR__ . '/../lib/cron_migrations.php');
    file_put_contents($script, preg_replace('/[a-f0-9]{64}/', hash('sha256', 'fixture'), $source));
    file_put_contents("$root/lib/db.php", <<<'STUB'
<?php
function app_config() {
    return ['db' => ['database' => getenv('CASE_NAME') === 'wrong' ? 'other' : 'fixture']];
}
function db() {
    if (getenv('CASE_NAME') === 'offline') {
        throw new RuntimeException('private');
    }
    return new class {
        private $step = 0;
        function query($sql) {
            file_put_contents(__DIR__ . '/queries', $sql . "\n", FILE_APPEND);
            if (getenv('CASE_NAME') === 'denied' && ++$this->step === 2) {
                throw new RuntimeException('private');
            }
            return $this;
        }
        function fetchColumn() {
            return getenv('CASE_NAME') === 'mismatch' ? 'other' : 'fixture';
        }
    };
}
STUB);
    $first = "SELECT DATABASE()\n";
    $both = $first . "SELECT 1 FROM pf_snapshots LIMIT 0\n";
    foreach ([
        ['success', 'OK', $both],
        ['wrong', 'DB_TARGET', ''],
        ['offline', 'DB_CONNECT', ''],
        ['mismatch', 'DB_TARGET', $first],
        ['denied', 'DB_SELECT', $both],
        ['repeat', 'OK', $both],
    ] as [$case, $expected, $queries]) {
        file_put_contents("$root/lib/queries", '');
        $process = proc_open([PHP_BINARY, $script], [1 => ['pipe','w'], 2 => ['redirect',1]],
            $pipes, $root, ['CASE_NAME' => $case] + getenv());
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if ($exit !== ($expected === 'OK' ? 0 : 1) || $data['result'] !== $expected
            || $output !== file_get_contents($status) || preg_match('/private|fixture|other/', $output)
            || file_get_contents("$root/lib/queries") !== $queries) {
            throw new RuntimeException("Diagnostica errata per $case");
        }
    }
    echo "OK: diagnostica Cron, vincolo archivio, sole SELECT ed errori sanitizzati\n";
} finally {
    foreach ([$status, $script, "$root/lib/db.php", "$root/lib/queries", "$root/config/config.php"] as $file) {
        if (is_file($file)) unlink($file);
    }
    foreach (['storage', 'lib', 'config', ''] as $dir) rmdir("$root/$dir");
}

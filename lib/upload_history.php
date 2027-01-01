<?php

require_once __DIR__ . '/history_year.php';

function upload_history_snapshot_date(string $filename): ?string
{
    // Filenames assigned by the application's manual and batch importers.
    if (preg_match('/^(?:portafoglio-principale|dossier-credit-lombard|patrimonio-fineco)_([0-9]{4})([0-9]{2})([0-9]{2})_[0-9]{4}\.(?:xls|xlsx|csv)$/D', $filename, $match)
        || preg_match('/^fineco-(?:principale|credit_lombard|patrimonio)-([0-9]{4})-([0-9]{2})-([0-9]{2})\.xls$/D', $filename, $match)) {
        return checkdate((int) $match[2], (int) $match[3], (int) $match[1])
            ? $match[1] . '-' . $match[2] . '-' . $match[3]
            : null;
    }
    return null;
}

function upload_history_rows(PDO $pdo, bool $accountEnabled): array
{
    $portfolio = 'SELECT j.id, j.file_name, j.status, j.rows_ok, j.created_at AS imported_at, j.snapshot_id,
                         s.snapshot_date, ' . ($accountEnabled ? 'd.code AS dossier, d.name AS dossier_name' : 'NULL AS dossier, NULL AS dossier_name') . '
                  FROM pf_import_jobs j LEFT JOIN pf_snapshots s ON s.id = j.snapshot_id'
        . ($accountEnabled ? ' LEFT JOIN pf_dossiers d ON d.id = j.dossier_id' : '');
    $rows = $pdo->query($portfolio)->fetchAll();
    if ($accountEnabled) {
        $rows = array_merge($rows, $pdo->query(
            "SELECT j.id, j.source_file_name AS file_name, 'COMPLETED' AS status, NULL AS rows_ok, j.imported_at, NULL AS snapshot_id,
                    s.snapshot_date, 'patrimonio' AS dossier, 'Patrimonio Fineco' AS dossier_name
             FROM pf_patrimonial_import_jobs j JOIN pf_patrimonial_snapshots s ON s.id = j.patrimonial_snapshot_id"
        )->fetchAll());
    }

    foreach ($rows as &$row) {
        $filename = (string) $row['file_name'];
        $row['snapshot_date'] ??= upload_history_snapshot_date($filename);
        $row['dossier'] ??= match (true) {
            str_starts_with($filename, 'patrimonio-fineco_'), str_starts_with($filename, 'fineco-patrimonio-') => 'patrimonio',
            str_starts_with($filename, 'dossier-credit-lombard_'), str_starts_with($filename, 'fineco-credit_lombard-') => 'credit_lombard',
            default => 'ordinario',
        };
        $row['dossier_name'] ??= match ($row['dossier']) {
            'patrimonio' => 'Patrimonio Fineco',
            'credit_lombard' => 'Dossier Credit Lombard',
            default => 'Portafoglio principale',
        };
    }
    unset($row);
    usort($rows, static fn(array $a, array $b): int => [$b['imported_at'], $b['id'], $b['dossier']] <=> [$a['imported_at'], $a['id'], $a['dossier']]);
    return $rows;
}

function upload_history_record_failure(PDO $pdo, bool $accountEnabled, string $filename, ?string $dossierCode): void
{
    $params = ['file_name' => $filename];
    $columns = 'file_name, status, started_at, finished_at';
    $values = ":file_name, 'FAILED', NOW(), NOW()";
    if ($accountEnabled && $dossierCode !== null) {
        $columns .= ', dossier_id';
        $values .= ', (SELECT id FROM pf_dossiers WHERE code = :dossier_code)';
        $params['dossier_code'] = $dossierCode;
    }
    $pdo->prepare('INSERT INTO pf_import_jobs (' . $columns . ') VALUES (' . $values . ')')->execute($params);
}

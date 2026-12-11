<?php

require_once __DIR__ . '/fineco_importer.php';
require_once __DIR__ . '/fineco_patrimony_importer.php';

const FINECO_BATCH_ROLES = ['principale', 'credit_lombard', 'patrimonio'];
const FINECO_BATCH_FILE_LIMIT = 2 * 1024 * 1024;
const FINECO_BATCH_MANIFEST_LIMIT = 256 * 1024;

final class FinecoBatchFailure extends RuntimeException
{
    public function __construct(public readonly int $http, public readonly string $reason, string $message, public readonly ?string $role = null)
    {
        parent::__construct($message);
    }
}

function fineco_batch_json(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function fineco_batch_query(PDO $pdo, string $sql, array $params): PDOStatement
{
    $query = $pdo->prepare($sql);
    $query->execute($params);
    return $query;
}

function fineco_batch_existing(PDO $pdo, string $date, string $fingerprint): ?array
{
    $receipt = fineco_batch_query($pdo, 'SELECT * FROM pf_fineco_batch_imports WHERE snapshot_date = ?', [$date])->fetch();
    if ($receipt) {
        if (!hash_equals($receipt['files_sha256'], $fingerprint)) {
            throw new FinecoBatchFailure(409, 'snapshot_conflict', 'Esiste gia un import con file diversi per questa data.');
        }
        $result = json_decode($receipt['response_json'], true, 32, JSON_THROW_ON_ERROR);
        $state = fineco_batch_read_state($pdo, $date);
        if (!hash_equals($receipt['saved_sha256'], hash('sha256', fineco_batch_json($state)))) {
            throw new FinecoBatchFailure(409, 'snapshot_changed', 'Lo snapshot gia importato e stato modificato o rimosso. Nessun dato sostituito.');
        }
        $result['replayed'] = true;
        return $result;
    }
    if (fineco_batch_query($pdo, 'SELECT id FROM pf_snapshots WHERE snapshot_date = ?', [$date])->fetchColumn()
        || fineco_batch_query($pdo, 'SELECT id FROM pf_patrimonial_snapshots WHERE snapshot_date = ?', [$date])->fetchColumn()) {
        throw new FinecoBatchFailure(409, 'snapshot_conflict', 'Per questa data esiste gia uno snapshot di portafoglio o conto senza una ricevuta API corrispondente.');
    }
    return null;
}

function fineco_batch_read_state(PDO $pdo, string $date): array
{
    $snapshot = fineco_batch_query($pdo, 'SELECT id, snapshot_date, total_market_value, total_cost_basis, total_unrealized_pnl FROM pf_snapshots WHERE snapshot_date = ?', [$date])->fetch();
    $positions = $snapshot ? fineco_batch_query($pdo, 'SELECT p.asset_id, a.isin, d.code, p.quantity, p.cost_basis, p.market_value, p.accrued_interest, p.unrealized_pnl, p.currency, p.data_origin
        FROM pf_snapshot_positions p JOIN pf_assets a ON a.id = p.asset_id JOIN pf_dossiers d ON d.id = p.dossier_id
        WHERE p.snapshot_id = ? ORDER BY p.dossier_id, p.asset_id', [$snapshot['id']])->fetchAll() : [];
    $account = fineco_batch_query($pdo, 'SELECT s.*, (SELECT j.parsed_payload_json FROM pf_patrimonial_import_jobs j WHERE j.patrimonial_snapshot_id = s.id ORDER BY j.id DESC LIMIT 1) AS patrimonial_import_payload
        FROM pf_patrimonial_snapshots s WHERE s.snapshot_date = ?', [$date])->fetch();
    $dossiers = $account ? fineco_batch_query($pdo, 'SELECT d.code, v.source_label, v.amount, v.data_origin FROM pf_patrimonial_dossier_values v
        LEFT JOIN pf_dossiers d ON d.id = v.dossier_id WHERE v.patrimonial_snapshot_id = ? ORDER BY v.id', [$account['id']])->fetchAll() : [];
    return compact('snapshot', 'positions', 'account', 'dossiers');
}

function fineco_batch_manifest(?string $json, string $date, array $files): ?array
{
    if ($json === null) {
        return null;
    }
    try {
        $manifest = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        $manifest = null;
    }
    if (!is_array($manifest) || ($manifest['schema_version'] ?? null) !== 1 || ($manifest['state'] ?? null) !== 'ready'
        || ($manifest['date'] ?? null) !== $date || !is_array($manifest['items'] ?? null) || count($manifest['items']) !== 3) {
        throw new FinecoBatchFailure(422, 'manifest_invalid', 'Il manifest non e valido o non appartiene alla data richiesta.');
    }
    $labels = ['principale' => 'Portafoglio_Principale', 'credit_lombard' => 'Portafoglio_Credit_Lombard', 'patrimonio' => 'Patrimonio'];
    foreach ($files as $role => $file) {
        $item = $manifest['items'][$role] ?? null;
        $namePattern = '/^Fineco_' . $labels[$role] . '_' . preg_quote($date, '/') . '_[0-9]{2}-[0-9]{2}-[0-9]{2}\.xls$/D';
        if (!is_array($item) || ($item['file'] ?? null) !== $file['name'] || !preg_match($namePattern, $file['name'])
            || ($item['bytes'] ?? null) !== $file['size'] || ($item['sha256'] ?? null) !== $file['sha256']
            || !is_string($item['ui_scope'] ?? null) || trim($item['ui_scope']) === '' || !is_array($item['summary'] ?? null)) {
            throw new FinecoBatchFailure(422, 'manifest_mismatch', 'File, perimetro o impronta non corrispondenti al manifest.', $role);
        }
    }
    return $manifest['items'];
}

function fineco_batch_parse(string $date, array $files, ?array $manifest): array
{
    $inputs = [];
    $warnings = [];
    $parser = new FinecoXlsxParser();
    foreach ($files as $role => $file) {
        try {
            if ($role === 'patrimonio') {
                $inputs[$role] = (new FinecoPatrimonyParser())->parse($file['path']);
                $data = $inputs[$role];
                $required = ['fineco_total_assets', 'fineco_portfolio_total', 'accounting_balance', 'available_balance',
                    'credit_agreed_amount', 'credit_used_amount', 'credit_available_amount'];
                if (array_diff($required, array_keys($data['values'])) !== []) {
                    throw new FinecoBatchFailure(422, 'incomplete_patrimony', 'Mancano campi obbligatori nel Patrimonio Fineco.', $role);
                }
                $sourceDate = $data['metadata']['snapshot_date'];
                if (($sourceDate !== null && $sourceDate !== $date) || ($sourceDate === null && $manifest === null)) {
                    throw new FinecoBatchFailure(422, 'snapshot_date_mismatch', 'La data del Patrimonio non corrisponde o non puo essere verificata.', $role);
                }
                continue;
            }
            $expected = $role === 'principale' ? 'main' : 'credit_lombard';
            $inspection = $parser->inspectDossierMetadata($file['path']);
            if (!empty($inspection['ambiguous']) || ($inspection['reliable'] && $inspection['detected_slot'] !== $expected)) {
                throw new FinecoBatchFailure(422, 'dossier_mismatch', 'Il dossier nel foglio e ambiguo o contraddice il ruolo assegnato.', $role);
            }
            if (!$inspection['reliable'] && $manifest === null) {
                throw new FinecoBatchFailure(422, 'dossier_unverified', 'Dossier non identificabile nel foglio: serve il manifest di Fineco Scarica.', $role);
            }
            $positions = $parser->parse($file['path'], 'xls', true);
            $inputs[$role] = ['positions' => $positions, 'assignment' => $inspection['reliable'] ? 'excel' : 'manifest'];
            if (!$inspection['reliable']) {
                $warnings[] = ['code' => 'dossier_manifest', 'role' => $role, 'message' => 'Dossier verificato dal manifest; non identificato nel foglio.'];
            }
            if ($manifest !== null) {
                $summary = $manifest[$role]['summary'];
                if (($summary['count'] ?? null) !== count($positions)) {
                    throw new FinecoBatchFailure(422, 'manifest_totals', 'Conteggio diverso dal manifest.', $role);
                }
                foreach (['cost' => 'costBasis', 'market' => 'marketValue', 'accrual' => 'accruedInterest'] as $key => $field) {
                    if (!is_numeric($summary[$key] ?? null) || abs(round((float) $summary[$key] - array_sum(array_column($positions, $field)), 2)) > 0.03) {
                        throw new FinecoBatchFailure(422, 'manifest_totals', 'Importi diversi dal manifest.', $role);
                    }
                }
            }
        } catch (FinecoBatchFailure $error) {
            throw $error;
        } catch (Throwable) {
            throw new FinecoBatchFailure(422, 'invalid_excel', 'Struttura o totali del file XLS non validi per questo ruolo.', $role);
        }
    }
    return [$inputs, $warnings];
}

function fineco_batch_verify(array $state, array $inputs, array $files, string $date, array $warnings, array $dossierCodes): array
{
    $failed = static fn(?string $role = null): FinecoBatchFailure => new FinecoBatchFailure(
        500, 'verification_failed', 'I dati riletti non corrispondono ai file. Nessuna importazione confermata.', $role);
    if (!$state['snapshot'] || !$state['account'] || $state['account']['data_origin'] !== 'IMPORT_FINECO') {
        throw $failed();
    }
    $moneyMatch = static fn($a, $b): bool => $a !== null && $b !== null && abs(round((float) $a - (float) $b, 2)) <= 0.01;
    $results = [];
    $sums = ['cost_basis' => 0.0, 'market_value' => 0.0, 'accrued_interest' => 0.0, 'unrealized_pnl' => 0.0];
    $count = 0;
    foreach ($dossierCodes as $role => $dossierCode) {
        $expected = array_column($inputs[$role]['positions'], null, 'isin');
        $totals = array_fill_keys(array_keys($sums), 0.0);
        foreach ($state['positions'] as $row) {
            if ($row['code'] !== $dossierCode) {
                continue;
            }
            $position = $expected[$row['isin']] ?? null;
            if (!$position || $row['data_origin'] !== 'IMPORT_FINECO' || $row['currency'] !== $position->currency
                || abs((float) $row['quantity'] - $position->quantity) > 0.000001) {
                throw $failed($role);
            }
            foreach (['cost_basis' => 'costBasis', 'market_value' => 'marketValue', 'accrued_interest' => 'accruedInterest', 'unrealized_pnl' => 'unrealizedPnl'] as $field => $property) {
                if (!$moneyMatch($row[$field], $position->$property)) {
                    throw $failed($role);
                }
                $totals[$field] += (float) $row[$field];
            }
            unset($expected[$row['isin']]);
        }
        if ($expected !== []) {
            throw $failed($role);
        }
        $rows = count($inputs[$role]['positions']);
        $count += $rows;
        foreach ($totals as $field => $amount) {
            $sums[$field] += $amount;
        }
        $results[$role] = ['status' => 'verified', 'sha256' => $files[$role]['sha256'], 'dossier' => $dossierCode,
            'assignment' => $inputs[$role]['assignment'], 'positions' => $rows, 'totals' => array_map(static fn($v) => round($v, 2), $totals)];
    }
    if ($count !== count($state['positions'])) {
        throw $failed();
    }
    foreach (['market_value', 'cost_basis', 'unrealized_pnl'] as $field) {
        $saved = $state['snapshot']['total_' . $field];
        if (!$moneyMatch($saved, $sums[$field])) {
            throw $failed();
        }
        $sums[$field] = (float) $saved;
    }
    $account = $state['account'];
    $parsed = $inputs['patrimonio'];
    if (json_decode((string) $account['patrimonial_import_payload'], true, 32, JSON_THROW_ON_ERROR) !== json_decode(fineco_batch_json($parsed), true, 32, JSON_THROW_ON_ERROR)
        || count($parsed['dossiers']) !== count($state['dossiers'])) {
        throw $failed('patrimonio');
    }
    foreach ($parsed['values'] as $field => $amount) {
        if (!$moneyMatch($account[$field] ?? null, $amount)) {
            throw $failed('patrimonio');
        }
    }
    $portfolioDifference = round((float) $account['fineco_portfolio_total'] - $sums['market_value'] - $sums['accrued_interest'], 2);
    if (abs($portfolioDifference) > 0.01) {
        $warnings[] = ['code' => 'portfolio_difference', 'difference' => $portfolioDifference,
            'message' => 'Totale portafoglio nel Patrimonio diverso da posizioni piu ratei.'];
    }
    foreach ($state['dossiers'] as $index => $dossier) {
        $source = $parsed['dossiers'][$index];
        if ($dossier['source_label'] !== $source['source_label'] || !$moneyMatch($dossier['amount'], $source['amount'])
            || $dossier['data_origin'] !== 'IMPORT_FINECO') {
            throw $failed('patrimonio');
        }
        $role = array_search($dossier['code'], $dossierCodes, true);
        if ($role === false) {
            $warnings[] = ['code' => 'patrimony_other_dossier', 'message' => 'Il prospetto Patrimonio contiene un dossier non attribuito ai due file posizione.'];
        } else {
            $positions = $results[$role]['totals'];
            $comparison = $positions['market_value'] + ($role === 'credit_lombard' ? $positions['accrued_interest'] : 0);
            if (!$moneyMatch($dossier['amount'], $comparison)) {
                $warnings[] = ['code' => 'dossier_difference', 'role' => $role, 'difference' => round((float) $dossier['amount'] - $comparison, 2),
                    'message' => 'Totale dossier nel Patrimonio diverso dalle posizioni; verificare orari, ratei e perimetro.'];
            }
        }
    }
    $account['portfolio_market_value'] = $sums['market_value'];
    $economic = account_tracker_economic_snapshot($account);
    foreach ($economic['issues'] as $issue) {
        $warnings[] = ['code' => 'account_quadrature', 'message' => $issue, 'difference' => $economic['checks'][$issue] ?? null];
    }
    $results['patrimonio'] = ['status' => 'verified', 'sha256' => $files['patrimonio']['sha256'], 'dossiers' => count($state['dossiers'])];
    return [
        'ok' => true, 'replayed' => false, 'snapshot_date' => $date, 'snapshot_id' => (int) $state['snapshot']['id'],
        'patrimonial_snapshot_id' => (int) $account['id'], 'files' => $results,
        'checks' => ['portfolio' => 'verified', 'account' => 'verified'], 'anomalies' => $warnings,
        'portfolio' => ['positions' => $count] + array_map(static fn($v) => round($v, 2), $sums),
        'account' => array_intersect_key($economic, array_flip(['fineco_total_assets', 'fineco_liquidity', 'accounting_balance',
            'available_balance', 'credit_agreed', 'credit_used', 'credit_available', 'net_liquidity', 'pne', 'pending_operations', 'status'])),
    ];
}

function fineco_batch_import(PDO $pdo, string $date, array $files, ?string $manifest): array
{
    $fingerprint = hash('sha256', implode(':', array_column($files, 'sha256')));
    $existing = fineco_batch_existing($pdo, $date, $fingerprint);
    if ($existing !== null) {
        return $existing;
    }
    if (!account_tracker_schema_ready($pdo) || !account_tracker_accrued_interest_schema_ready($pdo)) {
        throw new FinecoBatchFailure(503, 'schema_not_ready', 'Schema Conto e ratei non pronto per l importazione.');
    }
    $tables = ['pf_snapshots', 'pf_assets', 'pf_snapshot_positions', 'pf_import_jobs', 'pf_internal_transfers',
        'pf_patrimonial_snapshots', 'pf_patrimonial_dossier_values', 'pf_patrimonial_import_jobs', 'pf_fineco_batch_imports'];
    $placeholders = implode(',', array_fill(0, count($tables), '?'));
    $transactional = fineco_batch_query($pdo, "SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND engine = 'InnoDB' AND table_name IN ($placeholders)", $tables)->fetchColumn();
    if ((int) $transactional !== count($tables)) {
        throw new FinecoBatchFailure(503, 'schema_not_transactional', 'Le tabelle di importazione devono usare InnoDB.');
    }
    [$inputs, $warnings] = fineco_batch_parse($date, $files, fineco_batch_manifest($manifest, $date, $files));
    $codes = ['principale' => fineco_portfolio_import_slot('main')['dossier_code'], 'credit_lombard' => fineco_portfolio_import_slot('credit_lombard')['dossier_code']];
    foreach ($codes as $code) {
        if (!(account_tracker_find_dossier($pdo, $code)['is_active'] ?? false)) {
            throw new FinecoBatchFailure(503, 'dossier_not_ready', 'Uno dei dossier di destinazione non e attivo.');
        }
    }
    $name = static fn(string $role): string => 'fineco-' . $role . '-' . $date . '.xls';
    $pdo->beginTransaction();
    try {
        // A strict insert arbitrates concurrent requests, including manual snapshots for this date.
        fineco_batch_query($pdo, 'INSERT INTO pf_snapshots (snapshot_date, source_file_name, notes, total_market_value, total_cost_basis, total_unrealized_pnl)
            VALUES (?, ?, ?, 0, 0, 0)', [$date, $name('principale'), 'Import batch Fineco']);
        $id = (int) $pdo->lastInsertId();
        foreach ($codes as $role => $code) {
            $saved = save_fineco_portfolio_positions($pdo, $inputs[$role]['positions'], $name($role), $date, $code, $id);
            if ($saved['transfer_candidates'] !== []) {
                $warnings[] = ['code' => 'transfer_candidates', 'role' => $role, 'message' => 'Possibili trasferimenti tra dossier da verificare.'];
            }
        }
        save_fineco_patrimony($pdo, $inputs['patrimonio'], $name('patrimonio'), $date, true);
        $state = fineco_batch_read_state($pdo, $date);
        $result = fineco_batch_verify($state, $inputs, $files, $date, $warnings, $codes);
        fineco_batch_query($pdo, 'INSERT INTO pf_fineco_batch_imports (snapshot_date, files_sha256, saved_sha256, response_json) VALUES (?, ?, ?, ?)',
            [$date, $fingerprint, hash('sha256', fineco_batch_json($state)), fineco_batch_json($result)]);
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error instanceof PDOException && in_array((int) ($error->errorInfo[1] ?? 0), [1062, 1205, 1213], true)) {
            $existing = fineco_batch_existing($pdo, $date, $fingerprint);
            if ($existing !== null) {
                return $existing;
            }
        }
        throw $error;
    }
}

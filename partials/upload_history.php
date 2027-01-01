<?php
$importYears = history_year_options(array_column($importHistory, 'snapshot_date'));
$importYear = history_selected_year($_GET['year'] ?? null, $importYears);
$dossierOptions = ['all' => 'Tutti i dossier', 'ordinario' => 'Portafoglio principale'];
if ($accountTrackerEnabled) {
    $dossierOptions += ['credit_lombard' => 'Dossier Credit Lombard', 'patrimonio' => 'Patrimonio Fineco'];
}
foreach ($importHistory as $import) {
    $dossierOptions[$import['dossier']] ??= $import['dossier_name'];
}
$importDossier = $_GET['dossier'] ?? 'all';
if (!is_string($importDossier) || !isset($dossierOptions[$importDossier])) {
    $importDossier = 'all';
}
$statusOptions = ['all' => 'Tutti gli esiti', 'COMPLETED' => 'Completato', 'FAILED' => 'Fallito', 'PENDING' => 'In attesa', 'RUNNING' => 'In corso'];
$importStatus = $_GET['status'] ?? 'all';
if (!is_string($importStatus) || !isset($statusOptions[$importStatus])) {
    $importStatus = 'all';
}
$imports = array_values(array_filter(
    history_rows_for_year($importHistory, 'snapshot_date', $importYear),
    static fn(array $row): bool => ($importDossier === 'all' || $row['dossier'] === $importDossier)
        && ($importStatus === 'all' || $row['status'] === $importStatus)
));
$importPageSize = 25;
$importPages = max(1, (int) ceil(count($imports) / $importPageSize));
$importPage = min($importPages, max(1, filter_var($_GET['import_page'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
$importUrl = static fn(int $page): string => app_base_path() . '/upload.php?' . http_build_query([
    'year' => $importYear, 'dossier' => $importDossier, 'status' => $importStatus, 'import_page' => $page,
]) . '#import-history';
?>
<section class="panel" id="import-history">
    <div class="panel-head"><h2>Registro import Fineco</h2></div>
    <?php if (!$importHistoryAvailable): ?>
        <p>Registro import non disponibile.</p>
    <?php else: ?>
        <form method="get" action="<?= e(app_base_path()) ?>/upload.php#import-history" class="snapshot-page-size history-year-toolbar">
            <?php history_year_select($importYears, $importYear, 'year', 'Anno snapshot'); ?>
            <label>Dossier <select name="dossier">
                <?php foreach ($dossierOptions as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $code === $importDossier ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Esito <select name="status">
                <?php foreach ($statusOptions as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $code === $importStatus ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <button type="submit" class="btn-secondary btn-sm">Filtra</button>
        </form>
        <p class="tiny-note">Import registrati da Portafoglio. Gli errori del comando automatico prima del salvataggio sono indicati nell’esito del comando.</p>
        <?php if (!$imports): ?>
            <p>Nessun import corrisponde ai filtri selezionati.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Data snapshot</th><th>Registrato il</th><th>Dossier</th><th>File</th><th>Esito</th><th>Posizioni</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($imports, ($importPage - 1) * $importPageSize, $importPageSize) as $import): ?>
                        <tr>
                            <td>
                                <?php if ($import['snapshot_id'] !== null): ?>
                                    <a class="btn-link" href="<?= e(app_base_path()) ?>/snapshot.php?id=<?= (int) $import['snapshot_id'] ?>&amp;year=<?= e($importYear) ?>"><?= e((string) $import['snapshot_date']) ?></a>
                                <?php else: ?>
                                    <?= e($import['snapshot_date'] ?? '—') ?>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) $import['imported_at']) ?></td>
                            <td><?= e($import['dossier_name']) ?></td>
                            <td><?= e($import['file_name']) ?></td>
                            <td><?= e($statusOptions[$import['status']] ?? (string) $import['status']) ?></td>
                            <td><?= $import['rows_ok'] !== null && $import['status'] === 'COMPLETED' ? (int) $import['rows_ok'] : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($importPages > 1): ?>
                <nav class="snapshots-pagination snapshots-pagination-bottom" aria-label="Paginazione registro import">
                    <?php if ($importPage > 1): ?><a href="<?= e($importUrl($importPage - 1)) ?>" class="btn-secondary btn-sm">Indietro</a><?php endif; ?>
                    <span>Pagina <?= $importPage ?>/<?= $importPages ?></span>
                    <?php if ($importPage < $importPages): ?><a href="<?= e($importUrl($importPage + 1)) ?>" class="btn-secondary btn-sm">Avanti</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</section>

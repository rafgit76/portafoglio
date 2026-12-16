<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/andamento_data.php';
require_once __DIR__ . '/lib/andamento_extremes.php';

$pageTitle = 'Andamento';
$pdo = db();
$quantityMode = ($_GET['view'] ?? '') === 'quantity';
$andamentoData = andamento_load_data($pdo, true);
$columns = $andamentoData['columns'];
$orderedRows = $andamentoData['rows'];
$assetTypeOptions = [
    'all' => 'Tutti',
    'ETF' => 'ETF',
    'BTP' => 'Obbligazioni',
    'AZIONE' => 'Azioni',
    'PAC' => 'Fondi PAC',
];
$quickFilterLabels = ['ETF' => 'ETF', 'AZIONE' => 'Azioni', 'BTP' => 'BTP', 'PAC' => 'PAC'];
$typeSummary = andamento_latest_type_summary($orderedRows, $columns);
$requestedAssetType = $_GET['asset_type'] ?? 'all';
$selectedAssetType = is_string($requestedAssetType) && isset($assetTypeOptions[$requestedAssetType])
    ? $requestedAssetType : 'all';
$showFormerTitles = ($_GET['include_former'] ?? '') === '1';
$formerTitleCount = 0;
if (!$quantityMode) {
    if ($selectedAssetType !== 'all') {
        $columns = array_values(array_filter(
            $columns,
            static fn(array $column): bool => (string) $column['asset_type'] === $selectedAssetType
        ));
    }
    $heldColumns = andamento_held_columns($orderedRows, $columns);
    $formerTitleCount = count($columns) - count($heldColumns);
    if (!$showFormerTitles) {
        $columns = $heldColumns;
    }
}
$andamentoFilterQuery = static fn(array $params): string => http_build_query(
    $params + ($showFormerTitles ? ['include_former' => '1'] : [])
);

$assetTypeOrder = [
    'AZIONE' => 1,
    'ETF' => 2,
    'PAC' => 3,
];

foreach ($columns as &$column) {
    $type = (string) $column['asset_type'];
    $column['sort_weight'] = $assetTypeOrder[$type] ?? 99;

    $name = trim((string) $column['name']);
    $ticker = trim((string) ($column['ticker'] ?? ''));
    $isin = trim((string) ($column['isin'] ?? ''));

    if ($ticker !== '' && $ticker !== '-') {
        $column['label'] = $name . ' (' . $ticker . ')';
        $column['short_label'] = $ticker;
    } elseif ($isin !== '') {
        $column['label'] = $name . ' (' . $isin . ')';
        $column['short_label'] = mb_strimwidth($name, 0, 14, '...');
    } else {
        $column['label'] = $name;
        $column['short_label'] = mb_strimwidth($name, 0, 14, '...');
    }
    if ($type === 'BTP' && $name !== '') {
        $column['short_label'] = $name;
    }
}
unset($column);

$formatQuantity = static function (float $value): string {
    $formatted = number_format($value, 6, ',', '.');
    $formatted = rtrim($formatted, '0');
    $formatted = rtrim($formatted, ',');
    return $formatted === '' ? '0' : $formatted;
};
$formatMoney = static fn(float $value): string => 'EUR ' . number_format($value, 2, ',', '.');
if ($quantityMode) {
    require_once __DIR__ . '/lib/andamento_quantity_history.php';
    $quantityChanges = andamento_quantity_history($orderedRows, $columns);
    $pageTitle = 'Storico quantita';
    include __DIR__ . '/partials/header.php';
    include __DIR__ . '/partials/andamento_quantity_history.php';
    include __DIR__ . '/partials/footer.php';
    exit;
}
$maxMarketByAsset = [];
$maxPnlByAsset = [];
$maxPnlDateByAsset = [];
$minMarketByAsset = [];
$minPnlByAsset = [];
$assetExtremes = andamento_extremes($orderedRows, $columns);

foreach ($columns as $column) {
    $assetId = (int) $column['id'];
    $maxMarketByAsset[$assetId] = $assetExtremes[$assetId]['market_value']['max']['value'] ?? null;
    $minMarketByAsset[$assetId] = $assetExtremes[$assetId]['market_value']['min']['value'] ?? null;
    $maxPnlByAsset[$assetId] = $assetExtremes[$assetId]['unrealized_pnl']['max']['value'] ?? null;
    $minPnlByAsset[$assetId] = $assetExtremes[$assetId]['unrealized_pnl']['min']['value'] ?? null;
    $maxPnlDateByAsset[$assetId] = $assetExtremes[$assetId]['unrealized_pnl']['max']['dates'][0] ?? null;
}

if (($_GET['export'] ?? '') === 'xlsx') {
    if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
        http_response_code(500);
        exit('PhpSpreadsheet non disponibile. Esegui composer install e carica vendor/.');
    }

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $spreadsheet->getProperties()
        ->setCreator('Portfolio Investimenti')
        ->setTitle('Andamento storico per titolo')
        ->setSubject('Storico snapshot portafoglio');

    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Andamento');

    $generatedAt = (new DateTimeImmutable('now'))->format('Y-m-d H:i');
    $sheet->setCellValue('A1', 'Andamento storico per titolo');
    $sheet->setCellValue('A2', 'Generato il ' . $generatedAt . ' - Strumenti: ' . $assetTypeOptions[$selectedAssetType] . ' - Snapshot: ' . count($orderedRows) . ' - Titoli: ' . count($columns) . ' - ' . ($showFormerTitles ? 'Storico incluso' : 'Solo in portafoglio'));

    $headerRow = 4;
    $metricRow = 5;
    $sheet->setCellValue('A' . $headerRow, 'DATA');
    $sheet->mergeCells('A' . $headerRow . ':A' . $metricRow);

    $columnIndex = 2;
    foreach ($columns as $column) {
        $startColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex);
        $endColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 2);
        $sheet->mergeCells($startColumn . $headerRow . ':' . $endColumn . $headerRow);
        $sheet->setCellValue($startColumn . $headerRow, $column['label']);
        $sheet->setCellValue($startColumn . $metricRow, 'QTA');
        $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . $metricRow, 'VAL');
        $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 2) . $metricRow, 'P/L');
        $columnIndex += 3;
    }

    $dataRow = 6;
    foreach (array_reverse($orderedRows) as $row) {
        $sheet->setCellValue('A' . $dataRow, $row['snapshot_date']);
        $columnIndex = 2;

        foreach ($columns as $column) {
            $value = $row['values'][(int) $column['id']] ?? null;
            if ($value !== null) {
                $sheet->setCellValueExplicit(
                    \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex) . $dataRow,
                    (float) $value['quantity'],
                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC
                );
                $sheet->setCellValueExplicit(
                    \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . $dataRow,
                    (float) $value['market_value'],
                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC
                );
                $sheet->setCellValueExplicit(
                    \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 2) . $dataRow,
                    (float) $value['unrealized_pnl'],
                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC
                );
            }
            $columnIndex += 3;
        }

        $dataRow++;
    }

    $lastColumnIndex = max(1, 1 + count($columns) * 3);
    $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColumnIndex);
    $lastDataRow = max($metricRow, $dataRow - 1);

    $sheet->mergeCells('A1:' . $lastColumn . '1');
    $sheet->mergeCells('A2:' . $lastColumn . '2');
    $sheet->freezePane('B6');
    $sheet->setAutoFilter('A' . $metricRow . ':' . $lastColumn . $lastDataRow);

    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $sheet->getStyle('A2')->getFont()->setSize(10)->getColor()->setARGB('FF647681');
    $sheet->getStyle('A' . $headerRow . ':' . $lastColumn . $metricRow)->getFont()->setBold(true);
    $sheet->getStyle('A' . $headerRow . ':' . $lastColumn . $metricRow)
        ->getFill()
        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
        ->getStartColor()
        ->setARGB('FFE7F0F4');
    $sheet->getStyle('A' . $headerRow . ':' . $lastColumn . $lastDataRow)
        ->getBorders()
        ->getAllBorders()
        ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)
        ->getColor()
        ->setARGB('FFD8E2E8');

    for ($i = 2; $i <= $lastColumnIndex; $i += 3) {
        $qtyColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
        $valColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        $pnlColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 2);
        $sheet->getStyle($qtyColumn . '6:' . $qtyColumn . $lastDataRow)->getNumberFormat()->setFormatCode('#,##0.######');
        $sheet->getStyle($valColumn . '6:' . $valColumn . $lastDataRow)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle($pnlColumn . '6:' . $pnlColumn . $lastDataRow)->getNumberFormat()->setFormatCode('#,##0.00');
    }

    $sheet->getColumnDimension('A')->setWidth(12);
    for ($i = 2; $i <= $lastColumnIndex; $i++) {
        $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i))->setWidth(12);
    }

    $filename = 'andamento_portafoglio_' . (new DateTimeImmutable('now'))->format('Ymd_His') . '.xlsx';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}

include __DIR__ . '/partials/header.php';
?>
<section class="panel">
    <div class="panel-head andamento-page-header">
        <div>
            <h2>Andamento storico per titolo</h2>
            <p class="tiny-note">Tabella unica ordinabile. Un click su una colonna la ordina in modo crescente o decrescente. Categoria: <?= e($assetTypeOptions[$selectedAssetType]) ?>.</p>
            <form class="andamento-type-filter" method="get" action="<?= e(app_base_path()) ?>/andamento.php">
                <label for="andamentoAssetType">Strumenti</label>
                <select id="andamentoAssetType" name="asset_type" onchange="this.form.requestSubmit()">
                    <?php foreach ($assetTypeOptions as $typeCode => $typeLabel): ?>
                        <option value="<?= e($typeCode) ?>"<?= $selectedAssetType === $typeCode ? ' selected' : '' ?>><?= e($typeLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="andamento-include-former">
                    <input type="checkbox" name="include_former" value="1"<?= $showFormerTitles ? ' checked' : '' ?> onchange="this.form.requestSubmit()">
                    <span>Mostra anche i titoli non pi&ugrave; in portafoglio</span>
                </label>
                <button class="btn-secondary btn-sm" type="submit">Applica</button>
            </form>
            <?php if ($formerTitleCount > 0): ?>
                <p class="tiny-note andamento-former-count"><?= $formerTitleCount ?> <?= $formerTitleCount === 1 ? 'titolo storico' : 'titoli storici' ?> <?= $showFormerTitles ? ($formerTitleCount === 1 ? 'visibile' : 'visibili') : ($formerTitleCount === 1 ? 'nascosto' : 'nascosti') ?> nella categoria selezionata.</p>
            <?php endif; ?>
        </div>
        <div class="andamento-hero-actions"><span class="muted-small">Snapshot: <?= count($orderedRows) ?> | Titoli: <?= count($columns) ?> | Colonne dati: <?= count($columns) * 3 ?></span>
            <a class="btn btn-secondary" href="<?= e(app_base_path()) ?>/andamento.php?view=quantity">Storico quantit&agrave;</a></div>
    </div>
    <div class="andamento-quick-filters">
        <p class="tiny-note">
            <?php if ($typeSummary['snapshot_date'] === null): ?>
                Nessuno snapshot disponibile per il riepilogo.
            <?php else: ?>
                Titoli e valore di mercato dell&#39;ultimo snapshot:
                <time datetime="<?= e($typeSummary['snapshot_date']) ?>"><?= e((new DateTimeImmutable($typeSummary['snapshot_date']))->format('d/m/Y')) ?></time><?= $typeSummary['types'] === [] ? ' (nessuna posizione)' : '' ?>.
            <?php endif; ?>
        </p>
        <nav class="andamento-filter-tiles" aria-label="Filtri rapidi per strumento">
            <?php foreach ($quickFilterLabels as $type => $label):
                $summary = $typeSummary['types'][$type] ?? ['count' => 0, 'market_value' => 0.0];
                $count = $summary['count'];
                ?>
                <a class="andamento-filter-tile" href="<?= e(app_base_path()) ?>/andamento.php?<?= e($andamentoFilterQuery(['asset_type' => $type])) ?>"<?= $selectedAssetType === $type ? ' aria-current="true"' : '' ?>>
                    <span class="andamento-filter-tile-label"><?= e($label) ?></span>
                    <span class="andamento-filter-tile-count"><?= number_format($count, 0, ',', '.') ?> <?= $count === 1 ? 'titolo' : 'titoli' ?></span>
                    <strong class="andamento-filter-tile-value"><?= $typeSummary['types'] !== [] ? e($formatMoney($summary['market_value'])) : 'N/D' ?></strong>
                </a>
            <?php endforeach; ?>
        </nav>
    </div>
</section>

<?php if ($orderedRows && $columns): ?>
    <?php include __DIR__ . '/partials/andamento_extremes.php'; ?>
<?php endif; ?>

<section class="panel">
    <?php if (!$orderedRows): ?>
        <p>Dati insufficienti per costruire l'andamento. Servono snapshot con posizioni salvate.</p>
    <?php elseif (!$columns && $formerTitleCount > 0): ?>
        <p>Nessun titolo della categoria selezionata in portafoglio nell'ultimo snapshot. Attiva il filtro per mostrare i titoli storici.</p>
    <?php elseif (!$columns): ?>
        <p>Nessun titolo della categoria selezionata negli snapshot disponibili.</p>
    <?php else: ?>
        <div class="andamento-toolbar">
            <span class="tiny-note">Ordina cliccando l'intestazione della colonna. Le evidenziazioni MIN/MAX restano solo su VAL e P/L.</span>
            <div class="andamento-controls">
                <label class="andamento-page-size">
                    <span>Righe</span>
                    <select id="andamentoPageSize">
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                        <option value="all">Tutto</option>
                    </select>
                </label>
                <div class="andamento-pagination" id="andamentoPager"></div>
            </div>
        </div>

        <div class="andamento-table-wrap">
            <table class="andamento-table" id="andamentoTable">
                <thead>
                    <tr>
                        <th class="sticky-col sortable andamento-date-head" data-sort-type="date" rowspan="2">DATA</th>
                        <?php foreach ($columns as $column): ?>
                            <th
                                class="andamento-heading-group asset-group-end"
                                colspan="3"
                                title="<?= e($column['label']) ?> - <?= e($column['asset_type']) ?>"
                            >
                                <a class="andamento-heading-title andamento-heading-link<?= $column['asset_type'] === 'BTP' ? ' andamento-heading-bond' : '' ?>" href="<?= e(app_base_path()) ?>/asset.php?id=<?= (int) $column['id'] ?>"><?= e($column['short_label']) ?></a>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <?php foreach ($columns as $column): ?>
                            <th
                                class="andamento-heading-cell andamento-heading-cell-qty sortable"
                                data-sort-type="number"
                                title="<?= e($column['label']) ?> - Quantita - <?= e($column['asset_type']) ?>"
                            >
                                <div class="andamento-heading-metric">QTA</div>
                            </th>
                            <th
                                class="andamento-heading-cell sortable"
                                data-sort-type="number"
                                title="<?= e($column['label']) ?> - Valore di mercato - <?= e($column['asset_type']) ?>"
                            >
                                <div class="andamento-heading-metric">VAL</div>
                            </th>
                            <th
                                class="andamento-heading-cell andamento-heading-cell-pl asset-group-end sortable"
                                data-sort-type="number"
                                title="<?= e($column['label']) ?> - Profit/Loss - <?= e($column['asset_type']) ?>"
                            >
                                <div class="andamento-heading-metric">P/L</div>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orderedRows as $row): ?>
                        <?php
                        $dateLabel = $row['snapshot_date'];
                        try {
                            $dateLabel = (new DateTimeImmutable($row['snapshot_date']))->format('Y-m-d');
                        } catch (Throwable $e) {
                            $dateLabel = (string) $row['snapshot_date'];
                        }
                        ?>
                        <tr>
                            <td class="sticky-col date-cell" data-sort-value="<?= e($row['snapshot_date']) ?>"><?= e($dateLabel) ?></td>
                            <?php foreach ($columns as $column): ?>
                                <?php $value = $row['values'][(int) $column['id']] ?? null; ?>
                                <?php
                                $assetId = (int) $column['id'];
                                $isMaxMarket = $value !== null
                                    && $maxMarketByAsset[$assetId] !== null
                                    && abs((float) $value['market_value'] - (float) $maxMarketByAsset[$assetId]) < 0.00001;
                                $isMaxPnl = $value !== null
                                    && $maxPnlByAsset[$assetId] !== null
                                    && abs((float) $value['unrealized_pnl'] - (float) $maxPnlByAsset[$assetId]) < 0.00001;
                                $isMinMarket = $value !== null
                                    && $minMarketByAsset[$assetId] !== null
                                    && abs((float) $value['market_value'] - (float) $minMarketByAsset[$assetId]) < 0.00001;
                                $isMinPnl = $value !== null
                                    && $minPnlByAsset[$assetId] !== null
                                    && abs((float) $value['unrealized_pnl'] - (float) $minPnlByAsset[$assetId]) < 0.00001;
                                $maxCellInlineStyle = 'background:#dff6e7 !important; border:2px solid #3cb66a !important; color:#0d5f31 !important;';
                                $minCellInlineStyle = 'background:#ffe7ea !important; border:2px solid #d35568 !important; color:#972036 !important;';
                                $marketCellStyle = $isMaxMarket ? $maxCellInlineStyle : (($isMinMarket && !$isMaxMarket) ? $minCellInlineStyle : '');
                                $pnlCellStyle = $isMaxPnl ? $maxCellInlineStyle : (($isMinPnl && !$isMaxPnl) ? $minCellInlineStyle : '');
                                $pnlTooltip = '';
                                if ($value !== null && $maxPnlByAsset[$assetId] !== null) {
                                    $currentPnl = (float) $value['unrealized_pnl'];
                                    $maxPnl = (float) $maxPnlByAsset[$assetId];
                                    $distanceFromMax = max(0.0, $maxPnl - $currentPnl);
                                    $distancePct = abs($maxPnl) > 0.00001 ? ($distanceFromMax / abs($maxPnl)) * 100 : null;
                                    $maxPnlDate = $maxPnlDateByAsset[$assetId] ?: 'data non disponibile';

                                    if ($distanceFromMax < 0.00001) {
                                        $pnlTooltip = 'P/L massimo storico raggiunto: ' . $formatMoney($maxPnl) . ' il ' . $maxPnlDate . '.';
                                    } else {
                                        $pnlTooltip = 'Massimo P/L: ' . $formatMoney($maxPnl) . ' il ' . $maxPnlDate . '. Distanza dal massimo: ' . $formatMoney($distanceFromMax);
                                        if ($distancePct !== null) {
                                            $pnlTooltip .= ' (' . number_format($distancePct, 2, ',', '.') . '%).';
                                        } else {
                                            $pnlTooltip .= '.';
                                        }
                                    }
                                }
                                ?>
                                <td
                                    class="mono-cell mono-cell-qty"
                                    data-sort-value="<?= $value === null ? '' : e(number_format((float) $value['quantity'], 8, '.', '')) ?>"
                                >
                                    <?php if ($value === null): ?>
                                        -
                                    <?php else: ?>
                                        <div class="cell-main-value"><?= e($formatQuantity((float) $value['quantity'])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td
                                    class="mono-cell<?= $isMaxMarket ? ' cell-max-hit' : '' ?><?= (!$isMaxMarket && $isMinMarket) ? ' cell-min-hit' : '' ?>"
                                    data-sort-value="<?= $value === null ? '' : e(number_format((float) $value['market_value'], 8, '.', '')) ?>"
                                    <?= $marketCellStyle !== '' ? 'style="' . e($marketCellStyle) . '"' : '' ?>
                                >
                                    <?php if ($value === null): ?>
                                        -
                                    <?php else: ?>
                                        <div class="cell-main-value"<?= $marketCellStyle !== '' ? ' style="color:inherit !important;"' : '' ?>><?= number_format((float) $value['market_value'], 2, ',', '.') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td
                                    class="mono-cell mono-cell-pl asset-group-end<?= $isMaxPnl ? ' cell-max-hit' : '' ?><?= (!$isMaxPnl && $isMinPnl) ? ' cell-min-hit' : '' ?>"
                                    data-sort-value="<?= $value === null ? '' : e(number_format((float) $value['unrealized_pnl'], 8, '.', '')) ?>"
                                    <?= $pnlCellStyle !== '' ? 'style="' . e($pnlCellStyle) . '"' : '' ?>
                                    <?= $pnlTooltip !== '' ? 'title="' . e($pnlTooltip) . '"' : '' ?>
                                >
                                    <?php if ($value === null): ?>
                                        -
                                    <?php else: ?>
                                        <div class="cell-main-value"<?= $pnlCellStyle !== '' ? ' style="color:inherit !important;"' : '' ?>><?= number_format((float) $value['unrealized_pnl'], 2, ',', '.') ?></div>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="andamento-pagination andamento-pagination-bottom" id="andamentoPagerBottom"></div>

        <div class="andamento-export-actions">
            <a class="btn export-btn export-btn-excel" href="<?= e(app_base_path()) ?>/andamento.php?<?= e($andamentoFilterQuery(['export' => 'xlsx', 'asset_type' => $selectedAssetType])) ?>">
                <span class="export-file-icon" aria-hidden="true">XLS</span>
                <span>Esporta Excel</span>
            </a>
            <button type="button" class="btn export-btn export-btn-pdf" id="andamentoPrintButton">
                <span class="export-file-icon" aria-hidden="true">PDF</span>
                <span>Stampa PDF</span>
            </button>
        </div>
    <?php endif; ?>
</section>

<?php if ($orderedRows && $columns): ?>
<script>
(() => {
    const table = document.getElementById('andamentoTable');
    if (!table) return;

    const headers = Array.from(table.querySelectorAll('thead th.sortable'));
    const tbody = table.querySelector('tbody');
    const pageSizeSelect = document.getElementById('andamentoPageSize');
    const pager = document.getElementById('andamentoPager');
    const pagerBottom = document.getElementById('andamentoPagerBottom');
    const storageKey = 'portfolio.andamento.pageSize';
    let allRows = Array.from(tbody.querySelectorAll('tr'));
    let currentIndex = 0;
    let currentDirection = 'asc';
    let currentPage = 1;
    let pageSize = localStorage.getItem(storageKey) || '25';

    const parseValue = (value, type) => {
        if (type === 'number') {
            return value === '' ? Number.NEGATIVE_INFINITY : Number(value);
        }
        return value;
    };

    const pageSizeValue = () => pageSize === 'all' ? allRows.length : Number(pageSize);

    const pageCount = () => {
        const size = pageSizeValue();
        return size <= 0 ? 1 : Math.max(1, Math.ceil(allRows.length / size));
    };

    const updateHeaderState = () => {
        headers.forEach((header, index) => {
            header.classList.remove('sort-asc', 'sort-desc');
            if (index === currentIndex) {
                header.classList.add(currentDirection === 'asc' ? 'sort-asc' : 'sort-desc');
            }
        });
    };

    const buildPagerContent = (target) => {
        if (!target) return;

        const totalPages = pageCount();
        currentPage = Math.min(Math.max(1, currentPage), totalPages);
        const size = pageSizeValue();
        const start = allRows.length === 0 ? 0 : ((currentPage - 1) * size) + 1;
        const end = pageSize === 'all' ? allRows.length : Math.min(allRows.length, currentPage * size);

        target.replaceChildren();

        const summary = document.createElement('span');
        summary.className = 'andamento-page-summary';
        summary.textContent = pageSize === 'all'
            ? `Tutto lo storico (${allRows.length} righe)`
            : `Righe ${start}-${end} di ${allRows.length}`;
        target.appendChild(summary);

        if (pageSize === 'all' || totalPages <= 1) {
            return;
        }

        const prev = document.createElement('button');
        prev.type = 'button';
        prev.className = 'btn-secondary btn-sm';
        prev.textContent = 'Indietro';
        prev.disabled = currentPage <= 1;
        prev.addEventListener('click', () => {
            currentPage = Math.max(1, currentPage - 1);
            renderTable();
        });

        const pageLabel = document.createElement('span');
        pageLabel.className = 'andamento-page-count';
        pageLabel.textContent = `Pagina ${currentPage}/${totalPages}`;

        const next = document.createElement('button');
        next.type = 'button';
        next.className = 'btn-secondary btn-sm';
        next.textContent = 'Avanti';
        next.disabled = currentPage >= totalPages;
        next.addEventListener('click', () => {
            currentPage = Math.min(totalPages, currentPage + 1);
            renderTable();
        });

        target.append(prev, pageLabel, next);
    };

    const renderTable = () => {
        const size = pageSizeValue();
        const totalPages = pageCount();
        currentPage = Math.min(Math.max(1, currentPage), totalPages);
        const startIndex = pageSize === 'all' ? 0 : (currentPage - 1) * size;
        const visibleRows = pageSize === 'all' ? allRows : allRows.slice(startIndex, startIndex + size);

        tbody.replaceChildren(...visibleRows);
        buildPagerContent(pager);
        buildPagerContent(pagerBottom);
    };

    const sortTable = (index, direction) => {
        const type = headers[index].dataset.sortType || 'text';

        allRows.sort((rowA, rowB) => {
            const cellA = rowA.children[index];
            const cellB = rowB.children[index];
            const valueA = parseValue(cellA?.dataset.sortValue ?? cellA?.textContent.trim() ?? '', type);
            const valueB = parseValue(cellB?.dataset.sortValue ?? cellB?.textContent.trim() ?? '', type);

            if (valueA < valueB) {
                return direction === 'asc' ? -1 : 1;
            }
            if (valueA > valueB) {
                return direction === 'asc' ? 1 : -1;
            }
            return 0;
        });

        currentIndex = index;
        currentDirection = direction;
        currentPage = 1;
        updateHeaderState();
        renderTable();
    };

    headers.forEach((header, index) => {
        header.addEventListener('click', () => {
            const nextDirection = currentIndex === index && currentDirection === 'asc' ? 'desc' : 'asc';
            sortTable(index, nextDirection);
        });
    });

    if (pageSizeSelect) {
        const allowedPageSizes = Array.from(pageSizeSelect.options).map((option) => option.value);
        if (!allowedPageSizes.includes(pageSize)) {
            pageSize = '25';
        }
        pageSizeSelect.value = pageSize;
        pageSizeSelect.addEventListener('change', () => {
            pageSize = pageSizeSelect.value;
            localStorage.setItem(storageKey, pageSize);
            currentPage = 1;
            renderTable();
        });
    }

    sortTable(0, 'desc');

    document.getElementById('andamentoPrintButton')?.addEventListener('click', () => {
        const previousPageSize = pageSize;
        const previousPage = currentPage;
        let restored = false;

        const restoreView = () => {
            if (restored) return;
            restored = true;
            pageSize = previousPageSize;
            currentPage = previousPage;
            renderTable();
            window.removeEventListener('afterprint', restoreView);
        };

        pageSize = 'all';
        currentPage = 1;
        renderTable();
        window.addEventListener('afterprint', restoreView);
        window.print();
        setTimeout(restoreView, 1200);
    });
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/partials/footer.php'; ?>

<?php
$annualDates = array_merge(array_column($portfolioHistory, 'snapshot_date'), array_column($economicHistory, 'snapshot_date'));
$annualYears = history_year_options($annualDates);
if ($annualYears === []) {
    return;
}

$annualLatest = max($annualDates);
$annualA = in_array($_GET['annual_a'] ?? null, $annualYears, true) ? $_GET['annual_a'] : $annualYears[0];
$annualOthers = array_values(array_diff($annualYears, [$annualA]));
$annualB = in_array($_GET['annual_b'] ?? null, $annualOthers, true) ? $_GET['annual_b'] : ($annualOthers[0] ?? null);
$months = [1 => 'Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];
$annualMonth = filter_var($_GET['annual_month'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]])
    ?: (int) substr($annualLatest, 5, 2);
$annualDay = filter_var($_GET['annual_day'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]])
    ?: (int) substr($annualLatest, 8, 2);
$annualDay = (int) substr(dashboard_annual_cutoff('2000', $annualMonth, $annualDay), -2);
$comparisonYears = $annualB === null ? [$annualA] : [$annualA, $annualB];
$annualSections = $annualB === null ? [] : ['Stesso giorno e mese' => [$annualMonth, $annualDay]];
$annualSections['Riepilogo di fine anno'] = [12, 31];
$annualDateLabel = static fn(string $date): string => (new DateTimeImmutable($date))->format('d/m/Y');
$annualMoney = static fn(?float $value): string => $value === null ? 'N/D' : 'EUR ' . number_format($value, 2, ',', '.');
?>
<section class="panel" id="confronto-annuale">
    <div class="panel-head"><h2>Confronto anno su anno</h2></div>
    <form method="get" action="<?= e(app_base_path()) ?>/dashboard.php#confronto-annuale" class="snapshot-page-size history-year-toolbar">
        <input type="hidden" name="year" value="<?= e($year) ?>">
        <input type="hidden" name="period" value="<?= e($period) ?>">
        <input type="hidden" name="pne_year" value="<?= e($pneYear) ?>">
        <input type="hidden" name="pne_period" value="<?= e($pnePeriod) ?>">
        <label>Anno A <select name="annual_a">
            <?php foreach ($annualYears as $option): ?><option value="<?= e($option) ?>"<?= $option === $annualA ? ' selected' : '' ?>><?= e($option) ?></option><?php endforeach; ?>
        </select></label>
        <?php if ($annualB !== null): ?>
            <label>Anno B <select name="annual_b">
                <?php foreach ($annualYears as $option): ?><option value="<?= e($option) ?>"<?= $option === $annualB ? ' selected' : '' ?>><?= e($option) ?></option><?php endforeach; ?>
            </select></label>
            <label>Giorno <input type="number" name="annual_day" min="1" max="31" size="2" value="<?= $annualDay ?>"></label>
            <label>Mese <select name="annual_month">
                <?php foreach ($months as $number => $label): ?><option value="<?= $number ?>"<?= $number === $annualMonth ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select></label>
            <button type="submit" class="btn-secondary btn-sm">Confronta anni</button>
        <?php endif; ?>
    </form>
    <?php if ($annualB === null): ?>
        <p class="tiny-note">Il confronto sarà disponibile quando ci saranno rilevazioni in almeno due anni.</p>
    <?php endif; ?>
    <p class="tiny-note">Per ciascun valore si usa l’ultima rilevazione dello stesso anno entro la data indicata. La data effettiva compare sotto l’importo.</p>
    <?php foreach ($annualSections as $heading => [$month, $day]): ?>
        <?php
        $columns = [];
        foreach ($comparisonYears as $comparisonYear) {
            $cutoff = dashboard_annual_cutoff($comparisonYear, $month, $day);
            $columns[] = ['cutoff' => $cutoff, 'values' => dashboard_annual_values($portfolioHistory, $economicHistory, $cutoff)];
        }
        ?>
        <h3><?= e($heading) ?></h3>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Indicatore</th>
                    <?php foreach ($columns as $column): ?><th>Al <?= e($annualDateLabel($column['cutoff'])) ?></th><?php endforeach; ?>
                    <?php if ($annualB !== null): ?><th>Variazione A−B</th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach (['market' => 'Valore di mercato del portafoglio', 'pne' => 'Patrimonio netto economico', 'liquidity' => 'Liquidità economica netta'] as $metric => $label): ?>
                    <tr><th scope="row"><?= e($label) ?></th>
                        <?php foreach ($columns as $column): $entry = $column['values'][$metric]; ?>
                            <td><?= e($annualMoney($entry['value'])) ?>
                                <?php if ($entry['date'] !== null): ?><br><span class="tiny-note"><?= e($annualDateLabel($entry['date'])) ?></span><?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <?php if ($annualB !== null): ?>
                            <?php
                            $a = $columns[0]['values'][$metric]['value'];
                            $b = $columns[1]['values'][$metric]['value'];
                            $delta = $a !== null && $b !== null ? round($a - $b, 2) : null;
                            ?>
                            <td class="<?= $delta < 0 ? 'neg' : ($delta > 0 ? 'pos' : '') ?>"><?= e($annualMoney($delta)) ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endforeach; ?>
</section>

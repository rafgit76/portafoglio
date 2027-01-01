<?php

require_once __DIR__ . '/../lib/dashboard_annual.php';
require_once __DIR__ . '/../lib/upload_history.php';
require_once __DIR__ . '/../lib/ai_report.php';

function require_annual_check(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

$portfolio = [
    ['snapshot_date' => '2025-12-31', 'total_market_value' => '100'],
    ['snapshot_date' => '2026-02-28', 'total_market_value' => '200'],
    ['snapshot_date' => '2026-03-01', 'total_market_value' => '300'],
];
$economic = [
    ['snapshot_date' => '2026-02-27', 'economic' => ['pne' => 216.0, 'net_liquidity' => 16.0]],
    ['snapshot_date' => '2026-03-01', 'economic' => ['pne' => null, 'net_liquidity' => null]],
];
require_annual_check(dashboard_annual_cutoff('2026', 2, 29) === '2026-02-28', 'Cutoff di febbraio in anno non bisestile.');
require_annual_check(dashboard_annual_cutoff('2028', 2, 29) === '2028-02-29', 'Il 29 febbraio resta disponibile negli anni bisestili.');
require_annual_check(dashboard_annual_observation($portfolio, '2026-02-01') === null, 'Non risalire all’anno precedente.');
$annual = dashboard_annual_values($portfolio, $economic, '2026-02-28');
require_annual_check($annual['market']['value'] === 200.0 && $annual['pne'] === ['value' => 216.0, 'date' => '2026-02-27'], 'Ogni indicatore usa la propria rilevazione.');
$closing = dashboard_annual_values($portfolio, $economic, '2026-12-31');
require_annual_check($closing['market']['date'] === '2026-03-01' && $closing['pne']['value'] === null, 'Chiusura con data osservata e PNE mancante.');

$reports = [
    ['id' => 'review', 'generated_at' => '2027-01-03T08:00:00+01:00', 'date_from' => '2026-01-01', 'date_to' => '2026-12-31'],
    ['id' => 'across', 'generated_at' => '2027-01-04T08:00:00+01:00', 'date_from' => '2026-12-30', 'date_to' => '2027-01-03'],
    ['id' => 'old', 'generated_at' => '2026-12-20T08:00:00+01:00', 'date_to' => '2026-12-19'],
    ['id' => 'unknown', 'generated_at' => '2027-01-04T09:00:00+01:00'],
];
$filtered = ai_report_archive_year_filter($reports, '2027', '2026');
require_annual_check(array_column($filtered['reports'], 'id') === ['review', 'across'], 'Anno di generazione e di riferimento combinati.');
require_annual_check(array_column(ai_report_archive_year_filter($reports, 'all', '2027')['reports'], 'id') === ['across'], 'Un periodo a cavallo dei due anni compare in entrambi.');
require_annual_check(count(ai_report_archive_year_filter($reports, null, '2026')['reports']) === 3, 'Il filtro periodo da solo include gli altri anni di generazione.');
require_annual_check(count(ai_report_archive_year_filter($reports, 'all', 'all')['reports']) === 4, 'Archivio completo include i report senza periodo.');

require_annual_check(upload_history_snapshot_date('dossier-credit-lombard_20261231_0800.xls') === '2026-12-31', 'Ripristino data del nome manuale.');
require_annual_check(upload_history_snapshot_date('fineco-patrimonio-2027-01-02.xls') === '2027-01-02', 'Ripristino data del nome batch.');
require_annual_check(upload_history_snapshot_date('diverso_20270102.xls') === null, 'Ignorare il nome originale arbitrario.');
require_annual_check(upload_history_snapshot_date('portafoglio-principale_20270231_0800.csv') === null, 'Ignorare una data impossibile.');

echo "OK: confronto annuale, periodi dei report e date del registro import.\n";

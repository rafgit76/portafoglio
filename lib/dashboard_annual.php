<?php

require_once __DIR__ . '/history_year.php';

function dashboard_annual_cutoff(string $year, int $month, int $day): string
{
    $monthStart = new DateTimeImmutable(sprintf('%s-%02d-01', $year, $month));
    return sprintf('%s-%02d-%02d', $year, $month, min($day, (int) $monthStart->format('t')));
}

function dashboard_annual_observation(array $history, string $cutoff): ?array
{
    $start = substr($cutoff, 0, 4) . '-01-01';
    // Both dashboard series are ordered from oldest to newest.
    for ($i = count($history) - 1; $i >= 0; --$i) {
        $row = $history[$i];
        if ($row['snapshot_date'] < $start) {
            break;
        }
        if ($row['snapshot_date'] <= $cutoff) {
            return $row;
        }
    }
    return null;
}

function dashboard_annual_values(array $portfolioHistory, array $economicHistory, string $cutoff): array
{
    $portfolio = dashboard_annual_observation($portfolioHistory, $cutoff);
    $wealth = dashboard_annual_observation($economicHistory, $cutoff);
    $economic = $wealth['economic'] ?? [];
    return [
        'market' => ['value' => isset($portfolio['total_market_value']) ? (float) $portfolio['total_market_value'] : null, 'date' => $portfolio['snapshot_date'] ?? null],
        'pne' => ['value' => $economic['pne'] ?? null, 'date' => $wealth['snapshot_date'] ?? null],
        'liquidity' => ['value' => $economic['net_liquidity'] ?? null, 'date' => $wealth['snapshot_date'] ?? null],
    ];
}

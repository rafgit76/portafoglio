<?php

if (PHP_SAPI !== 'cli' || $argc !== 5) { exit(1); }
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

[$script, $download, $day, $time, $variant] = $argv;
$folder = "$download/Export_Fineco_{$day}_$time";
mkdir($folder);
$save = static function (string $file, array $rows): void {
    $book = new Spreadsheet();
    $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
    (new Xls($book))->save($file);
    $book->disconnectWorksheets();
};
$items = [];
$head = ['Titolo', 'ISIN', 'Simbolo', 'Strumento', '', 'Valuta', 'Quantita', 'P.zo medio di carico', '',
    'Valore di carico', 'P.zo di mercato', '', 'Valore di mercato euro', 'Var euro', 'Var %', '', 'Rateo'];
foreach (['principale' => 'Portafoglio_Principale', 'credit_lombard' => 'Portafoglio_Credit_Lombard', 'patrimonio' => 'Patrimonio'] as $role => $label) {
    $file = "Fineco_{$label}_{$day}_$time.xls";
    if ($role === 'patrimonio') {
        $date = (new DateTimeImmutable($day))->format('d/m/Y');
        $rows = [["Patrimonio complessivo aggiornato al $date"]];
        foreach (['Patrimonio totale' => 3010, 'Totale liquidita' => 900, 'Saldo contabile' => -100, 'Saldo disponibile' => 900,
            'Liquidita prenotata' => 0, 'Totale Multicurrency' => 0, 'Fido accordato' => 1000, 'Fido utilizzato' => 100,
            'Fido disponibile' => 900, 'Totale portafoglio' => 2110, 'Dossier principale n. 9911' => 1200,
            'Dossier a pegno n. 9922' => 910, 'Totale operazioni in corso' => 0] as $key => $value) {
            $rows[] = [$key, null, null, $value];
        }
        if ($variant === 'invalid') { $rows = [['XLS valido, senza struttura del Patrimonio']]; }
        $summary = ['source_dates' => [$date]];
    } else {
        $main = $role === 'principale';
        $market = $main ? ($variant === 'changed' ? 1201 : 1200) : 900;
        $cost = $main ? 1000 : 950;
        $accrual = $main ? 0 : 10;
        $meta = $variant === 'ambiguous' && $main ? 'Dossier principale / Dossier Credit Lombard'
            : ($variant === 'wrong' && $main ? 'Dossier Credit Lombard' : ($main ? 'Dossier principale' : 'Export portafoglio'));
        $row = [$main ? 'ETF esempio' : 'BTP esempio', $main ? 'IE00TEST0001' : 'IT00TEST0002',
            $main ? 'ETFTEST' : 'BTPTEST', $main ? 'ETF' : 'Obbligazioni', '', 'EUR', 10, $cost / 10, '', $cost,
            $market / 10, '', $market, $market - $cost, 2, '', $accrual];
        $total = array_fill(0, 17, null);
        $total[0] = 'EUR'; $total[11] = $cost; $total[12] = $market;
        $rows = [[$meta], $head, $row, $total];
        $summary = ['count' => 1, 'cost' => $cost, 'market' => $market, 'accrual' => $accrual];
    }
    $path = "$folder/$file";
    $save($path, $rows);
    $items[$role] = ['file' => $file, 'bytes' => filesize($path), 'sha256' => hash_file('sha256', $path), 'summary' => $summary, 'ui_scope' => "Perimetro verificato del test: $label"];
}
file_put_contents("$folder/manifest.json", json_encode(['schema_version' => 1, 'state' => 'ready', 'date' => $day, 'items' => $items], JSON_THROW_ON_ERROR));
echo $folder;

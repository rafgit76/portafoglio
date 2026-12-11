[CmdletBinding()]
param(
    [switch] $ConfigureKey,
    [switch] $RotateKey,
    [switch] $CheckAccess
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$FinecoRoles = [ordered]@{ principale='Portafoglio_Principale'; credit_lombard='Portafoglio_Credit_Lombard'; patrimonio='Patrimonio' }
$FinecoEndpoint = [uri]'https://www.raffimac.it/apps/portafoglio/fineco_import_api.php'

function Get-FinecoHash([byte[]] $Bytes) {
    $sha = [Security.Cryptography.SHA256]::Create()
    try { return [BitConverter]::ToString($sha.ComputeHash($Bytes)).Replace('-', '').ToLowerInvariant() }
    finally { $sha.Dispose() }
}

function Get-FinecoItem([string] $Path, [switch] $Directory) {
    $item = Get-Item -LiteralPath $Path -Force
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or ($item.PSIsContainer -ne $Directory.IsPresent)) {
        throw 'Collegamento o tipo di file inatteso: controllo interrotto.'
    }
    return $item
}

function Get-FinecoDownload {
    $key = Get-Item -LiteralPath 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Explorer\User Shell Folders'
    $value = $key.GetValue('{374DE290-123F-4565-9164-39C4925E467B}')
    if (-not $value) { throw 'Cartella Download di Windows non trovata.' }
    return (Get-FinecoItem ([Environment]::ExpandEnvironmentVariables($value)) -Directory).FullName
}

function Get-FinecoBundle([string] $Downloads, [string] $Day, [string] $Folder = '') {
    if (-not $Folder) {
        $latest = Get-ChildItem -LiteralPath $Downloads -Directory -Force -Filter "Export_Fineco_${Day}_*" |
            Where-Object Name -Match ("^Export_Fineco_" + [regex]::Escape($Day) + "_\d{2}-\d{2}-\d{2}(_\d{6})?$") |
            Sort-Object Name -Descending | Select-Object -First 1
        if ($null -eq $latest) { throw "Nessun export Fineco del $Day in Download." }
        $Folder = $latest.FullName
    }
    $dir = Get-FinecoItem $Folder -Directory
    if (-not [string]::Equals($dir.Parent.FullName, $Downloads, [StringComparison]::OrdinalIgnoreCase) -or
        $dir.Name -notmatch "^Export_Fineco_${Day}_(?<time>\d{2}-\d{2}-\d{2})(_\d{6})?$") { throw 'Cartella export non valida o non direttamente sotto Download.' }
    $time = $Matches.time
    $manifestFile = Get-FinecoItem (Join-Path $dir.FullName 'manifest.json')
    if ($manifestFile.Length -gt 262144) { throw 'Manifest troppo grande.' }
    $manifestBytes = [IO.File]::ReadAllBytes($manifestFile.FullName)
    $manifest = [Text.Encoding]::UTF8.GetString($manifestBytes).TrimStart([char]0xFEFF) | ConvertFrom-Json
    if ($manifest.schema_version -ne 1 -or $manifest.state -cne 'ready' -or $manifest.date -cne $Day -or
        @(Compare-Object @($manifest.items.PSObject.Properties.Name | Sort-Object) @($FinecoRoles.Keys | Sort-Object) -CaseSensitive).Count -ne 0) {
        throw 'Il manifest della cartella piu recente non e valido per oggi.'
    }
    $expectedNames = @('manifest.json')
    $files = [ordered]@{}
    $items = [ordered]@{}
    foreach ($role in $FinecoRoles.Keys) {
        $item = $manifest.items.$role
        $name = "Fineco_$($FinecoRoles[$role])_${Day}_${time}.xls"
        if ($item.file -cne $name -or $item.sha256 -cnotmatch '^[0-9a-f]{64}$' -or [string]::IsNullOrWhiteSpace($item.ui_scope)) {
            throw "Manifest Fineco non coerente per lo slot $role."
        }
        $file = Get-FinecoItem (Join-Path $dir.FullName $name)
        if ($file.Length -lt 512 -or $file.Length -gt 2097152 -or $file.Length -ne $item.bytes) { throw "Dimensione XLS inattesa: $role." }
        $bytes = [IO.File]::ReadAllBytes($file.FullName)
        if ((Get-FinecoHash $bytes) -cne $item.sha256 -or [BitConverter]::ToString($bytes, 0, 8) -cne 'D0-CF-11-E0-A1-B1-1A-E1') {
            throw "XLS alterato o non originale: $role."
        }
        $summary = if ($role -eq 'patrimonio') { @{ source_dates=@($item.summary.source_dates) } } else {
            @{ count=$item.summary.count; cost=$item.summary.cost; market=$item.summary.market; accrual=$item.summary.accrual }
        }
        $items[$role] = @{ file=$name; sha256=$item.sha256; bytes=$bytes.Length; ui_scope=$item.ui_scope; summary=$summary }
        $files[$role] = @{ Name=$name; Bytes=$bytes; Hash=$item.sha256 }
        $expectedNames += $name
    }
    if (@(Compare-Object @(Get-ChildItem -LiteralPath $dir.FullName -Force -Name | Sort-Object) @($expectedNames | Sort-Object) -CaseSensitive).Count -ne 0) {
        throw 'La cartella selezionata contiene altri file. Non invio e non elimino nulla.'
    }
    return @{
        Directory=$dir.FullName; FolderName=$dir.Name; Date=$Day; Files=$files
        ManifestBytes=$manifestBytes; ManifestHash=(Get-FinecoHash $manifestBytes)
        Manifest=(@{ schema_version=1; date=$Day; state='ready'; items=$items } | ConvertTo-Json -Depth 8 -Compress)
    }
}

function Set-FinecoImportKey([string] $Path, [switch] $Rotate) {
    if ((Test-Path -LiteralPath $Path) -and -not $Rotate) { throw 'Chiave gia presente. Usa -ConfigureKey -RotateKey per sostituirla.' }
    $dir = Split-Path -Parent $Path
    [IO.Directory]::CreateDirectory($dir) | Out-Null
    $null = Get-FinecoItem $dir -Directory
    if (Test-Path -LiteralPath $Path) { $null = Get-FinecoItem $Path }
    $bytes = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
        $token = [BitConverter]::ToString($bytes).Replace('-', '').ToLowerInvariant()
        $sealed = ConvertFrom-SecureString (ConvertTo-SecureString $token -AsPlainText -Force)
        $tmp = Join-Path $dir ([Guid]::NewGuid().ToString('N') + '.dpapi')
        try {
            [IO.File]::WriteAllText($tmp, $sealed, [Text.Encoding]::ASCII)
            if (Test-Path -LiteralPath $Path) { [IO.File]::Replace($tmp, $Path, [NullString]::Value) }
            else { [IO.File]::Move($tmp, $Path) }
        } finally { if (Test-Path -LiteralPath $tmp) { [IO.File]::Delete($tmp) } }
        return (Get-FinecoHash ([Text.Encoding]::ASCII.GetBytes($token)))
    } finally { [Array]::Clear($bytes, 0, $bytes.Length); $rng.Dispose() }
}

function Send-FinecoBundle($Bundle, [Security.SecureString] $Secret, [uri] $Endpoint, [switch] $CheckOnly) {
    Add-Type -AssemblyName System.Net.Http
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $handler.UseCookies = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $client.Timeout = [TimeSpan]::FromSeconds(180)
    $body = [Net.Http.MultipartFormDataContent]::new()
    $response = $null
    try {
        $token = [pscredential]::new('fineco-import', $Secret).GetNetworkCredential().Password
        if ($token -cnotmatch '^[0-9a-f]{64}$') { throw 'Chiave DPAPI non valida.' }
        $client.DefaultRequestHeaders.Authorization = [Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $token)
        $token = $null
        if ($CheckOnly) {
            $body.Add([Net.Http.StringContent]::new(''), 'snapshot_date')
        } else {
            $body.Add([Net.Http.StringContent]::new($Bundle.Date), 'snapshot_date')
            $body.Add([Net.Http.StringContent]::new($Bundle.Manifest, [Text.Encoding]::UTF8), 'manifest')
            foreach ($role in $FinecoRoles.Keys) {
                $part = [Net.Http.ByteArrayContent]::new($Bundle.Files[$role].Bytes)
                $part.Headers.ContentType = [Net.Http.Headers.MediaTypeHeaderValue]::new('application/vnd.ms-excel')
                $body.Add($part, $role, $Bundle.Files[$role].Name)
            }
        }
        try { $response = $client.PostAsync($Endpoint, $body).GetAwaiter().GetResult() }
        catch { throw 'Connessione interrotta o timeout. Esito non confermato; un nuovo invio degli stessi file e sicuro.' }
        $status = [int]$response.StatusCode
        $json = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        try { $result = $json | ConvertFrom-Json }
        catch { throw "Il server ha risposto HTTP $status senza una ricevuta JSON valida." }
        if ($CheckOnly -and $status -eq 422 -and $result.error -ceq 'invalid_date') { return $true }
        if ($status -notin @(200,201)) {
            $reason = if ($result.PSObject.Properties['message']) { [string]$result.message } else { 'Importazione rifiutata.' }
            throw "HTTP ${status}: $reason"
        }
        if ($CheckOnly) { throw 'Risposta inattesa al controllo accesso senza file.' }
        if ($result.ok -ne $true -or $result.snapshot_date -cne $Bundle.Date -or $result.snapshot_id -le 0 -or
            $result.patrimonial_snapshot_id -le 0 -or $result.checks.portfolio -cne 'verified' -or $result.checks.account -cne 'verified') {
            throw 'Ricevuta incompleta o verifiche non confermate.'
        }
        foreach ($role in $FinecoRoles.Keys) {
            if ($result.files.$role.status -cne 'verified' -or $result.files.$role.sha256 -cne $Bundle.Files[$role].Hash) {
                throw "Ricevuta non corrispondente al file $role."
            }
        }
        return $result
    } finally {
        if ($null -ne $response) { $response.Dispose() }
        $body.Dispose()
        $client.Dispose()
    }
}

function Format-FinecoMoney($Value) {
    if ($null -eq $Value) { return 'N/D' }
    return ([decimal]$Value).ToString('N2', [Globalization.CultureInfo]::GetCultureInfo('it-IT')) + ' EUR'
}

function Save-FinecoReport($Result, [string] $Archive, [string] $FolderName) {
    Add-Type -AssemblyName System.Drawing
    $dir = Join-Path (Join-Path $Archive $Result.snapshot_date) $FolderName
    [IO.Directory]::CreateDirectory($dir) | Out-Null
    $null = Get-FinecoItem $dir -Directory
    $path = Join-Path $dir ("Report_Fineco_" + $Result.snapshot_date + '.png')
    $tmp = Join-Path $dir ([Guid]::NewGuid().ToString('N') + '.tmp')
    $p = $Result.portfolio
    $a = $Result.account
    $lines = @(
        "Snapshot $($Result.snapshot_id)   |   $($Result.snapshot_date)   |   3/3 file verificati",
        '',
        'PORTAFOGLIO',
        ("Posizioni: $($p.positions)  |  Mercato: " + (Format-FinecoMoney $p.market_value)),
        ('Carico: ' + (Format-FinecoMoney $p.cost_basis) + '  |  P/L: ' + (Format-FinecoMoney $p.unrealized_pnl)),
        ('Principale: ' + (Format-FinecoMoney $Result.files.principale.totals.market_value) + '  |  Lombard: ' + (Format-FinecoMoney $Result.files.credit_lombard.totals.market_value)),
        '',
        'CONTO E PATRIMONIO',
        ('Patrimonio Fineco: ' + (Format-FinecoMoney $a.fineco_total_assets) + '  |  PNE: ' + (Format-FinecoMoney $a.pne)),
        ('Stato PNE: ' + $a.status + '  |  Saldo contabile: ' + (Format-FinecoMoney $a.accounting_balance)),
        ('Fido utilizzato: ' + (Format-FinecoMoney $a.credit_used) + '  |  Liquidita netta: ' + (Format-FinecoMoney $a.net_liquidity)),
        ('Operazioni in corso: ' + (Format-FinecoMoney $a.pending_operations)),
        '',
        'NOTE E ANOMALIE'
    )
    $lines += if (@($Result.anomalies).Count -eq 0) { 'Nessuna.' } else {
        foreach ($warning in $Result.anomalies) {
            $role = if ($warning.PSObject.Properties['role']) { " [$($warning.role)]" } else { '' }
            $delta = if ($warning.PSObject.Properties['difference'] -and $null -ne $warning.difference) { ' (' + (Format-FinecoMoney $warning.difference) + ')' } else { '' }
            "-$role $($warning.message)$delta"
        }
    }
    $width = 1100
    $font = [Drawing.Font]::new('Segoe UI', 13)
    $heading = [Drawing.Font]::new('Segoe UI', 23, [Drawing.FontStyle]::Bold)
    $brush = [Drawing.SolidBrush]::new([Drawing.Color]::FromArgb(20,43,61))
    $bitmap = $null
    $graphics = $null
    try {
        $bitmap = [Drawing.Bitmap]::new($width, 100 + 50 * $lines.Count)
        $graphics = [Drawing.Graphics]::FromImage($bitmap)
        $graphics.Clear([Drawing.Color]::FromArgb(242,248,251))
        $graphics.TextRenderingHint = [Drawing.Text.TextRenderingHint]::AntiAliasGridFit
        $graphics.DrawString('Fineco Importa', $heading, $brush, 34, 24)
        $y = 81
        foreach ($line in $lines) {
            $box = [Drawing.RectangleF]::new(36, $y, $width - 72, 49)
            $graphics.DrawString($line, $font, $brush, $box)
            $size = $graphics.MeasureString($line, $font, [int]($width - 72))
            $y += [Math]::Max(15, [Math]::Ceiling($size.Height) + 7)
        }
        $crop = $bitmap.Clone([Drawing.Rectangle]::new(0,0,$width,[int]($y+25)), $bitmap.PixelFormat)
        try { $crop.Save($tmp, [Drawing.Imaging.ImageFormat]::Png) }
        finally { $crop.Dispose() }
        $read = [Drawing.Image]::FromFile($tmp)
        try { if ($read.Width -ne $width -or $read.Height -le 100) { throw 'Report PNG non valido.' } }
        finally { $read.Dispose() }
        if (Test-Path -LiteralPath $path) {
            $null = Get-FinecoItem $path
            [IO.File]::Replace($tmp, $path, [NullString]::Value)
        } else { [IO.File]::Move($tmp, $path) }
        return $path
    } finally {
        if ($null -ne $graphics) { $graphics.Dispose() }
        if ($null -ne $bitmap) { $bitmap.Dispose() }
        $font.Dispose(); $heading.Dispose(); $brush.Dispose()
        if (Test-Path -LiteralPath $tmp) { [IO.File]::Delete($tmp) }
    }
}

function Remove-FinecoBundle($Bundle, [string] $Downloads) {
    $current = Get-FinecoBundle $Downloads $Bundle.Date $Bundle.Directory
    if ($current.ManifestHash -cne $Bundle.ManifestHash) { throw 'Il manifest e cambiato: nessuna pulizia.' }
    foreach ($role in $FinecoRoles.Keys) {
        if ($current.Files[$role].Hash -cne $Bundle.Files[$role].Hash) { throw 'Un XLS e cambiato: nessuna pulizia.' }
    }
    # Delete only the four validated files; restore our own removals if cleanup fails.
    $remove = [ordered]@{}
    foreach ($role in $FinecoRoles.Keys) { $remove[$Bundle.Files[$role].Name] = $Bundle.Files[$role].Bytes }
    $remove['manifest.json'] = $Bundle.ManifestBytes
    $deleted = [Collections.Generic.List[string]]::new()
    try {
        foreach ($name in $remove.Keys) {
            $file = Get-FinecoItem (Join-Path $Bundle.Directory $name)
            if ((Get-FinecoHash ([IO.File]::ReadAllBytes($file.FullName))) -cne (Get-FinecoHash $remove[$name])) { throw 'Un file e cambiato durante la pulizia.' }
            [IO.File]::Delete($file.FullName)
            $deleted.Add($name)
        }
        [IO.Directory]::Delete($Bundle.Directory, $false)
    } catch {
        $null = Get-FinecoItem $Bundle.Directory -Directory
        foreach ($name in $deleted) {
            $file = Join-Path $Bundle.Directory $name
            $stream = [IO.File]::Open($file, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write)
            try { $stream.Write($remove[$name], 0, $remove[$name].Length) }
            finally { $stream.Dispose() }
        }
        throw 'Pulizia non completata: cartella conservata. Il report gia salvato resta disponibile.'
    }
}

if ($MyInvocation.InvocationName -ne '.') {
    $keyFile = Join-Path $env:LOCALAPPDATA 'PortafoglioFineco\import-key.dpapi'
    $mutex = [Threading.Mutex]::new($false, 'Local\PortafoglioFinecoImport')
    $locked = $false
    try {
        try { $locked = $mutex.WaitOne(0) } catch [Threading.AbandonedMutexException] { $locked = $true }
        if (-not $locked) { throw 'Fineco Importa e gia in esecuzione.' }
        if ($RotateKey -and -not $ConfigureKey) { throw 'Usa -RotateKey insieme a -ConfigureKey.' }
        if ($CheckAccess -and $ConfigureKey) { throw 'Esegui configurazione e verifica accesso separatamente.' }
        if ($ConfigureKey) {
            $hash = Set-FinecoImportKey $keyFile -Rotate:$RotateKey
            Write-Output "Impronta SHA-256 per Aruba (non e la chiave): $hash"
        } else {
            if (-not (Test-Path -LiteralPath $keyFile -PathType Leaf)) { throw 'Chiave non configurata. Esegui Fineco-Importa.ps1 -ConfigureKey.' }
            $null = Get-FinecoItem $keyFile
            $secret = (Get-Content -Raw -LiteralPath $keyFile).Trim() | ConvertTo-SecureString
            [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
            try {
                if ($CheckAccess) {
                    $null = Send-FinecoBundle $null $secret $FinecoEndpoint -CheckOnly
                    Write-Output 'OK: HTTPS e chiave accettati. Nessun XLS inviato, nessuna scrittura.'
                    return
                }
                $rome = [TimeZoneInfo]::FindSystemTimeZoneById('W. Europe Standard Time')
                $day = [TimeZoneInfo]::ConvertTimeFromUtc([datetime]::UtcNow, $rome).ToString('yyyy-MM-dd', [Globalization.CultureInfo]::InvariantCulture)
                $downloads = Get-FinecoDownload
                $bundle = Get-FinecoBundle $downloads $day
                $result = Send-FinecoBundle $bundle $secret $FinecoEndpoint
            }
            finally { $secret.Dispose() }
            $archive = Join-Path ([Environment]::GetFolderPath('MyDocuments')) 'ChatGPT\Investimenti Finanza\Fineco_Report'
            $report = Save-FinecoReport $result $archive $bundle.FolderName
            Write-Output "Report: $report"
            Remove-FinecoBundle $bundle $downloads
            Write-Output "OK: 3/3 verificati. Snapshot $($result.snapshot_id) del $day. Note/anomalie: $(@($result.anomalies).Count)."
        }
    } catch {
        [Console]::Error.WriteLine("Fineco Importa: $($_.Exception.Message) Nessun altro export rimosso.")
        exit 1
    } finally {
        if ($locked) { $mutex.ReleaseMutex() }
        $mutex.Dispose()
    }
}

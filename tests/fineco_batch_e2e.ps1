[CmdletBinding()]
param(
    [Parameter(Mandatory)][string] $MySql,
    [Parameter(Mandatory)][ValidateRange(1024,65535)][int] $MySqlPort,
    [string] $Php = 'C:\php84-8.4.27\php.exe'
)

. (Join-Path $PSScriptRoot '..\tools\Fineco-Importa.ps1')
Add-Type -AssemblyName System.Net.Http
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$tmp = Join-Path ([IO.Path]::GetTempPath()) ('fineco-e2e-' + [Guid]::NewGuid().ToString('N'))
$db = 'fineco_test_' + [Guid]::NewGuid().ToString('N').Substring(0,12)
$sqlArgs = @('--no-defaults','-h127.0.0.1',"-P$MySqlPort",'-uroot','--batch','--skip-column-names')
$server = $null
$http = $null
$testEnv = @('PORTFOLIO_DB_HOST','PORTFOLIO_DB_PORT','PORTFOLIO_DB_NAME','PORTFOLIO_DB_USER','PORTFOLIO_DB_PASSWORD','PORTFOLIO_FINECO_IMPORT_KEY_SHA256')
$previous = @{}
foreach ($key in $testEnv) { $previous[$key] = [Environment]::GetEnvironmentVariable($key) }

function Assert-Test($Condition, [string] $Message) {
    if (-not $Condition) { throw $Message }
}
function Run-Sql([string] $Sql) {
    $result = $Sql | & $MySql @sqlArgs $db
    if ($LASTEXITCODE -ne 0) { throw 'Query di prova non riuscita.' }
    return $result
}
function New-TestBundle([string] $Date, [string] $Time, [string] $Variant = 'ok') {
    $folder = & $Php (Join-Path $PSScriptRoot 'fineco_batch_fixture.php') $downloads $Date $Time $Variant
    if ($LASTEXITCODE -ne 0) { throw 'Fixture XLS non creata.' }
    return Get-FinecoBundle $downloads $Date ([IO.Path]::GetFullPath($folder))
}
function Invoke-TestPost($Bundle, [int] $Status, [string] $ErrorCode, [switch] $Anonymous, [switch] $NoManifest, [switch] $Http) {
    $request=[Net.Http.HttpRequestMessage]::new([Net.Http.HttpMethod]::Post,$endpoint)
    if (-not $Anonymous) { $request.Headers.Authorization=[Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer',$token) }
    if ($Http) { $request.Headers.Add('X-Fixture-Plaintext','1') }
    $body=[Net.Http.MultipartFormDataContent]::new()
    $request.Content=$body
    $body.Add([Net.Http.StringContent]::new($Bundle.Date),'snapshot_date')
    if (-not $NoManifest) { $body.Add([Net.Http.StringContent]::new($Bundle.Manifest),'manifest') }
    foreach($role in $FinecoRoles.Keys) {
        $body.Add([Net.Http.ByteArrayContent]::new($Bundle.Files[$role].Bytes),$role,$Bundle.Files[$role].Name)
    }
    try {
        $response=$httpClient.SendAsync($request).GetAwaiter().GetResult()
        try {
            $payload=$response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
            $json=$payload | ConvertFrom-Json
            Assert-Test (([int]$response.StatusCode -eq $Status) -and $json.error -ceq $ErrorCode) "HTTP inatteso: $([int]$response.StatusCode) $payload"
        } finally { $response.Dispose() }
    } finally { $request.Dispose() }
}

try {
    $downloads = Join-Path $tmp 'Downloads'
    $web = Join-Path $tmp 'web'
    $archive = Join-Path $tmp 'Reports'
    foreach ($dir in @($downloads,$web,$archive,(Join-Path $web 'config'))) { [IO.Directory]::CreateDirectory($dir) | Out-Null }
    foreach ($file in @('fineco_import_api.php','lib','vendor')) { Copy-Item -LiteralPath (Join-Path $root $file) -Destination $web -Recurse }
    Copy-Item -LiteralPath (Join-Path $root 'config\config.php') -Destination (Join-Path $web 'config')
    $actualPort = & $MySql @sqlArgs -e 'SELECT @@port'
    Assert-Test ($LASTEXITCODE -eq 0 -and $actualPort -eq "$MySqlPort") 'Istanza locale di prova non raggiungibile.'
    & $MySql @sqlArgs -e "CREATE DATABASE $db"
    Assert-Test ($LASTEXITCODE -eq 0) 'Schema temporaneo non creato.'
    $null = Run-Sql (Get-Content -Raw -LiteralPath (Join-Path $root 'sql\schema.sql'))
    $null = Run-Sql (Get-Content -Raw -LiteralPath (Join-Path $root 'sql\migration_2_4_0_credit_lombard_semantics.sql'))
    $null = Run-Sql (Get-Content -Raw -LiteralPath (Join-Path $root 'sql\migration_2_11_3_fineco_batch_import.sql'))
    $keys = Join-Path $tmp 'Keys\import.dpapi'
    $null = Set-FinecoImportKey $keys
    $digest = Set-FinecoImportKey $keys -Rotate
    $secret = (Get-Content -Raw -LiteralPath $keys) | ConvertTo-SecureString
    $token = [pscredential]::new('test',$secret).GetNetworkCredential().Password
    Assert-Test ((Get-FinecoHash ([Text.Encoding]::ASCII.GetBytes($token))) -ceq $digest) 'Cifratura DPAPI non verificata.'
    $env:PORTFOLIO_DB_HOST='127.0.0.1'
    $env:PORTFOLIO_DB_PORT="$MySqlPort"
    $env:PORTFOLIO_DB_NAME=$db
    $env:PORTFOLIO_DB_USER='root'
    $env:PORTFOLIO_DB_PASSWORD=''
    $env:PORTFOLIO_FINECO_IMPORT_KEY_SHA256=$digest
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
    $listener.Start()
    $port=$listener.LocalEndpoint.Port
    $listener.Stop()
    $endpoint = [uri]"http://127.0.0.1:$port/fineco_import_api.php"
    $serverLog = Join-Path $tmp 'php-server.log'
    $launch=@('-S',"127.0.0.1:$port",'-t',('"' + $web + '"'),('"' + (Join-Path $PSScriptRoot 'fineco_batch_router.php') + '"'))
    $server = Start-Process -FilePath $Php -ArgumentList $launch -WindowStyle Hidden -PassThru -RedirectStandardError $serverLog
    $httpClient=[Net.Http.HttpClient]::new()
    $httpClient.Timeout=[TimeSpan]::FromSeconds(10)
    $ready = $false
    for($i=0;$i -lt 30;$i++) {
        if($server.HasExited) { throw 'Server PHP di prova non avviato.' }
        try {
            $http=$httpClient.GetAsync($endpoint).GetAwaiter().GetResult()
            $ready = [int]$http.StatusCode -eq 405
            $http.Dispose()
            $http=$null
            if($ready) { break }
        } catch { Start-Sleep -Milliseconds 200 }
    }
    Assert-Test $ready 'Server PHP di prova non raggiungibile.'
    Assert-Test (Send-FinecoBundle $null $secret $endpoint -CheckOnly) 'Verifica accesso senza file fallita.'

    $day='2026-01-13'
    $good=New-TestBundle $day '08-00-00'
    $other=New-TestBundle $day '07-50-00'
    Assert-Test ((Get-FinecoBundle $downloads $day).Directory -ceq $good.Directory) 'Non e stato selezionato l export piu recente.'
    $bad=New-TestBundle $day '08-05-00' 'invalid'
    Invoke-TestPost $good 401 unauthorized -Anonymous
    Invoke-TestPost $good 403 https_required -Http
    Invoke-TestPost $good 422 dossier_unverified -NoManifest
    Invoke-TestPost $bad 422 invalid_excel
    $wrong=New-TestBundle $day '08-06-00' 'wrong'
    Invoke-TestPost $wrong 422 dossier_mismatch
    $ambiguous=New-TestBundle $day '08-07-00' 'ambiguous'
    Invoke-TestPost $ambiguous 422 dossier_mismatch
    Assert-Test ((Run-Sql 'SELECT COUNT(*) FROM pf_snapshots') -eq '0') 'Un file non valido ha prodotto scritture.'
    Assert-Test (Test-Path -LiteralPath $bad.Directory) 'Un export fallito e stato eliminato.'

    $one=Send-FinecoBundle $good $secret $endpoint
    Assert-Test ($one.replayed -eq $false -and $one.portfolio.positions -eq 2 -and $one.portfolio.market_value -eq 2100 -and
        $one.portfolio.accrued_interest -eq 10 -and $one.account.pne -eq 2010 -and $one.account.status -eq 'VERIFICATO') 'Importazione o rilettura incoerente.'
    $two=Send-FinecoBundle $good $secret $endpoint
    Assert-Test ($two.replayed -eq $true -and $two.snapshot_id -eq $one.snapshot_id -and $two.patrimonial_snapshot_id -eq $one.patrimonial_snapshot_id) 'Reinvio non idempotente.'
    $changed=New-TestBundle $day '08-09-00' 'changed'
    Invoke-TestPost $changed 409 snapshot_conflict
    Assert-Test ((Run-Sql 'SELECT COUNT(*) FROM pf_import_jobs') -eq '2' -and (Run-Sql 'SELECT COUNT(*) FROM pf_patrimonial_import_jobs') -eq '1') 'Reinvio o conflitto hanno prodotto scritture.'

    $next=New-TestBundle '2026-01-14' '08-00-00'
    $null=Run-Sql "CREATE TRIGGER stop_patrimony BEFORE INSERT ON pf_patrimonial_snapshots FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fallimento test'"
    Invoke-TestPost $next 500 import_failed
    $null=Run-Sql 'DROP TRIGGER stop_patrimony'
    Assert-Test ((Run-Sql 'SELECT COUNT(*) FROM pf_snapshots') -eq '1' -and (Run-Sql 'SELECT COUNT(*) FROM pf_snapshot_positions') -eq '2' -and
        (Run-Sql 'SELECT COUNT(*) FROM pf_import_jobs') -eq '2' -and (Run-Sql 'SELECT COUNT(*) FROM pf_fineco_batch_imports') -eq '1') 'Rollback incompleto.'
    $null=Run-Sql "INSERT INTO pf_patrimonial_snapshots (snapshot_date,data_origin) VALUES ('2026-01-14','MANUALE')"
    Invoke-TestPost $next 409 snapshot_conflict
    $null=Run-Sql "UPDATE pf_snapshot_positions SET quantity=99 WHERE snapshot_id=$($one.snapshot_id)"
    Invoke-TestPost $good 409 snapshot_changed
    $null=Run-Sql "UPDATE pf_snapshot_positions SET quantity=10 WHERE snapshot_id=$($one.snapshot_id)"

    $png=Save-FinecoReport $two $archive $good.FolderName
    $null=Save-FinecoReport $two $archive $good.FolderName
    Assert-Test ((Get-Item -LiteralPath $png).Length -gt 1000) 'PNG non salvato.'
    Remove-FinecoBundle $good $downloads
    Assert-Test ((-not (Test-Path -LiteralPath $good.Directory)) -and (Test-Path -LiteralPath $other.Directory) -and
        (Test-Path -LiteralPath $bad.Directory) -and (Test-Path -LiteralPath $changed.Directory)) 'Pulizia non limitata all export usato.'
    Assert-Test (-not ((Get-Content -Raw -LiteralPath $serverLog).Contains($token))) 'Chiave presente nel log di test.'
    Write-Output "OK: HTTPS richiesto, chiave DPAPI, tre XLS, dossier ambiguo, file fallito, rollback SQL, replay, conflitti, modifica successiva, PNG e pulizia selettiva. PNG: $png"
} catch {
    Write-Output "Collaudo isolato: $tmp"
    throw
} finally {
    if ($null -ne $server -and -not $server.HasExited) { Stop-Process -Id $server.Id }
    foreach ($key in $testEnv) { [Environment]::SetEnvironmentVariable($key,$previous[$key]) }
}

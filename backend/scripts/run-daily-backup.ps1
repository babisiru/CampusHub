param([Parameter(Mandatory = $true)][string]$ConfigPath)
$ErrorActionPreference = 'Stop'
$exitCode = 1
try {
    $config = Import-Clixml -LiteralPath $ConfigPath
    $env:CH_DB_HOST = $config.DbHost
    $env:CH_DB_PORT = [string]$config.DbPort
    $env:CH_DB_NAME = $config.Database
    $env:CH_DB_USER = $config.Credential.UserName
    $env:CH_DB_PASS = $config.Credential.GetNetworkCredential().Password
    $script = Join-Path $PSScriptRoot 'daily_backup.php'
    $log = Join-Path (Split-Path $ConfigPath -Parent) 'daily-backup-task.log'
    Add-Content -LiteralPath $log -Value ("--- " + (Get-Date -Format o) + " ---")
    $ErrorActionPreference = 'Continue'
    & $config.Php $script ("--mysqldump=" + $config.Mysqldump) 2>&1 | Out-File -LiteralPath $log -Append -Encoding utf8
    $exitCode = $LASTEXITCODE
} catch {
    Write-Error $_ -ErrorAction Continue
} finally {
    Remove-Item Env:CH_DB_PASS -ErrorAction SilentlyContinue
}
exit $exitCode

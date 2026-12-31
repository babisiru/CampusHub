# Run as the Windows account that will own the scheduled task.
[CmdletBinding()]
param(
    [string]$Time = '02:00',
    [string]$Php = 'C:\xampp\php\php.exe',
    [string]$Mysqldump = 'C:\xampp\mysql\bin\mysqldump.exe',
    [string]$DbHost = '127.0.0.1',
    [int]$DbPort = 3306,
    [string]$Database = 'campushub_db',
    [string]$DbUser = 'campushub',
    [string]$TaskName = 'CampusHub Daily Database Backup'
)
$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $Php -PathType Leaf)) { throw "PHP not found: $Php" }
if (-not (Test-Path -LiteralPath $Mysqldump -PathType Leaf)) { throw "mysqldump not found: $Mysqldump" }
$at = [datetime]::ParseExact($Time, 'HH:mm', [Globalization.CultureInfo]::InvariantCulture)
$account = [Security.Principal.WindowsIdentity]::GetCurrent().Name
$dbPassword = Read-Host "Database password for $DbUser" -AsSecureString
$dbCredential = [Management.Automation.PSCredential]::new($DbUser, $dbPassword)
$windowsPassword = Read-Host "Windows password for $account (required to run when signed out)" -AsSecureString
$storage = Join-Path (Split-Path $PSScriptRoot -Parent) 'storage'
New-Item -ItemType Directory -Path $storage -Force | Out-Null
$configPath = Join-Path $storage 'daily-backup-task.clixml'
$config = [pscustomobject]@{
    Php = (Resolve-Path -LiteralPath $Php).Path
    Mysqldump = (Resolve-Path -LiteralPath $Mysqldump).Path
    DbHost = $DbHost
    DbPort = $DbPort
    Database = $Database
    Credential = $dbCredential
}
# Windows DPAPI encrypts the password for this user on this machine.
$config | Export-Clixml -LiteralPath $configPath
$runner = Join-Path $PSScriptRoot 'run-daily-backup.ps1'
$powershell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$arguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "{0}" -ConfigPath "{1}"' -f $runner, $configPath
$action = New-ScheduledTaskAction -Execute $powershell -Argument $arguments
$trigger = New-ScheduledTaskTrigger -Daily -At $at
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 4)
$plain = [Net.NetworkCredential]::new('', $windowsPassword).Password
try {
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger -Settings $settings -User $account -Password $plain -RunLevel Limited -Force | Out-Null
} finally {
    $plain = $null
    $windowsPassword = $null
}
Write-Output "Registered '$TaskName' daily at $Time. Use Get-ScheduledTaskInfo to check its result."

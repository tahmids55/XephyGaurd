# xephyguard-server.ps1: Windows twin of installers/linux-ccc/xephyguard-server for the Start menu (plan step 5.4).
#   xephyguard-server.ps1 start | stop | status [-Pause]
# status = artisan xephyguard:doctor. Needs administrator rights (the data folder is SYSTEM + Administrators only):
# without them it asks once through UAC and runs again elevated. The program folder is this script's folder, the
# data folder comes from HKLM\Software\XephyGuard Server (written by xephyguard-server.nsi).
param(
    [Parameter(Mandatory = $true, Position = 0)][ValidateSet('start', 'stop', 'status')][string]$Action,
    [switch]$Pause
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 3

function Done([int]$code) {
    if ($Pause) { Read-Host 'Press Enter to close' | Out-Null }
    exit $code
}
trap { Write-Output "ERROR: $($_.Exception.Message)"; Done 1 }

$id = [Security.Principal.WindowsIdentity]::GetCurrent()
if (-not (New-Object Security.Principal.WindowsPrincipal $id).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    # Fixed arguments: our own path (Program Files, no quotes possible) and a ValidateSet value.
    $argv = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSCommandPath`"", $Action)
    if ($Pause) { $argv += '-Pause' }
    Start-Process -FilePath (Join-Path $PSHOME 'powershell.exe') -ArgumentList $argv -Verb RunAs
    exit 0
}

$ProgramDir = $PSScriptRoot
$DataDir = (Get-ItemProperty -LiteralPath 'HKLM:\Software\XephyGuard Server' -Name DataDir).DataDir
if ($DataDir -notmatch '^[A-Za-z]:\\[A-Za-z0-9 ._\\-]+$' -or -not (Test-Path -LiteralPath (Join-Path $DataDir '.env'))) {
    Write-Output "XephyGuard Server is not set up (data folder: $DataDir). Run the installer again."
    Done 1
}
$ids = @(Get-ChildItem -LiteralPath (Join-Path $ProgramDir 'ccc-deploy\native\winsw') -Filter 'xephyguard-*.xml.in' |
    ForEach-Object { $_.Name -replace '\.xml\.in$', '' } | Where-Object { $_ -ne 'xephyguard-mysql' })
$ids = @('xephyguard-mysql') + $ids   # the others need the database

switch ($Action) {
    'start' {
        foreach ($s in $ids) { Write-Output "Starting $s..."; Start-Service -Name $s }
        Write-Output "Started. Dashboard on this PC: https://127.0.0.1"
    }
    'stop' {
        [array]::Reverse($ids)   # the database last
        foreach ($s in $ids) { Write-Output "Stopping $s..."; Stop-Service -Name $s -Force }
        Write-Output 'Stopped. Lab PCs cannot reach the server until it is started again.'
    }
    'status' {
        $env:XG_ENV_DIR = $DataDir
        $env:LARAVEL_STORAGE_PATH = Join-Path $DataDir 'storage'
        $env:LOG_CHANNEL = 'stderr'
        Get-Service -Name $ids | Format-Table -AutoSize Name, Status | Out-String | Write-Output
        & (Join-Path $ProgramDir 'php\php.exe') (Join-Path $ProgramDir 'server\artisan') 'xephyguard:doctor'
        Done $LASTEXITCODE
    }
}
Done 0

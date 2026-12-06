# firstrun.ps1: finishes the native CCC on Windows (DECISIONS #34, plan step 5.3) after xephyguard-server.nsi copied
# the files. Runs elevated (Windows PowerShell 5.1); safe to run again (upgrade, or after a fix).
# Input only from environment variables, never a command line:
#   XG_SETUP_PROGRAM_DIR, XG_SETUP_DATA_DIR, XG_SETUP_CCC_IP, XG_SETUP_LAB_SUBNET, XG_SETUP_LAB_NAME
# Steps: extension_dir in php.ini -> data folder (SYSTEM + Administrators only) -> artisan xephyguard:install
# (MySQL init, WinSW services with per-service ACLs, CA, ...) -> firewall (lab subnet) -> trust the lab CA on this
# PC -> start the 11 services. External programs get argument arrays; nothing is built into a command string.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 3
trap { Write-Output "ERROR: $($_.Exception.Message)"; exit 1 }

$SYSTEM = 'S-1-5-18'
$ADMINS = 'S-1-5-32-544'
# Everyone, Users, Authenticated Users, Interactive, Guests, CREATOR OWNER: none of them may keep rights on the data.
$BROAD = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-4', 'S-1-5-32-546', 'S-1-3-0')
$FW_GROUP = 'XephyGuard Server'

function Fail([string]$msg, [string]$fix) {
    Write-Output "ERROR: $msg"
    if ($fix) { Write-Output "Fix: $fix" }
    exit 1
}

# Runs a program with an argument array; a non-zero exit code stops setup.
function Invoke-Native([string]$exe, [string[]]$argv, [string]$what) {
    & $exe @argv
    if ($LASTEXITCODE -ne 0) { Fail "$what failed (exit code $LASTEXITCODE)" "See the lines above and $DataDir\install.log, then run this setup again." }
}

function Get-Input([string]$name, [string]$pattern) {
    $v = [Environment]::GetEnvironmentVariable($name)
    if ($null -eq $v -or $v -notmatch $pattern) { Fail "$name is missing or not valid" 'Start setup from the XephyGuard Server installer.' }
    return $v
}

# Stops at any reparse point (junction, symlink) without following it: icacls and the services would.
function Assert-NoLinks([string]$root) {
    $todo = New-Object System.Collections.Stack
    $todo.Push($root)
    while ($todo.Count -gt 0) {
        $d = $todo.Pop()
        if ([IO.File]::GetAttributes($d) -band [IO.FileAttributes]::ReparsePoint) {
            Fail "$d is a link (junction or symbolic link)" 'Remove it, then run this setup again.'
        }
        foreach ($e in [IO.Directory]::GetFileSystemEntries($d)) {
            $a = [IO.File]::GetAttributes($e)
            if ($a -band [IO.FileAttributes]::ReparsePoint) { Fail "$e is a link (junction or symbolic link)" 'Remove it, then run this setup again.' }
            if ($a -band [IO.FileAttributes]::Directory) { $todo.Push($e) }
        }
    }
}

function New-DataAcl {
    $sec = New-Object System.Security.AccessControl.DirectorySecurity
    $sec.SetOwner((New-Object System.Security.Principal.SecurityIdentifier $ADMINS))
    $sec.SetAccessRuleProtection($true, $false)
    foreach ($sid in @($SYSTEM, $ADMINS)) {
        $sec.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule (
            (New-Object System.Security.Principal.SecurityIdentifier $sid), 'FullControl', 'ContainerInherit, ObjectInherit', 'None', 'Allow')))
    }
    return $sec
}

# Ours: owned by Administrators or SYSTEM, no inherited rights, no rule for a broad group (the per-service rules of
# step 5.3b and an admin's own additions are fine).
function Test-OurDataDir([string]$d) {
    try { $acl = Get-Acl -LiteralPath $d } catch { return $false }
    $owner = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
    if (($owner -ne $ADMINS -and $owner -ne $SYSTEM) -or -not $acl.AreAccessRulesProtected) { return $false }
    foreach ($r in $acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])) {
        if ($BROAD -contains $r.IdentityReference.Value) { return $false }
    }
    return $true
}

# --- input -----------------------------------------------------------------------------------------------------
$id = [Security.Principal.WindowsIdentity]::GetCurrent()
if (-not (New-Object Security.Principal.WindowsPrincipal $id).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Fail 'Not running as administrator' 'Run the XephyGuard Server installer as administrator.'
}
# Same characters as EnvWriter (data_dir) and the NSIS lab page; no quotes, % or ; reach a config file.
$dirRe = '^[A-Za-z]:\\[A-Za-z0-9 ._\\-]+$'
$ipRe = '^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$'
$ProgramDir = (Get-Input 'XG_SETUP_PROGRAM_DIR' $dirRe).TrimEnd('\')
$DataDir = (Get-Input 'XG_SETUP_DATA_DIR' $dirRe).TrimEnd('\')
$CccIp = Get-Input 'XG_SETUP_CCC_IP' $ipRe
$Subnet = Get-Input 'XG_SETUP_LAB_SUBNET' ($ipRe.TrimEnd('$') + '/([89]|[12]\d|3[0-2])$')
$LabName = Get-Input 'XG_SETUP_LAB_NAME' '^[\p{L}\p{N} ._()\-]{1,64}$'
if ($ProgramDir -match '\.\.' -or $DataDir -match '\.\.') { Fail 'Folder names must not contain ..' 'Choose another folder.' }
$Php = Join-Path $ProgramDir 'php\php.exe'
$Artisan = Join-Path $ProgramDir 'server\artisan'
foreach ($f in @($Php, $Artisan)) {
    if (-not (Test-Path -LiteralPath $f -PathType Leaf)) { Fail "$f is missing" 'Run the installer again to copy the program files.' }
}

# --- PHP extension_dir (absolute: a relative one would follow each service's working folder) ----------------------
Write-Output 'Setting the PHP extension folder...'
$ini = Join-Path $ProgramDir 'php\php.ini'
$lines = @(Get-Content -LiteralPath $ini | Where-Object { $_ -notmatch '^\s*extension_dir\s*=' })
$lines += 'extension_dir = "' + (Join-Path $ProgramDir 'php\ext') + '"'
Set-Content -LiteralPath $ini -Value $lines -Encoding ASCII

# --- data folder: Administrators own it, only SYSTEM + Administrators inherit rights ---------------------------------
Write-Output "Preparing the data folder $DataDir..."
if (Test-Path -LiteralPath $DataDir) {
    if ([IO.File]::GetAttributes($DataDir) -band [IO.FileAttributes]::ReparsePoint) {
        Fail "$DataDir is a link (junction or symbolic link)" 'Remove the link, then run this setup again.'
    }
    if (-not (Test-OurDataDir $DataDir)) {
        if (@(Get-ChildItem -LiteralPath $DataDir -Force).Count -ne 0) {
            Fail "$DataDir already exists, holds files and was not set up by this installer" 'Move that folder away (it may hold data), then run this setup again.'
        }
        # An empty folder someone else made (any user may create folders in ProgramData): take it over, make it new.
        & icacls.exe $DataDir /setowner "*$ADMINS" /C /Q | Out-Null
        Remove-Item -LiteralPath $DataDir -Force
    }
}
if (-not (Test-Path -LiteralPath $DataDir)) {
    [IO.Directory]::CreateDirectory($DataDir, (New-DataAcl)) | Out-Null   # created with its ACL: no moment open to Users
}
Assert-NoLinks $DataDir

# --- the setup engine ---------------------------------------------------------------------------------------------
$env:XG_ENV_DIR = $DataDir
$env:LARAVEL_STORAGE_PATH = Join-Path $DataDir 'storage'
$env:LOG_CHANNEL = 'stderr'
Write-Output 'Setting up the database, certificates and services...'
Invoke-Native $Php @($Artisan, 'xephyguard:install', "--data-dir=$DataDir", "--program-dir=$ProgramDir",
    "--ccc-ip=$CccIp", "--lab-subnet=$Subnet", "--lab-name=$LabName") 'xephyguard:install'

# --- firewall: only the lab network reaches the public ports (THREAT_MODEL #42) -------------------------------------
Write-Output "Allowing ports 80, 443, 8443, 8080 and UDP 47474 from $Subnet only..."
Get-NetFirewallRule -Group $FW_GROUP -ErrorAction SilentlyContinue | Remove-NetFirewallRule
New-NetFirewallRule -DisplayName 'XephyGuard Server (web, agents, proxy)' -Group $FW_GROUP -Direction Inbound -Action Allow `
    -Protocol TCP -LocalPort @(80, 443, 8443, 8080) -RemoteAddress $Subnet -Profile Any | Out-Null
New-NetFirewallRule -DisplayName 'XephyGuard Server (discovery)' -Group $FW_GROUP -Direction Inbound -Action Allow `
    -Protocol UDP -LocalPort 47474 -RemoteAddress $Subnet -Profile Any | Out-Null
$off = @(Get-NetFirewallProfile | Where-Object { -not $_.Enabled } | ForEach-Object { $_.Name })
if ($off.Count -gt 0) {
    Write-Output "WARNING: Windows Firewall is off for: $($off -join ', '). Turn it on: the analysis service (port 8090) relies on it."
}

# --- trust the lab CA on this PC only, so the dashboard opens here without a warning (THREAT_MODEL #44) -------------
$caFile = Join-Path $DataDir 'ca\ca.crt'
$ca = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $caFile
if (-not (Test-Path -LiteralPath "Cert:\LocalMachine\Root\$($ca.Thumbprint)")) {
    Write-Output "Trusting the lab CA on this PC ($($ca.Subject))..."
    Import-Certificate -FilePath $caFile -CertStoreLocation 'Cert:\LocalMachine\Root' | Out-Null
}

# --- start: an upgrade stopped the services, and install skips its finished start step --------------------------
Write-Output 'Starting the services...'
$ids = Get-ChildItem -LiteralPath (Join-Path $ProgramDir 'ccc-deploy\native\winsw') -Filter 'xephyguard-*.xml.in' |
    ForEach-Object { $_.Name -replace '\.xml\.in$', '' }
if (@($ids).Count -ne 11) { Fail "Expected 11 service templates, found $(@($ids).Count)" 'Run the installer again to copy the program files.' }
$ids = @('xephyguard-mysql') + @($ids | Where-Object { $_ -ne 'xephyguard-mysql' })   # the others need the database
foreach ($s in $ids) {
    try { Start-Service -Name $s } catch { Fail "Service $s did not start: $($_.Exception.Message)" "See $DataDir\logs\$s.*.log, then run this setup again." }
}
Write-Output "XephyGuard Server is set up. Dashboard: https://$CccIp (on this PC: https://127.0.0.1)"
exit 0

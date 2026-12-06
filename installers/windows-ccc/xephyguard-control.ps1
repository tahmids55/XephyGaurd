# xephyguard-control.ps1: XephyGuard Server Control Panel (DECISIONS #38): a window to start, stop and watch the
# native CCC services, run the health check and read the server logs.
#   xephyguard-control.ps1 [-Detach]      -Detach closes the console window (the shortcuts pass it)
# Windows PowerShell 5.1 + WinForms, both part of Windows. Needs administrator rights (service control; the data
# folder is SYSTEM + Administrators only): without them it asks once through UAC and runs again elevated.
# The program and data folders come from HKLM\Software\XephyGuard Server (written by xephyguard-server.nsi).
param([switch]$Detach)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 3

Add-Type -AssemblyName System.Windows.Forms, System.Drawing, System.ServiceProcess

$TITLE = 'XephyGuard Control Panel'
$DASHBOARD = 'https://127.0.0.1/'
$LOG_TAIL_BYTES = 200KB
$OP_TIMEOUT_SEC = 150      # MySQL's stop timeout is 120 s
$START_GRACE_SEC = 20      # still "Stopped" after this long = the start failed
$DOCTOR_TIMEOUT_SEC = 120

# Display name and port of each service, in start order. A template without a line here is listed by its id.
$KNOWN = [ordered]@{
    'xephyguard-mysql'     = @('Database (MySQL)', '3306')
    'xephyguard-php'       = @('PHP', '9000')
    'xephyguard-nginx'     = @('Web server (nginx)', '80, 443, 8443')
    'xephyguard-reverb'    = @('Live updates (Reverb)', '8081')
    'xephyguard-queue'     = @('Job queue', '-')
    'xephyguard-scheduler' = @('Scheduler', '-')
    'xephyguard-analysis'  = @('Analysis', '8090')
    'xephyguard-proxy'     = @('Lab proxy', '8080')
    'xephyguard-discovery' = @('Agent discovery', '47474 UDP')
    'xephyguard-screen'    = @('Screen view', '8082')
    'xephyguard-runner'    = @('Code runner', '2000')
}
# Log files a service writes besides its own <id>.*.log (patterns on the file name).
$EXTRA_LOGS = @{
    'xephyguard-mysql'     = @('mysql-error.log')
    'xephyguard-php'       = @('php-error.log', 'laravel*.log')
    'xephyguard-nginx'     = @('nginx-error.log', 'nginx-access.log')
    'xephyguard-reverb'    = @('laravel*.log')
    'xephyguard-queue'     = @('laravel*.log')
    'xephyguard-scheduler' = @('laravel*.log')
}

function Show-Message([string]$text, [string]$icon = 'Error') {
    [System.Windows.Forms.MessageBox]::Show($text, $TITLE, 'OK', $icon) | Out-Null
}
trap { Show-Message "The control panel stopped: $($_.Exception.Message)"; exit 1 }

$id = [Security.Principal.WindowsIdentity]::GetCurrent()
if (-not (New-Object Security.Principal.WindowsPrincipal $id).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    # Fixed arguments: our own path (a Windows path cannot hold a quote).
    $argv = @('-NoProfile', '-STA', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', "`"$PSCommandPath`"", '-Detach')
    Start-Process -FilePath (Join-Path $PSHOME 'powershell.exe') -ArgumentList $argv -Verb RunAs
    exit 0
}

# Two Windows calls, declared in memory (no compiler, no temporary files in an elevated process).
function New-NativeType {
    $asm = [AppDomain]::CurrentDomain.DefineDynamicAssembly(
        (New-Object Reflection.AssemblyName 'XgNative'), [Reflection.Emit.AssemblyBuilderAccess]::Run)
    $type = $asm.DefineDynamicModule('XgNative').DefineType('XgNative', 'Public, Class')
    foreach ($f in @(@('SetProcessDPIAware', 'user32.dll'), @('FreeConsole', 'kernel32.dll'))) {
        $m = $type.DefinePInvokeMethod($f[0], $f[1], 'Public, Static, PinvokeImpl',
            [Reflection.CallingConventions]::Standard, [bool], [Type]::EmptyTypes,
            [Runtime.InteropServices.CallingConvention]::Winapi, [Runtime.InteropServices.CharSet]::Auto)
        $m.SetImplementationFlags('PreserveSig')
    }
    return $type.CreateType()
}
$Native = New-NativeType
if ($Detach) { $Native::FreeConsole() | Out-Null }   # works with the classic console and with Windows Terminal
$Native::SetProcessDPIAware() | Out-Null             # sharp text on scaled screens; before any window exists
[System.Windows.Forms.Application]::EnableVisualStyles()

$key = 'HKLM:\Software\XephyGuard Server'
if (-not (Test-Path -LiteralPath $key)) {
    Show-Message 'XephyGuard Server is not installed on this PC. Run the XephyGuard Server installer first.'
    exit 1
}
$ProgramDir = (Get-ItemProperty -LiteralPath $key -Name ProgramDir).ProgramDir
$DataDir = (Get-ItemProperty -LiteralPath $key -Name DataDir).DataDir
$dirRe = '^[A-Za-z]:\\[A-Za-z0-9 ._\\-]+$'
if ($ProgramDir -notmatch $dirRe -or $DataDir -notmatch $dirRe -or -not (Test-Path -LiteralPath (Join-Path $DataDir '.env'))) {
    Show-Message "XephyGuard Server is not set up (data folder: $DataDir). Run the installer again."
    exit 1
}

$isFirst = $false
$mutex = New-Object Threading.Mutex($true, 'Local\XephyGuardControlPanel', [ref]$isFirst)
if (-not $isFirst) {
    Show-Message 'The control panel is already open. Look for its icon near the clock.' 'Information'
    exit 0
}

$templated = @(Get-ChildItem -LiteralPath (Join-Path $ProgramDir 'ccc-deploy\native\winsw') -Filter 'xephyguard-*.xml.in' |
    ForEach-Object { $_.Name -replace '\.xml\.in$', '' })
$Ids = @(@($KNOWN.Keys | Where-Object { $templated -contains $_ }) + @($templated | Where-Object { -not $KNOWN.Contains($_) }))
if ($Ids.Count -eq 0) { Show-Message "No service files in $ProgramDir. Run the installer again."; exit 1 }

$Controllers = @{}
foreach ($s in $Ids) { $Controllers[$s] = New-Object System.ServiceProcess.ServiceController $s }

# --- services ------------------------------------------------------------------------------------------------------
$Ops = New-Object System.Collections.Queue
$Op = @{ Current = $null; Since = $null }
$Expected = @{}    # services the panel is stopping (anything else that stops is reported)
$LastState = @{}

function Get-ServiceLabel([string]$s) { if ($KNOWN.Contains($s)) { return $KNOWN[$s][0] } return $s }

# Running, Stopped, StartPending, StopPending, Paused, ... or NotInstalled.
function Get-State([string]$s) {
    $c = $Controllers[$s]
    $c.Refresh()
    $status = $null
    try { $status = $c.Status } catch { $status = $null }
    if ($null -eq $status) { return 'NotInstalled' }
    return "$status"
}

function Test-Busy { return ($null -ne $Op.Current -or $Ops.Count -gt 0) }

# Adds to $list the services that must start for $s to run (what it depends on first), then $s.
function Add-StartChain([string]$s, [System.Collections.Generic.List[string]]$list) {
    foreach ($d in @($Controllers[$s].ServicesDependedOn)) {
        if ($null -ne $d -and $Ids -contains $d.ServiceName) { Add-StartChain $d.ServiceName $list }
    }
    if (-not $list.Contains($s) -and (Get-State $s) -ne 'Running') { $list.Add($s) }
}

# Adds to $list the services that must stop for $s to stop (what depends on it first), then $s.
function Add-StopChain([string]$s, [System.Collections.Generic.List[string]]$list) {
    foreach ($d in @($Controllers[$s].DependentServices)) {
        if ($null -ne $d -and $Ids -contains $d.ServiceName) { Add-StopChain $d.ServiceName $list }
    }
    $state = Get-State $s
    if (-not $list.Contains($s) -and $state -ne 'Stopped' -and $state -ne 'NotInstalled') { $list.Add($s) }
}

function Get-Plan([string]$action, [string[]]$targets) {
    $plan = @()
    if ($action -eq 'start') {
        $up = New-Object 'System.Collections.Generic.List[string]'
        foreach ($t in $targets) { Add-StartChain $t $up }
        foreach ($s in $up) { $plan += , @{ Action = 'start'; Id = $s } }
        return , $plan
    }
    $down = New-Object 'System.Collections.Generic.List[string]'
    foreach ($t in $targets) { Add-StopChain $t $down }
    foreach ($s in $down) { $plan += , @{ Action = 'stop'; Id = $s } }
    if ($action -eq 'restart') {
        $up = New-Object 'System.Collections.Generic.List[string]'
        for ($i = $down.Count - 1; $i -ge 0; $i--) { $up.Add($down[$i]) }   # dependencies first
        foreach ($t in $targets) { Add-StartChain $t $up }                    # targets that were stopped
        foreach ($s in $up) { $plan += , @{ Action = 'start'; Id = $s } }
    }
    return , $plan
}

# Queues start / stop / restart of $targets; asks first when stopping takes down more than was clicked, or everything.
function Request-Action([string]$action, [string[]]$targets, [switch]$All) {
    if (Test-Busy) { return }
    $plan = Get-Plan $action $targets
    if ($plan.Count -eq 0) { Add-Activity 'Nothing to do.'; return }
    if ($action -ne 'start') {
        $others = @($plan | Where-Object { $_.Action -eq 'stop' -and $targets -notcontains $_.Id } |
            ForEach-Object { Get-ServiceLabel $_.Id })
        $question = $null
        if ($All) {
            $question = "$((Get-Culture).TextInfo.ToTitleCase($action)) all services?`n`nLab PCs cannot reach the server while it is stopped."
        }
        elseif ($others.Count -gt 0) {
            $question = "This also stops: $($others -join ', ').`n`nContinue?"
        }
        if ($question -and -not (Confirm-Action $question)) { return }
    }
    foreach ($o in $plan) { $Ops.Enqueue($o) }
    Step-Operations
}

function Stop-Operations([string]$why) {
    $Ops.Clear()
    $Op.Current = $null
    $Expected.Clear()
    Add-Activity "ERROR: $why"
}

# One step of the queue; the timer calls it, so the window never waits for a service.
function Step-Operations {
    if ($null -eq $Op.Current) {
        if ($Ops.Count -eq 0) { return }
        $o = $Ops.Dequeue()
        $name = Get-ServiceLabel $o.Id
        $state = Get-State $o.Id
        $want = if ($o.Action -eq 'start') { 'Running' } else { 'Stopped' }
        if ($state -eq $want) { return }
        if ($state -eq 'NotInstalled') { Stop-Operations "$name is not installed. Run the installer again."; return }
        if ($o.Action -eq 'stop') { $Expected[$o.Id] = $true }
        $pending = if ($o.Action -eq 'start') { 'StartPending' } else { 'StopPending' }
        $verb = if ($o.Action -eq 'start') { 'Starting' } else { 'Stopping' }
        Add-Activity "$verb $name..."
        if ($state -ne $pending) {
            try {
                if ($o.Action -eq 'start') { $Controllers[$o.Id].Start() } else { $Controllers[$o.Id].Stop() }
            }
            catch { Stop-Operations "Could not $($o.Action) ${name}: $($_.Exception.GetBaseException().Message)"; return }
        }
        $Op.Current = $o
        $Op.Since = Get-Date
        return
    }
    $o = $Op.Current
    $name = Get-ServiceLabel $o.Id
    $state = Get-State $o.Id
    $want = if ($o.Action -eq 'start') { 'Running' } else { 'Stopped' }
    if ($state -eq $want) {
        Add-Activity "$name is $($want.ToLower())."
        $Op.Current = $null
        return
    }
    $seconds = ((Get-Date) - $Op.Since).TotalSeconds
    if ($o.Action -eq 'start' -and $state -eq 'Stopped' -and $seconds -gt $START_GRACE_SEC) {
        Stop-Operations "$name stopped while starting. Press its Logs button to see why."
    }
    elseif ($seconds -gt $OP_TIMEOUT_SEC) {
        Stop-Operations "$name did not $($o.Action) within $OP_TIMEOUT_SEC seconds. Press its Logs button to see why."
    }
}

# --- health check --------------------------------------------------------------------------------------------------
$Doctor = @{ Process = $null; Out = $null; Err = $null; Since = $null }

function Start-HealthCheck {
    if ($null -ne $Doctor.Process) { return }
    $psi = New-Object Diagnostics.ProcessStartInfo
    $psi.FileName = Join-Path $ProgramDir 'php\php.exe'
    # Our own path, checked against $dirRe above, and fixed words.
    $psi.Arguments = '"{0}" xephyguard:doctor --no-ansi' -f (Join-Path $ProgramDir 'server\artisan')
    $psi.WorkingDirectory = Join-Path $ProgramDir 'server'
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.StandardOutputEncoding = [Text.Encoding]::UTF8
    $psi.StandardErrorEncoding = [Text.Encoding]::UTF8
    $psi.EnvironmentVariables['XG_ENV_DIR'] = $DataDir
    $psi.EnvironmentVariables['LARAVEL_STORAGE_PATH'] = Join-Path $DataDir 'storage'
    $psi.EnvironmentVariables['LOG_CHANNEL'] = 'stderr'
    $p = [Diagnostics.Process]::Start($psi)
    $Doctor.Process = $p
    $Doctor.Out = $p.StandardOutput.ReadToEndAsync()
    $Doctor.Err = $p.StandardError.ReadToEndAsync()
    $Doctor.Since = Get-Date
    $HealthBox.Text = 'Checking the server...'
    $HealthButton.Enabled = $false
}

function Step-HealthCheck {
    $p = $Doctor.Process
    if ($null -eq $p) { return }
    if (-not ($p.HasExited -and $Doctor.Out.IsCompleted -and $Doctor.Err.IsCompleted)) {
        if (((Get-Date) - $Doctor.Since).TotalSeconds -le $DOCTOR_TIMEOUT_SEC) { return }
        if (-not $p.HasExited) { $p.Kill() }
        $HealthBox.Text = "The health check did not finish within $DOCTOR_TIMEOUT_SEC seconds."
    }
    else {
        $result = if ($p.ExitCode -eq 0) { 'Result: all checks passed.' } else { "Result: problems found (exit code $($p.ExitCode))." }
        $text = "$($Doctor.Out.Result)$($Doctor.Err.Result)`n$result"
        $HealthBox.Text = $text -replace "`r?`n", "`r`n"
        Add-Activity "Health check finished. $result"
    }
    $p.Dispose()
    $Doctor.Process = $null
    $HealthButton.Enabled = $true
}

# --- logs ----------------------------------------------------------------------------------------------------------
$Logs = @{ Files = @(); Stamp = '' }

# install.log, the service logs and Laravel's logs. Links are skipped: services can write in these folders.
function Get-LogFiles {
    $found = @()
    foreach ($d in @($DataDir, (Join-Path $DataDir 'logs'), (Join-Path $DataDir 'storage\logs'))) {
        if (-not (Test-Path -LiteralPath $d -PathType Container)) { continue }
        if ([IO.File]::GetAttributes($d) -band [IO.FileAttributes]::ReparsePoint) { continue }
        $found += @(Get-ChildItem -LiteralPath $d -Filter '*.log' -File |
            Where-Object { -not ($_.Attributes -band [IO.FileAttributes]::ReparsePoint) })
    }
    return , @($found | Sort-Object FullName)
}

function Update-LogList([string]$select) {
    if (-not $select -and $LogCombo.SelectedIndex -ge 0) { $select = $Logs.Files[$LogCombo.SelectedIndex].FullName }
    $Logs.Files = Get-LogFiles
    $LogCombo.Items.Clear()
    $index = -1
    for ($i = 0; $i -lt $Logs.Files.Count; $i++) {
        [void]$LogCombo.Items.Add($Logs.Files[$i].FullName.Substring($DataDir.TrimEnd('\').Length + 1))
        if ($Logs.Files[$i].FullName -eq $select) { $index = $i }
    }
    $Logs.Stamp = ''
    if ($Logs.Files.Count -eq 0) { $LogBox.Text = "No log files in $DataDir yet."; return }
    $LogCombo.SelectedIndex = [Math]::Max(0, $index)
    Show-Log
}

# The end of the selected file; re-read only when it changed. The services keep their logs open.
function Show-Log {
    if ($LogCombo.SelectedIndex -lt 0) { return }
    $path = $Logs.Files[$LogCombo.SelectedIndex].FullName
    try {
        $fs = New-Object IO.FileStream($path, [IO.FileMode]::Open, [IO.FileAccess]::Read, ([IO.FileShare]'ReadWrite, Delete'))
        try {
            $stamp = "$path|$($fs.Length)|$([IO.File]::GetLastWriteTimeUtc($path).Ticks)"
            if ($stamp -eq $Logs.Stamp) { return }
            $from = [Math]::Max([long]0, $fs.Length - $LOG_TAIL_BYTES)
            $fs.Position = $from
            $text = (New-Object IO.StreamReader($fs, [Text.Encoding]::UTF8)).ReadToEnd()
        }
        finally { $fs.Dispose() }
        if ($from -gt 0) { $text = "... (the last $($LOG_TAIL_BYTES / 1KB) KB)`n$text" }
        if ($text.Length -eq 0) { $text = '(this log is empty)' }
        $Logs.Stamp = $stamp
        $LogBox.Text = $text -replace "`r?`n", "`r`n"
        $LogBox.SelectionStart = $LogBox.TextLength
        $LogBox.ScrollToCaret()
    }
    catch { $Logs.Stamp = ''; $LogBox.Text = "Could not read ${path}: $($_.Exception.GetBaseException().Message)" }
}

# Opens the service's newest non-empty log.
function Show-ServiceLog([string]$s) {
    $patterns = @("$s.*.log")
    if ($EXTRA_LOGS.ContainsKey($s)) { $patterns += $EXTRA_LOGS[$s] }
    $best = (Get-LogFiles) | Where-Object {
        $file = $_
        $file.Length -gt 0 -and @($patterns | Where-Object { $file.Name -like $_ }).Count -gt 0
    } | Sort-Object LastWriteTimeUtc -Descending | Select-Object -First 1
    $Tabs.SelectedTab = $LogTab
    if ($null -eq $best) { Add-Activity "$(Get-ServiceLabel $s) has not written a log yet."; Update-LogList ''; return }
    Update-LogList $best.FullName
}

# --- window --------------------------------------------------------------------------------------------------------
$graphics = [System.Drawing.Graphics]::FromHwnd([IntPtr]::Zero)
$Scale = $graphics.DpiX / 96
$graphics.Dispose()
function Get-Px([double]$v) { return [int][Math]::Round($v * $Scale) }

# Classic look (owner, 2026-11-30): system grey, group boxes, plain status colours, sunken status bar.
$GREEN = [System.Drawing.Color]::FromArgb(0, 128, 0)
$RED = [System.Drawing.Color]::FromArgb(192, 0, 0)
$AMBER = [System.Drawing.Color]::FromArgb(176, 96, 0)
$GRAY = [System.Drawing.Color]::FromArgb(128, 128, 128)
$GREEN_BG = [System.Drawing.Color]::FromArgb(198, 239, 206)
$RED_BG = [System.Drawing.Color]::FromArgb(255, 220, 220)
$AMBER_BG = [System.Drawing.Color]::FromArgb(255, 235, 180)
$PLAIN_BG = [System.Drawing.SystemColors]::Window

function New-Font([double]$size, [string]$style = 'Regular', [string]$family = 'Tahoma') {
    return New-Object System.Drawing.Font($family, [single]$size, [System.Drawing.FontStyle]$style)
}

function New-Label([string]$text) {
    $l = New-Object System.Windows.Forms.Label
    $l.Text = $text
    $l.Dock = 'Fill'
    $l.TextAlign = 'MiddleLeft'
    $l.Margin = New-Object System.Windows.Forms.Padding(0)
    return $l
}

function New-Button([string]$text, [int]$width) {
    $b = New-Object System.Windows.Forms.Button
    $b.Text = $text
    $b.Size = New-Object System.Drawing.Size((Get-Px $width), (Get-Px 28))
    $b.Margin = New-Object System.Windows.Forms.Padding((Get-Px 3))
    $b.UseVisualStyleBackColor = $true
    $b.FlatStyle = 'System'
    return $b
}

function New-TextBox {
    $t = New-Object System.Windows.Forms.TextBox
    $t.Multiline = $true
    $t.ReadOnly = $true
    $t.WordWrap = $false
    $t.ScrollBars = 'Both'
    $t.Dock = 'Fill'
    $t.BackColor = [System.Drawing.Color]::White
    $t.Font = New-Font 9 'Regular' 'Consolas'
    return $t
}

function Add-Activity([string]$text) {
    $ActivityBox.AppendText("$(Get-Date -Format 'HH:mm:ss')  $text`r`n")
}

function Confirm-Action([string]$question) {
    return [System.Windows.Forms.MessageBox]::Show($form, $question, $TITLE, 'YesNo', 'Warning', 'Button2') -eq 'Yes'
}

# explorer.exe hands the address to the signed-in user's browser, which then does not run elevated.
function Open-Dashboard([string]$path = '') { [Diagnostics.Process]::Start('explorer.exe', $DASHBOARD + $path) | Out-Null }

$form = New-Object System.Windows.Forms.Form
$form.Text = 'XephyGuard Server Control Panel'
$form.AutoScaleMode = 'None'
$form.Font = New-Font 8.5
$form.BackColor = [System.Drawing.SystemColors]::Control
$form.ClientSize = New-Object System.Drawing.Size((Get-Px 780), (Get-Px 650))
$form.MinimumSize = New-Object System.Drawing.Size((Get-Px 700), (Get-Px 600))
$form.StartPosition = 'CenterScreen'
$iconPath = Join-Path $PSScriptRoot 'app.ico'
if (-not (Test-Path -LiteralPath $iconPath)) { $iconPath = Join-Path $PSScriptRoot '..\windows\app.ico' }   # source tree
$appIcon = if (Test-Path -LiteralPath $iconPath) { New-Object System.Drawing.Icon $iconPath } else { [System.Drawing.SystemIcons]::Application }
$form.Icon = $appIcon

# Header
$header = New-Object System.Windows.Forms.Panel
$header.Dock = 'Top'
$header.Height = Get-Px 50
$headerIcon = New-Object System.Windows.Forms.PictureBox
# Icon.ToBitmap garbles the PNG-compressed entries of app.ico on .NET Framework; GDI+ decodes them.
$headerIcon.Image = if (Test-Path -LiteralPath $iconPath) { New-Object System.Drawing.Bitmap([System.Drawing.Image]::FromFile($iconPath), (Get-Px 36), (Get-Px 36)) } else { $appIcon.ToBitmap() }
$headerIcon.SizeMode = 'Zoom'
$headerIcon.Size = New-Object System.Drawing.Size((Get-Px 36), (Get-Px 36))
$headerIcon.Location = New-Object System.Drawing.Point((Get-Px 10), (Get-Px 6))
$titleLabel = New-Object System.Windows.Forms.Label
$titleLabel.Text = 'XephyGuard Server Control Panel'
$titleLabel.Font = New-Font 12 'Bold'
$titleLabel.AutoSize = $true
$titleLabel.Location = New-Object System.Drawing.Point((Get-Px 52), (Get-Px 6))
$subLabel = New-Object System.Windows.Forms.Label
$subLabel.Text = "Lab central computer services  |  $DASHBOARD"
$subLabel.ForeColor = [System.Drawing.SystemColors]::GrayText
$subLabel.AutoSize = $true
$subLabel.Location = New-Object System.Drawing.Point((Get-Px 54), (Get-Px 28))
$etch = New-Object System.Windows.Forms.Label
$etch.BorderStyle = 'Fixed3D'
$etch.Dock = 'Bottom'
$etch.Height = 2
$header.Controls.AddRange(@($headerIcon, $titleLabel, $subLabel, $etch))

# Service table
$table = New-Object System.Windows.Forms.TableLayoutPanel
$table.Dock = 'Fill'
$table.AutoSize = $true
$table.CellBorderStyle = 'Single'
$table.BackColor = [System.Drawing.SystemColors]::Window
$table.ColumnCount = 7
$widths = @(28, 0, 110, 100, 78, 78, 62)   # 0 = the rest
foreach ($w in $widths) {
    $style = if ($w -eq 0) { New-Object System.Windows.Forms.ColumnStyle('Percent', 100) }
    else { New-Object System.Windows.Forms.ColumnStyle('Absolute', (Get-Px $w)) }
    [void]$table.ColumnStyles.Add($style)
}
$table.RowCount = $Ids.Count + 1
[void]$table.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute', (Get-Px 24))))
$column = 0
foreach ($h in @('', 'Service', 'Port', 'Status', 'Actions', '', '')) {
    $l = New-Label $h
    $l.Font = New-Font 9 'Bold'
    $table.Controls.Add($l, $column, 0)
    $column++
}

$Rows = @{}
$row = 1
foreach ($s in $Ids) {
    [void]$table.RowStyles.Add((New-Object System.Windows.Forms.RowStyle('Absolute', (Get-Px 32))))
    $dot = New-Label ([string][char]0x25CF)
    $dot.Font = New-Font 13
    $dot.ForeColor = $GRAY
    $port = if ($KNOWN.Contains($s)) { $KNOWN[$s][1] } else { '-' }
    $status = New-Label '...'
    $status.TextAlign = 'MiddleCenter'
    $toggle = New-Button 'Start' 72
    $restart = New-Button 'Restart' 72
    $logButton = New-Button 'Logs' 56
    foreach ($b in @($toggle, $restart, $logButton)) { $b.Tag = $s; $b.Margin = New-Object System.Windows.Forms.Padding((Get-Px 2)) }
    $toggle.Add_Click({
            try { Request-Action $(if ($this.Text -eq 'Stop') { 'stop' } else { 'start' }) @($this.Tag) }
            catch { Add-Activity "ERROR: $($_.Exception.Message)" }
        })
    $restart.Add_Click({ try { Request-Action 'restart' @($this.Tag) } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
    $logButton.Add_Click({ try { Show-ServiceLog $this.Tag } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
    $table.Controls.Add($dot, 0, $row)
    $table.Controls.Add((New-Label (Get-ServiceLabel $s)), 1, $row)
    $table.Controls.Add((New-Label $port), 2, $row)
    $table.Controls.Add($status, 3, $row)
    $table.Controls.Add($toggle, 4, $row)
    $table.Controls.Add($restart, 5, $row)
    $table.Controls.Add($logButton, 6, $row)
    $Rows[$s] = @{ Dot = $dot; Status = $status; Toggle = $toggle; Restart = $restart }
    $row++
}

$servicesBox = New-Object System.Windows.Forms.GroupBox
$servicesBox.Text = 'Services'
$servicesBox.Dock = 'Top'
$servicesBox.AutoSize = $true
$servicesBox.Padding = New-Object System.Windows.Forms.Padding((Get-Px 8), (Get-Px 4), (Get-Px 8), (Get-Px 8))
$servicesBox.Controls.Add($table)

# Toolbar
$toolbar = New-Object System.Windows.Forms.FlowLayoutPanel
$toolbar.Dock = 'Fill'
$toolbar.AutoSize = $true
$StartAll = New-Button 'Start all' 96
$StopAll = New-Button 'Stop all' 96
$RestartAll = New-Button 'Restart all' 96
$DashButton = New-Button 'Open dashboard' 130
$HealthButton = New-Button 'Health check' 110
$DiagButton = New-Button 'Agent diagnostics' 130
$toolbar.Controls.AddRange(@($StartAll, $StopAll, $RestartAll, $DashButton, $HealthButton, $DiagButton))
$actionsBox = New-Object System.Windows.Forms.GroupBox
$actionsBox.Text = 'Actions'
$actionsBox.Dock = 'Top'
$actionsBox.AutoSize = $true
$actionsBox.Padding = New-Object System.Windows.Forms.Padding((Get-Px 6), (Get-Px 2), (Get-Px 6), (Get-Px 4))
$actionsBox.Controls.Add($toolbar)
$StartAll.Add_Click({ try { Request-Action 'start' $Ids -All } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
$StopAll.Add_Click({
        try { $reverse = @($Ids); [array]::Reverse($reverse); Request-Action 'stop' $reverse -All }
        catch { Add-Activity "ERROR: $($_.Exception.Message)" }
    })
$RestartAll.Add_Click({
        try { $reverse = @($Ids); [array]::Reverse($reverse); Request-Action 'restart' $reverse -All }
        catch { Add-Activity "ERROR: $($_.Exception.Message)" }
    })
$DashButton.Add_Click({ try { Open-Dashboard } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
# The dashboard's Diagnostics page (admin): where the agent <-> CCC round trip breaks, per PC (docs/DEBUGGING.md).
$DiagButton.Add_Click({ try { Open-Dashboard 'debug' } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
$HealthButton.Add_Click({
        try { $Tabs.SelectedTab = $healthTab; Start-HealthCheck }
        catch { Add-Activity "ERROR: health check: $($_.Exception.Message)" }
    })

# Tabs: activity, health check, logs
$Tabs = New-Object System.Windows.Forms.TabControl
$Tabs.Dock = 'Fill'
$activityTab = New-Object System.Windows.Forms.TabPage 'Activity'
$ActivityBox = New-TextBox
$ActivityBox.WordWrap = $true
$ActivityBox.ScrollBars = 'Vertical'
$activityTab.Controls.Add($ActivityBox)
$healthTab = New-Object System.Windows.Forms.TabPage 'Health check'
$HealthBox = New-TextBox
$HealthBox.Text = 'Press "Health check" to test the database, certificates, services and settings.'
$healthTab.Controls.Add($HealthBox)
$LogTab = New-Object System.Windows.Forms.TabPage 'Server logs'
$LogBox = New-TextBox
$logBar = New-Object System.Windows.Forms.FlowLayoutPanel
$logBar.Dock = 'Top'
$logBar.AutoSize = $true
$LogCombo = New-Object System.Windows.Forms.ComboBox
$LogCombo.DropDownStyle = 'DropDownList'
$LogCombo.Width = Get-Px 340
$LogCombo.MaxDropDownItems = 20
$LogCombo.Margin = New-Object System.Windows.Forms.Padding((Get-Px 3), (Get-Px 6), (Get-Px 3), (Get-Px 3))
$logRefresh = New-Button 'Refresh' 80
$LogFollow = New-Object System.Windows.Forms.CheckBox
$LogFollow.Text = 'Follow new lines'
$LogFollow.AutoSize = $true
$LogFollow.Margin = New-Object System.Windows.Forms.Padding((Get-Px 8), (Get-Px 8), 0, 0)
$logBar.Controls.AddRange(@($LogCombo, $logRefresh, $LogFollow))
$LogCombo.Add_SelectionChangeCommitted({ $Logs.Stamp = ''; Show-Log })
$logRefresh.Add_Click({ try { Update-LogList '' } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
$LogTab.Controls.Add($LogBox)   # Fill first, then the bar docked above it
$LogTab.Controls.Add($logBar)
$Tabs.TabPages.AddRange(@($activityTab, $healthTab, $LogTab))
$Tabs.Add_SelectedIndexChanged({
        if ($Tabs.SelectedTab -eq $LogTab -and $Logs.Files.Count -eq 0) {
            try { Update-LogList '' } catch { Add-Activity "ERROR: $($_.Exception.Message)" }
        }
    })

# Sunken status bar: service summary + hint
$footer = New-Object System.Windows.Forms.StatusStrip
$footer.RenderMode = 'System'
$Summary = New-Object System.Windows.Forms.ToolStripStatusLabel
$Summary.Text = 'Checking...'
$Summary.BorderSides = 'All'
$Summary.BorderStyle = 'SunkenOuter'
$Summary.AutoSize = $false
$Summary.Width = Get-Px 230
$Summary.TextAlign = 'MiddleLeft'
$footerHint = New-Object System.Windows.Forms.ToolStripStatusLabel
$footerHint.Text = 'Closing this window keeps the panel near the clock; its icon''s Exit closes it. The server keeps running.'
$footerHint.Spring = $true
$footerHint.TextAlign = 'MiddleLeft'
$footerHint.BorderSides = 'All'
$footerHint.BorderStyle = 'SunkenOuter'
[void]$footer.Items.AddRange([System.Windows.Forms.ToolStripItem[]]@($Summary, $footerHint))

function New-Gap { $g = New-Object System.Windows.Forms.Panel; $g.Dock = 'Top'; $g.Height = Get-Px 6; return $g }
$tabsHost = New-Object System.Windows.Forms.Panel
$tabsHost.Dock = 'Fill'
$tabsHost.Padding = New-Object System.Windows.Forms.Padding((Get-Px 8), (Get-Px 4), (Get-Px 8), (Get-Px 6))
$tabsHost.Controls.Add($Tabs)
$servicesHost = New-Object System.Windows.Forms.Panel
$servicesHost.Dock = 'Top'
$servicesHost.AutoSize = $true
$servicesHost.Padding = New-Object System.Windows.Forms.Padding((Get-Px 8), 0, (Get-Px 8), 0)
$servicesHost.Controls.AddRange(@($actionsBox, (New-Gap), $servicesBox))

# Docking runs from the last control added to the first.
$form.Controls.AddRange(@($tabsHost, $footer, $servicesHost, (New-Gap), $header))

# Tray icon
$tray = New-Object System.Windows.Forms.NotifyIcon
$tray.Icon = $appIcon
$tray.Text = 'XephyGuard Server'
$menu = New-Object System.Windows.Forms.ContextMenuStrip
$showItem = $menu.Items.Add('Open control panel')
$dashItem = $menu.Items.Add('Open dashboard')
[void]$menu.Items.Add('-')
$exitItem = $menu.Items.Add('Exit (the server keeps running)')
$tray.ContextMenuStrip = $menu
function Show-Panel { $form.Show(); $form.WindowState = 'Normal'; $form.Activate() }
$showItem.Add_Click({ Show-Panel })
$tray.Add_DoubleClick({ Show-Panel })
$dashItem.Add_Click({ try { Open-Dashboard } catch { Add-Activity "ERROR: $($_.Exception.Message)" } })
$Quit = @{ Requested = $false; Hinted = $false }   # only the tray's Exit ends the panel; the window's X hides it
$exitItem.Add_Click({ $Quit.Requested = $true; $form.Close() })
$form.Add_Resize({ if ($form.WindowState -eq 'Minimized') { $form.Hide() } })
# Windows may apply the launcher's "minimized" to the first window: always come up visible.
$form.Add_Shown({ Show-Panel })

function Update-View {
    $running = 0
    $busy = Test-Busy
    foreach ($s in $Ids) {
        $state = Get-State $s
        $r = $Rows[$s]
        switch ($state) {
            'Running' { $color = $GREEN; $text = 'Running'; $running++ }
            'Stopped' { $color = $RED; $text = 'Stopped' }
            'StartPending' { $color = $AMBER; $text = 'Starting...' }
            'StopPending' { $color = $AMBER; $text = 'Stopping...' }
            'NotInstalled' { $color = $GRAY; $text = 'Not installed' }
            default { $color = $AMBER; $text = $state }
        }
        $r.Dot.ForeColor = $color
        $r.Status.Text = $text
        $r.Status.ForeColor = $color
        $r.Status.BackColor = if ($color -eq $GREEN) { $GREEN_BG } elseif ($color -eq $RED) { $RED_BG } elseif ($color -eq $AMBER) { $AMBER_BG } else { $PLAIN_BG }
        $r.Toggle.Text = if ($state -eq 'Running') { 'Stop' } else { 'Start' }
        $r.Toggle.Enabled = -not $busy -and ($state -eq 'Running' -or $state -eq 'Stopped')
        $r.Restart.Enabled = -not $busy -and $state -eq 'Running'
        $was = if ($LastState.ContainsKey($s)) { $LastState[$s] } else { '' }
        if ($was -eq 'Running' -and $state -ne 'Running' -and -not $Expected.ContainsKey($s)) {
            $message = "$(Get-ServiceLabel $s) stopped, not from this panel."
            Add-Activity "WARNING: $message"
            $tray.ShowBalloonTip(5000, $TITLE, $message, 'Warning')
        }
        if ($state -eq 'Stopped') { $Expected.Remove($s) }
        $LastState[$s] = $state
    }
    foreach ($b in @($StartAll, $StopAll, $RestartAll)) { $b.Enabled = -not $busy }
    $total = $Ids.Count
    if ($running -eq $total) { $Summary.Text = "All $total services are running."; $Summary.ForeColor = $GREEN }
    elseif ($running -eq 0) { $Summary.Text = 'The server is stopped.'; $Summary.ForeColor = $RED }
    else { $Summary.Text = "$running of $total services are running."; $Summary.ForeColor = $AMBER }
    $tray.Text = "XephyGuard Server: $running of $total running"
}

$timer = New-Object System.Windows.Forms.Timer
$timer.Interval = 1000
$timer.Add_Tick({
        try {
            Step-Operations
            Update-View
            Step-HealthCheck
            if ($LogFollow.Checked -and $Tabs.SelectedTab -eq $LogTab) { Show-Log }
        }
        catch { Add-Activity "ERROR: $($_.Exception.Message)" }
    })

$form.Add_FormClosing({
        param($source, $e)
        if ($e.CloseReason -ne 'UserClosing') { return }   # sign-out, shutdown, Task Manager: let it end
        if (-not $Quit.Requested) {
            # The window's X (or Alt+F4): keep running near the clock, like minimize.
            $e.Cancel = $true
            $form.Hide()
            if (-not $Quit.Hinted) {
                $Quit.Hinted = $true
                $tray.ShowBalloonTip(4000, $TITLE, 'The control panel is still running here. Right-click the icon and choose Exit to close it.', 'Info')
            }
            return
        }
        $Quit.Requested = $false
        if ((Test-Busy) -and
            -not (Confirm-Action "Services are still starting or stopping; the remaining steps will not run.`n`nExit anyway?")) {
            $e.Cancel = $true
        }
    })

Add-Activity "Program folder: $ProgramDir"
Add-Activity "Data folder: $DataDir"
Update-View
$tray.Visible = $true
$timer.Start()
try { [System.Windows.Forms.Application]::Run($form) }
finally {
    $timer.Stop()
    $tray.Visible = $false
    $tray.Dispose()
    $mutex.Dispose()
}
exit 0

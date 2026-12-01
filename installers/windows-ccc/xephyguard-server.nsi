; XephyGuard Server (native CCC, proxy_only, no Docker) installer for Windows 10/11 x64 (DECISIONS #34).
; Packs the folder build-exe.sh stages; builds on Linux or Windows with NSIS 3:
;   makensis -DVERSION=0.1.0 xephyguard-server.nsi      (STAGE_DIR defaults to ../../dist/xephyguard-server-<ver>-win64)
; Interactive only. Program dir: Program Files\XephyGuard Server (read-only once set up). Data dir: fixed
; ProgramData\XephyGuard Server, apart from the agent's ProgramData\XephyGuard (owner, 2026-11-30).
;
; Order: stop our services (upgrade) -> files -> vc_redist -> preflight (first install only, as the .deb) ->
; firstrun.ps1 (plan step 5.3). firstrun.ps1 gets its input only from environment variables, never a command line:
;   XG_SETUP_PROGRAM_DIR, XG_SETUP_DATA_DIR, XG_SETUP_CCC_IP, XG_SETUP_LAB_SUBNET, XG_SETUP_LAB_NAME
Unicode true
SetCompressor /SOLID lzma
!include "MUI2.nsh"
!include "LogicLib.nsh"
!include "x64.nsh"
!include "WinVer.nsh"
!include "nsDialogs.nsh"
!include "WordFunc.nsh"
!include "TextFunc.nsh"
!include "StrFunc.nsh"
${StrLoc}

!ifndef VERSION
  !define VERSION "0.1.0"
!endif
!ifndef STAGE_DIR
  !define STAGE_DIR "..\..\dist\xephyguard-server-${VERSION}-win64"
!endif
!define UNINST_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuardServer"
!define APP_KEY "Software\XephyGuard Server"


Name "XephyGuard Server ${VERSION}"
OutFile "..\..\dist\XephyGuard-Server-Setup-${VERSION}.exe"   ; dist/ is gitignored
InstallDir "$PROGRAMFILES64\XephyGuard Server"
RequestExecutionLevel admin
ShowInstDetails show
!define MUI_ICON "..\windows\app.ico"
!define MUI_UNICON "..\windows\app.ico"
VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "XephyGuard Server"
VIAddVersionKey "CompanyName" "Xerophyte Labs"
VIAddVersionKey "FileDescription" "XephyGuard Server (CCC) Setup"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "LegalCopyright" "Xerophyte Labs"

Var DATADIR
Var CCCIP
Var SUBNET
Var LABNAME
Var Hwnd_IP
Var Hwnd_NAME

!define MUI_FINISHPAGE_NOAUTOCLOSE   ; keep the setup details on screen until Next is pressed
; The control panel window (xephyguard-control.ps1, DECISIONS #38); -Detach closes the console it starts with.
!define PANEL_ARGS '-NoProfile -STA -ExecutionPolicy Bypass -WindowStyle Hidden -File "$INSTDIR\xephyguard-control.ps1" -Detach'

!insertmacro MUI_PAGE_DIRECTORY
Page custom LabPage LabPageLeave
!insertmacro MUI_PAGE_INSTFILES
!define MUI_FINISHPAGE_RUN
!define MUI_FINISHPAGE_RUN_TEXT "Open the XephyGuard Control Panel"
!define MUI_FINISHPAGE_RUN_FUNCTION OpenControlPanel
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "English"

!macro SetEnv NAME VALUE
  System::Call 'kernel32::SetEnvironmentVariable(t "${NAME}", t "${VALUE}") i'
!macroend

; Runs sc.exe ACTION on each WinSW service, one per ccc-deploy/native/winsw/*.xml.in (test.sh checks the list);
; errors (not installed, already stopped) are ignored. MySQL last: the others use it.
!macro ForEachService ACTION
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-nginx'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-php'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-reverb'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-queue'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-scheduler'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-analysis'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-proxy'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-discovery'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-screen'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-runner'
  Pop $R9
  nsExec::ExecToLog 'sc.exe ${ACTION} xephyguard-mysql'
  Pop $R9
!macroend

; sc.exe stop returns at once, but MySQL may take up to its 120 s stop timeout, and its files (mysql\bin\*.dll) stay
; locked until then: "Error opening file for writing". Stop-Service waits until every service has stopped. Fixed text.
!macro StopServicesAndWait
  !insertmacro ForEachService "stop"
  nsExec::ExecToLog 'powershell.exe -NoProfile -NonInteractive -Command "Get-Service -Name xephyguard-* -ErrorAction SilentlyContinue | Stop-Service -Force -ErrorAction SilentlyContinue"'
  Pop $R9
  Sleep 2000
!macroend

!macro ControlShortcut NAME ACTION
  CreateShortcut "$SMPROGRAMS\XephyGuard Server\${NAME}.lnk" "$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" \
    '-NoProfile -ExecutionPolicy Bypass -File "$INSTDIR\xephyguard-server.ps1" ${ACTION} -Pause'
!macroend

; The finish page checkbox. The installer runs elevated, so the panel starts without a second UAC prompt.
Function OpenControlPanel
  ${DisableX64FSRedirection}
  Exec '"$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" ${PANEL_ARGS}'
  ${EnableX64FSRedirection}
FunctionEnd

Function .onInit
  ${If} ${Silent}
    Abort   ; no silent mode: lab IP and name are asked on a page
  ${EndIf}
  ${IfNot} ${RunningX64}
  ${OrIfNot} ${AtLeastWin10}
    MessageBox MB_ICONSTOP "XephyGuard Server needs 64-bit Windows 10 or 11."
    Abort
  ${EndIf}
  UserInfo::GetAccountType
  Pop $0
  ${If} $0 != "Admin"
    MessageBox MB_ICONSTOP "Run this setup as an administrator."
    Abort
  ${EndIf}
  SetRegView 64
  SetShellVarContext all
  StrCpy $DATADIR "$COMMONPROGRAMDATA\XephyGuard Server"
  StrCpy $LABNAME "Computer Lab"
  ReadRegStr $0 HKLM "${APP_KEY}" "ProgramDir"
  ${If} $0 != ""
    StrCpy $INSTDIR $0   ; upgrade: same folder as before
  ${EndIf}
  InitPluginsDir
FunctionEnd

; IsIPv4 IN -> $R0 = 1 when IN is a dotted quad of 0-255 without leading zeros.
Function IsIPv4
  Exch $R1
  Push $R2
  Push $R3
  Push $R4
  StrCpy $R0 0
  ${WordFind} "$R1" "." "E#" $R2
  ${IfNot} ${Errors}
  ${AndIf} $R2 == 4
    StrCpy $R0 1
    ${For} $R3 1 4
      ${WordFind} "$R1" "." "E+$R3" $R2
      IntOp $R4 $R2 + 0
      ${If} ${Errors}
      ${OrIf} "$R4" != "$R2"
      ${OrIf} $R4 > 255
        StrCpy $R0 0
      ${EndIf}
    ${Next}
  ${EndIf}
  Pop $R4
  Pop $R3
  Pop $R2
  Pop $R1
FunctionEnd

Function LabPage
  !insertmacro MUI_HEADER_TEXT "Lab network" "The lab PCs reach this server at the address you choose."
  nsDialogs::Create 1018
  Pop $0
  ${If} $0 == error
    Abort
  ${EndIf}
  ${NSD_CreateLabel} 0 0 100% 20u "This PC's fixed IP on the lab network and the lab subnet (pick one, or type 'IP NET/BITS', e.g. 192.168.10.1 192.168.10.0/24):"
  Pop $0
  ${NSD_CreateComboBox} 0 22u 100% 80u ""
  Pop $Hwnd_IP
  ; IPv4 addresses with their network, written by PowerShell to a file named in an environment variable.
  !insertmacro SetEnv "XG_IPS_FILE" "$PLUGINSDIR\ips.txt"
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "Get-NetIPAddress -AddressFamily IPv4 -AddressState Preferred | Where-Object { $$_.IPAddress -notlike '127.*' -and $$_.IPAddress -notlike '169.254.*' } | ForEach-Object { $$a = $$_; $$o = [Net.IPAddress]::Parse($$a.IPAddress).GetAddressBytes(); $$p = [int]$$a.PrefixLength; $$n = 0..3 | ForEach-Object { $$o[$$_] -band ((0xFF -shl (8 - [Math]::Max(0, [Math]::Min(8, $$p - 8 * $$_)))) -band 0xFF) }; '{0} {1}/{2} ({3})' -f $$a.IPAddress, ($$n -join '.'), $$p, $$a.InterfaceAlias } | Set-Content -Encoding ASCII -Path $$env:XG_IPS_FILE"`
  Pop $0
  ClearErrors
  FileOpen $1 "$PLUGINSDIR\ips.txt" r
  ${IfNot} ${Errors}
    ${Do}
      FileRead $1 $2
      ${If} ${Errors}
        ${ExitDo}
      ${EndIf}
      ${TrimNewLines} "$2" $2
      ${If} $2 != ""
        ${NSD_CB_AddString} $Hwnd_IP $2
      ${EndIf}
    ${Loop}
    FileClose $1
  ${EndIf}
  ${If} $CCCIP != ""
    ${NSD_SetText} $Hwnd_IP "$CCCIP $SUBNET"
  ${Else}
    SendMessage $Hwnd_IP ${CB_SETCURSEL} 0 0
  ${EndIf}
  ${NSD_CreateLabel} 0 50u 100% 12u "Lab name (shown on the dashboard):"
  Pop $0
  ${NSD_CreateText} 0 64u 100% 12u "$LABNAME"
  Pop $Hwnd_NAME
  ${NSD_Edit_SetTextLimit} $Hwnd_NAME 64
  nsDialogs::Show
FunctionEnd

Function LabPageLeave
  ${NSD_GetText} $Hwnd_IP $0
  ${NSD_GetText} $Hwnd_NAME $LABNAME
  ${WordFind} "$0" " " "E+1" $CCCIP
  ${WordFind} "$0" " " "E+2" $SUBNET
  ${WordFind} "$SUBNET" "/" "E+1" $1
  ${WordFind} "$SUBNET" "/" "E+2" $2
  IntOp $3 $2 + 0
  Push $CCCIP
  Call IsIPv4
  StrCpy $4 $R0
  Push $1
  Call IsIPv4
  ${If} $4 != 1
  ${OrIf} $R0 != 1
  ${OrIf} "$3" != "$2"
  ${OrIf} $3 < 8
  ${OrIf} $3 > 32
    MessageBox MB_ICONEXCLAMATION "Choose an address from the list, or type the IP and subnet, e.g. 192.168.10.1 192.168.10.0/24"
    Abort
  ${EndIf}
  ; Same characters as the server's check (EnvWriter); ASCII punctuation outside . _ ( ) - is refused here already.
  StrLen $0 $LABNAME
  ${If} $0 < 1
    MessageBox MB_ICONEXCLAMATION "Enter a lab name."
    Abort
  ${EndIf}
  ; In a variable: the ' and ` in the list would end the string inside the StrLoc macro.
  StrCpy $5 "!$\"#$$%&'*+,/:;<=>?@[\]^`{|}~$\t"
  ${For} $1 0 $0
    StrCpy $2 $LABNAME 1 $1
    ${StrLoc} $3 "$5" "$2" ">"
    ${If} $2 != ""
    ${AndIf} $3 != ""
      MessageBox MB_ICONEXCLAMATION "Lab name: use letters, digits, spaces or . _ ( ) - only."
      Abort
    ${EndIf}
  ${Next}
FunctionEnd

Section "XephyGuard Server" SecMain
  DetailPrint "Stopping XephyGuard Server services (upgrade)..."
  !insertmacro StopServicesAndWait

  SetOutPath "$INSTDIR"
  File /r "${STAGE_DIR}\*.*"
  WriteUninstaller "$INSTDIR\uninstall.exe"
  WriteRegStr HKLM "${APP_KEY}" "ProgramDir" "$INSTDIR"
  WriteRegStr HKLM "${APP_KEY}" "DataDir" "$DATADIR"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayName" "XephyGuard Server"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKLM "${UNINST_KEY}" "Publisher" "Xerophyte Labs"
  WriteRegStr HKLM "${UNINST_KEY}" "UninstallString" '"$INSTDIR\uninstall.exe"'
  WriteRegDWORD HKLM "${UNINST_KEY}" "NoModify" 1
  WriteRegDWORD HKLM "${UNINST_KEY}" "NoRepair" 1
  CreateDirectory "$SMPROGRAMS\XephyGuard Server"
  CreateShortcut "$SMPROGRAMS\XephyGuard Server\Uninstall XephyGuard Server.lnk" "$INSTDIR\uninstall.exe"
  ; Start / Stop / Status run xephyguard-server.ps1, which asks for administrator rights itself (plan step 5.4).
  ; No file-system redirection: the shortcuts must name the 64-bit powershell.exe, not SysWOW64.
  WriteINIStr "$SMPROGRAMS\XephyGuard Server\XephyGuard Dashboard.url" "InternetShortcut" "URL" "https://127.0.0.1/"
  ${DisableX64FSRedirection}
  CreateShortcut "$SMPROGRAMS\XephyGuard Server\XephyGuard Control Panel.lnk" "$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" \
    '${PANEL_ARGS}' "$INSTDIR\app.ico" 0 SW_SHOWMINIMIZED
  CreateShortcut "$DESKTOP\XephyGuard Control Panel.lnk" "$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" \
    '${PANEL_ARGS}' "$INSTDIR\app.ico" 0 SW_SHOWMINIMIZED
  !insertmacro ControlShortcut "Start XephyGuard Server" "start"
  !insertmacro ControlShortcut "Stop XephyGuard Server" "stop"
  !insertmacro ControlShortcut "XephyGuard Server Status" "status"
  ${EnableX64FSRedirection}

  DetailPrint "Installing the Visual C++ runtime (PHP and MySQL need it)..."
  ExecWait '"$INSTDIR\redist\vc_redist.x64.exe" /install /quiet /norestart' $0
  ${If} $0 != 0
  ${AndIf} $0 != 1638   ; a newer version is installed
  ${AndIf} $0 != 3010   ; installed, reboot later
    MessageBox MB_ICONSTOP "The Visual C++ runtime did not install (code $0). Install redist\vc_redist.x64.exe by hand, then run this setup again."
    Abort
  ${EndIf}

  ; Environment for artisan, as installers/linux-ccc/xephyguard-server sets it; children inherit it.
  !insertmacro SetEnv "XG_ENV_DIR" "$DATADIR"
  !insertmacro SetEnv "LARAVEL_STORAGE_PATH" "$DATADIR\storage"
  !insertmacro SetEnv "LOG_CHANNEL" "stderr"
  ${IfNot} ${FileExists} "$DATADIR\.env"
    DetailPrint "Checking this PC (preflight)..."
    nsExec::ExecToLog '"$INSTDIR\php\php.exe" -d extension_dir="$INSTDIR\php\ext" "$INSTDIR\server\artisan" xephyguard:preflight --data-dir="$DATADIR"'
    Pop $0
    ${If} $0 != 0
      MessageBox MB_ICONSTOP "This PC is not ready for XephyGuard Server; nothing was set up. Fix the items marked in the details list, then run this setup again (or uninstall)."
      Abort
    ${EndIf}
  ${EndIf}

  !insertmacro SetEnv "XG_SETUP_PROGRAM_DIR" "$INSTDIR"
  !insertmacro SetEnv "XG_SETUP_DATA_DIR" "$DATADIR"
  !insertmacro SetEnv "XG_SETUP_CCC_IP" "$CCCIP"
  !insertmacro SetEnv "XG_SETUP_LAB_SUBNET" "$SUBNET"
  !insertmacro SetEnv "XG_SETUP_LAB_NAME" "$LABNAME"
  ${IfNot} ${FileExists} "$INSTDIR\firstrun.ps1"
    MessageBox MB_ICONSTOP "firstrun.ps1 is missing from this build (plan step 5.3): files are copied, setup is not finished."
    Abort
  ${EndIf}
  DetailPrint "Setting up the server (database, certificates, services)..."
  nsExec::ExecToLog 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$INSTDIR\firstrun.ps1"'
  Pop $0
  ${If} $0 != 0
    MessageBox MB_ICONSTOP "Setup stopped (code $0). The details list and $DATADIR\install.log say what to fix; run this setup again to continue."
    Abort
  ${EndIf}
SectionEnd

; Removes services, firewall group, lab CA trust, program files and shortcuts; asks before deleting data (plan step 6.3).
Section "Uninstall"
  SetRegView 64
  SetShellVarContext all
  ReadRegStr $DATADIR HKLM "${APP_KEY}" "DataDir"
  ${If} $DATADIR == ""
    StrCpy $DATADIR "$COMMONPROGRAMDATA\XephyGuard Server"
  ${EndIf}

  !insertmacro StopServicesAndWait
  !insertmacro ForEachService "delete"

  ; Remove firewall group XephyGuard Server and the lab CA cert from LocalMachine\Root before deleting data (firstrun.ps1 adds both).
  DetailPrint "Removing firewall rules and lab CA certificate..."
  !insertmacro SetEnv "XG_UNINSTALL_DATA_DIR" "$DATADIR"
  ${DisableX64FSRedirection}
  nsExec::ExecToLog `"$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "$$ErrorActionPreference = 'SilentlyContinue'; Get-NetFirewallRule -Group 'XephyGuard Server' | Remove-NetFirewallRule; $$d = [Environment]::GetEnvironmentVariable('XG_UNINSTALL_DATA_DIR'); if ($$d -and (Test-Path -LiteralPath $$d) -and -not ([IO.File]::GetAttributes($$d) -band [IO.FileAttributes]::ReparsePoint)) { $$caDir = Join-Path $$d 'ca'; $$caFile = Join-Path $$caDir 'ca.crt'; if ((Test-Path -LiteralPath $$caFile) -and -not ([IO.File]::GetAttributes($$caDir) -band [IO.FileAttributes]::ReparsePoint) -and -not ([IO.File]::GetAttributes($$caFile) -band [IO.FileAttributes]::ReparsePoint)) { $$ca = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $$caFile; if ($$ca.Thumbprint -match '^[0-9A-Fa-f]{40,64}$$') { $$p = 'Cert:\LocalMachine\Root\' + $$ca.Thumbprint; if (Test-Path -LiteralPath $$p) { Remove-Item -LiteralPath $$p } } } }"`
  Pop $R9
  ${EnableX64FSRedirection}

  ; Only the folders build-exe.sh stages: the user may have chosen a folder with other files in it.
  RMDir /r "$INSTDIR\server"
  RMDir /r "$INSTDIR\data"
  RMDir /r "$INSTDIR\analysis"
  RMDir /r "$INSTDIR\proxy"
  RMDir /r "$INSTDIR\ccc-deploy"
  RMDir /r "$INSTDIR\services"
  RMDir /r "$INSTDIR\php"
  RMDir /r "$INSTDIR\nginx"
  RMDir /r "$INSTDIR\mysql"
  RMDir /r "$INSTDIR\python"
  RMDir /r "$INSTDIR\winsw"
  RMDir /r "$INSTDIR\redist"
  RMDir /r "$INSTDIR\screen"
  RMDir /r "$INSTDIR\runner"
  Delete "$INSTDIR\firstrun.ps1"
  Delete "$INSTDIR\xephyguard-server.ps1"
  Delete "$INSTDIR\xephyguard-control.ps1"
  Delete "$INSTDIR\app.ico"
  Delete "$DESKTOP\XephyGuard Control Panel.lnk"
  Delete "$INSTDIR\uninstall.exe"
  RMDir "$INSTDIR"
  RMDir /r "$SMPROGRAMS\XephyGuard Server"

  ${If} $DATADIR != ""
  ${AndIf} $DATADIR != "$COMMONPROGRAMDATA"
  ${AndIf} ${FileExists} "$DATADIR\*.*"
    MessageBox MB_YESNO|MB_ICONQUESTION|MB_DEFBUTTON2 "Remove XephyGuard Server data in $DATADIR (database, certificates, .env, logs)?$\r$\n$\r$\nChoose No to keep your data for a later reinstall." /SD IDNO IDNO keep_data
    DetailPrint "Removing data folder $DATADIR..."
    !insertmacro SetEnv "XG_UNINSTALL_DATA_DIR" "$DATADIR"
    ${DisableX64FSRedirection}
    nsExec::ExecToLog `"$SYSDIR\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "$$d = [Environment]::GetEnvironmentVariable('XG_UNINSTALL_DATA_DIR'); $$s = New-Object System.Collections.Stack; $$s.Push($$d); while ($$s.Count -gt 0) { $$p = $$s.Pop(); if ([IO.File]::GetAttributes($$p) -band [IO.FileAttributes]::ReparsePoint) { Write-Output ('Refusing link: ' + $$p); exit 2 }; foreach ($$e in [IO.Directory]::GetFileSystemEntries($$p)) { if ([IO.File]::GetAttributes($$e) -band [IO.FileAttributes]::ReparsePoint) { Write-Output ('Refusing link: ' + $$e); exit 2 }; if ([IO.Directory]::Exists($$e)) { $$s.Push($$e) } } }"`
    Pop $R9
    ${EnableX64FSRedirection}
    ${If} $R9 == 0
      RMDir /r "$DATADIR"
    ${Else}
      MessageBox MB_ICONEXCLAMATION "Did not delete $DATADIR because it contains a link or unreadable entry. Remove it manually."
    ${EndIf}
    keep_data:
  ${EndIf}

  DeleteRegKey HKLM "${UNINST_KEY}"
  DeleteRegKey HKLM "${APP_KEY}"
SectionEnd

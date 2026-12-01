; XephyGuard agent installer for Windows (NSIS 3; builds on Linux with `makensis`).
;
; Interactive:  XephyGuard-Setup-${VERSION}.exe
; Silent:       XephyGuard-Setup-${VERSION}.exe /S /ENROLLKEY=<key> /CAFP=<sha256> [/CCC=<address>]
;               (GPO startup script, Intune Win32 app, PDQ Deploy, or imaging task sequence;
;                /KEY=<key> is also accepted as a backward-compatible alias for /ENROLLKEY=)
;
Unicode true
!include "MUI2.nsh"
!include "FileFunc.nsh"
!include "LogicLib.nsh"
!include "x64.nsh"
!include "nsDialogs.nsh"

!ifndef VERSION
  !define VERSION "0.1.0"
!endif
!ifndef BUILD_DIR
  !define BUILD_DIR "..\..\agent\build-windows\Release"
!endif
!ifndef DEFAULT_CCC
  !define DEFAULT_CCC ""
!endif
!ifndef DEFAULT_KEY
  !define DEFAULT_KEY ""
!endif
!ifndef DEFAULT_CAFP
  !define DEFAULT_CAFP ""
!endif
!ifndef CCC_API_PORT
  !define CCC_API_PORT "8443"
!endif
!ifndef CCC_DISCOVERY_PORT
  !define CCC_DISCOVERY_PORT "47474"
!endif
!define SVC_FAILURE_ARGS 'reset= 86400 actions= restart/5000/restart/5000/restart/15000'

Name "XephyGuard Agent ${VERSION}"
OutFile "XephyGuard-Setup-${VERSION}.exe"
InstallDir "$PROGRAMFILES64\XephyGuard"
RequestExecutionLevel admin
ShowInstDetails show
SetOverwrite on

!define MUI_ICON "app.ico"
!define MUI_UNICON "app.ico"

VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "XephyGuard Agent"
VIAddVersionKey "CompanyName" "Xerophyte Labs"
VIAddVersionKey "LegalCopyright" "Copyright (C) 2026 Xerophyte Labs. All rights reserved."
VIAddVersionKey "FileDescription" "XephyGuard Academic Security Agent Setup"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "OriginalFilename" "XephyGuard-Setup-${VERSION}.exe"

Var KEY
Var CCC
Var CAFP
Var ALREADY_ENROLLED
Var SVC_FAILURE_DISABLED

; Dialog control handles
Var Dialog
Var Hwnd_CCC
Var Hwnd_KEY
Var Hwnd_CAFP

!define MUI_CUSTOMFUNCTION_ABORT RestoreServiceFailure
!insertmacro MUI_PAGE_LICENSE "notice.txt"
Page custom ServerConfigPage ServerConfigPageLeave
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "English"

; Sets $ALREADY_ENROLLED to "1" when agent.crt exists and agent.toml [identity] has a non-empty token.
Function CheckAlreadyEnrolled
  StrCpy $ALREADY_ENROLLED "0"
  ${IfNot} ${FileExists} "$COMMONPROGRAMDATA\XephyGuard\agent.crt"
    Return
  ${EndIf}
  ${IfNot} ${FileExists} "$COMMONPROGRAMDATA\XephyGuard\agent.toml"
    Return
  ${EndIf}
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", t "$COMMONPROGRAMDATA\XephyGuard")'
  nsExec::ExecToStack `powershell.exe -NoProfile -NonInteractive -Command "$$t = Join-Path $$env:XG_INST_CFGDIR 'agent.toml'; $$inId = $$false; foreach ($$l in [IO.File]::ReadAllLines($$t)) { $$s = $$l.Trim(); if ($$s -match '^\[([^\]]+)\]') { $$inId = ($$matches[1].Trim() -eq 'identity'); continue }; if ($$inId -and $$s -match '^token\s*=\s*(?:\x22([^\x22]*)\x22|\x27([^\x27]*)\x27)') { if (($$matches[1] + $$matches[2]).Length -gt 0) { exit 0 }; exit 1 } }; exit 1"`
  Pop $0
  Pop $1
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", i 0)'
  ${If} $0 == 0
    StrCpy $ALREADY_ENROLLED "1"
  ${EndIf}
FunctionEnd

; Update [ccc] (when host/ca_fingerprint supplied) and [paths] helper in agent.toml without wiping [identity] or other [paths].
Function UpdateAgentToml
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", t "$COMMONPROGRAMDATA\XephyGuard")'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CCC", t "$CCC")'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CAFP", t "$CAFP")'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_HELPER", t "$INSTDIR\xephyguard-helper.exe")'
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "$$p = Join-Path $$env:XG_INST_CFGDIR 'agent.toml'; $$tmp = $$p + '.tmp'; $$ccc = $$env:XG_INST_CCC; $$fp = $$env:XG_INST_CAFP; $$hlp = $$env:XG_INST_HELPER; $$q = [string][char]34; $$fmt = { param($$k, $$v) $$k + ' = ' + $$q + $$v.Replace('\', '\\').Replace($$q, ('\' + $$q)) + $$q }; $$out = [Collections.Generic.List[string]]::new(); $$sec = ''; $$sawCcc = $$false; $$wH = $$false; $$wF = $$false; $$sawPaths = $$false; $$wHlp = $$false; foreach ($$l in [IO.File]::ReadAllLines($$p)) { $$s = $$l.Trim(); if ($$s -match '^\[([^\]]+)\]') { if ($$sec -eq 'ccc') { if ($$ccc -and -not $$wH) { $$out.Add((& $$fmt 'host' $$ccc)); $$wH = $$true }; if ($$fp -and -not $$wF) { $$out.Add((& $$fmt 'ca_fingerprint' $$fp)); $$wF = $$true } } elseif ($$sec -eq 'paths') { if ($$hlp -and -not $$wHlp) { $$out.Add((& $$fmt 'helper' $$hlp)); $$wHlp = $$true } }; $$sec = $$matches[1].Trim(); if ($$sec -eq 'ccc') { $$sawCcc = $$true }; if ($$sec -eq 'paths') { $$sawPaths = $$true }; $$out.Add($$l); continue }; if ($$sec -eq 'ccc') { if ($$ccc -and $$s -match '^host\s*=') { if (-not $$wH) { $$out.Add((& $$fmt 'host' $$ccc)); $$wH = $$true }; continue }; if ($$fp -and $$s -match '^ca_fingerprint\s*=') { if (-not $$wF) { $$out.Add((& $$fmt 'ca_fingerprint' $$fp)); $$wF = $$true }; continue } } elseif ($$sec -eq 'paths') { if ($$hlp -and $$s -match '^helper\s*=') { if (-not $$wHlp) { $$out.Add((& $$fmt 'helper' $$hlp)); $$wHlp = $$true }; continue } }; $$out.Add($$l) }; if ($$sec -eq 'ccc') { if ($$ccc -and -not $$wH) { $$out.Add((& $$fmt 'host' $$ccc)) }; if ($$fp -and -not $$wF) { $$out.Add((& $$fmt 'ca_fingerprint' $$fp)) } } elseif ($$sec -eq 'paths') { if ($$hlp -and -not $$wHlp) { $$out.Add((& $$fmt 'helper' $$hlp)) } }; if (-not $$sawCcc -and ($$ccc -or $$fp)) { $$out.Add(''); $$out.Add('[ccc]'); if ($$ccc) { $$out.Add((& $$fmt 'host' $$ccc)) }; $$out.Add('api_port = ${CCC_API_PORT}'); $$out.Add('discovery_port = ${CCC_DISCOVERY_PORT}'); if ($$fp) { $$out.Add((& $$fmt 'ca_fingerprint' $$fp)) } }; if (-not $$sawPaths -and $$hlp) { $$out.Add(''); $$out.Add('[paths]'); $$out.Add((& $$fmt 'helper' $$hlp)) }; [IO.File]::WriteAllLines($$tmp, $$out, [Text.UTF8Encoding]::new($$false)); [IO.File]::Replace($$tmp, $$p, [NullString]::Value)"`
  Pop $0
  ${If} $0 != 0
    DetailPrint "WARNING: updating agent.toml failed (exit $0)."
  ${EndIf}
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", i 0)'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CCC", i 0)'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CAFP", i 0)'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_HELPER", i 0)'
FunctionEnd

Function RestoreServiceFailure
  ${If} $SVC_FAILURE_DISABLED == "1"
    DetailPrint "Restoring XephyGuardAgent service recovery settings..."
    nsExec::ExecToLog 'sc.exe failure XephyGuardAgent ${SVC_FAILURE_ARGS}'
    Pop $0
    ${If} $0 != 0
      DetailPrint "WARNING: sc.exe failure restore failed (exit $0)."
    ${EndIf}
    nsExec::ExecToLog 'sc.exe failureflag XephyGuardAgent 1'
    Pop $0
    ${If} $0 != 0
      DetailPrint "WARNING: sc.exe failureflag restore failed (exit $0)."
    ${EndIf}
    StrCpy $SVC_FAILURE_DISABLED "0"
  ${EndIf}
FunctionEnd

Function .onInstFailed
  Call RestoreServiceFailure
FunctionEnd

Function .onInit
  ${IfNot} ${RunningX64}
    MessageBox MB_ICONSTOP "XephyGuard requires 64-bit Windows." /SD IDOK
    Abort
  ${EndIf}
  SetRegView 64
  StrCpy $SVC_FAILURE_DISABLED "0"
  Call CheckAlreadyEnrolled
  StrCpy $KEY "${DEFAULT_KEY}"
  StrCpy $CCC "${DEFAULT_CCC}"
  StrCpy $CAFP "${DEFAULT_CAFP}"
  ${GetParameters} $0
  ${GetOptions} $0 "/ENROLLKEY=" $1
  ${If} $1 != ""
    StrCpy $KEY $1
  ${Else}
    ${GetOptions} $0 "/KEY=" $1
    ${If} $1 != ""
      StrCpy $KEY $1
    ${EndIf}
  ${EndIf}
  ${GetOptions} $0 "/CCC=" $1
  ${If} $1 != ""
    StrCpy $CCC $1
  ${EndIf}
  ${GetOptions} $0 "/CAFP=" $1
  ${If} $1 != ""
    StrCpy $CAFP $1
  ${EndIf}
FunctionEnd

Function ServerConfigPage
  ; If running silently with key supplied (or already enrolled), skip UI page
  ${If} ${Silent}
  ${AndIf} $KEY != ""
    Abort
  ${EndIf}
  ${If} ${Silent}
  ${AndIf} $ALREADY_ENROLLED == "1"
    Abort
  ${EndIf}

  nsDialogs::Create 1018
  Pop $Dialog
  ${If} $Dialog == error
    Abort
  ${EndIf}

  !insertmacro MUI_HEADER_TEXT "XephyGuard Server Connection" "Enter or verify the central server (CCC) credentials below."

  ; Label and Edit for CCC Server Address
  ${NSD_CreateLabel} 0 0 100% 12u "Teacher / CCC Server IP or Hostname:"
  Pop $0
  ${NSD_CreateText} 0 14u 100% 12u "$CCC"
  Pop $Hwnd_CCC

  ; Label and Edit for Enrollment Key
  ${If} $ALREADY_ENROLLED == "1"
    ${NSD_CreateLabel} 0 34u 100% 12u "Lab Enrollment Key (already enrolled; leave blank to keep):"
  ${Else}
    ${NSD_CreateLabel} 0 34u 100% 12u "Lab Enrollment Key (required):"
  ${EndIf}
  Pop $0
  ${NSD_CreateText} 0 48u 100% 12u "$KEY"
  Pop $Hwnd_KEY

  ; Label and Edit for CA Fingerprint
  ${NSD_CreateLabel} 0 68u 100% 12u "Server CA SHA-256 Fingerprint:"
  Pop $0
  ${NSD_CreateText} 0 82u 100% 12u "$CAFP"
  Pop $Hwnd_CAFP

  nsDialogs::Show
FunctionEnd

Function ServerConfigPageLeave
  ${NSD_GetText} $Hwnd_CCC $CCC
  ${NSD_GetText} $Hwnd_KEY $KEY
  ${NSD_GetText} $Hwnd_CAFP $CAFP

  ${If} $KEY == ""
  ${AndIf} $ALREADY_ENROLLED != "1"
    MessageBox MB_ICONEXCLAMATION "Lab Enrollment Key is required (see the CCC 'Downloads' or 'Add a PC' page)."
    Abort
  ${EndIf}
FunctionEnd

Section "Agent" SecAgent
  CreateDirectory "$INSTDIR"
  CreateDirectory "$COMMONPROGRAMDATA\XephyGuard"
  CreateDirectory "$COMMONPROGRAMDATA\XephyGuard\data"
  CreateDirectory "$COMMONPROGRAMDATA\XephyGuard\logs"

  ; Ensure Administrators and SYSTEM have full write permissions before replacing files
  nsExec::ExecToLog 'icacls "$INSTDIR" /grant "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"'
  Pop $0
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /grant "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"'
  Pop $0
  nsExec::ExecToLog 'attrib -R -S -H "$INSTDIR\*.*" /S'
  Pop $0
  nsExec::ExecToLog 'attrib -R -S -H "$COMMONPROGRAMDATA\XephyGuard\*.*" /S'
  Pop $0

  ; Only disable service auto-restart right before stopping and replacing binaries; .onInstFailed and
  ; MUI_CUSTOMFUNCTION_ABORT restore it if an error aborts install before service configuration finishes.
  DetailPrint "Stopping existing XephyGuard service and processes..."
  nsExec::ExecToStack 'sc.exe query XephyGuardAgent'
  Pop $0
  Pop $1
  ${If} $0 == 0
    nsExec::ExecToLog 'sc.exe failure XephyGuardAgent reset= 0 actions= ""'
    Pop $0
    StrCpy $SVC_FAILURE_DISABLED "1"
    nsExec::ExecToLog 'sc.exe stop XephyGuardAgent'
    Pop $0
  ${EndIf}
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-agent.exe'
  Pop $0
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-helper.exe'
  Pop $0
  Sleep 2000
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-agent.exe'
  Pop $0
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-helper.exe'
  Pop $0

  ; Move any locked executables out of the way so File extraction never fails with sharing violation
  Delete /REBOOTOK "$INSTDIR\xephyguard-agent.exe.old"
  Delete /REBOOTOK "$INSTDIR\xephyguard-helper.exe.old"
  ${If} ${FileExists} "$INSTDIR\xephyguard-agent.exe"
    Rename "$INSTDIR\xephyguard-agent.exe" "$INSTDIR\xephyguard-agent.exe.old"
    Delete /REBOOTOK "$INSTDIR\xephyguard-agent.exe.old"
  ${EndIf}
  ${If} ${FileExists} "$INSTDIR\xephyguard-helper.exe"
    Rename "$INSTDIR\xephyguard-helper.exe" "$INSTDIR\xephyguard-helper.exe.old"
    Delete /REBOOTOK "$INSTDIR\xephyguard-helper.exe.old"
  ${EndIf}

  SetOutPath "$INSTDIR"
  File "${BUILD_DIR}\xephyguard-agent.exe"
  File "${BUILD_DIR}\xephyguard-helper.exe"
  File /nonfatal "${BUILD_DIR}\*.dll"
  File "notice.txt"

  ; configuration directory: SYSTEM + Administrators only
  SetOutPath "$COMMONPROGRAMDATA\XephyGuard"
  File "signatures.json"
  File /nonfatal "ca.crt"
  ${If} ${FileExists} "$EXEDIR\ca.crt"
    CopyFiles /SILENT "$EXEDIR\ca.crt" "$COMMONPROGRAMDATA\XephyGuard\ca.crt"
  ${EndIf}
  ; SYSTEM + Administrators only: queue.db and the logs hold the PC's events. The helper (runs as the student)
  ; never reads this folder; it gets its settings over IPC (I-AGENT-2).
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"'
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /remove:g "*S-1-5-32-545" /T /C /Q'
  nsExec::ExecToLog 'icacls "$INSTDIR" /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F" "*S-1-5-32-545:(OI)(CI)RX"'

  ; tamper manifest (expected hashes of our binaries)
  nsExec::ExecToStack 'powershell -NoProfile -Command "Get-FileHash -Algorithm SHA256 \"$INSTDIR\xephyguard-agent.exe\",\"$INSTDIR\xephyguard-helper.exe\" | ForEach-Object { $$_.Hash.ToLower() + \"  \" + $$_.Path } | Set-Content -Encoding ascii \"$COMMONPROGRAMDATA\XephyGuard\manifest.sha256\""'

  ; lab CA -> LocalMachine\Root (when bundled or already present on upgrade)
  ${If} ${FileExists} "$COMMONPROGRAMDATA\XephyGuard\ca.crt"
    nsExec::ExecToLog 'certutil -addstore -f Root "$COMMONPROGRAMDATA\XephyGuard\ca.crt"'
    Pop $0
  ${EndIf}

  ; Xerophyte Labs code signing certificate -> LocalMachine\TrustedPublisher only
  ; (do not import a self-signed code-signing cert into LocalMachine\Root).
  SetOutPath "$INSTDIR"
  File /nonfatal "XerophyteLabs-CodeSigning.cer"
  Delete "$COMMONPROGRAMDATA\XephyGuard\XerophyteLabs-CodeSigning.cer"
  ${If} ${FileExists} "$INSTDIR\XerophyteLabs-CodeSigning.cer"
    nsExec::ExecToLog 'certutil -addstore -f TrustedPublisher "$INSTDIR\XerophyteLabs-CodeSigning.cer"'
    Pop $0
  ${EndIf}

  ; service: LocalSystem, automatic, restart on failure (5 s, 5 s, then 15 s), reset after 24 h (86400 s).
  ; An upgrade reconfigures the existing service: delete + create fails (1072, "marked for deletion") while
  ; anything holds a handle to it (services.msc, Task Manager), which would leave the PC with no service.
  nsExec::ExecToLog 'sc.exe create XephyGuardAgent binPath= "\"$INSTDIR\xephyguard-agent.exe\" run" start= auto obj= LocalSystem DisplayName= "XephyGuard Agent"'
  Pop $0
  ${If} $0 != 0
    nsExec::ExecToLog 'sc.exe config XephyGuardAgent binPath= "\"$INSTDIR\xephyguard-agent.exe\" run" start= auto obj= LocalSystem DisplayName= "XephyGuard Agent"'
    Pop $0
    ${If} $0 != 0
      DetailPrint "ERROR: could not create or configure the XephyGuardAgent service (sc.exe exit $0)."
      SetErrorLevel 3
    ${EndIf}
  ${EndIf}
  nsExec::ExecToLog 'sc.exe description XephyGuardAgent "Lab AI-use monitoring (see the XephyGuard notice)."'
  Pop $0
  nsExec::ExecToLog 'sc.exe failure XephyGuardAgent ${SVC_FAILURE_ARGS}'
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: sc.exe failure failed (exit $0)."
    SetErrorLevel 3
  ${EndIf}
  nsExec::ExecToLog 'sc.exe failureflag XephyGuardAgent 1'
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: sc.exe failureflag failed (exit $0)."
    SetErrorLevel 3
  ${EndIf}
  StrCpy $SVC_FAILURE_DISABLED "0"
  ; Privilege model (BUG-01): student accounts on lab PCs are strictly standard (non-admin) users.
  ; LocalSystem (SY) and Built-in Administrators (BA) retain stop/reconfigure rights for admin ops and
  ; installer upgrades; Interactive/Service Users (IU/SU) get read/query/interrogate rights only
  ; (no WP stop, RP start, DT pause, DC config, CR user-control, SD delete, or WD/WO DACL/owner).
  nsExec::ExecToLog 'sc.exe sdset XephyGuardAgent "D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;BA)(A;;CCLCSWLORC;;;IU)(A;;CCLCSWLORC;;;SU)"'
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: sc.exe sdset failed (exit $0)."
    SetErrorLevel 3
  ${EndIf}

  ; outbound firewall rule for the agent only (no inbound ports are opened)
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Agent"'
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Isolate"'
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Lock"'
  nsExec::ExecToLog 'netsh advfirewall firewall add rule name="XephyGuard Agent" dir=out action=allow program="$INSTDIR\xephyguard-agent.exe" enable=yes'

  ; managed browser policies
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "HubsSidebarEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "CopilotPageContext" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "CopilotCDPPageContext" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "EdgeEntraCopilotPageContext" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "ComposeInlineEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "Microsoft365CopilotChatIconEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "QuicAllowed" 0
  WriteRegStr   HKLM "Software\Policies\Microsoft\Edge" "DnsOverHttpsMode" "off"
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "GenAiDefaultSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "GeminiSettings" 1
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "HelpMeWriteSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "DevToolsGenAiSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "GenAILocalFoundationalModelSettings" 1
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "QuicAllowed" 0
  WriteRegStr   HKLM "Software\Policies\Google\Chrome" "DnsOverHttpsMode" "off"
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Enabled" 0
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Locked" 1
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\Certificates" "ImportEnterpriseRoots" 1
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Windows\WindowsCopilot" "TurnOffWindowsCopilot" 1

  ; login banner
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "legalnoticecaption" "This computer is monitored by XephyGuard"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "legalnoticetext" "During lab sessions AI-tool use is recorded and, in tests, blocked. Programs, websites and typing/paste statistics are recorded, never what you type or your clipboard text. Lab staff can view this screen live and may save a screenshot as evidence; every view is logged."

  ; write deploy-time CCC parameters and [paths] helper into agent.toml; on upgrade preserve [identity] and other [paths]
  ${IfNot} ${FileExists} "$COMMONPROGRAMDATA\XephyGuard\agent.toml"
    FileOpen $2 "$COMMONPROGRAMDATA\XephyGuard\agent.toml" w
    FileWrite $2 "# XephyGuard agent configuration. Managed by the agent; edit only with administrator rights.$\r$\n"
    FileWrite $2 "[ccc]$\r$\n"
    FileWrite $2 "api_port = ${CCC_API_PORT}$\r$\n"
    FileWrite $2 "discovery_port = ${CCC_DISCOVERY_PORT}$\r$\n"
    FileClose $2
    Call UpdateAgentToml
  ${Else}
    DetailPrint "Preserving existing agent.toml (updating [ccc] if supplied and [paths] helper)."
    Call UpdateAgentToml
  ${EndIf}

  ; Re-check enrollment state after ACLs are ensured; skip re-enrollment when already enrolled.
  Call CheckAlreadyEnrolled
  ${If} $ALREADY_ENROLLED == "1"
    DetailPrint "Existing enrollment detected (agent.crt and identity token present); skipping enrollment."
  ${ElseIf} $KEY != ""
    StrCpy $1 ""
    ${If} $CCC != ""
      StrCpy $1 "$1 --ccc $\"$CCC$\""
    ${EndIf}
    ${If} $CAFP != ""
      StrCpy $1 "$1 --ca-fingerprint $\"$CAFP$\""
    ${EndIf}
    ; The service does not enroll by itself, so a failed enrollment here leaves the PC unenrolled. GPO startup
    ; scripts often run before the network is up: retry the network failures (3 no CCC answered, 4 CA download,
    ; 7 request failed), stop on the rest (5 fingerprint mismatch, 2/6/8 local errors).
    StrCpy $3 0
    ${Do}
      IntOp $3 $3 + 1
      DetailPrint "Enrolling with CCC Server ($CCC), attempt $3 of 6..."
      nsExec::ExecToLog '"$INSTDIR\xephyguard-agent.exe" enroll --key "$KEY" $1 --no-wait'
      Pop $0
      ${If} $0 == 0
        ${Break}
      ${EndIf}
      ${If} $0 != 3
      ${AndIf} $0 != 4
      ${AndIf} $0 != 7
        ${Break}
      ${EndIf}
      ${If} $3 >= 6
        ${Break}
      ${EndIf}
      Sleep 10000
    ${Loop}
    ${If} $0 == 0
      ; enroll verified ca.crt against the CA fingerprint and wrote it to ProgramData; trust it now.
      ${If} ${FileExists} "$COMMONPROGRAMDATA\XephyGuard\ca.crt"
        DetailPrint "Importing verified lab CA into LocalMachine\Root..."
        nsExec::ExecToLog 'certutil -addstore -f Root "$COMMONPROGRAMDATA\XephyGuard\ca.crt"'
        Pop $0
        ${If} $0 != 0
          DetailPrint "WARNING: certutil failed to import lab CA into LocalMachine\Root (exit $0)."
        ${EndIf}
      ${EndIf}
    ${Else}
      DetailPrint "ERROR: enrollment failed (exit $0). Re-run the installer, or as administrator:"
      DetailPrint '  "$INSTDIR\xephyguard-agent.exe" enroll --key <key> --ccc <address> --ca-fingerprint <sha256>'
      MessageBox MB_ICONEXCLAMATION "Enrollment with the CCC failed (exit code $0). See the details list.$\r$\nThe agent is installed but this PC is not enrolled." /SD IDOK
      SetErrorLevel 2
    ${EndIf}
  ${EndIf}
  nsExec::ExecToLog 'sc.exe start XephyGuardAgent'
  Pop $0
  ${If} $0 != 0
  ${AndIf} $0 != 1056
    DetailPrint "ERROR: sc.exe start XephyGuardAgent failed (exit $0)."
    SetErrorLevel 4
  ${EndIf}

  WriteUninstaller "$INSTDIR\uninstall.exe"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuard" "DisplayName" "XephyGuard Agent"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuard" "DisplayVersion" "${VERSION}"
  WriteRegStr HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuard" "UninstallString" '"$INSTDIR\uninstall.exe"'
  WriteRegDWORD HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuard" "NoModify" 1
SectionEnd

Section "Uninstall"
  SetRegView 64
  nsExec::ExecToLog 'sc.exe failure XephyGuardAgent reset= 0 actions= ""'
  nsExec::ExecToLog 'sc.exe stop XephyGuardAgent'
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-agent.exe'
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-helper.exe'
  Sleep 2000
  nsExec::ExecToLog 'sc.exe delete XephyGuardAgent'
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Agent"'
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Isolate"'
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Lock"'
  ; The proxy's interception CA the agent added to Root (agent Step 41), found by the copy it kept.
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "$$f = Join-Path $$env:ProgramData 'XephyGuard\interception-ca.crt'; if (Test-Path $$f) { $$t = (New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $$f).Thumbprint; Remove-Item -Path ('Cert:\LocalMachine\Root\' + $$t) -ErrorAction SilentlyContinue; Remove-Item $$f -ErrorAction SilentlyContinue }"`
  ; A PC without the agent must not keep trusting the lab CA or our code-signing certificate (Linux purge does the
  ; same). Each is removed by the thumbprint of the copy we installed, so other Root entries are untouched.
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "foreach ($$p in @((Join-Path $$env:ProgramData 'XephyGuard\ca.crt'), '$INSTDIR\XerophyteLabs-CodeSigning.cer', (Join-Path $$env:ProgramData 'XephyGuard\XerophyteLabs-CodeSigning.cer'))) { if (Test-Path $$p) { $$t = (New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $$p).Thumbprint; foreach ($$s in 'Root', 'TrustedPublisher') { Remove-Item -Path ('Cert:\LocalMachine\' + $$s + '\' + $$t) -ErrorAction SilentlyContinue } } }"`
  Pop $0
  Delete /REBOOTOK "$INSTDIR\*.*"
  RMDir /REBOOTOK "$INSTDIR"
  ; Browser and Copilot policies written at install (values only: a GPO may manage other values in these keys).
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "HubsSidebarEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "CopilotPageContext"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "CopilotCDPPageContext"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "EdgeEntraCopilotPageContext"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "ComposeInlineEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "Microsoft365CopilotChatIconEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "QuicAllowed"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "DnsOverHttpsMode"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "GenAiDefaultSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "GeminiSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "HelpMeWriteSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "DevToolsGenAiSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "GenAILocalFoundationalModelSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "QuicAllowed"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "DnsOverHttpsMode"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Enabled"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Locked"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\Certificates" "ImportEnterpriseRoots"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Windows\WindowsCopilot" "TurnOffWindowsCopilot"
  DeleteRegKey HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuard"
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "legalnoticecaption"
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "legalnoticetext"
  ; Clear DisableTaskMgr from HKLM and all loaded user profile hives (also cleans legacy HKCU leftovers, BUG-05).
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "DisableTaskMgr"
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "foreach ($$k in [Microsoft.Win32.Registry]::Users.GetSubKeyNames()) { if ($$k -like '*_Classes') { continue }; try { $$s = [Microsoft.Win32.Registry]::Users.OpenSubKey(($$k + '\Software\Microsoft\Windows\CurrentVersion\Policies\System'), $$true); if ($$s) { $$s.DeleteValue('DisableTaskMgr', $$false); $$s.Close() } } catch {} }"`
  Pop $0
SectionEnd

; XephyGuard agent installer for Windows (NSIS 3; builds on Linux with `makensis`).
;
; Interactive:  XephyGuard-Setup-${VERSION}.exe
; Silent:       XephyGuard-Setup-${VERSION}.exe /S (/ENROLLKEY=<key> | /ENROLLTOKEN=<token>) /CAFP=<sha256> [/CCC=<address>]
;               (GPO startup script, Intune Win32 app, PDQ Deploy, or imaging task sequence;
;                /KEY=<key> is also accepted as a backward-compatible alias for /ENROLLKEY=.
;                Uninstall removes %ProgramData%\XephyGuard by default; pass /KEEPDATA to preserve it.)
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
  !define BUILD_DIR "..\..\..\agent\build-windows\Release"
!endif
!ifndef DEFAULT_CCC
  !define DEFAULT_CCC ""
!endif
!ifndef DEFAULT_KEY
  !define DEFAULT_KEY ""
!endif
!ifndef DEFAULT_TOKEN
  !define DEFAULT_TOKEN ""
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
Var TOKEN
Var CCC
Var CAFP
Var ALREADY_ENROLLED
Var SVC_FAILURE_DISABLED
Var KEEP_DATA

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
!insertmacro un.GetParameters
!insertmacro un.GetOptions

Function un.onInit
  SetRegView 64
  StrCpy $KEEP_DATA "0"
  ${un.GetParameters} $0
  ClearErrors
  ${un.GetOptions} $0 "/KEEPDATA" $1
  ${IfNot} ${Errors}
    StrCpy $KEEP_DATA "1"
  ${EndIf}
FunctionEnd

; Pushes "1" if the string contains quotes, backslash, CR, or LF; otherwise pushes "0" (BUG-23).
Function HasBadParamChar
  Exch $R0
  Push $R1
  Push $R2
  Push $R3
  Push $R4
  StrLen $R1 $R0
  StrCpy $R2 0
  StrCpy $R3 "0"
  ${While} $R2 < $R1
    StrCpy $R4 $R0 1 $R2
    ${If} $R4 == '$\"'
    ${OrIf} $R4 == "'"
    ${OrIf} $R4 == '\'
    ${OrIf} $R4 == "$\r"
    ${OrIf} $R4 == "$\n"
      StrCpy $R3 "1"
      ${Break}
    ${EndIf}
    IntOp $R2 $R2 + 1
  ${EndWhile}
  StrCpy $R0 $R3
  Pop $R4
  Pop $R3
  Pop $R2
  Pop $R1
  Exch $R0
FunctionEnd

; Verifies that a PEM/DER CA certificate file's SHA-256 DER fingerprint matches $CAFP (BUG-23).
; Input (stack): path to certificate file. Output (stack): 0 on match, non-zero otherwise.
Function VerifyCaFile
  Exch $R0
  Push $R1
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CAFILE", t "$R0")'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CAFP", t "$CAFP")'
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "$$p = $$env:XG_INST_CAFILE; $$want = ($$env:XG_INST_CAFP -replace '[:\s]', '').ToLowerInvariant(); if ($$want -notmatch '^[0-9a-f]{64}$$') { Write-Output 'Invalid CA fingerprint format'; exit 2 }; try { $$c = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $$p; $$sha = [Security.Cryptography.SHA256]::Create(); $$got = ([BitConverter]::ToString($$sha.ComputeHash($$c.RawData)) -replace '-', '').ToLowerInvariant(); $$sha.Dispose(); if ($$got -eq $$want) { exit 0 }; Write-Output ('CA fingerprint mismatch: expected ' + $$want + ' got ' + $$got); exit 1 } catch { Write-Output ('Invalid CA file: ' + $$_.Exception.Message); exit 3 }"`
  Pop $R1
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CAFILE", i 0)'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CAFP", i 0)'
  StrCpy $R0 $R1
  Pop $R1
  Exch $R0
FunctionEnd

; Rejects NTFS junctions/symlinks (reparse points) on %ProgramData%\XephyGuard and its entries (BUG-23).
; Output (stack): 0 if safe, non-zero if a reparse point is detected.
Function CheckProgramDataSafe
  Push $R0
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", t "$COMMONPROGRAMDATA\XephyGuard")'
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "$$root = $$env:XG_INST_CFGDIR; $$paths = [Collections.Generic.List[string]]::new(); $$paths.Add($$root); foreach ($$n in @('data','logs','agent.toml','ca.crt','signatures.json','manifest.sha256','agent.crt','agent.key','queue.db')) { $$paths.Add((Join-Path $$root $$n)) }; if ((Test-Path -LiteralPath $$root) -and (([IO.File]::GetAttributes($$root) -band [IO.FileAttributes]::ReparsePoint) -eq 0)) { Get-ChildItem -LiteralPath $$root -Force -ErrorAction SilentlyContinue | ForEach-Object { $$paths.Add($$_.FullName) } }; foreach ($$t in $$paths) { if (Test-Path -LiteralPath $$t) { if (([IO.File]::GetAttributes($$t) -band [IO.FileAttributes]::ReparsePoint) -ne 0) { Write-Output ('ERROR: reparse point detected at ' + $$t); exit 1 } } }; exit 0"`
  Pop $R0
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", i 0)'
  Exch $R0
FunctionEnd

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
  StrCpy $TOKEN "${DEFAULT_TOKEN}"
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
  ${GetOptions} $0 "/ENROLLTOKEN=" $1
  ${If} $1 != ""
    StrCpy $TOKEN $1
  ${EndIf}
  ${GetOptions} $0 "/CCC=" $1
  ${If} $1 != ""
    StrCpy $CCC $1
  ${EndIf}
  ${GetOptions} $0 "/CAFP=" $1
  ${If} $1 != ""
    StrCpy $CAFP $1
  ${EndIf}

  ; Reject quotes, backslashes, or newlines in /CCC and /CAFP (BUG-23).
  Push $CCC
  Call HasBadParamChar
  Pop $1
  ${If} $1 == "1"
    ${If} ${Silent}
      SetErrorLevel 2
      Abort
    ${EndIf}
    StrCpy $CCC ""
  ${EndIf}
  Push $CAFP
  Call HasBadParamChar
  Pop $1
  ${If} $1 == "1"
    ${If} ${Silent}
      SetErrorLevel 2
      Abort
    ${EndIf}
    StrCpy $CAFP ""
  ${EndIf}

  ; Silent fresh installs MUST supply (/ENROLLKEY or /ENROLLTOKEN) and /CAFP (BUG-23, BUG-37).
  ${If} ${Silent}
  ${AndIf} $ALREADY_ENROLLED != "1"
    ${If} $KEY == ""
    ${AndIf} $TOKEN == ""
      SetErrorLevel 2
      Abort
    ${EndIf}
    ${If} $CAFP == ""
      SetErrorLevel 2
      Abort
    ${EndIf}
  ${EndIf}
FunctionEnd

Function ServerConfigPage
  ; If running silently with key/token supplied (or already enrolled), skip UI page
  ${If} ${Silent}
  ${AndIf} $KEY != ""
    Abort
  ${EndIf}
  ${If} ${Silent}
  ${AndIf} $TOKEN != ""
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
  ${AndIf} $TOKEN == ""
  ${AndIf} $ALREADY_ENROLLED != "1"
    MessageBox MB_ICONEXCLAMATION "Lab Enrollment Key is required (see the CCC 'Downloads' or 'Add a PC' page)."
    Abort
  ${EndIf}
  Push $CCC
  Call HasBadParamChar
  Pop $0
  ${If} $0 == "1"
    MessageBox MB_ICONEXCLAMATION "CCC Server address must not contain quotes, backslashes, or newlines."
    Abort
  ${EndIf}
  Push $CAFP
  Call HasBadParamChar
  Pop $0
  ${If} $0 == "1"
    MessageBox MB_ICONEXCLAMATION "CA SHA-256 fingerprint must not contain quotes, backslashes, or newlines."
    Abort
  ${EndIf}
FunctionEnd

Section "Agent" SecAgent
  ; Reject NTFS junctions/symlinks on %ProgramData%\XephyGuard before touching or extracting any files (BUG-23).
  Call CheckProgramDataSafe
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: NTFS junction or symlink detected under $COMMONPROGRAMDATA\XephyGuard; aborting."
    SetErrorLevel 5
    Abort
  ${EndIf}

  CreateDirectory "$INSTDIR"
  CreateDirectory "$COMMONPROGRAMDATA\XephyGuard"
  CreateDirectory "$COMMONPROGRAMDATA\XephyGuard\data"
  CreateDirectory "$COMMONPROGRAMDATA\XephyGuard\logs"

  ; Take ownership and lock down ProgramData\XephyGuard BEFORE extracting files (BUG-23).
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /setowner "*S-1-5-32-544" /T /C /Q'
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: icacls /setowner on $COMMONPROGRAMDATA\XephyGuard failed (exit $0)."
    SetErrorLevel 5
    Abort
  ${EndIf}
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"'
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: icacls lockdown on $COMMONPROGRAMDATA\XephyGuard failed (exit $0)."
    SetErrorLevel 5
    Abort
  ${EndIf}
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /remove:g "*S-1-5-32-545" /T /C /Q'
  Pop $0
  ${If} $0 != 0
    DetailPrint "WARNING: icacls /remove Users on $COMMONPROGRAMDATA\XephyGuard exited $0."
  ${EndIf}
  ; Ensure Administrators and SYSTEM have full write permissions before replacing files
  nsExec::ExecToLog 'icacls "$INSTDIR" /grant "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"'
  Pop $0
  ${If} $0 != 0
    DetailPrint "WARNING: icacls /grant on $INSTDIR exited $0."
  ${EndIf}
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
    ${If} $CAFP != ""
      Push "$EXEDIR\ca.crt"
      Call VerifyCaFile
      Pop $0
      ${If} $0 != 0
        DetailPrint "ERROR: $EXEDIR\ca.crt SHA-256 fingerprint does not match /CAFP (exit $0); aborting."
        SetErrorLevel 5
        Abort
      ${EndIf}
      CopyFiles /SILENT "$EXEDIR\ca.crt" "$COMMONPROGRAMDATA\XephyGuard\ca.crt"
    ${Else}
      DetailPrint "WARNING: ignoring $EXEDIR\ca.crt because /CAFP was not supplied."
    ${EndIf}
  ${EndIf}
  ; SYSTEM + Administrators only: queue.db and the logs hold the PC's events. The helper (runs as the student)
  ; never reads this folder; it gets its settings over IPC (I-AGENT-2).
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F"'
  Pop $0
  ${If} $0 != 0
    DetailPrint "ERROR: icacls on $COMMONPROGRAMDATA\XephyGuard failed (exit $0)."
    SetErrorLevel 5
    Abort
  ${EndIf}
  nsExec::ExecToLog 'icacls "$COMMONPROGRAMDATA\XephyGuard" /remove:g "*S-1-5-32-545" /T /C /Q'
  Pop $0
  nsExec::ExecToLog 'icacls "$INSTDIR" /inheritance:r /grant:r "*S-1-5-18:(OI)(CI)F" "*S-1-5-32-544:(OI)(CI)F" "*S-1-5-32-545:(OI)(CI)RX"'
  Pop $0
  ${If} $0 != 0
    DetailPrint "WARNING: icacls on $INSTDIR failed (exit $0)."
  ${EndIf}

  ; tamper manifest (expected hashes of our binaries)
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_DIR", t "$INSTDIR")'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", t "$COMMONPROGRAMDATA\XephyGuard")'
  nsExec::ExecToStack `powershell.exe -NoProfile -NonInteractive -Command "Get-FileHash -Algorithm SHA256 (Join-Path $$env:XG_INST_DIR 'xephyguard-agent.exe'),(Join-Path $$env:XG_INST_DIR 'xephyguard-helper.exe') | ForEach-Object { $$_.Hash.ToLower() + '  ' + $$_.Path } | Set-Content -Encoding ascii (Join-Path $$env:XG_INST_CFGDIR 'manifest.sha256')"`
  Pop $0
  Pop $1
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_DIR", i 0)'
  System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_INST_CFGDIR", i 0)'
  ${If} $0 != 0
    DetailPrint "WARNING: generating manifest.sha256 failed (exit $0)."
  ${EndIf}

  ; lab CA -> LocalMachine\Root only when verified against /CAFP (or already enrolled on upgrade)
  ${If} ${FileExists} "$COMMONPROGRAMDATA\XephyGuard\ca.crt"
    ${If} $CAFP != ""
      Push "$COMMONPROGRAMDATA\XephyGuard\ca.crt"
      Call VerifyCaFile
      Pop $0
      ${If} $0 != 0
        DetailPrint "ERROR: $COMMONPROGRAMDATA\XephyGuard\ca.crt SHA-256 fingerprint does not match /CAFP (exit $0); aborting."
        SetErrorLevel 5
        Abort
      ${EndIf}
      nsExec::ExecToLog 'certutil -addstore -f Root "$COMMONPROGRAMDATA\XephyGuard\ca.crt"'
      Pop $0
      ${If} $0 != 0
        DetailPrint "WARNING: certutil failed to import lab CA into LocalMachine\Root (exit $0)."
      ${EndIf}
    ${ElseIf} $ALREADY_ENROLLED == "1"
      nsExec::ExecToLog 'certutil -addstore -f Root "$COMMONPROGRAMDATA\XephyGuard\ca.crt"'
      Pop $0
      ${If} $0 != 0
        DetailPrint "WARNING: certutil failed to import existing lab CA into LocalMachine\Root (exit $0)."
      ${EndIf}
    ${Else}
      DetailPrint "Skipping unverified ca.crt import before enrollment (no /CAFP supplied)."
    ${EndIf}
  ${EndIf}

  ; Xerophyte Labs code signing certificate -> LocalMachine\TrustedPublisher only
  ; (do not import a self-signed code-signing cert into LocalMachine\Root).
  SetOutPath "$INSTDIR"
  File /nonfatal "XerophyteLabs-CodeSigning.cer"
  Delete "$COMMONPROGRAMDATA\XephyGuard\XerophyteLabs-CodeSigning.cer"
  ${If} ${FileExists} "$INSTDIR\XerophyteLabs-CodeSigning.cer"
    nsExec::ExecToLog 'certutil -addstore -f TrustedPublisher "$INSTDIR\XerophyteLabs-CodeSigning.cer"'
    Pop $0
    ${If} $0 != 0
      DetailPrint "WARNING: certutil failed to import code-signing cert into TrustedPublisher (exit $0)."
    ${EndIf}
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
  Pop $0
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Isolate"'
  Pop $0
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Lock"'
  Pop $0
  nsExec::ExecToLog 'netsh advfirewall firewall add rule name="XephyGuard Agent" dir=out action=allow program="$INSTDIR\xephyguard-agent.exe" enable=yes'
  Pop $0
  ${If} $0 != 0
    DetailPrint "WARNING: netsh firewall rule creation failed (exit $0)."
  ${EndIf}

  ; managed browser policies (synced with installers/browser-policies/*.json, BUG-42)
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "HubsSidebarEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "CopilotPageContext" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "CopilotCDPPageContext" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "EdgeEntraCopilotPageContext" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "ComposeInlineEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "Microsoft365CopilotChatIconEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "EdgeHistoryAISearchEnabled" 0
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "GenAILocalFoundationalModelSettings" 1
  WriteRegDWORD HKLM "Software\Policies\Microsoft\Edge" "QuicAllowed" 0
  WriteRegStr   HKLM "Software\Policies\Microsoft\Edge" "DnsOverHttpsMode" "off"
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "GenAiDefaultSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "GeminiSettings" 1
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "HelpMeWriteSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "TabOrganizerSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "TabCompareSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "HistorySearchSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "DevToolsGenAiSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "CreateThemesSettings" 2
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "GenAILocalFoundationalModelSettings" 1
  WriteRegDWORD HKLM "Software\Policies\Google\Chrome" "QuicAllowed" 0
  WriteRegStr   HKLM "Software\Policies\Google\Chrome" "DnsOverHttpsMode" "off"
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Enabled" 0
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Locked" 1
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\GenerativeAI" "Enabled" 0
  WriteRegDWORD HKLM "Software\Policies\Mozilla\Firefox\GenerativeAI" "Locked" 1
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
  ${OrIf} $TOKEN != ""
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
    ; Pass enrollment key/token via env vars rather than argv (BUG-23, BUG-37).
    ${If} $KEY != ""
      System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_ENROLL_KEY", t "$KEY")'
    ${EndIf}
    ${If} $TOKEN != ""
      System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_ENROLL_TOKEN", t "$TOKEN")'
    ${EndIf}
    StrCpy $3 0
    ${Do}
      IntOp $3 $3 + 1
      DetailPrint "Enrolling with CCC Server ($CCC), attempt $3 of 6..."
      nsExec::ExecToLog '"$INSTDIR\xephyguard-agent.exe" enroll $1 --no-wait'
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
    System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_ENROLL_KEY", i 0)'
    System::Call 'Kernel32::SetEnvironmentVariableW(t "XG_ENROLL_TOKEN", i 0)'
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
  Pop $0
  nsExec::ExecToLog 'sc.exe stop XephyGuardAgent'
  Pop $0
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-agent.exe'
  Pop $0
  nsExec::ExecToLog 'taskkill /F /T /IM xephyguard-helper.exe'
  Pop $0
  Sleep 2000
  nsExec::ExecToLog 'sc.exe delete XephyGuardAgent'
  Pop $0
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Agent"'
  Pop $0
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Isolate"'
  Pop $0
  nsExec::ExecToLog 'netsh advfirewall firewall delete rule name="XephyGuard Lock"'
  Pop $0
  ; The proxy's interception CA the agent added to Root (agent Step 41), found by the copy it kept.
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "$$f = Join-Path $$env:ProgramData 'XephyGuard\interception-ca.crt'; if (Test-Path $$f) { $$t = (New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $$f).Thumbprint; Remove-Item -Path ('Cert:\LocalMachine\Root\' + $$t) -ErrorAction SilentlyContinue; Remove-Item $$f -ErrorAction SilentlyContinue }"`
  Pop $0
  ; A PC without the agent must not keep trusting the lab CA or our code-signing certificate (Linux purge does the
  ; same). Each is removed by the thumbprint of the copy we installed, so other Root entries are untouched.
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "foreach ($$p in @((Join-Path $$env:ProgramData 'XephyGuard\ca.crt'), '$INSTDIR\XerophyteLabs-CodeSigning.cer', (Join-Path $$env:ProgramData 'XephyGuard\XerophyteLabs-CodeSigning.cer'))) { if (Test-Path $$p) { $$t = (New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 $$p).Thumbprint; foreach ($$s in 'Root', 'TrustedPublisher') { Remove-Item -Path ('Cert:\LocalMachine\' + $$s + '\' + $$t) -ErrorAction SilentlyContinue } } }"`
  Pop $0
  Delete /REBOOTOK "$INSTDIR\*.*"
  RMDir /REBOOTOK "$INSTDIR"
  ; Option A (BUG-37): delete %ProgramData%\XephyGuard (keys, config, queue.db, logs) by default; pass /KEEPDATA to keep.
  ${If} $KEEP_DATA != "1"
    DetailPrint "Removing $COMMONPROGRAMDATA\XephyGuard..."
    RMDir /r /REBOOTOK "$COMMONPROGRAMDATA\XephyGuard"
  ${Else}
    DetailPrint "Preserving $COMMONPROGRAMDATA\XephyGuard (/KEEPDATA specified)."
  ${EndIf}
  ; Browser and Copilot policies written at install and by the agent at runtime (values only: GPOs may own other values).
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "HubsSidebarEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "CopilotPageContext"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "CopilotCDPPageContext"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "EdgeEntraCopilotPageContext"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "ComposeInlineEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "Microsoft365CopilotChatIconEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "EdgeHistoryAISearchEnabled"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Edge" "GenAILocalFoundationalModelSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "GenAiDefaultSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "GeminiSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "HelpMeWriteSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "TabOrganizerSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "TabCompareSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "HistorySearchSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "DevToolsGenAiSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "CreateThemesSettings"
  DeleteRegValue HKLM "Software\Policies\Google\Chrome" "GenAILocalFoundationalModelSettings"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Enabled"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\DNSOverHTTPS" "Locked"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\GenerativeAI" "Enabled"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\GenerativeAI" "Locked"
  DeleteRegKey /ifempty HKLM "Software\Policies\Mozilla\Firefox\GenerativeAI"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\Certificates" "ImportEnterpriseRoots"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\Proxy" "Mode"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\Proxy" "AutoConfigURL"
  DeleteRegValue HKLM "Software\Policies\Mozilla\Firefox\Proxy" "Locked"
  DeleteRegKey /ifempty HKLM "Software\Policies\Mozilla\Firefox\Proxy"
  DeleteRegValue HKLM "Software\Policies\Microsoft\Windows\WindowsCopilot" "TurnOffWindowsCopilot"
  ; Clean all Chromium-family agent policies (Chrome, Edge, Brave, Opera, Vivaldi), Firefox SearchEngines entries
  ; added by XephyGuard, and ExtensionInstallBlocklist (preserving non-XephyGuard entries when Managed list exists, BUG-37).
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "$$browsers = @('SOFTWARE\Policies\Google\Chrome','SOFTWARE\Policies\Microsoft\Edge','SOFTWARE\Policies\BraveSoftware\Brave','SOFTWARE\Policies\Opera Software\Opera','SOFTWARE\Policies\Vivaldi'); $$vals = @('BuiltInDnsClientEnabled','DnsOverHttpsMode','QuicAllowed','ProxyMode','ProxyPacUrl','DefaultSearchProviderEnabled','DefaultSearchProviderSearchURL','DefaultSearchProviderSuggestURL','DefaultSearchProviderNewTabURL','DefaultSearchProviderName','DefaultSearchProviderIconURL','AIModeSettings'); $$mKey = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey('SOFTWARE\XephyGuard\Managed', $$false); $$managedExts = @(); if ($$mKey) { $$raw = [string]$$mKey.GetValue('BlockedExtensions', ''); $$mKey.Close(); if ($$raw) { $$managedExts = $$raw.Split([char]10, [StringSplitOptions]::RemoveEmptyEntries) } }; foreach ($$b in $$browsers) { $$k = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey($$b, $$true); if ($$k) { foreach ($$v in $$vals) { $$k.DeleteValue($$v, $$false) }; $$eb = $$k.OpenSubKey('ExtensionInstallBlocklist', $$true); if ($$eb) { if ($$managedExts.Count -gt 0) { foreach ($$vn in $$eb.GetValueNames()) { if ($$managedExts -contains [string]$$eb.GetValue($$vn)) { $$eb.DeleteValue($$vn, $$false) } }; $$rem = $$eb.GetValueNames().Count; $$eb.Close(); if ($$rem -eq 0) { $$k.DeleteSubKeyTree('ExtensionInstallBlocklist', $$false) } } else { $$eb.Close(); $$k.DeleteSubKeyTree('ExtensionInstallBlocklist', $$false) } }; $$k.Close() } }; $$ff = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey('SOFTWARE\Policies\Mozilla\Firefox\SearchEngines', $$true); if ($$ff) { if ([string]$$ff.GetValue('Default', '') -eq 'Google (Web)') { $$ff.DeleteValue('Default', $$false) }; $$a1 = $$ff.OpenSubKey('Add\1', $$false); if ($$a1) { $$isXg = ([string]$$a1.GetValue('Name', '') -eq 'Google (Web)'); $$a1.Close(); if ($$isXg) { $$ff.DeleteSubKeyTree('Add\1', $$false) } }; $$ff.Close() }"`
  Pop $0
  DeleteRegKey /ifempty HKLM "Software\Policies\Mozilla\Firefox\SearchEngines\Add"
  DeleteRegKey /ifempty HKLM "Software\Policies\Mozilla\Firefox\SearchEngines"
  DeleteRegKey HKLM "Software\XephyGuard"
  DeleteRegKey HKLM "Software\Microsoft\Windows\CurrentVersion\Uninstall\XephyGuard"
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "legalnoticecaption"
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "legalnoticetext"
  ; Clear DisableTaskMgr, XephyGuard-managed AutoConfigURL, and HKCU\Software\XephyGuard across all loaded user hives (BUG-05, BUG-37).
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Policies\System" "DisableTaskMgr"
  nsExec::ExecToLog `powershell.exe -NoProfile -NonInteractive -Command "foreach ($$k in [Microsoft.Win32.Registry]::Users.GetSubKeyNames()) { if ($$k -like '*_Classes') { continue }; try { $$s = [Microsoft.Win32.Registry]::Users.OpenSubKey(($$k + '\Software\Microsoft\Windows\CurrentVersion\Policies\System'), $$true); if ($$s) { $$s.DeleteValue('DisableTaskMgr', $$false); $$s.Close() }; $$xg = [Microsoft.Win32.Registry]::Users.OpenSubKey(($$k + '\Software\XephyGuard'), $$false); $$pac = ''; if ($$xg) { $$pac = [string]$$xg.GetValue('ProxyPacUrl', ''); $$xg.Close() }; if ($$pac) { $$inet = [Microsoft.Win32.Registry]::Users.OpenSubKey(($$k + '\Software\Microsoft\Windows\CurrentVersion\Internet Settings'), $$true); if ($$inet) { if ([string]$$inet.GetValue('AutoConfigURL', '') -eq $$pac) { $$inet.DeleteValue('AutoConfigURL', $$false) }; $$inet.Close() } }; $$sw = [Microsoft.Win32.Registry]::Users.OpenSubKey(($$k + '\Software'), $$true); if ($$sw) { $$sw.DeleteSubKeyTree('XephyGuard', $$false); $$sw.Close() } } catch {} }"`
  Pop $0
SectionEnd

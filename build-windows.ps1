# Builds the student PC agent installer on Windows: misc\dist\XephyGuard-Setup-<version>.exe (unsigned).
#
#   powershell -ExecutionPolicy Bypass -File build-windows.ps1
#
# Needs: Visual Studio 2022 (C++), CMake, vcpkg (VCPKG_ROOT set, or C:\vcpkg), Python 3 with pyyaml, NSIS.
# The server's Windows installer is built on Linux: ./build-linux.sh server-windows <version>
$ErrorActionPreference = 'Stop'
$env:PYTHONUTF8 = '1'
$Root   = $PSScriptRoot
$Build  = Join-Path $Root 'agent\build-windows'
$Dist   = Join-Path $Root 'misc\dist'
$Nsis   = Join-Path $Root 'misc\installers\windows'
$Vcpkg  = if ($env:VCPKG_ROOT) { $env:VCPKG_ROOT } else { 'C:\vcpkg' }

function Invoke-Step([string]$Name, [scriptblock]$Step) {
    Write-Host "==> $Name" -ForegroundColor Cyan
    & $Step
    if ($LASTEXITCODE -ne 0) { throw "$Name failed (exit $LASTEXITCODE)" }
}

$cmd = Get-Command makensis -ErrorAction SilentlyContinue
$makensis = if ($cmd) { $cmd.Source } else { 'C:\Program Files (x86)\NSIS\makensis.exe' }
if (-not (Test-Path $makensis)) { throw 'NSIS not found. Install it from https://nsis.sourceforge.io' }
if (-not (Test-Path "$Vcpkg\vcpkg.exe")) { throw "vcpkg not found in $Vcpkg. Set VCPKG_ROOT." }
if ((Get-Content "$Root\agent\CMakeLists.txt" -Raw) -notmatch 'project\(xephyguard_agent\s+VERSION\s+([0-9]+\.[0-9]+\.[0-9]+)') {
    throw 'No version found in agent\CMakeLists.txt'
}
$ver = $Matches[1]

Invoke-Step 'Libraries (OpenSSL, SQLite)' { & "$Vcpkg\vcpkg.exe" install openssl:x64-windows-static sqlite3:x64-windows-static }
Invoke-Step 'Configure' {
    cmake -S "$Root\agent" -B $Build -A x64 "-DCMAKE_TOOLCHAIN_FILE=$Vcpkg\scripts\buildsystems\vcpkg.cmake" `
        '-DVCPKG_TARGET_TRIPLET=x64-windows-static' '-DXG_BUILD_TESTS=OFF'
}
Invoke-Step 'Compile' { cmake --build $Build --config Release --target xephyguard-agent xephyguard-helper }
Invoke-Step 'Signatures' { python "$Root\scripts\compile_signatures.py" --out "$Nsis\signatures.json" }
Push-Location $Nsis
try { Invoke-Step "Installer $ver" { & $makensis -V2 "-DVERSION=$ver" "-DBUILD_DIR=$Build\Release" xephyguard.nsi } }
finally { Pop-Location }

New-Item -ItemType Directory -Force $Dist | Out-Null
Move-Item "$Nsis\XephyGuard-Setup-$ver.exe" $Dist -Force
Write-Host "Done: $Dist\XephyGuard-Setup-$ver.exe (unsigned; to sign it see misc\installers\windows\README.md)" -ForegroundColor Green

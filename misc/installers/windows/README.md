# Windows agent

**Decision:** NSIS (builds on Linux with `makensis`, no Windows runner needed for packaging).
A WiX MSI can be added later if the IT department requires MSI-only deployment; the silent
parameters would map 1:1 (`ENROLL_KEY`, `CCC_ADDR`).

## Build

1. Build the agent with MSVC on Windows (or a Windows CI runner):
   ```powershell
   vcpkg install openssl sqlite3 --triplet x64-windows-static
   cmake -S agent -B agent/build-windows -G "Visual Studio 17 2022" -A x64 `
     -DCMAKE_TOOLCHAIN_FILE=$env:VCPKG_ROOT/scripts/buildsystems/vcpkg.cmake -DVCPKG_TARGET_TRIPLET=x64-windows-static
   cmake --build agent/build-windows --config Release
   ```
2. Copy `signatures.json` (`scripts/compile_signatures.py --out misc/installers/windows/signatures.json`)
   and the lab `ca.crt` (optional; enrollment can fetch and pin it) next to the `.nsi`.
3. `makensis -DVERSION=0.1.0 -DBUILD_DIR=../../agent/build-windows/Release misc/installers/windows/xephyguard.nsi`
4. Sign `xephyguard-agent.exe`, `xephyguard-helper.exe`, and `XephyGuard-Setup-<ver>.exe` with an RFC 3161 timestamp:
   ```powershell
   # Recommended: publicly trusted OV/EV or Microsoft Trusted Signing cert (by thumbprint or PFX):
   .\scripts\sign_binaries.ps1 -Version 0.1.0 -Thumbprint <CERT_THUMBPRINT>
   # Or using a PFX file:
   .\scripts\sign_binaries.ps1 -Version 0.1.0 -PfxPath C:\certs\codesign.pfx
   ```
   `scripts/release.sh` runs steps 2–3 on Linux when it finds `agent/build-windows/Release`, which produces an
   **unsigned** `XephyGuard-Setup-*.exe` unless `--win-sign-pfx` (with `osslsigncode`) is passed. Always sign the
   final `XephyGuard-Setup-*.exe` on Windows (or via `osslsigncode`) before publishing it to lab PCs.

### Static CRT (`x64-windows-static`) vs `vc_redist`

Always build with `-DVCPKG_TARGET_TRIPLET=x64-windows-static`. `agent/CMakeLists.txt` switches MSVC to the static
runtime (`/MT`) when `VCPKG_TARGET_TRIPLET` ends in `-static`, so `xephyguard-agent.exe` and `xephyguard-helper.exe`
carry **no** dependency on `VCRUNTIME140.dll` or `MSVCP140.dll` and `xephyguard.nsi` does not need to bundle the ~25 MB
`vc_redist.x64.exe`. Verify before shipping:

```powershell
dumpbin /dependents agent\build-windows\Release\xephyguard-agent.exe
dumpbin /dependents agent\build-windows\Release\xephyguard-helper.exe
# Neither executable should list VCRUNTIME140*.dll or MSVCP140*.dll.
```

## Deploy

| Method | How |
|---|---|
| GPO | Computer Configuration → Policies → Windows Settings → Scripts → Startup: `\\server\share\XephyGuard-Setup.exe /S /ENROLLKEY="XG-..." /CCC="192.168.10.2" /CAFP="<sha256>"` (see `../gpo/README.md`) |
| Intune | Win32 app (`IntuneWinAppUtil`), install command as above, detection: service `XephyGuardAgent` exists |
| WinRM | `.\misc\new_setup_scripts\windows\deploy-agents.ps1` (requires WinRM enabled on lab PCs via `Enable-PSRemoting -Force` or GPO; downloads over lab-CA HTTPS without browser MOTW) |
| PDQ Deploy | Install step with the silent command line, run as Deploy User (admin) |
| Imaging | Run the silent install in the task sequence; the agent enrolls on first boot (pending until approved, or pass `/ENROLLTOKEN="<token>"` for one-time auto-approval) |

### Avoiding SmartScreen / Mark-of-the-Web (MOTW) prompts

- **Production / publicly distributed installers:** Sign the agent, helper, and `XephyGuard-Setup-*.exe` with a
  publicly trusted OV/EV or Microsoft Trusted Signing certificate and RFC 3161 timestamping (`-TimestampServer`,
  enabled by default in `scripts/sign_binaries.ps1`).
- **Managed lab rollout without a public cert:** Deploy through GPO, Intune, WinRM (`deploy-agents.ps1`), or an
  internal SMB share/USB so Windows never attaches a browser `Zone.Identifier` (MOTW) stream. If an admin downloads
  the installer via a browser on a lab PC, clear MOTW first with `Unblock-File .\XephyGuard-Setup-<ver>.exe`. When
  using an internal/self-signed code-signing cert, push its `.cer` to `TrustedPublisher` and `TrustedRoot` via Active
  Directory GPO **before** rollout (the installer itself only imports into `TrustedPublisher`, never `Root`).

### Network & DNS modes

- **`proxy_only` (recommended for Windows labs):** The agent pushes the CCC PAC URL to system/browser proxy policies
  and disables DoH/QUIC.
- **`gateway` mode:** `set_lab_dns()` is intentionally a no-op on Windows so per-NIC static DNS overrides never break
  Active Directory or campus DNS when laptops roam; configure lab DHCP/router DNS to point at the CCC resolver.

## Student account privilege model

Student accounts on lab PCs **must be standard (non-admin) Windows users** (not members of `BUILTIN\Administrators`).
`XephyGuardAgent` runs as `LocalSystem` with a service DACL that grants read/query-only access (`CCLCSWLORC`) to
interactive users (`IU`/`SU`) and full control only to `SYSTEM` and `Administrators`, so standard users cannot stop,
disable, reconfigure, or terminate `xephyguard-agent.exe` while lab admins and upgrades retain clean `SERVICE_ACCEPT_STOP`.

Test the result with `docs/WINDOWS_TEST_CHECKLIST.md`.

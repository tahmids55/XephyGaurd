# XephyGuard Windows Agent — Production Readiness Bug Audit

> **Audit Date:** 2026-12-01  
> **Scope:** `agent/` (core, apps, Windows adapters), `installers/windows/`, `scripts/sign_binaries.ps1`, `new_setup_scripts/windows/deploy-agents.ps1`, `xephyguard-screen/` (embedded Windows capture & state machine), `data/signatures/`, and agent-facing endpoints in `server/`.  
> **Code Changes Made:** None (read-only audit).

---

## Executive Summary — Should You Deploy Tomorrow?

**Strong recommendation: Fix at least the Critical bugs (especially BUG-01 through BUG-14) before installing on every lab PC.**

Because the agent currently has **no auto-update / remote-upgrade mechanism (BUG-08)** — and re-running the Windows installer currently **wipes `agent.toml` and forces re-enrollment + manual re-approval** — any crash, deadlock, or lockout bug shipped tomorrow will require revisiting every student PC.

In addition to the two problems you already noticed (**Task Manager kill with no restart** and **Windows SmartScreen "Don't run"**), this audit found **44 verified bugs** across the Windows agent, session helper, NSIS installer, embedded screen streamer, signatures, and server protocol:

| Severity | Count | Summary of Impact |
|---|---:|---|
| **Critical** | 14 | Process kill/no-restart, SmartScreen block, no auto-updater, upgrade wipes credentials, lab CA never trusted on Windows, Winsock uninitialized before firewall lock, TLS 1.3 WebSocket disconnect loop, IPC memory/handle races, keyboard hook permanently unhooked, student browsers stuck on dead proxy PAC |
| **High** | 10 | Helper deadlocks & UAF crashes, file watcher stack corruption, broken Session 0 USB hotplug, DNS query loop blocking main thread & generating false CDN AI alerts, browser policies wiped after sessions, server silently strips `kill` results, one-shot enroll token loss, installer security/silent-install bugs, broken DPI/DXGI screen streaming |
| **Medium** | 13 | Missing tray icon at logon, shutdown hang, missing helper logs, `mac_addresses()` overflow, wrong user home paths, `keys: false` capability on Windows, corrupted keystats on clock jump, SQLite lock failures, `netsh` stalls, false-positive process/extension rules, modal MessageBox spam |
| **Low** | 7 | No cert auto-renewal, silent missing-manifest skip, multi-NIC discovery failure, log rotation thrash, placeholder notice URL, minor parser/packaging gaps |

---

## Part 1 — Deep Dive on the Two Issues You Already Spotted

### A. Why Students Can Kill the Process from Task Manager and It Won't Restart

There are **five separate bugs** causing this across `xephyguard-agent.exe` (service) and `xephyguard-helper.exe` (user session):

#### BUG-01 [Critical] — Clean Service Stop (`SERVICE_ACCEPT_STOP`) & Admin SDDL Bypass SCM Auto-Restart
* **Location:** `agent/platform/windows/system_win.cpp:408-435`, `installers/windows/xephyguard.nsi:231-234`
* **Cause:**
  * `ServiceHost` sets `g_status.dwControlsAccepted = SERVICE_ACCEPT_STOP | SERVICE_ACCEPT_SHUTDOWN`.
  * `xephyguard.nsi:234` sets the service DACL to grant `BA` (Built-in Administrators) full control (`CCDCLCSWRPWPDTLOCRSDRCWDWO`), including Stop (`WP`), Delete (`SD`), and Change Config (`DC`).
  * When stopped via Task Manager → **Services** tab → **Stop** (or `sc stop` / `net stop`), `Agent::run()` returns `0` (`NO_ERROR`). Windows SCM **never** runs `sc.exe failure` recovery actions on exit code `0`, even with `sc.exe failureflag XephyGuardAgent 1` (which only triggers on non-zero exit codes).
  * If student accounts on lab PCs have local Administrator rights (common in university labs), any student can permanently stop or disable `XephyGuardAgent` in two clicks.
* **Fix direction:** Ensure student accounts are standard (non-admin) users. Remove `SERVICE_ACCEPT_STOP` during active sessions (or only accept stop via an authenticated uninstall/maintenance signal), restrict the service DACL, and/or pair with a lightweight watchdog scheduled task / secondary service if admin students cannot be avoided.

#### BUG-02 [Critical] — Unchecked `sc.exe` Calls, 0 ms Tight Restart Loop, and Slow Synchronous Startup Before `SERVICE_RUNNING`
* **Location:** `installers/windows/xephyguard.nsi:152, 220-234, 319`, `agent/core/src/agent.cpp:46, 80, 1730-1742`, `agent/core/src/event_queue.cpp:18-25`
* **Cause:**
  1. `xephyguard.nsi:231-232` runs `sc.exe failure` and `sc.exe failureflag` without popping or checking exit codes (`Pop $0`). If either command fails (e.g., transient service-marked-for-deletion or quoting issue), the installer reports success with **no auto-restart configured at all**.
  2. When configured, `actions= restart/0/restart/0/restart/5000` restarts the service after **0 ms**. Because `EventQueue` has no `sqlite3_busy_timeout` (`event_queue.cpp:18-25`) and the surviving helper still holds `\\.\pipe\XephyGuardHelper` open (`ipc_pipe_win.cpp:137`), an immediate 0 ms restart races with file/pipe cleanup.
  3. `Agent::Agent` and `Agent::run` execute synchronous `netsh.exe` calls (up to 30 s timeout each — up to 4–5 calls during cached policy + `isolated=1` + `apply_network_lock(true)`) and `SetupDi` USB scans **before** calling `plat_.service_host->notify_ready()` (`SERVICE_RUNNING`, `agent.cpp:1742`). If startup exceeds SCM's 30 s start timeout, SCM kills the service with Error 1053 and gives up.
* **Fix direction:** Pop and verify every `sc.exe` exit code in `xephyguard.nsi`; use `reset= 86400 actions= restart/5000/restart/5000/restart/15000`; call `notify_ready()` immediately after opening the queue/IPC (or pump `SERVICE_START_PENDING` checkpoints) and run firewall/USB initialization asynchronously.

#### BUG-03 [Critical] — Named Pipe `FILE_FLAG_FIRST_PIPE_INSTANCE` Allows Permanent IPC Lockout After Helper Kill
* **Location:** `agent/platform/windows/ipc_pipe_win.cpp:125-170, 228-235`
* **Cause:**
  * Every time `conns_.empty()` is true, `IpcServer::accept_loop` passes `FILE_FLAG_FIRST_PIPE_INSTANCE` to `CreateNamedPipeW`.
  * On Windows, a named pipe remains alive in NPFS as long as **any** server or client handle to any instance is open.
  * Because Authenticated Users have read/write permission on `\\.\pipe\XephyGuardHelper` (line 125), any student process that opens the pipe and keeps its client handle open after being rejected (lines 165–170) — or a helper whose handle hasn't closed yet when `conns_.erase` runs before `CloseHandle(c->h)` in `read_loop` (lines 228–233) — causes `CreateNamedPipeW(..., FILE_FLAG_FIRST_PIPE_INSTANCE)` to fail with `ERROR_ACCESS_DENIED` (5) in an endless 1 s loop. Once triggered after killing `xephyguard-helper.exe`, **no restarted helper can ever reconnect to the agent**.
* **Fix direction:** Only pass `FILE_FLAG_FIRST_PIPE_INSTANCE` on the very first pipe creation at server startup, and keep one listening/sentinel server handle alive until `stop()`.

#### BUG-04 [Critical] — Helper Recovery Gaps: Suspended Helper Never Relaunched, Silent `WTSQueryUserToken` Failures, Wrong Install Path, and Duplicate Helpers
* **Location:** `agent/platform/windows/system_win.cpp:471-507`, `agent/core/src/paths.cpp:21-26`, `agent/apps/helper_main.cpp:134-523`, `agent/core/src/agent.cpp:1617`
* **Cause:**
  1. **Suspended / hung helper:** `HelperLauncher::ensure_helpers()` checks `WaitForSingleObject(it->second, 0) == WAIT_TIMEOUT` and skips relaunching forever. If a student **suspends** `xephyguard-helper.exe` (via Resource Monitor / Process Explorer / `pssuspend`) instead of killing it, or if the helper deadlocks (see BUG-15), it stays dead forever without being killed or restarted.
  2. **Silent launch failure:** If `WTSQueryUserToken(s.uid, &user_tok)` fails (line 483 — e.g., agent run in `--foreground` or non-`LocalSystem`, or during logon/UAC transition), it executes `continue` with **no log message**. Also line 484 passes `SecurityIdentification` instead of `SecurityImpersonation` to `DuplicateTokenEx`.
  3. **Custom install path mismatch:** `xephyguard.nsi:268` never writes `[paths] helper = "$INSTDIR\xephyguard-helper.exe"` to `agent.toml`. If installed outside `C:\Program Files\XephyGuard`, `default_helper_path()` points to the wrong path, so `HelperLauncher` cannot launch it and `IpcServer` rejects the real helper.
  4. **Duplicate helpers on agent restart:** `xephyguard-helper.exe` has **no single-instance mutex** (`CreateMutexW`). When `xephyguard-agent.exe` restarts while the existing helper is sleeping in `pump(2000)`, `check_helpers()` runs immediately at `t=0`, sees `connected` empty, and spawns a second helper. Moments later the old helper reconnects, leaving 2+ concurrent helpers in the same session (duplicate tray icons, duplicate events, fighting `WH_KEYBOARD_LL` hooks and DXGI captures).
* **Fix direction:** Add a per-session named mutex in `helper_main.cpp`; track helper IPC liveness/timeout in `HelperLauncher` and terminate unresponsive helper PIDs before relaunching; log `WTSQueryUserToken`/`DuplicateTokenEx` errors with `last_error_text()`; write explicit `[paths]` in `xephyguard.nsi` (or resolve `helper_path` relative to `self_exe_path()`).

#### BUG-05 [High] — `DisableTaskMgr` Lockdown Is Easily Bypassed and Left Stuck on Crash/Uninstall
* **Location:** `agent/platform/windows/system_win.cpp:116-128`, `agent/platform/windows/helper_system_win.cpp:11-23`, `agent/apps/helper_main.cpp:138-145, 457`, `installers/windows/xephyguard.nsi:369`
* **Cause:**
  * `DisableTaskMgr` is only applied in `test` mode (never in `always_on` or `practice` mode), so students can freely open Task Manager outside tests and kill `xephyguard-helper.exe`.
  * Even in `test` mode, `DisableTaskMgr` only blocks `taskmgr.exe` — it does not stop `taskkill /F /IM xephyguard-helper.exe`, PowerShell `Stop-Process`, or Process Explorer.
  * The helper writes `DisableTaskMgr=1` to `HKCU` (which the student owns and can delete, yet the uninstaller only deletes `HKLM\...\DisableTaskMgr`, line 369). Because `helper_main()`'s `while (true)` loop never exits cleanly, `SettingsGuard` (`helper_main.cpp:138-145`) never runs, leaving `HKCU\...\DisableTaskMgr=1` stuck if the agent is uninstalled or crashes during a test.
* **Fix direction:** Stop writing `DisableTaskMgr` in `HKCU` (rely solely on `HKLM` managed by the `LocalSystem` service, which students cannot edit), and clear it reliably on uninstall and service stop.

---

### B. Why Windows Shows "Windows protected your PC / Don't run" (SmartScreen) During Install

#### BUG-06 [Critical] — Self-Signed Code-Signing Certificate, Missing Timestamping, Unsigned Linux Releases, and MOTW Trigger SmartScreen
* **Location:** `scripts/sign_binaries.ps1:16-69`, `scripts/release.sh:24-33`, `installers/windows/xephyguard.nsi:210-215`
* **Cause:**
  1. `scripts/sign_binaries.ps1` generates a **self-signed** certificate (`New-SelfSignedCertificate`, `CN=Xerophyte Labs`), not a certificate issued by a publicly trusted Certificate Authority (OV/EV Code Signing or Microsoft Azure Trusted Signing). Windows Defender SmartScreen evaluates publisher trust/reputation **before** the installer runs; a self-signed certificate always triggers the **"Windows protected your PC" / "Don't run"** prompt on student PCs.
  2. `scripts/sign_binaries.ps1:66` calls `Set-AuthenticodeSignature` **without `-TimestampServer`** (RFC 3161), so signatures cannot be validated past cert expiration.
  3. `scripts/release.sh:26-30` builds `XephyGuard-Setup-*.exe` with `makensis` on Linux and never signs the resulting installer at all.
  4. Downloading `XephyGuard-Setup-*.exe` through a browser adds the NTFS `Zone.Identifier` Mark-of-the-Web (MOTW) stream, which forces SmartScreen to block unrecognized binaries on every lab PC.
  5. Attempting to install the self-signed `.cer` into `LocalMachine\Root` *inside* the installer (`xephyguard.nsi:213`) both happens too late to prevent SmartScreen and introduces a security risk (anyone with the `.pfx` key can sign arbitrary code trusted as a Root CA on every lab PC).
* **Fix direction:**
  * **For tomorrow's lab rollout (immediate workaround without buying a cert):** Deploy via GPO / Intune / WinRM (`deploy-agents.ps1`) or an internal SMB share/USB with `Unblock-File` (no Mark-of-the-Web), **and** push the lab's internal code-signing cert to `TrustedPublisher` + `TrustedRoot` via Active Directory GPO beforehand (or disable SmartScreen via lab GPO for internal signed installers).
  * **For permanent fix:** Sign `xephyguard-agent.exe`, `xephyguard-helper.exe`, and `XephyGuard-Setup-*.exe` with a publicly trusted EV / Microsoft Trusted Signing certificate and include `-TimestampServer http://timestamp.digicert.com`.

#### BUG-07 [High] — NSIS `SetOutPath` Bug Prevents `XerophyteLabs-CodeSigning.cer` from Being Imported or Uninstalled
* **Location:** `installers/windows/xephyguard.nsi:190, 211-215, 343`
* **Cause:** Line 190 changes `SetOutPath` to `$COMMONPROGRAMDATA\XephyGuard`. Line 211 then extracts `XerophyteLabs-CodeSigning.cer` into `%ProgramData%\XephyGuard\`, **not** `$INSTDIR\`. Line 212 immediately checks `${If} ${FileExists} "$INSTDIR\XerophyteLabs-CodeSigning.cer"`, which is always **false** on a fresh install, so `certutil -addstore` never executes. Uninstall line 343 also looks in `$INSTDIR\`, missing the copy in `%ProgramData%`.
* **Fix direction:** Switch `SetOutPath` explicitly (or reference the actual extracted path) and stop importing self-signed certs into `LocalMachine\Root` by default.

---

## Part 2 — Critical Production Blockers

#### BUG-08 [Critical] — No Remote Auto-Update Mechanism + Reinstalling Wipes `agent.toml` Credentials
* **Location:** `installers/windows/xephyguard.nsi:268-279`, `agent/core/src/protocol.cpp:47-49`, `server/app/Services/CommandBus.php:22`
* **Cause:**
  1. There is **no** remote update / self-upgrade command in the agent or CCC (`CommandBus::TYPES` has no `update` command). Every agent bug fix requires running the installer again on every student PC.
  2. When you re-run `XephyGuard-Setup.exe` to upgrade a PC, line 268 opens `%ProgramData%\XephyGuard\agent.toml` with mode `w` (**truncate & overwrite**), deleting `[identity]` (`pc_id`, `token`) and `[paths]`. Line 297 then runs `enroll` again, generating a brand-new private key (`enroll.cpp:104`), revoking the old credentials, and leaving the PC stuck in **Pending** until staff manually click **Approve** for every PC again (or if enrollment fails transiently, starting an unenrolled agent with wiped credentials).
* **Fix direction:** Preserve existing `agent.toml` (`[identity]` and `[paths]`) on upgrades and skip `enroll` when `agent.crt` and `token` already exist. Longer-term, add a signed agent self-update flow (verified against the lab CA) or manage installs via GPO/Intune/PDQ.

#### BUG-09 [Critical] — Lab CA (`ca.crt`) Is Never Added to Windows Root Trust Store After Enrollment
* **Location:** `installers/windows/xephyguard.nsi:206-208, 297`, `agent/core/src/enroll.cpp:70-100, 157`, `agent/core/src/agent.cpp:1417-1420`
* **Cause:** `xephyguard.nsi:206` runs `certutil -addstore -f Root "$COMMONPROGRAMDATA\XephyGuard\ca.crt"` **before** `xephyguard-agent.exe enroll` runs at line 297. On any install that does not bundle `ca.crt` into the setup exe, `ca.crt` does not exist yet at line 206, so `certutil` is skipped. When `enroll` downloads and saves `ca.crt` at line 297 (or when `on_enroll_approved` saves it at `agent.cpp:1418`), **nothing ever imports `ca.crt` into Windows `LocalMachine\Root`**.
* **Impact:** Chrome, Edge, Firefox (`ImportEnterpriseRoots`), and WinINet do not trust the CCC's HTTPS certificate. This breaks `https://<ccc>/proxy.pac` (proxy PAC loading fails silently), `/notice`, `/shared`, and student LMS exam pages over HTTPS.
* **Fix direction:** Import `ca.crt` into `LocalMachine\Root` **after** `enroll` succeeds (after fingerprint verification!), and/or call `plat_.trust->install(...)` inside `enroll` / `on_enroll_approved`.

#### BUG-10 [Critical] — `WSAStartup()` Never Called Before `getaddrinfo()` / `socket()` on Startup (Can Lock PC Off CCC!)
* **Location:** `agent/platform/windows/isolator_win.cpp:105-141`, `agent/platform/windows/network_win.cpp:94-101, 561-590`, `agent/core/src/agent.cpp:80, 1730-1739`, `agent/core/src/tls.cpp:31-41, 65`
* **Cause:** `net::net_init()` (which calls `WSAStartup(MAKEWORD(2, 2), &w)`) is only called inside `tcp_connect()` and `discover_ccc()`. It is **never** called at process startup in `agent_main.cpp`, `NetworkMonitor`, or `NetworkIsolator`.
* **Impact:**
  1. During `Agent::Agent` (line 80) and `Agent::run` (lines 1730–1734) — **before** `Uplink` thread starts at line 1739 — cached `strict` network lock or `isolated=1` calls `NetworkIsolator::resolve(cfg_.ccc_host)` → `getaddrinfo()`. Because Winsock is uninitialized, `getaddrinfo()` fails with `WSANOTINITIALISED` (10093), returning **0 exempt IPs**. If the CCC uses a campus public IP (non-RFC1918), the PC installs a firewall block covering the CCC's own IP and permanently cuts itself off.
  2. `NetworkMonitor` constructor starts `sni_thread_` immediately; `open_sni_socket()` calls `socket(AF_INET, SOCK_RAW, IPPROTO_IP)` before Winsock is initialized, failing with `WSANOTINITIALISED` (and failing permanently during `xephyguard-agent scan`).
* **Fix direction:** Call `net::net_init()` unconditionally at the start of `main()` in `agent_main.cpp` (and inside `NetworkIsolator::resolve` and `NetworkMonitor::open_sni_socket`).

#### BUG-11 [Critical] — TLS 1.3 Post-Handshake Records (`NewSessionTicket`) Freeze and Kill WebSockets Every 10 Seconds
* **Location:** `agent/core/src/tls.cpp:153, 205-229`, `agent/core/src/websocket.cpp:151-171, 286-348`, `ccc-deploy/native/nginx/nginx.conf.in:50, 113`
* **Cause:**
  * Nginx on `:8443` runs TLS 1.3 with session tickets enabled (`ssl_protocols TLSv1.3`). OpenSSL servers send TLS 1.3 `NewSessionTicket` (and later `KeyUpdate`) records right after handshake completion.
  * In `WebSocketClient::receive()`, `WSAPoll` sees encrypted bytes on the socket and returns readable. `receive()` then acquires `io_mu_` and calls blocking `SSL_read_ex()` (with `SO_RCVTIMEO = 10000 ms`).
  * OpenSSL consumes the non-application TLS 1.3 record and blocks inside `SSL_read_ex()` waiting for application data **while holding `io_mu_`** (blocking all `send_binary` frames for 10 s!).
  * When `SO_RCVTIMEO` fires (especially on idle `ScreenRelay`, where the gateway sends nothing until a viewer connects), `SSL_read_ex()` returns `SSL_ERROR_SYSCALL` (`WSAETIMEDOUT`), `TlsConnection::read_some()` returns `-1` (instead of `-2` timeout), and `WebSocketClient::receive()` treats it as a fatal error and **closes the socket**.
* **Impact:** `ScreenRelay` repeatedly hangs for 10 s and disconnects/reconnects in an endless loop; `PusherClient` (Reverb commands) can also freeze for 10 s and drop on TLS 1.3 post-handshake messages.
* **Fix direction:** Put the TLS socket in non-blocking mode (or distinguish `WSAETIMEDOUT`/`EAGAIN`/`SSL_ERROR_WANT_READ` as `-2` in `TlsConnection::read_some`), and do not hold `io_mu_` across blocking socket waits.

#### BUG-12 [Critical] — Windows Named-Pipe IPC Handle Use-After-Close & Unsynchronized Concurrent Access
* **Location:** `agent/platform/windows/ipc_pipe_win.cpp:49-71, 228-235, 270-324`
* **Cause:**
  1. **Server (`IpcServer`):** `send()` and `broadcast()` copy `std::shared_ptr<Conn> c` out of `conns_`, release `mu_`, and call `overlapped_write(c->h, ...)`. Meanwhile `read_loop()` on disconnect erases `c` from `conns_` and immediately calls `DisconnectNamedPipe(c->h); CloseHandle(c->h);` without acquiring `c->write_mu`. This can call `WriteFile` / `GetOverlappedResult` on a closed or kernel-recycled `HANDLE`.
  2. **Client (`IpcClient`):** `helper_main.cpp` calls `send()` concurrently from 5+ threads (main loop, `WindowMonitor`, `ClipboardMonitor`, `InputMonitor`, detached paste threads, `ScreenStreamer` capture/encode/cursor threads), while the main thread calls `connect()`, `connected()`, and `receive()`. `IpcClient::receive()` **never locks `mu_`**, reading and closing `h_` / `ev_` concurrently with `send()`, and `IpcClient::connect()` modifies `h_` / `ev_` without holding `mu_`.
* **Impact:** Random crashes, corrupted IPC framing, or hung writes in `xephyguard-agent.exe` and `xephyguard-helper.exe`.
* **Fix direction:** Close `c->h` only in `Conn`'s destructor (or under `c->write_mu` with a `closed` flag) on the server; guard all `IpcClient` handle access or route all helper sends through a single lock-free/mutexed outbound queue owned by one IPC writer thread.

#### BUG-13 [Critical] — Blocking IPC Pipe Write Inside `WH_KEYBOARD_LL` Hook + Priority Inversion Permanently Unhooks Keyboard Monitoring
* **Location:** `agent/platform/windows/helper_win.cpp:193-206`, `agent/apps/helper_main.cpp:201-203`, `agent/platform/windows/ipc_pipe_win.cpp:25-34, 288-292`, `xephyguard-screen/core/thread_priority.cpp:19`
* **Cause:**
  * Inside the Windows low-level keyboard hook `ll_keyboard()`, pressing Ctrl+V / Shift+Insert calls `handle_paste_chord(true)` → `plat->ipc->send(...)` → `std::lock_guard lk(mu_)` → synchronous `overlapped_write(h_, ...)` with `bWait = TRUE` and **no timeout**.
  * Simultaneously, `ScreenStreamer`'s `encode_loop` and `capture_loop` run at `THREAD_MODE_BACKGROUND_BEGIN` (lowest CPU + I/O + memory priority on Windows) and hold `IpcClient::mu_` while writing multi-megabyte screen frames to the pipe.
  * When `ll_keyboard()` blocks waiting on `mu_` or pipe I/O for more than Windows' `LowLevelHooksTimeout` (default **200–300 ms**), Windows **causes noticeable typing lag and silently unhooks `WH_KEYBOARD_LL` permanently** for the rest of the session.
* **Impact:** Students experience input freezes during live viewing / exam typing, and keystroke timing + Ctrl+V paste detection silently stop working permanently.
* **Fix direction:** Never perform IPC writes, locks shared with background threads, or `std::thread` spawns inside `WH_KEYBOARD_LL`. Push a tiny struct into a fast lock-free/short-lock queue and return `CallNextHookEx` immediately in microseconds.

#### BUG-14 [Critical] — Stale Proxy PAC (`HKLM` + `HKCU`) and `ExtensionInstallBlocklist` Stuck Forever After Crash/Reboot/Kill
* **Location:** `agent/platform/windows/system_win.cpp:146-197`, `agent/platform/windows/helper_system_win.cpp:40-88`, `agent/apps/helper_main.cpp:138-145, 359`
* **Cause:**
  1. `SystemInfo::proxy_pac_active_` (`system_win.cpp:148`), `HelperSystem`'s `applied_pac` (`helper_system_win.cpp:42-44, 71`), and `SystemInfo::managed_extensions_` (`system_win.cpp:164-168, 188`) are all **in-memory only**.
  2. If the PC reboots, loses power, or the agent/helper is killed while `proxy_only` PAC or `test` mode `ExtensionInstallBlocklist` is active, on next startup those flags reset to `false`/empty.
  3. When policy later disables proxy PAC (`pac_url = ""`) or exits Test mode (`ids = {}`), the early returns (`if (!active && !proxy_pac_active_) return;`, `if (pac_url == applied_pac) return;`, `if (ids == blocked_extensions_) return;`) **skip registry cleanup completely**.
  4. Worse, `helper_main()` has an infinite `while (true)` loop, so `SettingsGuard` (`helper_main.cpp:138-145`) never executes even on Windows logoff/shutdown.
* **Impact:** Student browsers (Chrome, Edge, Brave, Opera, Vivaldi, Firefox) and WinINet remain permanently pointed at a stale `AutoConfigURL` (cutting off Internet if the proxy is off/changed) and extensions remain permanently blocked in `HKLM`.
* **Fix direction:** Persist managed state (applied PAC URL and managed extension IDs) in `queue.db` (or a dedicated XephyGuard registry key) and always reconcile/clean stale values on startup, policy change, and uninstall.

---

## Part 3 — High-Severity Bugs

#### BUG-15 [High] — `MsgThread::stop_thread()` Deadlock Race in Helper
* **Location:** `agent/platform/windows/helper_win.cpp:69-97`
* **Cause:** `start_thread()` spawns `thread_` and returns immediately before `thread_id_` is set or the thread creates its Win32 message queue (`CreateWindowExW` / `GetMessageW`). If `stop_thread()` is called shortly afterward (e.g., quick policy update toggling `window`/`clipboard`/`keys`), `PostThreadMessageW(thread_id_, WM_QUIT, 0, 0)` fails or is dropped before the queue exists, and `thread_.join()` **deadlocks the helper main thread forever**.
* **Fix direction:** Wait on a startup event/promise inside `start_thread()` until `hwnd_` is created, and stop via `PostMessageW(hwnd_, WM_CLOSE, 0, 0)` (which destroys the window and calls `PostQuitMessage(0)`).

#### BUG-16 [High] — Data Race / Crash on Unsynchronized `g_last_win_app` & Detached Paste-Probe Threads
* **Location:** `agent/platform/windows/helper_win.cpp:20-21, 57, 127-128, 139-142`, `agent/apps/helper_main.cpp:208-234`
* **Cause:**
  * `WindowMonitor` mutates global `std::string g_last_win_app` on its hook thread (`helper_win.cpp:127`) while `measure_clipboard()` reads `g_last_win_app` without any mutex (`helper_win.cpp:57`) from both `ClipboardMonitor`'s thread and detached paste-probe threads — classic `std::string` reallocation race (heap UAF crash).
  * `handle_paste_chord()` (`helper_main.cpp:208`) detaches a `std::thread` capturing local references `&st`, `pplat`, and `report_paste` (which captures `&plat`), risking use-after-free on exit. Also `helper_main.cpp:209` sleeps 50 ms and `helper_win.cpp:293` sleeps another 20 ms (70 ms total) before `OpenClipboard(nullptr)`, which can contend with the target app's own paste read.
* **Fix direction:** Protect `g_last_win_app` with a mutex (or pass via `HelperState` under `st.mu`); replace detached threads with a single joinable paste-probe worker thread.

#### BUG-17 [High] — `FileWatcher` Stack Memory Corruption on `stop()`, Misses Post-Boot Logins, Duplicate Watchers, and Unbounded Walk
* **Location:** `agent/platform/windows/file_watcher_win.cpp:18-96`, `agent/core/src/agent.cpp:1080-1091, 1728`, `server/app/Services/PolicyService.php:133`
* **Cause:**
  1. **Stack corruption (`file_watcher_win.cpp:58`):** When `running_` turns false, `loop()` calls `CancelIoEx(dir, &ov)` and immediately `break`s out of the function, destroying stack-allocated `BYTE buf[32 * 1024]` and `OVERLAPPED ov` **without calling `GetOverlappedResult(dir, &ov, &n, TRUE)`** to wait for the kernel IRP cancellation to finish.
  2. **Misses logged-in students (`agent.cpp:1080-1091, 1728`):** `restart_watchers()` is only called at service boot (`agent.cpp:1728`, when 0 users are logged in so `user_homes()` is empty) and on policy change (`agent.cpp:116`), **never** when a student logs in later (`check_helpers` / `on_helper_conn`). Also `FileWatcher::watch()` skips directories that don't exist yet (e.g., if the student creates `Documents\Lab` mid-session).
  3. **Duplicate watcher threads:** `PolicyService.php:133` defaults `work_dirs` to `['~/lab', '~/Documents/Lab', '%USERPROFILE%\\Documents\\Lab']`. On Windows, `~/Documents/Lab` (`C:\Users\u/Documents/Lab`) and `%USERPROFILE%\Documents\Lab` (`C:\Users\u\Documents\Lab`) both match the same folder without deduplication, spawning 2 threads and doubling all file events.
  4. **Unbounded initial walk & O(N) recompute:** Lines 43–47 recursively walk the entire tree with no file/depth cap and recompute `total_bytes` by iterating the entire `sizes` map on every single file event (lines 84–86).
* **Fix direction:** Always wait for `GetOverlappedResult(..., TRUE)` after `CancelIoEx`; canonicalize & deduplicate `dirs`; refresh watchers when sessions change; maintain a running `total_bytes` counter and cap initial tree walks.

#### BUG-18 [High] — `DeviceMonitor` Broken in Session 0 (`HWND_MESSAGE`), Handle Leaks, Early-`stop()` Deadlock, and Missing USB Storage VID/PID
* **Location:** `agent/platform/windows/device_win.cpp:22-41, 78-82, 105-126`
* **Cause:**
  1. `DeviceMonitor` runs inside the Session 0 Windows Service and calls `RegisterDeviceNotificationW(hwnd_, &f, DEVICE_NOTIFY_WINDOW_HANDLE)` on an `HWND_MESSAGE` window. In Windows Services, Microsoft mandates `DEVICE_NOTIFY_SERVICE_HANDLE` (delivered via `HandlerEx` `SERVICE_CONTROL_DEVICEEVENT`); `HWND_MESSAGE` windows in Session 0 do not reliably receive `WM_DEVICECHANGE` plug/unplug events.
  2. `stop()` (`lines 78-82`) checks `if (hwnd_) PostMessageW(...)`; if `stop()` runs before `loop()` creates `hwnd_`, `PostMessageW` is skipped and `thread_.join()` deadlocks forever.
  3. The `HDEVNOTIFY` handles returned by `RegisterDeviceNotificationW` (line 119) are leaked (never unregistered via `UnregisterDeviceNotification`).
  4. `parse_device_path` searches for `vid_`/`pid_` in `USBSTOR#Disk&Ven_...`, which doesn't contain VID/PID (so `vendor_id` and `product_id` are always empty for USB storage).
* **Fix direction:** Register device notifications on `g_status_handle` using `DEVICE_NOTIFY_SERVICE_HANDLE` in `ServiceHost` (or use `CM_Register_Notification` from `cfgmgr32.dll`, which works natively in Session 0 without any window/message loop).

#### BUG-19 [High] — `NetworkMonitor` Blocks Main Thread with Wire DNS Queries, Generates Fake Blocked-DNS Alerts, Mis-Attributes Shared CDN IPs, and Leaks Memory
* **Location:** `agent/platform/windows/network_win.cpp:430-441, 498-534, 553-644`
* **Cause:**
  1. **Blocking wire DNS queries on core thread + self-inflicted alerts:** `refresh_dns_cache()` runs every 4 s on the agent core thread and calls `DnsQuery_W(..., DNS_QUERY_STANDARD, ...)` (line 513) instead of `DNS_QUERY_NO_WIRE_QUERY`. This sends live network DNS queries to AI domains every 15 s (causing the CCC's Unbound DNS sinkhole to log repeated AI DNS queries from the PC even after the student closed the tab!) and stalls the core loop whenever DNS is slow/unreachable.
  2. **Wrong allocator free (`LocalFree` vs `DnsFree`):** Lines 529–530 free undocumented `DnsGetCacheDataTable` entries with `LocalFree` instead of `DnsFree(..., DnsFreeFlat)`.
  3. **Shared CDN false positives + unbounded memory:** `ip_to_domains_` (line 665) maps raw remote IP → AI domains and is **never pruned**. Because ChatGPT, Claude, Perplexity, etc. share Cloudflare/Fastly/Google CDN IPs with thousands of benign sites (StackOverflow, documentation, university LMS, etc.), once any AI domain resolves to a CDN IP, **any student HTTPS traffic to benign sites on that IP fires HIGH-severity `net.ai_traffic` alerts**.
  4. **Raw socket issues:** `SIO_RCVALL` (`start_sni_sniffer`) copies every IPv4 packet on the primary NIC into user-mode (CPU overhead under heavy downloads), ignores IPv6 and secondary NICs, and has a handle close-while-in-use race between `stop()` (`closesocket`) and `sni_thread_` (`recv(s, ...)`).
* **Fix direction:** Use `DNS_QUERY_NO_WIRE_QUERY | DNS_QUERY_CACHE_ONLY`; free with `DnsFree`; track per-socket/5-tuple SNI instead of permanent IP→domain maps (or expire entries tightly); synchronize socket shutdown with `shutdown()` before joining `sni_thread_`.

#### BUG-20 [High] — Ending a Session / Disabling AI Overview Deletes Permanent Installer Browser Policies (DoH, QUIC, GenAI)
* **Location:** `agent/platform/windows/system_win.cpp:248-267, 281-292, 311-324`, `installers/windows/xephyguard.nsi:243-260`
* **Cause:** `xephyguard.nsi` writes `GenAiDefaultSettings`, `GeminiSettings`, `HelpMeWriteSettings`, `QuicAllowed`, `DnsOverHttpsMode`, and Firefox `DNSOverHTTPS\Enabled` + `Locked` permanently into `HKLM`. However, whenever `set_browser_ai_overview_suppressed(false)` or `set_browser_proxy_pac("")` runs (when a session ends, on `always_on` mode, or on service stop), `system_win.cpp` **deletes** those exact `HKLM` values! Additionally, `set_firefox_search_policy(false)` runs `RegDeleteTreeW` on the entire `Firefox\SearchEngines` key.
* **Impact:** After the first session ends (or after a service restart), Chrome/Edge/Firefox DoH, QUIC, and built-in Gemini/GenAI features are silently **re-enabled** on student PCs, allowing students to bypass DNS/SNI monitoring.
* **Fix direction:** Only toggle `DefaultSearchProvider*` / `ProxyMode` / `ProxyPacUrl` on session state changes; never delete the baseline transport hardening (`QuicAllowed`, `DnsOverHttpsMode`, Firefox `DNSOverHTTPS`) or baseline AI feature blocks (`GenAiDefaultSettings`, `GeminiSettings`, `HelpMeWriteSettings`) that the installer owns.

#### BUG-21 [High] — Server `EventSchema` Silently Wipes All `kill` Command Results (`detail.processes` Always Empty)
* **Location:** `server/app/Services/Ingest/EventSchema.php:49, 138-155`, `agent/core/src/agent.cpp:1467`
* **Cause:** The agent reports `kill` command results as `detail = {"processes": [{"pid": 123, "exe": "ollama", "killed": true}]}`. On the server, `EventSchema` validates `command_result.detail` with `map2:32`. Inside `EventSchema::map()`, line 142 skips any array key where `!is_string($k)`. Because `processes` is a 0-indexed list (`0, 1, 2...`), every element is silently discarded, storing `"processes": []`.
* **Impact:** Instructors can never see on the CCC whether a remote `Kill` command actually succeeded or failed.
* **Fix direction:** Add a dedicated `@cmd_detail` nested schema in `EventSchema.php` (supporting `processes` as `@kill[]` or `list` items) instead of `map2:32`.

#### BUG-22 [High] — One-Shot Enrollment Token Permanently Lost on Network Drop / Crash; `collected`/`superseded` Never Handled
* **Location:** `server/app/Services/EnrollmentService.php:173-186`, `agent/core/src/uplink.cpp:85-105`, `agent/core/src/enroll.cpp:147-171`
* **Cause:** `EnrollmentService::poll()` clears `issued_token = null` immediately upon returning the `approved` payload. If the response is lost on the wire, if `xephyguard-agent.exe` crashes before `cfg_.save()` completes, or if `enroll` (without `--no-wait`) and the service poll simultaneously, the next poll gets `{"status": "collected"}`. `Uplink::poll_enrollment()` ignores `"collected"` and `"superseded"` without even logging an error, polling every 5 seconds forever while the PC stays permanently offline/unenrolled.
* **Fix direction:** Log an explicit error on `"collected"` / `"superseded"` (and stop tight polling), ensure `enroll` never races with the running service, and consider confirming credential receipt before burning `issued_token` (or allowing a short re-fetch window with the same `poll_token`).

#### BUG-23 [High] — NSIS Installer Security, Validation & Silent-Install Bugs
* **Location:** `installers/windows/xephyguard.nsi:102-147, 161-167, 192-208, 268-319`
* **Cause:**
  1. **Silent install succeeds without enrolling:** In silent mode (`/S`), NSIS skips `ServerConfigPage` / `ServerConfigPageLeave`. Running `/S` without `/KEY` or `/CAFP` skips enrollment, starts an unenrolled service, and exits `0` (success).
  2. **Pre-existing `%ProgramData%\XephyGuard` hijack:** `CreateDirectory` reuses a folder a standard user may have pre-created under `%ProgramData%`; `icacls /grant:r` does not reset ownership (`/setowner`) or check for NTFS junctions/symlinks (unlike `firstrun.ps1`).
  3. **Unverified `$EXEDIR\ca.crt`:** Line 193–195 copies any `ca.crt` sitting next to the installer and imports it into `LocalMachine\Root` (line 207) without checking it against `/CAFP`.
  4. **Unchecked `nsExec` calls & stack leak:** ~25 `nsExec::ExecToLog` / `ExecToStack` calls (including `icacls`, `certutil`, `manifest.sha256` generation, `sc failure`, `sc sdset`, `netsh`, `sc start`) never `Pop` their return codes — leaking values onto the NSIS stack and hiding install failures.
  5. **Unescaped TOML writes:** `$CCC` and `$CAFP` are written directly into `agent.toml` without validation/escaping; a stray quote or backslash corrupts `agent.toml` so the agent falls back to empty defaults.
  6. **Enrollment key on command line:** Line 297 passes `--key "$KEY"` in process argv (visible to local users via process inspection while `enroll` runs).
* **Fix direction:** Validate `/KEY` and `/CAFP` in `.onInit` for silent mode (aborting on missing/invalid inputs); reset ownership and reject reparse points on `%ProgramData%\XephyGuard`; verify `ca.crt` SHA-256 against `$CAFP` before importing; `Pop` and check every `nsExec` result; pass enroll key via env var/stdin.

#### BUG-24 [High] — Multiple Windows Screen Capture & Live Streaming Bugs
* **Location:** `agent/packaging/windows/xephyguard-helper.rc`, `agent/apps/screen_streamer.cpp:27-35, 219-274`, `agent/apps/helper_main.cpp:500`, `xephyguard-screen/capture/win_gdi_capture.cpp:20-21`, `xephyguard-screen/capture/win_multi_capture.cpp:8-24, 78-99`, `xephyguard-screen/agent/agent_state.cpp:403-567`, `agent/core/src/agent.cpp:851-871, 997-1037`, `agent/core/src/websocket.cpp:151-171`
* **Cause:**
  1. **No DPI awareness:** `xephyguard-helper.exe` has no Per-Monitor-V2 DPI manifest or `SetProcessDpiAwarenessContext` call. On Windows PCs with 125%/150% scaling, `WinGdiCapture` (`GetSystemMetrics`) captures cropped/blurry scaled dimensions, and `GetCursorPos()` returns virtual coordinates while DXGI captures physical pixels — causing the viewer's cursor overlay to be severely offset from the real cursor.
  2. **DXGI held open 24/7 while idle + permanent GDI downgrade:** `platform_capture()` calls `dxgi->initialize()` immediately when the helper starts (even with 0 viewers), holding D3D11/DXGI resources open permanently. If the helper launches during lock screen/UAC/RDP, DXGI fails once and permanently falls back to slow GDI for the entire login session.
  3. **Second simultaneous DXGI instance + UI freeze on `evidence_shot()`:** `evidence_shot()` runs synchronously on `helper_main`'s main loop (blocking UI/IPC/pings/keystats) and creates a brand-new `WinMultiOutputCapture` while live viewing already holds DXGI duplication (and calls `initialize()` twice — once in `platform_capture()`, once in `evidence_shot()`). On multi-monitor Windows PCs, `evidence_shot()` also only captures Monitor 1 (`kAllScreens` is unsupported by `WinMultiOutputCapture`).
  4. **Infinite 33 Hz spin on `CaptureStatus::Error`:** `AgentStateMachine::capture_loop()` handles `Lost`, `SecureDesktop`, `NoChange`, and `Ok`, but lets `CaptureStatus::Error` fall through to a 30 ms sleep without ever reinitializing capture — leaving live view permanently black after a GPU reset or monitor change.
  5. **Live stream never recovers after Fast User Switching / RDP reconnect:** `screen_relay_->set_source()` is only updated when `screen_caps` arrives (connect/config), never when `check_helpers()` detects the active session changed.
  6. **Unsynchronized `WSAPoll` on closed socket:** `WebSocketClient::raw_wait_readable()` copies the raw socket fd under `io_mu_`, releases `io_mu_`, and calls `WSAPoll`, racing with `send_loop` closing the socket (`POLLNVAL` or recycled handle).
* **Fix direction:** Add Per-Monitor-V2 DPI awareness to `xephyguard-helper.exe`; initialize DXGI lazily on `on_view_start` and release it on `on_view_stop`; reinitialize capture on `CaptureStatus::Error` with backoff; run `evidence_shot()` off the main loop (reusing the active capture or GDI safely); reconcile `screen_relay_->set_source()` in `check_helpers()`.

---

## Part 4 — Medium-Severity Bugs

#### BUG-25 [Medium] — Tray Icon Missing When Helper Starts at Logon Before `explorer.exe` or After Shell Restart
* **Location:** `agent/platform/windows/helper_win.cpp:228-253`
* **Cause:** `TrayUi` calls `Shell_NotifyIconW(NIM_ADD, ...)` only once in its constructor, uses `DefWindowProcW`, and never handles `RegisterWindowMessageW(L"TaskbarCreated")`. Because the Session 0 agent launches `xephyguard-helper.exe` within 2 seconds of logon (often before `explorer.exe` creates the taskbar), `NIM_ADD` fails silently and the student never sees the transparency indicator or balloon notifications. Restarting `explorer.exe` also permanently erases the icon.
* **Fix direction:** Handle `TaskbarCreated` in a custom `WndProc` (using a non-`HWND_MESSAGE` top-level hidden window, since `HWND_MESSAGE` does not receive broadcast `TaskbarCreated` messages!) and retry `NIM_ADD` if the initial call fails.

#### BUG-26 [Medium] — Helper Never Exits on Windows Logoff/Shutdown and Writes Zero Logs on Windows
* **Location:** `agent/apps/helper_main.cpp:135, 359-522`, `agent/platform/windows/helper_win.cpp:271-278`, `agent/CMakeLists.txt:98`
* **Cause:**
  * `helper_main()` loops `while (true)` forever and `TrayUi::pump()` ignores `WM_QUIT` / `WM_ENDSESSION`, causing Windows shutdown/logoff delays ("Apps are preventing shutdown") until forcibly terminated.
  * `xephyguard-helper.exe` is built with `WIN32_EXECUTABLE ON` (no console) and calls `log::init("", log::Level::info, true)`, sending all logs to a nonexistent `stderr`. Production debugging of helper crashes/IPC failures on student PCs is completely blind.
* **Fix direction:** Exit the loop cleanly on `WM_QUIT` / `WM_ENDSESSION` and log to `%LOCALAPPDATA%\XephyGuard\helper.log` (with size rotation).

#### BUG-27 [Medium] — Windows `SystemInfo` Gaps: `mac_addresses()` Overflow, Wrong User Profile Paths, Missing `set_lab_dns()`
* **Location:** `agent/platform/windows/system_win.cpp:45-90`, `agent/core/src/agent.cpp:110-112`
* **Cause:**
  1. `mac_addresses()` allocates a fixed 16 KB buffer for `GetAdaptersAddresses` and returns empty `[]` on `ERROR_BUFFER_OVERFLOW` instead of resizing and retrying (fails on PCs with Hyper-V/WSL/VirtualBox/VPN/Bluetooth adapters).
  2. `sessions()` hardcodes `us.home = profiles_dir() + "\\" + user`, which is wrong for domain/AzureAD/Microsoft accounts or renamed accounts (e.g. `C:\Users\student.LAB`, `C:\Users\taki_000`), silently breaking `FileWatcher` and `ArtifactScan`.
  3. `SystemInfo` does not override `set_lab_dns()`, so DNS pinning in `gateway` mode is a no-op on Windows.
* **Fix direction:** Retry `GetAdaptersAddresses` on `ERROR_BUFFER_OVERFLOW`; resolve true home path via `GetUserProfileDirectoryW` on the session token; implement or explicitly document `set_lab_dns()` for Windows.

#### BUG-28 [Medium] — Heartbeat Falsely Reports `capabilities.keys = false` on Windows; Helper Sends `session = "unknown"`
* **Location:** `agent/core/src/agent.cpp:1271`, `agent/platform/windows/factory_win.cpp:14`, `agent/apps/helper_main.cpp:385-386`
* **Cause:** `build_heartbeat()` sets `caps["keys"] = plat_.input != nullptr && plat_.input->available()`. On Windows `plat_.input` is always `nullptr` (the helper handles keys), so every Windows PC falsely reports `keys: false` to the CCC dashboard. Meanwhile `helper_main.cpp` reads Linux env vars `XDG_SESSION_TYPE`/`DISPLAY`, reporting `"session": "unknown", "display": ""` on Windows.
* **Fix direction:** Include connected helper `caps.keys` when computing `caps["keys"]`; report `"win"` / WTS session name on Windows in `hello`.

#### BUG-29 [Medium] — Keystroke Stats Bugs: Split `paste_chords` Rows, Key Auto-Repeat Inflation, Wall-Clock Corruption
* **Location:** `agent/core/src/agent.cpp:836-844, 1130-1140`, `agent/platform/windows/helper_win.cpp:194-203`, `agent/core/src/keystats.cpp:40-87`
* **Cause:**
  1. On Windows, `paste_chord` messages increment `Agent::paste_chords_`, causing `flush_keystats()` to emit separate synthetic `key_stats` rows with `keys: 0, source: "service"`, while actual key counts arrive in `"source": "helper"` rows with `paste_chords` omitted.
  2. `ll_keyboard()` counts every repeated `WM_KEYDOWN` while a key is held down as a rapid keystroke, inflating WPM and burst counts.
  3. `KeyStatsAggregator` uses wall clock (`now_ms()`) instead of monotonic `steady_ms()`. An NTP step or clock adjustment backwards makes `times_` unsorted (violating `std::partition_point` precondition), produces negative IKI values (counted as `< 120 ms` bursts), and stalls flushing until wall time catches up.
* **Fix direction:** Include `paste_chords` in the helper's own `KeyStatsAggregator` window on Windows; track held keys or ignore auto-repeat on the same `vkCode`; compute IKI with `steady_ms()` while recording `window_start` in wall time.

#### BUG-30 [Medium] — `EventQueue` SQLite Lock Failures, Uncaught `std::stoll`, `nullptr` UB, and No WAL Checkpoint
* **Location:** `agent/core/src/event_queue.cpp:14-41, 90-91, 189`
* **Cause:**
  * No `sqlite3_busy_timeout()` is set — concurrent reads (e.g., `xephyguard-agent status` or rapid service restart) immediately fail with `SQLITE_BUSY`, silently dropping events.
  * If `sqlite3_open` fails, `db_` stays `nullptr` and the agent silently runs as a zombie dropping all events forever.
  * `std::stoll(*v)` at line 30 is uncaught (crashes startup on corrupted kv row).
  * Lines 90, 91, and 189 pass `sqlite3_column_text(...)` directly to `std::string` / `json::parse` without null-checking (UB if SQLite returns `NULL`).
  * `queue.db` / `queue.db-wal` never runs `PRAGMA wal_checkpoint(TRUNCATE)` or `VACUUM`.
* **Fix direction:** Set `sqlite3_busy_timeout(db_, 5000)`, guard `sqlite3_column_text` against `nullptr`, handle corrupted `seq_high_water` safely, and periodically checkpoint WAL.

#### BUG-31 [Medium] — `NetworkIsolator` Stalls Core Thread with `netsh`, Misses Disabled Rules, and Lacks IPv6 CCC Exemption
* **Location:** `agent/platform/windows/isolator_win.cpp:27-142`, `agent/core/src/agent.cpp:1621-1635`
* **Cause:**
  * `run_netsh()` blocks up to 30 s synchronously on the **core agent thread** (`active()` and `network_lock()` run every 20 s; `isolate()` runs 3 `netsh` calls sequentially). If `WaitForSingleObject` times out, the child `netsh.exe` is not terminated.
  * `active()` and `network_lock()` only check `netsh advfirewall firewall show rule name="..." == 0` — which still returns `0` if someone **disabled** the rule (`enable=no`) or changed its action to `allow`.
  * `resolve()` only resolves `AF_INET` (IPv4) while blocking all `2000::/3` IPv6, cutting off IPv6-only CCC hosts.
* **Fix direction:** Use the Windows Firewall COM API (`INetFwPolicy2` / WFP) directly instead of spawning `netsh.exe` every 20 s (faster, verifies `Enabled == true` and `Action == NET_FW_ACTION_BLOCK`, and avoids blocking the core thread), and exempt IPv6 CCC addresses.

#### BUG-32 [Medium] — `effective_pac_url()` Rejects Valid PAC When Agent Uses Hostname While CCC Uses IP
* **Location:** `agent/core/src/agent.cpp:980-990`, `agent/core/src/util.cpp:234-258`, `server/app/Services/PolicyService.php:149-151`
* **Cause:** `PolicyService` builds `proxy_pac_url` from `Setting::get('ccc_ip')` (e.g., `https://192.168.10.2/proxy.pac`). If the agent was configured with a DNS hostname (`/CCC=ccc.lab.edu`), `trusted_pac_url()` does a strict string comparison `to_lower(host) == to_lower(cfg_.ccc_host)`, rejects the PAC URL, and silently disables proxy enforcement on every PC.
* **Fix direction:** Either construct the PAC URL using the agent's configured `cfg_.ccc_host` (keeping only the path `/proxy.pac`), or validate that the PAC URL resolves to/matches the pinned CCC endpoint.

#### BUG-33 [Medium] — Windows `ProcessMonitor` Misses Short-Lived Processes, Misses Grandchildren on `kill()`, and Omits `svchost` from `kill_exempt`
* **Location:** `agent/platform/windows/process_monitor_win.cpp:292-330`, `agent/core/src/policy.cpp:116-117`
* **Cause:**
  * `watch()` returns `false` on Windows (polling only every `process_scan_s`, default 5 s), so short-lived CLI AI invocations (`curl`, quick Python scripts, `ollama run`) between polls are completely missed.
  * `kill()` only terminates direct children (not grandchildren), and terminates child PIDs without verifying their `start_time` or checking `kill_exempt`.
  * `Policy::default_for()`'s `kill_exempt` list omits `svchost`, `sihost`, `taskhostw`, `conhost`, `ctfmon`, `fontdrvhost`, etc. — an accidental dashboard kill by exe name on `svchost` will crash/BSOD Windows.
* **Fix direction:** Walk the full descendant process tree in `kill()` while checking creation time >= parent creation time and `kill_exempt`; expand `kill_exempt` with critical Windows system executables.

#### BUG-34 [Medium] — Auto-Evidence Uploads Dropped Without Retry on Transient Error; `Realtime::run` Ignores Config Updates
* **Location:** `agent/core/src/uplink.cpp:37-73, 197-244`
* **Cause:**
  * `send_evidence()` moves `evidence_` out before the HTTP POST; any transient failure permanently discards the screenshot instead of retrying within the 60 s nonce TTL. Also `queue_evidence()` unconditionally overwrites any previously queued evidence upload.
  * `Realtime::run()` stays inside `PusherClient::run()` forever once started, never noticing changes to `realtime.app_key`, `channel`, or `ccc_host` in `UplinkView`.
* **Fix direction:** Retry failed evidence uploads on network/5xx errors until the 60 s deadline expires; check for `UplinkView` config changes in `Realtime` / `PusherClient`.

#### BUG-35 [Medium] — High-CPU & False-Positive Signatures / Scanning Bugs
* **Location:** `xephyguard-screen/agent/privacy.cpp:64`, `xephyguard-screen/CMakeLists.txt:46`, `data/signatures/processes.yaml:27, 37, 42, 76, 116, 131, 171`, `data/signatures/extensions.yaml:15, 23-28`, `agent/core/src/artifact_scan.cpp:21-61`, `data/signatures/artifacts.yaml:7-16`
* **Cause:**
  1. `PrivacyFilter::match_rule()` recompiles `std::regex` from scratch on every captured frame and every 30 Hz cursor update.
  2. `libjpeg-turbo` is compiled with `WITH_SIMD OFF`, making screen JPEG encoding 3–5× slower on student CPUs.
  3. `proc.gpt4all` (`processes.yaml:37`) specifies `cmdline_contains: [gpt4all]` with **no `interpreters` list**, matching *any* program whose command line contains `gpt4all` (e.g., opening `gpt4all.txt` in Notepad/VS Code kills the editor in Test mode!). Generic exe names like `void`, `jan`, `amp`, `lms`, `poe`, `comet` also falsely kill student-compiled homework executables.
  4. `ext.gemini_assist` (`extensions.yaml:15`) lists `googleapis.com` as an active backend domain — any VS Code traffic to any `*.googleapis.com` API triggers a high-severity active-AI alert. Chrome extension IDs (lines 23–28) still carry the comment `(verify IDs against store before relying on them)`.
  5. `artifact_scan.cpp:21-42` produces **duplicate alerts on Windows** because `artifacts.yaml` lists both `~/.ollama/models` (expands with `/`) and `%USERPROFILE%\.ollama\models` (expands with `\`), which don't deduplicate in `seen`. Also `scan.roots` walks all of `D:\`, `E:\`, `F:\` up to 200,000 files every 15 minutes (heavy I/O on PCs with large data partitions) and doesn't skip NTFS junctions in step 1.
* **Fix direction:** Precompile regexes once in `PrivacyFilter::set_rules()`; enable SIMD in `libjpeg-turbo` when NASM is available; tighten `processes.yaml` & `extensions.yaml`; normalize/canonicalize paths in `artifact_scan.cpp` and check `GetDriveTypeW == DRIVE_REMOVABLE` for USB drive scanning.

#### BUG-36 [Medium] — `TrayUi::notify()` Spawns Unbounded System-Modal `MessageBoxW` Popups on Detached Threads
* **Location:** `agent/platform/windows/helper_win.cpp:254-270`
* **Cause:** Every `notify` (including automatic rule warnings) spawns a detached thread calling `MessageBoxW(..., MB_TOPMOST | MB_SETFOREGROUND | MB_SYSTEMMODAL)`. Multiple alerts pile up overlapping system-modal dialogs that steal focus during coding exams and can outlive helper shutdown.
* **Fix direction:** Use Windows balloon/toast notifications for routine rule warnings, or limit modal dialogs to at most one non-overlapping instructor message dialog on a managed thread.

#### BUG-37 [Medium] — `enroll` Missing One-Time `enroll_token` Support & Incomplete Windows Uninstaller Cleanup
* **Location:** `agent/core/src/enroll.cpp:113-120`, `server/app/Http/Controllers/Agent/EnrollController.php:20-42`, `installers/windows/xephyguard.nsi:328-370`
* **Cause:**
  * The server supports one-time auto-approval tokens (`enroll_token`), which would avoid clicking Approve on 50+ PCs, but `enroll.cpp` only ever sends `enroll_key` and has no `--token` option.
  * `Section "Uninstall"` in `xephyguard.nsi` leaves behind `%ProgramData%\XephyGuard` (containing `agent.key`, `agent.toml`, `queue.db`, logs), `BuiltInDnsClientEnabled`, `ProxyMode`, `ProxyPacUrl`, `ExtensionInstallBlocklist`, `DefaultSearchProvider*`, `AIModeSettings`, `Brave`/`Opera`/`Vivaldi` policy keys, Firefox `Proxy`/`SearchEngines` keys, and per-user `HKCU` `DisableTaskMgr` / `AutoConfigURL`.
* **Fix direction:** Add `--token` support to `enroll.cpp` and `/ENROLLTOKEN=` to `xephyguard.nsi`; clean all agent-created registry policies and offer/perform `%ProgramData%\XephyGuard` removal on uninstall.

---

## Part 5 — Low-Severity Bugs & Hardening Gaps

#### BUG-38 [Low] — No Client Certificate Expiry Warning or Renewal
* **Location:** `agent/core/src/crypto.cpp:171-177`
* **Cause:** `crypto::cert_seconds_left()` is implemented but never called anywhere. Enrolled agents have no certificate renewal flow and will silently fail mTLS authentication when their 825-day client certificate expires.

#### BUG-39 [Low] — Missing or Empty `manifest.sha256` Silently Disables Binary Integrity Check
* **Location:** `agent/core/src/agent.cpp:1189-1219`
* **Cause:** If `manifest.sha256` failed to generate at install time (see BUG-23) or was deleted, `manifest` is empty and `check_integrity()` silently skips the hash comparison without emitting any tamper event or log warning.

#### BUG-40 [Low] — UDP Auto-Discovery Fails on Multi-Homed Windows PCs
* **Location:** `agent/core/src/discovery.cpp:46-58`
* **Cause:** Sending to `INADDR_BROADCAST` (`255.255.255.255`) on an unbound socket on Windows only transmits on one interface (lowest metric — often a virtual/WSL/VirtualBox/Wi-Fi adapter instead of the lab Ethernet NIC). Always pass `/CCC=<ip>` in production.

#### BUG-41 [Low] — Log Rotation Thrash on Failed Rename
* **Location:** `agent/core/src/log.cpp:32-39`
* **Cause:** If `std::filesystem::rename(g_path, g_path + ".1")` fails (e.g., `.1` is held open by an editor/log viewer on Windows), `g_file` reopens the already-≥5 MB file in append mode and then attempts `file_size` + `close` + `rename` + `open` on every single log write thereafter.

#### BUG-42 [Low] — Placeholder Notice URL & Drifted Windows Browser Policies
* **Location:** `installers/windows/notice.txt:5`, `installers/windows/xephyguard.nsi:243-261`
* **Cause:** `notice.txt` still contains literal `http://<CCC address>/notice`, and the hardcoded browser policies in `xephyguard.nsi` are missing several newer AI policies present in `installers/browser-policies/*.json` (Chrome `TabOrganizer`/`TabCompare`/`HistorySearch`/`CreateThemes`, Edge `EdgeHistoryAISearchEnabled`/`GenAILocalFoundationalModelSettings`, Firefox `GenerativeAI`).

#### BUG-43 [Low] — Minor Parsing & Edge-Case Bugs
* **Location:** `agent/apps/agent_main.cpp:84`, `agent/core/src/agent.cpp:80`, `agent/core/src/http.cpp:140`, `agent/core/src/crypto.cpp:151-152`
* **Cause:**
  * `agent_main.cpp:84`: uncaught `std::stoi` on invalid `--timeout` argument.
  * `agent.cpp:80`: `Agent::Agent` applies cached `Policy::from_json(j)` without checking its error output parameter.
  * `http.cpp:140`: builds `Host: <host>:<port>` without brackets around IPv6 addresses.
  * `crypto.cpp:151-152`: `X509_NAME_add_entry_by_txt` uses `MBSTRING_ASC` without checking return value (can fail on non-ASCII Windows computer names).

#### BUG-44 [Low] — Deployment & Runtime Dependency Risks (`vc_redist`, `deploy-agents.ps1`)
* **Location:** `installers/windows/xephyguard.nsi:186`, `agent/CMakeLists.txt:15-17`, `new_setup_scripts/windows/deploy-agents.ps1:176-199`
* **Cause:**
  * If `xephyguard-agent.exe` / `xephyguard-helper.exe` are built without the static vcpkg triplet (`x64-windows-static`), `xephyguard.nsi` does not bundle or install `vc_redist.x64.exe`, causing student PCs without VS C++ Redistributable to fail immediately on startup with missing `VCRUNTIME140.dll`.
  * `deploy-agents.ps1:176` constructs `$installArgs` without quoting values and assumes WinRM is already enabled and firewalled open on every student PC.

---

## Recommended Priority Order Before Tomorrow's Rollout

1. **Must-Fix Before Installing on Lab PCs (avoids revisiting every PC):**
   * **BUG-08** (don't overwrite `agent.toml` on reinstall/upgrade; consider adding a signed auto-update path or deploying via GPO/PDQ/WinRM)
   * **BUG-01, BUG-02, BUG-03, BUG-04** (reliable restart after Task Manager kill for both service & helper, single-instance helper mutex, fix `FILE_FLAG_FIRST_PIPE_INSTANCE`, verify `sc.exe` exit codes)
   * **BUG-06, BUG-07** (SmartScreen bypass strategy via GPO/Unblock-File/Trusted cert + fix NSIS `SetOutPath`)
   * **BUG-09** (import `ca.crt` into `LocalMachine\Root` *after* `enroll`)
   * **BUG-10** (call `net::net_init()` at startup before firewall/SNI)
   * **BUG-11, BUG-12, BUG-13** (fix TLS 1.3 WebSocket 10 s drop, IPC races, and `WH_KEYBOARD_LL` blocking/priority inversion)
   * **BUG-14, BUG-20** (prevent stuck proxy PAC / deleted browser DoH & QUIC policies)
2. **Fix Before First Graded Exam:**
   * **BUG-15, BUG-16, BUG-17, BUG-18, BUG-19, BUG-21, BUG-22, BUG-24, BUG-25, BUG-35** (deadlocks, stack corruption, DNS wire query loop / CDN false positives, broken `kill` result reporting, screen DPI/error spin, tray icon at logon, false-positive `proc.gpt4all` / `googleapis.com` rules).

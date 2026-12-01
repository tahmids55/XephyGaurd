# Windows agent bug fixes (from docs/AGENT_PRODUCTION_BUGS.md)

Goal: fix all confirmed bugs from `docs/AGENT_PRODUCTION_BUGS.md`, highest production impact first, one small commit per step.
Verdicts come from code review (2026-12-01). Nothing in the audit was run on real Windows yet — run `docs/WINDOWS_TEST_CHECKLIST.md` after Waves 1–2 before rolling out to lab PCs.

## Start a new chat with
> Read CLAUDE.md and docs/plan/agent-bugfix.md. Do only the first unchecked step. Tick it here, commit, then give me
> the ready-to-paste prompt for the next step.

## Rules for each step
- Branch `improve`. Plain commit messages, no attribution lines. Never commit CLAUDE.md, build/, *.zip, .env.
- One step = one commit, one component, < 300 changed lines, tests in the same commit where the code is testable.
- Run the touched component's lint + tests (CLAUDE.md Commands). Windows-only code: compile check only, and say
  "compile-checked only". NSIS/PowerShell: say "not run".
- [ASK] steps change a behaviour in docs/FEATURES.md or need an owner decision: stop and ask first.
- Read only the line ranges needed; terse replies; no subagents.

## Not fixing (checked, not a code bug or handled operationally)
- **BUG-15** (`MsgThread` stop deadlock): `CreateWindowExW` creates the thread message queue before the `running_` check in `helper_win.cpp:83`, so normal stop cannot hang; still guard `if (!hwnd_) return;` if `MsgThread` is touched.
- **BUG-06.4** (Mark-of-the-Web SmartScreen prompt): expected Windows behaviour for browser downloads; handled by the deployment method (GPO/Intune/WinRM/`Unblock-File`, step 34) or a publicly trusted signing cert.

---

## Steps

### Wave 1: Rollout blockers — data loss, lockouts, policies, protocol (MUST DO before rollout)
- [x] 1. **BUG-20** `agent/platform/windows/system_win.cpp`: turning AI Overview suppression or PAC off removes only the
  values that feature adds (`DefaultSearchProvider*`, `AIModeSettings`, `ProxyMode`, `ProxyPacUrl`, Firefox `Proxy` and
  only XephyGuard-added Firefox search entries rather than `RegDeleteTreeW` on all of `SearchEngines`). Never delete
  installer baseline values: Chrome `GenAiDefaultSettings`/`GeminiSettings`/`HelpMeWriteSettings`, Chrome+Edge
  `QuicAllowed`/`DnsOverHttpsMode`, Firefox `DNSOverHTTPS`. Drop the `keep_transport_hardening` juggling.
- [x] 2. **BUG-08.2** `installers/windows/xephyguard.nsi`: on upgrade keep an existing `agent.toml` (only create it on
  a fresh install, or update `[ccc]` without wiping `[identity]`/`[paths]`); skip `enroll` when `agent.crt` exists and
  `agent.toml` already has a `token`. Do not disable `sc.exe failure` until ready to replace files, and always restore it
  even if an error aborts install.
- [x] 3. **BUG-07 + BUG-09 (installer)** `installers/windows/xephyguard.nsi`: fix the `.cer` path (`SetOutPath "$INSTDIR"`
  before `File "XerophyteLabs-CodeSigning.cer"`); after a successful `enroll`, import `ca.crt` (fingerprint already
  verified by `enroll`) into `LocalMachine\Root`. [ASK] whether the self-signed code-signing cert should stop going into
  `Root` (import to `TrustedPublisher` only, or drop entirely). *(Decision: import to `TrustedPublisher` only; keep
  uninstall cleanup for both `Root` and `TrustedPublisher`.)*
- [x] 4. **BUG-09 (agent)** `agent/core/src/enroll.cpp` + `agent.cpp`: on Windows, after `enroll` downloads/verifies
  `ca.crt` and when `on_enroll_approved` writes `ca_pem`, also install the lab CA via `plat_.trust->install(...)` so CLI
  enrolls and CA refreshes trust the lab CA too.
- [x] 5. **BUG-14** `agent/platform/windows`: persist what the agent applied (PAC URL, managed extension IDs) under
  `HKLM\SOFTWARE\XephyGuard\Managed`; on start, reconcile from it so a stale PAC or `ExtensionInstallBlocklist` left by a
  crash/reboot is always cleared. Helper (`helper_system_win.cpp`): same for HKCU `AutoConfigURL` under
  `HKCU\Software\XephyGuard`.
- [x] 6. **BUG-10** `agent/apps/agent_main.cpp` + `agent/platform/windows`: call `net::net_init()` at the start of
  `main()` (and inside `NetworkIsolator::resolve` / `NetworkMonitor::open_sni_socket`) so `WSAStartup()` always runs
  before cached-policy firewall locks or raw sockets.
- [x] 7. **BUG-35.3** `data/signatures/processes.yaml`: give `proc.gpt4all` an `interpreters` list (or drop
  `cmdline_contains`). [ASK] for generic exe names (`jan`, `void`, `amp`, `lms`, `poe`, `comet`, `crush`, `goose`):
  require a second signal or lower to alert-only. Validate with `compile_signatures.py`. *(Decision: lower to
  alert-only (`severity: medium`): `proc.jan` and `proc.editor.void` lowered to `medium`, `lms`/`comet`/`poe` split
  into `medium` rules `proc.lmstudio_cli`/`proc.desktop.comet`/`proc.desktop.poe`, `amp`/`crush`/`goose` kept in
  `medium` `proc.cli.misc`.)*
- [x] 8. **BUG-21** `server/app/Services/Ingest/EventSchema.php`: allow `command_result.detail.processes` as a capped
  list of `{pid, exe, killed}` objects instead of letting `map2:32` drop integer-indexed items. Add feature/unit test.
- [x] 9. **BUG-22 (agent)** `agent/core/src/uplink.cpp`: on `collected`/`superseded` log an error once and back off
  (60 s); on `rejected` stop polling. Add unit test if reachable.
- [x] 10. **BUG-22 (server)** [ASK] `server/app/Services/EnrollmentService.php`: avoid permanently stranding a PC if the
  HTTP response drops during `poll()` (e.g., allow re-fetching with the same `poll_token` for a short 60 s window until
  the agent authenticates its first mTLS call, instead of nulling `issued_token` on the first GET). Add server test.
  *(Decision: Option 1 — 60 s re-fetch window via `enrollments.collected_at` plus immediate burn of `issued_token` on
  first mTLS auth tracked by `agents.credentials_confirmed_at`.)*
- [x] 11. **BUG-32** [ASK] `agent/core/src/agent.cpp` + `util.cpp`: accept `proxy_pac_url` when its host matches
  `cfg_.ccc_host` or the resolved IP the agent connects to (alternative: server builds `proxy_pac_url` from the host the
  agent used, or agent builds `https://<ccc_host>/proxy.pac`). Update tests. *(Decision: Option 1 — agent accepts
  `https://` PAC URLs matching `cfg_.ccc_host` or its resolved IP(s) via `net::resolve_host_ips`, cached for 60 s.)*

### Wave 2: Rollout blockers — crashes, races, restart, tamper resistance (MUST DO before rollout)
- [x] 12. **BUG-12** `agent/platform/windows/ipc_pipe_win.cpp`:
  - Server: close `c->h` only under `c->write_mu` with a `closed` flag (never close while `send`/`broadcast` writes).
  - Client: add a finite timeout (e.g., 2 s) to `overlapped_write`, close on write failure, and synchronize `connect`,
    `send`, `receive`, `connected`, and `close` **without self-deadlocking**: use an internal `close_locked()`, and do
    **not** hold `mu_` across blocking `WaitForSingleObject` or `overlapped_write` (snapshot/refcount handle or use a
    dedicated IPC writer thread + bounded send queue, which also fixes `BUG-13` priority inversion).
- [x] 13. **BUG-13** `agent/apps/helper_main.cpp` + `agent/platform/windows/helper_win.cpp`: `ll_keyboard` must never
  perform IPC writes, spawn threads, or block on any lock shared with background-priority screen threads — only set an
  atomic flag / push to a tiny lock-free/short-lock queue drained by the helper main loop. Ensure `WindowMonitor` and
  `ClipboardMonitor` also enqueue into the non-blocking IPC writer queue (from step 12) so `THREAD_MODE_BACKGROUND_BEGIN`
  screen encoding cannot stall them.
- [x] 14. **BUG-16** `agent/platform/windows/helper_win.cpp` + `agent/apps/helper_main.cpp`: guard `g_last_win_app` /
  `g_last_win_title` with a mutex; replace detached paste-probe threads with one joinable worker thread (and avoid
  double-sleeping 50 ms + 20 ms).
- [x] 15. **BUG-17** `agent/platform/windows/file_watcher_win.cpp` + `agent/core/src/agent.cpp`: after `CancelIoEx`,
  always wait with `GetOverlappedResult(dir, &ov, &n, TRUE)` before freeing stack `buf`/`ov`; keep a running
  `total_bytes` counter; canonicalize & dedupe watched dirs; cap the initial recursive walk and skip junctions. In
  `agent.cpp`, call `restart_watchers()` when the set of logged-in users changes (not only at boot/policy change).
- [x] 16. **BUG-02 (installer)** `installers/windows/xephyguard.nsi`: `Pop` and check exit codes of `sc failure`,
  `sc failureflag`, `sc sdset`, and `sc start`; change failure actions to `reset= 86400 actions= restart/5000/restart/5000/restart/15000`.
- [x] 17. **BUG-02 (agent)** `agent/core/src/agent.cpp`: move slow synchronous `netsh`/firewall/isolation/USB startup
  out of `Agent::Agent` constructor and call `plat_.service_host->notify_ready()` before running them in `Agent::run`
  (keep network lock applied before `Uplink` starts, or pump `SERVICE_START_PENDING` checkpoints so SCM never hits
  Error 1053).
- [x] 18. **BUG-03** `agent/platform/windows/ipc_pipe_win.cpp`: pass `FILE_FLAG_FIRST_PIPE_INSTANCE` only on the very
  first pipe creation at server startup, and keep one listening/sentinel pipe handle alive until `stop()` so a rogue or
  closing client handle cannot lock out helper reconnects with `ERROR_ACCESS_DENIED`.
- [x] 19. **BUG-04** `agent/apps/helper_main.cpp` + `agent/platform/windows/system_win.cpp` + `agent/core/src/paths.cpp`
  + `agent/core/src/agent.cpp`:
  - Helper: create a per-session single-instance mutex (`Local\XephyGuardHelper`) and exit cleanly if already running.
  - Service: log `WTSQueryUserToken`/`DuplicateTokenEx` errors with `last_error_text()` (use `SecurityImpersonation`);
    track both launch time in `HelperLauncher::procs_` (kill & relaunch if a spawned helper fails to connect within 60 s)
    and last IPC message time per connected helper (kill & relaunch if silent for 60 s).
  - Resolve `default_helper_path()` relative to `self_exe_path()` as primary fallback (works on fresh installs AND
    upgrades even in custom `$INSTDIR`).
- [x] 20. **BUG-04.3** `installers/windows/xephyguard.nsi`: write `[paths] helper = "$INSTDIR\xephyguard-helper.exe"`
  when creating/updating `agent.toml`.
- [x] 21. **BUG-01** [ASK] `agent/platform/windows/system_win.cpp` + `installers/windows/xephyguard.nsi`: decide student
  privilege model — if students may have local admin rights on lab PCs, harden service stop resistance (drop
  `SERVICE_ACCEPT_STOP` during active sessions, tighten service SDDL, and/or add a watchdog scheduled task); if students
  are strictly standard non-admin users, verify standard users cannot stop or kill `XephyGuardAgent` and document it.
  *(Decision: Option A — students are strictly standard non-admin users; retain `SERVICE_ACCEPT_STOP` for admins/installer,
  tighten `IU`/`SU` service SDDL to read-only `CCLCSWLORC`, verify rights, and document requirement in installer README
  and Windows test checklist.)*
- [x] 22. **BUG-05** [ASK] `agent/platform/windows/helper_system_win.cpp` + `installers/windows/xephyguard.nsi`: stop
  writing `DisableTaskMgr` in HKCU (keep HKLM from the `LocalSystem` service only); uninstall clears both HKLM and
  loaded HKCU profiles. *(Decision: approved — HKLM-only from `LocalSystem` service; helper clears any stale legacy
  HKCU value when disabled and never writes `1`; uninstall clears HKLM and all loaded `HKEY_USERS` hives.)*

### Wave 3: Networking, screen streaming, and reliability (do before first graded exam)
- [x] 23. **BUG-11 + BUG-24.6** `agent/core/src/tls.cpp` + `agent/core/src/websocket.cpp`:
  - Return `-2` (retry/timeout) from `TlsConnection::read_some()` on `WSAETIMEDOUT` / `EAGAIN` / `SSL_ERROR_WANT_READ`
    so TLS 1.3 `KeyUpdate` / delayed `NewSessionTicket` / fragmented records never drop an idle `ScreenRelay` or
    `PusherClient` WebSocket, and never hold `io_mu_` across a 10 s blocking read.
  - Fix `WebSocketClient::raw_wait_readable()` so it never polls a closed/recycled socket handle concurrently with
    `send_loop` closing it. Add unit tests.
- [x] 24. **BUG-24 (DPI + helper capture)** `agent/packaging/windows/xephyguard-helper.rc` + `agent/apps/screen_streamer.cpp`
  + `agent/apps/helper_main.cpp`:
  - Add Per-Monitor-V2 DPI awareness (`SetProcessDpiAwarenessContext` / manifest) to `xephyguard-helper.exe` so GDI
    capture isn't cropped and DXGI cursor coordinates match on 125%/150% displays.
  - Initialize DXGI lazily in `on_view_start` and release it in `on_view_stop` (never hold D3D11/DXGI open while idle or
    permanently downgrade to GDI on startup lock-screen).
  - Run `evidence_shot()` off `helper_main`'s event loop, stop calling `initialize()` twice, and avoid conflicting with
    an active live-view DXGI duplication.
- [x] 25. **BUG-24 (`xephyguard-screen` + core)** `xephyguard-screen/agent/agent_state.cpp` + `agent/core/src/agent.cpp`:
  - Reinitialize capture with backoff on `CaptureStatus::Error` in `AgentStateMachine::capture_loop()` instead of
    spinning forever at 33 Hz.
  - Reconcile `screen_relay_->set_source()` inside `Agent::check_helpers()` when the active session changes (Fast User
    Switching / RDP reconnect). Add unit tests.
- [x] 26. **BUG-19** `agent/platform/windows/network_win.cpp`:
  - Switch `DnsQuery_W` to `DNS_QUERY_NO_WIRE_QUERY | DNS_QUERY_CACHE_ONLY`; free `DnsGetCacheDataTable` entries with
    `DnsFree(..., DnsFreeFlat)` instead of `LocalFree`.
  - Add TTL (~5 min) and size cap to `ip_to_domains_`.
  - Fix the SNI raw-socket close-while-in-use race between `stop()` and `sni_thread_` (close socket only after joining
    or synchronize shutdown cleanly).
  - [ASK] CDN false positives: require SNI / 5-tuple match rather than raw shared-CDN IP mapping. *(Decision: Option A —
    strict SNI 5-tuple match via bounded 5-min TTL `SniFlowTable` plus `hints_.process_domains` fallback for dedicated AI
    apps; drop `DnsGetCacheDataTable`/`DnsQuery_W` and raw `ip_to_domains_` completely.)*
- [x] 27. **BUG-18** `agent/platform/windows/device_win.cpp`: fix Session 0 USB arrival/removal notifications by using
  `CM_Register_Notification` (`cfgmgr32.dll`, works natively in Session 0 without any window) or
  `RegisterDeviceNotificationW(..., DEVICE_NOTIFY_SERVICE_HANDLE)`; fix early-`stop()` deadlock, unregister handles on
  stop, and resolve VID/PID for `USBSTOR` parent devices.
- [x] 28. **BUG-23** `installers/windows/xephyguard.nsi` + `agent/apps/agent_main.cpp`:
  - Silent mode without `/ENROLLKEY` (or `/ENROLLTOKEN`) or without `/CAFP` aborts with exit code 2.
  - Reset ownership (`/setowner *S-1-5-32-544`) and reject NTFS junctions/symlinks on `%ProgramData%\XephyGuard` before
    extracting files.
  - Verify `$EXEDIR\ca.crt` SHA-256 against `/CAFP` before importing; reject quotes/backslashes/newlines in `$CCC` and
    `$CAFP`; `Pop` and check every `nsExec` call.
  - Support passing enrollment key via `XG_ENROLL_KEY` env var (instead of command-line argv).
- [x] 29. **BUG-37** `agent/core/src/enroll.cpp` + `installers/windows/xephyguard.nsi` (two commits: agent first, then
  installer):
  - Agent: add `--token` (`enroll_token`) support to `enroll`.
  - Installer: add `/ENROLLTOKEN=`; on uninstall remove all agent-written registry policies (`BuiltInDnsClientEnabled`,
    `ProxyMode`, `ProxyPacUrl`, `ExtensionInstallBlocklist`, `DefaultSearchProvider*`, `AIModeSettings`,
    `Brave`/`Opera`/`Vivaldi`, Firefox `Proxy`/`SearchEngines`, `HKLM\SOFTWARE\XephyGuard`, `HKCU\Software\XephyGuard`).
    [ASK] whether uninstall should also delete `%ProgramData%\XephyGuard` (keys, config, DB). *(Decision: Option A —
    delete `%ProgramData%\XephyGuard` by default on uninstall, with `/KEEPDATA` switch to preserve it.)*
- [x] 30. **BUG-30** `agent/core/src/event_queue.cpp`: add `sqlite3_busy_timeout(db_, 5000)`, null-safe
  `sqlite3_column_text`, guarded `stoll` on `seq_high_water`, periodic `PRAGMA wal_checkpoint(TRUNCATE)`, and explicit
  retry/error handling instead of silently running with `db_ == nullptr`. Unit tests.
- [x] 31. **BUG-34** `agent/core/src/uplink.cpp`: keep pending evidence upload on transient network/5xx errors and retry
  until the 60 s nonce deadline (use a small bounded queue instead of blindly overwriting `evidence_`); detect
  `UplinkView` realtime config changes (`app_key`/`channel`/`ccc_host`) in `Realtime::run` and reconnect. Unit tests.
- [x] 32. **BUG-33** `agent/platform/windows/process_monitor_win.cpp` + `agent/core/src/policy.cpp`: walk the full
  descendant tree (including grandchildren) in `kill()`, killing children only if creation time >= parent's and exe is
  not in `kill_exempt`; add `svchost`, `sihost`, `taskhostw`, `conhost`, `ctfmon`, `fontdrvhost` to `kill_exempt`. Tests.
- [x] 33. **BUG-35 (rest)**:
  - `xephyguard-screen/agent/privacy.cpp`: precompile regexes once in `set_rules()`.
  - `data/signatures/extensions.yaml`: drop `googleapis.com` from `ext.gemini_assist`; [ASK] verify/replace sample Chrome
    extension IDs. *(Decision: Option A — replaced `googleapis.com` with specific Gemini Code Assist subdomains; verified
    Chrome Web Store IDs, removed taken-down `jgjaeacdkonaoafenlfkkkmbaopkbilf`, fixed mislabeled Merlin/AITOPIA entries,
    and added verified Sider/HARPA/MaxAI IDs.)*
  - `agent/core/src/artifact_scan.cpp`: normalize/canonicalize paths before deduplicating `seen`, skip symlinks/junctions
    in step 1, and on Windows only scan `DRIVE_REMOVABLE` drive letters instead of walking entire fixed `D:\`/`E:\`/`F:\`
    partitions every 15 min.
  - `xephyguard-screen/CMakeLists.txt`: [ASK] enable `WITH_SIMD` when NASM is available. *(Decision: Option A — auto-enable
    `WITH_SIMD` via `XG_JPEG_SIMD` when `nasm`/`yasm` is found on x86/x86_64 or on non-x86 targets, falling back to `OFF`
    with `REQUIRE_SIMD OFF`.)*

### Wave 4: UX, ops, hardening, and low-severity fixes
- [x] 34. **BUG-06 + BUG-44** [ASK] `scripts/sign_binaries.ps1` + `scripts/release.sh` + `new_setup_scripts/windows/deploy-agents.ps1` + docs:
  - Add `-TimestampServer` in `sign_binaries.ps1`; document signing `XephyGuard-Setup-*.exe` (avoid shipping unsigned
    Linux-built NSIS exe), static CRT (`x64-windows-static`) vs `vc_redist`, and GPO/Intune/WinRM deployment without MOTW.
  - Quote `/ENROLLKEY`, `/CCC`, `/CAFP` arguments properly in `deploy-agents.ps1`.
  - *(Decision: Option A for both — RFC 3161 `-TimestampServer` + `-Thumbprint`/`-PfxPath` + status check in
    `sign_binaries.ps1`, optional `osslsigncode` `--win-sign-pfx` + loud unsigned warning in `release.sh`; standardize on
    static CRT `x64-windows-static` without bundling `vc_redist`, document SmartScreen/MOTW & CRT checks, and quote
    NSIS `/NAME="value"` args + reject bad chars in `deploy-agents.ps1`.)*
- [x] 35. **BUG-25 + BUG-36** [ASK for 36] `agent/platform/windows/helper_win.cpp`: change `TrayUi` from `HWND_MESSAGE`
  to a hidden top-level window so it receives broadcast `TaskbarCreated`, re-add the icon on shell restart, and retry
  `NIM_ADD` when started before `explorer.exe`; show routine rule warnings as balloons/toasts and allow at most one
  non-overlapping instructor message dialog on a managed thread. *(Decision: Option A — always show tray balloons;
  show at most one non-overlapping, non-`MB_SYSTEMMODAL` dialog on a managed joinable thread only for direct instructor
  `message` commands via `modal: true` / `IStudentUi::notify_dialog`, closing cleanly on helper exit.)*
- [x] 36. **BUG-26** `agent/apps/helper_main.cpp` + `agent/platform/windows/helper_win.cpp`: log to
  `%LOCALAPPDATA%\XephyGuard\helper.log` with rotation; break cleanly out of `helper_main`'s loop on `WM_QUIT` /
  `WM_ENDSESSION` so `SettingsGuard` runs and Windows shutdown never hangs.
- [x] 37. **BUG-27 + BUG-28** `agent/platform/windows/system_win.cpp` + `agent/core/src/agent.cpp` + `agent/apps/helper_main.cpp`:
  - Retry `GetAdaptersAddresses` on `ERROR_BUFFER_OVERFLOW`; resolve true user profile dir via `GetUserProfileDirectoryW`.
  - Compute heartbeat `capabilities.keys` from connected helpers when `plat_.input == nullptr`; send `"session": "win"`
    (and WTS session name) in helper `hello`.
  - [ASK] whether Windows needs `set_lab_dns()` for `gateway` mode (skip if using `proxy_only` or router/DHCP DNS).
    *(Decision: Option A — keep `set_lab_dns()` as a documented no-op on Windows logging once when gateway mode requests
    DNS pinning; document that Windows gateway deployments rely on `proxy_only` or router/DHCP DNS.)*
- [x] 38. **BUG-29 + BUG-31** `agent/platform/windows` + `agent/core`:
  - `BUG-29`: ignore held-key auto-repeat in `ll_keyboard`; compute IKI from `steady_ms()` in `KeyStatsAggregator`; track
    `paste_chords` inside the helper's `KeyStatsAggregator` window on Windows instead of emitting separate zero-key
    `"service"` rows.
  - `BUG-31`: terminate `netsh` on timeout, verify firewall rule is actually enabled and `action=block` (prefer Windows
    Firewall COM `INetFwPolicy2` over spawning `netsh.exe` every 20 s on the core thread), and exempt IPv6 CCC addresses.
- [x] 39. **Lows (one small commit each):**
  - **BUG-38** `agent/core`: log certificate expiry warning via `crypto::cert_seconds_left()` (and track auto-renewal as
    a post-rollout enhancement).
  - **BUG-39** `agent/core/src/agent.cpp`: emit tamper event / warning when `manifest.sha256` is missing or empty.
  - **BUG-41** `agent/core/src/log.cpp`: stop retrying rotation on every single log line after a failed rename (backoff).
  - **BUG-42** `installers/windows`: fill/remove literal `http://<CCC address>/notice` placeholder in `notice.txt` and
    sync missing Chrome/Edge/Firefox AI policies from `installers/browser-policies/*.json`.
  - **BUG-43** `agent/apps/agent_main.cpp` + `agent/core`: guard `std::stoi` on `--timeout`, check `err` on cached
    `Policy::from_json`, bracket IPv6 literals in `http.cpp` `Host:` header, check `X509_NAME_add_entry_by_txt` return
    value (use `MBSTRING_UTF8`).
- [ ] 40. **Post-rollout / real-Windows verification:**
  - Run `docs/WINDOWS_TEST_CHECKLIST.md` on a real Windows 10/11 VM (standard student account + admin account) to verify
    multi-monitor `evidence_shot` (`BUG-24`), multi-NIC UDP discovery (`BUG-40`), static CRT dependencies (`BUG-44`),
    and Session 0 USB hotplug (`BUG-18`).
  - [ASK] **BUG-08.1 (Remote auto-updater):** design a lab-CA-signed remote agent upgrade command (or commit to GPO/Intune/PDQ
    management) so future updates never require manual per-PC reinstalls. *(Decision: Option B — CCC-triggered remote
    upgrade designed with offline ECDSA P-256 release signing, mTLS `:8443` download, anti-downgrade, and exam-mode
    protection; tracked in `docs/plan/agent-remote-upgrade.md`.)*

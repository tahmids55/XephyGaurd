# Windows test results: agent 0.1.0

Run of `docs/WINDOWS_TEST_CHECKLIST.md` on 2026-12-02 (UTC 2026-12-01 19:13-19:41).

## Setup and limits

- Windows 11 Home Single Language, build 10.0.26200, 12 cores. The **same PC also runs the CCC** (devstack from source,
  SQLite, CCC address 192.168.0.51), so the agent's traffic never crosses the lab network.
- Logged-in user is a local **admin**; there is no standard `student` account. Not a VM, not a clean machine.
- Agent built with MSVC 2022 (`x64-windows-static`, Release) at `b96a07f`; installer `XephyGuard-Setup-0.1.0.exe`
  built with NSIS from `installers/windows/xephyguard.nsi` (SHA-256 `7914e185…6061d1`), **unsigned**.
- Agent unit tests on this build: 186 run, 184 passed, 2 skipped (config round trip), 0 failed.
- Two tests before the fresh install: an in-place reinstall over an enrolled 0.1.0 agent, then the user uninstalled it
  and the checklist below was run on a fresh install.

## In-place reinstall (`/S` over an enrolled agent)

Pass. Exit 0, no prompt. `agent.toml`, `agent.crt` and `agent.key` byte-identical before and after; no new enrollment
(same agent row and cert serial); `manifest.sha256` rewritten and matching the installed binaries; service back to
Running in about 15 s and heartbeats resumed. Failure actions, service DACL and the `ProgramData\XephyGuard` ACL
were reapplied.

## Install and enrollment

| Item | Result | Notes |
|---|---|---|
| Static CRT (`BUG-44`) | Pass | `dumpbin /dependents`: no `VCRUNTIME140*`/`MSVCP140*` in agent or helper. Not run on a PC without the VC++ Redistributable. |
| Signing and MOTW (`BUG-06`) | **Fail** | `Get-AuthenticodeSignature`: `NotSigned` (no code-signing cert used for this build). |
| Silent install `/S /ENROLLKEY /CCC /CAFP` | Pass | Exit 0 in 13 s, no UI. |
| Pending within 10 s; Approve to green within 10 s | Pass | Pending in the same second the agent started; online 2 s after approval. |
| `sc qc` / `sc qfailure` | Pass | LocalSystem, AUTO_START; restart 5 s / 5 s / 15 s, reset 86400 s. |
| Lab CA in Root; `ProgramData\XephyGuard` not readable by `student` | Pass (partly) | CA present; ACL is SYSTEM + Administrators only. Not checked as a real standard user. |
| Wrong `/CAFP` refuses and the log says why | **Partial** | Refused: exit 5, no service, no enrollment, CA not imported. But the reason is only a `DetailPrint` (invisible with `/S`), and `Program Files\XephyGuard` and `ProgramData\XephyGuard` (binaries, `ca.crt`, `signatures.json`) are left behind because the check runs after extraction. |

## Session helper and transparency

| Item | Result | Notes |
|---|---|---|
| Tray icon with tooltip | Not checked | Helper runs in the user session; the icon itself was not inspected. |
| Ending `xephyguard-helper.exe` relaunches it | Pass | Relaunched after 1 s. |
| Helper per session (fast user switching / RDP) | Not testable here | Needs a second session. |
| Login banner | Not testable here | Needs sign-out. |

## Detection

| Item | Result | Notes |
|---|---|---|
| `timeout.exe` renamed to `ollama.exe` | Pass | `proc.ollama` alert 2 s after start (Always-on). |
| Listener on 127.0.0.1:11434 | Pass | `port.ollama` alert. |
| Copilot extension folder | Pass (by design) | `rescan` lists `github.copilot` as `ext.copilot`; an installed-but-idle extension alerts only in Test mode (`agent.cpp` `inactive_test_hits`). Test mode not run. |
| `wsl.exe` | Pass | `vm.wsl` alerts (also `vm.hyperv`). |
| USB stick, USB tethering | Not testable here | No hardware attached. |
| VPN | Pass (adapter) | Existing Tailscale adapter raised `net.vpn_adapter`; connecting a new VPN client not tested. |
| Focus changes | Pass | 50 `window_focus` events in a 2-minute Practice session (profile "Practice: AI allowed, logged"). |
| Copy / paste size, no text stored | Pass | `copy` and `paste` events with `chars`/`lines` only; a marker string typed and copied appears in **no** `events.data` or `alerts` row. Pasted into Notepad, not VS Code. |
| Typing gives `key_stats` counts only | Pass | 3 `key_stats` rows (counts and timing statistics only). |
| `Documents\Lab` saves give `file_activity` | Not run | Practice profile has `files` off and Test mode was not run; Always-on correctly collects nothing. |

Without any test action, the agent also flagged software really running on this PC: Claude Code CLI, the Antigravity
editor, AI web streams (`net.browser_ai`, `net.ide_ai`) and the Wi-Fi adapter.

## Actions and commands

| Item | Result | Notes |
|---|---|---|
| `kill` action for `proc.ollama` | Not run | Needs a Test profile; would also kill the test operator's own AI tools on this PC. |
| Dashboard "Message" | Pass | Command `ok` within 1 s, `result.helpers = 1`. Balloon not visually checked. |
| Isolate and restore | Not testable here | The CCC is on this PC. |

## Tamper

| Item | Result | Notes |
|---|---|---|
| `student` is not an admin | Not testable here | No standard account. |
| `sc stop` / `sc config` / `taskkill` fail for `student` | Not testable here | Service DACL is correct (`IU`/`SU` read-only), but not exercised as a standard user. |
| Admin stops the service during a session | Partial | Stop outside a session: `agent_stopping` event, no alert (correct). Not repeated during a session. |
| Admin `taskkill /F` | Pass | SCM restarted the agent after about 5 s; `tamper.unclean_restart` alert. |
| Clock change 1 h | Not run | Not done on the developer's own machine. |
| Edit `agent.toml` | Pass | `tamper.config_changed` alert 36 s later. |
| Replace `xephyguard-helper.exe` | Pass | `tamper.binary_hash_mismatch` and `tamper.binary_changed` (critical). Original restored and hash-checked. |

## Offline and resources

| Item | Result | Notes |
|---|---|---|
| Offline 2 min, events arrive without duplicates | Not testable here | A Windows Firewall rule blocking the agent does not filter traffic to the PC's own address (the CCC), so events arrived live. No duplicate `seq` for the agent. |
| Idle CPU < 1 %, working set < 30 MB | Pass (60 s sample, not 30 min) | Agent 0.16 % CPU, 17.7 MB working set, 7.2 MB private; helper 14.6 MB. Uplink not measured. |

## Uninstall

Done by the user before the fresh install: service, `Program Files\XephyGuard` and `ProgramData\XephyGuard` removed.
An older "XephyGuard Lab CA" (`3CAC9B95…`, not the current CA) remained in `LocalMachine\Root`; its origin is
unknown. Elevation prompt and "alert if a session was active" not checked.

## Findings

1. **Refused install leaves files behind** (installer): the `/CAFP` check runs after files are extracted.
2. **Silent failures give no reason** (installer): `/S` only returns exit 5, which several failures share.
3. **Reinstalled PC cannot be adopted** (server/agent): uninstall deletes `data\machine_id`, the reinstall reports a new
   `machine_uid`, and `EnrollmentService::approve` refuses adoption of a PC with a different `machine_uid`, even by
   explicit staff choice (DECISIONS #28 allows that). The PC is approved as a new record ("Maze-fy (2)") and the old
   record's agent certificate stays valid until it is retired.
4. **SQLite "database is locked"** on the dev CCC: occasional `500` on policy fetch and short "CCC unreachable"
   uplink blips; the agent always recovered.
5. **Two helpers launched about 1 s apart** after an agent restart; one remains.
6. **`xephyguard-agent.exe --version` does not print the version** (`agent_main.cpp` treats leading `--` as an
   option, so the `--version` branch never matches); `version` works.
7. Before this run, the dev database was missing two migrations (`create_allowlist_tables`,
   `add_enrollment_collect_window`), so every agent request failed with `no such column: credentials_confirmed_at`.
   Fixed by `php artisan migrate`; not an agent bug.

## Still to run on a separate lab PC or VM

Fresh install on a clean machine without the VC++ Redistributable, signed installer through GPO/WinRM, standard
`student` tamper tests, Test-mode items (`kill`, inactive extensions, `file_activity`, `tamper.agent_stopped`),
offline buffering, isolate, clock change, USB/tethering/VPN connect, login banner, multiple sessions, 30-minute idle
measurement, and uninstall during a session.

# Native CCC installer (Linux .deb, then Windows .exe), proxy_only only

Goal: install the server (CCC) without Docker in a few clicks, with no errors. Linux first (rehearsal), then Windows.
Gateway mode is not offered (code stays, untouched). The Docker `install.sh` path stays unchanged.

## Start a new chat with
> Read CLAUDE.md and docs/plan/ccc-installer.md (and docs/DECISIONS.md #34 once it exists). Do only the first
> unchecked step. Tick it here, commit, then tell me the next step and the /model to use for it.

## Rules for each step
- Branch `improve`. Plain commit messages, no attribution lines. Never commit CLAUDE.md, build/, *.zip, .env.
- One step = one commit, one component, < 300 changed lines, tests in the same commit.
- Run the touched component's lint + tests (CLAUDE.md Commands); shell: `bash -n` + `shellcheck`. PowerShell/NSIS on
  Windows: say "not run". Never claim it works without running it.
- [ASK] steps wait for the owner (new deps, VM, Windows PC). No sudo, Docker stack or push without asking.
- Read only the line ranges needed; terse replies; no subagents.
- Model: Sonnet high by default; **Opus** where marked (secrets, CA, mTLS, admin rights). Remind the owner to `/model`.

## Design
- **One setup engine in PHP** (`server/`): `xephyguard:preflight`, `xephyguard:install`, `xephyguard:doctor`
  (later `backup`/`restore`). Same code on Linux and Windows; OS-specific parts behind a small adapter
  (service manager, firewall, file permissions). Every external call uses argv arrays, never shell strings.
- **Same layout on both:** program dir (read-only), data dir (DB, CA, `.env`, logs, net state), 9 services:
  nginx, php (fpm on Linux / cgi on Windows), mysql, reverb, queue, scheduler, analysis, mitmproxy, discovery.
- **Pinned bundle** (SHA-256 checked at build): MySQL 8.4 on both (Ubuntu 24.04 ships only 8.0, EOL 2026-04),
  Python wheelhouse (analysis + mitmproxy, no pyarrow). Linux uses Ubuntu's php8.3-fpm + nginx; Windows bundles them.
- **User-facing CLI** `xephyguard-server setup|doctor|backup|restore` (not `xephyguard-ccc`, which is the Docker CLI).
- **No errors by design:** preflight before any change (admin/root, OS, 64-bit, RAM >= 4 GB, disk >= 20 GB, ports
  80/443/8443/8080/3306/47474 free with owning program shown, no XephyGuard Docker/native install present, fixed-IP
  warning); every step idempotent with a resume state file; `install.log` with a plain-English fix per error;
  "Done" only after `doctor` is green.
- **Safe defaults:** random secrets, internal ports on 127.0.0.1, firewall = lab subnet only, CA key 0600 / ACL,
  mTLS on :8443 unchanged, proxy_only forced.

## Steps
### Phase 0: docs (Sonnet)
- [x] 0.1 docs: DECISIONS #34 (native CCC installer, proxy_only only, layout, bundle), FEATURES entry, commit this plan.
- [x] 0.2 analysis: remove unused `pyarrow` from requirements (grep Dockerfiles too); analysis tests.

### Phase 1: setup engine, server/ (Opus)
- [x] 1.1 `xephyguard:preflight`: all checks above, human + `--json` output, exit code; tests with fakes.
- [x] 1.2 `xephyguard:install` part 1: write `.env` from template with random secrets, idempotent, never overwrite
      an existing secret; tests.
- [x] 1.3 install part 2: DB user/database, migrate, `ca:init`, `bootstrap`, network_mode=proxy_only, resume state
      file; tests (SQLite).
- [x] 1.4 `xephyguard:doctor`: DB, CA files + key permissions, queue, scheduler heartbeat, Reverb, analysis health,
      proxy :8080, PAC, mTLS handshake :8443; tests.
- [x] 1.5 `install.log` + error messages with fixes; commands into docs/DEVELOPMENT.md.

### Phase 2: proxy/ (Sonnet)
- [x] 2.1 xg_netpolicy: data dir from env (default unchanged); native proxy_only skips Unbound/nft calls; tests.
- [x] 2.2 cross-platform launcher for mitmdump `regular@0.0.0.0:8080` (replaces proxy-entrypoint.sh in native mode); tests.

### Phase 3: native configs, ccc-deploy/native/ (Opus for 3.1)
- [x] 3.1 nginx template: 80/443/8443, mTLS, strips client `X-SSL-*`/fingerprint headers, loopback upstreams.
- [x] 3.2 MySQL config template (127.0.0.1, datadir) + 9 hardened systemd units.
- [x] 3.3 9 WinSW XML service files.
- [x] 3.4 server: install renders the templates and registers services through the adapter (systemctl / WinSW); tests.
- [x] 3.5 server: MySQL datadir init (`--initialize-insecure`) + start mysql before `database`; service-user ownership
      of writable data dirs (Linux); `mitmproxy/mitmproxy-ca.pem` from the CA; start all services after `bootstrap`; tests.

- [x] 3.6 server: native install gives mitmproxy its own interception CA (DECISIONS #33), never the lab root key: new
      step `interception_ca` (replaces an old lab-root bundle, restarts the proxy), `interception-ca.crt` for S-75,
      doctor fails on a lab-root bundle; tests. (Found after merging main; done before 5.1.)

### Phase 4: Linux .deb, installers/linux-ccc/ (Sonnet)
- [x] 4.1 [ASK] pin file (MySQL 8.4 tarball, wheel hashes) + `build-deb.sh` (stage, wheelhouse, `composer --no-dev`,
      `npm run build`, `dpkg-deb`), Depends php8.3-fpm/nginx/python3; `xephyguard-server` wrapper.
- [x] 4.2 [ASK] clean Ubuntu 24.04 VM test: install, doctor green, this PC's agent enrolls, proxy_only blocks an AI
      site. Fixes as follow-up commits; result in docs/EVALUATION.md (native CCC install section).
      Seen in the VM: stock nginx held :80 (fixed). Still open, not tested: the agent .deb uses `/var/lib/xephyguard`
      too (postinst sets 0700 root, purge deletes it), so agent and CCC cannot share one PC yet.

### Phase 5: Windows .exe, installers/windows-ccc/ (Opus)
- [x] 5.1 [ASK] Windows pins (PHP 8.3 NTS zip, nginx, MySQL 8.4 zip, Python embeddable, WinSW, vc_redist) + `build-exe.sh`
      staging (win_amd64 wheels, embeddable `._pth`). Approved 2026-11-30. Python is 3.13.17 (3.12 has no Windows
      builds after 3.12.10); staged 613 MB on Linux, never run on Windows.
- [x] 5.2 NSIS script: pages (folder, lab IP from list, lab name), preflight, files, vc_redist, shortcuts, uninstaller.
      Data dir `ProgramData\XephyGuard Server` (owner 2026-11-30). Compiles with NSIS 3.09 (2026-11-30, after 2 fixes:
      `NSD_Edit_SetTextLimit`, lab-name character list in a variable); never run on Windows.
      Open: on Linux the agent's state dir and the CCC data dir are both /var/lib/xephyguard.
- [x] 5.3a server + ccc-deploy/native: template paths may contain spaces where quoted (the NSIS defaults `Program Files\
      XephyGuard Server`, `ProgramData\XephyGuard Server` were refused; owner chose this fix 2026-11-30); tests.
      `nginx -t` run on Linux with a spaced data dir; Windows nginx / MySQL / WinSW quoting not run.
- [x] 5.3b server: `WinswServiceManager` enter/grant/register set the NT SERVICE ACLs (icacls, SIDs) when each file is
      created (firstrun runs before / after install only; owner 2026-11-30); links refused; tests. Not run on Windows.
- [x] 5.3 `firstrun.ps1`: `extension_dir` in `php\php.ini` (absolute), data dir base ACL (owner Administrators,
      only SYSTEM + Administrators, children inherit; per-service ACLs are 5.3b), MySQL init, artisan install, WinSW register, firewall, trust lab CA on
      this PC only (THREAT_MODEL entry). Input from env XG_SETUP_PROGRAM_DIR/DATA_DIR/CCC_IP/LAB_SUBNET/LAB_NAME
      (xephyguard-server.nsi); add firstrun.ps1 to build-exe.sh; take ownership of a data dir a user pre-created;
      start the 9 services at the end (on an upgrade NSIS stopped them and install skips its done `start` step).
      Done 2026-11-30: written, test.sh + bash -n pass; never run (no PowerShell here). Doctor is not run by it (as the
      Linux wrapper); 5.4 adds Status.
- [x] 5.4 Start menu: Dashboard, Start / Stop / Status (doctor). `xephyguard-server.ps1 start|stop|status [-Pause]`
      (asks for admin rights through UAC itself); test.sh + bash -n pass; compiles; never run on Windows.
- [ ] 5.5 [ASK] Windows 10/11 test with WINDOWS_TEST_CHECKLIST.md; fixes as follow-up commits.

### Phase 5G: screen gateway on the native CCC (Opus; owner 2026-11-30, DECISIONS #37)
- [x] G.1 server + ccc-deploy/native + installers service lists: `xephyguard-screen` systemd/WinSW templates, nginx
      `/screen-gw/` (Docker rules), `screen.env` / XML secrets, WinSW ACL, 10 services; setup re-runs services, mysql,
      migrate, start every time (upgrades); tests; `nginx -t` on Linux.
- [x] G.2 installers: build-exe.sh and build-deb.sh build the gateway (`GOTOOLCHAIN=go1.27.4`, `-mod=readonly`,
      `-trimpath`) into `screen/`; uninstall removes it; test.sh; rebuild the .exe. Built 0.1.2 .exe + .deb; the Linux
      binary answers /screen-gw/health; Windows not run.

### Phase 5C: Windows control panel (owner 2026-11-30, DECISIONS #38)
- [x] C.1 installers: `xephyguard-control.ps1` (PowerShell + WinForms), staged with `app.ico`, desktop + Start menu
      shortcuts, finish-page checkbox, uninstall; test.sh. Window and logic tested on Windows with simulated services;
      installer not compiled (no NSIS on that PC).
- [ ] C.2 rebuild the .exe, install, check on Windows as administrator: shortcuts, finish page, real start / stop /
      restart, logs, health check.
- [ ] C.3 [ASK] Linux counterpart for the .deb.

### Phase 5R: native code runner (Opus; owner 2026-12-02, DECISIONS #41)
Spike (owner, not in the repo): 21/21 tests passed; Windows Defender scans each new .exe for about 2.8 s (so the wall
clock starts after launch); the Windows job CPU limit is imprecise (so the runner polls job CPU time every 50 ms).
New Go dependency `golang.org/x/sys` (approved with #41). Linux keeps Piston.
- [x] R.1 [ASK folder] runner service (Go, like `xephyguard-screen/`): Piston-compatible `POST /api/v2/execute` on
      127.0.0.1:2000; LPAC AppContainer with `registryRead` only, registered profile, one container SID per slot;
      job object (memory, processes, UI); CPU limit by polling every 50 ms; detached processes, no child processes;
      wall clock from launch; output caps as F132; Go tests; Windows code behind build tags.
      Done 2026-12-02 in `runner/` (`module xephyguard-runner`, `golang.org/x/sys v0.50.0`): compile allows child
      processes (`CREATE_NO_WINDOW`, cap 64) for `gcc`/`g++` drivers while run blocks them (`DETACHED_PROCESS`,
      `PROCESS_CREATION_CHILD_PROCESS_RESTRICTED`, cap 1); `go vet`, Linux cross-compile check, and Windows LPAC + API
      tests pass; bundled toolchains and virtual service account not yet run (R.3/R.6).
- [x] R.2 ccc-deploy/native + server: WinSW template `xephyguard-runner` (11 services), per-slot folders with ACLs
      for that slot's container SID only, service account ACLs as #42 (`WinswServiceManager`); tests.
      Done 2026-12-02: `ccc-deploy/native/winsw/xephyguard-runner.xml.in` (11 Windows services; Linux stays 10),
      runner + toolchains under `<program-dir>/runner/{mingw,python,jdk}`, per-slot `<data-dir>/runner/slot-0..7`
      Modify ACLs for each slot's derived AppContainer SID (`S-1-15-2-...`) only, toolchain RX ACLs for the 8 slot
      SIDs when present, `NT SERVICE\xephyguard-runner` ACLs as #42; `pint --test` and 486/488 server tests pass
      (2 skipped, 0 failed); `installers/windows-ccc/` service lists deferred to R.3; not yet run against real WinSW/icacls.
- [x] R.3 [ASK] installers: `build-exe.sh` toolchain pins in `pins.env` (MinGW-w64 gcc / g++ static, Python
      embeddable, Temurin JDK; SHA-256 after checking the publisher's proof, as 5.1), build the runner as G.2;
      uninstall removes it; test.sh; rebuild the .exe.
      Done 2026-12-02 (owner approved pins): pinned WinLibs MinGW-w64 16.2.0 UCRT (.zip, `.zip.sha256` proof) and
      Temurin JDK 21.0.13.1+2 (.zip, Adoptium API + `.zip.sha256.txt` proof), reused GPG-verified Python 3.13.17
      embeddable for clean `runner/python/`, built `runner/xephyguard-runner.exe` (`GO_VERSION=1.27.4`), updated
      service lists (`firstrun.ps1`, `xephyguard-server.nsi`, working-tree `xephyguard-control.ps1`) to 11 services
      and uninstaller `RMDir /r "$INSTDIR\runner"`. `bash -n`, PowerShell parse check, and `windows-ccc/test.sh` pass
      in WSL; installer `.exe` not rebuilt on this PC (no `makensis`/`php8.3`/`unzip`/`go` in WSL).
- [x] R.4 server: config for the native runner (URL, language versions) and an `xephyguard:doctor` check (runner
      answers, C / C++ / Python / Java present); tests.
      Done 2026-12-02: env-configurable `piston_versions` (`XG_PISTON_VERSION_{C,CPP,PYTHON,JAVA}`, defaulting to `*`
      when `XG_NATIVE=true` and `native.env` setting `XG_PISTON_URL` + `*`), `PistonClient::runtimes()`, and
      `HealthChecks` `Code runner` row for Docker and native Windows (skipped on native Linux `.deb`); `pint --test`
      and 487/489 server tests pass (2 skipped, 0 failed).
- [x] R.5 server: CRLF normalization in grading (`OutputMatch` already maps CRLF to LF in output; cover every
      compared value with `\r\n` runner output); tests.
      Done 2026-12-02: normalized runner `stdout`/`stderr`/`message` in `PistonClient::result()`, normalized graded
      `code` (matching `AttemptReview` `code_hash`) and `stdin` in `CodeGrader`, normalized CR/CRLF in
      `TestCaseController`, and expanded `LmsGradingTest` to cover CRLF/CR across `OutputMatch`, runner output,
      expected output, stdin, code hashing, and review lookup; `pint --test` and 488/490 server tests pass (2 skipped, 0 failed).
- [ ] R.6 [ASK] Windows: runner under its virtual service account (profiles, slot ACLs, limits) and a Windows 10
      test (C, C++, Python, Java; time / memory limit; no network). Fixes as follow-up commits; result in
      docs/EVALUATION.md.
      Partial 2026-12-02 (Windows 11 10.0.26200, non-admin live HTTP test, temp slot ACLs + local gcc 14.2 / Python
      3.12 / JDK 17): 14/14 passed after two LPAC fixes (create per-slot `Packages\<moniker>\AC\Temp` for redirected
      `TEMP`/`TMP` used by `gcc`/`g++`; desktop connect handling for `user32.dll` imported by `jli.dll`, plus `javac`
      child-process restriction). Still open: `.exe` rebuild on Linux, `NT SERVICE\xephyguard-runner` Session 0 service
      account test, Windows 10 test, and `docs/EVALUATION.md` entry.

### Phase 6: backup, import, docs (Sonnet; Opus for 6.1-6.2)
- [x] 6.1 server: `xephyguard:backup` / `restore` (DB dump, CA, `.env`); tests.
      Done 2026-12-02: `NativeBackup`, `BackupCommand` (`xephyguard:backup`), and `RestoreCommand` (`xephyguard:restore`)
      write/restore a 0600 zip (`manifest.json`, `db.sql` / `db.sqlite`, `.env`, `ca/`, optional `mitmproxy/`), passing
      DB password via `MYSQL_PWD` env only (never argv), verifying `-- Dump completed`, rejecting Zip Slip / symlinks /
      disallowed entries / SQLite paths outside data dir, and requiring `--force` before overwriting; `pint --test` and
      493/495 server tests pass (2 skipped, 0 failed); not yet run against live MySQL.
- [x] 6.2 server: import a Docker `xephyguard-ccc backup` archive (check its format first); tests.
      Done 2026-12-02: checked `ccc-deploy/bin/xephyguard-ccc` + `docs/SETUP_CCC.md` (`xephyguard-{db,ca,storage,mitmproxy,env}-TS`);
      added `DockerBackupArchive`, `NativeBackup::importDocker()`, and `xephyguard:import-docker` (validates tar checksums,
      refuses symlinks/hardlinks/traversal/wrong root/truncated `.sql.gz`, migrates `.env` to native `proxy_only` while
      keeping secrets and lab settings, loads MySQL via `MYSQL_PWD` env before writing disk, requires `--force` to
      overwrite); `pint --test` and 496/498 server tests pass (2 skipped, 0 failed); not yet run against live MySQL.
- [x] 6.3 uninstall: deb remove keeps data, purge deletes; NSIS asks before deleting data; NSIS removes the firewall
      group `XephyGuard Server` and the lab CA from LocalMachine\Root (firstrun.ps1 adds both).
      Done 2026-12-02: added `installers/linux-ccc/debian/{prerm,postrm}` (installed in `build-deb.sh`, stops/removes
      the 10 CCC systemd units on remove while keeping `/var/lib/xephyguard` and `xephyguard-agent.service`, deletes
      data + `xephyguard` user on purge) and updated `xephyguard-server.nsi` Uninstall to remove firewall group
      `XephyGuard Server` + lab CA from `LocalMachine\Root` and prompt (default No, link-checked) before deleting
      `$DATADIR`; `bash -n`, `linux-ccc/test.sh`, `windows-ccc/test.sh`, and `makensis` compile pass (live `.deb`/`.exe`
      uninstall not run).
- [x] 6.4 docs: RUNNING_THE_SERVER setup E, SETUP_CCC, README status.
      Done 2026-12-02: added Setup E (`.deb` + `.exe`, backup/restore/import-docker, uninstall) to
      `docs/RUNNING_THE_SERVER.md`, added native import cross-reference under Restore in `docs/SETUP_CCC.md`, and
      updated `README.md` repository table (`runner/`, `installers/`) and status table.

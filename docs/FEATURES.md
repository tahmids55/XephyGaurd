# XephyGuard — feature inventory

Every feature that exists in the code at commit `4ac2d8e` (branch `taki`), numbered so we can refer
to them (F1, F2, …). Built from the current code and `docs/HISTORY.md`. No code was changed.

**How the status was decided**
- **working**: an automated test for it passed on 2026-11-17 (agent 41/41, server 66/66, proxy 15
  + 2 skipped, analysis 7, eval 4). Not clicked through by hand.
- **partly working**: works, but has a known gap or defect (see `docs/HISTORY.md`).
- **broken**: confirmed not doing what it says.
- **unclear**: no automated test and not run by hand, or Windows-only (compile-checked only, never
  run on real Windows).

Flags: ⚠SEC security problem, ⚠PRIV conflicts with `docs/ETHICS.md`. These do not change the
status: a feature can work and still be a problem.

Roles: `assistant` < `instructor` < `admin`. `admin` passes every role check
(`User::hasRole`, `server/app/Models/User.php:30`). Route groups: `role:assistant,instructor`,
`role:instructor`, `role:admin` in `server/routes/web.php`.

Paths are relative to the repo root. `S/` = `server/app/`, `A/` = `agent/`.

---

## Contents
1. [CCC setup and operations](#1-ccc-setup-and-operations) — F1–F9
2. [Staff accounts and access](#2-staff-accounts-and-access) — F10–F13
3. [Enrollment and PC management](#3-enrollment-and-pc-management) — F14–F22
4. [Live lab dashboard](#4-live-lab-dashboard) — F23–F26
5. [Sessions, profiles and timetable](#5-sessions-profiles-and-timetable) — F27–F33
6. [Commands to PCs](#6-commands-to-pcs) — F34–F38
7. [Alerts and review](#7-alerts-and-review) — F39–F42
8. [Screen viewing and evidence](#8-screen-viewing-and-evidence) — F43–F47, F123
9. [Scoring, reports and research](#9-scoring-reports-and-research) — F48–F53
10. [Roster and consent](#10-roster-and-consent) — F54–F57
11. [Signatures and blocklists](#11-signatures-and-blocklists) — F58–F63, F135
12. [Network enforcement (gateway, DNS, proxy)](#12-network-enforcement-gateway-dns-proxy) — F64–F71
13. [Agent: monitoring on lab PCs](#13-agent-monitoring-on-lab-pcs) — F72–F86
14. [Agent: enforcement on lab PCs](#14-agent-enforcement-on-lab-pcs) — F87–F92
15. [Session helper (student desktop)](#15-session-helper-student-desktop) — F93–F97
16. [Public pages](#16-public-pages) — F98–F102
17. [Admin: health, settings, audit](#17-admin-health-settings-audit) — F103–F106
18. [Background jobs](#18-background-jobs) — F107–F111
19. [Packaging and deployment tools](#19-packaging-and-deployment-tools) — F112–F118, F124
20. [Evaluation tools](#20-evaluation-tools) — F119–F122
21. [LMS exams](#21-lms-exams) — F128–F134, F136
- [Environment variables](#environment-variables)
- [Config options](#config-options)
- [Third-party integrations](#third-party-integrations)
- [Database tables](#database-tables)

---

## 1. CCC setup and operations

### F1. First-run setup wizard
- **What:** a web form that creates the first admin account and the lab (name, CCC IP, network
  mode) on a fresh server.
- **Trigger:** `GET /setup`, `POST /setup` (throttled 10/min). Available until an admin exists.
- **Code:** `S/Http/Controllers/Web/SetupController.php` (`show`, `store`), `S/Services/Bootstrap.php`.
- **In/out/side effects:** writes `users`, `labs`, `settings`; regenerates network state
  (`NetworkPolicyWriter::write` → `storage/app/net/state.json`); audit entry.
- **Status:** working (`first_run_wizard_then_login`).
- **Test:** 1. Fresh DB, open `/setup`. 2. Fill the form. 3. You are sent to `/login` and can log in.

### F2. Bootstrap command
- **What:** seeds the lab, the 5 built-in profiles, blocklists, allowlist templates and rules from `data/`, publishes
  signatures and writes network state.
- **Trigger:** `php artisan xephyguard:bootstrap`.
- **Code:** `S/Console/Commands/BootstrapCommand.php`, `S/Services/Bootstrap.php::run`,
  `BlocklistService::importSeed`, `AllowlistService::importSeed`, `SignatureCompiler::importSeed/publish`.
- **In/out/side effects:** reads `data/blocklists/*.txt`, `data/allowlists/*.yaml`, `data/signatures/*.yaml`;
  writes `labs`, `profiles`, `blocklist_entries`, `allowlist_templates`, `allowlist_entries`, `rules`,
  `signature_versions`; writes `state.json`. Allowlist seeds never change a template staff edited.
- **Status:** working (`bootstrap_publishes_bundle_with_ai_and_ide_domains`). Seed import inserts missing
  rules and updates the others from the YAML, except rules saved in the dashboard (`rules.edited`), which
  it never overwrites (S-49, `SignatureSeedImportTest`).
- **Test:** 1. `cd server && php artisan xephyguard:bootstrap`. 2. `/profiles` lists 5 profiles;
  `/signatures` shows an active version.

### F3. Internal certificate authority
- **What:** creates the lab CA, issues the CCC server certificate (SANs = IPs + DNS names) and
  later signs agent client certificates and signature bundles.
- **Trigger:** `php artisan xephyguard:ca:init [--cn=] [--server-ip=*] [--server-dns=*] [--force]`;
  used automatically by enrollment (F15) and publishing (F61).
- **Code:** `S/Console/Commands/CaInit.php`, `S/Services/CertificateAuthority.php`
  (`create`, `issueServerCert`, `signClientCsr`, `signData`, `verifyData`, `fingerprint`).
- **In/out/side effects:** writes the CA key and cert to `XG_CA_DIR` (default
  `storage/app/private/ca`), server cert/key files.
- **Status:** working (used by the enrollment and signature tests). ⚠SEC the same CA key also
  signed bundles and sat in the proxy container until ccc-deploy Step 7 (`docs/HISTORY.md`, batch 5).
  The proxy's own interception CA (`XG_CA_DIR/interception-ca.crt`, certificate only, a separate self-signed root
  because the lab CA's `pathlen:0` allows no intermediate) is published when present: `interception_ca_sha256` in
  the agent policy, its PEM as `interception_ca` in the policy response, `GET /interception-ca.crt`, and its
  fingerprint on Downloads; a file that is not a CA certificate counts as none (S-75). ccc-deploy install.sh,
  `xephyguard-ccc update` and bootstrap-local.sh create it, and mitmproxy signs with it instead of the lab CA
  (ccc-deploy Step 7, DECISIONS #33).
- **Test:** 1. `php artisan xephyguard:ca:init --server-ip=127.0.0.1`. 2. `curl -s localhost:8000/ca.crt | openssl x509 -noout -subject -fingerprint -sha256`.

### F4. CCC doctor (self-check)
- **What:** checks the CCC (DB, CA + key mode, signatures, network state file, proxy and DNS ports, gateway firewall sets,
  proxy event delivery, disk, analysis service, job backlog, queue worker, scheduler, Reverb, PAC, mTLS :8443, PCs reporting, agent certificates, PC clocks) and explains problems
  in plain language. "Gateway firewall sets" reads netpolicy's `health.json` next to state.json (`XG_NET_HEALTH`; error while
  `nft -f` fails, with nft's message and since when); "Proxy event delivery" reads the proxy's `proxy-stats.json`
  (`XG_PROXY_STATS`, default `storage/logs/proxy/`, host `/var/log/xephyguard/proxy`; warning when events were lost or refused
  or the counters are older than 5 minutes). Both are read-only, counts only (S-63, `sidecar_health_and_proxy_counters_are_shown`). The other containers are checked only by `xephyguard-ccc doctor`.
- **Trigger:** `php artisan xephyguard:doctor [--json]`; `xephyguard-ccc doctor` (F113); shown on the
  Health page (F103) with the same rows (S-55).
- **Code:** `S/Console/Commands/DoctorCommand.php`, `S/Services/HealthChecks.php::run`.
- **In/out/side effects:** read-only checks; prints a list or JSON (`check`, `ok`, `level`, `detail`,
  `fix`); exit 1 when any row is `error`. A check that throws becomes an `error` row ("Check could not
  run") and the rest still run.
- **Status:** working (`HealthChecksTest`, `DoctorChecksTest`). Also checks: CA key mode 0600 (error; POSIX only, Windows ACLs
  later), queue worker (job waiting > 5 min), scheduler heartbeat (`xg-heartbeat` every minute, stale > 3 min),
  Reverb port, PAC on `http://<ccc_ip>/proxy.pac` (proxy_only only), TLS 1.3 handshake to `:8443` with the server
  cert checked against the lab CA (no client cert sent; run by hand against `openssl s_server`, not against nginx).
  Native install (`XG_NATIVE`): no lab DNS or gateway firewall rows, fix texts name the systemd services.
- **Test:** 1. `php artisan xephyguard:doctor`. 2. Stop the analysis service and run it again; it should report it.

### F5. Network state writer
- **What:** regenerates the JSON state the DNS, nftables and proxy containers read (groups, PC
  IPs, blocklists, inspect hosts, proxy mode; allowlist fields while an allowlist PC exists, F135).
- **Trigger:** `php artisan xephyguard:net:write`; automatically after saving settings, profiles,
  blocklists, allowlist templates, retiring a PC, setup.
- **Code:** `S/Console/Commands/NetWrite.php`, `S/Services/NetworkPolicyWriter.php` (`build`, `write`).
- **In/out/side effects:** writes `XG_NET_STATE` (default `storage/app/net/state.json`).
  `inspect_hosts` and `google.hide_selectors` come from `data/network/proxy.yaml` unless an admin saved a
  different list on `/settings` (`NetworkSeed`, S-53).
- **Status:** working (`blocklist_edit_hot_reloads_network_state`,
  `always_on_udm14_populates_udm14_clients_and_saving_profile_writes_net_state`).
- **Test:** 1. `php artisan xephyguard:net:write`. 2. `jq . storage/app/net/state.json | head`.

### F6. Enrollment key command
- **What:** shows or rotates the lab enrollment key from the shell.
- **Trigger:** `php artisan xephyguard:enroll-key [--rotate]`; `xephyguard-ccc enroll-key`.
- **Code:** `S/Console/Commands/EnrollKey.php`, `S/Models/Lab.php::enrollKey`.
- **In/out/side effects:** `--rotate` updates the lab's key (old key stops working).
- **Status:** working (`key_rotation_invalidates_old_key` covers rotation).
- **Test:** 1. Run it twice with `--rotate`. 2. An agent enrolling with the old key is rejected.

### F7. Signature publish command
- **What:** compiles, signs and activates the signature bundle from the DB (optionally importing
  new rules from `data/signatures` first).
- **Trigger:** `php artisan xephyguard:signatures:publish [--import]`.
- **Code:** `S/Console/Commands/PublishSignatures.php`, `S/Services/SignatureCompiler.php`.
- **In/out/side effects:** writes `signature_versions`; agents fetch it with their policy.
- **Status:** working (`signature_publish_and_rollback`, `publish_is_noop_when_nothing_changed`).
- **Test:** 1. Run it. 2. `/signatures` shows a new active version (or "no change").

### F8. Discovery service (UDP)
- **What:** lets agents find the CCC on the LAN without a configured host.
- **Trigger:** UDP broadcast to port `XG_DISCOVERY_PORT` (47474); Docker service `discovery`.
- **Code:** `ccc-deploy/services/discovery.py`; agent side `A/core/src/discovery*` (reply parsing).
- **In/out/side effects:** replies with CCC address and CA fingerprint; no writes. `ca.crt` is read in a `with`
  block (no file handle left open per reply); ruff clean, CI rules and ruff's defaults (ccc-deploy Step 9).
  Only a JSON object with `"probe":"XEPHYGUARD_DISCOVER"` gets a reply (`reply_for`); `[]`, numbers, strings,
  invalid JSON or UTF-8 are ignored, a missing or malformed `ca.crt` gives `"ca_fingerprint": ""`, and an error on
  one datagram (e.g. `sendto`) is logged and the loop goes on (ccc-deploy Step 22, I-CCC-12).
  Only sources in `XG_LAB_SUBNET` are answered (unset: every source, with a warning; invalid: the service stops at
  start); the socket is bound to `XG_LAN_IF` with `SO_BINDTODEVICE` where the kernel allows it unprivileged
  (Linux 5.7+, else a warning and the subnet filter alone); each source gets 5 replies, then one every 2 s
  (token bucket, at most 4096 sources remembered). The reply (~200 bytes) is still larger than the probe
  (37 bytes): that amplification is accepted, limited to the lab subnet and the rate (ccc-deploy Step 23, I-CCC-19).
- **Status:** partly working (agent reply parsing tested; the service's reply, fingerprint and loop are unit-tested in `proxy/tests/test_ccc_deploy_scripts.py`, never run on a lab LAN).
- **Test:** 1. Start `python3 ccc-deploy/services/discovery.py`. 2. From a lab PC, run the agent
  enroll without `--ccc` and check it finds the server.

### F9. Analysis scoring service (HTTP)
- **What:** separate Python service the CCC calls to score a session.
- **Trigger:** `python -m xg_analysis serve` (Docker service `analysis`, 127.0.0.1:8090;
  `XG_ANALYSIS_BIND`/`XG_ANALYSIS_PORT` change it); `GET /health`, `POST /score`.
- **Code:** `analysis/xg_analysis/service.py`, `pipeline.py`, `scoring.py`, `features.py`, `db.py`;
  CCC side `S/Services/AnalysisClient.php`.
- **In/out/side effects:** reads events from the DB (`XG_DB_URL`, required: the service stops at
  startup without it; `XG_ALLOW_SQLITE=1` uses `./xephyguard.sqlite` for local development); returns scores and reasons.
- **Status:** working (analysis tests; `ending_a_session_survives_an_unreachable_analysis_service`).
- **Test:** 1. `cd analysis && XG_DB_URL=... python -m xg_analysis serve`. 2. `curl localhost:8090/health`.

---

## 2. Staff accounts and access

### F10. Login and logout
- **What:** staff sign in with email and password; logout ends the session.
- **Trigger:** `GET /login` (+ `/login.html`), `POST /login`, `POST /logout`.
- **Code:** `S/Http/Controllers/Web/AuthController.php` (`show`, `login`, `logout`).
- **In/out/side effects:** Laravel session; sets `users.last_login_at`; audit entry.
- **Status:** working (`first_run_wizard_then_login`).
- **Test:** 1. Open `/login`. 2. Log in. 3. Wrong password shows an error.

### F11. Role-based access
- **What:** pages and actions are limited by role; admins can do everything.
- **Trigger:** every route in the `role:` groups; nav items hidden by role.
- **Code:** `S/Http/Middleware/RequireRole.php`, `User::hasRole`, `routes/web.php`.
- **Status:** working (`roles_are_enforced_server_side`).
- **Test:** 1. Log in as an assistant. 2. Open `/settings`: expect 403.

### F12. Staff accounts management
- **What:** admin lists, creates and edits staff accounts (name, email, role, active).
- **Trigger:** `GET /users` (+ `.html` aliases), `POST /users/{user?}`. Admin only.
- **Code:** `S/Http/Controllers/Web/AdminController.php` (`users`, `saveUser`).
- **In/out/side effects:** writes `users`; audit entry.
- **Status:** partly working (renders in `every_screen_renders_for_admin`; create/edit not tested).
- **Test:** 1. `/users` → add an assistant. 2. Log in as that user.

### F13. Dashboard live channel auth
- **What:** dashboard users subscribe to the lab's live channel; nobody but the agent may join a
  PC channel.
- **Trigger:** Reverb private channel `lab.{labId}`; `pc.{pcId}` always denied for users.
- **Code:** `server/routes/channels.php`.
- **Status:** working (`broadcast_auth_only_for_own_channel` covers the agent side). Since S-51 Reverb
  accepts a browser WebSocket only from the `APP_URL` host or a host in `REVERB_ALLOWED_ORIGINS`
  (`App\Support\ReverbOrigins`, `ReverbOriginTest`).
- **Test:** 1. Open the dashboard with dev tools. 2. The WebSocket subscribes to `private-lab.1`.
  3. Open it by a name that is not in `APP_URL`/`REVERB_ALLOWED_ORIGINS`: the socket closes with "Origin not allowed".

---

## 3. Enrollment and PC management

### F14. Agent enrollment request
- **What:** a lab PC asks to join the lab with the enrollment key and a CSR.
- **Trigger:** agent `xephyguard-agent enroll --key <key> [--ccc host] [--ca-fingerprint] [--trust-on-first-use] [--no-wait] [--timeout]`
  → `POST /api/agent/v1/enroll` (30/min), then polls `GET /api/agent/v1/enroll/{enrollment}` (120/min).
- **Code:** agent `A/apps/agent_main.cpp`, `A/core/src/enroll.cpp`; server
  `S/Http/Controllers/Agent/EnrollController.php`, `S/Services/EnrollmentService.php` (`register`, `poll`).
- **In/out/side effects:** writes `enrollments` (hostname, MACs, machine_uid, OS, CSR, IP);
  supersedes older pending requests for the same host. On approval the agent receives its cert,
  token and CA and stores them in its data dir.
  After enrollment the policy response can carry the web proxy's interception CA (`interception_ca`, named by
  `policy.interception_ca_sha256`; server S-75). The agent installs it only when the PEM's SHA-256 matches and it
  is a CA: Linux `/usr/local/share/ca-certificates/xephyguard-interception-ca.crt` + `update-ca-certificates` +
  `install-browser-ca.sh` (NSS), Windows the Local Machine Root store; it keeps a copy as
  `interception-ca.crt` next to `ca_file`, replaces it when the hash changes and removes it when the field goes
  away. The agent's own TLS keeps trusting only the lab CA (agent Step 41).
- **Status:** working (`approve_dont_configure_flow`, `enroll_api_rejects_malformed_machine_uid`).
- **Test:** 1. On a PC: `sudo xephyguard-agent enroll --key <key> --ccc <ip>`. 2. It appears on `/enroll`.

### F15. Approve or reject enrollments
- **What:** staff approve (optionally naming the PC) or reject pending PCs; "approve all".
- **Trigger:** `GET /enroll` (+ `.html`), `POST /enroll/{enrollment}/approve`,
  `POST /enroll/approve-all`, `POST /enroll/{enrollment}/reject`. Assistant and up.
- **Code:** `S/Http/Controllers/Web/EnrollmentController.php`, `EnrollmentService::approve/reject`.
- **In/out/side effects:** signs the client cert (F3); creates or re-uses a `pcs` row (matched by
  machine_uid / MAC / hostname); revokes old `agents` rows and creates a new one with a token.
- **Status:** working (`auto_approve_by_mac_and_reenrollment_keeps_the_pc`,
  `cloned_machines_with_same_hostname_and_mac_stay_separate_pcs`,
  `legacy_pc_is_adopted_once_only_when_hostname_and_mac_match_uniquely`).
- **Test:** 1. Enroll a PC (F14). 2. Approve on `/enroll`. 3. The agent finishes enrolling and the PC shows on the dashboard.

### F16. Auto-approve by MAC (REMOVED in S-16, 2026-11-18)
- **Now:** route, controller action and UI are gone; `labs.auto_approve*` columns are ignored. Replaced by
  one-time per-PC enrollment tokens (S-14). Test: `known_mac_never_auto_approves_and_reenrollment_keeps_the_pc`.
- **What:** admin turns on automatic approval and pastes a list of allowed MAC addresses; matching
  PCs are approved without a click.
- **Trigger:** `POST /enroll/auto-approve` (`auto_approve`, `macs`). Admin only.
- **Code:** `EnrollmentController::autoApprove`, `EnrollmentService`.
- **In/out/side effects:** writes `labs.auto_approve` and `labs.auto_approve_macs`; audit entry.
- **Status:** working (`auto_approve_by_mac_and_reenrollment_keeps_the_pc`). ⚠SEC with the key public
  (F99), a spoofed MAC gets a cert without a human.
- **Test:** 1. Turn it on. 2. Re-enroll a known PC: it is approved without clicking.
- **Planned:** removed (DECISIONS #28, docs/plan/server-implementation.md S-16). Approval comes only from a
  one-time per-PC token or a staff click.

### F17. Rotate enrollment key (web)
- **What:** admin replaces the enrollment key.
- **Trigger:** `POST /enroll/rotate-key`. Admin only.
- **Code:** `EnrollmentController::rotateKey`.
- **Status:** working (`key_rotation_invalidates_old_key`).
- **Test:** 1. Rotate. 2. Enrolling with the old key fails.

### F18. Rename a PC
- **Trigger:** `POST /pcs/{pc}/rename`. Assistant and up.
- **Code:** `EnrollmentController::rename`. Writes `pcs.name`; audit.
- **Status:** unclear (no test).
- **Test:** 1. Rename a PC from the inspector or `/enroll`. 2. The new name shows on the seat map.

### F19. Retire a PC
- **What:** removes a PC from the lab; its agent is refused afterwards.
- **Trigger:** `POST /pcs/{pc}/retire`. Admin only.
- **Code:** `EnrollmentController::retire`. Sets `pcs.retired_at`, revokes agents, rewrites net state; audit.
- **Status:** working (`revoked_and_retired_agents_are_refused`).
- **Test:** 1. Retire a PC. 2. Its agent's next request gets 403.

### F20. Agent authentication (mTLS + token)
- **What:** every agent API call must carry a valid client cert (checked by nginx, passed as
  headers) and the agent's bearer token.
- **Trigger:** middleware `agent` on `/api/agent/v1/policy|events|broadcasting/auth`.
- **Code:** `S/Http/Middleware/AuthenticateAgent.php`; nginx `ccc-deploy/nginx/xephyguard.conf` (:8443).
- **Status:** working (`mtls_and_token_are_both_required`). Always enforced; `XG_REQUIRE_MTLS` was removed (S-10).
- **Test:** 1. `curl -k https://<ccc>:8443/api/agent/v1/policy` without a cert: expect 4xx.

### F21. Agent channel auth (Reverb)
- **What:** an agent may subscribe only to its own `private-pc.<id>` command channel.
- **Trigger:** `POST /api/agent/v1/broadcasting/auth`.
- **Code:** `S/Http/Controllers/Agent/AgentController.php::broadcastAuth`.
- **Status:** working (`broadcast_auth_only_for_own_channel`). Since S-51 nginx sets
  `Origin: https://xg-agent.invalid` on the mTLS-only `:8443 /app/` path (agents send no `Origin`), and
  Reverb allows that marker; an agent reaching Reverb without nginx is refused.
- **Test:** covered by the test; by hand, request another PC's channel and expect 403.

### F22. Seat layout editor
- **What:** staff arrange PCs on the seat map and save the layout.
- **Trigger:** `POST /lab/layout` from the Live lab page. Assistant and up.
- **Code:** `DashboardController::saveLayout`; writes/deletes `seats`; audit.
- **Status:** unclear (no test).
- **Test:** 1. Drag a PC to another seat and save. 2. Reload: it stays there.

---

## 4. Live lab dashboard

### F23. Live lab seat map
- **What:** grid of seats with online/offline status, colour by open alerts and live score,
  updated live over Reverb. Right panel: alerts for all PCs + live timeline for all PCs
  (polls `GET /lab/feed` every 5 s; skips heartbeats, window titles, process stops).
  Needs attention items show the plain-language line and "Detected by" chip; clicking an item opens the alert details popup of
  the newest alert in the group (same as F24); buttons Open PC and Mark reviewed.
  Allowlist (F135 Step 9): the header shows "allowlist: <template names>" for a session whose profile picks templates
  and "N PCs on an allowlist by override"; a seat whose override differs from the session shows "allowlist: …" or
  "no allowlist"; the inspector head shows the PC's own allowlist (tiles carry `allowlist`, `allowlist_override`,
  also in `/lab/feed`; `AllowlistLabels::forSession`). A refusal sets the tile line to "Not on allowlist: <host>".
- **Trigger:** `GET /` (+ `/index.html`), `GET /lab/feed`. Assistant and up. Events `PcUpdated`, `AlertRaised`,
  `SessionChanged` on `lab.{id}`.
- **Code:** `S/Http/Controllers/Web/DashboardController.php::index`, `resources/views/dashboard/live.blade.php`,
  `resources/js/app.js`, `S/Events/*`.
- **Status:** working (`feed_returns_tiles_alerts_and_events_for_all_pcs`, `dashboard_includes_all_52_unacknowledged_alerts_including_retired_pcs`,
  `AllowlistVisibilityTest::test_lab_map_shows_the_allowlist_for_the_session_and_override_pcs`,
  `dashboard_reconciles_stale_live_score_when_no_open_alerts_exist`, `alerts_page_and_needs_attention_carry_category_and_details_popup`).
- **Test:** 1. Open `/` with one PC online. 2. Stop the agent: the seat goes offline within ~15 s.

### F24. PC inspector (13 tabs, popup)
- **What:** centered popup opened by clicking a seat; per-PC detail: overview (props + counts), processes, extensions/installed AI, network (adapters + ports), DNS log (gateway DNS & proxy log), USB devices (each its own tab),
  copy/paste, Traffic (AI traffic, plus All traffic: every proxy net_event this session grouped by host + result
  Allowed / Blocked / Not on allowlist (F135 category `allowlist`) / AI with request count and last/first seen, host names only; allowed hosts only exist while
  `privacy.log_urls` is on, otherwise a note or a "Site logging is off" empty state), Browser tabs (focused browser windows only, per `browsers` in web.yaml; one row
  per browser + title with last/first seen and count; "Active" = the PC's latest focus and the PC is online), events timeline, screen, alerts. Opening the popup on an online X11 PC starts Live
  (audited; the student sees the viewing indicator) so Overview and Screen show the live screen first; a PC without
  live capability gets one snapshot. Live runs on Overview and Screen, stops on other tabs or when the popup closes, and resumes on
  return to Overview or Screen.
  Programs tab: search box (name, title, rule) and click-to-sort on Program, CPU, Memory, Network (client-side);
  while open it holds a process lease (`POST /pcs/{pc}/process-lease`, agent snapshot every 2 s, DECISIONS #31)
  and re-reads `GET /pcs/{pc}` every 2 s, so the list updates like a task manager.
  Alerts tab: plain-language line per alert, "Detected by" column (Program, Browser / website, Code editor, Network,
  USB device, Files on disk, Container / VM, Open port, XephyGuard agent; from rule prefix + category) with filter pills,
  and a Details popup (`GET /alerts/{alert}`: what the PC reported, what the agent did, session, review history,
  rule id under "Technical details") with Mark reviewed.
- **Trigger:** `GET /pcs/{pc}` (JSON for the popup), `GET /alerts/{alert}` (alert details JSON). Assistant and up.
- **Code:** `DashboardController::pc` (also marks some data as seen).
- **Status:** working (`copy_from_chrome_and_paste_in_vscode_updates_dashboard`, `alert_details_json_returns_reported_context_and_review_history`,
  `every_screen_renders_for_admin`). ⚠PRIV shows window/tab titles and file names (F75, F79).
- **Test:** 1. Click a seat. 2. Open each tab and check it has data.

### F25. Health classification of PCs
- **What:** labels a silent PC as `AGENT_UNAVAILABLE` or `SUSPECTED_TAMPERING` by comparing with its
  neighbours.
- **Trigger:** used by the dashboard and machine-silent detection (F108).
- **Code:** `S/Services/AgentHealthClassifier.php::classify`.
- **Status:** working (11 unit tests pass; `assess()` returns the label with reasons; `detectSilent` stores both in the alert details).
- **Test:** 1. Stop the agent on one PC while others run. 2. After 3 missed heartbeats it is marked suspected tampering.

### F26. Synthetic desktop drawer (demo)
- **What:** fake student desktops shown in the UI when no real stream exists.
- **Trigger:** Live lab page; gated off in `4ac2d8e`.
- **Code:** `server/resources/js/app.js`; `server/resources/demo/data.js` (demo data), `PublicController::demoData`.
- **Status:** unclear (leftover demo code; `docs/HISTORY.md` batch 6). The dataset is no longer in `public/`; `GET /js/data.js` serves it only when `APP_ENV=local` (404 elsewhere).
- **Test:** 1. `curl -si localhost:8000/js/data.js | head -1`: 404 unless `APP_ENV=local`.

---

## 5. Sessions, profiles and timetable

### F27. Start, stop and switch a session
- **What:** staff start a lab session with a profile (Practice/Test/Exam), stop it, or switch the
  profile mid-session. All PCs get the new policy within seconds.
- **Trigger:** `GET /sessions` (+ `.html`), `POST /sessions`, `POST /sessions/{session}/stop`,
  `POST /sessions/{session}/profile`. Assistant and up.
- **Code:** `S/Http/Controllers/Web/SessionController.php`, `S/Services/SessionManager.php`
  (`start`, `stop`, `switchProfile`), `PolicyService`.
- **In/out/side effects:** writes `lab_sessions`, `session_pcs`; sends `policy_updated` to PCs;
  writes net state; stopping queues scoring (F48).
- **Allowlist (F135 Step 9):** the running session shows "allowlist: <template names>" when its profile picks
  templates, "N PCs on an allowlist by override", and per override row "allowlist: …" or "no allowlist (override)".
  In proxy_only it says such PCs are always on network lock `strict` and the lock control (and the start dialog) says
  it does not loosen them; setting `off` / `observe` reports "PCs on an allowlist stay on strict." Past sessions show
  no allowlist (a profile's picks may have changed since).
- **Status:** working (`test_session_blocks_and_ending_relaxes`, `practice_block_profile_uses_block_ai_group`,
  `AllowlistVisibilityTest`).
- **Test:** 1. Start "Test: AI blocked". 2. On a lab PC `chatgpt.com` is blocked. 3. Stop: it loads again.

### F28. Per-PC profile override
- **What:** instructor gives one PC a different profile inside a session, with a reason.
- **Trigger:** `POST /sessions/{session}/pcs/{pc}/override`. Instructor and up.
- **Code:** `SessionController::override`, `SessionManager::setOverride`.
- **Status:** unclear (no test).
- **Test:** 1. In a Test session, override one PC to Practice. 2. AI works on that PC only.

### F29. Profiles
- **What:** list of profiles; admin creates, edits and deletes them (mode, collectors, intervals,
  actions, title capture, proxy options, notice text). Test and Practice profiles can pick allowlist templates
  (`network.allowlist.templates`, F135; written to the network state document and enforced by the CCC; agents get
  only the resulting `network_lock: strict` in proxy_only mode, not the slugs).
- **Trigger:** `GET /profiles` (+ `.html`, instructor and up); `POST /profiles/{profile?}`,
  `DELETE /profiles/{profile}` (admin).
- **Code:** `S/Http/Controllers/Web/ProfileController.php`, `S/Models/Profile.php`, `PolicyService`.
- **In/out/side effects:** writes `profiles`; rewrites net state; audit (`profile.save` carries
  `allowlist_templates`).
- **Status:** partly working (saving tested by the udm14 test and `ProfileAllowlistTest`; 5 built-ins exist; the
  `google_udm14` default flipped to off, `docs/HISTORY.md` batch 5).
- **Test:** 1. Edit a profile's scan interval. 2. A PC in that profile gets the new interval (agent log).

### F30. Built-in profiles
- **What:** Always-on (no session), Practice: AI allowed + logged, Practice: AI blocked,
  Test: AI blocked, Exam: strict.
- **Code:** `S/Services/Bootstrap.php:15-27`.
- **Status:** working; matches ETHICS.md since S-21: Always-on has window/clipboard/keys/files off and
  titles off; Practice has files off and titles `app_only`; Test `app_only`, Exam `full` (capped by the
  Test title setting). Bootstrap clamps existing built-in rows to this (only switches off). No built-in profile
  picks an allowlist template; Bootstrap never adds or removes one (F135). Tests: `BootstrapProfilesTest`,
  `ProfileAllowlistTest`.
- **Test:** 1. `/profiles`: 5 profiles. 2. Open Always-on and check which collectors are on.

### F31. Timetable
- **What:** sessions start and stop on a weekly schedule.
- **Trigger:** page `GET /timetable` (+ `.html`, own sidebar entry, Alt+4; Profiles is Alt+0); `POST /timetable`, `POST /timetable/{entry}/toggle`, `DELETE /timetable/{entry}`
  (instructor and up); cron F107.
- **Code:** `ProfileController` (`saveEntry`, `toggleEntry`, `deleteEntry`), `SessionManager::timetableTick`.
- **In/out/side effects:** writes `timetable_entries`; starts/stops `lab_sessions`.
- **Status:** working (`timetable_starts_and_stops_sessions`).
- **Test:** 1. Add an entry starting in 2 minutes. 2. Keep the scheduler running. 3. A session starts on time.

### F32. Policy delivery to agents
- **What:** each agent fetches its effective policy (profile + session + overrides + signatures
  version + PAC URL + screen config).
- **Trigger:** `GET /api/agent/v1/policy` (agent); also pushed by `policy_updated`.
- **Code:** `AgentController::policy`, `S/Services/PolicyService.php` (`forPc`, `effective`, `response`).
- **Status:** working (`policy_includes_browser_ai_overview_suppression`,
  `policy_builder_screen_config_handles_direct_port_and_tls_reverse_proxy`).
- **Test:** 1. Change the session profile. 2. The agent logs "policy applied" within seconds.

### F33. Student notice in policy
- **What:** the notice text (from settings/profile) is sent to PCs and shown to students. An allowlist PC in a
  session (F135) gets a generated sentence on top: the template names it may reach and that each refused website
  name is recorded, also for background traffic (`NoticeText::allowlistSentence`); renaming a template re-resolves
  the cached policies (`AllowlistTemplate` invalidates them).
- **Code:** `PolicyService` (`notice_text`), helper (F94).
- **Status:** partly working. ⚠PRIV the notice was cut down and now says screens are never
  recorded, which HEAD contradicts (`docs/HISTORY.md` batch 5).
- **Test:** 1. Change `notice_text` in Settings. 2. Log in on a lab PC: the new notice shows.

---

## 6. Commands to PCs

All commands go through `S/Services/CommandBus.php::send`, are stored in `commands`, broadcast
on `private-pc.<id>` (`S/Events/AgentCommand.php`) and acknowledged in the next event batch
(`command_result`). Agent side: `A/core/src/agent.cpp:1406` (`handle_command`).

### F34. Send a message to students
- **Trigger:** `POST /sessions/message` (`text`, optional `pc_ids`, `urgent`). Assistant and up.
- **Code:** `SessionController::message`; agent `message` → helper `notify`.
- **Side effects:** command row; audit; tray notification plus a modal dialog on Windows.
- **Status:** working (`commands_are_executed_and_acknowledged`, agent test).
- **Test:** 1. Send "hello" to one PC. 2. The student sees it.

### F35. Kill a process
- **Trigger:** `POST /pcs/{pc}/kill` (`exe` name or `pid`). Assistant and up.
- **Code:** `SessionController::kill`; agent `kill` (exempt list: system processes).
- **Status:** working (`agent kills when the policy opts in, but never exempt processes`).
- **Test:** 1. Open a text editor on a PC. 2. Kill it from the Processes tab.

### F36. Isolate a PC from the Internet
- **What:** cuts Internet access on one PC (LAN and CCC stay reachable) and closes AI apps.
- **Trigger:** `POST /pcs/{pc}/isolate`. Assistant and up.
- **Code:** `SessionController::isolate`, `SessionManager::isolate`; agent `isolate_notice` +
  policy `isolate`; Linux `A/platform/linux/network_isolator.cpp` (nft via `popen`), Windows
  `A/platform/windows/isolator_win.cpp`.
- **Status:** working on Linux (`isolate cuts the Internet (LAN + CCC kept)…`); Windows unclear.
- **Test:** 1. Isolate a PC. 2. On it, `curl https://example.com` fails and the CCC page still loads.

### F37. Rescan
- **What:** asks a PC to rescan processes, extensions/installed, artifacts, network/ports/browser,
  or devices now.
- **Trigger:** `POST /pcs/{pc}/rescan` (`what`, `kind`). Assistant and up.
- **Code:** `SessionController::rescan`; agent `rescan`.
- **Status:** working (`rescan_endpoint_dispatches_specific_target_for_what_and_kind`).
- **Test:** 1. Click Rescan on the Installed tab. 2. The tab refreshes within ~15 s.

### F38. Ping and flush
- **What:** makes the agent send its queued events now.
- **Trigger:** internal command types `ping`, `flush`.
- **Status:** working (agent command test).
- **Test:** covered by tests; not exposed as a button.

---

## 7. Alerts and review

### F39. Alert creation from events
- **What:** rule hits, tamper events, paste over a size threshold, network events and machine
  silence become alerts, deduplicated (same PC, session, rule and title within 30 min). A reviewed
  high/critical alert no longer suppresses a repeat: the next hit raises a new alert. Medium/low stay
  suppressed for the window.
- **Trigger:** agent `POST /api/agent/v1/events` (batches); proxy `POST /api/internal/net-events`.
- **Code:** `S/Services/EventIngestor.php::ingest`, `refreshLiveScore`; `S/Models/Alert.php`.
- **In/out/side effects:** writes `events`, `alerts`, `key_stats`, `paste_events`, `net_events`;
  updates `pcs` live score; broadcasts `AlertRaised`/`PcUpdated`; deletes older scan snapshots.
  Each event and its alert go to the session running at the event's time (agent clock corrected; for agent events
  only a session with the PC on its roster), not the one active on arrival, so a batch sent after a later session started
  stays in its own session (S-61 net events, S-67 agent events); the live score uses the session active now.
  A `rule_hit` with an `isolate` action that belongs to a session that has ended is filed (event, alert) but does
  not isolate the PC now (S-70); a hit in the running session, or outside any session, isolates as before.
- **Status:** working (`batch_ingest_alerts_dedup_and_ack`,
  `test_mode_extension_and_local_model_rule_hits_create_alerts`).
- **Test:** 1. Start a Test session. 2. Open an AI app on a PC. 3. An alert appears on `/alerts`.

### F40. Alerts list and filters
- **What:** severity, session and unreviewed filters, search, group repeats; each row has the plain-language line and
  "Detected by" chip, with "Detected by" filter pills (client-side, current page) and the alert details popup
  (`GET /alerts/{alert}`, same as F24) from the expanded row or any grouped item.
- **Trigger:** `GET /alerts` (+ `.html`). Assistant and up.
- **Code:** `S/Http/Controllers/Web/AlertController.php::index`.
- **Status:** working (`alerts_open_filter_and_json_acknowledge_handle_retired_pcs`,
  `alerts_page_and_needs_attention_carry_category_and_details_popup`).
- **Test:** 1. Open `/alerts`. 2. Filter "open": only unacknowledged alerts.

### F41. Acknowledge alerts (single and batch)
- **What:** staff mark alerts reviewed, with a comment; the seat turns green again. On `/alerts`, checkboxes
  select unreviewed rows (a grouped row selects all its items; "Select all shown"; a filter change clears the
  selection) and "Mark N as reviewed" sends them in one batch with an optional note.
- **Trigger:** `POST /alerts/{alert}/ack`, `POST /alerts/ack-batch` (up to 500 IDs).
- **Code:** `AlertController::acknowledge`, `acknowledgeBatch`.
- **Status:** working (`acknowledging_all_alerts_turns_seat_green_and_resets_live_score`).
  ⚠SEC batch has no lab scoping and re-stamps already acknowledged alerts.
- **Test:** 1. Acknowledge all alerts for one PC. 2. Its seat turns green.

### F42. Live score per PC
- **What:** a running risk indicator on each seat from open alerts.
- **Code:** `EventIngestor::refreshLiveScore`, `reconcileLiveScores`.
- **Status:** working (`dashboard_reconciles_stale_live_score_when_no_open_alerts_exist`).
- **Test:** see F41.

---

## 8. Screen viewing and evidence

### F43. Live screen view of a PC ⚠PRIV ⚠SEC
- **What:** instructors and admins (not assistants) watch a PC's screen live (single view, screen wall, seat-to-seat switching).
- **Trigger:** dashboard → `POST /api/screen/pc/{pc}/token` or `POST /api/screen/{student}/token`
  → browser opens `ws(s)://<ccc>:8082/view` (or `/screen-gw/view` via nginx) and sends the token as its first message.
- **Code:** server `S/Http/Controllers/Api/ViewTokenController.php`; gateway
  `xephyguard-screen/gateway/viewer_handler.go`, `auth.go`; viewer `xephyguard-screen/viewer/`;
  agent side `A/apps/screen_streamer.cpp` (inside the helper), `xephyguard-screen/capture/`.
- **In/out/side effects:** writes `screen_view_audits`; 30 s JWT leases; gateway keeps the last
  keyframe in RAM.
- **Status:** partly working (`owning_instructor_gets_valid_jwt_and_audit`, `lease_renewal_and_stream_stop`,
  `issue_token_directly_for_pc_without_session`). Problems: plaintext `ws://` by default, privacy mask is wired in the agent but the server sends no mask rules yet, conflicts
  with ETHICS.md (`docs/HISTORY.md`).
- **Test:** 1. Start the gateway and a helper on a PC. 2. Click the seat's Screen tab. 3. The desktop shows.

### F44. Screen view lease renew and stop
- **Trigger:** `POST /api/screen/{audit}/renew`, `POST /api/screen/{audit}/stop`.
- **Code:** `ViewTokenController::renewToken`, `stopView`; writes `screen_view_audits`.
- **Status:** working (`lease_renewal_and_stream_stop`).
- **Test:** 1. Keep a view open more than 30 s: it keeps playing. 2. Close it: the audit row gets an end time.

### F45. Screen gateway (relay)
- **What:** Go WebSocket relay between agent streams and browser viewers.
- **Trigger:** `xephyguard-screen/gateway` binary (`-addr`, `-secret`, `-issuer`, `-audience`,
  `-trusted-proxy`, `-server-url`, `-allowed-origins`, `-dev-insecure`; env `SCREEN_GATEWAY_INTERNAL_TOKEN` required outside
  dev); endpoints `/agent`, `/view`, `/health` (also under `/screen-gw/`), loopback `POST /internal/revoke`.
- **Code:** `xephyguard-screen/gateway/main.go`, `stream.go`, `agent_handler.go`, `viewer_handler.go`, `auth.go`.
- **Status:** partly working (Go vet and `go test -race` pass locally, not in CI yet; no binary in git,
  build it from source). Browser Origin checked (request host or `-allowed-origins`); agents authenticate only by the nginx-verified mTLS cert
  and stream only as the PC that cert belongs to (looked up on the server).
- **Test:** 1. `cd xephyguard-screen/gateway && SCREEN_GATEWAY_INTERNAL_TOKEN=x go run . -secret x`. 2. `curl localhost:8082/health`.

### F46. Screenshot evidence ⚠PRIV
- **What:** staff save a still image of a PC's screen as evidence with a note.
- **Trigger:** `POST /pcs/{pc}/evidence` (png/webp/jpeg ≤ 8 MB, monitor, note);
  `GET /evidence/{capture}`. Instructor and up, only with `screen_view_id` of the caller's own open
  screen view of that PC; every `show` is audited (`evidence.view`) (S-12).
- **Code:** `S/Http/Controllers/Web/EvidenceController.php` (`store`, `show`).
- **In/out/side effects:** encrypted file at `storage/app/evidence/pc_<id>/<uuid>.bin` (S-13; `APP_KEY`); `evidence_captures`
  row; audit. Purged with raw data (F109).
- **Status:** working (`instructor_can_upload_view_and_report_screen_evidence`,
  `invalid_file_is_rejected_and_retention_purges_expired_evidence`). Conflicts with ETHICS.md;
  any staff can upload any image (not tied to the stream).
- **Test:** 1. Open a PC's screen. 2. Click "Save evidence". 3. It shows in the session report.
- **Planned:** kept (owner, 2026-11-17). Instructor and up only, accepted only during an audited screen view,
  every `show` audited (S-12); stored as sha256 + `Crypt`-encrypted blob (S-13) with a short retention (S-37).

### F47. Standalone screen agent (xgagent)
- **What:** retired (DECISIONS #25). It was a separate screen-only agent from the WP0–WP6 work.
- **Code:** program and CMake target removed (docs/plan/screen.md Step 43). `xephyguard-screen/capture/`
  and `core/` stay as the shared capture/encode library used by the helper-embedded streamer (F95, F43)
  and `xgbench`.
- **Status:** retired. Screen streaming is only through the helper-embedded streamer (F43).
- **Test:** none; nothing to test.

### F123. Auto evidence snapshot on alert ⚠PRIV ⚠SEC
- **What:** when an alert is raised the CCC keeps evidence at once: a context snapshot (always) and, if the policy
  turns it on, one screenshot taken by the PC itself (DECISIONS #32, docs/plan/evidence.md).
- **Trigger:** any `Alert` created (EventIngestor, NetEventsController, SessionManager). Screenshot only with policy
  `evidence.auto_screenshot` (default off) and severity ≥ `evidence.min_severity` (default `high`), at most 1 per PC per 30 s.
- **Code:** context: `S/Observers/AlertSnapshotRecorder.php` (`#[ObservedBy]` on `Alert`), `S/Models/AlertSnapshot.php`;
  request: `S/Observers/AutoScreenshotRequester.php`, `PrivacySettings::autoScreenshot`; upload:
  `S/Http/Controllers/Agent/EvidenceUploadController.php`; admin toggle: `AdminController::saveAutoScreenshot`, `admin/settings.blade.php`; agent: `agent/core/src/agent.cpp` (command, nonce, upload),
  `ScreenStreamer::evidence_shot` in `agent/apps/screen_streamer.cpp` (helper capture); UI: `AlertController::show/snapshot`,
  `alerts/_details-modal.blade.php`. Fast path (step 8): an agent `rule_hit` with the `alert` action at/above
  `screen.evidence_min_severity` asks the helper itself and sends `evidence_nonce`; the CCC records it as a `local`
  command (same guards, nothing pushed) and the uplink uploads after that event's ack (`Agent::request_evidence`,
  `Uplink::send_evidence`; agent tests run, uplink ordering not run against a real CCC).
- **In/out/side effects:** `alert_snapshots` row (copies of data the CCC already holds + sha256); screenshot as an
  `evidence_captures` row with `alert_id`, `source = auto`, stored like F46; audit on save and every view.
- **Status:** context snapshot working (`AlertSnapshotTest`: latest process list, events and net of the last 120 s, sha256
  tamper check; purged with raw data). Screenshot request working server side (`AutoScreenshotRequestTest`: settings
  `evidence.auto_screenshot` / `evidence.min_severity`, `evidence_snapshot` command with a single-use nonce after commit,
  policy `screen.auto_evidence`, notice sentence). Admin toggle working (`AdminEvidenceSettingsTest`: Settings → Privacy, switch + minimum severity low–critical, admin only, each change audited as `evidence.settings.change` with from/to; UI JS not run in a browser). Upload `POST /api/agent/v1/evidence` working (`AutoEvidenceUploadTest`: nonce
  single use, other PC / expired / non-JPEG refused, masked reply audited, encrypted at rest). Agent side built and unit-tested with fake capture (command, single reply, upload; helper: mask
  check before and after the capture, ≤ 1920 px, JPEG ≤ 4 MiB); never run end to end on a real X11 desktop; Windows
  syntax-checked in CI only. Alert detail UI working server side (`AlertEvidenceViewTest`): context opens on request
  (`GET /alerts/{id}/snapshot`, audited `alert.snapshot.view`, hash check shown); screenshot status requested / masked /
  captured, image link instructor+ only, opened on click via audited `evidence.view`; UI JS not run in a browser.
- **Test:** 1. Turn on `evidence.auto_screenshot`. 2. Trigger a high alert on a PC. 3. The alert shows context and a screenshot.

---

## 9. Scoring, reports and research

### F48. Session scoring (v1 rules + v2 Isolation Forest)
- **What:** after a session, each student gets an explainable score with ranked reasons (v1) and an
  anomaly score (v2) as flags for human review. Exempt students get no v2 score and are left out of
  the v2 cohort. Students are matched by OS login. A login that matches several roster students or
  none is still scored, not linked to a student; a login used on several PCs is linked but flagged. Each
  case adds a not-observable line (behaviour ignored if any match is exempt).
- **Trigger:** session stop → job `ScoreSession`; `POST /reports/{session}/rescore`; CLI
  `python -m xg_analysis score`.
- **Code:** `S/Jobs/ScoreSession.php`, `S/Services/AnalysisClient.php`, `analysis/xg_analysis/scoring.py`, `features.py`;
  IDE/terminal apps and AI alert categories in `data/analysis/scoring.yaml`.
- **In/out/side effects:** HTTP call to the analysis service; writes `scores`, `reports`.
- **Status:** working (`v1_scores_are_explained_and_ranked`, `v2_isolation_forest_alongside_v1`,
  `personal_baseline_z_scores`, `exempt_student_behavior_signals_ignored`, `v2_leaves_exempt_students_out`,
  `duplicate_login_is_scored_unlinked_with_a_reason`).
- **Test:** 1. Run a short Test session with some AI use. 2. Stop it. 3. `/reports` shows scores with reasons.

### F49. Session reports list and detail (HTML)
- **Trigger:** `GET /reports` (+ `.html`), `GET /reports/{session}`, `GET /report-session-{num}.html`.
  Instructor and up.
- **Code:** `S/Http/Controllers/Web/ReportController.php` (`index`, `show`, `showByNumber`).
- **Status:** working (`report_show_and_pdf_render_when_blocked_net_events_exist`, `ReportRenderTest`).
  Score and reasons come from `ReportModel::scoreRows`, as stored (no inversion, no default points),
  with signal IDs and a not-observable column. Review comments are still not shown.
  Blocked connections lists blocklist hits; hosts refused only by an allowlist (F135, category `allowlist`) have their
  own table "Not on the allowlist" with a note that they include background traffic and never count in a score
  (`ReportModel` `blocked` / `refused`; the summary's `blocked_attempts` excludes them, `allowlist_refusals` counts
  them; analysis `blocked_attempts` excludes them too).
- **Test:** 1. Open a report. 2. A student's score, reasons and not-observable text match the PDF and CSV (F51).

### F50. Student report
- **Trigger:** `GET /reports/{session}/students/{student}`.
- **Code:** `ReportController::student`.
- **Status:** unclear (no dedicated test).
- **Test:** 1. Click a student in a report. 2. The timeline and reasons show.

### F51. PDF and CSV export
- **Trigger:** `GET /reports/{session}/pdf`, `GET /reports/{session}/csv`.
- **Code:** `ReportController::pdf` (dompdf, `resources/views/reports/pdf.blade.php`), `csv`; audit.
- **Status:** working (PDF rendered in the report test; CSV in `ReportRenderTest` and F051 test). PDF and CSV
  list every reason with points and signal, plus a not-observable column (CSV column `top_reasons` now holds all reasons).
- **Test:** 1. Download both. 2. The PDF opens; the CSV has one row per student.

### F52. Research export
- **What:** pseudonymised export of consenting students only.
- **Trigger:** `GET /research/export` (instructor and up). The analysis CLI `python -m xg_analysis export` was removed (analysis Step 13, DECISIONS #30); for Parquet, convert the CSV (`pandas.read_csv(f).to_parquet(...)`).
- **Code:** `ReportController::research` → `App\Services\ResearchExport` (consent filtered in SQL, streamed with `lazyById`); audit.
- **Status:** working. Always the pseudonym, never the student number; the F57 switch does not apply (S-41, `ResearchExportTest`). CSV only.
- **Test:** 1. Give one student consent (F55). 2. Export: only that student, pseudonymised.

### F53. Rescore
- **Trigger:** `POST /reports/{session}/rescore`.
- **Code:** `ReportController::rescore` → `ScoreSession` job; audit.
- **Status:** unclear (no test).
- **Test:** 1. Click Rescore. 2. The report's "scored at" time updates.

---

## 10. Roster and consent

### F54. Roster import
- **What:** import students from CSV (`student_id`, `name`, `login`, with or without header).
- **Trigger:** `GET /roster` (+ `.html`), `POST /roster/import` (≤ 2 MB). Instructor and up.
- **Code:** `S/Http/Controllers/Web/RosterController.php::import` → `App\Services\RosterImport::parse`; writes `students`; audit (row and skipped counts).
- **Status:** working (`RosterImportTest`, F054 test). Header columns found by name (any order, extra columns allowed); a header missing `student_id`/`id`, `name` or `login` is rejected; short rows, missing id or login, and values over 255 chars are skipped and listed by line in the status message (S-42).
- **Test:** 1. Upload a 3-row CSV. 2. `/roster` lists 3 students.

### F55. Research consent per student
- **Trigger:** `POST /roster/{student}/consent`.
- **Code:** `RosterController::consent`; writes `consents`; audit.
- **Status:** working through F52's test; the button itself is not tested.
- **Test:** 1. Toggle consent. 2. Check the research export (F52).

### F56. Exempt a student
- **What:** marks a student as exempt (e.g. accommodations) so behaviour signals are ignored.
- **Trigger:** `POST /roster/{student}/exempt`.
- **Code:** `RosterController::exempt`; scoring honours it (v1 drops behaviour reasons; no v2 score).
- **Status:** working (`exempt_student_behavior_signals_ignored`, `v2_leaves_exempt_students_out`).
- **Test:** 1. Exempt a student. 2. Rescore: their behaviour reasons disappear.

### F57. Pseudonymise roster
- **Trigger:** `POST /roster/pseudonymize`. Admin only.
- **Code:** `RosterController::pseudonymize`; writes a setting; audit.
- **Status:** since S-41 the setting only shows or hides the roster's pseudonym column ("Show pseudonyms"); it no longer affects the research export (always pseudonymised, F52). Session reports do not read it. Admin-only check tested in F052.
- **Test:** 1. Turn it off. 2. The roster shows "Not used" in the pseudonym column; the research export still shows pseudonyms.

---

## 11. Signatures and blocklists

### F58. Signature and blocklist pages
- **Trigger:** `GET /signatures` (+ `.html`). Admin only.
- **Code:** `S/Http/Controllers/Web/SignatureController.php::index`.
- **Status:** working (renders for admin).
- **Test:** 1. Open `/signatures`. 2. Blocklist groups, rules and versions show.

### F59. Edit blocklist entries
- **What:** add, import, toggle or delete domains (and host/path rules) in groups (AI chat, IDE
  backends, marketplaces, DoH/DoT, VPN/proxy).
- **Trigger:** `POST /blocklist`, `POST /blocklist/import`, `POST /blocklist/{entry}/toggle`,
  `DELETE /blocklist/{entry}`.
- **Code:** `SignatureController`, `S/Services/BlocklistService.php`; writes `blocklist_entries`;
  rewrites net state; audit.
- **Status:** working (`blocklist_edit_hot_reloads_network_state`).
- **Test:** 1. Add `example.org` to AI chat. 2. In a Test session the PC can't resolve it.

### F60. Edit detection rules
- **What:** save or toggle process/extension/port/artifact/adapter/device rules.
- **Trigger:** `POST /rules`, `POST /rules/{rule}/toggle`.
- **Code:** `SignatureController::saveRule`, `toggleRule`; writes `rules`; audit. `saveRule` sets
  `edited`, so a later bootstrap seed import keeps the edit (S-49).
- **Status:** saving tested (`SignatureSeedImportTest`); toggle has no test.
- **Test:** 1. Disable a rule. 2. After publish (F61/F110) the agent stops flagging it.

### F61. Publish and roll back signature bundles
- **What:** compile and sign the bundle; activate an older version to roll back.
- **Trigger:** `POST /signatures/publish`, `POST /signatures/{version}/activate`; auto-publish F110.
- **Code:** `SignatureController::publish`, `activate`; `SignatureCompiler::publish`, `assertPublishable`.
- **Status:** working (`signature_publish_and_rollback`,
  `publish_refuses_bundle_without_domains_and_keeps_active_version`). Publish signs first, then switches the
  active version in one locked transaction; a signing error keeps the current version. Rollback goes through
  `SignatureCompiler::activate` and refuses a version whose signature does not verify (S-48).
- **Test:** 1. Publish. 2. Activate the previous version. 3. Agents report the older version in heartbeat.

### F62. Agent bundle verification
- **What:** the agent checks the bundle signature against the lab CA and refuses one without
  domains, keeping the last good bundle.
- **Code:** `A/core/src/` (signature verification, `crypto`), `rules`.
- **Status:** working (`signature bundle verification with a CA certificate`,
  `agent refuses a bundle without domains and keeps the last-known-good one`).
- **Test:** covered by tests.

### F63. Compile signatures offline
- **What:** validates `data/signatures/*.yaml` and writes a `signatures.json` (used for the Windows
  installer seed).
- **Trigger:** `python3 scripts/compile_signatures.py [--out file]`.
- **Status:** working (run today: 72 rules).
- **Test:** 1. Run it with `--out /tmp/s.json`. 2. It prints the rule count.

### F135. Allowlist templates (partly working)
- **What:** a second network mode: in a session whose profile picks allowlist templates, the PC reaches only the CCC
  and the templates' domains (and their subdomains); everything else is refused; the blocklist still wins. Templates are
  named domain sets, seeded from `data/allowlists/*.yaml` (exam-lms-only, cpp-reference, python-docs, java-docs,
  web-dev-mdn). Plan and state-document contract: `docs/plan/allowlist.md`; DECISIONS #40 (approved 2026-12-01).
- **Trigger (Step 2):** admin pages `GET /allowlists` (list, create), `GET /allowlists/{slug}` (rename, add, import,
  toggle, remove); `POST /allowlists`, `POST /allowlists/{slug}`, `POST /allowlists/{slug}/entries`,
  `POST /allowlists/{slug}/import`, `POST /allowlist-entries/{id}/toggle`, `DELETE /allowlist-entries/{id}`.
  Menu Plan → Allowlists, rail, command palette. Every change writes an audit row (`allowlist.create`, `.update`,
  `.add`, `.import`, `.toggle`, `.delete`) in the same transaction and marks the template `edited`.
  At most 1000 domains per template.
- **Trigger (Step 3):** Profiles page, "Allowlist" group (Test and Practice profiles): tick templates, saved with
  `POST /profiles/{profile?}` as `network.allowlist.templates` (sorted, de-duplicated; none ticked = field absent =
  no allowlist). Unknown slugs and ticks on an Always-on profile are refused. `DELETE /allowlists/{slug}` (admin,
  audit `allowlist.template_delete` with the domains) deletes a staff-made template; refused for built-in templates
  and while a profile picks it (the refusal names the profiles; the template page shows "Used by").
- **State document (Step 4):** `NetworkPolicyWriter` puts every PC of a running Test / Practice session whose
  effective profile (also a per-PC override) picks a template into `groups.allowlist` (never also in test, block_ai or
  exempt; isolated and exempt PCs stay there), with `allowlists {"p<profile id>": [domains]}` (union of the enabled
  entries, normalized, sorted, de-duplicated), `allowlist_clients {"p<profile id>": [ips]}` and
  `group_categories.allowlist` (the block categories of those profiles; `always_block` applies to every group). A
  profile whose templates are gone or have no enabled entry gets `[]` (CCC only). The new keys are written only while
  an allowlist PC exists. Every template change (create, rename, add, import, toggle, remove, template delete) and
  every profile save rewrites the state.
- **Proxy (Step 5):** `xg_netpolicy.state` reads the fields: precedence exempt, isolated, allowlist, test, block_ai;
  `State.allowlist_for(ip)` gives the allowed domains (empty = CCC only); anything missing or broken for an allowlist
  PC fails closed to CCC only (warning in `skipped`), bad entries inside a list are skipped; a document without the
  fields reads as before.
- **DNS (Step 6):** Unbound gives each distinct allowed set its own view `xg_allow_<12 hex of SHA-256 of the set>`
  (never the opaque key): `"."` REFUSED, each allowed domain and its subdomains resolved normally, NXDOMAIN for DoH
  (`always_block`) and for blocked domains inside or above an allowed one (the blocklist wins: `google.com` allowed,
  `gemini.google.com` NXDOMAIN; an allowed name under a blocked domain stays blocked). A PC with an empty or broken
  set gets the refuse-everything view. The CCC needs no name: lab PCs reach it by `ccc_ip` (dashboard, LMS, PAC,
  agent). A lab without an allowlist PC keeps a byte-identical Unbound file.
- **Proxy (Step 7):** an allowlist PC reaches through the proxy only the hosts on its set (subdomains match) and
  the CCC's own addresses. Checked without decryption on the TLS SNI (none = refused), the plain-HTTP Host, the
  Host of an inspected request and the CONNECT authority (proxy_only, 403); an IP literal is refused unless it is
  the CCC. The blocklist is checked first (its refusals keep their category and `blocked` event); a host off the
  list is refused before any inspection; an allowed host gets exactly a Test PC's inspection, path rules and udm14.
  The upstream is always the checked name, resolved by the CCC (the SNI, else the CONNECT authority or the request's
  Host), never the address the client chose, so an allowed SNI sent to another server (hosts file, `--resolve`)
  reaches the allowed host or nothing; a non-TLS connection to a bare IP is refused. A live connection the new
  policy refuses is closed. Other PCs decide exactly as before.
- **Visibility and logging (Step 9, owner 2026-12-01 option (c)):** a host refused by the allowlist ships a `blocked`
  event with `category: allowlist`, the host (SNI, Host or CONNECT authority) and the layer (`sni` / `http` /
  `connect`), never a path or query, only for a PC in a session (`PolicyCache.records_refused`), at most once per
  (PC, host) per 5 min and 30 per PC per minute (`EventShipper.should_emit_refused`; the rest is counted in
  `proxy-stats.json` `deduped_allowlist` / `capped_allowlist`, shown by the health check). Blocklist hits keep their
  category and event. The CCC stores them like other blocked events (no alert; tile line "Not on allowlist: host"),
  the PC inspector lists them as "Not on allowlist", the session report in its own table, and they never count in
  a score. Sessions page and lab map show "allowlist: <template names>" (F27, F23), in proxy_only with the
  `strict` note; the agent notice names the templates and the logging (F33); `/notice` lists the domains (F98).
- **Egress (Step 8):** gateway: allowlist PCs are in their own nft set `allowlist_clients` (not `test_clients`)
  with Test's egress: DNS DNAT to the CCC, TCP 80/443 to the proxy, nothing forwarded (QUIC, DoT, other ports and
  IP literals on other ports go nowhere; an IP literal on 80/443 is refused by the proxy). Their flows are flushed
  from conntrack when they join and when a PC moves between test / isolated / allowlist. A table installed before
  Step 8 has no such set: netpolicy reads the live table and keeps them in `test_clients` (same rules, log warning)
  until `xephyguard-ccc update` reloads the ruleset (`doctor` reports it). A lab without an allowlist PC gets a
  byte-identical `sets.nft`. proxy_only: the agent policy carries `network_lock: strict` for an allowlist PC in a
  session, whatever the session chose (public destinations except the CCC dropped on the PC, LAN stays reachable),
  and the PAC has no `DIRECT` fallback for it, also in Practice (`Profile::picksAllowlist`, the test
  `NetworkPolicyWriter` uses).
- **Code:** `S/Services/AllowlistService.php` (normalize: IPs and paths refused with a reason; seed import; staff
  create / rename / add / import / toggle / remove), `S/Http/Controllers/Web/AllowlistController.php`,
  `resources/views/allowlists/`, `S/Models/AllowlistTemplate.php`,
  `S/Models/AllowlistEntry.php`, migration `2026_12_01_000400_create_allowlist_tables.php`; imported by
  `Bootstrap::run`. Profile pick: `ProfileController::saveProfile`, `Profile::allowlistTemplates()`,
  `resources/views/profiles/index.blade.php`. State document: `NetworkPolicyWriter::allowlists()`. Proxy:
  `proxy/xg_netpolicy/state.py` (`allowlist_for`, `_allowlist_*`), `generate.py` (`allowlist_views`,
  `has_allowlist_set`, `restricted_groups`), `proxy/nftables/xephyguard.nft` (`allowlist_clients`),
  `ccc-deploy/bin/xephyguard-ccc` (`nft_update`), `Profile::picksAllowlist`, `PolicyService::resolve`
  (`network_lock`), `PublicController::proxyPac`,
  `proxy_logic.py` (`RESTRICTED`, `allowlist_refusal`, `decide_connect`, `allowlist_upstream`), addon hooks
  `http_connect` / `request` (`hooks_http.py`) and `server_connect` (`hooks_tls.py`). Step 9:
  `EventShipper.should_emit_refused`, `PolicyCache.records_refused`, `S/Services/AllowlistLabels.php`,
  `NoticeText::allowlistSentence`, `ReportModel` (`refused`), views `sessions/index`, `dashboard/live`,
  `public/notice`, `reports/session`.
- **Status:** partly working. Steps 1-9 of 10 done, Step 10 partly: tables, seed templates, seed import (`AllowlistTest`), the admin
  pages (`AllowlistUiTest`), the profile picker with template delete (`ProfileAllowlistTest`), the state-document
  fields (`AllowlistNetStateTest`), the proxy parsing (`proxy/tests/test_allowlist_state.py`), the Unbound views
  (`proxy/tests/test_allowlist_unbound.py`, also run against a real Unbound 1.19.2 in WSL) and the proxy check
  (`proxy/tests/test_allowlist_proxy.py`, also run through a real mitmproxy 12.3.1 in regular mode on Windows)
  and the egress (`proxy/tests/test_allowlist_nft.py`, `nft -c` of ruleset + sets with nftables 1.0.9 in WSL;
  `AllowlistNetworkLockTest`); pages rendered in tests, not looked at in a browser; never run on a gateway
  (transparent mode and the nft rules untested outside unit tests and `nft -c`), the agent's `strict` lock not
  run on a lab PC for an allowlist session. Step 9: refusal events, sessions page, lab map, notice and report
  (`proxy/tests/test_allowlist_proxy.py`, `AllowlistVisibilityTest`, analysis `test_allowlist_refusals_are_not_blocked_attempts`),
  pages rendered in tests only, no live run. Step 10 (partly): 21 red-team cases (`eval/scenarios/allowlist.yaml`)
  checked at unit level (`proxy/tests/test_allowlist_redteam.py`, DNS cases also against the real Unbound) and the
  proxy-path cases through a real mitmproxy: all stopped where expected, except domain fronting through a
  passed-through allowed host on Fastly (python-docs, web-dev-mdn: another Fastly customer's site, e.g.
  raw.githubusercontent.com, is reachable with a tool that sets the Host header; accepted by the owner 2026-12-01 and
  noted on both templates) and a relay on another LAN host; no case run on a lab PC or gateway and no live run of
  the seed templates yet (procedures in `docs/plan/allowlist-redteam.md`). Owner decisions 2026-12-01: OS services
  stay refused; known OS / browser service hosts (`data/network/proxy.yaml` `allowlist_quiet_hosts`, state.json
  `allowlist_quiet` while an allowlist PC exists) are refused and only counted (`quiet_allowlist`, health check
  "background refusals not logged"); an allowlist PC's `no_sni` refusals are logged once per PC per 5 minutes, in
  a session, inside the cap (`proxy/tests/test_allowlist_proxy.py`, `AllowlistNetStateTest`, `HealthChecksTest`).
  The template slugs are not sent to agents (only
  `network_lock: strict` and, since Step 9, the template names in the notice text).
- **Test:** 1. `php artisan test --filter=Allowlist`. 2. As admin open Plan → Allowlists, open "Python documentation",
  add `peps.python.org`, then try `10.0.0.1`: refused with the reason; the audit log shows `allowlist.add`.
  3. Profiles → "Test: AI blocked": tick "Python documentation", save; the audit log's `profile.save` row lists
  `python-docs`; the template page says "Used by: Test: AI blocked" and refuses a delete of a staff template in use.

---

## 12. Network enforcement (gateway, DNS, proxy)

### F64. Gateway or proxy-only network mode
- **What:** the CCC is either the lab's router (gateway: DNS + nftables + transparent proxy) or only a
  proxy reached by PAC (proxy_only).
  In both modes mitmproxy (8080/8085) and Unbound (53) listen on `XG_CCC_IP` (Unbound also on 127.0.0.1), never
  `0.0.0.0`, and mitmproxy runs with `block_global=true`, so clients with a public address are refused (a lab on a
  public subnet needs that changed). proxy_only loads `proxy/nftables/xephyguard-proxy-only.nft` (table
  `inet xephyguard_input`): 53/8080/8085 answer only `XG_LAB_SUBNET` and loopback (ccc-deploy Step 3, I-CCC-4).
  One source for the mode: `network_mode` in state.json wins in the proxy entrypoint, xg_netpolicy and
  `xephyguard-ccc doctor`; `XG_NETWORK_MODE` (.env) is only the default before the server has written state.json.
  The proxy picks its listener modes at start, so after changing the mode in Settings restart it
  (`docker compose restart proxy` in the deploy directory); the nft rules for the other mode come from install.sh
  (ccc-deploy Step 14, I-CCC-9).
- **Trigger:** setting `network_mode` (F104), `XG_NETWORK_MODE`; installer question.
- **Code:** `NetworkPolicyWriter`, `proxy/xg_netpolicy/generate.py`, `ccc-deploy/docker/proxy-entrypoint.sh`.
  The watcher reads the state document once per change and takes the generated files and the applied `network_mode` from that one read (`State.network_mode`); when the document has no or a null `network_mode`, `XG_NETWORK_MODE` decides (`watch_reads_state_once_and_uses_its_network_mode`).
- **Status:** partly working (tests pass; gateway mode never run on a real two-NIC host).
- **Test:** 1. Set proxy_only. 2. `curl --cacert ca.crt https://<ccc>/proxy.pac` returns a PAC pointing at the CCC.

### F65. DNS sinkhole with per-PC views (Unbound)
- **What:** PCs in a blocking session get NXDOMAIN/sinkhole for blocklisted domains; others resolve
  normally. Allowlist PCs (F135) get one view per allowed set (`xg_allow_<hash>`, allowlist Step 6): only their
  allowed names and subdomains resolve, every other name is REFUSED, DoH and blocked names inside an allowed domain
  are NXDOMAIN.
- **Trigger:** Docker service `netpolicy`; reads net state.
- **Code:** `proxy/xg_netpolicy/` (`generate.py`, `domains.py`, `state.py`), `proxy/dns/unbound.conf`,
  `ccc-deploy/docker/netpolicy-run.sh`.
- **Status:** working (`generate_outputs`, `state_groups`, `domain_suffix_matching`). Allowlist views
  (`allowlist_views`): tested with generated files and a real Unbound 1.19.2 in WSL (queries from the PCs' addresses
  on loopback, `test_allowlist_unbound.py`), not yet on a lab gateway.
- **Remote control:** `unbound-control` only over the unix socket `/run/unbound.ctl` inside the netpolicy
  container (0660); no TCP control port (`unbound_remote_control_is_unix_socket_only`, I-PROXY-2).
- **Test:** 1. Start a Test session. 2. On the PC `nslookup chatgpt.com <ccc-ip>` is blocked. 3. In a session whose
  profile picks "Python documentation": `nslookup docs.python.org <ccc-ip>` answers, `nslookup python.org <ccc-ip>`
  is refused, `nslookup dns.google <ccc-ip>` is NXDOMAIN.

### F66. nftables gateway rules
- **What:** forwards lab traffic, redirects HTTP(S) to the proxy, blocks DoH/DoT IPs and QUIC, gives Test-mode PCs and allowlist PCs (F135, own set `allowlist_clients` with the same rules since allowlist Step 8; a table from before falls back to `test_clients`, `xephyguard-ccc update` reloads it) no forwarded egress, and drops VPN/tunnel ports (`vpn_ports` in `data/network/proxy.yaml`) for block_ai PCs only.
  In `forward`, before the established accept, so an earlier tunnel stops too (`forward_drops_vpn_ports_for_block_ai_before_established`); `exempt_clients` is filled but no rule reads it. VPNs on 443/80 are not covered.
- **Code:** `proxy/nftables/xephyguard.nft`, `xg_netpolicy` (`apply_skips_nft_in_proxy_only_or_without_table`).
- **Status:** partly working (ruleset syntax checked in CI; never run on a real gateway).
- **Test:** 1. On the CCC: `sudo nft list ruleset | grep xephyguard`.

### F67. SNI blocking without decryption
- **What:** the proxy closes TLS connections to blocked hosts from the ClientHello alone.
- **Code:** `proxy/addons/xephyguard_addon.py::tls_clienthello`.
- **Status:** working (`tls_clienthello_blocks_without_decryption`). For every client the proxy
  also refuses upstream ports other than 80/443 and loopback, link-local and CCC-own addresses
  (`server_connect`, `upstream_refusal`; names are resolved, checked and pinned). Allowlist PCs (F135, allowlist
  Step 7): every SNI, Host and CONNECT authority off the PC's list is refused too (no event), and their upstream is
  the checked name resolved by the CCC, never the client's address (`test_allowlist_proxy.py`).
- **Test:** 1. In a Test session, `curl https://chatgpt.com` via the proxy fails at TLS.
  2. From any PC, `curl -p -x http://<ccc>:8080 http://127.0.0.1:8953/` is refused.

### F68. Path rules and selective inspection
- **What:** for chosen hosts (`inspect_hosts`, seeded from `data/network/proxy.yaml`, editable on `/settings`)
  the proxy decrypts and blocks specific paths.
- **Code:** addon `request` (`proxy/addons/hooks_http.py`), `proxy_logic.py`.
- **Status:** working (`path_rule_blocked`, `plain_http_blocked_domain`).
- **Test:** 1. Add a host/path rule. 2. That path is blocked, the rest of the site works.

### F69. Google AI Overview suppression
- **What:** forces Google Search to web results (`udm=14`), strips AI elements with CSS, sets
  browser policies on PCs.
  A hide selector is used only if it passes `proxy_logic.valid_selector` (names, `#id`, `.class`, `[attr op "value"]`, combinators, `:pseudo(...)`; no `{ } ; @ <`, backslash or comment, balanced quotes/brackets, at most 256 characters); any other is left out, so a setting can't inject CSS or close the `<style>` (I-PROXY-26).
- **Code:** addon `request`/`response` (CSS injection, CSP nonce relaxation),
  `proxy_logic.py`; agent browser policy writer (F91); setting `google_hide_selectors` (default list in
  `data/network/proxy.yaml`, S-53; the proxy's AI-endpoint signatures, Google search-host regex, `/async/folwr` and `bing.com`, are `google_search_hosts`/`google_ai_paths`/`search_css_hosts` in the same file, read by the proxy from the policy's `google` object, with built-in copies kept equal by a test until the server sends them; proxy Step 14).
- **Status:** working (`google_search_rewrite_sets_udm14_…`, `response_css_injection`,
  `csp_nonce_and_style_relaxation`). `eval/live_checks/google_ai_overview.py` checks it against the live site.
- **Test:** 1. In a session, search Google on a PC. 2. The URL gets `udm=14` and no AI Overview shows.

### F70. Observe allowed AI/IDE traffic ⚠PRIV
- **What:** when AI is allowed, the proxy still records host + path of AI/IDE requests and raises
  alerts.
- **Code:** addon `tls_clienthello` (`hooks_tls.py`), `request` (`hooks_http.py`), event shipper set up in `hooks_shipper.py`; `S/Http/Controllers/Internal/NetEventsController.php`.
- **Side effects:** `POST /api/internal/net-events` (internal token from the proxy container's env `XG_INTERNAL_TOKEN`; `proxy.json` no longer holds it, I-PROXY-13) → `net_events`, `alerts`.
- **Status:** working (`tls_clienthello_observes_allowed_ai_and_ide_traffic`,
  `observed_ai_and_ide_net_events_raise_alert_and_surface_in_dashboard`). Logs even when `log_urls`
  is off, and raises high-severity alerts while AI is allowed.
- **Test:** 1. Practice: AI allowed. 2. Open chatgpt.com on a PC. 3. A net event shows in the inspector.

### F71. Proxy auto-config (PAC)
- **What:** PAC file pointing PCs at the CCC proxy, used in proxy_only mode.
- **Trigger:** `GET https://<ccc>/proxy.pac` (public, HTTPS only); pushed to PCs as `proxy_pac_url` (`https://`).
- **Code:** `PublicController::proxyPac`; agent/helper writes it to the OS (F91); the agent ignores a non-HTTPS
  or foreign-host URL (`trusted_pac_url`).
- **Status:** working (`proxy_pac_reflects_network_mode_and_policy_carries_pac_url`,
  `proxy_pac_has_no_direct_fallback_for_pcs_in_a_test_session`, `proxy_pac_is_refused_over_plain_http_and_linked_as_https`,
  `agent pushes proxy_pac_url to helper in proxy_only mode`, `AllowlistNetworkLockTest`). Since S-52 plain HTTP gets
  404 (nginx :80 redirects to :443); a PC in a Test session, an allowlist PC in a session (F135, also Practice) or an
  isolated PC gets no `DIRECT` fallback; other PCs keep `; DIRECT`.
- **Test:** 1. `curl --cacert ca.crt https://<ccc>/proxy.pac`. 2. `curl http://<ccc>/proxy.pac` → 301 to HTTPS.

---

## 13. Agent: monitoring on lab PCs

The agent (`xephyguard-agent run`, root/SYSTEM service) runs collectors on the policy's intervals
and queues events in a local SQLite queue (`A/core/src/event_queue*`), sent in batches to
`POST /api/agent/v1/events`. Which collectors run depends on the profile's `collect` flags.

### F72. Heartbeat and capabilities
- **What:** every `heartbeat_s` (5 s) the agent reports it is alive, its signature version and which
  collectors actually work on this PC.
- **Events:** `heartbeat`, `capabilities`, `agent_started`, `agent_stopping`.
- **Status:** working (`agent heartbeat reports honest capabilities.gpu…`, `machine_silent_detection`).
- **Test:** 1. `sudo xephyguard-agent status`. 2. The seat shows "last seen" a few seconds ago.

### F73. Process monitoring and AI process detection
- **What:** tracks process start/stop and snapshots; matches against process rules (AI apps, local
  LLM runners, CLI agents).
- **Events:** `process_start`, `process_stop`, `process_snapshot`, `rule_hit`.
- **Code:** `A/core/src/process_tracker.cpp`, `rules`; `A/platform/linux/process_monitor.cpp`,
  `A/platform/windows/process_monitor_win.cpp`.
- **Status:** working on Linux (`agent reports and warns on an AI process in Test mode`,
  `process tracker diffs snapshots`); Windows unclear.
- **Test:** 1. In a Test session run `ollama` (or a dummy named like a rule). 2. A rule hit alert appears.

### F74. Listening ports and local LLM API probe
- **What:** finds listening ports; common dev ports only count if a probe gets an LLM-API-like reply.
- **Events:** `listening_port`, `rule_hit`.
- **Code:** `A/platform/linux/network_monitor.cpp`, `A/platform/windows/network_win.cpp`, agent `scan_ports`.
- **Status:** working (`common dev ports need a positive LLM-API probe`).
- **Test:** 1. Run `python -m http.server 11434`. 2. No alert. 3. A fake `/v1/models` server on 11434 raises one.

### F75. Window focus and titles ⚠PRIV
- **What:** reports the focused app and, depending on `title_capture` (off/app_only/full), the
  window title.
- **Events:** `window_focus`.
- **Code:** helper `A/platform/linux/x11_helper.cpp`, `A/platform/windows/helper_win.cpp`; filter in agent core.
- **Status:** working on X11 (`X11 window monitor survives 1000 rapid window open/close cycles`).
  Raw titles skip `filter_title` in `web.ai_tab` hits.
- **Test:** 1. Set title capture to full. 2. Focus a browser tab. 3. The inspector shows the title.

### F76. Browser AI tab detection
- **What:** flags AI sites seen in browser window/tab titles.
- **Code:** agent core (`web.ai_tab` rule hits), helper title feed.
- **Status:** partly working (see F75; hard-coded browser lists in `agent.cpp`).
- **Test:** 1. Open chatgpt.com in a Test session (if DNS is not blocking). 2. A tab alert appears.

### F77. Paste and copy features
- **What:** for each paste: size, source app, target app, timing; copy events with app names. No
  clipboard text leaves the function (`paste.cpp`).
- **Events:** `paste`, `copy`; alert when over `paste_alert_chars`.
- **Code:** `A/core/src/paste.cpp`, helper `paste_probe`; `EventIngestor`.
- **Routing:** paste source = last copy if its size matches the clipboard, else the clipboard owner at
  paste time, else unknown; target = app focused at paste time. A clipboard manager re-owning the last
  copy is ignored (`resolve_paste_route`, `is_clipboard_reown` in `paste.cpp`).
- **Status:** working (`clipboard text is reduced to features`, `paste route: source from matching copy,
  owner, or unknown`, `copy_from_chrome_and_paste_in_vscode_updates_dashboard`). ⚠PRIV file names leak into
  copy/paste events (`docs/HISTORY.md` batch 2).
- **Test:** 1. Copy 2,000 chars from a browser into an editor. 2. A paste event with size and apps shows.

### F78. Keystroke timing statistics ⚠PRIV
- **What:** per window of `keystats_window_s`, counts and timing of key presses, never which keys.
- **Events:** `key_stats`.
- **Code:** `A/core/src/keystats.cpp`, `A/platform/linux/input_evdev.cpp`, Windows helper.
- **Status:** working (`key stats aggregate timing without key identity`).
- **Test:** 1. Type for a minute in a session with `keys` on. 2. `key_stats` rows exist for that PC.

### F79. File activity in work directories ⚠PRIV
- **What:** notes file creates/changes in configured `work_dirs` (names/sizes, not content).
- **Events:** `file_activity`.
- **Code:** `A/platform/linux/file_watcher.cpp`, `A/platform/windows/file_watcher_win.cpp`.
- **Status:** unclear (no test; turned on at boot by `4ac2d8e`).
- **Test:** 1. Create a file in a work dir. 2. A `file_activity` event shows in the timeline.

### F80. AI extension inventory and activity
- **What:** lists installed IDE/browser extensions, flags AI ones, and alerts when they are
  actively used (or in Test mode).
- **Events:** `extension_scan`, `rule_hit`.
- **Code:** `A/platform/linux/extension_scanner.cpp`, `A/platform/windows/extensions_win.cpp`, agent core.
- **Status:** working (`agent inventories installed AI extensions and alerts on test mode or active use`,
  `…matches copilot-proxy`). Activity heuristic is weak; IDE lists hard-coded.
- **Test:** 1. Install GitHub Copilot in VS Code. 2. It shows on the Installed tab.

### F81. Local AI model files
- **What:** scans home dirs and removable media for `*.gguf`, `*.safetensors`, Ollama/LM Studio stores.
- **Events:** `artifact_scan` (shown on the Installed tab, not as alerts outside Test mode).
- **Code:** `A/core/src/artifact_scan.cpp`.
- **Status:** working (`artifact scan gives each root its own file budget…`).
- **Test:** 1. `truncate -s 10M ~/model.gguf`. 2. Rescan artifacts. 3. It shows on the Installed tab.

### F82. Network adapters, VPN and tethering
- **What:** detects new adapters, VPNs, phone tethering and a second default route.
- **Events:** `net_adapter`, `rule_hit`.
- **Code:** network monitors (Linux/Windows), `data/signatures/adapters.yaml`.
- **Status:** working (`agent detects tethering, VPN and a second default route`).
- **Test:** 1. Plug in a USB tether. 2. An adapter alert appears.

### F83. USB devices
- **Events:** `device`.
- **Code:** `A/platform/linux/device_monitor.cpp`, `A/platform/windows/device_win.cpp`, `devices.yaml`.
- **Status:** working on Linux (rule engine test); Windows unclear.
- **Test:** 1. Plug in a USB stick. 2. It shows on the USB tab.

### F84. GPU usage sampling
- **What:** samples GPU busy % (a local LLM sign).
- **Events:** `gpu_sample`.
- **Code:** `A/platform/linux/gpu_monitor.cpp`.
- **Status:** working on Intel/AMD Linux (`Linux GpuMonitor reads Intel i915/Xe RC6 residency…`).
- **Test:** 1. Turn on `gpu` in a profile. 2. Run a GPU load. 3. `gpu_sample` events rise.

### F85. Tamper detection
- **What:** reports helper termination, binary hash mismatch (manifest), unclean restarts.
- **Events:** `tamper`, `helper_status`.
- **Code:** agent core (`integrity_check_s`, manifest), service host.
  The integrity check also watches the installed interception CA copy: `ca_changed` when its content changes,
  `ca_removed` once when it disappears (the next policy that names it installs it again) (agent Step 41).
- **Status:** partly working (`unclean_restart_and_command_results`). False "terminated by user" on
  every helper disconnect, including logoff.
- **Test:** 1. Kill the helper process. 2. A tamper alert appears. 3. Log off: one appears too (false positive).

### F86. Raw packet capture on Windows ⚠PRIV
- **What:** `SIO_RCVALL` raw socket as SYSTEM for traffic observation.
- **Code:** `A/platform/windows/network_win.cpp:535`.
- **Status:** unclear (Windows, compile-checked only).
- **Test:** only on a real Windows PC.

---

## 14. Agent: enforcement on lab PCs

### F87. Kill AI processes by policy
- **What:** in Test mode or while isolated, high/critical process hits are killed automatically,
  except an exempt list.
- **Code:** agent core (`actions.kill`, `kill_exempt`).
- **Status:** working (`agent kills when the policy opts in, but never exempt processes`).
  Broad exe names (`aide`, `comet`, `copilot`) can close unrelated programs.
- **Test:** 1. Start a Test session. 2. Run a program matching a kill rule. 3. It closes.

### F88. Re-evaluate on mode change
- **What:** apps already open when a Test starts are checked again under the new policy.
- **Code:** `Agent::reevaluate_all`.
- **Status:** working (`tools already running are re-evaluated when a Test session starts`).
- **Test:** 1. Open an AI app. 2. Start a Test session. 3. It is flagged/killed.

### F89. Network isolation on the PC
- See F36. Linux nftables table `xephyguard_isolate`; Windows firewall in `isolator_win.cpp`.

### F90. Exam lockdown on Windows
- **What:** disables Task Manager (`DisableTaskMgr`) in Test/Exam mode.
- **Code:** `A/platform/windows/system_win.cpp`.
- **Status:** unclear (Windows only). Applied to every Test profile and stays set if the agent crashes.
- **Test:** only on Windows: start a Test session, press Ctrl+Shift+Esc.

### F91. Browser policies and DNS settings on the PC
- **What:** writes Chromium/Edge/Firefox policies (CA trust, PAC, AI Overview suppression) and a
  systemd-resolved drop-in pointing DNS at the CCC; Windows changes HKLM browser/DNS policies.
- **Code:** Linux helper/platform (`Linux browser policy writer…`, `Linux systemd-resolved drop-in…`),
  `installers/linux/install-browser-ca.sh`, `installers/browser-policies/*.json`, Windows `system_win.cpp`.
- **Status:** working on Linux (2 agent tests); Windows unclear.
- **Test:** 1. On Linux, check `/etc/opt/chrome/policies/managed/`. 2. `resolvectl status` shows the CCC.

### F92. Agent CLI and service
- **What:** `xephyguard-agent enroll|run [--foreground]|status|version`, `--config`; systemd unit
  (watchdog) or Windows service.
- **Code:** `A/apps/agent_main.cpp`, `A/platform/linux/service_host.cpp`,
  `installers/linux/xephyguard-agent.service`.
- **Status:** working on Linux (built and tests passed today); Windows service unclear.
- **Test:** 1. `xephyguard-agent version`. 2. `systemctl status xephyguard-agent`.

---

## 15. Session helper (student desktop)

`xephyguard-helper` runs in the student's desktop session (user level) and talks to the agent over
IPC (`A/platform/linux/ipc_unix.cpp`, `A/platform/windows/ipc_pipe_win.cpp`; messages `config`,
`notify`, `indicator`, `paste_probe`, `clear_proxy_pac`).
Linux: under systemd it checks every 5 s that its inherited `XDG_SESSION_TYPE` matches the user's logind session and,
if not (environment left by an earlier login, e.g. Wayland then X11 in the same user manager), exits so `Restart=always`
starts it with the current environment (`lnx::session_env_stale`; test `Linux helper detects a session environment
left by an earlier login`; the restart itself seen once by hand, the auto-exit not run on a desktop yet).

### F93. Notifications and messages
- **What:** shows staff messages and warnings (desktop notification; on Windows also a modal box).
- **Status:** partly working (Linux tested through the command test; Windows unclear, modal boxes stack).
- **Test:** see F34.

### F94. Monitoring status indicator
- **What:** an on-screen indicator that shows the current mode/monitoring, placed clear of the top bar.
- **Code:** `A/platform/linux/x11_helper.cpp` (`X11StudentUi`).
- **Status:** working on X11 (`Linux indicator geometry avoids top bar…`, `X11StudentUi maps indicator…`).
  Wayland not supported.
- **Test:** 1. Log in on an X11 lab PC. 2. The indicator shows the current mode.

### F95. Embedded screen streamer ⚠PRIV
- **What:** captures the desktop and streams to the gateway when a viewer asks.
- **Code:** `A/apps/screen_streamer.cpp`, `xephyguard-screen/capture/x11_capture.cpp`; config
  `[screen]` / `XG_SCREEN_*`.
- **Status:** partly working (see F43). ⚠SEC X11 shared-memory buffer mode `0777`.
- **Test:** see F43.

### F96. Helper status command
- **Trigger:** `xephyguard-helper status`.
- **Code:** `A/apps/helper_main.cpp`.
- **Status:** unclear.
- **Test:** 1. Run it in the student session.

### F97. PAC and proxy settings for the user
- **What:** the helper applies or clears the PAC URL for the user session in proxy_only mode.
- **Status:** working (agent test for the push); OS side on Windows unclear.
- **Test:** 1. proxy_only mode. 2. Browser proxy settings on the PC show the PAC URL.

---

## 16. Public pages

No login needed for any of these.

### F98. Student notice
- **Trigger:** `GET /notice` (+ `.html`).
- **Code:** `PublicController::notice`, `resources/views/public/notice.blade.php`.
- **Allowlist section (F135 Step 9):** while a session runs whose profile (or a per-PC override) picks allowlist
  templates, "Allowed websites in this session" names them with their enabled domains (up to
  `AllowlistLabels::NOTICE_MAX_DOMAINS` = 40 per template, else the count) and says that refused website names are
  recorded, including background traffic; the table row on blocked websites says so in every case.
- **Exams section:** the LMS student notice (what the exam editor records, with this lab's retention days;
  `App\Lms\LmsNotice`, also on `/lms/login`, F128); the "never collected" list names the exam editor exception.
- **Status:** partly working (see F33).
- **Test:** 1. Open `/notice` logged out.

### F99. Downloads and install commands ⚠SEC
- **What:** lists installers in `storage/app/public/downloads` with sizes and ready-to-copy install
  commands with a `<ENROLL_KEY>` placeholder and the CA fingerprint plus check instructions (S-15:
  the key and one-time tokens are only on the authenticated `/enroll` page). The Linux command (built by
  `InstallCommand::linux`, the same one `/enroll` shows) fetches `ca.crt`, stops unless its SHA-256 matches the
  fingerprint shown, then runs the script over HTTPS with that CA and pin (S-74). Files are served on :443 only
  (nginx, ccc-deploy Step 6).
- **Trigger:** `GET /downloads` (+ `.html`), `GET /downloads/{file}` (`.deb .rpm .msi .exe .sha256 .bat`).
- **Code:** `PublicController::downloadsIndex`, `download`; `resources/views/public/downloads.blade.php`;
  `S/Services/InstallCommand.php`.
- **Status:** working (`downloads_layout_handles_guest_no_rail_and_kb_sizes`,
  `downloads_serves_deb_and_generates_pinned_https_linux_installer_command`, `download_allows_bat_scripts`).
- **Test:** 1. Open `https://<ccc>/downloads` logged out. 2. No enrollment key is shown; the Linux command
  contains the fingerprint and `https://…/install/linux.sh`.

### F100. Linux install script
- **What:** a shell script that installs the agent and enrolls it. Run only through the command on
  `/downloads` or `/enroll`: `curl --cacert xg-ca.crt https://… | sudo bash -s -- --key K --ca-fingerprint FP`
  after that command checked `ca.crt` against the fingerprint the operator copied (S-74). The script needs
  `--ca-fingerprint` (exit 2 without it), refuses a pin that differs from its CA (exit 3), checks the downloaded
  CA against the pin and fetches the `.deb` over HTTPS with that CA.
- **Trigger:** `GET /install/linux.sh` (nginx :443 only, ccc-deploy Step 6).
- **Code:** `PublicController::linuxInstaller`, `resources/views/public/install-linux.blade.php`.
- **Status:** working (`linux_install_script_needs_the_operator_pin_and_fetches_over_https`; the pin checks
  were run with bash, the full install was not run on a lab PC).
- **Test:** 1. Copy the Linux command from `/enroll` and run it on a PC. 2. Change one character of the
  fingerprint: it stops with "CA fingerprint mismatch".

### F101. CA certificate download
- **Trigger:** `GET /ca.crt`.
- **Code:** `PublicController::caCert`.
- **Status:** working. Still served on plain HTTP :80 (a PC needs it before it can check TLS); it is trusted
  only after its SHA-256 matches the fingerprint the operator copied (S-74).
  `GET /interception-ca.crt` serves the proxy's interception CA the same way (404 while there is none; S-75).
- **Test:** see F3.

### F102. Shared clipboard / text share ⚠SEC ⚠PRIV
- **What:** a page instructors and admins can read and write; keeps the last 20 texts; polls every 2.5 s.
  Lab PCs read it at `/shared` (no login, read only): the latest text with a Copy button and the earlier
  shares with their times, never the name of who shared; refreshes every 5 s.
- **Trigger:** `GET /share` (+ `/share.html`), `POST /share`, `GET /share/raw`; read only: `GET /shared`,
  `GET /shared/raw` (120 requests/min per IP).
- **Code:** `PublicController::shareIndex`, `shareSave`, `shareRaw`, `sharedView`, `sharedRaw`,
  `resources/views/public/shared.blade.php`, `public/js/shared.js`; settings `shared_clipboard`,
  `shared_clipboard_at`, `shared_clipboard_history`.
- **Status:** working; instructor/admin login required since S-8 (before that it had no login and
  worked as a message board between exam seats, `docs/HISTORY.md`).
- **Test:** 1. Open `/share` logged out (redirects to login). 2. Sign in as instructor and post text; the
  label shows your name. 3. As assistant, `/share` is 403. Automated: `tests/Feature/ShareAccessTest.php`.
- **Changed (S-8, 2026-11-18):** kept (owner, 2026-11-17), behind login + instructor role; the label is the
  real user name, no anonymous "Instructor".
- **Changed (2026-11-30):** lab PCs can read it at `/shared` (owner: "just teacher can share text through
  it", students only read); writing stays instructor-only. `ShareAccessTest` covers the read-only view.

---

## 17. Admin: health, settings, audit

### F103. Health page
- **Trigger:** `GET /health` (+ `/health.html`, `/admin-health.html`). Admin only.
- **Code:** `AdminController::health` (uses `HealthChecks`: the check rows, active PCs and disk numbers).
- **Status:** working (`HealthChecksTest`: same check names, details and fixes as `xephyguard:doctor`).
  Before S-55 the page read keys the checks never sent, so every row was titled "Check" and no fix was shown.
- **Test:** 1. Open `/health`. 2. Each check shows green (ok), amber (warning) or red (error), and a failing one shows its fix.

### F104. Settings
- **What:** lab name, network mode, CCC IP, retention (raw 7–1095 days, reports 30–3650 days),
  notice text, paste alert size, timezone, title capture per mode, `log_urls` (host + path, never queries; no `log_queries` since S-62),
  inspect hosts, Google hide selectors, search template URL.
- **Trigger:** `GET /settings` (+ aliases), `POST /settings`. Admin only.
- **Code:** `AdminController::settings`, `saveSettings`; writes `settings`; rewrites net state; audit.
- **Status:** working (`save_settings_accepts_search_template_url_and_never_logs_queries`).
- **Test:** 1. Change the lab name. 2. The header shows the new name.

### F105. Audit log
- **What:** append-only record of staff actions (who, what, when, IP).
- **Trigger:** `GET /audit` (+ aliases). Admin only. Written by `S/Services/Audit.php::log` across the app.
- **Status:** partly working (`audit_log_is_append_only`). `Audit::log` no longer swallows failures: a failed insert throws and the action fails (S-34). Rows are hash-chained (`prev_hash`); `php artisan xg:audit-verify` names any row whose predecessor was changed or removed and prints the head hash (S-36, `AuditChainTest`).
- **Test:** 1. Acknowledge an alert. 2. `/audit` shows the entry. 3. `php artisan xg:audit-verify` prints `audit chain ok`.

### F106. Internal eval results endpoint
- **What:** red-team harness results for the evaluation page.
- **Trigger:** `GET /api/internal/eval/results` (internal token; the analysis token is refused, S-54).
- **Code:** `S/Http/Controllers/Internal/EvalController.php`.
  Besides `pc`, `alerts`, `net_events` and `server_time_ms` it returns `enrolled` (the PC has an unrevoked
  agent), `effective_mode` (the mode the agent is given now, from `PolicyService::effective`) and `session`
  (`id`, `title`, `mode`, `started_at`, or null), which the harness preflight checks (eval Step 3, I-EVAL-6).
  Allowlist Step 10 (F135): also `allowlist` (the template slugs of the PC's effective profile while it is on an
  allowlist in a session, else null) and `network_mode`; an optional `category` filters `net_events` and raises
  the limit from 500 to 20000 (the live-run tally reads a session's `allowlist` refusals).
- **Status:** working (`EvalResultsTest`, and `SessionNetworkTest::test_proxy_net_events_need_internal_token`).
- **Test:** 1. `curl -H "Authorization: Bearer $XG_INTERNAL_TOKEN" localhost:8000/api/internal/eval/results`.

---

## 18. Background jobs

Run by `php artisan schedule:work` (Docker service `scheduler`) and `queue:work` (service `worker`).
Defined in `server/routes/console.php`.

### F107. Timetable tick — every minute
- `SessionManager::timetableTick`. Status: working (F31).

### F108. Machine-silent detection — every 5 seconds
- **What:** marks PCs silent after 3 missed heartbeats (`XG_HEARTBEAT_TIMEOUT`) and raises an alert,
  using F25 for the label.
- **Code:** `SessionManager::detectSilent`.
- **Status:** working (`machine_silent_detection`).
- **Test:** 1. Stop an agent. 2. Within ~15 s the seat shows silent and an alert appears.

### F109. Retention purge — daily 03:15
- **What:** deletes raw events, key stats, paste events, net events, commands (incl. message text) and
  evidence images older than `retention_days_raw`, and alerts, scores, screen-view audits,
  student–PC assignments and reports older than `retention_days_reports`. LMS: exam editor records
  (`lms_attempt_events`) and runs raw; attempts and answers by report. The tables and their class
  are listed in one place; a test fails if a new table is in neither list (S-37).
- **Code:** `S/Jobs/PurgeRetention.php`, `S/Services/RetentionRegistry.php`.
- **Status:** working (`…retention_purges_expired_evidence`).
- **Test:** 1. `php artisan tinker --execute="dispatch_sync(new App\Jobs\PurgeRetention)"` on a copy of the DB.

### F110. Signature auto-publish — every minute ⚠SEC
- **What:** compiles and publishes a new bundle when rules/blocklists changed (no-op otherwise).
- **Code:** `server/routes/console.php:11-20`, `SignatureCompiler::publish(null, 'auto')`.
- **Status:** working (`publish_is_noop_when_nothing_changed`). No review step.
- **Test:** 1. Toggle a rule. 2. Within a minute `/signatures` shows a new active version.

### F111. Session scoring job (queue)
- `S/Jobs/ScoreSession.php`, see F48. Status: working (`ScoreSessionRetryTest`).
- Calls the analysis service with its own `XG_ANALYSIS_TOKEN` (never the internal token). Transient errors
  (unreachable, timeout, 5xx, 429, no JSON) are retried after 30 s, 2 min and 10 min (4 tries, 75 s per
  call, job timeout 85 s < queue `retry_after` 90 s); a refused call (401/404/422, token unset, short or equal
  to `XG_INTERNAL_TOKEN`) fails at once and the session report shows `failed` with the reason (S-54).
  One job per session at a time (`ShouldBeUnique`, `uniqueId` = session id, S-65): a stop plus a rescore, or two rescores,
  queue one run; the lock lasts until the run finishes or fails (at most `uniqueFor` 1200 s if a worker dies), so a later
  rescore queues again (`two_dispatches_for_one_session_queue_one_job`, `a_finished_run_releases_the_lock`).

---

## 19. Packaging and deployment tools

### F112. Docker Compose stack and installer
- **What:** one-command CCC install on Ubuntu: asks for interfaces, mode, IPs; writes `.env`, state
  dirs, CA; starts `mysql`, `web` (nginx + php-fpm, ports 80/443/8443), `reverb`, `worker`,
  `scheduler`, `netpolicy`, `proxy`, `analysis`, `discovery`.
  nginx :80 serves only `/ca.crt`, `/notice` and `/build/`; the install script, `/downloads` and the PAC are
  HTTPS only (redirected to :443, ccc-deploy Step 6, I-CCC-2). The install summary prints the CA fingerprint
  and points lab PCs to the pinned install command on `/enroll` (server S-74).
  The screen gateway listens on `127.0.0.1:8082` only; agents reach it through `wss://<ccc>:8443/screen-gw/agent`
  (mTLS), browsers through `wss://<ccc>/screen-gw/view`. `SCREEN_GATEWAY_URL` stays empty so the viewer URL
  follows the HTTPS dashboard host (ccc-deploy Step 2, I-CCC-1).
  `proxy` and `netpolicy` get `XG_CCC_IP` and listen there only (Unbound also on 127.0.0.1); in proxy_only mode
  install.sh loads the input filter `/etc/nftables.d/xephyguard-proxy-only.nft` (proxy and DNS for the lab subnet
  only) (ccc-deploy Step 3, I-CCC-4).
  `install.sh`, `bootstrap-local.sh` and `docker/*.sh` are shellcheck clean (0.10.0, ccc-deploy Step 8);
  CI's deploy-config job runs `bash -n` and `shellcheck -x` on them and checks both nftables files with
  `nft -c` (ccc-deploy Step 10).
  Only the Laravel containers (`web`, `reverb`, `worker`, `scheduler`) read the whole `.env`, with
  `DB_ROOT_PASSWORD` blanked; every other service lists its own variables (discovery: `XG_CCC_IP`, `XG_LAB_NAME`),
  so no non-app container sees `APP_KEY` or the root password (ccc-deploy Step 11, I-CCC-13).
  No MySQL password is on a command line: the healthcheck and install.sh run `mysqladmin`/`mysql` through the
  mysql container's shell with `MYSQL_PWD` from its own `MYSQL_ROOT_PASSWORD`/`MYSQL_PASSWORD` (ccc-deploy Step 12, I-CCC-20).
  install.sh refuses an answer that is not a plain value (IPv4 address, IPv4/prefix subnet, interface name,
  gateway|proxy_only, a lab name without quotes, `$`, backticks, backslashes or control characters; non-ASCII is
  fine), writes the lab name single-quoted, and reads `.env` with `xg_env_load` (`ccc-deploy/bin/xg-env.sh`), which
  parses KEY=VALUE instead of running the file as shell (ccc-deploy Step 13, I-CCC-21).
  The proxy takes `network_mode` from state.json; `XG_NETWORK_MODE` is only its default (ccc-deploy Step 14, I-CCC-9).
  IP forwarding (`/etc/sysctl.d/60-xephyguard.conf`) is set only in gateway mode; a proxy_only install removes that
  file and leaves the running value alone (ccc-deploy Step 15, I-CCC-29).
  The proxy resolves through Unbound (127.0.0.1) only; a fallback resolver is used only if `XG_DNS_FALLBACK` is
  set in `.env` (ccc-deploy Step 16, I-CCC-28).
  `/etc/docker/daemon.json` is merged by `ccc-deploy/bin/xg-docker-daemon.py`: `iptables`/`ip6tables` false, log
  rotation only if no `log-driver` is set, every other key kept; a backup `daemon.json.xephyguard-<time>.bak` first,
  Docker restarted only if the file changed, invalid JSON stops the install untouched (ccc-deploy Step 17, I-CCC-17).
  `discovery` and `screen-gateway` (both `nobody`) run with `cap_drop: [ALL]`, `no-new-privileges`, a read-only root
  and a `/tmp` tmpfs; `proxy` with `cap_drop: [ALL]` plus `CHOWN, DAC_OVERRIDE, FOWNER, SETUID, SETGID` (root
  entrypoint until gosu) and `no-new-privileges`, not read-only (ccc-deploy Step 18, I-CCC-30).
  `analysis` gets `XG_ANALYSIS_BIND: 127.0.0.1` in both compose files (ccc-deploy Step 19, I-CCC-18).
  Every base image (`docker/*.Dockerfile`, `mysql` in both compose files) is pinned as `name:exact-tag@sha256:…`,
  and the gateway build uses `GOTOOLCHAIN=local` (ccc-deploy Step 20, I-CCC-14; updating them is Step 32).
  Migrations run only in the one-shot `migrate` service (`artisan migrate --force`, `restart: "no"`); web, reverb,
  worker and scheduler start after it completes successfully; the web entrypoint no longer migrates
  (ccc-deploy Step 21, I-CCC-24).
  If MySQL does not answer within about 2 minutes, install.sh (and bootstrap-local.sh) stop with "MySQL did not
  start" and the `logs mysql` command, instead of failing later in migrate (ccc-deploy Step 24, I-CCC-16).
  `netpolicy` exits (and Docker restarts it) when either Unbound or the `--watch --apply` policy watcher exits, so
  "netpolicy running" means both run; SIGTERM stops both with status 0 (ccc-deploy Step 25, I-CCC-11).
  For a partitioned `events` table, `mysql/partition-maintenance.sql` (run once, repeatable) adds the procedure
  `xg_extend_event_partitions(n)` and a monthly MySQL event that keeps partitions three months ahead, so events
  never pile up in `pmax` (ccc-deploy Step 31, I-CCC-27).
  mitmproxy signs with its own interception CA, never the lab root: install.sh runs `bin/xg-interception-ca.sh`
  (self-signed EC P-256, `pathlen:0`, name constraints excluding `XG_CCC_IP`, `xephyguard-ccc` and the host
  name), which writes `/var/lib/xephyguard/mitmproxy/mitmproxy-ca.pem` (0600, uid 1500) and the certificate to
  `/var/lib/xephyguard/ca/interception-ca.crt` for the server to publish; it keeps a valid one and replaces a
  lab-root bundle from an older install, a non-CA, one near expiry or one with other excluded names
  (ccc-deploy Step 7, I-CCC-3, DECISIONS #33).
- **Trigger:** `sudo ccc-deploy/install.sh`; `docker compose -f ccc-deploy/docker-compose.yml up -d`.
- **Code:** `ccc-deploy/install.sh`, `docker-compose.yml`, `docker/*.Dockerfile`, `nginx/xephyguard.conf`.
- **Status:** partly working (compose config valid; `install.sh` never run on a real two-NIC host).
- **Test:** 1. `docker compose -f ccc-deploy/docker-compose.yml config -q`. 2. On a spare VM, run `install.sh`.

### F113. `xephyguard-ccc` admin CLI
- **What:** `doctor`, `status`, `logs [svc]`, `enroll-key`, `backup DIR` (DB dump + CA + storage + interception CA + settings),
  `update` (build, migrate, restart), `artisan …`.
  `doctor` also prints the lab CA SHA-256 fingerprint to compare with the install command (ccc-deploy Step 6).
  `doctor` fails when the proxy's bundle is missing or its key is the lab root's; `update` runs
  `bin/xg-interception-ca.sh` after the backup (same names as install.sh), so an older install gets its own
  interception CA, and restarts the proxy when the CA was created (ccc-deploy Step 7, I-CCC-3).
  `doctor` probes the proxy on `$XG_CCC_IP:8080` (it no longer listens on loopback) and, in proxy_only mode,
  checks that the `inet xephyguard_input` table is loaded (ccc-deploy Step 3).
  `backup` runs with `set -e` and `umask 077` (directory 0700, files 0600 from creation), checks that
  `mysqldump` exists in the mysql container, and reports "Backup written" only after a dump that passes `gzip -t`
  and ends with mysqldump's `-- Dump completed` line; any failed step prints what failed and exits 1, and a
  failed dump is deleted (ccc-deploy Step 4, I-CCC-5, I-CCC-8). Shellcheck clean (ccc-deploy Step 8), checked
  in CI with `xg-env.sh` (ccc-deploy Step 10).
  `mysqldump` gets the root password as `MYSQL_PWD` inside the mysql container, not as `-p…` (ccc-deploy Step 12).
  It reads `.env` with `xg_env_load` from `$XG_DEPLOY/bin/xg-env.sh` (parsed, never sourced; ccc-deploy Step 13).
  `doctor` takes the network mode from state.json (ccc-deploy Step 14) and checks IP forwarding only in gateway
  mode (ccc-deploy Step 15).
  `update` is `build` then `up -d`: compose runs the one-shot `migrate` service first and starts the app roles only
  if it succeeds (ccc-deploy Step 21).
  `doctor`'s "netpolicy running" now also means the policy watcher runs: the container exits when it does
  (ccc-deploy Step 25).
  The dashboard check verifies TLS with the lab CA (`--cacert`, `--resolve xephyguard-ccc:443:127.0.0.1`, `-f`),
  never `curl -k`; the DoH check passes only on an NXDOMAIN for `dns.google` and fails when the resolver gives no
  answer (ccc-deploy Step 26, I-CCC-22, I-CCC-23).
  `artisan …`, `enroll-key` and doctor's `xephyguard:doctor` run as `www-data` in the web container
  (`docker compose exec -u www-data`), so they never leave root-owned app files (ccc-deploy Step 28, I-CCC-10).
  `update [DIR]` first runs `backup DIR` (default `/var/backups/xephyguard`) and stops without building anything
  if it fails (ccc-deploy Step 29, I-CCC-25).
  `backup` also archives `/var/lib/xephyguard/storage` (evidence, downloads) and `/var/lib/xephyguard/mitmproxy`
  (interception CA bundle); the restore steps are in docs/SETUP_CCC.md, "Restore" (ccc-deploy Step 30, I-CCC-26).
- **Code:** `ccc-deploy/bin/xephyguard-ccc`.
- **Status:** unclear (only syntax-checked).
- **Test:** 1. `xephyguard-ccc status`. 2. `xephyguard-ccc backup /tmp/xg-backup` and check the files.

### F114. Local dev bootstrap and native run scripts
- **What:** setup scripts for a new teacher server or lab PC (Docker or native, Linux and Windows),
  and daily start/stop/status scripts.
  The Docker stack's screen gateway binds `127.0.0.1:8082` only (`-addr` flag in `docker-compose.local.yml`,
  `SCREEN_GATEWAY_ADDR=127.0.0.1:8082` in a new or re-run `.env.local`); the LAN reaches it only through nginx
  `/screen-gw/` (ccc-deploy Step 2, I-CCC-1). The native no-nginx "direct HTTP" mode still serves it on `:<gateway port>`.
  The status scripts name `https://<ccc>/downloads` (HTTPS only since server S-74; Windows also the direct
  `http://<ip>:<app port>/downloads`), point to `/enroll` for the Linux install command (Linux) or to `/ca.crt` to
  compare (Windows), and print the CA SHA-256 as lower-case hex without colons, the form the install command,
  `/downloads` and `xephyguard-ccc doctor` use.
  `docker-compose.local.yml` gives `.env.local` only to the Laravel containers (with `DB_ROOT_PASSWORD` blanked);
  netpolicy, proxy, discovery and screen-gateway get explicit variables as in production (ccc-deploy Step 11).
  `bootstrap-local.sh` and `setup-server-docker.sh` reach MySQL through `mysql_root`/`mysql_app` (`MYSQL_PWD` from
  the container's env), so no password is on a command line (ccc-deploy Step 12).
  `import-sqlite-to-local.php` (`bootstrap-local.sh --reseed`) imports every table in one transaction with
  `DELETE FROM` instead of `TRUNCATE`; an error or a row-count mismatch rolls it all back and MySQL keeps its data
  (ccc-deploy Step 27, I-CCC-31).
  `install-agent.sh` requires `--cafp` (stops before anything else without it, and on a mismatch), then downloads
  the `.deb` only from `https://<ccc>[:--https-port]/downloads` with `curl --proto =https --cacert` the pinned CA;
  a native CCC without Nginx has no HTTPS, so there `--deb` is needed (server S-74 follow-up).
  `setup-server-docker.sh` refuses a lab name with quotes, `$`, backticks, backslashes or control characters and
  writes it single-quoted into `.env.local`, as install.sh does (ccc-deploy Step 13 follow-up).
  `bootstrap-local.sh` creates the proxy's interception CA on the host with `bin/xg-interception-ca.sh` (into
  `server/storage/app/private/mitmproxy`, `interception-ca.crt` next to the lab `ca.crt`) and mounts only that
  folder into the proxy seed container; without openssl or the lab `ca.crt` it stops, with no fallback to the lab
  `ca.key` (ccc-deploy Step 7, I-CCC-15). `setup-server-docker.sh` still builds its own bundle (follow-up).
- **Code:** `new_setup_scripts/` (`setup-server-docker.sh`, `setup-server-native.sh`,
  `install-agent.sh`, `setup-server.ps1/.bat`, `deploy-agents.ps1`), `start_server/` (`start-server`,
  `stop-server`, `status-server` for Linux and Windows), `ccc-deploy/bootstrap-local.sh`,
  `ccc-deploy/docker-compose.local.yml`, `ccc-deploy/import-sqlite-to-local.php`.
- **Status:** unclear (no tests; syntax-checked only for the `.sh` files).
- **Test:** 1. `start_server/linux/status-server.sh`. 2. It reports which services run.

### F115. Linux agent package (.deb)
- **What:** CPack `.deb` with the agent, helper, systemd units, default config, postinst/prerm/postrm.
- **Trigger:** `cmake -S agent -B agent/build-rel -DCMAKE_BUILD_TYPE=Release -DXG_BUILD_TESTS=OFF && cmake --build agent/build-rel -j2 && (cd agent/build-rel && cpack)`.
- **Code:** `agent/CMakeLists.txt`, `agent/packaging/`, `installers/linux/*`.
  Uninstall also drops the proxy's interception CA the agent installed (agent Step 41): `prerm` removes the
  "XephyGuard Interception CA" nickname from the NSS databases (`install-browser-ca.sh --remove`, which now also
  takes `CERT NICKNAME`), `postrm` deletes the system copy and runs `update-ca-certificates --fresh`; the Firefox
  policy lists the interception CA's path next to the lab CA's (agent Step 42).
- **Status:** unclear (CI builds it; not built today).
- **Test:** 1. Build it. 2. `sudo apt install ./xephyguard-agent_*.deb` in a VM.

### F116. Windows installer (NSIS)
- **What:** `XephyGuard-Setup-<ver>.exe`: installs agent + helper, service, CA and code-signing cert
  into Root, ACLs, tamper manifest; `/S /KEY=` silent install.
- **Code:** `installers/windows/xephyguard.nsi`, CI job `agent-windows-msvc`, `scripts/sign_binaries.ps1`.
  The uninstaller removes the proxy's interception CA from Root by the thumbprint of the copy the agent kept
  (`%ProgramData%\XephyGuard\interception-ca.crt`), then the copy (agent Step 42).
- **Status:** unclear (never run on real Windows). ⚠SEC gives Users read access to the agent key;
  installs a self-signed cert as a root CA; unsigned build in CI.
- **Test:** only on a Windows VM.

### F117. Fleet deployment (Ansible, GPO)
- **Code:** `installers/ansible/site.yml` + roles, `installers/gpo/README.md`, `new_setup_scripts/windows/deploy-agents.ps1`.
  `deploy-agents.ps1` reads the page and fetches the installer from `https://<ccc>[:-HttpsPort]/downloads`; the
  teacher PC and every student PC accept the CCC certificate only if it chains to the lab CA in
  `server/storage/app/private/ca/ca.crt` and its IP SAN matches (`Enable-XephyLabCaTls` in
  `start_server/windows/_common.ps1`, compiled on the remote PC from the same source); a `-SetupUrl` that is not
  HTTPS gets a warning (server S-74 follow-up).
- **Status:** unclear.
- **Test:** 1. `ansible-playbook -i inventory.ini installers/ansible/site.yml --check`.

### F118. Release script
- **Code:** `scripts/release.sh`, `scripts/gen_analysis_schema.sh` (analysis test schema from migrations).
- **Status:** unclear.
- **Test:** 1. Read the script first; it may build and tag.

### F124. Native CCC installer (no Docker) ⚠SEC
- **What:** installs the CCC in `proxy_only` mode without Docker: preflight checks, `.env` with random
  secrets, DB + migrate + CA + bootstrap, 9 native services, `doctor`; Linux `.deb`, then Windows `.exe`.
  User CLI `xephyguard-server setup|doctor|backup|restore`. Gateway mode is not offered (DECISIONS #34).
- **Code:** `server/app/Console/Commands/PreflightCommand.php`, `server/app/Services/Setup/` (Preflight, Linux/Windows
  HostProbe, EnvWriter, InstallState, InstallLog, InstallFix, MysqlProvisioner), `server/app/Console/Commands/InstallCommand.php`,
  `server/resources/setup/native.env`. `xephyguard:doctor` checks (F4). `ccc-deploy/native/`, `installers/linux-ccc/` (.deb build). `installers/windows-ccc/` (bundle + NSIS).
- **Status:** in progress (docs/plan/ccc-installer.md). `installers/linux-ccc/build-deb.sh` builds
  `xephyguard-server_<ver>_amd64.deb` (pinned MySQL 8.4.13 + 53 wheels, `composer --no-dev`, built web assets, wrapper
  `sudo xephyguard-server setup|doctor`; postinst only creates the `xephyguard` user). Built and its MySQL, Python and
  artisan run from an extracted copy; never installed. `installers/windows-ccc/build-exe.sh` (plan step 5.1) stages
  `dist/xephyguard-server-<ver>-win64/` on Linux: pinned PHP 8.3.37 NTS (+ `php.ini`), nginx 1.30.8, MySQL 8.4.13
  (server + client tools, no debug files), Python 3.13.17 embeddable (`._pth` = stdlib zip, `Lib\site-packages`,
  `..\analysis`, `..\proxy`), 55 win_amd64 wheels, WinSW 2.12.0, vc_redist; staged (613 MB), never run on Windows;
  `installers/windows-ccc/xephyguard-server.nsi` (plan step 5.2) packs it: folder page, lab page (this PC's IPv4
  addresses with their subnet, or typed; lab name), vc_redist, preflight (first install), then `firstrun.ps1` (5.3)
  with input only in environment variables; program dir `Program Files\XephyGuard Server`, data dir
  `ProgramData\XephyGuard Server`; uninstaller stops and deletes the 10 services, removes only staged folders, keeps
  data. Screen gateway (DECISIONS #37): 10th service `xephyguard-screen` (127.0.0.1:8082, nginx `/screen-gw/` as in
  Docker); setup re-runs services, mysql, migrate and start on every run so upgrades pick up new services and
  migrations. Compiles with NSIS 3.09 to `dist/XephyGuard-Server-Setup-<ver>.exe` (143 MB, unsigned); never run on Windows. `installers/windows-ccc/firstrun.ps1` (5.3, staged by
  build-exe.sh): absolute `extension_dir`, data folder created with only SYSTEM + Administrators (an empty folder
  someone else made is replaced, a full one refused, links refused), `xephyguard:install`, firewall rules for
  80/443/8443/8080 + UDP 47474 from the lab subnet only (warns if the firewall is off), lab CA trusted in this PC's
  machine Root store, the 10 services started; never run (no PowerShell here). Start menu (5.4): Dashboard
  (`https://127.0.0.1/`), Start / Stop / Status shortcuts run `xephyguard-server.ps1 start|stop|status` (status =
  service list + `xephyguard:doctor`; relaunches itself elevated through UAC); never run. `php artisan xephyguard:preflight [--data-dir=] [--json]` works
  on Linux (read-only: admin, OS, 64-bit, RAM, disk, ports with owner, Docker/native install, DHCP warning; exit 1
  on any error). Windows probe: not run. `php artisan xephyguard:install --ccc-ip= --lab-subnet= [--lab-name=]
  [--timezone=] [--data-dir=]` part 1 writes `<data-dir>/.env` (0600, proxy_only, random secrets); re-run keeps every
  existing value, only appends missing keys and fills empty secrets; never prints secrets; exit 2 on bad input.
  `--env-only` stops there. Part 2 then runs `database` (MySQL db + user via root over 127.0.0.1; sets
  DB_ROOT_PASSWORD on a fresh empty-root server), `migrate`, `proxy_only` (settings), `ca` (`ca:init`), `bootstrap`;
  finished steps go to `<data-dir>/install-state.json` (0600) and are skipped next run; exit 1 on a failed step.
  Each run appends to `<data-dir>/install.log` (0600, `.env` secrets masked): one line per step, and per error the
  failed step plus a plain-English `Fix:` (MySQL down / wrong password / missing rights, unwritable data folder, CA).
  MySQL step: not run against a real MySQL (SQL unit-tested only).
  `python -m xg_netpolicy.generate` takes its paths from `XG_NET_STATE` when `--state`/`--out` are omitted (output
  beside the state file); `--native` never calls nft or Unbound.
  `python -m xg_netpolicy.launcher [--data-dir=]` is the native proxy service: mitmdump `regular@0.0.0.0:8080`
  plus that generator in one process (`proxy.json` 0600); exits 1 unless `<data-dir>/mitmproxy/mitmproxy-ca.pem`
  holds the lab CA key + certificate. The installer does not create that file or register the service yet. Launcher:
  unit-tested with a stand-in mitmdump only, never run with real mitmproxy or on Windows.
  `ccc-deploy/native/nginx/nginx.conf.in` + `xg-php.conf.in`: native nginx (same :80/:443/:8443 mTLS/127.0.0.1:8000
  rules as Docker, loopback upstreams, client `X-SSL-*`/fingerprint headers emptied, temp + logs in the data dir,
  `/screen-gw/` 404 since there is no native screen gateway). Not rendered by the installer yet.
  `ccc-deploy/native/mysql/my.cnf.in` (MySQL 8.4, 127.0.0.1:3306 only, no X protocol, no file import/export),
  `php/php-fpm.conf.in` and 9 systemd units `systemd/xephyguard-*.service.in` + shared hardening drop-in `xephyguard-.service.d/hardening.conf` (non-root service user,
  read-only system, no capabilities except `CAP_NET_BIND_SERVICE` for nginx, `@system-service` syscalls, mysql/reverb/
  analysis localhost-only by `IPAddressDeny`, `.env` + CA key hidden from services that do not need them);
  placeholders in `ccc-deploy/native/README.md`. Checked with `systemd-analyze verify`/`security --offline` and
  `php-fpm -t` only; never started.
  Windows: 10 WinSW 2.x service files `ccc-deploy/native/winsw/xephyguard-*.xml.in` (same commands; php-cgi on
  127.0.0.1:9000; per-service `NT SERVICE\` logon and ACLs set by the installer; env values inline, analysis XML holds
  its two secrets). Checked with `xmllint` and a sample render only; never run on Windows.
  Install step `services` (first step) renders all of them from `<program-dir>/ccc-deploy/native/` (configs into the
  data dir, Linux `analysis.env` (DB URL, `XG_ANALYSIS_TOKEN`) and `proxy.env` (`XG_INTERNAL_TOKEN`) 0600) and registers + enables the services without starting them: Linux writes
  `/etc/systemd/system/` + `systemctl daemon-reload` / `enable`; Windows copies `<program-dir>/winsw/WinSW-x64.exe` per
  service, `install` if `sc.exe query` fails, then `sc.exe config obj= NT SERVICE\<id>`. Windows services load `.env`
  via `XG_ENV_DIR` (`bootstrap/app.php`). Step `mysql` (MySQL only): creates the writable data folders and hands them to
  the service user (Linux `chown -R -P`; Windows ACLs: plan 5.3), initializes an empty datadir once with
  `--initialize-insecure --init-file` (temporary 0600 file, removed after) that sets DB_ROOT_PASSWORD on root@localhost
  and a new root@127.0.0.1 (skip-name-resolve: TCP logins match only that one), starts xephyguard-mysql, waits 60 s
  for :3306. Step `interception_ca` (DECISIONS #33, plan step 3.6): mitmproxy gets its own self-signed interception
  CA, never the lab CA key: `mitmproxy/mitmproxy-ca.pem` (key + cert, 0600), `mitmproxy-ca-cert.pem` and
  `ca/interception-ca.crt` (published to agents, S-75); P-256, pathlen:0, the CCC IP, `xephyguard-ccc` and `localhost`
  excluded by name constraints (PHP twin of `xg-interception-ca.sh`). Keeps a valid one; replaces the lab-root bundle of
  older native installs on a setup re-run and then restarts xephyguard-proxy. Native doctor check "Proxy interception
  CA" fails while the proxy holds the lab root. Last step `start`: starts all 10 services (Windows `sc.exe start`, "already running" is fine). systemctl / sc.exe / WinSW / mysqld /
  chown faked in tests; never run for real.
- **Test:** 1. `php artisan test --filter=PreflightTest` (8 tests, stub host) and `--filter=HostProbeParseTest` (2).
  2. `--filter=InstallEnvTest` (6 tests, temp dir). 3. `--filter=InstallStepsTest` (5 tests, SQLite, temp dir).
  4. `--filter=InstallLogTest` (3 tests: log masking + 0600, fix messages).
  6. `--filter=NativeServicesTest` (3 tests: render rules, Linux + Windows registration with faked commands).
  5. `python3 -m pytest -q proxy/tests -k "default_paths or native"` (4 tests).
  6. `python3 -m pytest -q proxy/tests/test_launcher.py` (8 tests, temp dir, no mitmproxy needed).
  7. Render the nginx templates with sed into a temp dir with a self-signed cert, then `nginx -t -c` as a non-root user.

### F125. Server control panel (Windows) ⚠SEC
- **What:** a window to maintain the native CCC (like the XAMPP control panel): the 11 services with status light, port,
  Start / Stop, Restart and Logs buttons; Start all / Stop all / Restart all (the last two ask first); Open dashboard;
  Health check (`xephyguard:doctor`); an activity list; a log viewer (last 200 KB of `install.log`, `logs\*.log`,
  `storage\logs\*.log`, optional follow); tray icon (minimize and the window's close button hide to it, with a one-time
  hint; only the tray menu's Exit ends the panel; warns when a service stops by itself).
  Starts and stops in dependency order; stopping one service names the others that stop with it. Exiting the panel
  leaves the server running. Opened from the desktop, the Start menu or the installer's finish page; asks for
  administrator rights through UAC. The F124 Start / Stop / Status shortcuts stay. Classic look (system grey, group
  boxes, ruled service grid with coloured status cells, sunken status bar); **Agent diagnostics** opens the F126 page.
- **Code:** `installers/windows-ccc/xephyguard-control.ps1` (PowerShell 5.1 + WinForms); shortcuts and finish page in
  `xephyguard-server.nsi` (DECISIONS #38).
- **Status:** window run on Windows 11 against an installed server without administrator rights (live status read
  only); start / stop / restart, logs and health check tested with simulated services and a stand-in data folder. Not
  run: elevated start / stop of real services, the real data folder, the shortcuts and finish page (installer not
  rebuilt).
- **Test:** 1. `bash installers/windows-ccc/test.sh`. 2. On an installed server open "XephyGuard Control Panel",
  restart one service, open its Logs, run Health check.

### F126. Agent link diagnostics ⚠SEC
- **What:** admin page **Lab → Diagnostics** (`/debug`, JSON at `/debug.json`) that shows where the agent ↔ CCC round
  trip breaks: the health checks grouped by hop (mTLS :8443, API, jobs, Reverb, PCs); one verdict per PC (first failing
  hop, why, what to do) from heartbeat age, the agent's `realtime` flag, queue depth, helpers, certificate state, clock
  offset and the last 24 h of commands (stuck = `sent` > 30 s, failed, median ack time); a **Ping** button per PC (sends
  the existing `ping` command, audit `pc.debug.ping`); the last 100 commands with a PC / status filter (staff message
  text shown as its length only); where the logs are. Guide: `docs/DEBUGGING.md`. No new data is collected.
- **Code:** `server/app/Services/AgentDiagnostics.php`, `AdminController::debug` / `debugPing`,
  `server/resources/views/admin/debug.blade.php`, routes `admin.debug*`.
- **Status:** working in tests (`AgentDiagnosticsTest`); not tried against real lab PCs.
- **Test:** 1. `php artisan test --filter=AgentDiagnosticsTest`. 2. Stop Reverb, press Ping on an online PC: the command
  stays `sent` and turns `stuck`, the PC shows "Reverb → agent".

### F127. Dashboard look: classic or modern
- **What:** View menu "Classic look" (default) / "Modern look"; the choice is kept per browser (`localStorage xg-skin`).
  Classic = square framed panels, navy title bar, ruled tables, bevelled buttons; Modern = the earlier UI v2 look. Both
  work with the light / dark / system theme. Style only: no page or feature differs between them.
- **Code:** `server/public/css/xg.css` (classic block scoped to `html[data-skin="classic"]`), `server/public/js/theme.js`,
  `Alpine.store('skin')` in `server/public/js/app.js`, View menu in `layouts/app.blade.php`.
- **Status:** menu items checked in tests (`AgentDiagnosticsTest`); not looked at in a browser yet.

---

## 20. Evaluation tools

### F119. Red-team harness
- **What:** runs scripted bypass attempts (`eval/scenarios/linux.yaml`, `windows.yaml`) against a PC
  and checks the CCC caught them.
- **Trigger:** `python eval/harness/redteam.py --scenarios … --api … --token …`.
  `run` writes `results.csv` after every scenario and runs the scenario's `cleanup` in `finally` (also on Ctrl-C
  or a crash; a failing cleanup is printed, not fatal). A CCC poll is tried 3 times; if it still fails the
  scenario is recorded as `error` with the reason and the run goes on; errors are not attempts, so they are left
  out of the bypass rate and counted under `errors` in the summary (eval Step 1, I-EVAL-4).
  Scenarios that change the PC (`destructive: true`: clock, `/etc/hosts`, agent service, tun device; Windows:
  stopping the agent) run only with `--allow-destructive`; their `save` command runs first and its value fills
  `@SAVED@` (plain tokens only) and `@ELAPSED_S@` in the cleanup; no saved value, no attack (eval Step 2, I-EVAL-5).
  Before any scenario a preflight asks the CCC about the PC: unknown, not enrolled, not in a Test session, an older
  server that does not report the mode, or no answer: `run` stops with exit 2 and says why, unless `--force`;
  either way `<out>/preflight.json` records what the CCC said (eval Step 3, I-EVAL-6).
  `record` with an unknown scenario id (a typo) or no `results.csv` exits 1 and changes nothing; `results.csv`
  always has the full header, so an empty run loads back empty (eval Step 7, I-EVAL-17).
  Allowlist red team (F135 Step 10, `eval/scenarios/allowlist.yaml`): a scenario may differ per network mode
  (`modes.proxy_only` overrides `run` / `blocked_if` / `expect` / ...; `--net-mode`, default the mode the CCC
  reports, recorded in `preflight.json`), `@PROXY@` is filled from `--proxy HOST:PORT` (skipped without it), and a
  file with `session: allowlist` makes the preflight want a Test or Practice session in which the CCC reports the
  PC on an allowlist. `eval/harness/allowlist_tally.py` counts a live run's refusals (docs/plan/allowlist-redteam.md).
- **Status:** working (`eval/tests/test_harness.py`, 34 tests: scenario files, matching, tables, `record`, and `run`
  with a fake SSH and fake CCC answers, also over HTTP against a local fake CCC; the allowlist cases, per-mode runs
  and the allowlist preflight; `eval/tests/test_allowlist_tally.py`, 19 tests). Not run on a lab PC for allowlists.
- **Test:** 1. `python3 -m pytest -q eval/tests`.

### F120. Load simulator (fake agents)
- **Trigger:** `python eval/simulator/fake_agents.py --ccc … --n 50 --minutes 5 --key … --ca …`.
  Each virtual PC keeps its event counter in `<workdir>/pcNNN/seq.json` next to `creds.json`, so a second run
  with the same enrolled PCs continues the sequence the server de-duplicates on; every batch ack is read back
  (`ack_seq`), the JSON reports `events_sent`, `events_stored`, `events_dropped`, and any dropped event fails
  the run (exit 1). A server that is ahead (lost counter) moves the counter up to it (eval Step 4, I-EVAL-2).
  It also fails when more than 1 % of the requests failed (`error_rate` in the JSON), however fast the rest
  were, and on no successful request; the JSON lists every reason in `failed` and sets `passed` (eval Step 5,
  I-EVAL-3 part 1). The latency is still the POST response time, not dashboard delivery (Step 24).
- **Status:** unclear (counter and read-back covered by `eval/tests/test_simulator.py` with a fake server;
  never run against a CCC). Heavy: do not run large `--n` on the 8 GB machine.
- **Test:** 1. `--n 2 --minutes 1` against a local CCC.

### F121. Metrics export
- **Trigger:** `python eval/export/metrics.py --db … --labels … --out …`.
- **Status:** unclear.

### F122. Agent overhead and live Google check
- **Code:** `eval/harness/agent_overhead.sh`, `eval/live_checks/google_ai_overview.py`.
- **Status:** unclear (needs a real PC / internet).

---

## 21. LMS exams

Exams in the browser on the CCC (`server/app/Lms`, namespace `App\Lms`, plan `docs/plan/LMS_PLAN.md`, DECISIONS #39).
What the exam editor records, who sees it and for how long: `docs/ETHICS.md` "LMS exams". Teacher = `assistant` and
up (route group `role:assistant,instructor`); staff reach it from **Session → Exams** and the rail. Students use
`/lms/login`. Tables `lms_exams`, `lms_questions`, `lms_options`, `lms_test_cases`, `lms_attempts`, `lms_answers`,
`lms_attempt_events`, `lms_runs`. Common status: the 81 `Lms*` tests pass (SQLite, Piston faked); never run on
MySQL, against a real Piston container or in a real lab exam.

### F128. Student exam sign-in ⚠PRIV
- **What:** `/lms/login`: open exam + the exam's PIN (stored as a hash) + a roll number. Per exam (**Who can sign
  in**, F129): *roster* = a roster `student_number` only; *open* (the form's default for new exams) = any roll the
  student types (letters, digits, space . _ - /; trimmed, spaces collapsed, upper-cased), linked to the roster
  student when it matches, nothing added to the roster. In an open exam a roll re-enters only from the address it
  started on; another PC is refused ("ask your teacher", audited `lms.login.refused`) until the teacher uses **Move
  to another PC** (F133); then the next PC takes the attempt over and the old PC's session ends. Failures throttled
  5 per 5 min per exam and PC address (not per number, the PIN is shared); unknown number and wrong PIN answer alike.
  Draft, closed and not-yet-started exams refused. Once the exam's time is over (start + duration) a roll with no
  attempt is refused ("This exam has ended"); a roll that already started may still sign back in. The page lists open
  exams newest first and hides one whose time is over unless a late starter is still writing it (so an old exam left
  open cannot be picked by mistake). One attempt per student and exam: the first entry sets
  `deadline_at` (server time, entry + duration) and the PC (`pcs.ip` = request address); a later entry re-enters the
  same attempt. Every entry audited (`lms.login` with roll, student, PC and address). No student account: the session
  holds the one attempt (`lms.attempt_id`, set after a session id change), so it never reaches a staff route;
  `lms.student` middleware admits only that attempt (a URL naming another attempt: 403). The page
  shows the LMS student notice (ETHICS "LMS exams") and, for an exam whose start time is still ahead, a countdown
  from the server's seconds (`js/lms-time.js`); signing in early is refused with the minutes left.
- **Code:** `Lms/Http/Controllers/StudentAuthController.php`, `Lms/Http/Middleware/EnsureStudentAttempt.php`,
  `Attempt::enter`, `resources/views/lms/login.blade.php`, `App\Lms\LmsNotice`.
- **Status:** working in tests (`LmsStudentLoginTest` 14, `LmsOpenSignInTest` 8).
- **Test:** 1. Open an exam with a PIN. 2. On a lab PC sign in with a roster number: the exam opens; a wrong PIN five
  times locks that PC out for 5 min.

### F129. Exam builder
- **What:** `/lms/exams`: create an exam (type `mcq` or `code`, fixed while it has no questions), title, optional lab
  session, start time, duration, PIN, paste policy (`allow_log` / `block_log`), shuffle, negative mark, language
  choice and allowed languages; questions (body, points, language, starter code), MCQ options (exactly one correct,
  2+ to open), code test cases (stdin, expected stdout, points, hidden). One **Save all** for the page. Questions are
  editable only in a draft nobody has entered; shuffle, negative mark and who can sign in freeze at the first entry; an exam with
  attempts cannot be deleted (close it). Every change audited (`lms.exam|question|option|test_case.create|update|delete`;
  the PIN never logged). **Start now** (`POST /lms/exams/{exam}/start`, exam page and exam list): students may sign in
  at once whatever start time was set; a draft is opened with the usual checks, a closed exam is refused; audited
  `lms.exam.start` with the previous status and start time. A start time still ahead shows a countdown on the exam
  page and list. The start time is typed in the lab timezone (Settings); the form warns when the computer's timezone
  differs. An exam opened with an empty start time records the moment it opened, so its end (start + duration) is
  known; an open exam past its end shows "Time over: no new sign-ins". Setting an exam to **Closed** submits and
  grades every attempt still being written (audited `lms.submit` by=teacher), after a confirm that says how many
  students are writing.
- **Code:** `ExamController`, `QuestionController`, `OptionController`, `TestCaseController`,
  `resources/views/lms/manage/{index,show,_settings,_question}.blade.php`, `public/js/lms-builder.js`.
- **Status:** working in tests (`LmsExamBuilderTest` 11, `LmsQuestionWithChildrenTest` 4, `LmsExamTypeTest` 6); page
  rendered in headless Chrome, Save all and Start now not used by hand.
- **Test:** 1. Create an MCQ exam with two questions. 2. Open it. 3. Editing a question after a student entered is
  refused.

### F130. MCQ paper and auto-submit
- **What:** `/lms/exam`: questions in a per-student order (seed = attempt id, stable on reload), autosave per answer
  (`POST /lms/attempts/{a}/answers`), countdown from the server deadline, auto-submit at the deadline. Answers refused
  from `deadline_at` on or once submitted (409), while locked (423). Auto-grade: points of correct answers minus the
  negative mark per wrong one, total never below 0. The scheduler submits overdue attempts every minute
  (`xg-lms-autosubmit` in `routes/console.php`).
- **Code:** `StudentExamController`, `Services/ExamPaper.php`, `Services/AttemptSubmitter.php`, `public/js/lms-exam.js`,
  `resources/views/lms/exam.blade.php`.
- **Status:** working in tests (`LmsMcqExamTest`, 12).
- **Test:** 1. Sign in, answer, reload: the answers and order stay. 2. Let the time run out: the paper is submitted
  and graded.

### F131. Code editor with edit record and paste capture ⚠PRIV
- **What:** code exams open a full-window IDE: one tab per question, Monaco editor (bundled by Vite, no CDN; no
  suggestions, context menu or F1 palette), language picker when allowed (`POST /lms/attempts/{a}/language`), stdin
  and output panes. Every change is recorded as ops `{at, del, ins, kind}`; the visible editor emits one tick per
  second, sent every 5 s (1 s in the last 30 s) to `POST /lms/attempts/{a}/events` (format: PROTOCOL.md "LMS exam
  editor"). Pastes and drops are recorded with their **full text**; `block_log` refuses the paste and still records
  it. The server replays the ops onto its copy of the code, checks the hash chain, and stores flags (`seq_gap`,
  `hash_mismatch`, `bad_op`, `doc_mismatch`, `bulk_insert` > 15 non-blank chars without a paste record,
  `paste_not_blocked`) for staff only; the browser is never told. A reload continues from the server's code.
  Recording only inside the exam editor (ETHICS "LMS exams").
- **Code:** `resources/js/lms/editor.js` (+ `sha256.js`), `resources/views/lms/_ide.blade.php`,
  `EditorEventController`, `Services/EditorReplay.php`.
- **Status:** working in tests (`LmsEditorEventsTest`, 11); IDE page rendered in headless Chrome; the Monaco editor not
  yet used by hand in a real browser.
- **Test:** 1. In a code exam type, paste 20 characters, wait 5 s. 2. The review page (F134) shows the paste with its
  text; typing the same text by hand shows no flag.

### F132. Code runner (Piston) ⚠SEC
- **What:** `POST /lms/attempts/{a}/run` (Run / Ctrl+Enter) runs the student's code with their stdin **on the CCC**,
  never on the lab PC, in the `piston` Docker service on `127.0.0.1:2000` (jobs without network, `PISTON_*` limits).
  Per run: CPU 3 s, wall 5 s, 256 MB, 64 processes, 64 KB per output stream (compile 10 s / 512 MB). Own attempt and
  a code question of its exam only; refused while locked (423), after submit or deadline (409), more than once per
  3 s (429 + `Retry-After`); 8 runs at once (cache-lock slots), a ninth waits up to `XG_PISTON_WAIT` s, then 503.
  Every run that reached the runner is stored in `lms_runs` (`kind=student`, code SHA-256, stdin, output, status).
  Languages C, C++ (gcc 10.2.0), Python 3.12.0, Java 15.0.2, installed by `ccc-deploy/bin/xg-piston-packages.sh`;
  `xephyguard-ccc doctor` checks them. Docker install only: the native install (F124) has no runner.
- **Code:** `CodeRunController`, `Services/PistonClient.php`, `Services/RunnerSlots.php`, `piston` in
  `ccc-deploy/docker-compose*.yml`, `config/xephyguard.php` `piston_*`.
- **Status:** working in tests against a faked Piston API (`LmsCodeRunTest`, 10); not run against a real Piston
  container.
- **Test:** 1. `sudo bash ccc-deploy/bin/xg-piston-packages.sh`. 2. In a code exam run `print(input())` with input
  `hi`: output `hi`. 3. Run `while True: pass`: a time-limit status after about 3 s.

### F133. Teacher live control
- **What:** `/lms/exams/{exam}/live` (+ `live.json`, polled every 5 s): every student who entered, with PC, state,
  time left, last activity, paste count and flags by kind. Lock / unlock, extend time (1–240 min) and force submit,
  for one student (`attempt_id`) or everyone still writing; submitted attempts are never touched; each change audited
  per attempt (`lms.attempt.lock|unlock|extend`, `lms.submit` by=teacher). Extending everyone (live view **Extend
  all**, or **Extend time** on the exam page while it is open, at any time) makes the whole exam longer: the duration
  grows by the minutes (at most 720 in all), so the exam ends later and students who sign in afterwards get the time
  too, plus every attempt still being written (`lms.exam.extend` with the old and new duration). An attempt that was
  already submitted is not reopened. Open exams: **Move to another PC**
  (`POST /lms/exams/{exam}/move`, one attempt) frees the roll from its PC (`lms.attempt.move`). Rows show the roll,
  the roster name when linked, and the PC (or its address when the CCC does not know it). While locked the server refuses answers,
  events, runs, language changes and the student's own submit (423); a lock does not stop the clock. Changes pushed as
  `attempt.changed` on `private-lms.attempt.{id}` (student, signed at `POST /lms/broadcasting/auth`) and
  `private-lms.exam.{id}` (staff; the student channel is signed by the student endpoint only); the student page also polls `GET /lms/attempts/{a}/state`. A failed push never
  fails the action.
- **Code:** `LiveController`, `Services/AttemptControl.php`, `Events/AttemptChanged.php`, `StudentBroadcastController`,
  `routes/channels.php`, `public/js/lms-live.js`, `resources/views/lms/manage/live.blade.php`, `lms/_lock.blade.php`.
- **Status:** working in tests (`LmsLiveControlTest`, 11); not run with Reverb in a browser.
- **Test:** 1. Two students in an exam. 2. Lock one: their page shows the lock within 5 s and a run is refused.
  3. Extend everyone by 5 min: both timers move, and the exam page shows the later end.

### F134. Grading, results, review and CSV
- **What:** code exams are graded by the `GradeAttempt` job on submit and on **Grade again**: every test case
  (hidden too) runs the submitted code through Piston (`lms_runs.kind=grade`); a case passes when the run ends `ok`
  and the output matches after CRLF→LF, trailing spaces/tabs per line and trailing blank lines are ignored
  (`OutputMatch`); a question scores the sum of its passing cases' points. The job is unique per attempt, works in
  50 s slices that resume, retries a down runner for 30 min, then sets `lms_attempts.grade_error`; a failed dispatch
  never fails the submit. Pages: `/lms/exams/{exam}/results` (automatic, teacher and final score, grading state),
  `results.csv` (fixed columns + `q1..qN` + pastes, flags, comment; cells starting with `= + - @` get a leading `'`),
  `/lms/exams/{exam}/review/{attempt}` (answers, test-case results, final code with lines traced from pastes, replay
  slider over the recorded edits, paste list with text, runs, flags, and the student's XephyGuard alerts of the same
  PC in the exam's lab session, else between start and submit). Teacher score + comment (`POST …/score`) wins over the
  automatic one; clearing it restores it. Integrity flags never change a score. Audited: `lms.review.view` (every
  view), `lms.score.override` (without the comment text), `lms.export_csv`, `lms.grade.again`.
- **Code:** `ResultsController`, `Jobs/GradeAttempt.php`, `Services/{CodeGrader,OutputMatch,AttemptReview}.php`,
  `public/js/lms-review.js`, `resources/views/lms/manage/{results,review}.blade.php`.
- **Status:** working in tests (`LmsGradingTest`, 13); pages not yet opened in a browser.
- **Test:** 1. Submit a code exam with one passing and one failing test case. 2. Results shows the points of the
  passing case. 3. Override with 5 and a comment: the CSV has 5 as the final score.

### F136. Native Windows code runner (planned) ⚠SEC
- **What:** the code runner for the native Windows CCC (F124), so F132 Run and F134 grading work without Docker:
  service `xephyguard-runner` on `127.0.0.1:2000` with Piston's `POST /api/v2/execute`. Each job runs in an LPAC
  AppContainer (capability `registryRead` only, registered profile, one container SID per slot) inside a job object
  (memory, processes, UI); the runner enforces CPU time by polling the job every 50 ms; processes start detached and
  cannot create child processes; the wall clock starts after launch. Languages from bundled toolchains: C / C++
  (MinGW-w64 gcc / g++, static), Python (embeddable), Java (Temurin JDK). Grading normalizes CRLF. Linux keeps
  Piston (Docker install). DECISIONS #41, THREAT_MODEL #54.
- **Code:** none in the repo yet; plan `docs/plan/ccc-installer.md` Phase 5R.
- **Status:** planned. A spike outside the repo passed 21/21 tests; Windows Defender scans each new .exe for about
  2.8 s; the Windows job CPU limit is imprecise (hence the 50 ms poll). Not built, never run as a service.
- **Test:** (after Phase 5R) 1. On the native Windows CCC, in a code exam run C, C++, Python and Java programs that
  print their input `hi`: output `hi`. 2. Run `while True: pass`: a time-limit status after about 3 s. 3. A program
  that opens a socket to 127.0.0.1:3306 or reads the data folder's `.env` fails.

---

## Environment variables

### Server (`server/.env`, Docker `ccc-deploy/.env`)
| Variable | Default | Used for |
|---|---|---|
| `APP_KEY` | — (required) | encryption; tests fail without it |
| `APP_ENV`, `APP_DEBUG`, `APP_URL`, `APP_NAME`, `APP_TIMEZONE`, `APP_LOCALE` | Laravel defaults | app basics |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_URL` | sqlite | database (MySQL 8.4 in Docker) |
| `DB_ROOT_PASSWORD` | — | MySQL container root |
| `SESSION_DRIVER`, `SESSION_SECURE_COOKIE`, `CACHE_STORE`, `QUEUE_CONNECTION`, `BROADCAST_CONNECTION`, `LOG_CHANNEL` | Laravel defaults | sessions, cache, queue, broadcasting |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`, `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` (+ rate-limit/scaling options) | port 443/8080 | WebSocket server (dev: 8081) |
| `XG_LAB_NAME` | Computer Lab | default lab name |
| `XG_CCC_IP` | 127.0.0.1 | CCC address on the lab LAN |
| `XG_LAB_SUBNET` | 192.168.10.0/24 | lab subnet |
| `XG_NETWORK_MODE` | gateway | `gateway` or `proxy_only` |
| `XG_LAN_IF`, `XG_WAN_IF` | lan0, wan0 | gateway interfaces |
| `XG_PROXY_PORT` | 8080 | proxy port |
| `XG_AGENT_PORT` | 8443 | mTLS agent endpoint |
| `XG_AGENT_CERT_DAYS` | 825 | agent cert lifetime |
| `XG_AGENT_RATE` | 120 | agent API rate limit |
| `XG_HEARTBEAT_TIMEOUT` | 45 | seconds until silent |
| `XG_RETENTION_RAW_DAYS`, `XG_RETENTION_REPORT_DAYS` | 140, 1825 | initial retention |
| `XG_CA_DIR` | storage/app/private/ca | CA files |
| `XG_DATA_DIR` | ../data | signatures and blocklists |
| `XG_NET_STATE` | storage/app/net/state.json | network state file; `xg_netpolicy` default (else /var/lib/xephyguard/net/state.json) |
| `XG_DISCOVERY_PORT` | 47474 | UDP discovery |
| `XG_ANALYSIS_URL` | http://analysis:8090 | scoring service |
| `XG_INTERNAL_TOKEN` | — | proxy → CCC internal API |
| `XG_ANALYSIS_TOKEN` | — | CCC → analysis `/score` only; ≥ 16 chars, must differ from `XG_INTERNAL_TOKEN` |
| `XG_INTERNAL_URL` | http://app | where the proxy posts net events |
| `XG_DEPLOY`, `XG_VERSION`, `XG_SCORING_V` | — | deploy mode, image tag, scoring version |
| `XG_PISTON_URL` | http://127.0.0.1:2000 | LMS code runner (F132); loopback only |
| `XG_PISTON_WAIT` | 20 | seconds a run waits for a free runner slot before "runner busy" |
| `XG_PISTON_IMAGE` (compose only) | ghcr.io/engineer-man/piston:latest | Piston image; pin a digest for a fixed lab build |
| `SCREEN_GATEWAY_URL`, `SCREEN_GATEWAY_PORT` (8082), `SCREEN_GATEWAY_PATH` (/screen-gw) | | where browsers and agents reach the gateway |
| `SCREEN_GATEWAY_SECRET` | — | JWT signing secret (shared with the gateway) |
| `SCREEN_GATEWAY_AGENT_SECRET` | — | shared token for screen agents |
| `SCREEN_GATEWAY_ISSUER`, `SCREEN_GATEWAY_AUDIENCE`, `SCREEN_GATEWAY_TTL` (30) | | JWT claims and lease |
| `AWS_*`, `POSTMARK_API_KEY`, `RESEND_API_KEY`, `SLACK_*`, `REDIS_*` | — | Laravel boilerplate; **not used** by any XephyGuard feature |

### Screen gateway (Go)
`SCREEN_GATEWAY_ADDR` (:8082), `SCREEN_GATEWAY_SECRET`, `SCREEN_GATEWAY_AGENT_SECRET`,
`SCREEN_GATEWAY_ISSUER`, `SCREEN_GATEWAY_AUDIENCE`, `SCREEN_GATEWAY_DEV_INSECURE` (false; never in production).

### Agent and helper
`XG_CCC_HOST`, `XG_HTTP_PORT`, `XG_SCREEN_ENABLE` (override `agent.toml`); `XG_IPC_ALLOW_ANY=1` (dev only: any local user may talk to the
agent IPC); reads `DISPLAY`, `XDG_SESSION_TYPE`, `DBUS_SESSION_BUS_ADDRESS`, `NOTIFY_SOCKET`, `WATCHDOG_USEC`.

### Python services
`XG_DB_URL` (required), `XG_ALLOW_SQLITE` (dev only), `XG_DATA_DIR` (default repo `data/`), `XG_ANALYSIS_BIND` (default 127.0.0.1), `XG_ANALYSIS_PORT`, `XG_ANALYSIS_TOKEN` (analysis); `XG_DISCOVERY_PORT`, `XG_CCC_IP`, `XG_AGENT_PORT`,
`XG_CA_DIR`, `XG_LAB_NAME` (discovery); `XG_INTERNAL_TOKEN`, `XG_NETWORK_MODE` (proxy).

---

## Config options

### Agent `agent.toml` (default: `installers/linux/agent.toml.default`)
| Section | Keys |
|---|---|
| `[ccc]` | `host`, `api_port` (8443), `http_port`, `discovery_port`, `ca_fingerprint` |
| `[identity]` | `pc_id`, `token`, `enrollment_id`, `poll_token` (written by enroll) |
| `[paths]` | `data_dir`, `log_dir`, `ca_file`, `cert_file`, `key_file`, `helper`, `manifest`, `ipc` |
| `[screen]` | `enabled`, `port` (8082), `path`, `tls` (**false** by default), `token` |
| `[logging]` | `level` |

### Profile / policy fields (sent to agents, edited on `/profiles`)
- `mode`: `always_on`, `practice`, `test`.
- `collect`: `processes`, `ports`, `extensions`, `network`, `devices`, `artifacts` (default on);
  `window`, `clipboard`, `keys`, `files`, `gpu` (default off in code, but turned on by the built-in
  profiles).
- `intervals`: `heartbeat_s`, `process_scan_s`, `snapshot_s`, `port_scan_s`, `extension_scan_s`,
  `artifact_scan_s`, `gpu_sample_s`, `keystats_window_s`, `integrity_check_s`.
- `actions`: `alert`, `warn`, `log`, `kill`, `isolate`; `kill_exempt`; `disabled_rules`.
- `title_capture`: `off`, `app_only`, `full`.
- Proxy/browser: `proxy_mode`, `proxy_pac_url`, `suppress_ai_overview`, `google_search_url`,
  `google_udm14`.
- Other: `work_dirs`, `notice_text`, `session_id`, `signatures_version`, screen config.
- Not sent to agents (CCC network layers only): `network.allowlist.templates` (F135, allowlist template slugs;
  Test and Practice profiles only); a profile that picks one makes `network_lock` `strict` (proxy_only, in a session).

### CCC settings (`settings` table, edited on `/settings`)
`lab_name`, `network_mode`, `ccc_ip`, `retention_days_raw`, `retention_days_reports`, `notice_text`,
`paste_alert_chars`, `timezone`, `title_capture_always_on`, `title_capture_practice`,
`title_capture_test`, `log_urls`, `inspect_hosts`, `google_hide_selectors` (both stored only
when they differ from `data/network/proxy.yaml`), search
template URL; plus internal keys `shared_clipboard`, `shared_clipboard_at`, `shared_clipboard_history`,
pseudonymisation flag.

### Server config files
`server/config/xephyguard.php` (all `XG_*` above), `server/config/services.php` (`screen_gateway`),
`server/config/reverb.php`, `server/phpunit.xml` (test env: SQLite in memory).

### Data files
`data/blocklists/*.txt` (`ai_domains`, `ide_ai_backends`, `marketplaces`, `doh_dot`, `doh_ips`,
`vpn_proxy`), `data/signatures/*.yaml` (`processes`, `extensions`, `ports`, `artifacts`,
`adapters`, `devices`).

---

## Third-party integrations

| Integration | Where | Purpose |
|---|---|---|
| Laravel 13 + Reverb (Pusher protocol), Laravel Echo + pusher-js, Alpine.js, Tailwind, Vite | server | web app, live updates, UI |
| barryvdh/laravel-dompdf | server | PDF reports |
| firebase/php-jwt | server | screen view tokens |
| symfony/yaml | server | reading `data/signatures` |
| MySQL 8.4 (SQLite for dev/tests) | server | database |
| OpenSSL (PHP ext and libssl 3) | server, agent | CA, mTLS, bundle signing |
| nginx | ccc-deploy | TLS termination, mTLS on :8443, Reverb proxy |
| mitmproxy ≥ 11 | proxy | SNI blocking, selective inspection, Google rewrite |
| Unbound | proxy | DNS sinkhole with per-PC views |
| nftables | proxy, agent (Linux) | gateway rules, PC isolation |
| pandas, numpy, scikit-learn, pymysql | analysis | scoring, Isolation Forest (pyarrow removed, ccc-installer step 0.2) |
| Go: coder/websocket, golang-jwt/jwt v5 | screen gateway | WebSocket relay, JWT check |
| SQLite3, nlohmann/json, toml++, Catch2 | agent | event queue, JSON, config, tests |
| X11 (Xfixes, XShm, XDamage, XRandR), evdev, systemd, D-Bus | agent (Linux) | window, input, capture, service |
| WinHTTP, GDI/DXGI, Windows Registry, Windows Firewall, `SIO_RCVALL` | agent (Windows) | stream client, capture, policies, isolation, packet capture |
| Chromium/Edge/Firefox enterprise policies | installers, agent | CA trust, PAC, AI Overview suppression |
| Google Search (`udm=14`) | proxy, agent | AI Overview suppression (external site behaviour) |
| Docker / Docker Compose, NSIS, CPack, Ansible, GPO, GitHub Actions | deploy, CI | packaging and rollout |
| Piston (engineer-man, Docker image; isolate sandbox) | ccc-deploy, server | LMS code runner on the CCC (F132) |
| Monaco editor (bundled by Vite) | server | LMS exam code editor (F131) |

**No outbound integrations**: no email, SMS, Slack or cloud APIs are called. The CCC's only outbound HTTP
calls go to its own services on the same host: the analysis service (`AnalysisClient`) and the LMS code
runner (`PistonClient`, 127.0.0.1:2000).

---

## Database tables

From `server/database/migrations/`.

| Table | Holds |
|---|---|
| `labs` | the lab (name, CCC IP, enrollment key, auto-approve flag and MAC list) |
| `seats` | seat map positions |
| `pcs` | enrolled PCs (name, hostname, MACs, machine_uid, OS, IP, status, live score, retired_at) |
| `enrollments` | enrollment requests (CSR, poll token, status) |
| `agents` | agent credentials per PC (token, cert fingerprint, last_seq, revoked_at) |
| `commands` | commands sent to PCs and their results |
| `profiles` | monitoring/blocking profiles |
| `lab_sessions` | sessions (profile, started_by, start/stop) |
| `session_pcs` | PCs in a session (student, override) |
| `timetable_entries` | scheduled sessions |
| `rules` | detection rules |
| `blocklist_entries` | blocked domains/paths by group |
| `allowlist_templates`, `allowlist_entries` | allowlist templates and their allowed domains (F135, planned; not purged) |
| `signature_versions` | signed bundles and which is active |
| `events` | raw agent events (purged after `retention_days_raw`) |
| `alerts` | alerts with severity, reasons, acknowledgement |
| `alert_snapshots` | context frozen when an alert is raised (canonical JSON + sha256, F123; raw retention) |
| `key_stats` | keystroke timing windows |
| `paste_events` | paste features |
| `net_events` | proxy/DNS observations |
| `scores` | per-student scores and reasons |
| `reports` | generated reports |
| `screen_view_audits` | who watched which screen, when |
| `evidence_captures` | stored screenshot evidence (file path, note) |
| `students` | roster |
| `student_pc_assignments` | which student sat at which PC |
| `consents` | research consent |
| `users` | staff accounts and roles |
| `audit_log` | staff actions (append-only) |
| `settings` | key/value settings (JSON) |
| `lms_exams`, `lms_questions`, `lms_options`, `lms_test_cases` | LMS exam content (F129; not purged) |
| `lms_attempts`, `lms_answers` | one attempt per roll and exam (roster student when linked, entry address), answers, final code, scores, comment (report retention) |
| `lms_attempt_events` | exam editor ticks, pastes with text, replay flags (raw retention, F131) |
| `lms_runs` | student and grading runs: stdin, output, status (raw retention, F132, F134) |
| `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` | Laravel framework tables |

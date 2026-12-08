# XephyGuard

Controls and observes AI use on university lab computers while leaving students free to browse and
learn. One central computer (the **CCC**) manages every lab PC over the lab network: it blocks AI
services during tests, detects what cannot be blocked, and produces explainable, privacy-preserving
reports and research data. Specification: [project spec](misc/docs/XephyGUARD_PROJECT_SPEC.md).

```
 lab PCs (Windows / Linux)                         CCC (Ubuntu, Docker Compose, host network)
 ┌──────────────────────────┐   TLS 1.3 mTLS :8443  ┌─────────────────────────────────────────────┐
 │ xephyguard-agent (root)  │──── events (HTTPS) ──▶│ nginx ─▶ Laravel 13 (API, dashboard, jobs)  │
 │  processes, ports, nets, │◀── commands (Reverb)──│          Reverb (WebSocket)  MySQL          │
 │  devices, extensions,    │                       │ analysis (Python: features, scores)         │
 │  models, files, tamper   │   all web traffic     │ netpolicy: Unbound DNS views per PC         │
 │ xephyguard-helper (user) │──── via PAC proxy ───▶│ proxy: mitmproxy (SNI filter, udm=14)       │
 │  window, clipboard size, │                       │ discovery (UDP 47474)                       │
 │  indicator, notices      │                       └─────────────────────────────────────────────┘
 └──────────────────────────┘                          ▲ instructor / assistant browser (HTTPS)
```

## Run and build
| What | Command |
|---|---|
| Run the server (Linux, Docker) | `./run-server.sh`, then `stop`, `restart` or `status` |
| Build the Linux agent `.deb` | `./build-linux.sh` |
| Build the server `.deb` / Windows `.exe` | `./build-linux.sh server <version>` / `./build-linux.sh server-windows <version>` |
| Build the Windows agent installer (on Windows) | `powershell -ExecutionPolicy Bypass -File build-windows.ps1` |

Finished installers are in `misc/dist/` (not in git).

## Repository
| Path | What |
|---|---|
| `server/` | Laravel 13 CCC: agent API, dashboard, Reverb channels, scheduler, reports |
| `agent/` | C++20 agent + session helper: platform-independent core, Linux and Windows adapters, tests, CPack |
| `screen/` | live screen view: C++ screen capture (built into the agent), Go gateway, browser viewer |
| `data/` | seed signatures (YAML) and blocklists — never hard-coded in the agent |
| `proxy/` | mitmproxy addon, DNS policy generator (`xg_netpolicy`), Unbound template, proxy_only nftables input filter |
| `analysis/` | Python scoring service (v1 explainable rules, v2 Isolation Forest) |
| `scripts/` | helpers behind the commands above (`scripts/server/`), signature compiler, release and signing |
| `misc/` | everything else, see below |

Inside `misc/`, **needed to run or build** (do not delete):

| Path | What |
|---|---|
| `misc/ccc-deploy/` | Docker Compose stack, native systemd/WinSW/nginx/MySQL templates, `install.sh`, `xephyguard-ccc` admin CLI |
| `misc/installers/` | agent + native CCC `.deb` and Windows NSIS `.exe` installers, Ansible role, GPO notes, browser policies |
| `misc/runner/` | Go native Windows code runner (`xephyguard-runner`, LPAC AppContainer + Job Object sandbox for LMS exams) |

Not needed to run or build: `misc/docs/`, `misc/eval/` (red-team harness, load simulator), `misc/branding/`, other setup scripts.

Comments in the code that mention `docs/...`, `eval/...`, `ccc-deploy/...` or `installers/...` mean the folder in `misc/`; `xephyguard-screen` is the old name of `screen/`.

## Lab setup
**Complete lab setup (server, installers, Linux and Windows PCs, acceptance test):
[guide_setup.md](misc/guide_setup.md).**

1. **CCC:** `sudo ./misc/ccc-deploy/install.sh` on Ubuntu Server with one NIC on the lab LAN (proxy_only) → open `https://<ccc>/` →
   setup wizard → `sudo xephyguard-ccc doctor`. ([guide](misc/docs/SETUP_CCC.md))
   Running natively without Docker (`.deb` / `.exe` Setup E, or Windows via WSL2): [RUNNING_THE_SERVER.md](misc/docs/RUNNING_THE_SERVER.md).
2. **Lab PCs:** dashboard → *Add a PC* → run the one-liner (Linux) or the installer (Windows) → click
   **Approve**. ([Linux](misc/docs/SETUP_LINUX_PC.md), [Windows](misc/docs/SETUP_WINDOWS_PC.md))
3. **Sessions:** start one from the live view or let the timetable do it.
   ([lab-assistant guide](misc/docs/LAB_ASSISTANT_GUIDE.md))

## Status
| Component | State |
|---|---|
| Agent core + Linux adapters | implemented; 24 unit-test cases; live end-to-end tested against the CCC (native and containerized) |
| Windows adapters, service, helper, installer | implemented; compile-checked only — **run [the checklist](misc/docs/WINDOWS_TEST_CHECKLIST.md) on real Windows** |
| CCC server + dashboard | implemented; 496 PHPUnit tests pass on SQLite (incl. LMS exams, setup, backup/restore); MySQL live backup/restore not run |
| Native CCC installers (`.deb` / `.exe`, Setup E) | Ubuntu `.deb` built and VM-tested (install, `doctor`, agent enrollment, `proxy_only` AI blocking); Windows `.exe` NSIS compiles and `misc/runner/` passed unit + Windows LPAC tests (14/14 non-admin live check on Win 11), full `.exe` install/uninstall and Session 0 `NT SERVICE\xephyguard-runner` not yet run on Windows 10/11 |
| Network layers (DNS, proxy, nftables input filter) | implemented; 15 tests incl. mitmproxy addon; configs validated in containers |
| Analysis + research export | implemented; 7 tests on the real schema; verified against MySQL 8.4 |
| Docker stack | all 5 images build; app (nginx + php-fpm + MySQL 8.4 + Reverb + worker), analysis, DNS/nftables and proxy containers smoke-tested on an isolated Docker network |
| `install.sh` (proxy_only) | written and syntax-checked; **not yet run on a real lab host with lab PCs behind it**. Gateway mode was removed (DECISIONS #42; kept on branch `with-gateway`) |
| Red-team harness, simulator, metrics | implemented; harness smoke-tested against a live local CCC |

See [`misc/docs/DEVELOPMENT.md`](misc/docs/DEVELOPMENT.md) for building and testing,
[`misc/docs/PROTOCOL.md`](misc/docs/PROTOCOL.md), [`misc/docs/THREAT_MODEL.md`](misc/docs/THREAT_MODEL.md),
[`misc/docs/ETHICS.md`](misc/docs/ETHICS.md), [`misc/docs/EVALUATION.md`](misc/docs/EVALUATION.md) and
[`misc/docs/DECISIONS.md`](misc/docs/DECISIONS.md).

**Privacy:** never stored — typed characters, clipboard text, screen content, passwords, messages.
Every score is a *flag for human review* with traceable reasons.

# Development

Development happens on Linux. Each component builds and tests on its own.

| Component | Build / run | Tests |
|---|---|---|
| Agent (C++20) | `cmake -S agent -B build && cmake --build build -j` | `ctest --test-dir build` (Catch2, fake adapters in `agent/tests/fakes.hpp`) |
| Agent package | `cmake -S agent -B build-rel -DCMAKE_BUILD_TYPE=Release -DXG_BUILD_TESTS=OFF && cmake --build build-rel && (cd build-rel && cpack)` | install test: `docker run ... ubuntu:24.04 apt install ./xephyguard-agent_*.deb` |
| Windows adapters | MSVC build on Windows (see `misc/installers/windows/README.md`); on Linux a MinGW syntax check (CI job `agent-windows-compile-check`) | `docs/WINDOWS_TEST_CHECKLIST.md` on a real machine |
| CCC server (Laravel 13) | `cd server && composer install && npm ci && npm run build && php artisan migrate && php artisan xephyguard:ca:init && php artisan xephyguard:bootstrap && php artisan serve` | `composer test` (sets a throwaway `APP_KEY` if none), `composer lint` (Pint `--test`; pass paths after `--`), `composer analyse` (Larastan level 5; old findings in `phpstan-baseline.neon`) |
| Proxy + network policy | `pip install -r proxy/requirements.txt` | `pytest proxy/tests` (uses mitmproxy's test helpers) |
| Analysis | `pip install -r analysis/requirements.txt`; `XG_DB_URL=... python -m xg_analysis serve` (no URL = startup error; `XG_ALLOW_SQLITE=1` for a local `xephyguard.sqlite`) | `pytest analysis/tests` (schema generated from the migrations: `scripts/gen_analysis_schema.sh`) |
| Eval tools | – | `pytest misc/eval/tests` |
| Signatures | edit `data/signatures/*.yaml` | `python3 scripts/compile_signatures.py` validates; CCC: Blocklists & signatures → Publish |

Dependencies of the agent: OpenSSL 3, SQLite3, pthreads (system); nlohmann/json, toml++ and Catch2 are
fetched by CMake and pinned. Optional: X11 + Xfixes for the Linux helper.

Agent sanitizers (GCC/Clang, no extra dependencies): configure a separate build dir with
`-DXG_SANITIZE=address,undefined` or `-DXG_SANITIZE=thread`, then build and `ctest` as usual. On Linux 6.x
kernels ThreadSanitizer can abort with "unexpected memory mapping" (also during Catch2 test discovery at link
time); run both the build and the tests under `setarch -R`. Last run (2026-11-17, actor core): both clean,
67/67 tests, 0 TSAN warnings.

## Screen streaming (xephyguard-screen)
Run each from the repo root:
* Gateway (Go): `(cd misc/xephyguard-screen/gateway && go mod tidy && go vet ./... && go test -race ./...)`
* Core/capture (C++): `cmake -S xephyguard-screen -B misc/xephyguard-screen/build && systemd-run --user --scope -q -p MemoryMax=5G -p MemorySwapMax=0 nice cmake --build misc/xephyguard-screen/build -j6 && ctest --test-dir misc/xephyguard-screen/build --output-on-failure`
* Viewer (JS): `(cd xephyguard-screen && node --test viewer)`

Bench (part a, no gateway): `misc/xephyguard-screen/build/xgstreambench [--seconds N] [--workload idle|static|typing|scrolling|drag|video]... [--json]`
runs the real streamer loop, tile diff, encoder and flow control on synthetic 1080p workloads and prints fps, bytes/s, ms from capture to sent
(p50/p95), keyframes, CPU per second / frame / capture and thread wake-ups per second. Worst case: `taskset -c 0 xgstreambench`. The capture is synthetic
(full copy per call like the X11 capture) and the ACK is immediate. `--capture x11` uses the real X11 capture on `$DISPLAY` (a forked painter draws the workload).
With the real gateway and a headless viewer (latency p50/p95, viewer frames, drops; the viewer parses and ACKs but does not decode pixels or paint):
`python3 misc/eval/harness/screen_bench.py [--profile native|xvfb] [--workload W]... [--seconds N] [--cpu 0]` builds and starts the gateway (`-dev-insecure`, loopback),
runs each workload and writes `misc/eval/results/screen/screen_bench_*.json`. `xvfb` is the CPU-only worst case (real X11 capture on Xvfb). Needs `xgstreambench` built and `go`.

Debug: gateway `GET http://127.0.0.1:8082/metrics` (loopback only, Prometheus text, aggregate counters, not under `/screen-gw/`);
viewer page `index.html?debug=1&...` shows fps, kbit/s and paint lag (receipt to painted; end-to-end latency comes from the bench).

Notes: the build dir must sit inside `misc/xephyguard-screen/`: the fixture test writes `../tests/fixtures/*.bin`
relative to the ctest working dir. `xgtests` takes ~2.5 min. `go.mod` asks for Go 1.27.4; an older `go`
downloads it once (`GOTOOLCHAIN=auto`).

Baseline (2026-11-17, Linux, Go 1.27.4, Node 20, CMake 3.28): gateway vet clean, `go test -race` ok;
`xgtests` 35/35 (in-tree build; fixtures unchanged); viewer 5/5; agent build still 101/101.

## Running the agent against a local CCC (no Docker)
1. In `server/`: `php artisan serve --port=8000` and `php artisan reverb:start --port=8081`
   (set `REVERB_PORT=8081`).
2. Put an nginx with the `:8443` server block from `misc/ccc-deploy/nginx/xephyguard.conf` in front
   (`proxy_pass http://127.0.0.1:8000` and set `X-SSL-Client-Verify` / `X-SSL-Client-Cert`).
3. Write an `agent.toml` with non-root paths (`data_dir`, `ca_file`, `ipc`, …) and run
   `xephyguard-agent enroll --config agent.toml --key <key> --ccc localhost`, approve in the dashboard,
   then `XG_IPC_ALLOW_ANY=1 xephyguard-agent run --config agent.toml --foreground`.

This is how the end-to-end tests in the project log were run (enrollment, mTLS, Reverb commands, mode
switch in 0.55 s, process alert in < 0.1 s, machine-silent alert after ~15 s, tamper alerts).

## Native CCC setup commands (no Docker, proxy_only; docs/plan/ccc-installer.md)
Run in `server/` as root / Administrator (data dir default `/var/lib/xephyguard`, Windows `C:\ProgramData\XephyGuard`):
- `php artisan xephyguard:preflight [--data-dir=] [--json]`: read-only checks; exit 1 on any error.
- `php artisan xephyguard:install --ccc-ip=192.168.10.1 --lab-subnet=192.168.10.0/24 [--lab-name=] [--timezone=]
  [--data-dir=] [--program-dir=] [--env-only]`: writes `<data-dir>/.env`, then services (renders `misc/ccc-deploy/native/`,
  registers + enables the 9 systemd units / WinSW services), mysql (init empty datadir, start, wait for :3306), database,
  migrate, proxy_only, ca, bootstrap, start (`mitmproxy/mitmproxy-ca.pem`, start all services).
  Re-run after a fix: finished steps (`install-state.json`) are skipped. Errors and their fixes go to
  `<data-dir>/install.log` (secrets masked).
- `php artisan xephyguard:doctor [--json]`: health checks after install.
- In `proxy/`: `python3 -m xg_netpolicy.launcher [--data-dir=]`: native proxy on :8080 (needs mitmproxy and the lab CA
  as `<data-dir>/mitmproxy/mitmproxy-ca.pem`).
For tests, point `--data-dir` at a temp dir with a pre-seeded `.env` (`DB_CONNECTION=sqlite`), as `InstallStepsTest` does.

## Native CCC .deb (misc/installers/linux-ccc/)
- `misc/installers/linux-ccc/test.sh` (wrapper + pins), then `misc/installers/linux-ccc/build-deb.sh [version]` on Ubuntu 24.04
  (git, composer, npm, curl, python3.12 + pip; not root) → `misc/dist/xephyguard-server_<version>_amd64.deb`. Packs tracked
  files only; downloads are cached in `~/.cache/xephyguard-deb`; staging in `$XG_WORK_DIR` (default `/var/tmp`).
- After changing `analysis/` or `proxy/requirements.txt`: `python3 -m pip download --only-binary=:all: -d <empty dir>
  -r analysis/requirements.txt -r proxy/requirements.txt`, then rewrite `wheels.lock` as one
  `name==version --hash=sha256:<sha256sum>` line per wheel in that folder. MySQL bumps: see `pins.env`.

## Native CCC Windows bundle (misc/installers/windows-ccc/)
- Control panel (DECISIONS #38): on a Windows PC with the server installed, run it from the source tree with
  `powershell -ExecutionPolicy Bypass -File misc\installers\windows-ccc\xephyguard-control.ps1` (asks for admin rights).
- `misc/installers/windows-ccc/test.sh` (pins, lock vs the Linux lock, win32 dependency closure once wheels are cached), then
  `misc/installers/windows-ccc/build-exe.sh [version]` on Linux (git, composer, npm, curl, unzip, php8.3, python3 + pip, go >= 1.21
  for `GOTOOLCHAIN=go$GO_VERSION` from pins.env, which downloads the pinned toolchain once; not
  root) → `misc/dist/xephyguard-server-<version>-win64/` (program folder for the NSIS script). Downloads cached in
  `~/.cache/xephyguard-exe`. On a lock change: `pip download --no-deps --platform win_amd64 --python-version 3.13
  --implementation cp --only-binary=:all:` the new pins (pip cannot resolve win32 markers from Linux), then run test.sh.
  Version bumps: see the header of `pins.env`.
- `.exe`: `makensis -DVERSION=<version> misc/installers/windows-ccc/xephyguard-server.nsi` after build-exe.sh
  (`-DSTAGE_DIR=` for another staged folder) → `misc/dist/XephyGuard-Server-Setup-<version>.exe` (needs `apt install nsis`; compiles with NSIS 3.09).
  The .exe then runs `firstrun.ps1` (elevated, input only in `XG_SETUP_*` environment variables; re-run safe).
  On the CCC PC: `powershell -File "C:\Program Files\XephyGuard Server\xephyguard-server.ps1" start|stop|status`
  (the Start menu shortcuts run the same).

## Conventions
* Nothing about detections is hard-coded in the agent: rules are data (`data/signatures`), compiled
  and signed by the CCC.
* Privacy: content never leaves the function that measures it (see `paste.cpp`, `keystats.cpp`,
  `input_evdev.cpp`, `helper_win.cpp`). Keep it that way in reviews.
* Record design choices in `docs/DECISIONS.md`.

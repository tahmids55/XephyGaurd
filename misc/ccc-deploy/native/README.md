# Native CCC templates (no Docker, proxy_only; DECISIONS #34)

`xephyguard:install` (step `services`) renders these files from `<program-dir>/ccc-deploy/native/`
(`server/app/Services/Setup/NativeTemplates.php`). It replaces every `@@NAME@@` and refuses values with
`; { } " ' $ # \` or newlines; in `winsw/` files also `& < > %` (XML, WinSW expands `%VAR%`). Paths use forward
slashes on Windows too. A value may contain a space (`C:/Program Files/XephyGuard Server`) only inside `"..."` on
its line, in a `#` comment, or in XML text other than `<arguments>` / `<stoparguments>`; so every path in nginx,
my.cnf and WinSW command lines is quoted. systemd units and php-fpm.conf (Linux, fixed folders) quote nothing.

| Template | Rendered to |
|---|---|
| `nginx/nginx.conf.in`, `nginx/xg-php.conf.in` | `@@DATA_DIR@@/nginx/` |
| `mysql/my.cnf.in` | `@@DATA_DIR@@/mysql.cnf` |
| `php/php-fpm.conf.in` (Linux) | `@@DATA_DIR@@/php/php-fpm.conf` |
| `systemd/xephyguard-*.service.in` (Linux) | `/etc/systemd/system/xephyguard-*.service` |
| `systemd/xephyguard-.service.d/hardening.conf` (Linux, shared by all 10 units) | `/etc/systemd/system/xephyguard-.service.d/` |
| `winsw/xephyguard-*.xml.in` (Windows, WinSW 2.x, 11 services) | `@@DATA_DIR@@/services/xephyguard-*.xml`, beside a WinSW copy named `xephyguard-*.exe` |

| Placeholder | Linux value (example) |
|---|---|
| `@@PROGRAM_DIR@@` | read-only program dir `/opt/xephyguard` (`server/`, `analysis/`, `proxy/`, `services/`) |
| `@@APP_DIR@@` | Laravel root `@@PROGRAM_DIR@@/server` |
| `@@DATA_DIR@@` | `/var/lib/xephyguard` (`.env`, `analysis.env`, `proxy.env`, `ca/`, `mysql/`, `nginx/`, `php/`, `net/`, `mitmproxy/`, `storage/`, `logs/`) |
| `@@SERVICE_USER@@` | `xephyguard` (system user, no login; owns the writable data sub-folders; the data dir itself is `root:xephyguard` 0750) |
| `@@MYSQL_DIR@@` | bundled MySQL 8.4 `@@PROGRAM_DIR@@/mysql` |
| `@@PHP@@`, `@@PHP_FPM@@` | `/usr/bin/php8.3`, `/usr/sbin/php-fpm8.3` |
| `@@NGINX@@`, `@@NGINX_CONF_DIR@@` | `/usr/sbin/nginx`, `/etc/nginx` |
| `@@PYTHON@@` | venv with the wheelhouse `@@PROGRAM_DIR@@/venv/bin/python` |
| `@@PHP_UPSTREAM@@`, `@@REVERB_PORT@@` | `unix:/run/xephyguard/php-fpm.sock`, `8081` (Windows: `127.0.0.1:9000`) |
| `@@PHP_CGI@@` (Windows) | bundled `php-cgi.exe`; `php.ini` sits beside it and `php.exe` (`@@PHP@@`) |
| `@@ANALYSIS_DB_URL@@`, `@@ANALYSIS_TOKEN@@` (Windows) | the `XG_DB_URL` / `XG_ANALYSIS_TOKEN` values of Linux `analysis.env` |
| `@@INTERNAL_TOKEN@@` (Windows) | the `XG_INTERNAL_TOKEN` value of Linux `proxy.env` |
| `@@CCC_IP@@`, `@@LAB_NAME@@` (Windows) | `XG_CCC_IP`, `XG_LAB_NAME` from `.env` |
| `@@SCREEN_GATEWAY@@` | screen gateway binary `@@PROGRAM_DIR@@/screen/xephyguard-screen-gateway` (Windows `.exe`; DECISIONS #37) |
| `@@SCREEN_SECRET@@` (Windows) | `SCREEN_GATEWAY_SECRET` from `.env`; Linux gets it with the internal token in `@@DATA_DIR@@/screen.env` (0600) |
| `@@RUNNER@@` (Windows) | native code runner binary `@@PROGRAM_DIR@@/runner/xephyguard-runner.exe` (DECISIONS #41; Linux keeps Piston) |

Windows services (WinSW has no env file, no sandbox): the installer sets each service's logon to its virtual account
`NT SERVICE\xephyguard-*` (never LocalSystem) and `WinswServiceManager` sets per-account ACLs by SID (data folder lockdown first: `firstrun.ps1`); the rendered analysis, proxy and screen XMLs hold
secrets, so only Administrators, SYSTEM and that account may read each. The Windows-only `xephyguard-runner` service gets
`@@DATA_DIR@@/runner` (Modify) while each slot folder `slot-0`..`slot-7` grants Modify to that slot's AppContainer SID only
(`XephyGuard.CodeRunner.Slot.<n>`), and the bundled toolchains under `@@PROGRAM_DIR@@/runner/{mingw,python,jdk}` grant
read/execute to the 8 slot SIDs (THREAT_MODEL #54). Laravel services get `XG_ENV_DIR=@@DATA_DIR@@`;
step 3.4 makes `server/bootstrap/app.php` load `.env` from there. Only 80/443/8443/8080/UDP 47474 get firewall rules
(lab subnet); mysql, reverb and php-cgi bind 127.0.0.1, analysis binds 0.0.0.0:8090 and relies on the firewall.

Shared unit hardening: `systemd/xephyguard-.service.d/hardening.conf`. Keep server settings in sync with `misc/ccc-deploy/docker/`.

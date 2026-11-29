# Native CCC templates (no Docker, proxy_only; DECISIONS #33)

`xephyguard:install` renders these files (plan step 3.4). It replaces every `@@NAME@@` and refuses values with
`; { } " ' $ #`, spaces or newlines. Paths use forward slashes on Windows too.

| Template | Rendered to |
|---|---|
| `nginx/nginx.conf.in`, `nginx/xg-php.conf.in` | `@@DATA_DIR@@/nginx/` |
| `mysql/my.cnf.in` | `@@DATA_DIR@@/mysql.cnf` |
| `php/php-fpm.conf.in` (Linux) | `@@DATA_DIR@@/php/php-fpm.conf` |
| `systemd/xephyguard-*.service.in` (Linux) | `/etc/systemd/system/xephyguard-*.service` |
| `systemd/xephyguard-.service.d/hardening.conf` (Linux, shared by all 9 units) | `/etc/systemd/system/xephyguard-.service.d/` |

| Placeholder | Linux value (example) |
|---|---|
| `@@PROGRAM_DIR@@` | read-only program dir `/opt/xephyguard` (`server/`, `analysis/`, `proxy/`, `services/`) |
| `@@APP_DIR@@` | Laravel root `@@PROGRAM_DIR@@/server` |
| `@@DATA_DIR@@` | `/var/lib/xephyguard` (`.env`, `analysis.env`, `ca/`, `mysql/`, `nginx/`, `php/`, `net/`, `mitmproxy/`, `storage/`, `logs/`) |
| `@@SERVICE_USER@@` | `xephyguard` (system user, no login, owns the data dir) |
| `@@MYSQL_DIR@@` | bundled MySQL 8.4 `@@PROGRAM_DIR@@/mysql` |
| `@@PHP@@`, `@@PHP_FPM@@` | `/usr/bin/php8.3`, `/usr/sbin/php-fpm8.3` |
| `@@NGINX@@`, `@@NGINX_CONF_DIR@@` | `/usr/sbin/nginx`, `/etc/nginx` |
| `@@PYTHON@@` | venv with the wheelhouse `@@PROGRAM_DIR@@/venv/bin/python` |
| `@@PHP_UPSTREAM@@`, `@@REVERB_PORT@@` | `unix:/run/xephyguard/php-fpm.sock`, `8081` |

Shared unit hardening: `systemd/xephyguard-.service.d/hardening.conf`. Keep server settings in sync with `ccc-deploy/docker/`.

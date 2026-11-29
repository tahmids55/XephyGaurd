# F4. CCC doctor (self-check)

- **Component:** server (also: ccc-deploy)
- **Area:** 1. CCC setup and operations
- **Source:** [docs/FEATURES.md](../../FEATURES.md) (status legend, roles, `S/` = `server/app/`, `A/` = `agent/`)

- **What:** checks the CCC (DB, CA + key mode, queue, scheduler, Reverb, PAC, mTLS :8443, network state, services) and explains problems in plain
  language.
- **Trigger:** `php artisan xephyguard:doctor [--json]`; `xephyguard-ccc doctor` ([F113](../ccc-deploy/F113-xephyguard-ccc-admin-cli.md)); shown on the
  Health page ([F103](F103-health-page.md)).
- **Code:** `S/Console/Commands/DoctorCommand.php`, `S/Services/Doctor.php::run`.
- **In/out/side effects:** read-only checks; prints a list or JSON.
- **Status:** works (`DoctorChecksTest`, 6 tests). Also checks: CA key mode 0600 (error; POSIX only, Windows ACLs
  later), queue worker (job waiting > 5 min), scheduler heartbeat (`xg-heartbeat` every minute, stale > 3 min),
  Reverb port, PAC on `http://<ccc_ip>/proxy.pac` (proxy_only only), TLS 1.3 handshake to `:8443` with the server
  cert checked against the lab CA (no client cert sent; run by hand against `openssl s_server`, not against nginx).
  Exit 1 only on errors; network checks are warnings.
- **Test:** 1. `php artisan xephyguard:doctor`. 2. Stop Reverb and run it again; it should report it.

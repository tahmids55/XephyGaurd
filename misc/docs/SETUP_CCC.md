# Setting up the CCC (central computer)

> Other options (Windows via WSL2, native Linux/Windows without Docker including Setup E `.deb`/`.exe` installers):
> see [RUNNING_THE_SERVER.md](RUNNING_THE_SERVER.md).

## You need
* A PC or small server with **Ubuntu Server 22.04 or 24.04 LTS**, 4+ cores, 8 GB RAM, 100 GB disk.
* **One network card** on the lab LAN. `proxy_only` is the only network mode; gateway mode (the CCC as
  the lab's two-card router) was removed (DECISIONS #42) and is kept on branch `with-gateway`.
* A fixed lab address for the CCC, e.g. `192.168.10.2`, and DHCP reservations for the lab PCs (so a
  PC keeps its IP). DHCP hands out the CCC as DNS server; the default gateway stays the lab router.

## Install (≈ 15 minutes)
```bash
git clone <repo> /opt/xephyguard        # or unpack xephyguard-ccc-<ver>.tar.gz there
cd /opt/xephyguard
sudo ./misc/ccc-deploy/install.sh            # answers: lab card, CCC IP, subnet, lab name
```
The installer: installs Docker + nftables, frees port 53, writes secrets to `misc/ccc-deploy/.env` (0600),
builds and starts the containers, creates the lab CA, loads the proxy_only input filter (proxy and DNS
answer only the lab subnet), and prints the dashboard URL and the CA fingerprint. It does not turn on IP
forwarding. On a CCC installed earlier in gateway mode it removes the old gateway rules.

## First-run wizard
Open `https://<CCC IP>/`. Accept the certificate warning once (or install `http://<CCC IP>/ca.crt` on
your admin machine and compare the fingerprint). The wizard asks for: admin account, lab name,
lab subnet and CCC IP, raw-data retention, student notice text.

## Check it
```bash
sudo xephyguard-ccc doctor
```
Every line explains the problem and the fix in plain words (firewall rules, leftover gateway rules, DNS, proxy,
time sync, disk, containers, CA expiry, signatures, analysis service, silent PCs).

## Lab network
* **Proxy-only** (the only mode): browsers on the lab PCs reach the web through the CCC's proxy using
  the PAC file `https://<CCC IP>/proxy.pac`, which the agent writes into the OS and browser policies
  (Chromium/Edge/Firefox; GNOME `gsettings` on Linux). During a session the agent's network lock keeps
  the PC on the CCC (`strict`: only the CCC and its proxy). Hand out the CCC as DNS server (DHCP option 6);
  where the router can, forward TCP 80/443 from the lab subnet to `<CCC IP>:8080` and block UDP 443 and
  TCP/UDP 853. DNS + SNI blocking works **without** trusting `ca.crt`; the lab CA is required only for
  HTTPS URL-path rules and Google `&udm=14` AI-overview suppression.

## Day to day
| Task | Command |
|---|---|
| Health check | `sudo xephyguard-ccc doctor` |
| Logs | `sudo xephyguard-ccc logs web` (or worker, proxy, netpolicy, analysis, reverb) |
| Backup (DB, CA, storage, interception CA, secrets) | `sudo xephyguard-ccc backup /mnt/backup` |
| Update (backs up to `/var/backups/xephyguard` first) | `git pull && sudo xephyguard-ccc update` |
| Enrollment key | `sudo xephyguard-ccc enroll-key` (`--rotate` to replace) |
| Partition the events table (large labs) | see `misc/ccc-deploy/mysql/partition-events.sql`, then run `partition-maintenance.sql` once (new partitions every month) |
| Publish installers | `scripts/release.sh <ver> --publish-to /var/lib/xephyguard/storage/public/downloads` |

## Restore
A backup is five files with one timestamp `TS`: `xephyguard-db-TS.sql.gz`, `xephyguard-ca-TS.tgz`,
`xephyguard-storage-TS.tgz` (evidence, downloads), `xephyguard-mitmproxy-TS.tgz` (interception CA bundle) and
`xephyguard-env-TS` (`.env`: DB passwords, `APP_KEY`, tokens). They hold private keys and student data: keep them
offline and 0600. On the same or a new Ubuntu host, with the repository at `/opt/xephyguard`:

1. Put the files back **before** installing, so install.sh keeps them (it keeps an existing `.env`, and
   `xephyguard:ca:init` keeps an existing CA):
   ```
   sudo install -d -m 0755 /var/lib/xephyguard
   for p in ca storage mitmproxy; do sudo tar -xzpf xephyguard-$p-TS.tgz -C /var/lib/xephyguard; done
   sudo install -m 0600 xephyguard-env-TS /opt/xephyguard/misc/ccc-deploy/.env
   ```
2. `sudo /opt/xephyguard/misc/ccc-deploy/install.sh` (same lab answers; MySQL starts with the restored passwords).
3. Load the database (the dump drops and recreates every table):
   ```
   cd /opt/xephyguard/misc/ccc-deploy
   gunzip -c xephyguard-db-TS.sql.gz | sudo docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot xephyguard'
   sudo docker compose restart && sudo xephyguard-ccc doctor
   ```
   The lab CA fingerprint `doctor` prints must be the one from before: enrolled PCs keep trusting the CCC.

> **Moving from Docker to the native `.deb` / `.exe` installer (Setup E):** pass the five `xephyguard-ccc backup`
> files directly to `php artisan xephyguard:import-docker <backup-dir> --data-dir=... --program-dir=...`, then run
> `xephyguard:install` and `xephyguard:doctor`. See [RUNNING_THE_SERVER.md](RUNNING_THE_SERVER.md).

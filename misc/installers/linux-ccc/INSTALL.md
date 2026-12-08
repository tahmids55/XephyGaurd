# Install the XephyGuard server (CCC) on Ubuntu, without Docker

You only need one file: `xephyguard-server_<version>_amd64.deb` (about 162 MB). It contains the server app,
MySQL 8.4, the proxy and analysis Python environment, and the nginx and systemd configs. You don't need the
source code on the CCC machine. The code is only needed to build new versions (`misc/installers/linux-ccc/build-deb.sh`).

Status: tested on a clean Ubuntu 24.04 VM (see docs/EVALUATION.md). It has never been run on a real second PC.

## Requirements
- Ubuntu **24.04**, 64-bit (the package needs Python 3.12).
- 8 GB RAM and **20 GB free** on `/var/lib`.
- Internet during install: apt fetches PHP 8.3, nginx and a few libraries from Ubuntu.
- Ports 80, 443, 8443, 8080, 3306 (TCP) and 47474 (UDP) free. No XephyGuard Docker stack on the same PC.
- A fixed IP or a DHCP reservation (recommended; lab PCs connect to this address).
- **Not** the XephyGuard agent on the same PC. Both use `/var/lib/xephyguard`.

## Install
```bash
# 1. Copy the .deb to the new machine (USB stick, or scp):
scp xephyguard-server_0.1.0_amd64.deb user@NEW-PC:~

# 2. On the new machine:
ip -4 addr                      # note its LAN IP, e.g. 192.168.0.60
sudo apt update
sudo apt install ./xephyguard-server_0.1.0_amd64.deb
sudo xephyguard-server setup --ccc-ip=192.168.0.60 --lab-subnet=192.168.0.0/24 --lab-name="Lab 1"
sudo xephyguard-server doctor
```
`setup` first runs a preflight check. Fix every ✘ item and run it again. A `!` item is only a warning.

## First-run wizard
- On the CCC itself, open the `https://127.0.0.1/setup` address that setup prints. Accept the certificate warning
  (it is the lab CA), then create the admin account.
- From another PC, open `https://<CCC-IP>/setup` and enter the setup token. Setup prints the token on the console
  only, never in install.log.
- Only proxy_only mode is offered in the native install.

## Add lab PCs
Install the agent `.deb` on each lab PC, then approve each PC on the dashboard's Enrollment page.

## Logs and checks
- Health: `sudo xephyguard-server doctor`
- Services: `systemctl status 'xephyguard-*'` (mysql, php, nginx, reverb, queue, scheduler, analysis, proxy,
  discovery)
- Logs: `journalctl -u 'xephyguard-*'` and `/var/lib/xephyguard/storage/logs/`

## Common problems
| Preflight says | Fix |
|---|---|
| Disk space: less than 20 GB free on /var/lib | Free space on that drive. On a dev PC: `docker builder prune -a -f` and `docker image prune -f`. Avoid `docker system prune`, which deletes other projects' containers. |
| Port 80/443/8443/8080/3306 in use | Stop what holds it, e.g. a XephyGuard Docker stack: `docker compose -p <project> -f <compose file> down` |
| Existing data folder | An agent or an earlier install left `/var/lib/xephyguard`. Remove the agent (`sudo apt purge xephyguard-agent`), then `sudo rm -rf /var/lib/xephyguard /etc/xephyguard`. |
| Fixed IP address: DHCP (warning) | Give the PC a fixed IP or a DHCP reservation. If the IP changes, run setup again with the new `--ccc-ip`. |

## Start over (not run yet)
The package has no uninstall cleanup yet, so `apt purge` leaves the data behind. To reset:
```bash
sudo systemctl stop 'xephyguard-*'
sudo apt purge xephyguard-server
sudo rm -rf /var/lib/xephyguard /opt/xephyguard
```
This deletes the database, logs and lab CA. Every enrolled PC then has to enroll again.

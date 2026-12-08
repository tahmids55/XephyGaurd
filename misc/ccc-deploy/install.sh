#!/usr/bin/env bash
# XephyGuard CCC installer (Ubuntu Server 22.04 / 24.04 LTS).
#
#   sudo ./misc/ccc-deploy/install.sh                      # interactive
#   sudo ./misc/ccc-deploy/install.sh --lan-if enp2s0 --ccc-ip 192.168.10.2 \
#        --subnet 192.168.10.0/24 --lab-name "Lab 3" --yes
#
# Installs Docker, writes secrets, creates the internal CA, renders the proxy_only nftables input
# filter, starts the Compose stack and prints the dashboard URL. Safe to re-run (keeps existing
# secrets, CA and data). proxy_only is the only network mode (DECISIONS #42).
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
DEPLOY="$ROOT/misc/ccc-deploy"
STATE=/var/lib/xephyguard
LAN_IF="" CCC_IP="" SUBNET="" LAB_NAME="Computer Lab" YES=0 TZ_NAME=""

say()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m!!\033[0m  %s\n' "$*"; }
die()  { printf '\033[1;31mxx\033[0m  %s\n' "$*" >&2; exit 1; }
ask()  { local v; [ "$YES" = 1 ] && { echo "$2"; return; }; read -r -p "$1 [$2]: " v; echo "${v:-$2}"; }

while [ $# -gt 0 ]; do
  case "$1" in
    --lan-if) LAN_IF=$2; shift 2;;
    --ccc-ip) CCC_IP=$2; shift 2;;  --subnet) SUBNET=$2; shift 2;;
    --lab-name) LAB_NAME=$2; shift 2;;
    --mode) [ "$2" = proxy_only ] || die "gateway mode was removed (DECISIONS #42; branch with-gateway)"; shift 2;;
    --yes|-y) YES=1; shift;; -h|--help) sed -n '2,11p' "$0"; exit 0;;
    *) die "unknown option $1";;
  esac
done

[ "$(id -u)" = 0 ] || die "run with sudo"
# shellcheck source=/dev/null
. /etc/os-release
[ "${ID:-}" = ubuntu ] || warn "tested on Ubuntu 22.04/24.04; continuing on $PRETTY_NAME"

# ---------------------------------------------------------------- network questions
ifaces=$(for p in /sys/class/net/*; do n=${p##*/}; case $n in lo*|docker*|veth*|br-*) ;; *) printf '%s ' "$n" ;; esac; done)
say "Network interfaces: $ifaces"
default_if=$(ip route show default | awk '{print $5; exit}' || true)
LAN_IF=${LAN_IF:-$(ask "Interface on the lab network" "$default_if")}
cur_ip=$(ip -4 -o addr show dev "$LAN_IF" 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | head -1 || true)
[ -n "$cur_ip" ] || cur_ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") print $(i+1)}' | head -1 || true)
CCC_IP=${CCC_IP:-$(ask "CCC address on the lab network" "${cur_ip:-}")}
SUBNET=${SUBNET:-$(ask "Lab subnet" "$(echo "$CCC_IP" | cut -d. -f1-3).0/24")}
LAB_NAME=$(ask "Lab name" "$LAB_NAME")
TZ_NAME=$(timedatectl show -p Timezone --value 2>/dev/null || echo UTC)
# The answers go into .env, the nft rules (sed) and the CA: only plain values (I-CCC-21).
ipv4='((25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])'
[[ $CCC_IP =~ ^$ipv4$ ]] || die "CCC address '$CCC_IP' is not an IPv4 address"
[[ $SUBNET =~ ^$ipv4/(3[0-2]|[12]?[0-9])$ ]] || die "lab subnet '$SUBNET' is not IPv4/prefix (e.g. 192.168.10.0/24)"
[[ $LAN_IF =~ ^[A-Za-z0-9_.@:-]{1,15}$ ]] || die "interface name '$LAN_IF' is not valid"
case $LAB_NAME in
  '' | *[\'\"\$\`\\]* | *[[:cntrl:]]*) die "lab name may not be empty or contain quotes, \$, backticks, backslashes or control characters" ;;
esac
[[ $TZ_NAME =~ ^[A-Za-z0-9_+/-]+$ ]] || TZ_NAME=UTC
if ! ip -4 addr show dev "$LAN_IF" | grep -q "inet $CCC_IP/"; then
  warn "$CCC_IP is not configured on $LAN_IF. Give the CCC a fixed address, e.g. /etc/netplan/60-xephyguard.yaml:"
  cat <<NP
    network:
      version: 2
      ethernets:
        $LAN_IF: { addresses: [$CCC_IP/${SUBNET#*/}], dhcp4: false }
NP
  [ "$YES" = 1 ] || read -r -p "Press Enter to continue anyway, Ctrl+C to stop... " _
fi

# ---------------------------------------------------------------- packages
say "Installing Docker, nftables and tools"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq docker.io docker-compose-v2 nftables openssl curl dnsutils chrony jq python3 >/dev/null
mkdir -p /etc/docker
# Docker must not touch the firewall: XephyGuard owns the host's nftables rules, and all CCC
# containers use host networking, so Docker's NAT/iptables rules are not needed. The keys are merged
# into the admin's daemon.json (backup first), never written over it (I-CCC-17).
daemon=$(python3 "$DEPLOY/bin/xg-docker-daemon.py" /etc/docker/daemon.json) \
  || die "/etc/docker/daemon.json is not valid JSON; fix it, then run install.sh again"
[ "$daemon" = changed ] && systemctl restart docker
systemctl enable --now docker chrony >/dev/null

# ---------------------------------------------------------------- host networking
# The CCC is not a router: no IP forwarding (I-CCC-29).
say "Configuring the host (DNS port 53; no IP forwarding)"
# A gateway install (removed, DECISIONS #42) left this file; the running value is left to the admin.
rm -f /etc/sysctl.d/60-xephyguard.conf
if systemctl is-active -q systemd-resolved; then
  mkdir -p /etc/systemd/resolved.conf.d
  printf '[Resolve]\nDNSStubListener=no\n' > /etc/systemd/resolved.conf.d/xephyguard.conf
  systemctl restart systemd-resolved
  ln -sf /run/systemd/resolve/resolv.conf /etc/resolv.conf
  systemctl restart docker      # dockerd caches resolv.conf: it must not keep pointing at the disabled stub
fi

# ---------------------------------------------------------------- state + secrets
say "Preparing $STATE"
install -d -m 0755 "$STATE" "$STATE/mysql"
install -d -m 0755 -o 33 -g 33 "$STATE/net" "$STATE/storage" /var/log/xephyguard   # web app runs as www-data (uid 33) and writes here
install -d -m 0711 "$STATE/ca"
install -d -m 0755 "$STATE/piston"                               # LMS code runner language packages
install -d -m 0700 -o 1500 -g 1500 "$STATE/mitmproxy"          # proxy container runs as uid 1500
install -d -m 0750 -o 1500 -g 1500 /var/log/xephyguard/proxy
ENV="$DEPLOY/.env"
rand() { openssl rand -hex "${1:-24}"; }
if [ ! -f "$ENV" ]; then
  cat > "$ENV" <<ENVF
APP_NAME=XephyGuard
APP_ENV=production
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=false
APP_URL=https://$CCC_IP
APP_TIMEZONE=$TZ_NAME
LOG_CHANNEL=daily
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=xephyguard
DB_USERNAME=xephyguard
DB_PASSWORD=$(rand 16)
DB_ROOT_PASSWORD=$(rand 16)
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
CACHE_STORE=database
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=xephyguard
REVERB_APP_KEY=$(rand 10)
REVERB_APP_SECRET=$(rand 24)
REVERB_HOST=127.0.0.1
REVERB_PORT=8081
REVERB_SCHEME=http
XG_LAB_NAME='$LAB_NAME'
XG_CCC_IP=$CCC_IP
XG_LAB_SUBNET=$SUBNET
XG_LAN_IF=$LAN_IF
XG_CA_DIR=$STATE/ca
XG_NET_STATE=$STATE/net/state.json
XG_INTERNAL_TOKEN=$(rand 24)
XG_INTERNAL_URL=http://127.0.0.1:8000
XG_ANALYSIS_URL=http://127.0.0.1:8090
XG_ANALYSIS_TOKEN=$(rand 24)
XG_REQUIRE_MTLS=true
XG_SETUP_TOKEN=$(rand 24)
SCREEN_GATEWAY_ADDR=127.0.0.1:8082
SCREEN_GATEWAY_PORT=8082
SCREEN_GATEWAY_PATH=/screen-gw
SCREEN_GATEWAY_SECRET=$(rand 32)
SCREEN_GATEWAY_ISSUER=xephyguard-ccc
SCREEN_GATEWAY_AUDIENCE=xephyguard-gateway
SCREEN_GATEWAY_URL=
ENVF
  chmod 0600 "$ENV"
else
  say "Keeping existing secrets in $ENV"
  grep -q '^XG_SETUP_TOKEN=' "$ENV" || echo "XG_SETUP_TOKEN=$(rand 24)" >> "$ENV"   # older .env: add the wizard token
  grep -q '^XG_ANALYSIS_TOKEN=.' "$ENV" || echo "XG_ANALYSIS_TOKEN=$(rand 24)" >> "$ENV"   # older .env: scoring token
fi
# Parsed, not sourced: a value is never run as shell (I-CCC-21).
# shellcheck source=misc/ccc-deploy/bin/xg-env.sh
. "$DEPLOY/bin/xg-env.sh"
xg_env_load "$ENV"

# ---------------------------------------------------------------- images, database, CA
cd "$DEPLOY"
say "Building images (first run takes a few minutes)"
docker compose build -q
docker compose up -d mysql
say "Waiting for MySQL"
# MYSQL_PWD from the mysql container's own env, inside its shell: no password in any argv (I-CCC-20).
mysql_root() { docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec "$@"' sh "$@"; }
for _ in $(seq 60); do mysql_root mysqladmin ping -h 127.0.0.1 -uroot >/dev/null 2>&1 && break; sleep 2; done
# After about 2 minutes, stop here instead of failing later in migrate with a confusing error (I-CCC-16).
mysql_root mysqladmin ping -h 127.0.0.1 -uroot >/dev/null 2>&1 \
  || die "MySQL did not start within 2 minutes; see: docker compose -f $DEPLOY/docker-compose.yml logs mysql"
artisan() { docker compose run --rm -T web artisan "$@"; }
docker compose run --rm -T migrate   # the one-shot migrate service; later `run web` calls depend on it (I-CCC-24)
say "Creating the lab certificate authority"
artisan xephyguard:ca:init --server-ip="$CCC_IP" --server-dns=xephyguard-ccc --server-dns="$(hostname)"
chown 33:33 "$STATE/ca"/ca.key "$STATE/ca"/server.key && chmod 0600 "$STATE/ca"/*.key && chmod 0644 "$STATE/ca"/*.crt
# The transparent proxy signs on-the-fly certificates with its own interception CA, never the lab root:
# ca.key stays out of the proxy container (I-CCC-3). Agents install the CA from the policy (server S-75).
# The CCC's own names are excluded name constraints (the server certificate has the same SANs).
ica_names=("IP:$CCC_IP" "DNS:xephyguard-ccc")
hn=$(hostname)
[[ $hn =~ ^[A-Za-z0-9][A-Za-z0-9.-]*$ ]] && ica_names+=("DNS:$hn")
ica=$(bash "$DEPLOY/bin/xg-interception-ca.sh" "$STATE/mitmproxy" "$STATE/ca" "${ica_names[@]}") \
  || die "could not create the proxy's interception CA ($DEPLOY/bin/xg-interception-ca.sh)"
say "Proxy interception CA: $ica"
chown 1500:1500 "$STATE/mitmproxy" "$STATE/mitmproxy"/mitmproxy-ca*.pem
artisan xephyguard:bootstrap

# ---------------------------------------------------------------- firewall
# A gateway install (removed, DECISIONS #42) left its ruleset: unload it so its forwarding and redirect rules go.
if [ -f /etc/nftables.d/xephyguard.nft ]; then
  warn "Removing the old gateway nftables rules (gateway mode was removed; see branch with-gateway)"
  nft delete table inet xephyguard 2>/dev/null || true
  sed -i '\|"/etc/nftables\.d/xephyguard\.nft"|d' /etc/nftables.conf
  rm -f /etc/nftables.d/xephyguard.nft
fi
# One interface: the proxy and DNS answer only the lab subnet, not the campus/upstream network (I-CCC-4).
say "Installing nftables proxy_only input filter (proxy and DNS for $SUBNET only)"
install -d /etc/nftables.d
sed -e "s|@LAB_SUBNET@|$SUBNET|g" "$ROOT/proxy/nftables/xephyguard-proxy-only.nft" > /etc/nftables.d/xephyguard-proxy-only.nft
grep -q 'nftables.d/xephyguard-proxy-only.nft' /etc/nftables.conf || echo 'include "/etc/nftables.d/xephyguard-proxy-only.nft"' >> /etc/nftables.conf
nft -c -f /etc/nftables.d/xephyguard-proxy-only.nft
nft -f /etc/nftables.d/xephyguard-proxy-only.nft
systemctl enable nftables >/dev/null
warn "proxy_only mode: configure the lab router to forward TCP 80/443 to $CCC_IP:8080 and to hand out $CCC_IP as DNS."

# ---------------------------------------------------------------- start
say "Starting XephyGuard"
docker compose up -d
install -m 0755 "$DEPLOY/bin/xephyguard-ccc" /usr/local/sbin/xephyguard-ccc
sed -i "s|^XG_DEPLOY=.*|XG_DEPLOY=$DEPLOY|" /usr/local/sbin/xephyguard-ccc
say "Installing the LMS code runner languages (C, C++, Python, Java; downloads once)"
# Not fatal: monitoring works without it; only the exam Run button needs these packages.
bash "$DEPLOY/bin/xg-piston-packages.sh" \
  || warn "code runner languages not installed; run later: sudo bash $DEPLOY/bin/xg-piston-packages.sh"
sleep 5
FP=$(openssl x509 -in "$STATE/ca/ca.crt" -noout -fingerprint -sha256 | cut -d= -f2 | tr -d ':' | tr 'A-F' 'a-f')
cat <<DONE

  XephyGuard CCC is running.

  Dashboard:        https://$CCC_IP/        (first visit opens the setup wizard)
  Setup token:      $XG_SETUP_TOKEN
                    (the wizard asks for it until the admin account exists; not needed at
                     https://127.0.0.1/setup on this machine. Keep it private.)
  CA fingerprint:   $FP
  Health check:     sudo xephyguard-ccc doctor

  Browsers will warn about the certificate until the lab CA is trusted on this admin machine:
  download http://$CCC_IP/ca.crt, compare its SHA-256 with the fingerprint above, then trust it.

  Lab PCs: copy the install command from https://$CCC_IP/enroll (or /downloads). It checks ca.crt
  against this fingerprint before anything runs as root; the script and installers are HTTPS only.
  'sudo xephyguard-ccc doctor' prints the fingerprint again.

DONE

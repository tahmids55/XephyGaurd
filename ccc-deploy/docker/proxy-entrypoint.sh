#!/bin/sh
set -eu

STATE_FILE="/var/lib/xephyguard/net/state.json"

# proxy_only is the only network mode (DECISIONS #42): browsers use 8080 through the PAC, and 8085 takes
# what the lab router forwards (transparent).

# Listen on the lab-side CCC address only, never 0.0.0.0 (I-CCC-4): XG_CCC_IP from .env, else ccc_ip in
# state.json (read here as root, before gosu: state.json is 0640).
LISTEN="${XG_CCC_IP:-}"
if [ -z "$LISTEN" ] && [ -f "$STATE_FILE" ]; then
  LISTEN=$(python3 -c 'import json,sys; print((json.load(open(sys.argv[1])).get("ccc_ip") or "").strip())' "$STATE_FILE" 2>/dev/null || true)
fi
case "$LISTEN" in
  "") echo "proxy: XG_CCC_IP unset and no ccc_ip in $STATE_FILE; listening on 127.0.0.1 only (lab PCs get no proxy)" >&2
      LISTEN=127.0.0.1 ;;
  *[!0-9.]*) echo "proxy: XG_CCC_IP '$LISTEN' is not an IPv4 address" >&2; exit 1 ;;
esac

MODE_ARGS="--mode regular@${LISTEN}:8080 --mode transparent@${LISTEN}:8085"

CONFDIR="/home/mitmproxy/.mitmproxy"

# shellcheck disable=SC2086
set -- mitmdump \
  $MODE_ARGS \
  --showhost \
  --set "confdir=${CONFDIR}" \
  --set block_global=true \
  --set connection_strategy=lazy \
  --set termlog_verbosity=warn \
  -s /opt/xephyguard/proxy/addons/xephyguard_addon.py \
  --set xg_policy=/var/lib/xephyguard/net/proxy.json

if [ "$(id -u)" -eq 0 ] && command -v gosu >/dev/null 2>&1; then
  chown -R mitmproxy:mitmproxy /var/log/xephyguard 2>/dev/null || true
  exec env HOME=/home/mitmproxy gosu mitmproxy "$@"
fi

export HOME=/home/mitmproxy
exec "$@"

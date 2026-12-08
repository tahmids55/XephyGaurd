#!/usr/bin/env bash
# Tests the xephyguard-server wrapper with a fake php and id, postinst with fake system tools, and that wheels.lock
# covers the requirements.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
mkdir "$T/bin" "$T/data"
printf '#!/bin/sh\necho "${FAKE_UID:-0}"\n' > "$T/bin/id"
cat > "$T/bin/php" <<'FAKE'
#!/bin/sh
shift
echo "$* env=$XG_ENV_DIR,$LARAVEL_STORAGE_PATH,$LOG_CHANNEL" >> "$CALLS"
case "$1" in xephyguard:preflight) exit "${PREFLIGHT_EXIT:-0}" ;; esac
FAKE
chmod +x "$T/bin/"*
sed -e "s|^DATA=.*|DATA=$T/data|" -e "s|^PHP=.*|PHP=$T/bin/php|" "$HERE/xephyguard-server" > "$T/wrapper"
export PATH="$T/bin:$PATH" CALLS="$T/calls"
fail=0
run() {   # run <expected exit> <args...>
    local want=$1 got=0
    shift
    : > "$CALLS"
    sh "$T/wrapper" "$@" > /dev/null 2>&1 || got=$?
    [ "$got" = "$want" ] || { echo "FAIL: '$*' exit $got, want $want"; fail=1; }
}
calls() {   # calls <expected command names, in order>
    local got
    got=$(cut -d' ' -f1 "$CALLS" | tr '\n' ' ')
    [ "${got% }" = "$1" ] || { echo "FAIL: calls '${got% }', want '$1'"; fail=1; }
}

run 2; calls ""
run 2 nonsense; calls ""
run 2 backup; calls ""
run 0 --help; calls ""
FAKE_UID=1000 run 1 setup; calls ""
run 2 setup --data-dir=/tmp/x; calls ""
run 1 doctor; calls ""
run 0 setup --ccc-ip=10.0.0.1 '--lab-name=Lab A'; calls "xephyguard:preflight xephyguard:install"
grep -qF -- "--program-dir=/opt/xephyguard --ccc-ip=10.0.0.1 --lab-name=Lab A env=$T/data,$T/data/storage,stderr" "$CALLS" ||
    { echo "FAIL: install arguments or environment"; fail=1; }
PREFLIGHT_EXIT=1 run 1 setup; calls "xephyguard:preflight"
touch "$T/data/.env"
run 0 setup; calls "xephyguard:install"
run 0 doctor --json; calls "xephyguard:doctor"

# postinst: the stock nginx welcome site is switched off on first install, anything configured is left alone.
for t in getent adduser; do printf '#!/bin/sh\nexit 0\n' > "$T/bin/$t"; done
printf '#!/bin/sh\nprintf "%%s" "${DPKG_CHANGED:-}"\n' > "$T/bin/dpkg"
printf '#!/bin/sh\necho "$*" >> "$CALLS"\n' > "$T/bin/systemctl"
chmod +x "$T/bin/"*
N=$T/nginx
mkdir -p "$N/sites-enabled" "$N/sites-available" "$N/conf.d"
touch "$N/sites-available/default" "$N/sites-available/other"
ln -s "$N/sites-available/default" "$N/sites-enabled/default"
sed "s|^NGINX_DIR=.*|NGINX_DIR=$N|" "$HERE/debian/postinst" > "$T/postinst"
postinst() {   # postinst <yes|no: nginx disabled> <label> <args...>
    local want=$1 label=$2 got=no
    shift 2
    : > "$CALLS"
    sh "$T/postinst" "$@" > /dev/null 2>&1 || { echo "FAIL: postinst failed: $label"; fail=1; }
    grep -q '^disable --now --quiet nginx$' "$CALLS" && got=yes
    [ "$got" = "$want" ] || { echo "FAIL: postinst $label: nginx disabled=$got, want $want"; fail=1; }
}
postinst yes "stock nginx" configure
postinst no "upgrade" configure 0.1.0
postinst no "other action" abort-upgrade
DPKG_CHANGED='??5?????? c /etc/nginx/nginx.conf' postinst no "edited config" configure
touch "$N/conf.d/site.conf"; postinst no "extra conf.d file" configure; rm "$N/conf.d/site.conf"
ln -s "$N/sites-available/other" "$N/sites-enabled/other"; postinst no "extra site" configure; rm "$N/sites-enabled/other"
ln -sf "$N/sites-available/other" "$N/sites-enabled/default"; postinst no "default points elsewhere" configure

# pyarrow is left out on purpose (wheels.lock header): only the research export's parquet output needs it.
for req in $(sed -E '/^[[:space:]]*(#|$)/d; s/[<>=!~ ;[].*//' "$HERE/../../../analysis/requirements.txt" "$HERE/../../../proxy/requirements.txt"); do
    [ "$req" = pyarrow ] && continue
    grep -qi "^$req==" "$HERE/wheels.lock" || { echo "FAIL: $req is not in wheels.lock"; fail=1; }
done
if grep -v '^#' "$HERE/wheels.lock" | grep -vqE '^[a-z0-9.-]+==[^ ]+ --hash=sha256:[0-9a-f]{64}$'; then
    echo "FAIL: unpinned line in wheels.lock"; fail=1
fi
# The Go pin for the screen gateway matches go.mod and the Docker builder image.
GO_VERSION=$(sed -n 's/^GO_VERSION=//p' "$HERE/pins.env")
gomod=$(sed -n 's/^go //p' "$HERE/../../xephyguard-screen/gateway/go.mod")
docker_go=$(sed -n 's/^FROM golang:\([0-9.]*\)-.*/\1/p' "$HERE/../../ccc-deploy/docker/screen-gateway.Dockerfile")
[ "$GO_VERSION" = "$gomod" ] && [ "$GO_VERSION" = "$docker_go" ] ||
    { echo "FAIL: GO_VERSION=$GO_VERSION, go.mod $gomod, Dockerfile $docker_go"; fail=1; }

# prerm / postrm: service lists match ccc-deploy/native/systemd; remove keeps data, purge deletes data + user.
sys_ids=$(cd "$HERE/../../ccc-deploy/native/systemd" && ls ./*.service.in | sed -E 's#^\./(.*)\.service\.in$#\1#' | sort)
for s in prerm postrm; do
    list_ids=$(sed -n 's/^SERVICES="\([^"]*\)"/\1/p' "$HERE/debian/$s" | tr ' ' '\n' | sort)
    [ "$list_ids" = "$sys_ids" ] || { echo "FAIL: debian/$s SERVICES differ from ccc-deploy/native/systemd"; fail=1; }
    grep -q "install -m 0755 \"\\\$HERE/debian/$s\" \"\\\$ROOT/DEBIAN/$s\"" "$HERE/build-deb.sh" ||
        { echo "FAIL: build-deb.sh does not install debian/$s"; fail=1; }
done

for t in deluser delgroup; do printf '#!/bin/sh\necho "%s $*" >> "$CALLS"\n' "$t" > "$T/bin/$t"; done
chmod +x "$T/bin/deluser" "$T/bin/delgroup"
SD=$T/systemd; SDR=$T/run-systemd; RD=$T/run-xg; PD=$T/purge-data
mkdir -p "$SD/xephyguard-.service.d" "$SDR" "$RD" "$PD/ca"
touch "$SD/xephyguard-.service.d/hardening.conf" "$SD/xephyguard-agent.service" "$PD/.env" "$PD/ca/ca.key"
for u in $sys_ids; do touch "$SD/$u.service"; done

sed -e "s|^SYSTEMD_DIR=.*|SYSTEMD_DIR=$SD|" -e "s|^SYSTEMD_RUN=.*|SYSTEMD_RUN=$SDR|" "$HERE/debian/prerm" > "$T/prerm"
sed -e "s|^SYSTEMD_DIR=.*|SYSTEMD_DIR=$SD|" -e "s|^SYSTEMD_RUN=.*|SYSTEMD_RUN=$SDR|" \
    -e "s|^DATA_DIR=.*|DATA_DIR=$PD|" -e "s|^RUN_DIR=.*|RUN_DIR=$RD|" "$HERE/debian/postrm" > "$T/postrm"

: > "$CALLS"
sh "$T/prerm" upgrade 0.2.0
[ ! -s "$CALLS" ] || { echo "FAIL: prerm stopped services on upgrade"; fail=1; }
sh "$T/prerm" remove
grep -q '^stop xephyguard-mysql.service$' "$CALLS" && grep -q '^disable --quiet xephyguard-screen.service$' "$CALLS" ||
    { echo "FAIL: prerm remove did not stop/disable services"; fail=1; }

: > "$CALLS"
sh "$T/postrm" upgrade 0.2.0
[ -f "$SD/xephyguard-mysql.service" ] && [ -d "$PD" ] || { echo "FAIL: postrm touched files on upgrade"; fail=1; }

sh "$T/postrm" remove
[ ! -e "$SD/xephyguard-mysql.service" ] && [ ! -d "$SD/xephyguard-.service.d" ] && [ ! -d "$RD" ] ||
    { echo "FAIL: postrm remove left units or run dir"; fail=1; }
[ -f "$SD/xephyguard-agent.service" ] || { echo "FAIL: postrm removed unrelated agent unit"; fail=1; }
[ -f "$PD/.env" ] && [ -f "$PD/ca/ca.key" ] || { echo "FAIL: postrm remove deleted data directory"; fail=1; }
grep -q '^daemon-reload$' "$CALLS" && ! grep -q '^deluser ' "$CALLS" ||
    { echo "FAIL: postrm remove reloaded wrong or deleted service user"; fail=1; }

: > "$CALLS"
sh "$T/postrm" purge
[ ! -e "$PD" ] || { echo "FAIL: postrm purge did not delete data directory"; fail=1; }
grep -q '^deluser .* xephyguard$' "$CALLS" && grep -q '^delgroup .* xephyguard$' "$CALLS" ||
    { echo "FAIL: postrm purge did not remove xephyguard service user/group"; fail=1; }

[ "$fail" = 0 ] && echo "linux-ccc tests passed"
exit "$fail"

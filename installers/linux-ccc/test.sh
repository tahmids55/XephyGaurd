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
for req in $(sed -E '/^[[:space:]]*(#|$)/d; s/[<>=!~ ;[].*//' "$HERE/../../analysis/requirements.txt" "$HERE/../../proxy/requirements.txt"); do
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
[ "$fail" = 0 ] && echo "linux-ccc tests passed"
exit "$fail"

#!/usr/bin/env bash
# Tests the xephyguard-server wrapper with a fake php and id, and that wheels.lock covers the requirements.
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

for req in $(sed -E 's/[<>=!~ ;[].*//' "$HERE/../../analysis/requirements.txt" "$HERE/../../proxy/requirements.txt"); do
    grep -qi "^$req==" "$HERE/wheels.lock" || { echo "FAIL: $req is not in wheels.lock"; fail=1; }
done
if grep -v '^#' "$HERE/wheels.lock" | grep -vqE '^[a-z0-9.-]+==[^ ]+ --hash=sha256:[0-9a-f]{64}$'; then
    echo "FAIL: unpinned line in wheels.lock"; fail=1
fi
[ "$fail" = 0 ] && echo "linux-ccc tests passed"
exit "$fail"

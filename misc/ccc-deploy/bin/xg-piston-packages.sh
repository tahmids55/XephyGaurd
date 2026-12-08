#!/usr/bin/env bash
# Installs the LMS code runner languages (C, C++, Python, Java) into the running `piston` service
# through its loopback API. Idempotent: a version that is already installed is skipped.
# The versions must match server/config/xephyguard.php `piston_versions` (gcc provides both c and c++).
# Needs internet on the CCC once (Piston downloads the packages); lab PCs never reach Piston.
#   usage: xg-piston-packages.sh [api-url]     (default http://127.0.0.1:2000)
set -euo pipefail

API=${1:-http://127.0.0.1:2000}
PACKAGES=("gcc 10.2.0" "python 3.12.0" "java 15.0.2")

for _ in $(seq 60); do curl -sf --max-time 2 "$API/api/v2/runtimes" >/dev/null && break; sleep 2; done
runtimes=$(curl -sf --max-time 5 "$API/api/v2/runtimes") || { echo "piston API not reachable at $API" >&2; exit 1; }

fail=0
for p in "${PACKAGES[@]}"; do
  read -r lang ver <<<"$p"
  # gcc is listed under the languages it provides (c, c++), not under its package name.
  if jq -e --arg l "$lang" --arg v "$ver" \
      'any(.[]; (.language == $l or (.runtime // "") == $l) and .version == $v)' <<<"$runtimes" >/dev/null; then
    echo "  $lang $ver already installed"
    continue
  fi
  echo "  installing $lang $ver"
  body=$(jq -cn --arg l "$lang" --arg v "$ver" '{language: $l, version: $v}')
  curl -sf --max-time 900 -X POST -H 'Content-Type: application/json' -d "$body" "$API/api/v2/packages" >/dev/null \
    || { echo "  could not install $lang $ver" >&2; fail=1; }
done
exit $fail

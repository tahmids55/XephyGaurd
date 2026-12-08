#!/usr/bin/env bash
# Builds dist/xephyguard-server_<version>_amd64.deb (native CCC, DECISIONS #34). Run on Ubuntu 24.04, not as root.
# Needs network on the first run (MySQL tarball, wheels, composer, npm). The staging folder must be on a Linux
# filesystem (permissions, symlinks): XG_WORK_DIR, default /var/tmp.
set -euo pipefail
umask 022
VERSION=${1:-0.1.0}
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../../.." && pwd)
CACHE=${XG_CACHE_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/xephyguard-deb}
[[ $VERSION =~ ^[0-9][0-9A-Za-z.+~]*$ ]] || { echo "bad version: $VERSION" >&2; exit 2; }
for t in git composer npm curl dpkg-deb sha256sum xz python3.12 go; do
    command -v "$t" >/dev/null || { echo "missing build tool: $t" >&2; exit 1; }
done
# shellcheck source=pins.env
. "$HERE/pins.env"

WORK=$(mktemp -d "${XG_WORK_DIR:-/var/tmp}/xg-deb.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
ROOT=$WORK/root
P=$ROOT/opt/xephyguard
SITE=$P/venv/lib/python3.12/site-packages
mkdir -p "$P/services" "$SITE" "$P/venv/bin" "$P/mysql" "$ROOT/usr/bin" "$ROOT/DEBIAN" "$CACHE/wheels"
chmod 0755 "$ROOT"

echo "== repo files (tracked only, so no .env, database or archive can slip in)"
git -C "$REPO" ls-files -z -- server data analysis/xg_analysis proxy/xg_netpolicy proxy/addons misc/ccc-deploy/native \
        misc/ccc-deploy/services/discovery.py ':!server/tests' |
    tar -C "$REPO" --null --no-recursion -T - -cf - | tar -C "$P" -xf -
mv "$P/misc/ccc-deploy" "$P/ccc-deploy"   # the installed layout has no misc/
rmdir "$P/misc"
mv "$P/ccc-deploy/services/discovery.py" "$P/services/"
rmdir "$P/ccc-deploy/services"
# Modes from the checkout are not trusted (an NTFS drive reports 0777).
find "$P" -type d -exec chmod 0755 {} +
find "$P" -type f -exec chmod 0644 {} +

echo "== PHP packages (composer.lock, no dev)"
composer install --working-dir="$P/server" --no-dev --no-scripts --no-interaction --no-progress \
    --prefer-dist --optimize-autoloader
# The program dir is read-only once installed: write bootstrap/cache now.
(cd "$P/server" && env -i PATH="$PATH" LARAVEL_STORAGE_PATH="$P/server/storage" php8.3 artisan package:discover --ansi)

echo "== web assets (package-lock.json)"
(cd "$P/server" && npm ci --no-audit --no-fund && npm run build)
rm -rf "$P/server/node_modules" "$P/server/public/hot" "$P/server/storage/logs/"*.log

echo "== MySQL ($MYSQL_FILE)"
if ! echo "$MYSQL_SHA256  $CACHE/$MYSQL_FILE" | sha256sum -c --status 2>/dev/null; then
    curl -fL --proto '=https' --retry 3 -o "$CACHE/$MYSQL_FILE" "$MYSQL_URL"
    echo "$MYSQL_SHA256  $CACHE/$MYSQL_FILE" | sha256sum -c --status ||
        { echo "SHA-256 mismatch: $CACHE/$MYSQL_FILE" >&2; exit 1; }
fi
tar -xJf "$CACHE/$MYSQL_FILE" -C "$P/mysql" --strip-components=1 --no-same-owner \
    --exclude='*/include' --exclude='*/man' --exclude='*/docs' --exclude='*.a'
# The generic build asks for libaio.so.1; Ubuntu 24.04 names the same library libaio.so.1t64.
ln -s /usr/lib/x86_64-linux-gnu/libaio.so.1t64 "$P/mysql/lib/private/libaio.so.1"

echo "== Python wheelhouse (wheels.lock)"
PIP=(python3.12 -I -m pip --disable-pip-version-check)
"${PIP[@]}" download -q --require-hashes --only-binary=:all: --no-deps -d "$CACHE/wheels" -r "$HERE/wheels.lock"
"${PIP[@]}" install -q --no-index --find-links "$CACHE/wheels" --require-hashes --only-binary=:all: --no-deps \
    --no-compile --target "$SITE" -r "$HERE/wheels.lock"
rm -rf "${SITE:?}/bin"   # console scripts point at the build machine; services use "python -m"
# Hand-made venv: no python3-venv, no pip on the server, every file tracked by dpkg.
printf 'home = /usr/bin\ninclude-system-site-packages = false\nversion = 3.12\n' > "$P/venv/pyvenv.cfg"
ln -s /usr/bin/python3.12 "$P/venv/bin/python"
python3.12 -I -m compileall -q -s "$ROOT" -p / "$SITE" "$P/analysis" "$P/proxy" "$P/services"

echo "== screen gateway (Go $GO_VERSION, tracked sources only; DECISIONS #37)"
mkdir -p "$WORK/gw" "$P/screen"
git -C "$REPO" ls-files -z -- misc/xephyguard-screen/gateway | tar -C "$REPO" --null --no-recursion -T - -cf - | tar -C "$WORK/gw" -xf -
GOTOOLCHAIN=go$GO_VERSION GOFLAGS=-mod=readonly CGO_ENABLED=0 GOOS=linux GOARCH=amd64 \
    go -C "$WORK/gw/misc/xephyguard-screen/gateway" build -trimpath -ldflags="-s -w" -o "$P/screen/xephyguard-screen-gateway" .
chmod 0755 "$P/screen/xephyguard-screen-gateway"

echo "== package"
install -m 0755 "$HERE/xephyguard-server" "$ROOT/usr/bin/xephyguard-server"
sed -e "s/@@VERSION@@/$VERSION/" -e "s/@@SIZE@@/$(du -sk "$P" | cut -f1)/" "$HERE/debian/control.in" > "$ROOT/DEBIAN/control"
install -m 0755 "$HERE/debian/postinst" "$ROOT/DEBIAN/postinst"
install -m 0755 "$HERE/debian/prerm" "$ROOT/DEBIAN/prerm"
install -m 0755 "$HERE/debian/postrm" "$ROOT/DEBIAN/postrm"
chmod -R go-w "$ROOT"
mkdir -p "$REPO/misc/dist"
OUT=$REPO/misc/dist/xephyguard-server_${VERSION}_amd64.deb
dpkg-deb --root-owner-group --build "$ROOT" "$OUT"
sha256sum "$OUT"

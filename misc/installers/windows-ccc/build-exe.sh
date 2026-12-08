#!/usr/bin/env bash
# Stages the native CCC for Windows (DECISIONS #34) in dist/xephyguard-server-<version>-win64/: the program folder
# the NSIS script (plan step 5.2) packs. Runs on Linux (Ubuntu 24.04), not as root. Needs network on the first run
# (pinned downloads, wheels, composer, npm); downloads are cached in ~/.cache/xephyguard-exe and checked against
# pins.env / wheels-win.lock on every run.
set -euo pipefail
umask 022
VERSION=${1:-0.1.0}
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../../.." && pwd)
CACHE=${XG_CACHE_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/xephyguard-exe}
[[ $VERSION =~ ^[0-9][0-9A-Za-z.+~]*$ ]] || { echo "bad version: $VERSION" >&2; exit 2; }
for t in git composer npm curl sha256sum unzip php8.3 python3 go; do
    command -v "$t" >/dev/null || { echo "missing build tool: $t" >&2; exit 1; }
done
# shellcheck source=pins.env
. "$HERE/pins.env"

WORK=$(mktemp -d "${XG_WORK_DIR:-/var/tmp}/xg-exe.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
P=$WORK/xephyguard-server-$VERSION-win64
SITE=$P/python/Lib/site-packages
mkdir -p "$P/services" "$P/winsw" "$P/redist" "$SITE" "$CACHE/wheels-win"

# fetch NAME: downloads ${NAME_URL} to the cache unless ${NAME_FILE} there already has ${NAME_SHA256}.
fetch() {
    local file=${1}_FILE url=${1}_URL sha=${1}_SHA256
    local f=$CACHE/${!file}
    if ! echo "${!sha}  $f" | sha256sum -c --status 2>/dev/null; then
        curl -fL --proto '=https' --retry 3 -o "$f.part" "${!url}"
        mv -f "$f.part" "$f"
        echo "${!sha}  $f" | sha256sum -c --status || { echo "SHA-256 mismatch: $f" >&2; exit 1; }
    fi
}

echo "== repo files (tracked only, so no .env, database or archive can slip in)"
git -C "$REPO" ls-files -z -- server data analysis/xg_analysis proxy/xg_netpolicy proxy/addons misc/ccc-deploy/native \
        misc/ccc-deploy/services/discovery.py ':!server/tests' |
    tar -C "$REPO" --null --no-recursion -T - -cf - | tar -C "$P" -xf -
mv "$P/misc/ccc-deploy" "$P/ccc-deploy"   # the installed layout has no misc/
rmdir "$P/misc"
mv "$P/ccc-deploy/services/discovery.py" "$P/services/"
rmdir "$P/ccc-deploy/services"

echo "== PHP packages (composer.lock, no dev)"
composer install --working-dir="$P/server" --no-dev --no-scripts --no-interaction --no-progress \
    --prefer-dist --optimize-autoloader
# The program dir is read-only once installed: write bootstrap/cache now.
(cd "$P/server" && env -i PATH="$PATH" LARAVEL_STORAGE_PATH="$P/server/storage" php8.3 artisan package:discover --ansi)

echo "== web assets (package-lock.json)"
(cd "$P/server" && npm ci --no-audit --no-fund && npm run build)
rm -rf "$P/server/node_modules" "$P/server/public/hot" "$P/server/storage/logs/"*.log

echo "== PHP ($PHP_FILE)"
fetch PHP
unzip -q "$CACHE/$PHP_FILE" -d "$P/php" -x 'dev/*' 'php.ini-*'
install -m 0644 "$HERE/php.ini" "$P/php/php.ini"

echo "== nginx ($NGINX_FILE)"
fetch NGINX
unzip -q "$CACHE/$NGINX_FILE" -d "$WORK/nginx" -x '*/html/*' '*/logs/*' '*/temp/*'
mv "$WORK/nginx/${NGINX_FILE%.zip}" "$P/nginx"   # runs with -p <data dir>: logs and temp live there

echo "== MySQL ($MYSQL_FILE): server, client tools for backup, no debug builds, tests or headers"
fetch MYSQL
m=${MYSQL_FILE%.zip}
unzip -q "$CACHE/$MYSQL_FILE" -d "$WORK/mysql" "$m/bin/mysqld.exe" "$m/bin/mysql.exe" "$m/bin/mysqldump.exe" \
    "$m/bin/mysqladmin.exe" "$m/bin/*.dll" "$m/share/*" "$m/lib/plugin/*.dll" "$m/LICENSE" "$m/README" \
    -x '*-debug.*' '*/debug/*'
mv "$WORK/mysql/$m" "$P/mysql"

echo "== Python embeddable ($PYTHON_FILE)"
fetch PYTHON
unzip -q "$CACHE/$PYTHON_FILE" -d "$P/python"
pth=$(cd "$P/python" && ls python3*._pth)
# The ._pth is the whole sys.path (isolated, no site, no current folder): the stdlib zip, the wheels, our code.
printf '%s\r\n' "${pth%._pth}.zip" . 'Lib\site-packages' '..\analysis' '..\proxy' > "$P/python/$pth"

echo "== Python wheelhouse (wheels-win.lock)"
WIN=(--platform win_amd64 --python-version 3.13 --implementation cp --only-binary=:all: --no-deps --require-hashes)
PIP=(python3 -I -m pip --disable-pip-version-check)
"${PIP[@]}" download -q "${WIN[@]}" -d "$CACHE/wheels-win" -r "$HERE/wheels-win.lock"
"${PIP[@]}" install -q "${WIN[@]}" --no-index --find-links "$CACHE/wheels-win" --no-compile --target "$SITE" \
    -r "$HERE/wheels-win.lock"
rm -rf "${SITE:?}/bin" "${SITE:?}/Scripts"   # console scripts; services use "python -m"

echo "== screen gateway (Go $GO_VERSION, tracked sources only; DECISIONS #37)"
mkdir -p "$WORK/gw" "$P/screen"
git -C "$REPO" ls-files -z -- misc/xephyguard-screen/gateway | tar -C "$REPO" --null --no-recursion -T - -cf - | tar -C "$WORK/gw" -xf -
GOTOOLCHAIN=go$GO_VERSION GOFLAGS=-mod=readonly CGO_ENABLED=0 GOOS=windows GOARCH=amd64 \
    go -C "$WORK/gw/misc/xephyguard-screen/gateway" build -trimpath -ldflags="-s -w" -o "$P/screen/xephyguard-screen-gateway.exe" .
chmod 0755 "$P/screen/xephyguard-screen-gateway.exe"

echo "== native code runner (Go $GO_VERSION, tracked sources only; DECISIONS #41)"
mkdir -p "$WORK/runner" "$P/runner"
git -C "$REPO" ls-files -z -- misc/runner | tar -C "$REPO" --null --no-recursion -T - -cf - | tar -C "$WORK/runner" -xf -
GOTOOLCHAIN=go$GO_VERSION GOFLAGS=-mod=readonly CGO_ENABLED=0 GOOS=windows GOARCH=amd64 \
    go -C "$WORK/runner/misc/runner" build -trimpath -ldflags="-s -w" -o "$P/runner/xephyguard-runner.exe" .
chmod 0755 "$P/runner/xephyguard-runner.exe"

echo "== runner toolchains: MinGW-w64 ($MINGW_FILE), Python ($PYTHON_FILE), Temurin JDK ($JDK_FILE)"
fetch MINGW
# No default-manifest.o: gcc adds it through the spec function %:if-exists(), which does not quote the path, so every
# link fails when the program folder has a space (C:\Program Files\...). Without the file the spec adds nothing.
unzip -q "$CACHE/$MINGW_FILE" -d "$WORK/mingw" \
    -x 'mingw64/share/doc/*' 'mingw64/share/man/*' 'mingw64/share/info/*' 'mingw64/share/locale/*' \
       'mingw64/bin/gdb*.exe' 'mingw64/bin/*gfortran*.exe' 'mingw64/libexec/gcc/*/*/f951.exe' \
       'mingw64/x86_64-w64-mingw32/lib/default-manifest.o'
mv "$WORK/mingw/mingw64" "$P/runner/mingw"
[ ! -e "$P/runner/mingw/x86_64-w64-mingw32/lib/default-manifest.o" ] ||
    { echo "default-manifest.o must not be staged (gcc cannot link from a path with spaces)" >&2; exit 1; }

# Clean runner-only Python embeddable (default ._pth: stdlib zip only, no mitmproxy / sklearn / CCC code).
unzip -q "$CACHE/$PYTHON_FILE" -d "$P/runner/python"

fetch JDK
unzip -q "$CACHE/$JDK_FILE" -d "$WORK/jdk" -x '*/lib/src.zip' '*/demo/*' '*/man/*'
jdk_dir=$(find "$WORK/jdk" -mindepth 1 -maxdepth 1 -type d)
[ "$(printf '%s\n' "$jdk_dir" | wc -l)" -eq 1 ] && [ -d "$jdk_dir" ] || { echo "unexpected JDK zip root" >&2; exit 1; }
mv "$jdk_dir" "$P/runner/jdk"

echo "== firstrun.ps1 (run by the NSIS script after the files are copied)"
install -m 0644 "$HERE/firstrun.ps1" "$P/firstrun.ps1"
install -m 0644 "$HERE/xephyguard-server.ps1" "$P/xephyguard-server.ps1"   # Start menu: start / stop / status
install -m 0644 "$HERE/xephyguard-control.ps1" "$P/xephyguard-control.ps1"   # control panel window (DECISIONS #38)
install -m 0644 "$HERE/../windows/app.ico" "$P/app.ico"

echo "== WinSW, vc_redist"
fetch WINSW
install -m 0755 "$CACHE/$WINSW_FILE" "$P/winsw/WinSW-x64.exe"
fetch VCREDIST
install -m 0755 "$CACHE/$VCREDIST_FILE" "$P/redist/vc_redist.x64.exe"

for f in php/php.exe php/php-cgi.exe php/ext/php_pdo_mysql.dll nginx/nginx.exe nginx/conf/mime.types \
        mysql/bin/mysqld.exe mysql/share/english/errmsg.sys python/python.exe "python/${pth%._pth}.zip" \
        "$SITE/mitmproxy_windows" "$SITE/sklearn" server/vendor/autoload.php server/public/build/manifest.json \
        winsw/WinSW-x64.exe redist/vc_redist.x64.exe services/discovery.py firstrun.ps1 xephyguard-server.ps1 screen/xephyguard-screen-gateway.exe \
        runner/xephyguard-runner.exe runner/mingw/bin/gcc.exe runner/mingw/bin/g++.exe runner/python/python.exe \
        runner/jdk/bin/javac.exe runner/jdk/bin/java.exe \
        xephyguard-control.ps1 app.ico; do
    [ -e "$f" ] || [ -e "$P/$f" ] || { echo "staging incomplete, missing: $f" >&2; exit 1; }
done
chmod -R go-w "$P"
mkdir -p "$REPO/misc/dist"
OUT=$REPO/misc/dist/$(basename "$P")
rm -rf "$OUT"
mv "$P" "$OUT"
echo "staged $OUT ($(du -sm "$OUT" | cut -f1) MB)"

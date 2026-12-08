#!/usr/bin/env bash
# Checks pins.env (https URL ending in the file name, SHA-256), that wheels-win.lock pins the Linux versions with
# only mitmproxy's platform wheels swapped, covers the requirements, and (when build-exe.sh has filled the wheel
# cache) that every dependency a wheel needs on win32 / CPython 3.13 is in the lock at an allowed version.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
CACHE=${XG_CACHE_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/xephyguard-exe}
fail=0
# shellcheck source=pins.env
. "$HERE/pins.env"
for n in PHP NGINX MYSQL PYTHON WINSW VCREDIST MINGW JDK; do
    file=${n}_FILE url=${n}_URL sha=${n}_SHA256
    [[ ${!url} == https://*/"${!file}" ]] || { echo "FAIL: $n URL is not https or does not end in ${!file}"; fail=1; }
    [[ ${!sha} =~ ^[0-9a-f]{64}$ ]] || { echo "FAIL: $n SHA-256 is not 64 hex digits"; fail=1; }
done

lock=$HERE/wheels-win.lock
if grep -v '^#' "$lock" | grep -vqE '^[a-z0-9.-]+==[^ ]+ --hash=sha256:[0-9a-f]{64}$'; then
    echo "FAIL: unpinned line in wheels-win.lock"; fail=1
fi
want=$( (grep -v '^#' "$HERE/../linux-ccc/wheels.lock" | cut -d' ' -f1 | grep -v '^mitmproxy-linux=='
         grep -E '^mitmproxy-rs==' "$HERE/../linux-ccc/wheels.lock" | sed -E 's/^mitmproxy-rs==([^ ]+).*/mitmproxy-windows==\1/'
         echo 'pydivert==3.1.3') | sort)
[ "$want" = "$(grep -v '^#' "$lock" | cut -d' ' -f1 | sort)" ] ||
    { echo "FAIL: wheels-win.lock names/versions differ from linux-ccc/wheels.lock beyond the platform wheels"; fail=1; }
# pyarrow is left out on purpose (linux-ccc/wheels.lock header).
for req in $(sed -E '/^[[:space:]]*(#|$)/d; s/[<>=!~ ;[].*//' "$HERE/../../../analysis/requirements.txt" "$HERE/../../../proxy/requirements.txt"); do
    [ "$req" = pyarrow ] && continue
    grep -qi "^$req==" "$lock" || { echo "FAIL: $req is not in wheels-win.lock"; fail=1; }
done

if compgen -G "$CACHE/wheels-win/*.whl" > /dev/null; then
    python3 -I - "$CACHE/wheels-win" "$lock" <<'PY' || fail=1
import glob, os, re, sys, zipfile
from pip._vendor.packaging.requirements import Requirement
from pip._vendor.packaging.utils import canonicalize_name
env = {'sys_platform': 'win32', 'os_name': 'nt', 'platform_system': 'Windows', 'platform_machine': 'AMD64',
       'python_version': '3.13', 'python_full_version': '3.13.17', 'implementation_name': 'cpython',
       'platform_python_implementation': 'CPython', 'extra': ''}
pinned = {canonicalize_name(l.split('==')[0]): l.split('==')[1].split()[0]
          for l in open(sys.argv[2]) if l.strip() and not l.startswith('#')}
bad = 0
for w in glob.glob(os.path.join(sys.argv[1], '*.whl')):
    z = zipfile.ZipFile(w)
    meta = z.read(next(n for n in z.namelist() if n.endswith('.dist-info/METADATA'))).decode()
    name = canonicalize_name(re.search(r'^Name: (.+)$', meta, re.M).group(1).strip())
    if name not in pinned:
        continue   # an older cached wheel
    for line in meta.splitlines():
        if not line.startswith('Requires-Dist:'):
            continue
        r = Requirement(line.split(':', 1)[1].strip())
        if r.marker and not r.marker.evaluate(env):
            continue
        dep = canonicalize_name(r.name)
        if pinned.get(dep) is None or pinned[dep] not in r.specifier:
            print(f'FAIL: {name} needs {r} on win32, wheels-win.lock has {pinned.get(dep)}'); bad = 1
sys.exit(bad)
PY
else
    echo "skip: dependency closure (no wheels in $CACHE/wheels-win; run build-exe.sh once)"
fi

# The NSIS script stops / deletes the services by name: same set as the WinSW templates.
nsi_ids=$(sed -n '/^!macro ForEachService/,/^!macroend/p' "$HERE/xephyguard-server.nsi" | grep -oE 'xephyguard-[a-z]+' | sort)
xml_ids=$(cd "$HERE/../../ccc-deploy/native/winsw" && ls ./*.xml.in | sed -E 's#^\./(.*)\.xml\.in$#\1#' | sort)
[ "$nsi_ids" = "$xml_ids" ] || { echo "FAIL: xephyguard-server.nsi services differ from ccc-deploy/native/winsw"; fail=1; }
# Top-level folders build-exe.sh stages: $P/<name>, and the first part of each path it takes from git ls-files.
staged=$( (grep -oE '\$P/[a-z-]+' "$HERE/build-exe.sh" | cut -d/ -f2
           sed -n '/ls-files/,/tar -C/p' "$HERE/build-exe.sh" | sed 's/.* -- //' | tr ' ' '\n' |
               grep -E '^[a-z][a-z-]*(/|$)' | cut -d/ -f1) | sort -u)
for d in $(grep -oE 'RMDir /r "\$INSTDIR\\[a-z-]+"' "$HERE/xephyguard-server.nsi" | sed -E 's/.*\\([a-z-]+)"$/\1/'); do
    grep -qx "$d" <<< "$staged" || { echo "FAIL: uninstaller removes $d, which build-exe.sh does not stage"; fail=1; }
done
# firstrun.ps1 reads exactly the XG_SETUP_* variables the NSIS script sets, is staged, and builds no command strings.
nsi_env=$(grep -oE 'SetEnv "XG_SETUP_[A-Z_]+"' "$HERE/xephyguard-server.nsi" | grep -oE 'XG_SETUP_[A-Z_]+' | sort -u)
ps_env=$(grep -oE "Get-Input 'XG_SETUP_[A-Z_]+'" "$HERE/firstrun.ps1" | grep -oE 'XG_SETUP_[A-Z_]+' | sort -u)
[ -n "$nsi_env" ] && [ "$nsi_env" = "$ps_env" ] || { echo "FAIL: firstrun.ps1 inputs differ from the XG_SETUP_* the NSIS script sets"; fail=1; }
for ps in firstrun xephyguard-server xephyguard-control; do
    grep -q "install -m 0644 \"\$HERE/$ps.ps1\" \"\$P/$ps.ps1\"" "$HERE/build-exe.sh" || { echo "FAIL: build-exe.sh does not stage $ps.ps1"; fail=1; }
    grep -q "Delete \"\$INSTDIR\\\\$ps.ps1\"" "$HERE/xephyguard-server.nsi" || { echo "FAIL: the uninstaller leaves $ps.ps1"; fail=1; }
    # Start-Process only for the one UAC relaunch of the two Start menu scripts (fixed arguments).
    if grep -niE 'Invoke-Expression|\biex\b|cmd(\.exe)? +/c|Start-Process' "$HERE/$ps.ps1" | grep -vE '^[0-9]+:    Start-Process -FilePath \(Join-Path \$PSHOME .powershell.exe.\) -ArgumentList \$argv -Verb RunAs$'; then
        echo "FAIL: $ps.ps1 runs a command string; use & exe @(args)"; fail=1
    fi
done
# Every action a Start menu shortcut passes is one xephyguard-server.ps1 accepts.
for a in $(grep -oE '^  !insertmacro ControlShortcut "[^"]+" "[a-z]+"' "$HERE/xephyguard-server.nsi" | grep -oE '"[a-z]+"$' | tr -d '"'); do
    grep -qE "ValidateSet\(([^)]*)'$a'" "$HERE/xephyguard-server.ps1" || { echo "FAIL: shortcut action $a is not in xephyguard-server.ps1"; fail=1; }
done
[ "$(grep -c '^  !insertmacro ControlShortcut' "$HERE/xephyguard-server.nsi")" = 3 ] || { echo "FAIL: expected 3 control shortcuts"; fail=1; }
# Control panel: it names every service, both shortcuts and the finish page run it with the switch it accepts, and the
# icon and desktop shortcut it brings are staged and uninstalled.
panel_ids=$(sed -n '/^\$KNOWN = /,/^}/p' "$HERE/xephyguard-control.ps1" | grep -oE "^    'xephyguard-[a-z]+'" | grep -oE 'xephyguard-[a-z]+' | sort)
[ "$panel_ids" = "$xml_ids" ] || { echo "FAIL: xephyguard-control.ps1 services differ from ccc-deploy/native/winsw"; fail=1; }
# PowerShell names ignore case: $dashboard (a button) once overwrote $DASHBOARD (the URL). No two script-level
# variables may differ only in case.
clash=$(grep -oE '^\$[A-Za-z_][A-Za-z0-9_]* =' "$HERE/xephyguard-control.ps1" | sed 's/ =$//' | sort -u | tr 'A-Z' 'a-z' | sort | uniq -d)
[ -z "$clash" ] || { echo "FAIL: xephyguard-control.ps1 variables differ only in case: $clash"; fail=1; }
grep '^!define PANEL_ARGS ' "$HERE/xephyguard-server.nsi" | grep -qF -- '-File "$INSTDIR\xephyguard-control.ps1" -Detach' &&
    grep -qF 'param([switch]$Detach)' "$HERE/xephyguard-control.ps1" &&
    [ "$(grep -cF '${PANEL_ARGS}' "$HERE/xephyguard-server.nsi")" = 3 ] ||
    { echo "FAIL: the Start menu, desktop and finish page must run xephyguard-control.ps1 -Detach"; fail=1; }
grep -qF 'install -m 0644 "$HERE/../windows/app.ico" "$P/app.ico"' "$HERE/build-exe.sh" && [ -s "$HERE/../windows/app.ico" ] &&
    grep -qF 'Delete "$INSTDIR\app.ico"' "$HERE/xephyguard-server.nsi" &&
    grep -qF 'Delete "$DESKTOP\XephyGuard Control Panel.lnk"' "$HERE/xephyguard-server.nsi" ||
    { echo "FAIL: app.ico or the desktop shortcut is not staged / uninstalled"; fail=1; }
# Files are copied / removed only after the services have stopped (a running mysqld locks its DLLs).
[ "$(grep -c '^  !insertmacro ForEachService "stop"' "$HERE/xephyguard-server.nsi")" = 1 ] &&
    [ "$(grep -c '^  !insertmacro StopServicesAndWait' "$HERE/xephyguard-server.nsi")" = 2 ] ||
    { echo "FAIL: stop the services with StopServicesAndWait (install and uninstall), not a bare sc.exe stop"; fail=1; }
# gcc links from C:\Program Files\... only without default-manifest.o (its %:if-exists() path is not quoted).
grep -qF "'mingw64/x86_64-w64-mingw32/lib/default-manifest.o'" "$HERE/build-exe.sh" &&
    grep -qF '[ ! -e "$P/runner/mingw/x86_64-w64-mingw32/lib/default-manifest.o" ]' "$HERE/build-exe.sh" ||
    { echo "FAIL: build-exe.sh must leave default-manifest.o out of the runner MinGW"; fail=1; }
# The Go pin for the screen gateway and code runner matches both go.mod files and the Docker builder image.
gomod=$(sed -n 's/^go //p' "$HERE/../../xephyguard-screen/gateway/go.mod")
runner_go=$(sed -n 's/^go //p' "$HERE/../../runner/go.mod")
docker_go=$(sed -n 's/^FROM golang:\([0-9.]*\)-.*/\1/p' "$HERE/../../ccc-deploy/docker/screen-gateway.Dockerfile")
[ "$GO_VERSION" = "$gomod" ] && [ "$GO_VERSION" = "$runner_go" ] && [ "$GO_VERSION" = "$docker_go" ] ||
    { echo "FAIL: GO_VERSION=$GO_VERSION, gateway go.mod $gomod, runner go.mod $runner_go, Dockerfile $docker_go"; fail=1; }
# Uninstall cleans up the firewall group, LocalMachine\Root lab CA, and asks before deleting $DATADIR.
uninst=$(sed -n '/^Section "Uninstall"/,/^SectionEnd/p' "$HERE/xephyguard-server.nsi")
grep -qF "Get-NetFirewallRule -Group 'XephyGuard Server' | Remove-NetFirewallRule" <<< "$uninst" &&
    grep -qF 'Cert:\LocalMachine\Root\' <<< "$uninst" &&
    grep -qF 'MessageBox MB_YESNO' <<< "$uninst" &&
    grep -qF 'RMDir /r "$DATADIR"' <<< "$uninst" ||
    { echo "FAIL: NSIS Uninstall must remove firewall group, LocalMachine\\Root CA, and ask before deleting \$DATADIR"; fail=1; }
[ "$fail" = 0 ] && echo "windows-ccc tests passed"
exit "$fail"

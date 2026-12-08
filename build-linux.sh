#!/usr/bin/env bash
# Builds the installers on Linux. Results go to misc/dist/.
#
#   ./build-linux.sh                            student PC agent, Linux .deb
#   ./build-linux.sh server VERSION             server, Linux .deb              (big downloads on the first run)
#   ./build-linux.sh server-windows VERSION     server, Windows Setup .exe      (big downloads on the first run)
#
# The Windows agent needs Microsoft's compiler: run build-windows.ps1 on a Windows PC.
set -euo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
TARGET="${1:-agent}"
mkdir -p "$ROOT/misc/dist"

need_version() { [[ -n "${1:-}" ]] || { echo "Give a version, e.g. ./build-linux.sh $TARGET 0.1.8" >&2; exit 2; }; }

case "$TARGET" in
  agent)
    B="$ROOT/agent/build-rel"
    cmake -S "$ROOT/agent" -B "$B" -DCMAKE_BUILD_TYPE=Release -DXG_BUILD_TESTS=OFF
    # 6 jobs and a memory cap: a full parallel build freezes an 8 GB machine.
    run=(nice)
    if systemd-run --user --scope -q true 2>/dev/null; then
      run=(systemd-run --user --scope -q -p MemoryMax=5G -p MemorySwapMax=0 nice)
    fi
    "${run[@]}" cmake --build "$B" -j6
    rm -f "$B"/*.deb
    (cd "$B" && cpack -G DEB)
    cp "$B"/*.deb "$ROOT/misc/dist/"
    ls -lh "$ROOT"/misc/dist/xephyguard-agent_*.deb ;;
  server)
    need_version "${2:-}"
    bash "$ROOT/misc/installers/linux-ccc/build-deb.sh" "$2" ;;
  server-windows)
    need_version "${2:-}"
    command -v makensis >/dev/null || { echo "missing build tool: makensis (sudo apt install nsis)" >&2; exit 1; }
    bash "$ROOT/misc/installers/windows-ccc/build-exe.sh" "$2"
    makensis -V2 "-DVERSION=$2" "$ROOT/misc/installers/windows-ccc/xephyguard-server.nsi"
    ls -lh "$ROOT/misc/dist/XephyGuard-Server-Setup-$2.exe" ;;
  -h|--help|help) sed -n '2,8p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' ;;
  *) echo "Unknown target: $TARGET (agent, server, server-windows)" >&2; exit 2 ;;
esac

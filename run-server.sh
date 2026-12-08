#!/usr/bin/env bash
# Runs the XephyGuard server (CCC) on Linux with Docker.
#
#   ./run-server.sh            start (the first time it also does the setup: builds images, database, certificates)
#   ./run-server.sh stop       stop, data is kept
#   ./run-server.sh restart    restart (add --rebuild after a code change)
#   ./run-server.sh status     what runs, dashboard URL, CA fingerprint
#   ./run-server.sh setup      run the first-time setup again (data is kept)
#
# Extra options are passed on, e.g. ./run-server.sh start --mode native. The work is done by scripts/server/*.sh.
set -euo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
S="$ROOT/scripts/server"
CMD="${1:-start}"
[[ $# -gt 0 ]] && shift

# True when neither the local Docker database nor another configured server exists yet.
needs_setup() {
  # shellcheck source=scripts/server/_common.sh
  source "$S/_common.sh"
  case "$(xg_detect_mode auto)" in
    none) return 0 ;;
    docker)
      xg_docker_daemon_ok || xg_die "Docker is not running (or this user may not use it). Try: sudo systemctl start docker"
      ! docker volume inspect xephyguard-local_xg_local_mysql >/dev/null 2>&1 ;;
    *) return 1 ;;
  esac
}

case "$CMD" in
  start)
    if [[ $# -eq 0 ]] && needs_setup; then
      echo "First run: setting up the server (building the images can take several minutes)..."
      exec bash "$S/setup-server-docker.sh"
    fi
    exec bash "$S/start-server.sh" "$@" ;;
  stop)    exec bash "$S/stop-server.sh" "$@" ;;
  restart) exec bash "$S/start-server.sh" --restart "$@" ;;
  status)  exec bash "$S/status-server.sh" "$@" ;;
  setup)   exec bash "$S/setup-server-docker.sh" "$@" ;;
  -h|--help|help) sed -n '2,10p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' ;;
  *) echo "Unknown command: $CMD (start, stop, restart, status, setup)" >&2; exit 2 ;;
esac

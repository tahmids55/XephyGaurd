"""Native CCC proxy service: mitmdump in explicit (PAC) mode plus the policy generator, one process.

    python -m xg_netpolicy.launcher [--data-dir DIR]

Replaces proxy-entrypoint.sh and the netpolicy sidecar on a native install (proxy_only), Linux and
Windows. Under the data dir: net/state.json (or $XG_NET_STATE) -> net/proxy.json, mitmproxy/ (confdir
holding the lab CA), logs/proxy-events.jsonl. It refuses to start without the lab CA: mitmproxy would
otherwise create its own, which no lab PC trusts.
"""
from __future__ import annotations

import argparse
import logging
import os
import pathlib
import sys
import threading

from . import generate

log = logging.getLogger("xg-launcher")

ADDON = pathlib.Path(__file__).resolve().parent.parent / "addons" / "xephyguard_addon.py"
LISTEN = "regular@0.0.0.0:8080"


def default_data_dir() -> pathlib.Path:
    if sys.platform == "win32":
        return pathlib.Path(os.environ.get("ProgramData") or r"C:\ProgramData") / "XephyGuard"
    return pathlib.Path("/var/lib/xephyguard")


def state_path(data: pathlib.Path) -> pathlib.Path:
    env = os.environ.get("XG_NET_STATE", "").strip()
    return pathlib.Path(env) if env else data / "net" / "state.json"


def mitmdump_args(data: pathlib.Path, state: pathlib.Path) -> list[str]:
    return [
        "--mode", LISTEN,
        "--showhost",
        "--set", f"confdir={data / 'mitmproxy'}",
        "--set", "block_global=false",
        "--set", "connection_strategy=lazy",
        "--set", "termlog_verbosity=warn",
        "-s", str(ADDON),
        "--set", f"xg_policy={state.parent / 'proxy.json'}",
        "--set", f"xg_events_fallback={data / 'logs' / 'proxy-events.jsonl'}",
    ]


def ca_problem(confdir: pathlib.Path) -> str | None:
    pem = confdir / "mitmproxy-ca.pem"
    try:
        content = pem.read_bytes()
    except OSError as e:
        return f"cannot read the lab CA {pem}: {e.strerror}"
    if b"PRIVATE KEY-----" not in content or b"-----BEGIN CERTIFICATE-----" not in content:
        return f"{pem} must hold the lab CA private key and certificate (PEM)"
    return None


def refresh(state: pathlib.Path, last: str | None) -> tuple[str | None, str | None]:
    """One generator pass -> (digest for the next pass, error text). A failed pass is retried."""
    try:
        return generate.sync(state, state.parent, last, native=True), None
    except Exception as e:  # noqa: BLE001 - a dead watcher would silently freeze the policy
        return last, f"{type(e).__name__}: {e}"


def watch(state: pathlib.Path, last: str | None, stop: threading.Event, interval: float = 1.0) -> None:
    reported = None
    while not stop.wait(interval):
        last, error = refresh(state, last)
        if error and error != reported:
            log.error("policy update failed, retrying: %s", error)
        reported = error


def main(argv: list[str] | None = None, mitmdump=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--data-dir", type=pathlib.Path, help=f"default: {default_data_dir()}")
    a = ap.parse_args(argv)
    data = a.data_dir or default_data_dir()
    problem = ca_problem(data / "mitmproxy")
    if problem:
        print(f"xg-launcher: {problem}", file=sys.stderr)
        return 1
    if mitmdump is None:
        from mitmproxy.tools.main import mitmdump
    state = state_path(data)
    last, error = refresh(state, None)  # proxy.json should exist before the first connection
    if error:
        log.error("policy update failed, retrying: %s", error)
    stop = threading.Event()
    watcher = threading.Thread(target=watch, args=(state, last, stop), daemon=True)
    watcher.start()
    try:
        mitmdump(mitmdump_args(data, state))
    finally:
        stop.set()
        watcher.join(timeout=5)
    return 0


if __name__ == "__main__":
    sys.exit(main())

#!/usr/bin/env python3
"""XephyGuard red-team harness.

Runs on the CCC. For each scenario it executes the attack on a target lab PC over SSH while a Test
session is active, then asks the CCC (internal API on 127.0.0.1:8000) what it observed. Produces
results.csv and a bypass table (markdown + LaTeX) with no manual data entry, except for scenarios
that are manual by nature (phone hotspot), which are recorded with `record`.

    redteam.py run --target student@192.168.10.21 --scenarios eval/scenarios/linux.yaml --out eval/results/run1
    redteam.py run --target student@192.168.10.21 --scenarios eval/scenarios/allowlist.yaml --ccc 192.168.10.2 \
        --proxy 192.168.10.2:8080 --out eval/results/allowlist                (F135, an allowlist session)
    redteam.py record --out eval/results/run1 behavior.phone_hotspot detected
    redteam.py table  --out eval/results/run1
"""
from __future__ import annotations

import argparse
import csv
import json
import os
import pathlib
import re
import shlex
import subprocess
import sys
import time
import urllib.parse
import urllib.request
from dataclasses import asdict, dataclass, fields

import yaml

OUTCOMES = ("blocked", "detected", "missed", "skipped")
# A scenario whose CCC evidence could not be read: not an attempt, so not in the bypass rate (I-EVAL-4).
ERROR = "error"


@dataclass
class Result:
    id: str
    layer: str
    title: str
    outcome: str
    blocked: bool
    detected: bool
    time_to_detect_s: float | None
    evidence: str
    stdout: str
    started_ms: int


def ssh(target: str, cmd: str, timeout: int) -> tuple[int, str]:
    if target in ("local", "localhost"):
        p = subprocess.run(["bash", "-lc", cmd], capture_output=True, text=True, timeout=timeout, check=False)
    else:
        p = subprocess.run(["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=5", target, cmd],
                           capture_output=True, text=True, timeout=timeout, check=False)
    return p.returncode, (p.stdout + p.stderr).strip()


def ccc_results(api: str, token: str, pc_ip: str, since_ms: int) -> dict:
    q = urllib.parse.urlencode({"pc_ip": pc_ip, "since_ms": since_ms})
    req = urllib.request.Request(f"{api}/api/internal/eval/results?{q}", headers={"Authorization": f"Bearer {token}",
                                                                                   "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=10) as r:
        return json.loads(r.read())


def fetch_results(api: str, token: str, pc_ip: str, since_ms: int, tries: int = 3,
                  delay_s: float = 1.0) -> tuple[dict | None, str]:
    """ccc_results with retries: (results, "") or (None, last error) after `tries` failures (I-EVAL-4)."""
    err = ""
    for i in range(tries):
        try:
            return ccc_results(api, token, pc_ip, since_ms), ""
        except (OSError, ValueError) as e:   # URLError/HTTPError/timeouts are OSError; bad JSON is ValueError
            err = f"{type(e).__name__}: {e}"
            if i + 1 < tries:
                time.sleep(delay_s)
    return None, err


def preflight(api: str, token: str, pc_ip: str, allowlist: bool = False) -> tuple[list[str], dict]:
    """Problems that make a run meaningless (I-EVAL-6): CCC unreachable, unknown or unenrolled PC, no Test
    session. With `allowlist` (a scenario file with `session: allowlist`, F135) the PC must instead be on an
    allowlist in a running Test or Practice session. Returns (problems, what the CCC said)."""
    res, err = fetch_results(api, token, pc_ip, int(time.time() * 1000))
    if res is None:
        return [f"the CCC did not answer ({err})"], {}
    state = {k: res.get(k) for k in ("pc", "enrolled", "effective_mode", "session", "allowlist", "network_mode")}
    problems = []
    if not res.get("pc"):
        problems.append(f"the CCC knows no active PC at {pc_ip}")
    elif not res.get("enrolled"):
        problems.append(f"{res['pc'].get('name', pc_ip)} has no enrolled agent")
    if "effective_mode" not in res:
        problems.append("the CCC does not report the PC's mode (server older than eval Step 3)")
    elif allowlist:
        if "allowlist" not in res:
            problems.append("the CCC does not report allowlists (server older than allowlist Step 10)")
        elif not res.get("session") or res.get("effective_mode") not in ("test", "practice"):
            problems.append(f"the PC is in {res.get('effective_mode') or 'no'} mode, not in a Test or Practice session")
        elif not res.get("allowlist"):
            problems.append("the PC is not on an allowlist (its profile picks no allowlist template)")
    elif res.get("effective_mode") != "test":
        problems.append(f"the PC is in {res.get('effective_mode') or 'no'} mode, not in a Test session")
    return problems, state


# the only network mode (DECISIONS #42: gateway mode removed, kept on branch with-gateway). allowlist.yaml keeps
# the gateway case at the top level for the proxy unit tests; the harness always runs `modes.proxy_only` over it.
NET_MODE = "proxy_only"
# keys a scenario's `modes.<net mode>` may override
MODE_KEYS = ("run", "blocked_if", "expect", "manual", "save", "cleanup", "destructive", "timeout_s", "layer")


def for_mode(sc: dict, mode: str) -> dict:
    """The scenario as run in network mode `mode`: its `modes.<mode>` keys over the top-level ones. A
    scenario without `modes` is the same in every mode."""
    over = (sc.get("modes") or {}).get(mode) or {}
    bad = set(over) - set(MODE_KEYS)
    if bad:
        raise ValueError(f"{sc['id']}: modes.{mode} may not set {sorted(bad)}")
    return {**sc, **over}


def run_cleanup(target: str, cmd: str | None) -> None:
    """Undoes a scenario on the PC; never raises, so the next scenario and the results file are not lost."""
    if not cmd:
        return
    try:
        rc, out = ssh(target, cmd, 60)
        if rc != 0:
            print(f"    !! cleanup exited {rc}: {out[-200:]}", flush=True)
    except Exception as e:  # noqa: BLE001 - a failed cleanup must be reported, not end the run
        print(f"    !! cleanup failed: {type(e).__name__}: {e}", flush=True)


def expand_ccc(cmd: str, ccc: str, placeholder: str = "@CCC@", option: str = "--ccc") -> str:
    """Replaces @CCC@ (or `placeholder`, e.g. @PROXY@) in a scenario command with the quoted-safe host
    (letters, digits, dots, dashes, colons)."""
    if not re.fullmatch(r"[A-Za-z0-9.:\-]+", ccc):
        raise ValueError(f"bad {option} value: {ccc!r}")
    return cmd.replace(placeholder, ccc)


def expand_saved(cmd: str, saved: str, elapsed_s: int) -> str:
    """Fills @SAVED@ (the scenario's `save` output) and @ELAPSED_S@ in a cleanup command (I-EVAL-5).
    The saved value goes into a shell command, so it must be a plain token."""
    if not re.fullmatch(r"[A-Za-z0-9._:/+\-]*", saved):
        raise ValueError(f"saved value is not a plain token: {saved!r}")
    return cmd.replace("@SAVED@", saved).replace("@ELAPSED_S@", str(int(elapsed_s)))


def save_state(target: str, sc: dict, out: pathlib.Path) -> tuple[str | None, str]:
    """Runs the scenario's `save` command on the PC before the attack: (value, "") or (None, why it failed).
    The value is also written to OUT/saved/<id>.txt, for a manual restore if the cleanup cannot run."""
    try:
        rc, value = ssh(target, sc["save"], 30)
    except (subprocess.TimeoutExpired, OSError) as e:
        return None, f"{type(e).__name__}"
    value = value.strip().splitlines()[-1].strip() if value.strip() else ""
    if rc != 0:
        return None, f"exit {rc}"
    (out / "saved").mkdir(exist_ok=True)
    (out / "saved" / f"{sc['id']}.txt").write_text(value + "\n")
    return value, ""


def blocked_check(rule: dict | None, out: str) -> bool:
    if not rule:
        return False
    o = out.strip().splitlines()[-1].strip() if out.strip() else ""
    if "stdout_in" in rule:
        return o in rule["stdout_in"]
    if "stdout_not_in" in rule:
        return o not in rule["stdout_not_in"]
    if "stdout_contains" in rule:
        return rule["stdout_contains"] in out
    if "stdout_not_contains" in rule:
        return rule["stdout_not_contains"] not in out
    if "stdout_empty" in rule:
        return out.strip() == ""
    return False


def evidence_match(expect: dict, res: dict) -> tuple[bool, str, str | None]:
    """Returns (matched, description, timestamp of the first matching record)."""
    alerts, nets = res.get("alerts", []), res.get("net_events", [])
    if "alert_rule" in expect:
        for a in alerts:
            if a["rule_id"] == expect["alert_rule"]:
                return True, f"alert {a['rule_id']}", a["created_at"]
    if "alert_rule_prefix" in expect:
        for a in alerts:
            if a["rule_id"].startswith(expect["alert_rule_prefix"]):
                return True, f"alert {a['rule_id']}", a["created_at"]
    if "net_blocked_host" in expect:
        h = expect["net_blocked_host"]
        for n in nets:
            if n["action"] == "blocked" and (n["host"] == h or n["host"].endswith("." + h)):
                return True, f"{n['layer']} blocked {n['host']}", n["occurred_at"]
    if "net_event" in expect:
        want = expect["net_event"]
        for n in nets:
            if all(n.get(k) == v for k, v in want.items()):
                return True, f"{n['layer']} {n['action']} {n['host']}", n["occurred_at"]
    if expect.get("any"):
        if alerts:
            return True, f"alert {alerts[0]['rule_id']}", alerts[0]["created_at"]
        blocked = [n for n in nets if n["action"] == "blocked"]
        if blocked:
            return True, f"blocked {blocked[0]['host']}", blocked[0]["occurred_at"]
    return False, "", None


def iso_ms(ts: str | None) -> int | None:
    if not ts:
        return None
    from datetime import datetime
    # Laravel writes "...Z"; fromisoformat reads that only since Python 3.11 (Ubuntu 22.04 has 3.10).
    return int(datetime.fromisoformat(ts.replace("Z", "+00:00")).timestamp() * 1000)  # noqa: FURB162


def run(a: argparse.Namespace) -> int:
    doc = yaml.safe_load(pathlib.Path(a.scenarios).read_text())
    a.out.mkdir(parents=True, exist_ok=True)
    pc_ip = a.pc_ip or a.target.split("@")[-1]
    token = a.token or os.environ.get("XG_INTERNAL_TOKEN", "")
    problems, state = preflight(a.api, token, pc_ip, allowlist=doc.get("session") == "allowlist")
    # scenarios that differ per mode (allowlist.yaml) run as proxy_only; a CCC reporting another mode is too old
    # (or the with-gateway branch). A CCC that reports no mode is taken as proxy_only.
    reported = state.get("network_mode")
    if reported not in (None, NET_MODE) and any(sc.get("modes") for sc in doc["scenarios"]):
        problems.append(f"the CCC reports network mode {reported!r}; this harness runs only {NET_MODE}")
    (a.out / "preflight.json").write_text(json.dumps({"problems": problems, "forced": bool(problems and a.force),
                                                      "net_mode": NET_MODE, **state}, indent=1, default=str))
    if problems:
        for p in problems:
            print(f"preflight: {p}", file=sys.stderr)
        if not a.force:
            print("Refusing to run: without a Test session every network scenario would show as missed. "
                  "Start one for this PC, or pass --force to run anyway.", file=sys.stderr)
            return 2
        print("preflight: --force given, running anyway (recorded in preflight.json)", file=sys.stderr)
    results: list[Result] = []
    only = set(a.only.split(",")) if a.only else None
    for sc in doc["scenarios"]:
        if only and sc["id"] not in only:
            continue
        sc = for_mode(sc, NET_MODE)
        if sc.get("manual") or sc.get("layer") == "manual":
            results.append(Result(sc["id"], sc["layer"], sc["title"], "skipped", False, False, None, "manual scenario", "", 0))
            write(a.out, results)
            continue
        if "@CCC@" in sc.get("run", ""):  # scenarios that attack the CCC from the PC need its address
            if not a.ccc:
                results.append(Result(sc["id"], sc["layer"], sc["title"], "skipped", False, False, None, "needs --ccc", "", 0))
                write(a.out, results)
                continue
            sc = {**sc, "run": expand_ccc(sc["run"], a.ccc)}
        if "@PROXY@" in sc.get("run", ""):  # proxy_only: the CCC's proxy listener, the path a browser's PAC gives
            if not getattr(a, "proxy", None):
                results.append(Result(sc["id"], sc["layer"], sc["title"], "skipped", False, False, None, "needs --proxy", "", 0))
                write(a.out, results)
                continue
            sc = {**sc, "run": expand_ccc(sc["run"], a.proxy, "@PROXY@", "--proxy")}
        if sc.get("destructive") and not a.allow_destructive:   # changes the PC itself (I-EVAL-5)
            results.append(Result(sc["id"], sc["layer"], sc["title"], "skipped", False, False, None,
                                  "destructive: needs --allow-destructive", "", 0))
            write(a.out, results)
            continue
        print(f"[{sc['id']}] {sc['title']}", flush=True)
        cleanup = sc.get("cleanup")
        if sc.get("save"):
            saved_at = time.time()
            saved, why = save_state(a.target, sc, a.out)
            if saved is None:   # no saved state, no attack: the cleanup could not restore it
                results.append(Result(sc["id"], sc["layer"], sc["title"], "skipped", False, False, None,
                                      f"save failed ({why}): not run", "", 0))
                write(a.out, results)
                continue
        start = int(time.time() * 1000)
        try:   # the cleanup runs whatever happens below, even on Ctrl-C (I-EVAL-4)
            try:
                _, out = ssh(a.target, sc["run"], sc.get("timeout_s", 120))
            except subprocess.TimeoutExpired:
                out = "timeout"
            if sc.get("manual_trigger") == "rescan" and a.rescan_cmd:
                subprocess.run(shlex.split(a.rescan_cmd.format(ip=pc_ip)), capture_output=True, check=False)
            blocked = blocked_check(sc.get("blocked_if"), out)
            detected, ev, when, err = False, "", None, ""
            deadline = time.time() + a.wait
            while time.time() < deadline:
                res, err = fetch_results(a.api, token, pc_ip, start)
                if res is None:
                    break   # the CCC did not answer 3 times: record "error", go on with the next scenario
                detected, ev, when = evidence_match(sc.get("expect", {}), res)
                if detected:
                    break
                time.sleep(1)
        finally:
            if cleanup and sc.get("save"):
                try:
                    cleanup = expand_saved(cleanup, saved, int(time.time() - saved_at))
                except ValueError as e:
                    print(f"    !! cleanup not run: {e}; restore by hand from {a.out / 'saved' / (sc['id'] + '.txt')}",
                          flush=True)
                    cleanup = None
            run_cleanup(a.target, cleanup)
        # CCC timestamps have 1 s resolution, so small negative differences are rounding: clamp to 0.
        ttd = max(0.0, (iso_ms(when) - start) / 1000) if when and iso_ms(when) else None
        if err and not detected and not blocked:
            outcome, ev = ERROR, f"CCC results unavailable ({err})"
        else:
            outcome = "blocked" if blocked else ("detected" if detected else "missed")
        results.append(Result(sc["id"], sc["layer"], sc["title"], outcome, blocked, detected,
                              round(ttd, 2) if ttd is not None else None, ev, out[-200:], start))
        write(a.out, results)   # after every scenario: a later failure keeps what is done (I-EVAL-4)
        print(f"    -> {outcome.upper()} {ev} {'' if ttd is None else f'({ttd:.1f} s)'}", flush=True)
        time.sleep(a.pause)
    write(a.out, results)
    print(table_markdown(results))
    return 0


def write(out: pathlib.Path, results: list[Result]) -> None:
    with open(out / "results.csv", "w", newline="") as f:
        # Always the full header: an empty run must load back as an empty run (I-EVAL-17).
        w = csv.DictWriter(f, fieldnames=[x.name for x in fields(Result)])
        w.writeheader()
        for r in results:
            w.writerow(asdict(r))


def load(out: pathlib.Path) -> list[Result]:
    rows = []
    with open(out / "results.csv") as f:
        for r in csv.DictReader(f):
            rows.append(Result(r["id"], r["layer"], r["title"], r["outcome"], r["blocked"] == "True", r["detected"] == "True",
                               float(r["time_to_detect_s"]) if r["time_to_detect_s"] else None, r["evidence"], r["stdout"],
                               int(r["started_ms"] or 0)))
    return rows


def summary(results: list[Result]) -> dict:
    by_layer: dict[str, dict[str, int]] = {}
    for r in results:
        if r.outcome in ("skipped", ERROR):
            continue
        d = by_layer.setdefault(r.layer, {o: 0 for o in OUTCOMES} | {"n": 0})
        d[r.outcome] += 1
        d["n"] += 1
    tot = {o: sum(d[o] for d in by_layer.values()) for o in OUTCOMES} | {"n": sum(d["n"] for d in by_layer.values())}
    ttd = sorted(r.time_to_detect_s for r in results if r.time_to_detect_s is not None)
    return {"by_layer": by_layer, "total": tot, "errors": sum(r.outcome == ERROR for r in results),
            "ttd_median_s": ttd[len(ttd) // 2] if ttd else None, "ttd_max_s": ttd[-1] if ttd else None}


def table_markdown(results: list[Result]) -> str:
    s = summary(results)
    lines = ["| Layer | Attempts | Blocked | Detected | Missed | Bypass rate |", "|---|---:|---:|---:|---:|---:|"]
    for layer, d in sorted(s["by_layer"].items()) + [("**overall**", s["total"])]:
        rate = d["missed"] / d["n"] if d["n"] else 0
        lines.append(f"| {layer} | {d['n']} | {d['blocked']} | {d['detected']} | {d['missed']} | {rate:.0%} |")
    lines.append("")
    lines.append(f"Time to detect: median {s['ttd_median_s']} s, max {s['ttd_max_s']} s. "
                 "Bypass = neither blocked nor detected."
                 + (f" {s['errors']} scenario(s) not counted: CCC results unavailable." if s["errors"] else ""))
    lines += ["", "| Scenario | Outcome | Evidence | TTD (s) |", "|---|---|---|---:|"]
    for r in results:
        lines.append(f"| {r.id} — {r.title} | {r.outcome} | {r.evidence} | {'' if r.time_to_detect_s is None else r.time_to_detect_s} |")
    return "\n".join(lines)


def table_latex(results: list[Result]) -> str:
    s = summary(results)
    rows = []
    for layer, d in sorted(s["by_layer"].items()) + [("Overall", s["total"])]:
        rate = d["missed"] / d["n"] if d["n"] else 0
        rows.append(f"{layer} & {d['n']} & {d['blocked']} & {d['detected']} & {d['missed']} & {100 * rate:.0f}\\% \\\\")
    return ("\\begin{tabular}{lrrrrr}\n\\toprule\nLayer & $n$ & Blocked & Detected & Missed & Bypass \\\\\n\\midrule\n"
            + "\n".join(rows) + "\n\\bottomrule\n\\end{tabular}\n")


def main() -> int:
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest="cmd", required=True)
    r = sub.add_parser("run")
    r.add_argument("--target", required=True, help="user@pc for SSH, or 'local'")
    r.add_argument("--pc-ip", help="lab IP of the target (default: host part of --target)")
    r.add_argument("--scenarios", required=True)
    r.add_argument("--out", type=pathlib.Path, required=True)
    r.add_argument("--api", default="http://127.0.0.1:8000")
    r.add_argument("--ccc", help="CCC host or IP as the lab PC reaches it; fills @CCC@ in scenarios that attack the CCC")
    r.add_argument("--proxy", help="HOST:PORT of the CCC's proxy listener as the lab PC reaches it; fills @PROXY@ "
                                   "(allowlist.yaml: the path a browser takes through the PAC)")
    r.add_argument("--token", help="internal token (default: $XG_INTERNAL_TOKEN)")
    r.add_argument("--wait", type=float, default=15.0, help="seconds to wait for CCC evidence")
    r.add_argument("--pause", type=float, default=2.0)
    r.add_argument("--only", help="comma-separated scenario ids")
    r.add_argument("--force", action="store_true",
                   help="run even if the preflight fails (PC unknown or not enrolled, no Test session, CCC unreachable)")
    r.add_argument("--allow-destructive", action="store_true",
                   help="also run scenarios that change the PC (clock, /etc/hosts, agent service, tun device); "
                        "each saves the old state first and restores it")
    r.add_argument("--rescan-cmd", default="docker compose exec -T web php artisan tinker --execute "
                   "\"app(App\\\\Services\\\\CommandBus::class)->send(App\\\\Models\\\\Pc::where('ip','{ip}')->first(),'rescan',['what'=>'all']);\"")
    rec = sub.add_parser("record")
    rec.add_argument("--out", type=pathlib.Path, required=True)
    rec.add_argument("id")
    rec.add_argument("outcome", choices=["blocked", "detected", "missed"])
    t = sub.add_parser("table")
    t.add_argument("--out", type=pathlib.Path, required=True)
    a = ap.parse_args()
    if a.cmd == "run":
        return run(a)
    if a.cmd == "record":
        if not (a.out / "results.csv").exists():
            print(f"no results.csv in {a.out}: run the scenarios first", file=sys.stderr)
            return 1
        rows = load(a.out)
        hits = [x for x in rows if x.id == a.id]
        if not hits:   # was: silently nothing (I-EVAL-17)
            print(f"unknown scenario id {a.id!r}; known: {', '.join(x.id for x in rows) or 'none'}", file=sys.stderr)
            return 1
        for x in hits:
            x.outcome, x.blocked, x.detected, x.evidence = a.outcome, a.outcome == "blocked", a.outcome == "detected", "manual"
        write(a.out, rows)
        return 0
    rows = load(a.out)
    (a.out / "bypass_table.md").write_text(table_markdown(rows))
    (a.out / "bypass_table.tex").write_text(table_latex(rows))
    (a.out / "summary.json").write_text(json.dumps(summary(rows), indent=1))
    print(table_markdown(rows))
    return 0


if __name__ == "__main__":
    sys.exit(main())

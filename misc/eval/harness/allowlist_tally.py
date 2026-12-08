#!/usr/bin/env python3
"""Allowlist live run (F135, allowlist Step 10): what did an allowlist PC have refused, how often, and
which refused hosts does its template still need?

Runs on the CCC, after a lab PC has used a template in an allowlist session (procedure:
docs/plan/allowlist-redteam.md, "Live run per template").

    allowlist_tally.py fetch  --pc-ip 192.168.10.21 --since-ms 1764570000000 --until-ms 1764573600000 --out run/
    allowlist_tally.py report --out run/ --template python-docs \\
        --stats-before run/proxy-stats.before.json --stats-after run/proxy-stats.after.json

`fetch` reads the PC's `blocked` events of category `allowlist` from the internal API (the same one the red-team
harness uses, XG_INTERNAL_TOKEN) into OUT/events-<ip>.json. `report` writes OUT/report.md and OUT/report.json:
per PC the refusal events, events per hour, the minutes in which the proxy's per-PC cap (30 a minute) was reached,
and every refused host sorted into "the site needs it" (a host under an allowed site's own domain: propose it),
a known background service (eval/allowlist_background.yaml), or "check by hand". The deltas of
`deduped_allowlist` / `capped_allowlist` / `quiet_allowlist` come from two copies of the proxy's proxy-stats.json (lab-wide counts,
no hosts). Only host names are read; nothing is sent anywhere.
"""
from __future__ import annotations

import argparse
import json
import os
import pathlib
import sys
import urllib.parse
import urllib.request
from datetime import datetime

import yaml

ROOT = pathlib.Path(__file__).resolve().parents[3]
CAP_PER_MIN = 30          # proxy_logic.ALLOWLIST_MAX_PER_MIN
DEDUP_S = 300             # proxy_logic.ALLOWLIST_DEDUP_S
# Two-label public suffixes common in school domains; enough for sorting, not a public-suffix list.
TWO_LABEL_SUFFIXES = {"co.uk", "ac.uk", "org.uk", "gov.uk", "com.au", "edu.au", "co.jp", "ac.jp", "com.br",
                      "co.in", "ac.in", "edu.in", "com.bd", "ac.bd", "edu.bd", "co.nz", "ac.nz", "com.cn", "edu.cn"}


def site_of(host: str) -> str:
    """The registrable domain of `host` (last two labels, three for the suffixes above)."""
    labels = host.lower().rstrip(".").split(".")
    n = 3 if ".".join(labels[-2:]) in TWO_LABEL_SUFFIXES else 2
    return ".".join(labels[-n:])


def under(host: str, domain: str) -> bool:
    host, domain = host.lower().rstrip("."), domain.lower().rstrip(".")
    return host == domain or host.endswith("." + domain)


def load_background(path: pathlib.Path) -> list[dict]:
    return yaml.safe_load(path.read_text(encoding="utf-8"))["entries"]


def template_domains(slugs: list[str], folder: pathlib.Path = ROOT / "data" / "allowlists") -> list[str]:
    out: list[str] = []
    for slug in slugs:
        f = folder / f"{slug}.yaml"
        if not f.is_file():
            raise SystemExit(f"no template {slug!r} in {folder}")
        out += [str(d).removeprefix("*.") for d in (yaml.safe_load(f.read_text(encoding="utf-8")).get("domains") or [])]
    return sorted(set(out))


def classify(host: str, allowed: list[str], background: list[dict]) -> tuple[str, str]:
    """(class, note) of one refused host. Classes: `background:<class>` (a known service), `site` (under the
    registrable domain of an allowed entry: the site's own host, propose it), `allowed?` (on the list but
    refused: check the blocklist or the PC's set), `check` (anything else)."""
    if any(under(host, d) for d in allowed):
        return "allowed?", "on the template but refused: blocklisted, or the PC had another set"
    for e in background:
        if under(host, e["host"]):
            return f"background:{e['class']}", e.get("what", "")
    sites = {site_of(d): d for d in allowed}
    if site_of(host) in sites:
        return "site", f"own host of {site_of(host)} (allowed: {sites[site_of(host)]}); propose `{host}`"
    return "check", "not under an allowed site: a site asset on another domain (CDN) or background traffic"


def cap_windows(times_s: list[float], per_min: int = CAP_PER_MIN) -> list[float]:
    """Start times of the one-minute windows in which a PC reached the cap, replaying the proxy's counter
    (EventShipper.should_emit_refused: a window opens at the first event after the previous one is 60 s
    old and counts emitted events)."""
    hits: list[float] = []
    start, n = None, 0
    for t in sorted(times_s):
        if start is None or t - start >= 60.0:
            start, n = t, 0
        n += 1
        if n == per_min:
            hits.append(start)
    return hits


def _ts(s: str) -> float:
    return datetime.fromisoformat(s.replace("Z", "+00:00")).timestamp()  # noqa: FURB162 (3.10 on the CCC)


def fetch(a: argparse.Namespace) -> int:
    token = a.token or os.environ.get("XG_INTERNAL_TOKEN", "")
    a.out.mkdir(parents=True, exist_ok=True)
    for ip in a.pc_ip:
        q = urllib.parse.urlencode({"pc_ip": ip, "since_ms": a.since_ms, "category": "allowlist"})
        req = urllib.request.Request(f"{a.api}/api/internal/eval/results?{q}",
                                     headers={"Authorization": f"Bearer {token}", "Accept": "application/json"})
        with urllib.request.urlopen(req, timeout=30) as r:
            res = json.loads(r.read())
        if "allowlist" not in res:
            print("the CCC does not filter by category (server older than allowlist Step 10)", file=sys.stderr)
            return 1
        events = [e for e in res.get("net_events", []) if e.get("action") == "blocked"
                  and e.get("category") == "allowlist"
                  and (a.until_ms is None or _ts(e["occurred_at"]) * 1000 < a.until_ms)]
        doc = {"pc_ip": ip, "since_ms": a.since_ms, "until_ms": a.until_ms or res.get("server_time_ms"),
               "allowlist": res.get("allowlist"), "network_mode": res.get("network_mode"), "events": events}
        (a.out / f"events-{ip}.json").write_text(json.dumps(doc, indent=1), encoding="utf-8")
        print(f"{ip}: {len(events)} refusal events ({res.get('allowlist')}, {res.get('network_mode')})")
        if len(res.get("net_events", [])) >= 20000:
            print(f"{ip}: 20000 events returned, the API's limit: fetch shorter windows", file=sys.stderr)
    return 0


def tally(docs: list[dict], allowed: list[str], background: list[dict],
          stats_before: dict | None = None, stats_after: dict | None = None) -> dict:
    pcs, hosts = [], {}
    for d in docs:
        evs = d["events"]
        times = [_ts(e["occurred_at"]) for e in evs]
        span_h = max((d["until_ms"] - d["since_ms"]) / 3_600_000, 1 / 60) if d.get("until_ms") else None
        caps = cap_windows(times)
        per_min: dict[int, int] = {}
        for t in times:
            per_min[int(t // 60)] = per_min.get(int(t // 60), 0) + 1
        pcs.append({"pc_ip": d["pc_ip"], "events": len(evs), "hours": round(span_h, 2) if span_h else None,
                    "per_hour": round(len(evs) / span_h, 1) if span_h else None,
                    "max_per_clock_minute": max(per_min.values(), default=0), "cap_windows": len(caps),
                    "distinct_hosts": len({e["host"] for e in evs}), "network_mode": d.get("network_mode"),
                    "allowlist": d.get("allowlist")})
        for e in evs:
            h = hosts.setdefault(e["host"].lower(), {"host": e["host"].lower(), "events": 0, "pcs": set(),
                                                     "layers": set()})
            h["events"] += 1
            h["pcs"].add(d["pc_ip"])
            h["layers"].add(e["layer"])
    rows = []
    for h in sorted(hosts.values(), key=lambda h: (-h["events"], h["host"])):
        cls, note = classify(h["host"], allowed, background)
        rows.append({"host": h["host"], "events": h["events"], "pcs": len(h["pcs"]),
                     "layers": sorted(h["layers"]), "class": cls, "note": note})
    stats = None
    if stats_before is not None and stats_after is not None:
        stats = {k: stats_after.get(k, 0) - stats_before.get(k, 0) for k in ("deduped_allowlist", "capped_allowlist",
                                                                               "quiet_allowlist")}
    return {"allowed": allowed, "pcs": pcs, "hosts": rows, "stats_delta": stats,
            "propose": [r["host"] for r in rows if r["class"] == "site"]}


def markdown(t: dict) -> str:
    out = ["# Allowlist live run", "", f"Allowed: {', '.join(t['allowed']) or '(none: CCC only)'}", "",
           "| PC | Mode | Refusal events | Hours | Per hour | Max in a clock minute | Cap windows (30/min) | Hosts |",
           "|---|---|---:|---:|---:|---:|---:|---:|"]
    for p in t["pcs"]:
        out.append(f"| {p['pc_ip']} | {p['network_mode'] or '?'} | {p['events']} | {p['hours'] or '?'} | "
                   f"{p['per_hour'] if p['per_hour'] is not None else '?'} | {p['max_per_clock_minute']} | "
                   f"{p['cap_windows']} | {p['distinct_hosts']} |")
    if t["stats_delta"] is not None:
        out += ["", f"proxy-stats.json during the run (whole lab): deduped_allowlist +{t['stats_delta']['deduped_allowlist']}, "
                    f"capped_allowlist +{t['stats_delta']['capped_allowlist']}, "
                    f"quiet_allowlist +{t['stats_delta']['quiet_allowlist']} (known background hosts, counted, not logged)."]
    out += ["", "Events are deduplicated per PC and host for 5 minutes, so one host tried all the time gives at most "
                "12 an hour.", "", "| Host | Events | PCs | Layers | Class | Note |", "|---|---:|---:|---|---|---|"]
    for r in t["hosts"]:
        out.append(f"| {r['host']} | {r['events']} | {r['pcs']} | {', '.join(r['layers'])} | {r['class']} | {r['note']} |")
    out += ["", "Proposed template additions (own hosts of an allowed site, decision 5): "
            + (", ".join(f"`{h}`" for h in t["propose"]) or "none")
            + ". Hosts marked `check` need a look: a site asset on another domain is proposed only when the page "
              "does not work without it; general CDNs last."]
    return "\n".join(out) + "\n"


def report(a: argparse.Namespace) -> int:
    files = sorted(a.out.glob("events-*.json"))
    if not files:
        print(f"no events-*.json in {a.out}: run fetch first", file=sys.stderr)
        return 1
    docs = [json.loads(f.read_text(encoding="utf-8")) for f in files]
    slugs = a.template or sorted({s for d in docs for s in (d.get("allowlist") or [])})
    try:
        allowed = template_domains(slugs)
    except SystemExit as e:      # a staff-made template is not in data/allowlists: pass --domain instead
        if not a.domain:
            raise
        print(f"{e}; using --domain only", file=sys.stderr)
        allowed = []
    allowed = sorted(set(allowed) | set(a.domain or []))
    rd = (lambda p: json.loads(pathlib.Path(p).read_text(encoding="utf-8")) if p else None)
    t = tally(docs, allowed, load_background(a.background), rd(a.stats_before), rd(a.stats_after))
    (a.out / "report.json").write_text(json.dumps(t, indent=1), encoding="utf-8")
    (a.out / "report.md").write_text(markdown(t), encoding="utf-8")
    print(markdown(t))
    return 0


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    f = sub.add_parser("fetch")
    f.add_argument("--pc-ip", action="append", required=True)
    f.add_argument("--since-ms", type=int, required=True)
    f.add_argument("--until-ms", type=int)
    f.add_argument("--api", default="http://127.0.0.1:8000")
    f.add_argument("--token", help="internal token (default: $XG_INTERNAL_TOKEN)")
    f.add_argument("--out", type=pathlib.Path, required=True)
    r = sub.add_parser("report")
    r.add_argument("--out", type=pathlib.Path, required=True)
    r.add_argument("--template", action="append", help="seed template slug (default: what the CCC reported)")
    r.add_argument("--domain", action="append", help="an allowed domain of a staff-made template")
    r.add_argument("--background", type=pathlib.Path, default=ROOT / "misc" / "eval" / "allowlist_background.yaml")
    r.add_argument("--stats-before", help="proxy-stats.json copied before the run")
    r.add_argument("--stats-after", help="proxy-stats.json copied after the run")
    a = ap.parse_args(argv)
    return fetch(a) if a.cmd == "fetch" else report(a)


if __name__ == "__main__":
    sys.exit(main())

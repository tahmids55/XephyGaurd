"""allowlist Step 10 (F135): the live-run tally (eval/harness/allowlist_tally.py)."""
import http.server
import json
import pathlib
import sys
import threading
import urllib.parse

import pytest
import yaml

ROOT = pathlib.Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "misc" / "eval" / "harness"))
sys.path.insert(0, str(ROOT / "proxy"))
import allowlist_tally as at  # noqa: E402

BG = at.load_background(ROOT / "misc" / "eval" / "allowlist_background.yaml")


def test_constants_follow_the_proxy():
    from xg_netpolicy import proxy_logic

    assert at.CAP_PER_MIN == proxy_logic.ALLOWLIST_MAX_PER_MIN
    assert at.DEDUP_S == proxy_logic.ALLOWLIST_DEDUP_S


def test_background_list_is_well_formed():
    classes = {"os", "browser", "telemetry", "analytics", "cdn", "tool"}
    hosts = [e["host"] for e in BG]
    assert len(hosts) == len(set(hosts))
    for e in BG:
        assert e["class"] in classes and e["what"] and e["host"] == e["host"].lower().strip(".")
    # nothing in it is on a seed template (it would hide a needed host)
    seeds = at.template_domains([f.stem for f in (ROOT / "data" / "allowlists").glob("*.yaml")])
    assert not [(e["host"], d) for e in BG for d in seeds if at.under(e["host"], d) or at.under(d, e["host"])]


@pytest.mark.parametrize("host, cls", [
    ("analytics.python.org", "background:analytics"),       # listed: wins over "own host of python.org"
    ("www.python.org", "site"),
    ("docs.python.org", "allowed?"), ("x.docs.python.org", "allowed?"),
    ("www.msftconnecttest.com", "background:os"), ("ctldl.windowsupdate.com", "background:os"),
    ("safebrowsing.googleapis.com", "background:browser"), ("cdn.jsdelivr.net", "background:cdn"),
    ("static.example.net", "check"),
    ("upload.cppreference.com", "allowed?"), ("www.bbc.co.uk", "check"),
])
def test_classify(host, cls):
    allowed = ["docs.python.org", "cppreference.com", "news.bbc.co.uk.example"]
    assert at.classify(host, allowed, BG)[0] == cls


def test_site_of_and_two_label_suffixes():
    assert at.site_of("a.b.docs.python.org") == "python.org"
    assert at.site_of("www.cs.ox.ac.uk") == "ox.ac.uk"
    assert at.site_of("localhost") == "localhost"


def test_cap_windows_replays_the_proxy_counter():
    assert at.cap_windows([float(i) for i in range(29)]) == []
    assert at.cap_windows([float(i) for i in range(30)]) == [0.0]
    # a window opens at the first event 60 s after the previous window's start (not on clock minutes)
    times = [0.0] * 20 + [59.0] * 9 + [60.0] * 30 + [200.0]
    assert at.cap_windows(times) == [60.0]


def _doc(ip, events, since=0, until=3_600_000, mode="proxy_only"):
    return {"pc_ip": ip, "since_ms": since, "until_ms": until, "allowlist": ["python-docs"], "network_mode": mode,
            "events": [{"host": h, "layer": layer, "action": "blocked", "category": "allowlist",
                        "occurred_at": f"1970-01-01T00:{m:02d}:{s:02d}Z"} for h, layer, m, s in events]}


def test_tally_and_markdown(tmp_path):
    a = _doc("192.168.10.21", [("www.python.org", "connect", 0, 1), ("clients2.google.com", "connect", 0, 2),
                               ("www.python.org", "connect", 6, 0), ("static.example.net", "connect", 7, 0)])
    b = _doc("192.168.10.22", [("www.python.org", "connect", 1, 0)] +
             [(f"h{i}.example", "connect", 2, i) for i in range(30)])
    t = at.tally([a, b], ["docs.python.org"], BG, {"deduped_allowlist": 5, "capped_allowlist": 0},
                 {"deduped_allowlist": 45, "capped_allowlist": 3, "quiet_allowlist": 9})
    pa, pb = t["pcs"]
    assert (pa["events"], pa["per_hour"], pa["cap_windows"], pa["distinct_hosts"]) == (4, 4.0, 0, 3)
    assert (pb["events"], pb["cap_windows"], pb["max_per_clock_minute"]) == (31, 1, 30)
    top = t["hosts"][0]
    assert (top["host"], top["events"], top["pcs"], top["class"]) == ("www.python.org", 3, 2, "site")
    assert t["propose"] == ["www.python.org"]
    assert t["stats_delta"] == {"deduped_allowlist": 40, "capped_allowlist": 3, "quiet_allowlist": 9}
    md = at.markdown(t)
    assert "| 192.168.10.22 | proxy_only | 31 | 1.0 | 31.0 | 30 | 1 | 31 |" in md
    assert "Proposed template additions" in md and "`www.python.org`" in md


class _Ccc(http.server.BaseHTTPRequestHandler):
    seen: list = []
    old = False

    def do_GET(self):
        q = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query)
        type(self).seen.append(q)
        res = {"net_events": [
            {"host": "a.example", "layer": "connect", "action": "blocked", "category": "allowlist",
             "occurred_at": "2026-12-01T10:00:00Z"},
            {"host": "b.example", "layer": "sni", "action": "blocked", "category": "allowlist",
             "occurred_at": "2026-12-01T12:00:00Z"}], "server_time_ms": 1}
        if not type(self).old:
            res |= {"allowlist": ["python-docs"], "network_mode": "proxy_only"}
        body = json.dumps(res).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *a):
        pass


@pytest.fixture
def ccc():
    _Ccc.seen, _Ccc.old = [], False
    srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), _Ccc)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    yield f"http://127.0.0.1:{srv.server_address[1]}"
    srv.shutdown()
    srv.server_close()


def test_fetch_then_report(tmp_path, ccc, capsys):
    until = int(at._ts("2026-12-01T11:00:00Z") * 1000)
    assert at.main(["fetch", "--api", ccc, "--token", "t", "--pc-ip", "192.168.10.21", "--since-ms", "1",
                    "--until-ms", str(until), "--out", str(tmp_path)]) == 0
    assert _Ccc.seen[0]["category"] == ["allowlist"] and _Ccc.seen[0]["pc_ip"] == ["192.168.10.21"]
    doc = json.loads((tmp_path / "events-192.168.10.21.json").read_text())
    assert [e["host"] for e in doc["events"]] == ["a.example"]          # after --until-ms: left out
    before, after = tmp_path / "b.json", tmp_path / "a.json"
    before.write_text('{"deduped_allowlist": 1, "capped_allowlist": 0}')
    after.write_text('{"deduped_allowlist": 4, "capped_allowlist": 0}')
    assert at.main(["report", "--out", str(tmp_path), "--stats-before", str(before), "--stats-after", str(after)]) == 0
    rep = json.loads((tmp_path / "report.json").read_text())
    assert rep["allowed"] == ["docs.python.org"]                        # from the template the CCC reported
    assert rep["hosts"][0]["class"] == "check" and rep["stats_delta"]["deduped_allowlist"] == 3
    assert (tmp_path / "report.md").read_text().startswith("# Allowlist live run")
    _Ccc.old = True
    assert at.main(["fetch", "--api", ccc, "--token", "t", "--pc-ip", "192.168.10.21", "--since-ms", "1",
                    "--out", str(tmp_path / "old")]) == 1
    assert "older than allowlist Step 10" in capsys.readouterr().err


def test_report_with_a_staff_template(tmp_path):
    (tmp_path / "events-192.168.10.21.json").write_text(json.dumps(_doc("192.168.10.21", [("www.google.com", "sni", 0, 1)])
                                                                    | {"allowlist": ["redteam"]}))
    with pytest.raises(SystemExit):
        at.main(["report", "--out", str(tmp_path)])
    assert at.main(["report", "--out", str(tmp_path), "--domain", "google.com", "--domain", "docs.python.org"]) == 0
    assert json.loads((tmp_path / "report.json").read_text())["hosts"][0]["class"] == "allowed?"


def test_background_file_is_yaml_with_entries():
    assert isinstance(yaml.safe_load((ROOT / "misc" / "eval" / "allowlist_background.yaml").read_text())["entries"], list)


def test_the_proxys_quiet_list_is_known_background_traffic():
    """data/network/proxy.yaml `allowlist_quiet_hosts` (refusals counted, not logged; Step 10) holds only
    OS, browser, telemetry and IDE service hosts of this list, never a site, analytics or a CDN."""
    quiet = yaml.safe_load((ROOT / "data" / "network" / "proxy.yaml").read_text())["allowlist_quiet_hosts"]
    cls = {e["host"]: e["class"] for e in BG}
    assert quiet and len(quiet) == len(set(quiet))
    assert {h: cls.get(h) for h in quiet if cls.get(h) not in ("os", "browser", "telemetry", "tool")} == {}
    for typed in ("bing.com", "msn.com", "accounts.google.com", "login.live.com", "jetbrains.com"):
        assert typed not in quiet, typed                    # a student may type these: stay logged

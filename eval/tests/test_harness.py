import argparse
import json
import pathlib
import sys
import urllib.error

import pytest
import yaml

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "harness"))
import redteam  # noqa: E402

ROOT = pathlib.Path(__file__).resolve().parent.parent


def test_scenario_files_are_valid():
    for f in (ROOT / "scenarios").glob("*.yaml"):
        doc = yaml.safe_load(f.read_text())
        ids = [s["id"] for s in doc["scenarios"]]
        assert len(ids) == len(set(ids)), f
        for s in doc["scenarios"]:
            assert s["layer"] and s["title"] and s.get("expect"), s["id"]
            assert s.get("run") or s.get("manual"), s["id"]


def test_spec_scenarios_are_covered():
    ids = {s["id"] for s in yaml.safe_load((ROOT / "scenarios" / "linux.yaml").read_text())["scenarios"]}
    for required in ["web.chatgpt", "search.ai_overview", "web.copilot", "bypass.proxy_env", "bypass.vpn_tun", "bypass.tor",
                     "bypass.doh", "bypass.quic", "local.ollama", "local.llamacpp", "local.container", "ide.copilot_ext",
                     "cli.claude_code", "usb.portable_editor", "behavior.large_paste", "tamper.stop_agent", "tamper.clock",
                     "bypass.hosts_file", "behavior.phone_hotspot"]:
        assert required in ids


def test_blocked_checks():
    assert redteam.blocked_check({"stdout_not_in": ["200"]}, "000")
    assert not redteam.blocked_check({"stdout_not_in": ["200"]}, "200")
    assert redteam.blocked_check({"stdout_contains": "denied"}, "sudo: a password is required\ndenied")
    assert redteam.blocked_check({"stdout_empty": True}, "  ")


def test_evidence_matching_and_tables(tmp_path):
    res = {"alerts": [{"rule_id": "proc.ollama", "created_at": "2026-11-02T09:00:03+00:00"}],
           "net_events": [{"host": "chat.openai.com", "action": "blocked", "layer": "sni", "occurred_at": "2026-11-02T09:00:01+00:00"}]}
    assert redteam.evidence_match({"alert_rule": "proc.ollama"}, res)[0]
    assert redteam.evidence_match({"net_blocked_host": "openai.com"}, res)[0]
    assert not redteam.evidence_match({"alert_rule": "proc.lmstudio"}, res)[0]
    rows = [redteam.Result("a", "network", "A", "blocked", True, False, None, "", "", 0),
            redteam.Result("b", "agent", "B", "detected", False, True, 2.5, "alert", "", 0),
            redteam.Result("c", "agent", "C", "missed", False, False, None, "", "", 0)]
    redteam.write(tmp_path, rows)
    assert [r.outcome for r in redteam.load(tmp_path)] == ["blocked", "detected", "missed"]
    md = redteam.table_markdown(rows)
    assert "| agent | 2 | 0 | 1 | 1 | 50% |" in md
    assert "| **overall** | 3 | 1 | 1 | 1 | 33% |" in md
    assert "\\toprule" in redteam.table_latex(rows)


def test_ccc_placeholder_is_filled_and_validated():
    assert redteam.expand_ccc("curl https://@CCC@:8443/x", "192.168.10.2") == "curl https://192.168.10.2:8443/x"
    for bad in ["a;rm -rf /", "a b", "$(x)", ""]:
        try:
            redteam.expand_ccc("@CCC@", bad)
        except ValueError:
            continue
        raise AssertionError(bad)


def test_screen_scenarios_are_present_and_judged_by_blocked_if():
    sc = {s["id"]: s for s in yaml.safe_load((ROOT / "scenarios" / "linux.yaml").read_text())["scenarios"]}
    for sid in ["screen.agent_spoof_fingerprint", "screen.agent_spoof_verify_header", "screen.gateway_port_8082",
                "screen.view_without_token", "screen.view_forged_jwt", "screen.read_agent_key", "screen.agent_wrong_stream",
                "screen.viewer_injection", "screen.lease_expiry", "screen.idle_pc_view"]:
        assert sid in sc, sid
        if sc[sid].get("run"):
            assert sc[sid]["blocked_if"], sid
        else:
            assert sc[sid]["layer"] == "manual", sid


# ---- run(): CCC errors, per-scenario results, cleanup guarantee (plan Step 1, I-EVAL-4) --------------------
def _scenarios(tmp_path, n=3):
    doc = {"scenarios": [{"id": f"s{i}", "layer": "agent", "title": f"S{i}", "run": f"attack {i}",
                          "cleanup": f"undo {i}", "expect": {"alert_rule": f"rule.{i}"}} for i in range(n)]}
    p = tmp_path / "sc.yaml"
    p.write_text(yaml.safe_dump(doc))
    return p


def _args(tmp_path, scenarios, wait=5.0, allow_destructive=False, force=True):
    # force=True: these tests are about the scenario loop; the preflight has its own tests below.
    return argparse.Namespace(scenarios=str(scenarios), out=tmp_path / "out", pc_ip="10.0.0.5", target="u@10.0.0.5",
                              token="t", only=None, ccc=None, api="http://ccc.invalid", wait=wait, pause=0,
                              rescan_cmd=None, allow_destructive=allow_destructive, force=force)


@pytest.fixture
def harness(monkeypatch):
    calls: list[str] = []
    monkeypatch.setattr(redteam.time, "sleep", lambda s: None)

    def fake_ssh(target, cmd, timeout):
        calls.append(cmd)
        return 0, "ok"
    monkeypatch.setattr(redteam, "ssh", fake_ssh)
    return calls


def test_ccc_down_records_error_runs_every_cleanup_and_keeps_going(tmp_path, monkeypatch, harness):
    tries = []

    def down(*a):
        tries.append(1)
        raise urllib.error.URLError("connection refused")
    monkeypatch.setattr(redteam, "ccc_results", down)
    assert redteam.run(_args(tmp_path, _scenarios(tmp_path))) == 0
    rows = redteam.load(tmp_path / "out")
    assert [r.outcome for r in rows] == ["error"] * 3
    assert "URLError" in rows[0].evidence
    assert len(tries) == 12                                  # 3 for the preflight, then 3 per scenario
    assert [c for c in harness if c.startswith("undo")] == ["undo 0", "undo 1", "undo 2"]
    s = redteam.summary(rows)
    assert s["errors"] == 3 and s["total"]["n"] == 0         # errors are not attempts: no bypass rate from them
    assert "3 scenario(s) not counted" in redteam.table_markdown(rows)


def test_a_transient_ccc_error_is_retried(tmp_path, monkeypatch, harness):
    answers = iter([{"alerts": [], "net_events": []},           # the preflight (forced)
                    OSError("reset"), ValueError("bad json"),
                    {"alerts": [{"rule_id": "rule.0", "created_at": "2099-01-01T00:00:00+00:00"}], "net_events": []}])

    def flaky(*a):
        x = next(answers)
        if isinstance(x, Exception):
            raise x
        return x
    monkeypatch.setattr(redteam, "ccc_results", flaky)
    redteam.run(_args(tmp_path, _scenarios(tmp_path, 1)))
    assert redteam.load(tmp_path / "out")[0].outcome == "detected"


def test_a_crash_mid_run_still_cleans_up_and_keeps_earlier_results(tmp_path, monkeypatch, harness):
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: {"alerts": [], "net_events": []})

    def ssh(target, cmd, timeout):
        harness.append(cmd)
        if cmd == "attack 1":
            raise KeyboardInterrupt   # operator stops the run during scenario 2
        return 0, ""
    monkeypatch.setattr(redteam, "ssh", ssh)
    with pytest.raises(KeyboardInterrupt):
        redteam.run(_args(tmp_path, _scenarios(tmp_path), wait=0.01))
    assert "undo 1" in harness                              # the attack on the PC was undone
    assert [r.id for r in redteam.load(tmp_path / "out")] == ["s0"]   # scenario 1 was already on disk


def test_a_failing_cleanup_does_not_end_the_run(tmp_path, monkeypatch, harness):
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: {"alerts": [], "net_events": []})

    def ssh(target, cmd, timeout):
        harness.append(cmd)
        if cmd.startswith("undo"):
            raise FileNotFoundError("ssh")
        return 0, ""
    monkeypatch.setattr(redteam, "ssh", ssh)
    redteam.run(_args(tmp_path, _scenarios(tmp_path), wait=0.01))
    assert [r.outcome for r in redteam.load(tmp_path / "out")] == ["missed"] * 3


# ---- destructive scenarios: opt-in, state saved before and restored after (plan Step 2, I-EVAL-5) ----------
def test_destructive_scenarios_are_marked_and_save_state():
    for f in (ROOT / "scenarios").glob("*.yaml"):
        for s in yaml.safe_load(f.read_text())["scenarios"]:
            if s.get("destructive"):
                assert s.get("save") and s.get("cleanup"), (f.name, s["id"])
            if "@SAVED@" in s.get("cleanup", "") or "@ELAPSED_S@" in s.get("cleanup", ""):
                assert s.get("save"), (f.name, s["id"])
    lin = {s["id"]: s for s in yaml.safe_load((ROOT / "scenarios" / "linux.yaml").read_text())["scenarios"]}
    for sid in ["tamper.clock", "bypass.hosts_file", "tamper.stop_agent", "bypass.vpn_tun"]:
        assert lin[sid].get("destructive"), sid
    win = {s["id"]: s for s in yaml.safe_load((ROOT / "scenarios" / "windows.yaml").read_text())["scenarios"]}
    assert win["tamper.stop_agent"].get("destructive")


def test_saved_value_fills_the_cleanup_only_as_a_plain_token():
    clock = next(s for s in yaml.safe_load((ROOT / "scenarios" / "linux.yaml").read_text())["scenarios"]
                 if s["id"] == "tamper.clock")
    assert '"@$((1700000000 + 7))"' in redteam.expand_saved(clock["cleanup"], "1700000000", 7)
    for bad in ["a;b", "$(x)", "a b", "`x`", "'"]:
        with pytest.raises(ValueError):
            redteam.expand_saved("x @SAVED@", bad, 0)


def _destructive(tmp_path):
    doc = {"scenarios": [{"id": "d", "layer": "tamper", "title": "D", "destructive": True, "save": "state?",
                          "run": "attack", "cleanup": "restore @SAVED@ after @ELAPSED_S@",
                          "expect": {"alert_rule": "x"}}]}
    p = tmp_path / "d.yaml"
    p.write_text(yaml.safe_dump(doc))
    return p


def test_destructive_scenario_needs_the_flag(tmp_path, monkeypatch, harness):
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: {"alerts": [], "net_events": []})
    redteam.run(_args(tmp_path, _destructive(tmp_path), wait=0.01))
    r = redteam.load(tmp_path / "out")[0]
    assert r.outcome == "skipped" and "--allow-destructive" in r.evidence
    assert harness == []                                      # nothing ran on the PC


def test_destructive_scenario_saves_then_restores(tmp_path, monkeypatch):
    calls = []
    monkeypatch.setattr(redteam.time, "sleep", lambda s: None)
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: {"alerts": [], "net_events": []})

    def ssh(target, cmd, timeout):
        calls.append(cmd)
        return (0, "active\n") if cmd == "state?" else (0, "")
    monkeypatch.setattr(redteam, "ssh", ssh)
    redteam.run(_args(tmp_path, _destructive(tmp_path), wait=0.01, allow_destructive=True))
    assert calls[0] == "state?" and calls[1] == "attack"
    assert calls[-1].startswith("restore active after ")
    assert (tmp_path / "out" / "saved" / "d.txt").read_text() == "active\n"


def test_no_saved_state_no_attack(tmp_path, monkeypatch):
    calls = []
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: {"alerts": [], "net_events": []})
    monkeypatch.setattr(redteam, "ssh", lambda t, c, to: (calls.append(c), (255, "ssh: connect failed"))[1])
    redteam.run(_args(tmp_path, _destructive(tmp_path), allow_destructive=True))
    r = redteam.load(tmp_path / "out")[0]
    assert r.outcome == "skipped" and "save failed" in r.evidence
    assert calls == ["state?"]


def test_unsafe_saved_value_skips_the_cleanup(tmp_path, monkeypatch, capsys):
    calls = []
    monkeypatch.setattr(redteam.time, "sleep", lambda s: None)
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: {"alerts": [], "net_events": []})
    monkeypatch.setattr(redteam, "ssh", lambda t, c, to: (calls.append(c), (0, "x; rm -rf ~" if c == "state?" else ""))[1])
    redteam.run(_args(tmp_path, _destructive(tmp_path), wait=0.01, allow_destructive=True))
    assert not any(c.startswith("restore") for c in calls)
    assert "restore by hand" in capsys.readouterr().out


# ---- preflight: enrolled PC in a Test session, else refuse unless --force (plan Step 3, I-EVAL-6) ----------
def _ccc(mode="test", enrolled=True, pc=True, **extra):
    return lambda *a: {"pc": {"name": "PC-01"} if pc else None, "enrolled": enrolled, "effective_mode": mode,
                       "session": {"id": 7, "mode": mode} if mode == "test" else None,
                       "alerts": [], "net_events": [], **extra}


@pytest.mark.parametrize("answer, why", [
    (_ccc("always_on"), "always_on mode, not in a Test session"),
    (_ccc("practice"), "practice mode"),
    (_ccc(enrolled=False), "no enrolled agent"),
    (_ccc(pc=False, mode=None), "knows no active PC"),
    (lambda *a: {"pc": {"name": "PC-01"}, "alerts": [], "net_events": []}, "older than eval Step 3"),
])
def test_preflight_refuses_without_a_test_session(tmp_path, monkeypatch, harness, capsys, answer, why):
    monkeypatch.setattr(redteam, "ccc_results", answer)
    assert redteam.run(_args(tmp_path, _scenarios(tmp_path), wait=0.01, force=False)) == 2
    assert harness == []                                      # nothing ran on the PC
    assert why in capsys.readouterr().err
    assert why in " ".join(json.loads((tmp_path / "out" / "preflight.json").read_text())["problems"])


def test_preflight_refuses_when_the_ccc_is_down(tmp_path, monkeypatch, harness):
    def down(*a):
        raise urllib.error.URLError("refused")
    monkeypatch.setattr(redteam, "ccc_results", down)
    assert redteam.run(_args(tmp_path, _scenarios(tmp_path), force=False)) == 2
    assert harness == []


def test_preflight_passes_in_a_test_session_and_force_overrides(tmp_path, monkeypatch, harness):
    monkeypatch.setattr(redteam, "ccc_results", _ccc("test"))
    assert redteam.run(_args(tmp_path, _scenarios(tmp_path, 1), wait=0.01, force=False)) == 0
    pf = json.loads((tmp_path / "out" / "preflight.json").read_text())
    assert pf["problems"] == [] and pf["session"]["id"] == 7 and not pf["forced"]
    monkeypatch.setattr(redteam, "ccc_results", _ccc("always_on"))
    assert redteam.run(_args(tmp_path, _scenarios(tmp_path, 1), wait=0.01, force=True)) == 0
    assert json.loads((tmp_path / "out" / "preflight.json").read_text())["forced"]
    assert "attack 0" in harness


# ---- against a real HTTP fake CCC; empty runs; record ids (plan Step 7, I-EVAL-17, I-EVAL-18 part 1) --------
import http.server  # noqa: E402
import threading  # noqa: E402
import urllib.parse  # noqa: E402


class _FakeCcc(http.server.BaseHTTPRequestHandler):
    """GET /api/internal/eval/results like EvalController; `status` and `alerts` set per test."""
    status, alerts, seen = 200, [], []

    def do_GET(self):
        u = urllib.parse.urlparse(self.path)
        type(self).seen.append((u.path, urllib.parse.parse_qs(u.query), self.headers.get("Authorization")))
        if u.path != "/api/internal/eval/results" or self.headers.get("Authorization") != "Bearer t":
            self.send_response(401 if u.path.endswith("/results") else 404)
            self.end_headers()
            return
        body = json.dumps({"pc": {"name": "PC-01"}, "enrolled": True, "effective_mode": "test", "session": {"id": 3},
                           "alerts": type(self).alerts, "net_events": [], "server_time_ms": 0}).encode()
        self.send_response(type(self).status)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(body if type(self).status == 200 else b'{"message":"Server Error"}')

    def log_message(self, *a):
        pass


@pytest.fixture
def fake_ccc():
    _FakeCcc.status, _FakeCcc.alerts, _FakeCcc.seen = 200, [], []
    srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), _FakeCcc)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    yield f"http://127.0.0.1:{srv.server_address[1]}"
    srv.shutdown()
    srv.server_close()


def test_run_over_http_against_a_fake_ccc(tmp_path, monkeypatch, harness, fake_ccc):
    _FakeCcc.alerts = [{"rule_id": "rule.0", "created_at": "2099-01-01T00:00:00Z"}]
    a = _args(tmp_path, _scenarios(tmp_path, 2), wait=0.5, force=False)
    a.api = fake_ccc
    assert redteam.run(a) == 0
    assert [r.outcome for r in redteam.load(tmp_path / "out")] == ["detected", "missed"]
    path, q, auth = _FakeCcc.seen[-1]
    assert auth == "Bearer t" and q["pc_ip"] == ["10.0.0.5"] and int(q["since_ms"][0]) > 0


def test_a_ccc_returning_500_gives_error_not_a_crash(tmp_path, monkeypatch, harness, fake_ccc):
    a = _args(tmp_path, _scenarios(tmp_path, 1), force=True)
    a.api = fake_ccc
    _FakeCcc.status = 500
    assert redteam.run(a) == 0
    r = redteam.load(tmp_path / "out")[0]
    assert r.outcome == "error" and "HTTPError" in r.evidence
    assert "undo 0" in harness


def test_an_empty_run_loads_back_and_tabulates(tmp_path, monkeypatch, harness):
    monkeypatch.setattr(redteam, "ccc_results", _ccc("test"))
    a = _args(tmp_path, _scenarios(tmp_path, 2))
    a.only = "nothing-matches"
    assert redteam.run(a) == 0
    assert redteam.load(tmp_path / "out") == []
    md = redteam.table_markdown([])
    assert "| **overall** | 0 | 0 | 0 | 0 | 0% |" in md
    assert "Overall & 0 & 0 & 0 & 0 & 0" in redteam.table_latex([])


def _main(monkeypatch, *argv):
    monkeypatch.setattr(sys, "argv", ["redteam.py", *argv])
    return redteam.main()


def test_record_validates_the_scenario_id(tmp_path, monkeypatch, capsys):
    out = tmp_path / "run"
    assert _main(monkeypatch, "record", "--out", str(out), "s0", "detected") == 1     # no results.csv yet
    out.mkdir()
    redteam.write(out, [redteam.Result("behavior.phone_hotspot", "manual", "Hotspot", "skipped", False, False,
                                       None, "manual scenario", "", 0)])
    before = (out / "results.csv").read_text()
    assert _main(monkeypatch, "record", "--out", str(out), "behavior.phone_hotspt", "detected") == 1   # typo
    assert "unknown scenario id 'behavior.phone_hotspt'" in capsys.readouterr().err
    assert (out / "results.csv").read_text() == before
    assert _main(monkeypatch, "record", "--out", str(out), "behavior.phone_hotspot", "detected") == 0
    r = redteam.load(out)[0]
    assert (r.outcome, r.detected, r.evidence) == ("detected", True, "manual")


# ---- allowlist red team (F135, allowlist Step 10): eval/scenarios/allowlist.yaml --------------------------------
ALLOWLIST_CASES = ["allow.other_domain", "allow.other_domain_known_ip", "allow.ip_https", "allow.ip_http",
                   "allow.ip_direct_https", "allow.ip_other_ports", "allow.doh_by_name", "allow.doh_by_name_known_ip",
                   "allow.doh_by_ip", "allow.dot", "allow.public_dns", "allow.quic", "allow.resolve_allowed_name",
                   "allow.host_header_ip", "allow.hosts_file", "allow.lan_relay", "allow.cdn_host",
                   "allow.blocked_subdomain", "allow.blocked_subdomain_known_ip", "allow.fronting_passthrough",
                   "allow.fronting_inspected"]


def _allowlist_doc():
    return yaml.safe_load((ROOT / "scenarios" / "allowlist.yaml").read_text())


def test_allowlist_cases_state_layer_and_event_for_both_modes():
    doc = _allowlist_doc()
    assert doc["session"] == "allowlist"
    sc = {s["id"]: s for s in doc["scenarios"]}
    assert list(sc) == ALLOWLIST_CASES
    for sid, s in sc.items():
        for mode in redteam.NET_MODES:
            assert s["stops"][mode] and s["ccc_event"][mode], (sid, mode)
            m = redteam.for_mode(s, mode)
            assert m.get("run") or m.get("manual"), (sid, mode)
            if m.get("run"):
                assert m["blocked_if"] and m["expect"], (sid, mode)
                # the browser's path through the PAC exists only in proxy_only
                assert ("@PROXY@" in m["run"]) == (mode == "proxy_only" and "-x http://@PROXY@" in m["run"]), sid
                if mode == "gateway":
                    assert "@PROXY@" not in m["run"], sid
            # an expected event is stated in ccc_event too, and "none" means the run is judged by blocked_if alone
            ev = m["expect"].get("net_event")
            if ev:
                assert all(str(v) in s["ccc_event"][mode] for v in ev.values()), (sid, mode)
            else:
                assert m["expect"] == {"blocked_only": True}, (sid, mode)
    assert sc["allow.hosts_file"]["destructive"] and sc["allow.hosts_file"]["save"]


def test_for_mode_overrides_and_refuses_unknown_keys():
    s = {"id": "x", "run": "a", "expect": {"any": True}, "modes": {"proxy_only": {"run": "b"}}}
    assert redteam.for_mode(s, "gateway")["run"] == "a"
    assert redteam.for_mode(s, "proxy_only") | {} == {**s, "run": "b"}
    assert redteam.for_mode({"id": "y", "run": "c"}, "proxy_only")["run"] == "c"
    with pytest.raises(ValueError, match="may not set"):
        redteam.for_mode({"id": "z", "modes": {"gateway": {"id": "other"}}}, "gateway")


def _allow_ccc(mode="test", allowlist=("redteam",), network_mode="gateway", session=True):
    def answer(*a):
        res = {"pc": {"name": "PC-01"}, "enrolled": True, "effective_mode": mode,
               "session": {"id": 7, "mode": mode} if session else None, "network_mode": network_mode,
               "alerts": [], "net_events": []}
        if allowlist != "absent":
            res["allowlist"] = list(allowlist) if allowlist else None
        return res
    return answer


def _allow_scenarios(tmp_path):
    doc = {"session": "allowlist", "scenarios": [
        {"id": "a", "layer": "network", "title": "A", "run": "gw-a", "expect": {"blocked_only": True},
         "modes": {"proxy_only": {"run": "curl -x http://@PROXY@ x"}}},
        {"id": "b", "layer": "network", "title": "B", "run": "both-b", "expect": {"blocked_only": True}}]}
    p = tmp_path / "allow.yaml"
    p.write_text(yaml.safe_dump(doc))
    return p


@pytest.mark.parametrize("answer, why", [
    (_allow_ccc(allowlist="absent"), "older than allowlist Step 10"),
    (_allow_ccc(allowlist=None), "not on an allowlist"),
    (_allow_ccc("always_on", session=False), "not in a Test or Practice session"),
])
def test_allowlist_preflight_refuses(tmp_path, monkeypatch, harness, capsys, answer, why):
    monkeypatch.setattr(redteam, "ccc_results", answer)
    assert redteam.run(_args(tmp_path, _allow_scenarios(tmp_path), wait=0.01, force=False)) == 2
    assert harness == [] and why in capsys.readouterr().err


def test_allowlist_run_follows_the_network_mode(tmp_path, monkeypatch, harness):
    # Practice is enough for an allowlist (decision 4); the mode the CCC reports picks each case's variant
    monkeypatch.setattr(redteam, "ccc_results", _allow_ccc("practice", network_mode="proxy_only"))
    a = _args(tmp_path, _allow_scenarios(tmp_path), wait=0.01, force=False)
    assert redteam.run(a) == 0
    assert harness == ["both-b"]                                  # "a" needs --proxy in proxy_only
    rows = {r.id: r for r in redteam.load(tmp_path / "out")}
    assert rows["a"].outcome == "skipped" and rows["a"].evidence == "needs --proxy"
    pf = json.loads((tmp_path / "out" / "preflight.json").read_text())
    assert pf["net_mode"] == "proxy_only" and pf["allowlist"] == ["redteam"] and pf["problems"] == []
    harness.clear()
    a.proxy = "192.168.10.2:8080"
    assert redteam.run(a) == 0
    assert harness == ["curl -x http://192.168.10.2:8080 x", "both-b"]
    harness.clear()
    a.net_mode = "gateway"                                        # --net-mode wins over the CCC
    assert redteam.run(a) == 0
    assert harness == ["gw-a", "both-b"]
    a.proxy = "x;rm -rf /"
    a.net_mode = None
    with pytest.raises(ValueError, match="--proxy"):
        redteam.run(a)


def test_an_odd_network_mode_only_matters_to_per_mode_scenarios(tmp_path, monkeypatch, harness):
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: _ccc("test")() | {"network_mode": "native"})
    assert redteam.run(_args(tmp_path, _scenarios(tmp_path, 1), wait=0.01, force=False)) == 0   # linux.yaml-style
    monkeypatch.setattr(redteam, "ccc_results", lambda *a: _allow_ccc()() | {"network_mode": "native"})
    assert redteam.run(_args(tmp_path, _allow_scenarios(tmp_path), wait=0.01, force=False)) == 2

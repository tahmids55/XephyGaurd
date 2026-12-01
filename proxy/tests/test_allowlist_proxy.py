"""Allowlist Step 7 (F135, docs/plan/allowlist.md): the proxy lets an allowlist PC reach only its allowed
hosts (and the CCC), refuses everything else, the blocklist still wins, no new decryption, and the upstream
is always the checked name (never the address the client picked).

Lab: .21 test, .30 block_ai, .40 isolated, .22 exempt (conftest), plus the allowlist PCs
.50 (p7: python docs + google.com), .51 (p9: cppreference), .52 in groups.allowlist without a key (fail
closed = CCC only)."""
from __future__ import annotations

import asyncio
import copy
import json
import pathlib
import socket

import pytest

from xg_netpolicy import generate
from xg_netpolicy.proxy_logic import ALLOWLIST_REFUSED, PolicyCache

ROOT = pathlib.Path(__file__).resolve().parents[2]
PY, CPP, NOKEY, TEST, BLOCK_AI, EXEMPT = ("192.168.10.50", "192.168.10.51", "192.168.10.52",
                                          "192.168.10.21", "192.168.10.30", "192.168.10.22")
CCC = "192.168.10.2"


def _allow(d):
    d = copy.deepcopy(d)
    d["categories"]["ai"].append("gemini.google.com")     # a blocked subdomain of an allowed domain
    d["groups"]["allowlist"] = [PY, CPP, NOKEY]
    d["group_categories"]["allowlist"] = ["ai", "ide"]
    d["allowlists"] = {"p7": ["docs.python.org", "pypi.org", "google.com", "huggingface.co"],
                       "p9": ["en.cppreference.com"]}
    d["allowlist_clients"] = {"p7": [PY], "p9": [CPP]}
    d["session_clients"] = [TEST, BLOCK_AI, EXEMPT, PY, CPP, NOKEY]
    d["allowlist_quiet"] = ["detectportal.firefox.com", "msftconnecttest.com"]      # Step 10: counted, not shipped
    return d


def _cache(tmp_path, d, name="net") -> PolicyCache:
    sp = tmp_path / f"{name}-state.json"
    sp.write_text(json.dumps(d))
    out = tmp_path / name
    generate.generate(sp, out)
    c = PolicyCache(out / "proxy.json")
    c._own = {__import__("ipaddress").ip_address("10.9.9.9")}   # stands in for this host's interfaces
    c._own_checked = float("inf")
    return c


@pytest.fixture
def cache(tmp_path, state_dict):
    return _cache(tmp_path, _allow(state_dict))


def _tls(c, ip, sni):
    d = c.decide_tls(ip, sni)
    return d.action, d.category


# -- decisions -------------------------------------------------------------------------------------
def test_allowed_host_and_subdomain_pass_the_rest_is_refused(cache):
    for host in ("docs.python.org", "bugs.docs.python.org", "pypi.org", "files.pypi.org", "DOCS.python.org."):
        assert _tls(cache, PY, host) == ("pass", None), host
        assert cache.decide_http(PY, host, "/3/").action == "pass", host
    for host in ("python.org", "www.python.org", "notpypi.org", "example.com", "en.cppreference.com"):
        assert _tls(cache, PY, host) == ("block", ALLOWLIST_REFUSED), host
        assert cache.decide_http(PY, host, "/").category == ALLOWLIST_REFUSED, host


def test_blocklist_wins_with_its_category(cache):
    """A blocklisted subdomain of an allowed domain (and a blocked host outside the list) is refused by
    the blocklist, with its category and matched domain, as for a Test PC (decision 2)."""
    d = cache.decide_tls(PY, "gemini.google.com")
    assert (d.action, d.category, d.matched) == ("block", "ai", "gemini.google.com")
    assert _tls(cache, PY, "chat.openai.com") == ("block", "ai")
    assert _tls(cache, PY, "api.githubcopilot.com") == ("block", "ide")
    assert cache.decide_http(PY, "gemini.google.com", "/app").category == "ai"
    assert cache.decide_http(PY, "huggingface.co", "/chat/x").category == "ai"          # path rule still applies


def test_doh_no_sni_and_ip_literals_refused(cache):
    assert _tls(cache, PY, "dns.google") == ("block", "doh")
    assert _tls(cache, PY, "cloudflare-dns.com") == ("block", "doh")
    assert _tls(cache, PY, None) == ("block", "no_sni")
    assert _tls(cache, PY, "") == ("block", "no_sni")
    for ip in ("93.184.215.14", "8.8.4.4", "[2001:db8::1]", "::ffff:93.184.215.14"):
        assert _tls(cache, PY, ip) == ("block", ALLOWLIST_REFUSED), ip
        assert cache.decide_http(PY, ip, "/").category == ALLOWLIST_REFUSED, ip
        assert cache.decide_connect(PY, ip).category == ALLOWLIST_REFUSED, ip


def test_ccc_addresses_allowed(cache):
    """ccc_ip and this host's own addresses pass the allowlist check (the upstream check, I-PROXY-1, still
    keeps the proxy from connecting to itself; CCC traffic does not go through the proxy at all)."""
    for ip in (PY, CPP, NOKEY):
        for host in (CCC, "10.9.9.9"):
            assert _tls(cache, ip, host) == ("pass", None), (ip, host)
            assert cache.decide_http(ip, host, "/lms").action == "pass", (ip, host)
            assert cache.decide_connect(ip, host).action == "pass", (ip, host)
            assert cache.allowlist_upstream(ip, None, host) == (host, None)


def test_fail_closed_pc_reaches_only_the_ccc(cache):
    for host in ("docs.python.org", "en.cppreference.com", "example.com"):
        assert _tls(cache, NOKEY, host) == ("block", ALLOWLIST_REFUSED), host
    assert _tls(cache, NOKEY, CCC) == ("pass", None)


def test_two_keys_each_pc_only_its_own_set(cache):
    assert _tls(cache, CPP, "en.cppreference.com") == ("pass", None)
    assert _tls(cache, CPP, "docs.python.org") == ("block", ALLOWLIST_REFUSED)
    assert _tls(cache, PY, "en.cppreference.com") == ("block", ALLOWLIST_REFUSED)


def test_inspection_only_for_allowed_hosts_and_as_for_test(cache):
    """No new decryption: an allowed host is inspected exactly when a Test PC's would be; a host that is
    not allowed is refused before any inspection."""
    for host in ("www.google.com", "google.com", "huggingface.co", "docs.python.org", "pypi.org"):
        assert cache.decide_tls(PY, host).action == cache.decide_tls(TEST, host).action, host
    assert _tls(cache, PY, "www.google.com") == ("inspect", None)
    assert _tls(cache, CPP, "www.google.com") == ("block", ALLOWLIST_REFUSED)       # inspect host, not allowed
    assert _tls(cache, CPP, "duckduckgo.com") == ("block", ALLOWLIST_REFUSED)
    assert cache.wants_google_rewrite(PY) is True


def test_inspected_flow_checks_host_and_sni(cache):
    """An inspected connection (allowed SNI) whose request names another Host is checked on that Host."""
    assert cache.decide_tls(PY, "www.google.com").action == "inspect"
    assert cache.decide_http(PY, "www.google.com", "/search").action == "pass"
    assert cache.decide_http(PY, "example.com", "/").category == ALLOWLIST_REFUSED
    assert cache.decide_http(PY, "gemini.google.com", "/").category == "ai"


def test_connect_authority(cache):
    assert cache.decide_connect(PY, "docs.python.org").action == "pass"
    assert cache.decide_connect(PY, "example.com").category == ALLOWLIST_REFUSED
    # a blocklisted authority goes on to the ClientHello, which refuses it with its category
    assert cache.decide_connect(PY, "chat.openai.com").action == "pass"
    assert _tls(cache, PY, "chat.openai.com") == ("block", "ai")
    for ip in (TEST, BLOCK_AI, EXEMPT, "192.168.10.99"):
        assert cache.decide_connect(ip, "example.com").action == "pass"
        assert cache.decide_connect(ip, "93.184.215.14").action == "pass"


def test_upstream_is_the_checked_name(cache):
    assert cache.allowlist_upstream(PY, "docs.python.org", "93.184.215.14") == ("docs.python.org", None)
    assert cache.allowlist_upstream(PY, None, "pypi.org") == ("pypi.org", None)          # CONNECT authority / Host
    assert cache.allowlist_upstream(PY, None, "93.184.215.14")[1]                         # raw TCP to an IP
    assert cache.allowlist_upstream(PY, "example.com", "93.184.215.14")[1]
    assert cache.allowlist_upstream(PY, "gemini.google.com", "1.2.3.4") == (None, "domain blocklist")
    assert cache.allowlist_upstream(NOKEY, "docs.python.org", "1.2.3.4")[1]
    for ip in (TEST, BLOCK_AI, EXEMPT, "192.168.10.99"):
        assert cache.allowlist_upstream(ip, "example.com", "93.184.215.14") == (None, None)


def test_other_pcs_decide_exactly_as_before(tmp_path, state_dict):
    """A lab with allowlist PCs decides for every other PC exactly as the same lab without them."""
    before = _cache(tmp_path, state_dict, "before")
    after = _cache(tmp_path, _allow(state_dict), "after")
    hosts = [None, "", "example.com", "docs.python.org", "chat.openai.com", "api.githubcopilot.com", "dns.google",
             "www.google.com", "huggingface.co", "93.184.215.14", CCC, "marketplace.visualstudio.com"]
    for ip in (TEST, BLOCK_AI, "192.168.10.40", EXEMPT, "192.168.10.99", None):
        for h in hosts:
            assert after.decide_tls(ip, h) == before.decide_tls(ip, h), (ip, h)
            assert after.decide_http(ip, h or "x.org", "/chat/x") == before.decide_http(ip, h or "x.org", "/chat/x")
            assert after.decide_connect(ip, h) == before.decide_connect(ip, h)


def test_second_parse_gives_the_same_decisions(tmp_path, state_dict):
    """generate writes proxy.json from the state document; PolicyCache parses it again. Both readings decide
    the same for every PC and host."""
    d = _allow(state_dict)
    via_proxy_json = _cache(tmp_path, d)
    direct = PolicyCache(tmp_path / "net-state.json")
    direct._own, direct._own_checked = via_proxy_json._own, via_proxy_json._own_checked
    for ip in (PY, CPP, NOKEY, TEST, BLOCK_AI, EXEMPT):
        for h in ("docs.python.org", "x.pypi.org", "en.cppreference.com", "example.com", "gemini.google.com",
                  "www.google.com", CCC, "1.2.3.4", None):
            assert via_proxy_json.decide_tls(ip, h) == direct.decide_tls(ip, h), (ip, h)
            assert via_proxy_json.decide_connect(ip, h) == direct.decide_connect(ip, h), (ip, h)
            assert via_proxy_json.allowlist_upstream(ip, h, "1.2.3.4") == direct.allowlist_upstream(ip, h, "1.2.3.4")


def test_policy_change_closes_a_connection_the_new_list_refuses(tmp_path, state_dict):
    c = _cache(tmp_path, _allow(state_dict))
    live = {"a": (PY, "pypi.org", "pass"), "b": (PY, "docs.python.org", "pass")}
    assert c.recheck_live(live) == []
    d = _allow(state_dict)
    d["allowlists"]["p7"] = ["docs.python.org"]
    c2 = _cache(tmp_path, d, "net2")
    assert c2.recheck_live(live) == ["a"]


# -- refusal events: dedup and per-PC cap (Step 9) ----------------------------------------------------
def test_refusal_dedup_window_and_per_pc_cap(tmp_path, state_dict, monkeypatch):
    from xg_netpolicy import proxy_logic
    from xg_netpolicy.proxy_logic import ALLOWLIST_DEDUP_S, ALLOWLIST_MAX_PER_MIN, EventShipper

    clock = [1000.0]
    monkeypatch.setattr(proxy_logic.time, "monotonic", lambda: clock[0])
    s = EventShipper(_cache(tmp_path, _allow(state_dict)), fallback=str(tmp_path / "ev.jsonl"))
    s.stop()
    assert s.should_emit_refused("::ffff:" + PY, "a.example") is True
    assert s.should_emit_refused(PY, "A.example.") is False                 # same PC and host
    assert s.should_emit_refused(CPP, "a.example") is True                  # other PC
    clock[0] += ALLOWLIST_DEDUP_S
    assert s.should_emit_refused(PY, "a.example") is True                   # window over
    assert s.stats["deduped_allowlist"] == 1
    # cap: at most ALLOWLIST_MAX_PER_MIN events per PC per minute, whatever the hosts
    clock[0] += 60
    sent = [s.should_emit_refused(PY, f"h{i}.example") for i in range(ALLOWLIST_MAX_PER_MIN + 5)]
    assert sent.count(True) == ALLOWLIST_MAX_PER_MIN and s.stats["capped_allowlist"] == 5
    assert s.should_emit_refused(CPP, "h99.example") is True                # the cap is per PC
    capped = f"h{ALLOWLIST_MAX_PER_MIN}.example"
    assert s.should_emit_refused(PY, capped) is False                       # still capped this minute
    clock[0] += 60
    assert s.should_emit_refused(PY, capped) is True                        # not remembered while capped
    assert s.should_emit_refused(PY, "h0.example") is False                 # inside its 5-minute window


def test_refused_events_follow_the_session_list(tmp_path, state_dict):
    d = _allow(state_dict)
    c = _cache(tmp_path, d)
    assert c.records_refused(PY) and c.records_refused("::ffff:" + PY)
    d["session_clients"] = [TEST]
    c2 = _cache(tmp_path, d, "net2")
    assert not c2.records_refused(PY)
    assert not c2.records_refused(None)


# -- the CCC never goes through the proxy -----------------------------------------------------------
def test_ccc_traffic_bypasses_the_proxy_in_both_modes():
    """gateway: nftables redirects only lab traffic to a destination other than the CCC; proxy_only: the
    PAC sends the CCC (and private addresses) DIRECT. So the dashboard, LMS and PAC never depend on the
    proxy's allowlist check, and the proxy's own upstream check (I-PROXY-1) refuses CCC addresses anyway."""
    nft = (ROOT / "proxy/nftables/xephyguard.nft").read_text()
    assert 'tcp dport { 80, 443 } ip daddr != @CCC_IP@ redirect to :@PROXY_PORT@' in nft
    pac = (ROOT / "server/app/Http/Controllers/Web/PublicController.php").read_text()
    assert 'host === "{$safeHost}") {\n    return "DIRECT";' in pac
    assert '$host = (string) (Setting::get(\'ccc_ip\') ?: $request->getHost());' in pac


# -- hooks -----------------------------------------------------------------------------------------
mitmproxy = pytest.importorskip("mitmproxy")
from mitmproxy import connection, http  # noqa: E402
from mitmproxy.proxy import server_hooks  # noqa: E402
from mitmproxy.test import taddons, tflow  # noqa: E402
from test_addon import _capture, _flow, _send_sni  # noqa: E402


@pytest.fixture
def addon(tmp_path, state_dict):
    import importlib.util

    sp = tmp_path / "state.json"
    sp.write_text(json.dumps(_allow(state_dict)))
    generate.generate(sp, tmp_path / "net")
    spec = importlib.util.spec_from_file_location("xephyguard_addon", ROOT / "proxy/addons/xephyguard_addon.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    a = mod.XephyGuard()
    with taddons.context(a) as tctx:
        tctx.configure(a, xg_policy=str(tmp_path / "net" / "proxy.json"),
                       xg_events_fallback=str(tmp_path / "events.jsonl"))
        yield a
    a.done()


def _server(ip, address, client_sni=None):
    client = tflow.tclient_conn()
    client.peername = (ip, 40001)
    client.sni = client_sni
    return server_hooks.ServerConnectionHookData(client=client, server=connection.Server(address=address))


@pytest.fixture
def dns(monkeypatch):
    answers = {"docs.python.org": "151.101.0.223", "pypi.org": "151.101.64.223", "example.com": "93.184.215.14"}

    async def fake(self, host, port, **kw):
        return [(socket.AF_INET, socket.SOCK_STREAM, 6, "", (answers[host], port))]

    monkeypatch.setattr(asyncio.BaseEventLoop, "getaddrinfo", fake)
    return answers


def _connect(addon, ip, host):
    f = tflow.tflow()
    f.client_conn.peername = (ip, 50000)
    f.request = http.Request.make("CONNECT", f"http://{host}:443/")
    f.request.host, f.request.port = host, 443
    addon.http_connect(f)
    return f


def test_hook_refusal_ships_allowlist_event_blocklist_keeps_its_own(addon):
    """Step 9, option (c): a refusal by the allowlist is a `blocked` event with category `allowlist`, the
    host and the layer, never a path or query; a blocklisted host keeps its category, rule and event."""
    emitted = _capture(addon)
    d = _send_sni(addon, PY, "example.com")
    assert d.ignore_connection is True and d.context.client.id in addon.blocked_conns
    _send_sni(addon, PY, "chat.openai.com")
    _send_sni(addon, PY, "docs.python.org")
    assert emitted == [
        {"client_ip": PY, "host": "example.com", "layer": "sni", "action": "blocked", "category": "allowlist",
         "reason": "not on this PC's allowlist"},
        {"client_ip": PY, "host": "chat.openai.com", "layer": "sni", "action": "blocked", "category": "ai",
         "matched": "openai.com", "reason": "domain blocklist"}]
    emitted.clear()
    f = _flow(PY, "example.org", "/private/page?q=secret+terms", scheme="http")
    addon.request(f)
    assert f.response.status_code == 403
    g = _flow(PY, "other.example", "/x?y=1")                       # Host of an inspected request
    addon.request(g)
    assert g.response.status_code == 403
    c = _connect(addon, PY, "tracker.example")                     # proxy_only: the CONNECT authority
    assert c.response.status_code == 403
    assert emitted == [
        {"client_ip": PY, "host": "example.org", "layer": "http", "action": "blocked", "category": "allowlist",
         "reason": "not on this PC's allowlist"},
        {"client_ip": PY, "host": "other.example", "layer": "http", "action": "blocked", "category": "allowlist",
         "reason": "not on this PC's allowlist"},
        {"client_ip": PY, "host": "tracker.example", "layer": "connect", "action": "blocked",
         "category": "allowlist", "reason": "not on this PC's allowlist"}]
    assert not any("path" in e or "matched" in e for e in emitted)


def test_allowlist_events_are_deduplicated_per_pc_and_host(addon):
    emitted = _capture(addon)
    for _ in range(3):
        _send_sni(addon, PY, "Example.com")
        _connect(addon, PY, "example.com.")                         # same host, other layer and spelling
        addon.request(_flow(PY, "example.com", "/a", scheme="http"))
    _send_sni(addon, CPP, "example.com")                            # another PC: its own event
    _send_sni(addon, PY, "www.example.com")                         # another host: its own event
    assert [(e["client_ip"], e["host"]) for e in emitted] == [
        (PY, "Example.com"), (CPP, "example.com"), (PY, "www.example.com")]
    assert addon.events.stats["deduped_allowlist"] == 8
    # blocklist hits are not deduplicated by this (unchanged)
    _send_sni(addon, PY, "chat.openai.com")
    _send_sni(addon, PY, "chat.openai.com")
    assert [e["category"] for e in emitted[3:]] == ["ai", "ai"]


def test_no_allowlist_event_outside_a_session(addon):
    emitted = _capture(addon, session_clients=[TEST, BLOCK_AI, EXEMPT])   # PY is not a session PC here
    assert _send_sni(addon, PY, "example.com").ignore_connection is True
    assert _connect(addon, PY, "example.com").response.status_code == 403
    f = _flow(PY, "example.com", "/", scheme="http")
    addon.request(f)
    assert f.response.status_code == 403                            # still refused, only not logged
    _send_sni(addon, PY, "chat.openai.com")                         # blocklist hits are shipped as before
    assert [(e["host"], e["category"]) for e in emitted] == [("chat.openai.com", "ai")]


def test_other_pcs_ship_exactly_what_they_did_before(addon):
    emitted = _capture(addon)
    _send_sni(addon, TEST, "example.com")
    _connect(addon, TEST, "example.com")
    _send_sni(addon, TEST, "chat.openai.com")
    f = _flow(TEST, "chat.openai.com", "/c?q=1", scheme="http")
    addon.request(f)
    assert [(e["action"], e["layer"], e["category"]) for e in emitted] == [
        ("blocked", "sni", "ai"), ("blocked", "http", "ai")]
    assert emitted[1]["path"] == "/c" and addon.events.stats["deduped_allowlist"] == 0


def test_server_connect_goes_to_the_checked_sni_not_the_clients_address(addon, dns):
    data = _server(PY, ("93.184.215.14", 443), client_sni="docs.python.org")   # hosts file / --resolve
    asyncio.run(addon.server_connect(data))
    assert data.server.error is None and data.server.address == ("151.101.0.223", 443)
    raw = _server(PY, ("93.184.215.14", 443))                                    # no TLS, no name
    asyncio.run(addon.server_connect(raw))
    assert "blocked by XephyGuard" in raw.server.error
    tunnel = _server(PY, ("pypi.org", 443))                                      # CONNECT authority, no SNI
    asyncio.run(addon.server_connect(tunnel))
    assert tunnel.server.error is None and tunnel.server.address == ("151.101.64.223", 443)
    other = _server(PY, ("example.com", 443))
    asyncio.run(addon.server_connect(other))
    assert "blocked by XephyGuard" in other.server.error
    # a Test PC keeps the address it connected to (unchanged behaviour)
    t = _server(TEST, ("93.184.215.14", 443), client_sni="docs.python.org")
    asyncio.run(addon.server_connect(t))
    assert t.server.error is None and t.server.address == ("93.184.215.14", 443)


def test_http_connect_refuses_hosts_off_the_list(addon):
    def connect(ip, host):
        f = _connect(addon, ip, host)
        return f.response.status_code if f.response else None

    assert connect(PY, "docs.python.org") is None
    assert connect(PY, "example.com") == 403
    assert connect(PY, "93.184.215.14") == 403
    assert connect(TEST, "example.com") is None


def test_request_is_rebound_to_the_checked_host(addon):
    f = _flow(PY, "93.184.215.14", "/3/", scheme="http")     # transparent: request.host is the dst IP
    f.request.headers["Host"] = "docs.python.org"
    addon.request(f)
    assert f.response is None and f.request.host == "docs.python.org"
    t = _flow(TEST, "93.184.215.14", "/", scheme="http")
    t.request.headers["Host"] = "docs.python.org"
    addon.request(t)
    assert t.request.host == "93.184.215.14"                  # other PCs unchanged


def test_http_connect_is_a_hook_of_hooks_http():
    from mitmproxy.addons import script

    mod = script.load_script(str(ROOT / "proxy/addons/xephyguard_addon.py"))
    assert type(mod.addons[0]).http_connect.__module__ == "hooks_http"


# -- Step 10 (owner 2026-12-01): known background hosts counted only; no-SNI refusals deduplicated --------
def _no_sni(addon, ip):
    import struct

    from mitmproxy import tls
    from mitmproxy.proxy import context

    body = bytes([3, 3]) + bytes(33) + struct.pack("!H", 2) + bytes([0x13, 0x01, 0x01, 0x00]) + struct.pack("!H", 0)
    client = tflow.tclient_conn()
    client.peername = (ip, 40002)
    data = tls.ClientHelloData(context.Context(client, None), tls.ClientHello(body))
    addon.tls_clienthello(data)
    return data


def test_quiet_hosts_are_refused_and_counted_not_shipped(addon):
    emitted = _capture(addon)
    assert _connect(addon, PY, "detectportal.firefox.com").response.status_code == 403        # still refused
    assert _send_sni(addon, PY, "www.msftconnecttest.com").ignore_connection is True     # subdomain matches
    f = _flow(PY, "msftconnecttest.com", "/connecttest.txt", scheme="http")
    addon.request(f)
    assert f.response.status_code == 403
    assert emitted == [] and addon.events.stats["quiet_allowlist"] == 3
    # quiet refusals use none of the per-PC cap: 30 other hosts in the same minute are all shipped
    for i in range(30):
        _send_sni(addon, PY, f"h{i}.example")
    assert len(emitted) == 30 and addon.events.stats["capped_allowlist"] == 0
    # only allowlist refusals are quiet: the same host for a Test PC passes as before, with no event
    assert _send_sni(addon, TEST, "detectportal.firefox.com").ignore_connection is True and len(emitted) == 30
    assert addon.cache.decide_tls(TEST, "detectportal.firefox.com").action == "pass"


def test_quiet_list_parsing_and_proxy_json(tmp_path, state_dict):
    from xg_netpolicy.state import State

    d = _allow(state_dict)
    d["allowlist_quiet"] = ["Detectportal.Firefox.com.", "https://x.example/", "*.evil.example", 7, "ok.example"]
    s = State.from_dict(d)
    assert s.allowlist_quiet == ["detectportal.firefox.com", "ok.example"]
    assert sum("allowlist_quiet" in x for x in s.skipped) == 3
    assert s.is_allowlist_quiet("a.ok.example") and not s.is_allowlist_quiet("notok.example")
    assert json.loads(generate.proxy_json(s))["allowlist_quiet"] == ["detectportal.firefox.com", "ok.example"]
    d["allowlist_quiet"] = "msftconnecttest.com"                                       # not a list: all logged
    s = State.from_dict(d)
    assert s.allowlist_quiet == [] and not s.is_allowlist_quiet("msftconnecttest.com")
    del d["allowlist_quiet"]                                                           # older server: as before
    s = State.from_dict(d)
    assert s.allowlist_quiet is None and "allowlist_quiet" not in json.loads(generate.proxy_json(s))


def test_no_sni_of_an_allowlist_pc_is_deduplicated_and_capped(addon):
    emitted = _capture(addon)
    for _ in range(3):
        assert _no_sni(addon, PY).ignore_connection is True
    assert [(e["client_ip"], e["category"], e["host"]) for e in emitted] == [(PY, "no_sni", "")]
    assert addon.events.stats["deduped_allowlist"] == 2
    emitted.clear()
    for _ in range(3):                                                  # a Test PC ships every one, as before
        _no_sni(addon, TEST)
    assert [e["category"] for e in emitted] == ["no_sni"] * 3
    emitted = _capture(addon, session_clients=[TEST])                  # an allowlist PC outside a session: none
    _no_sni(addon, CPP)
    assert [e["client_ip"] for e in emitted] == []

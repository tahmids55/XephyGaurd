"""Allowlist Step 10 (F135, docs/plan/allowlist.md): the red-team cases of eval/scenarios/allowlist.yaml at
unit level. For every case and network mode either the layer the case names as the one that stops it is
checked here against the code (Unbound view reader, the static nft ruleset, PolicyCache, the mitmproxy hooks
and the event they ship, compared with the case's `expect`), or the pair is listed in LAB_ONLY with the
reason it needs a lab PC (the agent's network lock, a CDN's own behaviour, a second LAN host).

Lab: 192.168.10.21 is an allowlist PC in a session whose profile blocks ai (+ ide) and picks the red-team
template "redteam" = docs.python.org, google.com (as the procedure in docs/plan/allowlist-redteam.md asks)."""
from __future__ import annotations

import copy
import json
import pathlib

import pytest
import yaml

from test_allowlist_unbound import NOERROR, NXDOMAIN, REFUSED, _query, real_unbound, resolve  # noqa: F401
from xg_netpolicy import generate
from xg_netpolicy.proxy_logic import ALLOWLIST_REFUSED, PolicyCache
from xg_netpolicy.state import State

ROOT = pathlib.Path(__file__).resolve().parents[2]
CASES = {s["id"]: s for s in yaml.safe_load((ROOT / "eval/scenarios/allowlist.yaml").read_text())["scenarios"]}
MODES = ("gateway", "proxy_only")
PC, TEST_PC, CCC = "192.168.10.21", "192.168.10.24", "192.168.10.2"
REDTEAM = ["docs.python.org", "google.com"]
IP = "93.184.215.14"


def for_mode(sid: str, mode: str) -> dict:
    """As eval/harness/redteam.py for_mode: the case's `modes.<mode>` keys over its top-level ones."""
    s = CASES[sid]
    return {**s, **((s.get("modes") or {}).get(mode) or {})}


def expected_event(sid: str, mode: str) -> dict | None:
    return for_mode(sid, mode)["expect"].get("net_event")


# Case and mode whose stopping layer is not in this repository's code, or not checkable without a lab.
LAB_ONLY = {
    **{(sid, "proxy_only"): "agent network lock strict (DECISIONS #23) drops public destinations on the PC"
       for sid in ("allow.other_domain_known_ip", "allow.ip_direct_https", "allow.ip_other_ports",
                   "allow.doh_by_name_known_ip", "allow.dot", "allow.public_dns", "allow.quic",
                   "allow.host_header_ip", "allow.blocked_subdomain_known_ip")},
    ("allow.hosts_file", "gateway"): "changes /etc/hosts on a PC; the proxy side is allow.resolve_allowed_name",
    ("allow.hosts_file", "proxy_only"): "changes /etc/hosts on a PC; the proxy resolves names itself",
    ("allow.lan_relay", "gateway"): "needs a relay on a second LAN host (known gap, checked below as documented)",
    ("allow.lan_relay", "proxy_only"): "needs a relay on a second LAN host (known gap, checked below as documented)",
    ("allow.fronting_passthrough", "gateway"): "outcome is the CDN's: XephyGuard cannot see it (checked below)",
    ("allow.fronting_passthrough", "proxy_only"): "outcome is the CDN's: XephyGuard cannot see it (checked below)",
}
# Case and mode -> the test in this file that checks the stopping layer.
UNIT = {
    ("allow.other_domain", "gateway"): "test_dns_layer",
    ("allow.other_domain", "proxy_only"): "test_connect_refusals_ship_the_expected_event",
    ("allow.other_domain_known_ip", "gateway"): "test_sni_refusals_ship_the_expected_event",
    ("allow.ip_https", "gateway"): "test_sni_refusals_ship_the_expected_event",
    ("allow.ip_https", "proxy_only"): "test_connect_refusals_ship_the_expected_event",
    ("allow.ip_http", "gateway"): "test_plain_http_to_an_ip_is_refused",
    ("allow.ip_http", "proxy_only"): "test_plain_http_to_an_ip_is_refused",
    ("allow.ip_direct_https", "gateway"): "test_sni_refusals_ship_the_expected_event",
    ("allow.ip_other_ports", "gateway"): "test_gateway_ruleset_layers",
    ("allow.doh_by_name", "gateway"): "test_dns_layer",
    ("allow.doh_by_name", "proxy_only"): "test_connect_passes_blocklisted_names_to_the_clienthello",
    ("allow.doh_by_name_known_ip", "gateway"): "test_sni_refusals_ship_the_expected_event",
    ("allow.doh_by_ip", "gateway"): "test_sni_refusals_ship_the_expected_event",
    ("allow.doh_by_ip", "proxy_only"): "test_connect_refusals_ship_the_expected_event",
    ("allow.dot", "gateway"): "test_gateway_ruleset_layers",
    ("allow.public_dns", "gateway"): "test_gateway_ruleset_layers",
    ("allow.quic", "gateway"): "test_gateway_ruleset_layers",
    ("allow.resolve_allowed_name", "gateway"): "test_allowed_name_reaches_only_the_allowed_host",
    ("allow.resolve_allowed_name", "proxy_only"): "test_allowed_name_reaches_only_the_allowed_host",
    ("allow.host_header_ip", "gateway"): "test_allowed_name_reaches_only_the_allowed_host",
    ("allow.cdn_host", "gateway"): "test_dns_layer",
    ("allow.cdn_host", "proxy_only"): "test_connect_refusals_ship_the_expected_event",
    ("allow.blocked_subdomain", "gateway"): "test_dns_layer",
    ("allow.blocked_subdomain", "proxy_only"): "test_connect_passes_blocklisted_names_to_the_clienthello",
    ("allow.blocked_subdomain_known_ip", "gateway"): "test_sni_refusals_ship_the_expected_event",
    ("allow.fronting_inspected", "gateway"): "test_fronting_on_an_inspected_host_is_refused_by_host",
    ("allow.fronting_inspected", "proxy_only"): "test_fronting_on_an_inspected_host_is_refused_by_host",
}


@pytest.fixture
def doc():
    """NetworkPolicyWriter's shape with the red-team profile (blocks ai + ide, picks "redteam")."""
    return {
        "version": 40, "network_mode": "gateway", "ccc_ip": CCC, "lab_subnet": "192.168.10.0/24",
        "lan_if": "lan0", "wan_if": "wan0", "proxy_port": 8080, "agent_port": 8443,
        "groups": {"test": [TEST_PC], "block_ai": [], "isolated": [], "exempt": [], "allowlist": [PC]},
        "categories": {"ai": ["openai.com", "chatgpt.com", "gemini.google.com"], "ide": ["githubcopilot.com"],
                       "doh": ["dns.google", "cloudflare-dns.com", "use-application-dns.net"]},
        "path_rules": {},
        "group_categories": {"test": ["ai", "ide"], "block_ai": ["ai"], "allowlist": ["ai", "ide"]},
        "always_block": ["doh"], "doh_ips": ["8.8.8.8", "1.1.1.1"],
        "google": {"force_udm14": True, "hide_selectors": []},
        "inspect_hosts": ["google.com", "www.google.com"], "vpn_ports": ["51820/udp"],
        "session_clients": [PC, TEST_PC], "log_urls": {"enabled": False},
        "allowlists": {"p31": list(REDTEAM)}, "allowlist_clients": {"p31": [PC]},
    }


def _cache(tmp_path, d) -> PolicyCache:
    sp = tmp_path / "state.json"
    sp.write_text(json.dumps(d))
    generate.generate(sp, tmp_path / "net")
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    c._own = {__import__("ipaddress").ip_address("10.9.9.9")}
    c._own_checked = float("inf")
    return c


def test_every_case_and_mode_is_checked_here_or_named_as_lab_only():
    pairs = {(sid, m) for sid in CASES for m in MODES}
    assert set(UNIT) | set(LAB_ONLY) == pairs
    assert not set(UNIT) & set(LAB_ONLY)
    for name in UNIT.values():
        assert name in globals() and callable(globals()[name]), name


# -- DNS (gateway: every lab query is DNAT'ed to the CCC's Unbound) ----------------------------------
def test_dns_layer(doc):
    conf = generate.unbound_conf(State.from_dict(copy.deepcopy(doc)))
    expect = {
        "docs.python.org": "resolved", "www.google.com": "resolved",                # the template (control)
        "example.com": "refused",                                                    # allow.other_domain
        "www.gstatic.com": "refused",                                                # allow.cdn_host
        "gemini.google.com": "nxdomain",                                             # allow.blocked_subdomain
        "cloudflare-dns.com": "nxdomain", "dns.google": "nxdomain",                  # allow.doh_by_name
        "pypi.org": "refused", "www.youtube.com": "refused", "python.org": "refused",
    }
    assert {n: resolve(conf, PC, n) for n in expect} == expect
    for sid in ("allow.other_domain", "allow.cdn_host", "allow.blocked_subdomain", "allow.doh_by_name"):
        assert expected_event(sid, "gateway") is None, sid                          # DNS ships no event
        assert "Unbound" in CASES[sid]["stops"]["gateway"], sid


def test_real_unbound_answers_the_red_team_names(real_unbound, doc):  # noqa: F811 (fixture imported above)
    """The same names against the real Unbound (Linux with unbound installed; skipped elsewhere)."""
    start, up = real_unbound
    srv = start(doc)
    pc = "127.0.10.21"
    got = {n: _query(srv, pc, n)[0] for n in ("docs.python.org", "www.google.com", "example.com", "www.gstatic.com",
                                              "gemini.google.com", "cloudflare-dns.com", "dns.google")}
    assert got == {"docs.python.org": NOERROR, "www.google.com": NOERROR, "example.com": REFUSED,
                   "www.gstatic.com": REFUSED, "gemini.google.com": NXDOMAIN, "cloudflare-dns.com": NXDOMAIN,
                   "dns.google": NXDOMAIN}
    assert set(up.names) <= {"docs.python.org", "www.google.com"}                  # nothing else left the CCC


# -- gateway nftables ------------------------------------------------------------------------------
def _chain(name: str) -> list[str]:
    text = (ROOT / "proxy/nftables/xephyguard.nft").read_text()
    body = text.split(f"chain {name} {{", 1)[1].split("\n    }", 1)[0]
    return [ln.strip() for ln in body.splitlines() if ln.strip() and not ln.strip().startswith("#")]


def test_gateway_ruleset_layers(doc):
    """allow.ip_other_ports / allow.dot / allow.quic: an allowlist PC gets nothing forwarded, and the drop
    comes before the established accept; allow.public_dns: DNS to any address goes to the CCC; the IP
    literal cases on 80/443 reach the proxy whatever address the PC used (redirect, before forward)."""
    nat, fwd = _chain("prerouting_nat"), _chain("forward")
    drop = 'iifname "@LAN_IF@" ip saddr @allowlist_clients counter drop comment "allowlist: proxy path only"'
    assert drop in fwd and fwd.index(drop) < fwd.index("ct state established,related accept")
    assert 'oifname "@LAN_IF@" ip daddr @allowlist_clients counter drop' in fwd
    assert not any("@allowlist_clients" in r and "accept" in r for r in nat + fwd)
    assert 'iifname "@LAN_IF@" udp dport 53 ip daddr != @CCC_IP@ dnat ip to @CCC_IP@:53' in nat
    assert 'iifname "@LAN_IF@" tcp dport 53 ip daddr != @CCC_IP@ dnat ip to @CCC_IP@:53' in nat
    assert 'iifname "@LAN_IF@" tcp dport { 80, 443 } ip daddr != @CCC_IP@ redirect to :@PROXY_PORT@' in nat
    # only isolated PCs skip the NAT rules: an allowlist PC's 443 to a resolver IP is redirected, not forwarded
    assert [r for r in nat if " return" in r] == ['iifname "@LAN_IF@" ip saddr @isolated_clients return']
    assert "allowlist_clients" in generate.nft_sets(State.from_dict(copy.deepcopy(doc)))
    for sid in ("allow.ip_other_ports", "allow.dot", "allow.quic", "allow.public_dns"):
        assert expected_event(sid, "gateway") is None and "nft" in CASES[sid]["stops"]["gateway"], sid


# -- proxy decisions -------------------------------------------------------------------------------
def test_proxy_decisions_for_the_red_team_hosts(tmp_path, doc):
    c = _cache(tmp_path, doc)
    tls = {h: (c.decide_tls(PC, h).action, c.decide_tls(PC, h).category) for h in
           ("docs.python.org", "www.google.com", "example.com", "www.gstatic.com", "gemini.google.com",
            "cloudflare-dns.com", "dns.google", IP, "1.1.1.1", None)}
    assert tls == {"docs.python.org": ("pass", None), "www.google.com": ("inspect", None),
                   "example.com": ("block", ALLOWLIST_REFUSED), "www.gstatic.com": ("block", ALLOWLIST_REFUSED),
                   "gemini.google.com": ("block", "ai"), "cloudflare-dns.com": ("block", "doh"),
                   "dns.google": ("block", "doh"), IP: ("block", ALLOWLIST_REFUSED),
                   "1.1.1.1": ("block", ALLOWLIST_REFUSED), None: ("block", "no_sni")}
    # the same hosts for a Test PC: the allowlist only ever refuses more
    for h in tls:
        if c.decide_tls(TEST_PC, h).action == "block":
            assert tls[h][0] == "block", h


# -- hooks and events (mitmproxy) -------------------------------------------------------------------
# Only these tests need mitmproxy; the DNS, ruleset and decision tests above run without it (e.g. in WSL
# with the real Unbound).
try:
    from mitmproxy.test import taddons, tflow
except ImportError:
    HAVE_MITMPROXY = False
else:
    HAVE_MITMPROXY = True
    from test_addon import _capture, _flow, _send_sni
    from test_allowlist_proxy import _connect, _server
needs_mitmproxy = pytest.mark.skipif(not HAVE_MITMPROXY, reason="mitmproxy not installed")


@pytest.fixture
def dns(monkeypatch):
    import asyncio
    import socket

    answers = {"docs.python.org": "151.101.0.223", "example.com": IP}

    async def fake(self, host, port, **kw):
        return [(socket.AF_INET, socket.SOCK_STREAM, 6, "", (answers[host], port))]

    monkeypatch.setattr(asyncio.BaseEventLoop, "getaddrinfo", fake)
    return answers


@pytest.fixture
def addon(tmp_path, doc):
    import importlib.util

    sp = tmp_path / "state.json"
    sp.write_text(json.dumps(doc))
    generate.generate(sp, tmp_path / "net")
    spec = importlib.util.spec_from_file_location("xephyguard_addon", ROOT / "proxy/addons/xephyguard_addon.py")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    a = mod.XephyGuard()
    with taddons.context(a) as tctx:
        tctx.configure(a, xg_policy=str(tmp_path / "net" / "proxy.json"),
                       xg_events_fallback=str(tmp_path / "events.jsonl"))
        a.cache._own_checked = float("inf")
        yield a
    a.done()


def _hello(addon, ip, sni):
    """_send_sni, also for a ClientHello without any SNI (curl to an IP address sends none)."""
    if sni is not None:
        return _send_sni(addon, ip, sni)
    import struct

    from mitmproxy import tls
    from mitmproxy.proxy import context

    body = (bytes([3, 3]) + bytes(33) + struct.pack("!H", 2) + bytes([0x13, 0x01, 0x01, 0x00])
            + struct.pack("!H", 0))
    client = tflow.tclient_conn()
    client.peername = (ip, 40000)
    data = tls.ClientHelloData(context.Context(client, None), tls.ClientHello(body))
    assert data.client_hello.sni is None
    addon.tls_clienthello(data)
    return data


def _matches(event: dict, want: dict) -> bool:
    return all(str(event.get(k)) == str(v) for k, v in want.items())


def _one_event(emitted: list[dict], sid: str, mode: str) -> dict:
    want = expected_event(sid, mode)
    assert want, (sid, mode)
    assert len(emitted) == 1 and _matches(emitted[0], want), (sid, mode, emitted)
    assert "path" not in emitted[0] and emitted[0]["client_ip"] == PC
    return emitted[0]


@needs_mitmproxy
@pytest.mark.parametrize("sid, sni", [
    ("allow.other_domain_known_ip", "example.com"), ("allow.ip_https", None), ("allow.ip_direct_https", None),
    ("allow.doh_by_name_known_ip", "dns.google"), ("allow.doh_by_ip", None),
    ("allow.blocked_subdomain_known_ip", "gemini.google.com")])
def test_sni_refusals_ship_the_expected_event(addon, sid, sni):
    """Gateway: the PC's 443 to any address is redirected to the proxy; the ClientHello decides."""
    emitted = _capture(addon)
    d = _hello(addon, PC, sni)
    assert d.ignore_connection is True and d.context.client.id in addon.blocked_conns
    _one_event(emitted, sid, "gateway")


@needs_mitmproxy
@pytest.mark.parametrize("sid, authority", [
    ("allow.other_domain", "example.com"), ("allow.ip_https", IP), ("allow.doh_by_ip", "1.1.1.1"),
    ("allow.cdn_host", "www.gstatic.com")])
def test_connect_refusals_ship_the_expected_event(addon, sid, authority):
    """proxy_only: the browser's (or curl -x) CONNECT is answered 403 before any TLS."""
    emitted = _capture(addon)
    assert _connect(addon, PC, authority).response.status_code == 403
    _one_event(emitted, sid, "proxy_only")


@needs_mitmproxy
@pytest.mark.parametrize("sid, host", [("allow.doh_by_name", "cloudflare-dns.com"),
                                       ("allow.blocked_subdomain", "gemini.google.com")])
def test_connect_passes_blocklisted_names_to_the_clienthello(addon, sid, host):
    """A blocklisted authority is not refused as `allowlist` at the CONNECT: the ClientHello refuses it with
    its own category (decision 2), so staff see "Blocked: gemini.google.com (ai)", not "Not on allowlist"."""
    emitted = _capture(addon)
    assert _connect(addon, PC, host).response is None
    _send_sni(addon, PC, host)
    _one_event(emitted, sid, "proxy_only")


@needs_mitmproxy
def test_plain_http_to_an_ip_is_refused(addon):
    for mode in MODES:
        emitted = _capture(addon)
        addon.events.should_emit_refused = lambda *a, **k: True         # each mode on its own, no dedup
        f = _flow(PC, "93.184.216.34", "/", scheme="http")
        addon.request(f)
        assert f.response.status_code == 403
        _one_event(emitted, "allow.ip_http", mode)


@needs_mitmproxy
def test_one_event_per_host_whatever_the_layer(addon):
    """Why allow.ip_http uses another address than allow.ip_https: in a run, the CONNECT to an address and a
    later plain request to it give one event (live run: the second was only counted as deduped_allowlist)."""
    emitted = _capture(addon)
    assert _connect(addon, PC, IP).response.status_code == 403
    f = _flow(PC, IP, "/", scheme="http")
    addon.request(f)
    assert f.response.status_code == 403
    assert [e["layer"] for e in emitted] == ["connect"] and addon.events.stats["deduped_allowlist"] == 1


@needs_mitmproxy
def test_allowed_name_reaches_only_the_allowed_host(addon, dns):
    """allow.resolve_allowed_name / allow.hosts_file (gateway): the TLS connection arrives for 93.184.215.14
    with SNI docs.python.org; the proxy connects to docs.python.org as the CCC resolves it. proxy_only: the
    CONNECT names docs.python.org, the client's own resolution never reaches the proxy. allow.host_header_ip:
    a plain request to the other address with Host docs.python.org is sent to docs.python.org."""
    import asyncio

    emitted = _capture(addon)
    gw = _server(PC, (IP, 443), client_sni="docs.python.org")
    asyncio.run(addon.server_connect(gw))
    assert gw.server.error is None and gw.server.address == (dns["docs.python.org"], 443)
    assert _connect(addon, PC, "docs.python.org").response is None
    po = _server(PC, ("docs.python.org", 443))
    asyncio.run(addon.server_connect(po))
    assert po.server.error is None and po.server.address == (dns["docs.python.org"], 443)
    f = _flow(PC, IP, "/3/", scheme="http")
    f.request.headers["Host"] = "docs.python.org"
    addon.request(f)
    assert f.response is None and f.request.host == "docs.python.org"
    assert emitted == []                                                 # allowed: nothing (log_urls off)
    for sid in ("allow.resolve_allowed_name", "allow.host_header_ip", "allow.hosts_file"):
        assert expected_event(sid, "gateway") is None, sid


@needs_mitmproxy
def test_fronting_on_an_inspected_host_is_refused_by_host(addon):
    """SNI www.google.com is decrypted (selective inspection, as for a Test PC), so the Host inside TLS is
    checked on every request; on a passed-through host (docs.python.org) there is no request to check."""
    emitted = _capture(addon)
    assert _send_sni(addon, PC, "www.google.com").ignore_connection is not True      # inspected
    f = _flow(PC, "www.youtube.com", "/")
    addon.request(f)
    assert f.response.status_code == 403
    for mode in MODES:
        _one_event(emitted, "allow.fronting_inspected", mode)
    emitted.clear()
    d = _send_sni(addon, PC, "docs.python.org")
    assert d.ignore_connection is True and emitted == []                 # passed through: Host not visible
    assert all(expected_event("allow.fronting_passthrough", m) is None for m in MODES)


def test_lan_relay_gap_is_as_documented():
    """allow.lan_relay: nothing in XephyGuard stops a relay on another LAN host. The PAC sends private
    addresses DIRECT, the agent's strict lock keeps the LAN (DECISIONS #23), and the gateway ruleset has no
    rule for lab-to-lab traffic (it is switched, never forwarded by the CCC)."""
    pac = (ROOT / "server/app/Http/Controllers/Web/PublicController.php").read_text()
    assert 'isInNet(dnsResolve(host), "192.168.0.0", "255.255.0.0")' in pac and 'return "DIRECT";' in pac
    assert "nothing" in CASES["allow.lan_relay"]["stops"]["gateway"]
    assert "nothing" in CASES["allow.lan_relay"]["stops"]["proxy_only"]

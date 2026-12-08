import json
import pathlib
import time

import pytest

from xg_netpolicy import generate
from xg_netpolicy.domains import NEVER_INSPECT, DomainSet, InspectHosts, PathRules, normalize_domain, parse_list
from xg_netpolicy.proxy_logic import (PolicyCache, google_search_rewrite, inject_css, local_addresses, loggable_path,
                                      refused_destination, upstream_refusal)
from xg_netpolicy.state import State


def test_normalize_and_parse():
    assert normalize_domain("https://Chat.OpenAI.com/c/123") == "chat.openai.com"
    assert normalize_domain("*.claude.ai") == "claude.ai"
    assert normalize_domain("8.8.8.8") is None
    assert normalize_domain("# comment") is None
    doms, paths = parse_list("openai.com [chat]\n0.0.0.0 bad.example\n# x\nhuggingface.co/chat [chat]\n")
    assert doms == ["bad.example", "openai.com"]
    assert paths == ["huggingface.co/chat"]


def test_domain_suffix_matching():
    ds = DomainSet.of(["openai.com", "x.ai"])
    assert ds.matches("api.openai.com") == "openai.com"
    assert ds.matches("OPENAI.COM.") == "openai.com"
    assert ds.matches("notopenai.com") is None
    assert ds.matches("grok.x.ai") == "x.ai"
    assert ds.matches("max.ai") is None


def test_path_rules():
    pr = PathRules.of(["huggingface.co/chat"])
    assert pr.matches("huggingface.co", "/chat/conversation/1")
    assert pr.matches("huggingface.co", "/chat?x=1")
    assert not pr.matches("huggingface.co", "/models")
    assert not pr.matches("huggingface.co", "/chatterbox")


@pytest.mark.parametrize("path", [
    "/%63hat", "/%63%68%61%74/x", "//chat", "/chat;jsessionid=1", "/chat;x/conversation", "/x/../chat",
    "/./chat", "\\chat", "/CHAT", "/%2563hat", "/%2Fchat", "///chat//new", "/chat/", "/chat#frag", "/%63hat?q=1",
])
def test_path_rules_match_normalised_paths(path):
    """I-PROXY-16: percent-encoding, duplicate slashes, ;params, dot segments and case no longer
    get past a path rule."""
    assert PathRules.of(["huggingface.co/chat"]).matches("huggingface.co", path) == "huggingface.co/chat"


@pytest.mark.parametrize("path", ["/chatterbox", "/%63hatterbox", "/models;chat", "/models/chat", "/chat/../models", "/"])
def test_path_rules_normalising_does_not_widen_rules(path):
    assert PathRules.of(["huggingface.co/chat"]).matches("huggingface.co", path) is None


def test_normalize_path():
    from xg_netpolicy.domains import normalize_path

    assert normalize_path("") == "/" and normalize_path("?q=1") == "/" and normalize_path("/") == "/"
    assert normalize_path("//a//b;p=1/./c/../D?x#y") == "/a/b/d"
    assert normalize_path("/../../etc") == "/etc"
    assert normalize_path("/%zz") == "/%zz"                     # invalid escapes kept as they are
    assert PathRules.of(["huggingface.co//Chat/"]).rules == [("huggingface.co", "/chat")]


def test_state_groups(state_dict):
    s = State.from_dict(state_dict)
    assert s.group_of("192.168.10.21") == "test"
    assert s.group_of("192.168.10.22") == "exempt"            # override wins
    assert s.group_of("::ffff:192.168.10.30") == "block_ai"
    assert s.group_of("192.168.10.99") is None
    assert s.blocked_domains_for_group("test").matches("api.githubcopilot.com")
    assert not s.blocked_domains_for_group("block_ai").matches("githubcopilot.com")
    assert s.blocked_domains_for_group(None).matches("dns.google")  # DoH always blocked
    assert not s.blocked_domains_for_group("exempt").matches("openai.com")


BAD_PC_ENTRIES = ["10.0.0.5", "2001:db8::5", "fe80::1", "::ffff:192.168.10.23", "not-an-ip", "", 5, None,
                  ["192.168.10.24"]]


def test_state_skips_bad_group_entries_and_keeps_the_rest(state_dict, caplog):
    state_dict["groups"]["test"] += BAD_PC_ENTRIES + [" 192.168.10.26 "]
    with caplog.at_level("WARNING", logger="xg-netpolicy.state"):
        s = State.from_dict(state_dict)
    assert s.groups["test"] == ["192.168.10.21", "192.168.10.26"]
    assert s.groups["block_ai"] == ["192.168.10.30"] and s.groups["isolated"] == ["192.168.10.40"]
    assert len(s.skipped) == len(BAD_PC_ENTRIES) and all(x.startswith("groups.test: ") for x in s.skipped)
    assert "'10.0.0.5' (outside the lab subnet 192.168.10.0/24)" in s.skipped[0]
    assert "(not IPv4)" in s.skipped[1] and "(not a string (int))" in s.skipped[6]
    assert caplog.text.count("groups.test: skipping") == len(BAD_PC_ENTRIES)
    assert s.group_of("192.168.10.21") == "test" and s.group_of("10.0.0.5") is None


@pytest.mark.parametrize("bad", [
    {"groups": ["192.168.10.21"]},
    {"groups": {"test": "192.168.10.21"}},
    {"groups": {"test": None}},
    {"google": ["udm14"]},
    {"google": {"udm14_clients": "192.168.10.21"}},
    {"ccc_ip": "ccc"},
    {"lab_subnet": "lab"},
    {"lab_subnet": 3232238080},
    {"ccc_ip": 3232238082},
])
def test_state_still_rejects_structural_errors(state_dict, bad):
    with pytest.raises(ValueError):
        State.from_dict(dict(state_dict, **bad))


def test_generate_and_proxy_enforce_other_pcs_when_one_ip_is_bad(state_dict, tmp_path):
    state_dict["groups"]["test"] += ["10.0.0.5", "2001:db8::5"]
    state_dict["groups"]["isolated"].append(7)
    state_dict["google"]["udm14_clients"] = ["192.168.10.21", "fe80::1"]
    state = tmp_path / "state.json"
    state.write_text(json.dumps(state_dict))
    out = tmp_path / "net"
    generate.generate(state, out)
    unbound = (out / "unbound-xephyguard.conf").read_text()
    assert "access-control-view: 192.168.10.21/32 xg_test" in unbound
    assert "10.0.0.5" not in unbound and "2001:db8" not in unbound
    proxy = json.loads((out / "proxy.json").read_text())
    assert proxy["groups"]["test"] == ["192.168.10.21"]
    assert proxy["google"]["udm14_clients"] == ["192.168.10.21"]
    assert state_dict["google"]["udm14_clients"] == ["192.168.10.21", "fe80::1"]  # input not mutated

    # the proxy also validates what it reads (a hand-edited or older proxy.json): one bad IP
    # must not keep the previous policy for every PC
    pj = out / "proxy.json"
    pj.write_text(json.dumps(dict(state_dict, version=8)))
    c = PolicyCache(pj)
    assert c.state.version == 8
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"
    assert c.decide_tls("192.168.10.40", "example.com").action == "block"
    assert c.decide_tls("10.0.0.5", "chatgpt.com").action == "pass"
    assert c.wants_google_rewrite("192.168.10.21") is True


def test_watch_applies_document_with_one_bad_ip(state_file, state_dict, tmp_path, monkeypatch, caplog):
    calls = []
    out = tmp_path / "net"
    monkeypatch.setattr(generate, "apply", lambda changed: calls.append(json.loads((out / "proxy.json").read_text())["version"]))

    def on_sleep(n):
        if n == 1:  # a new Test session; one PC reported from an address outside the lab subnet
            groups = dict(state_dict["groups"], test=state_dict["groups"]["test"] + ["192.168.10.50", "10.0.0.5"])
            state_file.write_text(json.dumps(dict(state_dict, version=6, groups=groups)))
        return n < 3

    with caplog.at_level("WARNING"):
        _run_watch(state_file, out, monkeypatch, on_sleep)
    assert calls == [5, 6]
    assert "invalid state document" not in caplog.text
    assert "groups.test: skipping '10.0.0.5', outside the lab subnet" in caplog.text


def test_generate_outputs(state_file, tmp_path):
    out = tmp_path / "net"
    changed = generate.generate(state_file, out)
    assert all(changed.values())
    unbound = (out / "unbound-xephyguard.conf").read_text()
    assert 'local-zone: "dns.google." always_nxdomain' in unbound
    assert "access-control-view: 192.168.10.21/32 xg_test" in unbound
    assert 'name: "xg_test"' in unbound
    test_view = unbound.split('name: "xg_test"')[1].split("view:")[0]
    assert 'local-zone: "openai.com." always_nxdomain' in test_view
    assert 'local-zone: "githubcopilot.com." always_nxdomain' in test_view
    block_ai_view = unbound.split('name: "xg_block_ai"')[1].split("view:")[0]
    assert "githubcopilot.com" not in block_ai_view
    assert sorted(f.name for f in out.iterdir()) == ["proxy.json", "unbound-xephyguard.conf"]   # no nft files (DECISIONS #42)
    proxy = json.loads((out / "proxy.json").read_text())
    assert proxy["version"] == 5
    # unchanged input -> nothing rewritten
    assert not any(generate.generate(state_file, out).values())


def test_tls_decisions(state_file, tmp_path):
    generate.generate(state_file, tmp_path / "net")
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"
    assert c.decide_tls("192.168.10.21", "chatgpt.com").category == "ai"
    assert c.decide_tls("192.168.10.21", "www.google.com").action == "inspect"
    assert c.decide_tls("192.168.10.21", "github.com").action == "pass"
    assert c.decide_tls("192.168.10.21", None).action == "block"        # no SNI in Test mode
    assert c.decide_tls("192.168.10.99", "chatgpt.com").action == "pass"  # no session for this PC
    assert c.decide_tls("192.168.10.99", "dns.google").action == "block"  # DoH always blocked
    assert c.decide_tls("192.168.10.22", "chatgpt.com").action == "pass"  # exempt PC
    assert c.decide_tls("192.168.10.40", "example.com").action == "block"  # isolated
    assert c.decide_http("192.168.10.21", "huggingface.co", "/chat/x").action == "block"
    assert c.decide_http("192.168.10.21", "huggingface.co", "/datasets").action == "pass"


def test_path_rule_block_has_category_of_matched_rule(state_file, state_dict, tmp_path):
    """I-PROXY-24: a path-rule block names the category whose rule list matched, not always "ai"."""
    state_dict["path_rules"] = {"ai": ["huggingface.co/chat"], "ide": ["aws.amazon.com/q"]}
    state_file.write_text(json.dumps(state_dict))
    generate.generate(state_file, tmp_path / "net")
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    d = c.decide_http("192.168.10.21", "aws.amazon.com", "/q/chat")
    assert (d.action, d.category, d.matched, d.reason) == ("block", "ide", "aws.amazon.com/q", "path rule")
    d = c.decide_http("192.168.10.21", "huggingface.co", "/chat")
    assert (d.action, d.category, d.matched) == ("block", "ai", "huggingface.co/chat")
    # block_ai blocks only "ai": the IDE rule does not apply there, the AI one does
    assert c.decide_http("192.168.10.30", "aws.amazon.com", "/q").action == "pass"
    assert c.decide_http("192.168.10.30", "huggingface.co", "/chat").category == "ai"
    assert c.decide_http("192.168.10.22", "aws.amazon.com", "/q").action == "pass"  # exempt


def test_inspect_hosts_match_exactly_with_opt_in_wildcard():
    h = InspectHosts.of(["Google.com", "www.google.com.", "*.example.org", "*.google.com", "bad host", 7])
    assert h.matches("google.com") and h.matches("WWW.Google.com") and h.matches("www.google.com.")
    assert not h.matches("google.com.evil.net") and not h.matches("notgoogle.com")
    assert h.matches("a.example.org") and h.matches("a.b.example.org")
    assert not h.matches("example.org")                    # "*." is subdomains only
    assert h.matches("news.google.com")                    # opted in via *.google.com
    for host in ("accounts.google.com", "mail.google.com", "docs.google.com", "drive.google.com",
                 "x.mail.google.com", "login.live.com", "login.microsoftonline.com", "outlook.office.com"):
        assert not h.matches(host), host                   # never decrypted, wildcard or not
    assert not InspectHosts.of(sorted(NEVER_INSPECT)).matches("accounts.google.com")
    assert not h.matches(None) and not h.matches("")


def test_seed_inspect_hosts_cover_search_but_not_google_accounts(state_dict, tmp_path):
    # the seed is a plain YAML list; read it without PyYAML (not a proxy dependency)
    text = (pathlib.Path(__file__).resolve().parents[2] / "data/network/proxy.yaml").read_text()
    block = text.split("\ninspect_hosts:\n", 1)[1].split("\n\n", 1)[0]
    state_dict["inspect_hosts"] = [ln.strip()[2:] for ln in block.splitlines() if ln.strip().startswith("- ")]
    assert "www.google.com" in state_dict["inspect_hosts"]
    p = tmp_path / "proxy.json"
    p.write_text(json.dumps(state_dict))
    c = PolicyCache(p)
    for host in ("www.google.com", "google.com", "www.google.co.uk", "www.bing.com", "huggingface.co",
                 "duckduckgo.com", "search.brave.com"):
        assert c.decide_tls("192.168.10.21", host).action == "inspect", host
    for host in ("accounts.google.com", "mail.google.com", "docs.google.com", "drive.google.com",
                 "login.live.com", "maps.google.com", "cdn.huggingface.co", "copilot.bing.com.evil.net"):
        assert c.decide_tls("192.168.10.21", host).action == "pass", host
    assert c.decide_tls("192.168.10.99", "www.google.com").action == "pass"  # no session


def test_loggable_path_drops_query_and_fragment():
    assert loggable_path("/search?q=answer+to+q3") == "/search"
    assert loggable_path("/a/b#x?y") == "/a/b"
    assert loggable_path("?q=x") == "/" and loggable_path("") == "/"
    assert loggable_path("/" + "a" * 600) == "/" + "a" * 511
    assert loggable_path("/p?q=1", 2) == "/p"


def test_google_rewrite():
    q = google_search_rewrite("www.google.com", "/search", [("q", "binary search in c")])
    assert q == [("q", "binary search in c"), ("udm", "14")]
    assert google_search_rewrite("www.google.co.uk", "/search", [("q", "x")])[-1] == ("udm", "14")
    assert google_search_rewrite("www.google.com", "/search", [("q", "x"), ("udm", "14")]) is None
    assert google_search_rewrite("www.google.com", "/search", [("q", "x"), ("udm", "50")])[-1] == ("udm", "14")
    assert google_search_rewrite("www.google.com", "/search", [("q", "x"), ("tbm", "isch")]) is None
    assert google_search_rewrite("www.google.com", "/maps", [("q", "x")]) is None
    assert google_search_rewrite("evilgoogle.com", "/search", [("q", "x")]) is None


def test_css_injection():
    html = "<html><head><title>x</title></head><body></body></html>"
    out = inject_css(html, ["#ai", "div[data-x]"])
    assert '<style id="xephyguard">#ai,div[data-x]{display:none!important}</style></head>' in out
    assert inject_css(html, ["</style><script>"]) is None


def test_ai_observation_matching_and_dedup(state_file, tmp_path):
    from xg_netpolicy import generate
    from xg_netpolicy.proxy_logic import EventShipper, PolicyCache

    generate.generate(state_file, tmp_path / "net")
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    assert c.match_ai_domain("api.openai.com") == ("openai.com", "ai")
    assert c.match_ai_domain("api.individual.githubcopilot.com") == ("githubcopilot.com", "ide")
    assert c.match_ai_domain("github.com") is None
    assert c.match_ai_path("duckduckgo.com", "/aichat?q=1") == ("duckduckgo.com/aichat", "ai")
    assert c.match_ai_path("duckduckgo.com", "/") is None

    shipper = EventShipper(c, fallback=str(tmp_path / "ev.jsonl"))
    try:
        assert shipper.should_emit_observed("::ffff:192.168.10.30", "githubcopilot.com", window_s=30.0) is True
        assert shipper.should_emit_observed("192.168.10.30", "githubcopilot.com", window_s=30.0) is False
        assert shipper.should_emit_observed("192.168.10.31", "githubcopilot.com", window_s=30.0) is True
        shipper.emit(client_ip="::ffff:192.168.10.30", host="api.githubcopilot.com", layer="sni", action="observed")
        ev = shipper.q.get(timeout=1.0)
        assert ev["client_ip"] == "192.168.10.30"
    finally:
        shipper.stop()


def test_default_paths_come_from_env(state_file, tmp_path, monkeypatch):
    monkeypatch.delenv("XG_NET_STATE", raising=False)
    assert generate.default_state_path().as_posix() == "/var/lib/xephyguard/net/state.json"
    monkeypatch.setenv("XG_NET_STATE", "  ")
    assert generate.default_state_path().as_posix() == "/var/lib/xephyguard/net/state.json"

    state = tmp_path / "data dir" / "net" / "state.json"
    state.parent.mkdir(parents=True)
    state.write_text(state_file.read_text())
    monkeypatch.setenv("XG_NET_STATE", str(state))
    assert generate.main([]) == 0
    assert (state.parent / "proxy.json").exists()

    # explicit arguments still win over the environment
    assert generate.main(["--state", str(state_file), "--out", str(tmp_path / "explicit")]) == 0
    assert (tmp_path / "explicit" / "proxy.json").exists()


@pytest.mark.parametrize("mode", ["proxy_only", "gateway", None])
def test_native_never_calls_nft_or_unbound(state_dict, tmp_path, monkeypatch, mode):
    def forbidden(*args, **kwargs):
        raise AssertionError(f"native mode ran a command: {args}")

    monkeypatch.setattr(generate.subprocess, "run", forbidden)
    if mode:
        state_dict["network_mode"] = mode
    state = tmp_path / "state.json"
    state.write_text(json.dumps(state_dict))
    assert generate.main(["--state", str(state), "--apply", "--native"]) == 0
    assert (tmp_path / "proxy.json").exists()


@pytest.mark.parametrize("addrs,port", [
    (["127.0.0.1"], 8953), (["127.0.0.1"], 443), (["::1"], 443), (["::ffff:127.0.0.1"], 80),
    (["0.0.0.0"], 80), (["0.1.2.3"], 443), (["::"], 443), (["169.254.169.254"], 80), (["fe80::1"], 443),
    (["224.0.0.1"], 80), (["192.168.10.2"], 443), (["93.184.216.34", "127.0.0.1"], 443), ([], 443),
    (["93.184.216.34"], 22), (["93.184.216.34"], 8080), (["93.184.216.34"], 8443),
])
def test_upstream_refusal_blocks_local_and_odd_ports(addrs, port):
    import ipaddress
    assert upstream_refusal(addrs, port, {ipaddress.ip_address("192.168.10.2")}) is not None


@pytest.mark.parametrize("addrs,port", [
    (["93.184.216.34"], 443), (["93.184.216.34"], 80), (["2606:2800:220:1::248"], 443), (["10.1.2.3"], 443),
])
def test_upstream_refusal_allows_web_destinations(addrs, port):
    import ipaddress
    assert upstream_refusal(addrs, port, {ipaddress.ip_address("192.168.10.2")}) is None


def test_policy_cache_refuses_ccc_ip_and_own_interfaces(state_file, tmp_path):
    generate.generate(state_file, tmp_path / "net")
    pc = PolicyCache(tmp_path / "net" / "proxy.json")
    assert pc.upstream_refusal(["192.168.10.2"], 443) is not None     # ccc_ip from the policy
    for ip in local_addresses():
        assert pc.upstream_refusal([str(ip)], 443) is not None
    assert pc.upstream_refusal(["93.184.216.34"], 443) is None


def test_refused_destination():
    own = ("192.168.10.2",)
    for host, port in [("127.0.0.1", 443), ("127.8.9.1", 80), ("LOCALHOST.", 443), ("a.localhost", 80),
                       ("[::1]", 443), ("::ffff:127.0.0.1", 443), ("169.254.169.254", 80), ("fe80::1%eth0", 443),
                       ("0.0.0.0", 443), ("224.0.0.1", 80), ("192.168.10.2", 443), ("8.8.8.8", 8953),
                       ("example.org", 22)]:
        assert refused_destination(host, port, own), (host, port)
    for host, port in [("93.184.215.14", 443), ("example.org", 80), ("2606:2800:21f:cb07::1", 443),
                       ("192.168.10.30", 443)]:
        assert refused_destination(host, port, own) is None, (host, port)


@pytest.mark.parametrize("rel", ["proxy/dns/unbound.conf", "misc/ccc-deploy/docker/unbound-local.conf"])
def test_unbound_control_is_unix_socket_only(rel):
    import pathlib

    conf = (pathlib.Path(__file__).resolve().parents[2] / rel).read_text()
    rc = conf.split("remote-control:", 1)[1]
    ifaces = [ln.split(":", 1)[1].strip() for ln in rc.splitlines() if ln.strip().startswith("control-interface:")]
    assert ifaces == ["/run/xephyguard-unbound/unbound.ctl"]
    assert "control-port" not in rc


@pytest.mark.parametrize("rel", ["proxy/dns/unbound.conf", "misc/ccc-deploy/docker/unbound-local.conf"])
def test_unbound_interfaces_come_from_the_ccc_ip_template(rel):
    # netpolicy-run renders XG_CCC_IP + 127.0.0.1 into the placeholder; no template binds every address (I-CCC-4).
    import pathlib

    conf = (pathlib.Path(__file__).resolve().parents[2] / rel).read_text()
    server = conf.split("remote-control:", 1)[0]
    assert "__INTERFACE_LINES__" in server
    assert [ln for ln in server.splitlines() if ln.strip().startswith("interface:")] == []


def test_proxy_entrypoint_binds_the_ccc_ip_with_block_global():
    import pathlib

    sh = (pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy/docker/proxy-entrypoint.sh").read_text()
    assert "@0.0.0.0:" not in sh
    assert "--set block_global=true" in sh and "block_global=false" not in sh
    assert "--mode regular@${LISTEN}:8080 --mode transparent@${LISTEN}:8085" in sh   # proxy_only only (DECISIONS #42)
    assert sh.count("@${LISTEN}:80") == 2


def test_proxy_only_input_drops_proxy_and_dns_outside_the_lab():
    import pathlib

    nft = (pathlib.Path(__file__).resolve().parents[2] / "proxy/nftables/xephyguard-proxy-only.nft").read_text()
    assert "table inet xephyguard_input {" in nft   # not "inet xephyguard": xg_netpolicy owns that table
    assert _nft_chain(nft, "input") == [
        "type filter hook input priority filter; policy accept;",
        'iif "lo" accept',
        "ip saddr @LAB_SUBNET@ accept",
        "tcp dport { 53, 8080, 8085 } counter drop",
        "udp dport 53 counter drop",
    ]


def _nft_chain(text, name):
    body = text.split(f"chain {name} {{", 1)[1].split("\n    }", 1)[0]
    return [ln.strip() for ln in body.splitlines() if ln.strip() and not ln.strip().startswith("#")]


class _Res:
    def __init__(self, code=0, stdout="", stderr=""):
        self.returncode, self.stdout, self.stderr = code, stdout, stderr


def _live_json(sets):
    """nft -j list table output: one set object per name, like nftables 1.0."""
    objs = [{"metainfo": {"version": "1.0.6", "json_schema_version": 1}},
            {"table": {"family": "inet", "name": "xephyguard", "handle": 7}}]
    for name, elem in sets.items():
        typ = "inet_service" if name.startswith("vpn_") else "ipv4_addr"
        st = {"family": "inet", "name": name, "table": "xephyguard", "type": typ, "handle": 1}
        if elem:
            st["elem"] = elem
        objs.append({"set": st})
    return json.dumps({"nftables": objs})


def _in_sync_sets():
    return {"test_clients": ["192.168.10.21"], "block_ai_clients": ["192.168.10.30"],
            "isolated_clients": ["192.168.10.40"], "exempt_clients": [{"elem": {"val": "192.168.10.22"}}],
            "resolver_ips": [{"range": ["1.1.1.1", "1.1.1.1"]}, {"prefix": {"addr": "8.8.8.8", "len": 32}}],
            "resolver_ips6": ["2001:4860:4860::8888"],
            "vpn_tcp_ports": [1723, 22, 1194], "vpn_udp_ports": [51820, 1194, {"range": [500, 500]}, 4500, 1701]}


class _Stop(Exception):
    pass


def _run_watch(state_file, out, monkeypatch, on_sleep, extra=()):
    """Run the watcher until on_sleep(n) returns False (n = 1-based sleep count)."""
    sleeps = []

    def fake_sleep(_):
        sleeps.append(1)
        if not on_sleep(len(sleeps)):
            raise _Stop

    monkeypatch.setattr(generate.time, "sleep", fake_sleep)
    with pytest.raises(_Stop):
        generate.main(["--state", str(state_file), "--out", str(out), "--watch", "--apply", *extra])
    return len(sleeps)


@pytest.mark.parametrize("bad", [
    {"groups": None},                       # AttributeError in from_dict
    {"groups": {"test": "192.168.10.21"}},  # a group that is not a list (one bad IP is only skipped)
    "not json",
    [1, 2],                                 # not an object
])
def test_watch_survives_invalid_documents(state_file, state_dict, tmp_path, monkeypatch, caplog, bad):
    calls = []
    monkeypatch.setattr(generate, "apply", lambda changed: calls.append(state_version()))
    out = tmp_path / "net"

    def state_version():
        return json.loads((out / "proxy.json").read_text())["version"]

    def on_sleep(n):
        if n == 1:  # the CCC writes a broken document
            doc = bad if isinstance(bad, (str, list)) else dict(state_dict, **bad)
            state_file.write_text(doc if isinstance(doc, str) else json.dumps(doc))
        elif n == 3:  # then a good one
            state_file.write_text(json.dumps(dict(state_dict, version=9)))
        return n < 5

    with caplog.at_level("ERROR", logger="xg-netpolicy"):
        _run_watch(state_file, out, monkeypatch, on_sleep)
    assert calls == [5, 9]  # previous config kept while broken, new one applied afterwards
    # the broken document is reported once, not re-parsed every second
    assert caplog.text.count("invalid state document (failure 1, 1 in a row)") == 1
    assert "failure 2" not in caplog.text


def test_watch_survives_oserror_and_retries_everything(state_file, tmp_path, monkeypatch, caplog):
    calls = []
    real_write = generate._write

    def flaky_write(path, text):
        if len(calls) == 0 and path.name == "proxy.json" and not getattr(flaky_write, "failed", 0) >= 2:
            flaky_write.failed = getattr(flaky_write, "failed", 0) + 1
            raise PermissionError(13, "Permission denied", str(path))
        return real_write(path, text)

    monkeypatch.setattr(generate, "_write", flaky_write)
    monkeypatch.setattr(generate, "apply", lambda changed: calls.append(dict(changed)))
    with caplog.at_level("INFO", logger="xg-netpolicy"):
        _run_watch(state_file, tmp_path / "net", monkeypatch, lambda n: n < 4)
    # unbound-xephyguard.conf was written before the failure; the retry must still apply it
    assert calls == [{"unbound": True, "proxy": True}]
    assert "watch iteration failed (failure 1, 1 in a row)" in caplog.text
    assert "failure 2, 2 in a row" in caplog.text
    assert "recovered after 2 failed iteration(s)" in caplog.text


def test_one_shot_exit_code_reports_failure(state_file, tmp_path):
    out = tmp_path / "net"
    assert generate.main(["--state", str(state_file), "--out", str(out)]) == 0
    state_file.write_text('{"groups": null}')
    assert generate.main(["--state", str(state_file), "--out", str(out)]) == 1


# -- Step 13 (I-PROXY-13): events_token never in proxy.json, the proxy reads env XG_INTERNAL_TOKEN --

def test_proxy_json_has_no_events_token(state_dict, tmp_path):
    st = State.from_dict({**state_dict, "events_url": "http://127.0.0.1:8000/api/internal/net-events",
                          "events_token": "secret-internal-token"})
    generate.generate_state(st, tmp_path / "net")
    text = (tmp_path / "net" / "proxy.json").read_text()
    assert "secret-internal-token" not in text and "events_token" not in text
    assert json.loads(text)["events_url"].endswith("/net-events")


def _ship_and_capture(tmp_path, monkeypatch, doc_token, env_token):
    from xg_netpolicy import proxy_logic
    from xg_netpolicy.proxy_logic import EventShipper

    p = tmp_path / "proxy.json"
    doc = {"events_url": "http://127.0.0.1:8000/api/internal/net-events"}
    if doc_token is not None:
        doc["events_token"] = doc_token
    p.write_text(json.dumps(doc))
    if env_token is None:
        monkeypatch.delenv("XG_INTERNAL_TOKEN", raising=False)
    else:
        monkeypatch.setenv("XG_INTERNAL_TOKEN", env_token)
    sent = []

    class Resp:
        status = 200

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

    def fake_urlopen(req, timeout=None):
        sent.append(req.get_header("Authorization"))
        return Resp()

    monkeypatch.setattr(proxy_logic.urllib.request, "urlopen", fake_urlopen)
    shipper = EventShipper(PolicyCache(p), fallback=str(tmp_path / "ev.jsonl"))
    shipper.stop()  # no background thread racing the direct call below
    shipper._ship([{"action": "blocked", "host": "openai.com"}])
    return sent


def test_shipper_uses_env_token(tmp_path, monkeypatch):
    assert _ship_and_capture(tmp_path, monkeypatch, None, "env-token-1234") == ["Bearer env-token-1234"]
    # env wins over a token left in an older proxy.json
    assert _ship_and_capture(tmp_path, monkeypatch, "file-token", "env-token-1234") == ["Bearer env-token-1234"]


def test_shipper_falls_back_to_old_proxy_json_token(tmp_path, monkeypatch, caplog):
    with caplog.at_level("WARNING", logger="xg-proxy"):
        assert _ship_and_capture(tmp_path, monkeypatch, "file-token", None) == ["Bearer file-token"]
    assert any("XG_INTERNAL_TOKEN is not set" in r.message for r in caplog.records)
    assert _ship_and_capture(tmp_path, monkeypatch, None, "  ") == ["Bearer "]


def test_compose_passes_internal_token_to_proxy():
    """Every compose file gives the proxy XG_INTERNAL_TOKEN (server S-60: state.json no longer carries
    events_token): production by `environment`, local through the same env_file the Laravel app reads."""
    import re

    deploy = pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy"
    files = sorted(deploy.glob("docker-compose*.yml"))
    assert {f.name for f in files} >= {"docker-compose.yml", "docker-compose.local.yml"}
    for f in files:
        compose = f.read_text()
        proxy = re.search(r"\n  proxy:.*?(?=\n  \w|\nvolumes:|\Z)", compose, re.S).group(0)
        app = re.search(r"\nx-app: &app\n(?:  .*\n)*?  env_file: (\S+)", compose)
        explicit = "XG_INTERNAL_TOKEN: ${XG_INTERNAL_TOKEN}" in proxy
        shared = app is not None and f"env_file: {app.group(1)}" in proxy
        assert explicit or shared, f.name


def test_compose_gives_secrets_only_to_the_services_that_use_them():
    """ccc-deploy Step 11 (I-CCC-13): only the Laravel app containers read the whole .env file, and they get
    DB_ROOT_PASSWORD blanked; every other service lists its variables, none sees APP_KEY or the root password."""
    yaml = pytest.importorskip("yaml")
    deploy = pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy"
    app_services = {"migrate", "web", "reverb", "worker", "scheduler"}
    for f in sorted(deploy.glob("docker-compose*.yml")):
        services = yaml.safe_load(f.read_text())["services"]
        for name, svc in services.items():
            env = svc.get("environment") or {}
            if name in app_services:
                assert svc.get("env_file"), (f.name, name)
                assert env.get("DB_ROOT_PASSWORD") == "", (f.name, name)
                continue
            assert "env_file" not in svc, (f.name, name)
            assert "APP_KEY" not in env, (f.name, name)
            if name != "mysql":
                assert not any("DB_ROOT_PASSWORD" in str(v) for v in env.values()), (f.name, name)
        assert set(services["discovery"]["environment"]) == {"XG_CCC_IP", "XG_LAB_NAME", "XG_LAB_SUBNET",
                                                             "XG_LAN_IF"}, f.name


def test_compose_proxy_dns_has_no_public_fallback_by_default():
    """ccc-deploy Step 16 (I-CCC-28): the proxy resolves through Unbound only unless XG_DNS_FALLBACK is set."""
    yaml = pytest.importorskip("yaml")
    deploy = pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy"
    for f in sorted(deploy.glob("docker-compose*.yml")):
        dns = yaml.safe_load(f.read_text())["services"]["proxy"]["dns"]
        assert dns == ["127.0.0.1", "${XG_DNS_FALLBACK:-127.0.0.1}"], f.name


def test_compose_hardens_proxy_discovery_and_gateway():
    """ccc-deploy Step 18 (I-CCC-30): no capabilities beyond what each needs, no privilege gain; the two
    services that run as nobody also get a read-only root filesystem."""
    yaml = pytest.importorskip("yaml")
    deploy = pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy"
    for f in sorted(deploy.glob("docker-compose*.yml")):
        services = yaml.safe_load(f.read_text())["services"]
        for name in ("proxy", "discovery", "screen-gateway"):
            svc = services[name]
            assert svc["cap_drop"] == ["ALL"], (f.name, name)
            assert "no-new-privileges:true" in svc["security_opt"], (f.name, name)
        assert services["proxy"]["cap_add"] == ["CHOWN", "DAC_OVERRIDE", "FOWNER", "SETUID", "SETGID"], f.name
        for name in ("discovery", "screen-gateway"):
            assert services[name]["read_only"] is True and "cap_add" not in services[name], (f.name, name)


def test_compose_runs_migrations_once_before_every_app_role():
    """ccc-deploy Step 21 (I-CCC-24): a one-shot migrate service; web, reverb, worker and scheduler wait for it."""
    yaml = pytest.importorskip("yaml")
    deploy = pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy"
    for f in sorted(deploy.glob("docker-compose*.yml")):
        services = yaml.safe_load(f.read_text())["services"]
        migrate = services["migrate"]
        assert migrate["command"] == ["artisan", "migrate", "--force"] and migrate["restart"] == "no", f.name
        assert set(migrate["depends_on"]) == {"mysql"}, f.name
        for name in ("web", "reverb", "worker", "scheduler"):
            dep = services[name]["depends_on"]["migrate"]
            assert dep == {"condition": "service_completed_successfully"}, (f.name, name)
    entry = (deploy / "docker/entrypoint.sh").read_text()
    assert "artisan migrate" not in entry


def test_compose_binds_analysis_to_loopback():
    """ccc-deploy Step 19 (I-CCC-18): analysis runs with host networking, so the bind must be loopback."""
    yaml = pytest.importorskip("yaml")
    deploy = pathlib.Path(__file__).resolve().parents[2] / "misc/ccc-deploy"
    for f in sorted(deploy.glob("docker-compose*.yml")):
        assert yaml.safe_load(f.read_text())["services"]["analysis"]["environment"]["XG_ANALYSIS_BIND"] == "127.0.0.1", f.name


# -- Step 17 (I-PROXY-29): network_mode comes from the parsed State, the document is read once per digest --


# -- Step 18 (I-PROXY-18): block_ai PCs may not reach VPN/tunnel ports; ports from data/ YAML --


# -- Step 20 (I-PROXY-15): reload never replaces the last good policy; no policy yet = fail closed --

def _rewrite(path, text, mtime):
    import os

    path.write_text(text)
    os.utime(path, (mtime, mtime))


@pytest.mark.parametrize("bad", ["[]", "{not json", '"policy"', '{"groups": null}', '{"categories": {"ai": 5}}',
                                 '{"path_rules": {"ai": 7}}', '{"inspect_hosts": 3}', '{"google": []}',
                                 '{"categories": ["ai"]}', '{"lab_subnet": 12}', '{"ccc_ip": 3232238082}',
                                 '{"version": "5"}', '{"always_block": [1]}'])
def test_policy_reload_keeps_last_good_on_any_error(state_file, tmp_path, caplog, bad):
    out = tmp_path / "net"
    generate.generate(state_file, out)
    pj = out / "proxy.json"
    _rewrite(pj, pj.read_text(), 1_000_000)
    c = PolicyCache(pj)
    assert c.loaded and c.state.version == 5
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"
    caplog.clear()
    _rewrite(pj, bad, 1_000_100)
    c.reload(force=True)
    c.reload(force=True)
    assert c.loaded and c.state.version == 5  # previous policy kept, still enforced
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"
    assert c.decide_tls("192.168.10.21", "example.com").action == "pass"
    assert c.decide_http("192.168.10.21", "huggingface.co", "/chat").action == "block"
    errors = [r for r in caplog.records if "invalid, keeping v5" in r.getMessage()]
    assert len(errors) == 1  # the same broken document is logged (and parsed) once


def test_policy_fails_closed_until_a_valid_policy_loads(state_file, tmp_path):
    out = tmp_path / "net"
    pj = out / "proxy.json"
    c = PolicyCache(pj, interval=0)  # not written yet
    assert not c.loaded
    for ip in ("192.168.10.21", "192.168.10.22", "192.168.10.99", None):
        d = c.decide_tls(ip, "example.com")
        assert (d.action, d.category) == ("block", "no_policy"), ip
        assert c.decide_http(ip, "example.com", "/").action == "block"
    out.mkdir()
    _rewrite(pj, '{"groups": []}', 1_000_000)  # invalid first document: still closed
    assert c.decide_tls("192.168.10.99", "example.com").action == "block" and not c.loaded
    generate.generate(state_file, out)
    _rewrite(pj, pj.read_text(), 1_000_100)
    assert c.decide_tls("192.168.10.99", "example.com").action == "pass" and c.loaded
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"


def test_policy_reload_retries_unreadable_file(state_file, tmp_path, monkeypatch, caplog):
    out = tmp_path / "net"
    generate.generate(state_file, out)
    pj = out / "proxy.json"
    c = PolicyCache(pj)
    doc = json.loads(pj.read_text())
    _rewrite(pj, json.dumps(dict(doc, version=6)), 1_000_100)
    real = pathlib.Path.read_text

    def flaky(self, *a, **kw):
        raise PermissionError("replaced mid-read")

    monkeypatch.setattr(pathlib.Path, "read_text", flaky)
    c.reload(force=True)
    assert c.state.version == 5 and "unreadable, keeping previous" in caplog.text
    monkeypatch.setattr(pathlib.Path, "read_text", real)
    c.reload()  # same mtime, not marked as failed: read again at the next check
    c._checked = 0.0
    c.reload()
    assert c.state.version == 6


# -- Step 21 (I-PROXY-11): client-controlled host/path cleaned and cut before queueing --

def test_event_text_drops_non_printable_and_truncates():
    from xg_netpolicy.proxy_logic import event_text

    assert event_text("chatgpt.com", 255) == "chatgpt.com"
    assert event_text("a\x00b\r\nc\td\x7fe\x1b[31m", 255) == "abcde[31m"
    assert event_text("bad\udc80host​.com", 255) == "badhost.com"  # surrogateescape byte, zero-width space
    assert event_text("x" * 1000, 255) == "x" * 255
    assert event_text("\x00" * 300 + "ok", 255) == "ok"  # cleaned first, then cut
    assert event_text("ünïcode.example", 255) == "ünïcode.example"
    assert event_text(None, 255) is None and event_text(5, 255) == 5


def test_shipper_cleans_host_and_path_before_queueing(state_file, tmp_path):
    from xg_netpolicy.proxy_logic import EventShipper

    generate.generate(state_file, tmp_path / "net")
    shipper = EventShipper(PolicyCache(tmp_path / "net" / "proxy.json"), fallback=str(tmp_path / "ev.jsonl"))
    shipper.stop()  # no worker taking events from the queue
    shipper.emit(client_ip="192.168.10.21", host="h" * 300 + "\x00\n", path="/p\x00a\udc80th" + "y" * 600,
                 layer="http", action="blocked")
    shipper.emit(client_ip="192.168.10.21", host=None, layer="sni", action="blocked")
    ev = shipper.q.get_nowait()
    assert ev["host"] == "h" * 255 and ev["path"] == ("/path" + "y" * 600)[:512]
    json.dumps({"events": [ev]}).encode("utf-8")  # encodable: no lone surrogates left
    ev = shipper.q.get_nowait()
    assert ev["host"] is None and "path" not in ev  # absent or non-string fields stay as they are


def test_event_limits_match_net_events_controller():
    """The cut follows the server's validation (host max 255, path max 512), so the batch is accepted."""
    import re

    from xg_netpolicy.proxy_logic import EVENT_HOST_MAX, EVENT_PATH_MAX

    ctrl = (pathlib.Path(__file__).resolve().parents[2] / "server/app/Http/Controllers/Internal/NetEventsController.php").read_text(encoding="utf-8")
    assert int(re.search(r"'events\.\*\.host' => '[^']*max:(\d+)'", ctrl)[1]) == EVENT_HOST_MAX
    assert int(re.search(r"'events\.\*\.path' => '[^']*max:(\d+)'", ctrl)[1]) == EVENT_PATH_MAX


# -- Step 22 (I-PROXY-19): every state field type-checked; generated Unbound config checked before reload --

@pytest.mark.parametrize("bad", [
    {"version": "5"}, {"version": True}, {"version": None}, {"proxy_port": "8080"}, {"agent_port": 8443.0},
    {"ccc_ip": None}, {"lab_subnet": ["192.168.10.0/24"]},
    {"events_url": 5}, {"events_token": ["t"]},
    {"always_block": "doh"}, {"always_block": [None]}, {"inspect_hosts": {"google.com": 1}},
    {"categories": ["ai"]}, {"categories": {"ai": "openai.com"}}, {"categories": {"ai": [5]}},
    {"path_rules": {"ai": None}}, {"group_categories": {"test": "ai"}}, {"group_categories": None},
    {"log_urls": True}, {"log_urls": []}, {"google": "on"}, {"groups": []},
])
def test_state_type_checks_every_field(state_dict, bad):
    with pytest.raises(ValueError, match=next(iter(bad))):
        State.from_dict(dict(state_dict, **bad))


def test_state_renders_canonical_addresses_and_reads_php_empty_arrays(state_dict, caplog):
    doc = dict(state_dict, lab_subnet="192.168.10.7/24", ccc_ip="192.168.10.2",
               categories=[], path_rules=[], group_categories=[], events_token=None)
    s = State.from_dict(doc)
    assert s.lab_subnet == "192.168.10.0/24" and s.ccc_ip == "192.168.10.2"
    assert (s.categories, s.path_rules, s.group_categories, s.events_token) == ({}, {}, {}, "")
    assert not s.skipped
    assert "access-control: 192.168.10.0/24 allow" in generate.unbound_conf(s)


def test_proxy_loads_policy_with_php_empty_path_rules(state_file, tmp_path):
    out = tmp_path / "net"
    generate.generate(state_file, out)
    pj = out / "proxy.json"
    pj.write_text(json.dumps(dict(json.loads(pj.read_text()), path_rules=[])))
    c = PolicyCache(pj)
    assert c.loaded and c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"


class _Res:
    def __init__(self, code=0, stdout="", stderr=""):
        self.returncode, self.stdout, self.stderr = code, stdout, stderr


def test_unbound_config_is_checked_before_it_replaces_the_old_one(state_file, state_dict, tmp_path, monkeypatch,
                                                                  caplog):
    out = tmp_path / "net"
    calls = []
    verdict = {"code": 0}

    def fake_run(cmd, capture_output=True, text=True):
        calls.append(cmd)
        if cmd[0].endswith("unbound-checkconf"):
            main = pathlib.Path(cmd[1])
            assert main.name == "unbound-xephyguard.conf.check.main"
            assert f'include: "{(out / "unbound-xephyguard.conf.check").as_posix()}"' in main.read_text()
            assert (out / "unbound-xephyguard.conf.check").exists()
            return _Res(verdict["code"], "", "syntax error line 3")
        return _Res(0)

    monkeypatch.setattr(generate.shutil, "which", lambda name: "/usr/sbin/" + name)
    monkeypatch.setattr(generate.subprocess, "run", fake_run)
    assert generate.generate(state_file, out)["unbound"] is True
    good = (out / "unbound-xephyguard.conf").read_text()
    assert calls == [["/usr/sbin/unbound-checkconf", str(out / "unbound-xephyguard.conf.check.main")]]
    assert sorted(f.name for f in out.iterdir()) == ["proxy.json", "unbound-xephyguard.conf"]

    # a rejected config keeps the old file, is not reloaded, and proxy.json still updates
    verdict["code"] = 1
    state_file.write_text(json.dumps(dict(state_dict, version=6)))
    with caplog.at_level("ERROR", logger="xg-netpolicy"):
        changed = generate.generate(state_file, out)
    assert changed == {"unbound": False, "proxy": True}
    assert (out / "unbound-xephyguard.conf").read_text() == good
    assert sorted(f.name for f in out.iterdir()) == ["proxy.json", "unbound-xephyguard.conf"]
    assert "unbound-checkconf rejected the generated config, keeping the previous one: syntax error line 3" in caplog.text
    calls.clear()
    generate.apply(changed)
    assert not any("unbound-control" in c[0] for c in calls)

    # accepted again: replaced and reloaded
    verdict["code"] = 0
    assert generate.generate(state_file, out)["unbound"] is True
    assert "state version 6" in (out / "unbound-xephyguard.conf").read_text()


def test_unbound_check_skipped_with_one_warning_without_binary(state_file, state_dict, tmp_path, monkeypatch, caplog):
    monkeypatch.setattr(generate.shutil, "which", lambda name: None)
    monkeypatch.setattr(generate, "_checkconf_missing_warned", False)
    out = tmp_path / "net"
    with caplog.at_level("WARNING", logger="xg-netpolicy"):
        assert generate.generate(state_file, out)["unbound"] is True
        state_file.write_text(json.dumps(dict(state_dict, version=6)))
        assert generate.generate(state_file, out)["unbound"] is True
    assert caplog.text.count("unbound-checkconf not installed") == 1
    assert not (out / "unbound-xephyguard.conf.check").exists()


# -- Step 23 (I-PROXY-14): doh_ips collapsed; a failed nft -f is a health flag, not only a log line --


# -- Step 24 (I-PROXY-28): groups are disjoint; exempt wins, then isolated, test, block_ai --

def test_state_makes_groups_disjoint_exempt_wins(state_dict, caplog):
    state_dict["groups"] = {"test": ["192.168.10.21", "192.168.10.22", "192.168.10.41", "192.168.10.21"],
                            "block_ai": ["192.168.10.30", "192.168.10.31", "192.168.10.21"],
                            "isolated": ["192.168.10.40", "192.168.10.41", "192.168.10.42"],
                            "exempt": ["192.168.10.22", "192.168.10.31", "192.168.10.42"]}
    with caplog.at_level("WARNING", logger="xg-netpolicy.state"):
        s = State.from_dict(state_dict)
    assert s.groups == {"test": ["192.168.10.21"], "block_ai": ["192.168.10.30"],
                        "isolated": ["192.168.10.40", "192.168.10.41"],
                        "exempt": ["192.168.10.22", "192.168.10.31", "192.168.10.42"]}
    assert sorted(s.skipped) == sorted([
        "groups.isolated: '192.168.10.42' (also in exempt, exempt wins)",
        "groups.test: '192.168.10.22' (also in exempt, exempt wins)",
        "groups.test: '192.168.10.41' (also in isolated, isolated wins)",
        "groups.block_ai: '192.168.10.31' (also in exempt, exempt wins)",
        "groups.block_ai: '192.168.10.21' (also in test, test wins)"])  # the repeated .21 is only de-duplicated
    assert caplog.text.count("keeping it only in") == 5
    for ip, g in (("192.168.10.22", "exempt"), ("192.168.10.31", "exempt"), ("192.168.10.41", "isolated"),
                  ("192.168.10.21", "test")):
        assert s.group_of(ip) == g


def test_dns_and_proxy_agree_on_an_ip_in_two_groups(state_dict, tmp_path):
    # exempt + test used to get the test DNS view while the proxy let it pass
    state_dict["groups"] = {"test": ["192.168.10.21", "192.168.10.22"], "block_ai": ["192.168.10.30", "192.168.10.31"],
                            "isolated": [], "exempt": ["192.168.10.22", "192.168.10.31"]}
    out = tmp_path / "net"
    generate.generate_state(State.from_dict(state_dict), out)
    unbound = (out / "unbound-xephyguard.conf").read_text()
    assert "192.168.10.22/32" not in unbound and "192.168.10.31/32" not in unbound
    assert "access-control-view: 192.168.10.21/32 xg_test" in unbound
    c = PolicyCache(out / "proxy.json")
    assert json.loads((out / "proxy.json").read_text())["groups"]["test"] == ["192.168.10.21"]
    for ip in ("192.168.10.22", "192.168.10.31"):
        assert c.decide_tls(ip, "chatgpt.com").action == "pass"
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"


def test_session_clients_validated_and_copied_to_proxy_json(state_dict, tmp_path):
    """I-PROXY-10: optional session_clients list; bad PCs dropped like a group entry, a non-list
    rejects the document, None falls back to test/block_ai/exempt, and proxy.json carries it."""
    s = State.from_dict(state_dict)
    assert s.session_clients is None
    assert s.in_session("::ffff:192.168.10.30") and s.in_session("192.168.10.22") and s.in_session("192.168.10.21")
    assert not s.in_session("192.168.10.99") and not s.in_session("192.168.10.40") and not s.in_session(None)
    s = State.from_dict({**state_dict, "session_clients": ["192.168.10.99", 7, "10.0.0.1"]})
    assert s.session_clients == ["192.168.10.99"]
    assert any(x.startswith("session_clients: 7") for x in s.skipped)
    assert s.in_session("192.168.10.99") and not s.in_session("192.168.10.30")
    with pytest.raises(ValueError, match="session_clients"):
        State.from_dict({**state_dict, "session_clients": "192.168.10.99"})
    p = tmp_path / "state.json"
    p.write_text(json.dumps({**state_dict, "session_clients": ["192.168.10.99"]}))
    generate.generate(p, tmp_path / "net")
    assert json.loads((tmp_path / "net" / "proxy.json").read_text())["session_clients"] == ["192.168.10.99"]


def test_server_shaped_document_with_session_clients(tmp_path):
    """I-PROXY-10 CROSS (server S-58): a document as NetworkPolicyWriter::build writes it, Practice with
    AI allowed. The session PCs block nothing, so every group but isolated is empty ([] from PHP), and
    only session_clients says they are in a session; isolated and non-session PCs are not observed."""
    doc = {
        "version": 12, "generated_at": "2026-11-25T10:00:00+00:00", "network_mode": "gateway",
        "ccc_ip": "192.168.10.2", "lab_subnet": "192.168.10.0/24", "lan_if": "enp2s0", "wan_if": "enp1s0",
        "proxy_port": 3128, "agent_port": 8443,
        "groups": {"test": [], "block_ai": [], "isolated": ["192.168.10.23"], "exempt": []},
        "categories": {"ai": ["chatgpt.com"], "doh": ["dns.google"]},
        "path_rules": [],                                  # PHP json_encode of an empty array
        "group_categories": {"test": [], "block_ai": []},
        "always_block": ["doh"], "doh_ips": [],
        "google": {"force_udm14": False, "udm14_clients": [], "hide_selectors": ["g-ai-overview"],
                   "search_hosts": [r"^(?:www\.|encrypted\.)?google\.[a-z]{2,6}(?:\.[a-z]{2})?$"],
                   "ai_paths": ["/async/folwr"], "css_hosts": ["bing.com"]},
        "inspect_hosts": ["www.google.com"],
        "session_clients": ["192.168.10.21", "192.168.10.22"],
        "log_urls": {"enabled": True},
        "events_url": "http://127.0.0.1:8080/api/internal/net-events",   # no events_token since server S-60
    }
    p = tmp_path / "state.json"
    p.write_text(json.dumps(doc))
    generate.generate(p, tmp_path / "net")
    assert json.loads((tmp_path / "net" / "proxy.json").read_text())["session_clients"] == ["192.168.10.21", "192.168.10.22"]
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    assert c.state.group_of("192.168.10.21") is None                  # in no group ...
    assert c.records_observed("192.168.10.21") and c.records_observed("::ffff:192.168.10.22")   # ... but in the session
    assert not c.records_observed("192.168.10.23")                    # isolated
    assert not c.records_observed("192.168.10.99")                    # not in the session
    assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "pass"   # AI allowed in this profile
    without = {k: v for k, v in doc.items() if k != "session_clients"}       # an older CCC: group fallback
    assert not State.from_dict(without).in_session("192.168.10.21")


def test_server_shaped_document_without_events_token(tmp_path, monkeypatch):
    """I-PROXY-13 CROSS (server S-60): state.json has no events_token; it parses, proxy.json holds no
    token and the shipper sends the env token."""
    doc = {"version": 14, "ccc_ip": "192.168.10.2", "lab_subnet": "192.168.10.0/24", "lan_if": "enp2s0",
           "wan_if": "enp1s0", "groups": {"test": [], "block_ai": [], "isolated": [], "exempt": []},
           "categories": {}, "path_rules": [], "group_categories": {"test": [], "block_ai": []},
           "always_block": ["doh"], "doh_ips": [], "inspect_hosts": [], "log_urls": {"enabled": False},
           "events_url": "http://127.0.0.1:8080/api/internal/net-events"}
    s = State.from_dict(doc)
    assert s.events_token == "" and s.events_url.endswith("/net-events")
    p = tmp_path / "state.json"
    p.write_text(json.dumps(doc))
    generate.generate(p, tmp_path / "net")
    assert "events_token" not in (tmp_path / "net" / "proxy.json").read_text()
    assert _ship_and_capture(tmp_path, monkeypatch, None, "env-token-5678") == ["Bearer env-token-5678"]


# -- I-PROXY-20: per-request lookups stay cheap with large imported lists --------------------------
def _big_policy(state_dict, n=5000):
    """5,000 domains spread over five categories and 5,000 path rules (ai and ide)."""
    cats = ["ai", "ide", "marketplace", "vpn", "doh"]
    state_dict["categories"] = {c: [f"host{i}.{c}-list.example" for i in range(k, n, len(cats))]
                                for k, c in enumerate(cats)}
    state_dict["path_rules"] = {"ai": [f"site{i}.example/chat{i}" for i in range(0, n, 2)],
                                "ide": [f"site{i}.example/q{i}" for i in range(1, n, 2)]}
    return state_dict


def _best_of(fn, runs=3):
    best = float("inf")
    for _ in range(runs):
        t = time.perf_counter()
        fn()
        best = min(best, time.perf_counter() - t)
    return best


def test_lookups_on_5000_domains_fit_timing_budget(state_file, state_dict, tmp_path):
    """category_of, path_rules_for_group and path_rule_match run on every blocked or inspected request
    inside mitmproxy's event loop. Budget: 2,000 lookups each in 0.25 s (precomputed at reload they
    take a few ms; rebuilding the lists per call took seconds)."""
    state_file.write_text(json.dumps(_big_policy(state_dict)))
    generate.generate(state_file, tmp_path / "net")
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    s = c.state
    hosts = [f"www.host{i}.vpn-list.example" for i in range(3, 5000, 5)][:1000] + [f"miss{i}.example" for i in range(1000)]
    assert s.category_of("www.host3.vpn-list.example") == "vpn" and s.category_of("miss.example") is None

    def cats():
        for h in hosts:
            s.category_of(h)

    def group_rules():
        for i in range(2000):
            s.path_rules_for_group("test" if i % 2 else "block_ai")

    def rule_match():
        for i in range(2000):
            s.path_rule_match("test", f"site{i}.example", f"/chat{i}/x" if i % 2 == 0 else f"/q{i}")

    assert s.path_rule_match("test", "a.site7.example", "/q7/x") == ("site7.example/q7", "ide")
    assert s.path_rule_match("block_ai", "site7.example", "/q7") is None
    for name, fn in (("category_of", cats), ("path_rules_for_group", group_rules), ("path_rule_match", rule_match)):
        took = _best_of(fn)
        assert took < 0.25, f"{name}: 2,000 calls took {took:.3f} s"


def test_precomputed_lookups_keep_first_match_order():
    """The indexes from Step 35 return what the old linear scans returned: the first category in
    document order listing the domain or a parent, and the first matching path rule in list order."""
    s = State.from_dict({"categories": {"ai": ["Example.com", "x.org"], "ide": ["a.example.com", "x.org"]},
                         "path_rules": {"ai": ["b.x.com/a"], "ide": ["x.com/a"]},
                         "group_categories": {"test": ["ide", "ai"], "block_ai": ["ai"]}})
    assert s.category_of("a.example.com") == "ai" and s.category_of("X.ORG.") == "ai"
    assert s.category_of("z.a.example.com") == "ai" and s.category_of("example.net") is None
    assert s.category_of("") is None
    assert s.path_rule_match("test", "b.x.com", "/a/1") == ("x.com/a", "ide")     # group order: ide first
    assert s.path_rule_match("block_ai", "b.x.com", "/a") == ("b.x.com/a", "ai")
    assert s.path_rule_match("block_ai", "x.com", "/a") is None
    assert PathRules.of(["x.com/a", "b.x.com/a"]).matches("b.x.com", "/a") == "x.com/a"
    assert PathRules.of(["b.x.com/a", "x.com/a"]).matches("B.X.com.", "/A/") == "b.x.com/a"
    assert s.path_rules_for_group("test").matches("b.x.com", "/a") == "x.com/a"
    assert s.path_rules_for_group("exempt").rules == [] and s.path_rules_for_group("nope").rules == []
    # a document key named like the private index is ignored, and validate() drops a stale index
    assert State.from_dict({"_index": "x"})._index is None
    s.categories = {"vpn": ["example.com"]}
    s.validate()
    assert s.category_of("example.com") == "vpn"


def test_path_rule_hosts_are_inspected_for_their_group(state_file, state_dict, tmp_path):
    """I-PROXY-17: a rule host missing from inspect_hosts (hf.co/chat, aws.amazon.com/q) is still
    decrypted for a group whose rules name it, so the rule applies over HTTPS. Exact host only, never
    a NEVER_INSPECT host, never for a group the rule does not apply to."""
    state_dict["path_rules"] = {"ai": ["hf.co/chat", "huggingface.co/chat", "accounts.google.com/x"],
                                "ide": ["aws.amazon.com/q"]}
    state_file.write_text(json.dumps(state_dict))
    generate.generate(state_file, tmp_path / "net")
    c = PolicyCache(tmp_path / "net" / "proxy.json")
    test, block_ai, exempt, none = "192.168.10.21", "192.168.10.30", "192.168.10.22", "192.168.10.99"
    for host in ("hf.co", "HF.CO.", "aws.amazon.com"):
        d = c.decide_tls(test, host)
        assert (d.action, d.reason) == ("inspect", "path rule host"), host
    assert c.decide_http(test, "hf.co", "/chat/x").action == "block"
    assert c.decide_http(test, "aws.amazon.com", "/q").category == "ide"
    assert c.decide_tls(block_ai, "hf.co").action == "inspect"
    assert c.decide_tls(block_ai, "aws.amazon.com").action == "pass"     # ide rules don't apply to block_ai
    for ip in (exempt, none):
        assert c.decide_tls(ip, "hf.co").action == "pass", ip
    for host in ("cdn.hf.co", "console.aws.amazon.com", "amazon.com", "accounts.google.com", "hf.co.evil.net"):
        assert c.decide_tls(test, host).action == "pass", host
    assert c.decide_tls(test, "huggingface.co").reason == "selective inspection host"   # already listed


def test_gateway_fields_from_an_older_server_are_ignored(tmp_path):
    """DECISIONS #42: network_mode, lan_if, wan_if, doh_ips and vpn_ports were for the removed gateway
    mode. A document that still has them (older server, branch with-gateway) is read without error and
    produces only the Unbound and proxy files, never nft sets."""
    doc = {
        "version": 13, "network_mode": "gateway", "ccc_ip": "192.168.10.2", "lab_subnet": "192.168.10.0/24",
        "lan_if": "enp2s0", "wan_if": "enp1s0", "proxy_port": 3128, "agent_port": 8443,
        "groups": {"test": [], "block_ai": ["192.168.10.30"], "isolated": [], "exempt": []},
        "categories": {"ai": ["chatgpt.com"]}, "path_rules": [], "group_categories": {"test": [], "block_ai": ["ai"]},
        "always_block": ["doh"], "doh_ips": ["8.8.8.8"], "google": {"force_udm14": False, "udm14_clients": []},
        "inspect_hosts": [], "vpn_ports": ["51820/udp"], "session_clients": ["192.168.10.30"],
        "log_urls": {"enabled": False}, "events_url": "http://127.0.0.1:8080/api/internal/net-events",
    }
    s = State.from_dict(doc)
    assert not s.skipped
    for gone in ("network_mode", "lan_if", "wan_if", "doh_ips", "vpn_ports"):
        assert not hasattr(s, gone), gone
    p = tmp_path / "state.json"
    p.write_text(json.dumps(doc))
    generate.generate(p, tmp_path / "net")
    assert sorted(f.name for f in (tmp_path / "net").iterdir()) == ["proxy.json", "unbound-xephyguard.conf"]

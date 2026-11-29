import json

import pytest

from xg_netpolicy import generate
from xg_netpolicy.domains import DomainSet, PathRules, normalize_domain, parse_list
from xg_netpolicy.proxy_logic import PolicyCache, google_search_rewrite, inject_css, local_addresses, upstream_refusal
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


def test_state_rejects_foreign_ip(state_dict):
    state_dict["groups"]["test"].append("10.0.0.5")
    with pytest.raises(ValueError):
        State.from_dict(state_dict)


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
    nft = (out / "sets.nft").read_text()
    assert "add element inet xephyguard test_clients { 192.168.10.21, 192.168.10.22 }" in nft
    assert "resolver_ips6 { 2001:4860:4860::8888 }" in nft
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


def test_apply_skips_nft_in_proxy_only_or_without_table(state_file, tmp_path, monkeypatch):
    out = tmp_path / "net"
    changed = generate.generate(state_file, out)
    calls = []

    class Res:
        def __init__(self, code=0, stdout="", stderr=""):
            self.returncode = code
            self.stdout = stdout
            self.stderr = stderr

    def fake_run(cmd, capture_output=True, text=True):
        calls.append(cmd)
        if cmd[:3] == ["nft", "list", "table"]:
            return Res(1, "", "No such file or directory")
        return Res(0, "", "")

    monkeypatch.setattr(generate.subprocess, "run", fake_run)

    # proxy_only skips nft entirely and still reloads unbound
    generate.apply(out, changed, network_mode="proxy_only")
    assert all(c[0] != "nft" for c in calls)
    assert ["unbound-control", "reload"] in calls

    # missing inet xephyguard table in gateway mode skips nft -f sets.nft cleanly
    calls.clear()
    generate.apply(out, changed, network_mode="gateway")
    assert ["nft", "list", "table", "inet", "xephyguard"] in calls
    assert not any(c[:2] == ["nft", "-f"] for c in calls)

    # existing table invokes nft -f sets.nft
    calls.clear()
    monkeypatch.setattr(generate.subprocess, "run", lambda cmd, **kw: (calls.append(cmd) or Res(0)))
    generate.apply(out, changed, network_mode="gateway")
    assert ["nft", "-f", str(out / "sets.nft")] in calls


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


@pytest.mark.parametrize("conf", ["proxy/dns/unbound.conf", "ccc-deploy/docker/unbound-local.conf"])
def test_unbound_remote_control_is_unix_socket_only(conf):
    """I-PROXY-2: host networking means any TCP control port is reachable by every CCC process."""
    import pathlib
    root = pathlib.Path(__file__).resolve().parents[2]
    lines = [ln.split("#", 1)[0].strip() for ln in (root / conf).read_text().splitlines()]
    ifaces = [ln.split(":", 1)[1].strip() for ln in lines if ln.startswith("control-interface:")]
    assert ifaces == ["/run/unbound.ctl"]
    assert "control-port:" not in "\n".join(lines)

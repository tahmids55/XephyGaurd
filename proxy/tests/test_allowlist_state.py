"""Allowlist Step 5 (F135, docs/plan/allowlist.md "State-document contract"): xg_netpolicy.state reads
groups.allowlist, allowlists and allowlist_clients. Documents shaped like the ones NetworkPolicyWriter
writes since allowlist Step 4 (server/tests/Feature/AllowlistNetStateTest.php)."""
from __future__ import annotations

import copy
import json

import pytest

from xg_netpolicy import generate
from xg_netpolicy.proxy_logic import PolicyCache
from xg_netpolicy.state import GROUP_PRECEDENCE, State

PY_DOCS = ["docs.python.org", "peps.python.org", "pypi.org"]


@pytest.fixture
def server_doc():
    """A lab without an allowlist PC, as the server writes it (Step 4 leaves it unchanged)."""
    return {
        "version": 12, "network_mode": "gateway", "ccc_ip": "192.168.10.2", "lab_subnet": "192.168.10.0/24",
        "lan_if": "lan0", "wan_if": "wan0", "proxy_port": 8080, "agent_port": 8443,
        "groups": {"test": ["192.168.10.21", "192.168.10.23"], "block_ai": ["192.168.10.22"],
                   "isolated": [], "exempt": []},
        "categories": {"ai": ["openai.com", "chatgpt.com", "gemini.google.com"], "ide": ["githubcopilot.com"],
                       "doh": ["dns.google"]},
        "path_rules": {"ai": ["huggingface.co/chat"]},
        "group_categories": {"test": ["ai", "ide"], "block_ai": ["ai"]},
        "always_block": ["doh"], "doh_ips": ["8.8.8.8"],
        "google": {"force_udm14": True, "hide_selectors": [], "strip_markers": []},
        "inspect_hosts": ["www.google.com"], "vpn_ports": ["51820/udp"],
        "session_clients": ["192.168.10.21", "192.168.10.22", "192.168.10.23"],
        "log_urls": {"enabled": False}, "retention_days_raw": 30, "events_url": "https://192.168.10.2/internal",
    }


@pytest.fixture
def allow_doc(server_doc):
    """test_allowlist_pc_is_in_groups_allowlist_only: the session profile picks python-docs, the
    override PC .22 stays block_ai; the allowlist PCs are no longer in test."""
    d = copy.deepcopy(server_doc)
    d["groups"] = {"test": [], "block_ai": ["192.168.10.22"], "isolated": [], "exempt": [],
                   "allowlist": ["192.168.10.21", "192.168.10.23"]}
    d["group_categories"] = {"test": [], "block_ai": ["ai"], "allowlist": ["ai", "ide"]}
    d["allowlists"] = {"p7": list(PY_DOCS)}
    d["allowlist_clients"] = {"p7": ["192.168.10.21", "192.168.10.23"]}
    return d


def _names(ds) -> set[str]:
    return set(ds.domains)


def test_precedence_puts_allowlist_after_exempt_and_isolated():
    assert GROUP_PRECEDENCE == ("exempt", "isolated", "allowlist", "test", "block_ai")


def test_document_without_allowlist_keys_gives_todays_state(server_doc):
    s = State.from_dict(copy.deepcopy(server_doc))
    assert s.allowlists is None and s.allowlist_clients is None
    assert list(s.groups) == ["test", "block_ai", "isolated", "exempt"]    # no "allowlist" key added
    assert s.skipped == []
    assert s.allowlist_for("192.168.10.21") is None and s.group_of("192.168.10.21") == "test"
    # the same document with the (absent) fields spelled as null is read the same way
    assert State.from_dict(dict(copy.deepcopy(server_doc), allowlists=None, allowlist_clients=None)) == s


def test_allowlist_pc_in_one_group_with_its_domains(allow_doc):
    s = State.from_dict(allow_doc)
    assert s.skipped == []
    assert s.groups["allowlist"] == ["192.168.10.21", "192.168.10.23"]
    assert s.group_of("192.168.10.21") == "allowlist" and s.group_of("::ffff:192.168.10.23") == "allowlist"
    assert s.group_of("192.168.10.22") == "block_ai" and s.allowlist_for("192.168.10.22") is None
    allowed = s.allowlist_for("192.168.10.21")
    assert _names(allowed) == set(PY_DOCS)
    assert allowed.matches("bugs.docs.python.org") == "docs.python.org"     # subdomains of an allowed name
    assert not allowed.matches("python.org")                                  # not its parent
    assert s.allowlist_clients == {"p7": ["192.168.10.21", "192.168.10.23"]}
    assert s.in_session("192.168.10.21")


def test_allowlist_wins_over_test_and_block_ai_loses_to_exempt_and_isolated(allow_doc):
    allow_doc["groups"].update(test=["192.168.10.21"], block_ai=["192.168.10.22", "192.168.10.23"],
                               isolated=["192.168.10.24"], exempt=["192.168.10.25"],
                               allowlist=["192.168.10.21", "192.168.10.23", "192.168.10.24", "192.168.10.25"])
    allow_doc["allowlist_clients"] = {"p7": ["192.168.10.21", "192.168.10.23", "192.168.10.24", "192.168.10.25"]}
    s = State.from_dict(allow_doc)
    assert s.groups == {"test": [], "block_ai": ["192.168.10.22"], "isolated": ["192.168.10.24"],
                        "exempt": ["192.168.10.25"], "allowlist": ["192.168.10.21", "192.168.10.23"]}
    assert s.allowlist_for("192.168.10.24") is None and s.allowlist_for("192.168.10.25") is None
    assert s.allowlist_clients == {"p7": ["192.168.10.21", "192.168.10.23"]}   # exempt / isolated IPs left out
    assert "groups.test: '192.168.10.21' (also in allowlist, allowlist wins)" in s.skipped


def test_group_categories_allowlist_and_always_block_apply(allow_doc):
    s = State.from_dict(allow_doc)
    blocked = s.blocked_domains_for_group(s.group_of("192.168.10.21"))
    assert blocked.matches("chat.openai.com") and blocked.matches("githubcopilot.com")    # ai + ide
    assert blocked.matches("dns.google")                                                  # always_block
    assert s.path_rule_match("allowlist", "huggingface.co", "/chat/x") == ("huggingface.co/chat", "ai")
    assert s.path_rules_for_group("allowlist").has_rule_host("huggingface.co")
    # blocklist wins on conflict (decision 2): allowing google.com does not open gemini.google.com
    allow_doc["allowlists"]["p7"].append("google.com")
    s = State.from_dict(allow_doc)
    assert s.allowlist_for("192.168.10.21").matches("gemini.google.com")
    assert s.blocked_domains_for_group("allowlist").matches("gemini.google.com")


def test_empty_list_is_ccc_only_without_a_warning(allow_doc):
    allow_doc["allowlists"] = {"p7": []}
    s = State.from_dict(allow_doc)
    assert s.skipped == [] and len(s.allowlist_for("192.168.10.21")) == 0


@pytest.mark.parametrize("change, reason", [
    (lambda d: d.update(allowlist_clients={"p7": ["192.168.10.23"]}), "no key in allowlist_clients"),
    (lambda d: (d.pop("allowlist_clients"), d.pop("allowlists")), "no key in allowlist_clients"),
    (lambda d: d.update(allowlists={}), "key has no list in allowlists"),
    (lambda d: d.update(allowlists={"p8": PY_DOCS}), "key has no list in allowlists"),
    (lambda d: d["allowlists"].update(p7="docs.python.org"), "not a list"),
    (lambda d: d["allowlists"].update(p7={"d": "docs.python.org"}), "not a list"),
    (lambda d: d["allowlists"].update(p7=None), "not a list"),
    (lambda d: d.update(allowlists=["docs.python.org"]), "not an object"),
    (lambda d: d.update(allowlists="docs.python.org"), "not an object"),
    (lambda d: d.update(allowlist_clients=["192.168.10.21"]), "not an object"),
    (lambda d: d["allowlist_clients"].update(p7="192.168.10.21"), "not a list"),
    (lambda d: d["allowlist_clients"].update(p9=["192.168.10.21"]), "also under p7"),
])
def test_broken_allowlist_gives_the_pc_only_the_ccc(allow_doc, change, reason):
    """Fail closed: the PC stays in groups.allowlist with an empty allowed set, never "no allowlist";
    the rest of the document (block_ai PC .22) still applies."""
    change(allow_doc)
    s = State.from_dict(allow_doc)
    assert s.group_of("192.168.10.21") == "allowlist"
    allowed = s.allowlist_for("192.168.10.21")
    assert allowed is not None and len(allowed) == 0
    assert s.blocked_domains_for_group("allowlist").matches("openai.com")
    assert s.group_of("192.168.10.22") == "block_ai"
    assert any(reason in x for x in s.skipped), s.skipped
    # the cleaned document reads the same way again (proxy.json is parsed a second time by the addon)
    again = State.from_dict({k: copy.deepcopy(getattr(s, k)) for k in allow_doc})
    assert again.group_of("192.168.10.21") == "allowlist" and len(again.allowlist_for("192.168.10.21")) == 0


def test_ip_under_two_keys_is_ccc_only_the_others_keep_their_list(allow_doc):
    allow_doc["allowlists"]["p9"] = ["en.cppreference.com"]
    allow_doc["allowlist_clients"] = {"p7": ["192.168.10.21", "192.168.10.23"], "p9": ["192.168.10.21"]}
    s = State.from_dict(allow_doc)
    assert len(s.allowlist_for("192.168.10.21")) == 0
    assert _names(s.allowlist_for("192.168.10.23")) == set(PY_DOCS)
    assert s.allowlist_clients == {"p7": ["192.168.10.23"]}
    assert "allowlist_clients.p9: '192.168.10.21' (also under p7; this PC gets only the CCC)" in s.skipped


def test_client_ip_missing_from_groups_allowlist_is_added_and_restricted(allow_doc):
    """allowlist_clients names a PC that groups.allowlist does not list: fail closed = the PC is
    restricted (put into groups.allowlist), and the group precedence still decides."""
    allow_doc["groups"].update(allowlist=["192.168.10.21"], test=["192.168.10.23"])
    s = State.from_dict(allow_doc)
    assert s.group_of("192.168.10.23") == "allowlist" and s.groups["test"] == []
    assert _names(s.allowlist_for("192.168.10.23")) == set(PY_DOCS)
    assert "allowlist_clients: '192.168.10.23' (not in groups.allowlist; added to it (restricted))" in s.skipped
    # without groups.allowlist at all the clients still become allowlist PCs
    del allow_doc["groups"]["allowlist"]
    s = State.from_dict(allow_doc)
    assert s.groups["allowlist"] == ["192.168.10.21", "192.168.10.23"]
    # an exempt PC stays exempt (precedence), whatever allowlist_clients says
    allow_doc["groups"].update(exempt=["192.168.10.21"])
    s = State.from_dict(allow_doc)
    assert s.group_of("192.168.10.21") == "exempt" and s.allowlist_for("192.168.10.21") is None


def test_bad_entries_are_skipped_the_rest_is_used(allow_doc, caplog):
    bad = [5, None, ["docs.python.org"], "", "10.0.0.1", "https://evil.example", "python.org/path",
           "*.python.org", "python.org:443", "bad..name", "localhost"]
    allow_doc["allowlists"]["p7"] = ["Docs.Python.org.", "pypi.org", "pypi.org"] + bad
    with caplog.at_level("WARNING", logger="xg-netpolicy.state"):
        s = State.from_dict(allow_doc)
    assert s.allowlists == {"p7": ["docs.python.org", "pypi.org"]}
    assert _names(s.allowlist_for("192.168.10.21")) == {"docs.python.org", "pypi.org"}
    assert len(s.skipped) == len(bad) and all(x.startswith("allowlists.p7: ") for x in s.skipped)
    assert "allowlists.p7: 5 (not a string (int), skipped)" in s.skipped
    assert "allowlists.p7: '*.python.org' (not a plain domain name, skipped)" in s.skipped
    assert caplog.text.count("allowlists.p7") == len(bad)


def test_bad_client_ips_are_skipped(allow_doc):
    allow_doc["allowlist_clients"]["p7"] += ["10.0.0.5", "not-an-ip", 7]
    s = State.from_dict(allow_doc)
    assert s.allowlist_clients == {"p7": ["192.168.10.21", "192.168.10.23"]}
    assert sum(x.startswith("allowlist_clients.p7: ") for x in s.skipped) == 3
    assert s.group_of("10.0.0.5") is None


def test_keys_are_opaque(allow_doc):
    key = "x; flush ruleset \"."
    allow_doc["allowlists"] = {key: ["docs.python.org"]}
    allow_doc["allowlist_clients"] = {key: ["192.168.10.21", "192.168.10.23"]}
    s = State.from_dict(allow_doc)
    assert s.skipped == [] and _names(s.allowlist_for("192.168.10.21")) == {"docs.python.org"}


@pytest.mark.parametrize("bad", [
    {"groups": {"allowlist": "192.168.10.21"}},
    {"group_categories": {"allowlist": "ai"}},
])
def test_allowlist_group_and_categories_keep_the_structural_rules(allow_doc, bad):
    """groups.allowlist and group_categories.allowlist are checked like the other groups: a wrong type
    rejects the document (I-PROXY-19)."""
    for k, v in bad.items():
        allow_doc[k].update(v)
    with pytest.raises(ValueError):
        State.from_dict(allow_doc)


def test_in_session_without_session_clients_counts_allowlist_pcs(allow_doc):
    del allow_doc["session_clients"]
    s = State.from_dict(allow_doc)
    assert s.in_session("192.168.10.21") and s.in_session("192.168.10.22")


# -- the Step 4 gap: other layers give an allowlist PC at least what a test / block_ai PC gets ------
def _generate(tmp_path, doc):
    sp = tmp_path / "state.json"
    sp.write_text(json.dumps(doc))
    out = tmp_path / "net"
    generate.generate(sp, out)
    return out


def test_generate_without_allowlist_keeps_every_file(tmp_path, server_doc):
    """No allowlist fields: Unbound, nft and proxy.json exactly as before Step 5 (no xg_allowlist view,
    no allowlist_clients set flushed, no allowlist keys in proxy.json)."""
    out = _generate(tmp_path, server_doc)
    assert "allowlist" not in (out / "unbound-xephyguard.conf").read_text()
    assert "allowlist" not in (out / "sets.nft").read_text()
    assert "allowlist" not in (out / "proxy.json").read_text()


def test_generate_puts_allowlist_pcs_into_their_nft_set_and_an_unbound_view(tmp_path, allow_doc):
    allow_doc["groups"]["test"] = ["192.168.10.24"]
    out = _generate(tmp_path, allow_doc)
    nft = (out / "sets.nft").read_text()
    # own set since Step 8 (test_allowlist_nft.py also covers a table without it)
    assert "add element inet xephyguard allowlist_clients { 192.168.10.21, 192.168.10.23 }" in nft
    assert "add element inet xephyguard test_clients { 192.168.10.24 }" in nft
    s = State.load(out.parent / "state.json")
    assert generate.restricted_ips(s) == {"192.168.10.21", "192.168.10.23", "192.168.10.24"}   # conntrack flush
    want = generate.desired_sets(s)   # compared with live_sets (I-PROXY-5)
    assert [str(n) for n in want["allowlist_clients"]] == ["192.168.10.21/32", "192.168.10.23/32"]
    assert [str(n) for n in want["test_clients"]] == ["192.168.10.24/32"]
    # Unbound: one view per allowed set since Step 6 (test_allowlist_unbound.py); the interim
    # xg_allowlist view is gone, and the set's view refuses every name it does not allow
    unbound = (out / "unbound-xephyguard.conf").read_text()
    name = next(iter(generate.allowlist_views(s)))
    assert "xg_allowlist" not in unbound
    assert f"access-control-view: 192.168.10.21/32 {name}" in unbound
    view = unbound.split(f'name: "{name}"')[1].split("view:")[0]
    assert 'local-zone: "." always_refuse' in view and 'local-zone: "dns.google." always_nxdomain' in view
    proxy = json.loads((out / "proxy.json").read_text())
    assert proxy["allowlists"] == {"p7": PY_DOCS} and proxy["allowlist_clients"] == {"p7": ["192.168.10.21", "192.168.10.23"]}


def test_proxy_treats_allowlist_pcs_at_least_like_test_pcs(tmp_path, allow_doc, caplog):
    out = _generate(tmp_path, allow_doc)
    with caplog.at_level("WARNING", logger="xg-netpolicy.state"):
        c = PolicyCache(out / "proxy.json")
        assert c.decide_tls("192.168.10.21", "chatgpt.com").action == "block"
    assert "no key in allowlist_clients" not in caplog.text          # proxy.json carries the mapping
    assert c.state.allowlist_for("192.168.10.21").matches("docs.python.org")
    assert c.decide_tls("192.168.10.21", "api.githubcopilot.com").category == "ide"
    assert c.decide_tls("192.168.10.21", "dns.google").action == "block"
    assert c.decide_tls("192.168.10.21", None).action == "block"                 # no SNI, as in Test mode
    # since Step 7 (test_allowlist_proxy.py) a host off the PC's list is refused before any inspection,
    # stricter than a Test PC; an allowed host gets the Test PC's inspection
    assert c.decide_tls("192.168.10.21", "www.google.com").category == "allowlist"
    assert c.decide_tls("192.168.10.21", "huggingface.co").category == "allowlist"
    assert c.decide_http("192.168.10.21", "huggingface.co", "/chat/x").category == "ai"   # path rule first
    assert c.decide_tls("192.168.10.21", "docs.python.org").action == "pass"
    assert c.wants_google_rewrite("192.168.10.21") is True
    # the block_ai PC next to it is unchanged
    assert c.decide_tls("192.168.10.22", None).action == "pass"
    assert c.decide_tls("192.168.10.22", "githubcopilot.com").action == "pass"

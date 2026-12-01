"""Allowlist Step 6 (F135, docs/plan/allowlist.md): Unbound answers an allowlist PC only for its allowed
names (and their subdomains) and refuses everything else; the blocklist still wins.

Two layers of checks on the generated unbound-xephyguard.conf:
- `resolve()` reads the generated file the way Unbound picks a local zone (client IP ->
  access-control-view, then the most specific matching local-zone in that view, then the global zones
  when view-first is on and the view had no match, else recursion). It runs everywhere.
- test_real_unbound_* starts the real `unbound` (skipped when it is not installed) on the generated
  file, with a stub upstream that answers every forwarded query, and sends queries from the PCs'
  addresses (127.0.10.x on loopback), so Unbound's own view and zone handling is what is checked."""
from __future__ import annotations

import copy
import hashlib
import json
import pathlib
import re
import shutil
import socket
import struct
import subprocess
import sys
import threading
import time

import pytest

from xg_netpolicy import generate
from xg_netpolicy.state import State

PY_DOCS = ["docs.python.org", "peps.python.org", "pypi.org"]
CPP = ["en.cppreference.com"]
ODD_KEY = 'x; flush ruleset ".\n}\nview:\n    name: "evil"'


@pytest.fixture
def doc():
    """Shaped like NetworkPolicyWriter's document (server AllowlistNetStateTest): PCs .21 and .23 on
    python-docs (p7), .22 block_ai, .24 test, .25 isolated; the allowlist profile blocks ai + ide."""
    return {
        "version": 31, "network_mode": "gateway", "ccc_ip": "192.168.10.2", "lab_subnet": "192.168.10.0/24",
        "lan_if": "lan0", "wan_if": "wan0", "proxy_port": 8080, "agent_port": 8443,
        "groups": {"test": ["192.168.10.24"], "block_ai": ["192.168.10.22"], "isolated": ["192.168.10.25"],
                   "exempt": [], "allowlist": ["192.168.10.21", "192.168.10.23"]},
        "categories": {"ai": ["openai.com", "chatgpt.com", "gemini.google.com", "ai.pypi.org"],
                       "ide": ["githubcopilot.com"],
                       "doh": ["dns.google", "use-application-dns.net", "doh.pypi.org"]},
        "path_rules": {},
        "group_categories": {"test": ["ai", "ide"], "block_ai": ["ai"], "allowlist": ["ai", "ide"]},
        "always_block": ["doh"], "doh_ips": ["8.8.8.8"],
        "google": {"force_udm14": True, "hide_selectors": [], "strip_markers": []},
        "inspect_hosts": [], "vpn_ports": ["51820/udp"],
        "session_clients": ["192.168.10.21", "192.168.10.22", "192.168.10.23", "192.168.10.24", "192.168.10.25"],
        "log_urls": {"enabled": False}, "retention_days_raw": 30, "events_url": "https://192.168.10.2/internal",
        "allowlists": {"p7": list(PY_DOCS)},
        "allowlist_clients": {"p7": ["192.168.10.21", "192.168.10.23"]},
    }


def _conf(d) -> str:
    return generate.unbound_conf(State.from_dict(copy.deepcopy(d)))


# -- a reader of the generated file with Unbound's local-zone rules ---------------------------------
def _parse(conf: str):
    """(global zones, {view: (view_first, zones)}, {ip: view}) from the generated text."""
    glob: dict[str, str] = {}
    views: dict[str, tuple[bool, dict[str, str]]] = {}
    acl: dict[str, str] = {}
    cur = glob
    first = None
    name = None
    for line in conf.splitlines():
        line = line.strip()
        if m := re.fullmatch(r"access-control-view: (\S+)/32 (\S+)", line):
            assert m.group(1) not in acl, f"{m.group(1)} mapped to two views"
            acl[m.group(1)] = m.group(2)
        elif m := re.fullmatch(r'name: "([^"]+)"', line):
            name, cur = m.group(1), {}
            assert name not in views, f"view {name} defined twice"
        elif m := re.fullmatch(r"view-first: (yes|no)", line):
            first = m.group(1) == "yes"
            views[name] = (first, cur)
        elif m := re.fullmatch(r'local-zone: "([^"]+)" (\S+)', line):
            assert m.group(1) not in cur, f"zone {m.group(1)} twice in one view"
            cur[m.group(1)] = m.group(2)
    return glob, views, acl


def _zone(zones: dict[str, str], qname: str) -> str | None:
    labels = qname.rstrip(".").split(".")
    for i in range(len(labels) + 1):
        z = ".".join(labels[i:]) + "." if i < len(labels) else "."
        if z in zones:
            return zones[z]
    return None


def resolve(conf: str, ip: str, qname: str) -> str:
    """"refused", "nxdomain" or "resolved" (recursion) for a query from `ip`. As Unbound's
    local_zones_answer: a zone of the client's view that matches decides (a transparent zone without
    data = recursion, the global zones are not consulted); only when no view zone matches and the
    view has view-first: yes are the global zones used."""
    glob, views, acl = _parse(conf)
    verdict = {"always_refuse": "refused", "always_nxdomain": "nxdomain"}
    if ip in acl:
        first, zones = views[acl[ip]]
        t = _zone(zones, qname)
        if t is not None:
            return verdict.get(t, "resolved")
        if not first:
            return "resolved"
    return verdict.get(_zone(glob, qname), "resolved")


# -- behaviour -------------------------------------------------------------------------------------
def test_allowed_names_and_subdomains_are_answered_the_rest_refused(doc):
    conf = _conf(doc)
    for ip in ("192.168.10.21", "192.168.10.23"):
        assert resolve(conf, ip, "docs.python.org") == "resolved"
        assert resolve(conf, ip, "bugs.docs.python.org") == "resolved"      # subdomain (decision 3)
        assert resolve(conf, ip, "pypi.org") == "resolved"
        assert resolve(conf, ip, "files.pypi.org") == "resolved"
        assert resolve(conf, ip, "python.org") == "refused"                 # parent of an allowed name
        assert resolve(conf, ip, "www.python.org") == "refused"             # sibling
        assert resolve(conf, ip, "example.com") == "refused"
        assert resolve(conf, ip, "notpypi.org") == "refused"                # suffix is not a subdomain
        assert resolve(conf, ip, "org") == "refused"
        assert resolve(conf, ip, "openai.com") == "refused"                 # blocked and not allowed


def test_blocklist_wins_inside_an_allowed_domain(doc):
    """Decision 2: a blocked subdomain of an allowed domain is NXDOMAIN, also with the list's other names."""
    conf = _conf(doc)
    assert resolve(conf, "192.168.10.21", "ai.pypi.org") == "nxdomain"
    assert resolve(conf, "192.168.10.21", "x.ai.pypi.org") == "nxdomain"
    doc["allowlists"]["p7"].append("google.com")
    conf = _conf(doc)
    assert resolve(conf, "192.168.10.21", "www.google.com") == "resolved"
    assert resolve(conf, "192.168.10.21", "gemini.google.com") == "nxdomain"
    # an allowed name at or under a blocked domain stays blocked, its more specific zone must not win
    doc["allowlists"]["p7"] += ["chatgpt.com", "api.openai.com"]
    conf = _conf(doc)
    for name in ("chatgpt.com", "x.chatgpt.com", "api.openai.com", "v1.api.openai.com"):
        assert resolve(conf, "192.168.10.21", name) == "nxdomain", name
    assert '"api.openai.com." transparent' not in conf and '"chatgpt.com." transparent' not in conf


def test_doh_is_nxdomain_for_allowlist_pcs(doc):
    """always_block (DoH resolvers, the Firefox canary) gives NXDOMAIN as for every other client, also
    inside an allowed domain, and for a PC whose allowed set is empty."""
    conf = _conf(doc)
    for ip in ("192.168.10.21", "192.168.10.24", "192.168.10.22", "192.168.10.99"):
        assert resolve(conf, ip, "dns.google") == "nxdomain", ip
        assert resolve(conf, ip, "use-application-dns.net") == "nxdomain", ip
    assert resolve(conf, "192.168.10.21", "doh.pypi.org") == "nxdomain"
    doc["allowlists"]["p7"] = []
    assert resolve(_conf(doc), "192.168.10.21", "use-application-dns.net") == "nxdomain"


def test_ccc_is_reached_by_address_so_needs_no_name(doc):
    """The CCC serves lab PCs by ccc_ip, not by a DNS name: APP_URL (dashboard, LMS, downloads) is
    https://<ccc ip>, the PAC URL is https://<ccc_ip>/proxy.pac, the LMS websocket uses the page's
    host, the agent's [ccc] host is an address (discovery or the installer). So a refuse-everything
    view still leaves an allowlist PC its CCC. If one of these ever becomes a name, the allowlist
    views must answer it (and the state document must carry it): this test pins the assumption."""
    root = pathlib.Path(__file__).resolve().parents[2]
    assert "APP_URL=https://$CCC_IP\n" in (root / "ccc-deploy/install.sh").read_text()
    pac = (root / "server/app/Services/PolicyService.php").read_text()
    assert "'https://'.Setting::get('ccc_ip').'/proxy.pac'" in pac
    for js in ("server/resources/js/echo.js", "server/resources/js/lms/live.js"):
        assert "wsHost: window.location.hostname" in (root / js).read_text(), js
    conf = _conf(doc)
    assert "192.168.10.2." not in conf and "in-addr.arpa" not in conf     # nothing about the CCC refused


@pytest.mark.parametrize("change", [
    lambda d: d["allowlists"].update(p7=[]),                                    # [] = CCC only
    lambda d: d.update(allowlist_clients={"p7": ["192.168.10.23"]}),            # .21 has no key
    lambda d: d["allowlists"].update(p7="docs.python.org"),                     # list is not a list
    lambda d: d.update(allowlists={}),                                          # key has no list
    lambda d: (d["allowlists"].update(p9=CPP), d["allowlist_clients"].update(p9=["192.168.10.21"])),  # two keys
    lambda d: d.update(allowlists="docs.python.org"),                           # not an object
])
def test_fail_closed_pc_gets_a_refuse_everything_view(doc, change):
    change(doc)
    conf = _conf(doc)
    _, views, acl = _parse(conf)
    view = views[acl["192.168.10.21"]][1]
    assert set(view.values()) <= {"always_refuse", "always_nxdomain"}        # nothing resolved
    assert view["."] == "always_refuse"
    for name in ("docs.python.org", "en.cppreference.com", "example.com"):
        assert resolve(conf, "192.168.10.21", name) == "refused", name


def test_one_view_per_allowed_set(doc):
    doc["allowlists"]["p9"] = list(CPP)
    doc["allowlists"]["p11"] = list(reversed(PY_DOCS))          # same set as p7 under another key
    doc["groups"]["allowlist"] += ["192.168.10.26", "192.168.10.27"]
    doc["allowlist_clients"].update(p9=["192.168.10.26"], p11=["192.168.10.27"])
    conf = _conf(doc)
    _, views, acl = _parse(conf)
    allow_views = sorted(v for v in views if v.startswith("xg_allow_"))
    assert len(allow_views) == 2                                             # p7 and p11 share one
    assert acl["192.168.10.21"] == acl["192.168.10.23"] == acl["192.168.10.27"] != acl["192.168.10.26"]
    assert resolve(conf, "192.168.10.26", "en.cppreference.com") == "resolved"
    assert resolve(conf, "192.168.10.26", "docs.python.org") == "refused"
    assert resolve(conf, "192.168.10.21", "en.cppreference.com") == "refused"
    assert resolve(conf, "192.168.10.27", "peps.python.org") == "resolved"
    # the other groups keep their views
    assert acl["192.168.10.22"] == "xg_block_ai" and acl["192.168.10.24"] == "xg_test"
    assert acl["192.168.10.25"] == "xg_isolated"
    assert resolve(conf, "192.168.10.22", "docs.python.org") == "resolved"
    assert resolve(conf, "192.168.10.22", "openai.com") == "nxdomain"


def test_view_name_is_derived_from_the_set_not_the_key(doc):
    """Keys are opaque (any character): only a hash of the allowed domains is written."""
    doc["allowlists"] = {ODD_KEY: list(PY_DOCS)}
    doc["allowlist_clients"] = {ODD_KEY: ["192.168.10.21", "192.168.10.23"]}
    conf = _conf(doc)
    assert "flush" not in conf and "evil" not in conf and "p7" not in conf
    _, views, acl = _parse(conf)
    want = "xg_allow_" + hashlib.sha256("\n".join(sorted(PY_DOCS)).encode()).hexdigest()[:12]
    assert acl["192.168.10.21"] == want and want in views
    assert conf == _conf(dict(doc, allowlists={"p7": list(PY_DOCS)},
                              allowlist_clients={"p7": ["192.168.10.21", "192.168.10.23"]}))
    assert resolve(conf, "192.168.10.21", "docs.python.org") == "resolved"


def test_interim_view_is_gone_and_other_views_unchanged(doc):
    """The allowlist views only add lines: without them the file is the one of the same lab with
    no allowlist PC (test / block_ai / isolated views and global zones unchanged)."""
    conf = _conf(doc)
    assert "xg_allowlist" not in conf
    without = copy.deepcopy(doc)
    for k in ("allowlists", "allowlist_clients"):
        del without[k]
    del without["groups"]["allowlist"]
    blocks = conf.split("\n\nview:\n")
    kept = [b for b in blocks if not b.startswith('    name: "xg_allow_')]
    # what is left of the allowlist PCs: their access-control-view lines
    stripped = "\n".join(x for x in "\n\nview:\n".join(kept).split("\n") if "xg_allow_" not in x)
    assert len(blocks) - len(kept) == 1
    assert stripped + "\n" == _conf(without)


def test_lab_without_allowlist_pc_is_byte_identical(tmp_path):
    """No allowlist fields: exactly the file the generator wrote before allowlist Step 5."""
    d = {"version": 3, "ccc_ip": "192.168.10.2", "lab_subnet": "192.168.10.0/24",
         "groups": {"test": ["192.168.10.21"], "block_ai": [], "isolated": ["192.168.10.40"], "exempt": []},
         "categories": {"ai": ["openai.com"], "doh": ["dns.google"]},
         "group_categories": {"test": ["ai"], "block_ai": ["ai"]}, "always_block": ["doh"]}
    assert _conf(d) == (
        "# Generated by XephyGuard (xg_netpolicy). Do not edit; changes are overwritten.\n"
        "# state version 3\n"
        "server:\n"
        "    access-control: 192.168.10.0/24 allow\n"
        "    access-control: 127.0.0.0/8 allow\n"
        '    local-zone: "dns.google." always_nxdomain\n'
        "    access-control-view: 192.168.10.21/32 xg_test\n"
        "    access-control-view: 192.168.10.40/32 xg_isolated\n"
        "\n"
        "view:\n"
        '    name: "xg_test"\n'
        "    view-first: yes\n"
        '    local-zone: "dns.google." always_nxdomain\n'
        '    local-zone: "openai.com." always_nxdomain\n'
        "\n"
        "view:\n"
        '    name: "xg_block_ai"\n'
        "    view-first: yes\n"
        '    local-zone: "dns.google." always_nxdomain\n'
        '    local-zone: "openai.com." always_nxdomain\n'
        "\n"
        "view:\n"
        '    name: "xg_isolated"\n'
        "    view-first: yes\n"
        '    local-zone: "." always_refuse\n'
    )


def test_odd_keys_give_a_valid_config(doc, tmp_path):
    """Keys with quotes, newlines, semicolons, braces, non-ASCII: the file still has exactly the
    expected views and lines (and passes unbound-checkconf when it is installed, via generate())."""
    keys = [ODD_KEY, "", " ", "\"", "ü/λ", "p7"]
    doc["allowlists"] = {k: [f"site{i}.example.org"] for i, k in enumerate(keys)}
    ips = [f"192.168.10.{30 + i}" for i in range(len(keys))]
    doc["groups"]["allowlist"] = ips
    doc["allowlist_clients"] = {k: [ip] for k, ip in zip(keys, ips)}
    s = State.from_dict(copy.deepcopy(doc))
    assert s.skipped == []
    conf = generate.unbound_conf(s)
    for line in conf.splitlines():
        assert re.fullmatch(r'(#.*|server:|view:|'
                            r'    access-control: \S+ allow|'
                            r'    access-control-view: [0-9.]+/32 xg_[a-z_0-9]+|'
                            r'    name: "xg_[a-z_0-9]+"|    view-first: yes|'
                            r'    local-zone: "[a-z0-9._-]+" (always_nxdomain|always_refuse|transparent)|)', line), line
    _, views, acl = _parse(conf)
    assert len([v for v in views if v.startswith("xg_allow_")]) == len(keys)
    for i, ip in enumerate(ips):
        assert resolve(conf, ip, f"site{i}.example.org") == "resolved"
        assert resolve(conf, ip, f"site{(i + 1) % len(keys)}.example.org") == "refused"
    out = tmp_path / "net"
    assert generate.generate_state(s, out)["unbound"] is True
    assert (out / "unbound-xephyguard.conf").read_text() == conf


def test_generate_writes_the_allowlist_views(tmp_path, doc):
    sp = tmp_path / "state.json"
    sp.write_text(json.dumps(doc))
    out = tmp_path / "net"
    generate.generate(sp, out)
    conf = (out / "unbound-xephyguard.conf").read_text()
    assert resolve(conf, "192.168.10.21", "docs.python.org") == "resolved"
    assert resolve(conf, "192.168.10.21", "github.com") == "refused"


# -- the real Unbound ------------------------------------------------------------------------------
def _query(server: tuple[str, int], src: str, qname: str, qtype: int = 1,
           timeout: float = 5) -> tuple[int, list[str]]:
    """(rcode, A records) for one UDP query sent from address `src`."""
    qid = 0x4242
    q = b"".join(bytes([len(p)]) + p.encode() for p in qname.rstrip(".").split(".")) + b"\0"
    pkt = struct.pack(">HHHHHH", qid, 0x0100, 1, 0, 0, 0) + q + struct.pack(">HH", qtype, 1)
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as s:
        s.bind((src, 0))
        s.settimeout(timeout)
        s.sendto(pkt, server)
        data, _ = s.recvfrom(4096)
    _, flags, _, an, _, _ = struct.unpack(">HHHHHH", data[:12])
    off = 12 + len(q) + 4
    addrs = []
    for _ in range(an):
        if data[off] & 0xC0 == 0xC0:
            off += 2
        else:
            while data[off]:
                off += data[off] + 1
            off += 1
        rtype, _, _, rdlen = struct.unpack(">HHIH", data[off:off + 10])
        off += 10
        if rtype == 1:
            addrs.append(socket.inet_ntoa(data[off:off + 4]))
        off += rdlen
    return flags & 0xF, addrs


class _StubUpstream(threading.Thread):
    """Answers every query with A 192.0.2.53 (stands in for the Internet, so a forwarded = resolved
    name is told apart from Unbound's own REFUSED / NXDOMAIN without network access)."""

    def __init__(self):
        super().__init__(daemon=True)
        self.sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.sock.bind(("127.0.0.1", 0))
        self.port = self.sock.getsockname()[1]
        self.names: list[str] = []

    def run(self):
        while True:
            try:
                data, peer = self.sock.recvfrom(4096)
            except OSError:
                return
            off, labels = 12, []
            while data[off]:
                labels.append(data[off + 1:off + 1 + data[off]].decode())
                off += data[off] + 1
            qend = off + 5
            qtype = struct.unpack(">H", data[off + 1:off + 3])[0]
            self.names.append(".".join(labels).lower())
            ans = (b"\xc0\x0c" + struct.pack(">HHIH", 1, 1, 60, 4) + socket.inet_aton("192.0.2.53")) if qtype == 1 else b""
            hdr = struct.pack(">HHHHHH", struct.unpack(">H", data[:2])[0], 0x8180, 1, 1 if ans else 0, 0, 0)
            self.sock.sendto(hdr + data[12:qend] + ans, peer)


@pytest.fixture
def real_unbound(tmp_path):
    exe = shutil.which("unbound")
    if not exe or not sys.platform.startswith("linux"):
        pytest.skip("unbound not installed (or not Linux: the PCs' addresses are 127.0.10.x on loopback)")
    up = _StubUpstream()
    up.start()
    procs = []

    def start(d) -> tuple[str, int]:
        # the lab on loopback: every 127.0.10.x is a local address on Linux
        d = json.loads(json.dumps(d).replace('"192.168.10.', '"127.0.10.'))
        gen = tmp_path / "unbound-xephyguard.conf"
        gen.write_text(generate.unbound_conf(State.from_dict(d)))
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as s:
            s.bind(("127.0.0.1", 0))
            port = s.getsockname()[1]
        main = tmp_path / "unbound.conf"
        main.write_text("server:\n"
                        '    chroot: ""\n    username: ""\n    pidfile: ""\n    use-syslog: no\n'
                        f'    directory: "{tmp_path}"\n'
                        f"    interface: 127.0.0.1\n    port: {port}\n    do-ip6: no\n"
                        "    access-control: 0.0.0.0/0 refuse\n"
                        "    do-not-query-localhost: no\n    module-config: \"iterator\"\n"
                        f'    include: "{gen}"\n'
                        "remote-control:\n    control-enable: no\n"
                        'forward-zone:\n    name: "."\n'
                        f"    forward-addr: 127.0.0.1@{up.port}\n")
        if checkconf := shutil.which("unbound-checkconf"):
            chk = subprocess.run([checkconf, str(main)], capture_output=True, text=True)
            assert chk.returncode == 0, chk.stderr + chk.stdout
        p = subprocess.Popen([exe, "-d", "-c", str(main)], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
        procs.append(p)
        for _ in range(50):
            try:
                _query(("127.0.0.1", port), "127.0.0.1", "ready.check.invalid", timeout=0.2)
                return "127.0.0.1", port
            except OSError:
                if p.poll() is not None:
                    pytest.fail("unbound exited: " + (p.stdout.read() if p.stdout else ""))
                time.sleep(0.1)
        pytest.fail("unbound did not answer")

    yield start, up
    for p in procs:
        p.terminate()
        p.wait(5)
    up.sock.close()


NOERROR, NXDOMAIN, REFUSED = 0, 3, 5


def test_real_unbound_answers_allowlist_pcs_only_for_their_names(real_unbound, doc):
    start, up = real_unbound
    doc["allowlists"]["p7"].append("google.com")
    doc["allowlists"]["p9"] = list(CPP)
    doc["groups"]["allowlist"].append("192.168.10.26")
    doc["allowlist_clients"]["p9"] = ["192.168.10.26"]
    srv = start(doc)
    pc, cpp, block_ai, isolated = "127.0.10.21", "127.0.10.26", "127.0.10.22", "127.0.10.25"
    expect = [
        (pc, "docs.python.org", NOERROR), (pc, "bugs.docs.python.org", NOERROR), (pc, "www.google.com", NOERROR),
        (pc, "python.org", REFUSED), (pc, "example.com", REFUSED), (pc, "en.cppreference.com", REFUSED),
        (pc, "openai.com", REFUSED),
        (pc, "gemini.google.com", NXDOMAIN), (pc, "ai.pypi.org", NXDOMAIN), (pc, "doh.pypi.org", NXDOMAIN),
        (pc, "dns.google", NXDOMAIN), (pc, "use-application-dns.net", NXDOMAIN),
        (cpp, "en.cppreference.com", NOERROR), (cpp, "docs.python.org", REFUSED), (cpp, "dns.google", NXDOMAIN),
        (block_ai, "example.com", NOERROR), (block_ai, "openai.com", NXDOMAIN),
        (isolated, "docs.python.org", REFUSED),
    ]
    got = [(ip, name, _query(srv, ip, name)[0]) for ip, name, _ in expect]
    assert got == expect
    assert _query(srv, pc, "docs.python.org")[1] == ["192.0.2.53"]          # really resolved upstream
    # refused and NXDOMAIN names never leave the CCC: only the answered ones were forwarded
    assert set(up.names) <= {name for _, name, rc in expect if rc == NOERROR}
    assert "python.org" not in up.names and "gemini.google.com" not in up.names


def test_real_unbound_fail_closed_pc_resolves_nothing(real_unbound, doc):
    start, up = real_unbound
    doc["allowlist_clients"] = {"p7": ["192.168.10.23"]}       # .21 in groups.allowlist without a key
    srv = start(doc)
    assert _query(srv, "127.0.10.21", "docs.python.org")[0] == REFUSED
    assert _query(srv, "127.0.10.21", "dns.google")[0] == NXDOMAIN
    assert _query(srv, "127.0.10.23", "docs.python.org")[0] == NOERROR

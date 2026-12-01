"""Typed view of the network policy state document written by the CCC."""
from __future__ import annotations

import ipaddress
import json
import logging
import pathlib
from dataclasses import dataclass, field
from typing import Any

from .domains import DomainSet, PathRules, normalize_domain

# groups every State has (from_dict adds a missing one as []); "allowlist" is in `groups` only when
# the document lists it or allowlist_clients names a PC, so a document without the allowlist fields
# gives exactly the State it gave before allowlist Step 5
BASE_GROUPS = ("test", "block_ai", "isolated", "exempt")
GROUPS = BASE_GROUPS + ("allowlist",)
# A PC listed in several groups is kept only in the first of these (State._disjoint, I-PROXY-28).
# allowlist (F135, docs/plan/allowlist.md): after exempt and isolated, before test and block_ai.
GROUP_PRECEDENCE = ("exempt", "isolated", "allowlist", "test", "block_ai")

log = logging.getLogger("xg-netpolicy.state")

# VPN/tunnel ports block_ai PCs may not reach through the gateway (I-PROXY-18), as "port/proto".
# Same list as data/network/proxy.yaml `vpn_ports` (a test keeps them equal); used when the state
# document has no usable `vpn_ports` (missing, not a list, or nothing valid left).
VPN_PORTS_DEFAULTS = ["51820/udp", "1194/udp", "1194/tcp", "500/udp", "4500/udp", "1723/tcp", "22/tcp", "1701/udp"]

# Field types checked by validate() (I-PROXY-19). A wrong type rejects the document (ValueError).
INT_FIELDS = ("version", "proxy_port", "agent_port")
STR_FIELDS = ("ccc_ip", "lab_subnet", "lan_if", "wan_if")
OPT_STR_FIELDS = ("events_url", "events_token")  # null (unset server config) is read as ""
STR_LIST_FIELDS = ("always_block", "inspect_hosts")
STR_LIST_DICT_FIELDS = ("categories", "path_rules", "group_categories")  # {name: [str, ...]}
DICT_FIELDS = ("groups", "google", "log_urls")


def _type_name(v: Any) -> str:
    return "null" if v is None else type(v).__name__


@dataclass
class State:
    version: int = 0
    ccc_ip: str = "192.168.10.2"
    lab_subnet: str = "192.168.10.0/24"
    lan_if: str = "lan0"
    wan_if: str = "wan0"
    proxy_port: int = 8080
    agent_port: int = 8443
    # None = the document has no (or a null) network_mode; generate then uses env XG_NETWORK_MODE
    network_mode: str | None = None
    groups: dict[str, list[str]] = field(default_factory=lambda: {g: [] for g in BASE_GROUPS})
    categories: dict[str, list[str]] = field(default_factory=dict)
    path_rules: dict[str, list[str]] = field(default_factory=dict)
    group_categories: dict[str, list[str]] = field(default_factory=dict)
    always_block: list[str] = field(default_factory=lambda: ["doh"])
    doh_ips: list[str] = field(default_factory=list)
    google: dict[str, Any] = field(default_factory=lambda: {"force_udm14": True, "udm14_clients": [], "hide_selectors": [], "strip_markers": []})
    inspect_hosts: list[str] = field(default_factory=list)
    log_urls: dict[str, Any] = field(default_factory=lambda: {"enabled": False})  # no `query` since server S-62
    events_url: str = ""
    events_token: str = ""
    # "port/proto" (tcp|udp); validate() replaces a missing or unusable list with VPN_PORTS_DEFAULTS
    vpn_ports: list[str] | None = None
    # PCs in a running session (I-PROXY-10); None = the document has no list, so a PC counts as in
    # a session when it is in test, block_ai or exempt (the server lists only those PCs today)
    session_clients: list[str] | None = None
    # the CCC's raw-event retention in days (`retention_days_raw` setting, server S-64); the spill
    # purge uses it over env XG_RETENTION_RAW_DAYS. None = not in the document (older CCC) or unusable
    retention_days_raw: int | None = None
    # allowlist mode (F135, docs/plan/allowlist.md "State-document contract"): {key: [domains]} and
    # {key: [client ips]}. None = not in the document (the server writes them only while an allowlist
    # PC exists). Keys are opaque. validate() cleans both (see _allowlist_*); look up with allowlist_for().
    allowlists: dict[str, list[str]] | None = None
    allowlist_clients: dict[str, list[str]] | None = None
    # known OS / browser service hosts (data/network/proxy.yaml `allowlist_quiet_hosts`, allowlist Step 10,
    # owner 2026-12-01): an allowlist PC's refusal of one of them (or a subdomain) is counted, not shipped.
    # They are refused like every other host. None = not in the document (older server): all are logged.
    allowlist_quiet: list[str] | None = None
    # entries dropped by validate() as "<where>: <entry> (<reason>)"; not read from the document
    skipped: list[str] = field(default_factory=list)
    # lookup tables for category_of/path_rules_for_group/path_rule_match (I-PROXY-20), built by
    # build_index() (PolicyCache.reload, or on first use) and dropped by validate(); never read
    # from the document
    _index: "_Index | None" = field(default=None, repr=False, compare=False)
    # client ip in groups.allowlist -> its allowlists key, or None = CCC only (fail closed); built by
    # validate(), never read from the document
    _allowlist_key: dict[str, str | None] = field(default_factory=dict, repr=False, compare=False)

    @classmethod
    def from_dict(cls, d: dict[str, Any]) -> "State":
        s = cls()
        for k, v in d.items():
            if hasattr(s, k) and not k.startswith("_"):
                setattr(s, k, v)
        s.validate()
        for g in BASE_GROUPS:
            s.groups.setdefault(g, [])
        return s

    @classmethod
    def load(cls, path: str | pathlib.Path) -> "State":
        return cls.from_dict(json.loads(pathlib.Path(path).read_text()))

    def validate(self) -> None:
        """Structural errors (wrong types, bad ccc_ip/lab_subnet/interface names) raise ValueError
        and reject the document. A single bad PC entry in a group or in google.udm14_clients
        (not a string, not an IPv4 address, outside lab_subnet) is dropped with a warning, so
        one odd PC never stops a session from being enforced for all the others; so is a bad
        doh_ips entry. Every field is type-checked first (I-PROXY-19): an integer ccc_ip or
        lab_subnet would pass ipaddress and be rendered as e.g. 3232238085/32."""
        self._index = None
        self._check_types()
        if self.network_mode is not None and not isinstance(self.network_mode, str):
            raise ValueError(f"network_mode must be a string, not {_type_name(self.network_mode)}")
        # canonical text, so the Unbound/nft/proxy files only ever hold what ipaddress printed
        self.ccc_ip = str(ipaddress.ip_address(self.ccc_ip))
        net = ipaddress.ip_network(self.lab_subnet, strict=False)
        self.lab_subnet = str(net)
        self.skipped = []
        self.doh_ips = self._doh_ips(self.doh_ips)
        groups: dict[str, list[str]] = {}
        for g, ips in self.groups.items():
            if not isinstance(ips, list):
                raise ValueError(f"groups.{g} must be a list, not {type(ips).__name__}")
            groups[g] = self._pc_ips(f"groups.{g}", ips, net)
        client_key = self._allowlist_clients_of(groups, net)
        self.groups = self._disjoint(groups)
        self._allowlist_keys(client_key)
        self.allowlist_quiet = self._allowlist_quiet(self.allowlist_quiet)
        udm = self.google.get("udm14_clients")
        if udm is not None:
            if not isinstance(udm, list):
                raise ValueError(f"udm14_clients must be a list, not {type(udm).__name__}")
            self.google = {**self.google, "udm14_clients": self._pc_ips("udm14_clients", udm, net)}
        self.vpn_ports = self._vpn_ports(self.vpn_ports)
        r = self.retention_days_raw
        if r is not None and (not isinstance(r, int) or isinstance(r, bool)):
            self.skipped.append(f"retention_days_raw: {r!r} (not an integer)")
            log.warning("retention_days_raw is not an integer (%s), using env XG_RETENTION_RAW_DAYS", _type_name(r))
            self.retention_days_raw = None
        if self.session_clients is not None:
            if not isinstance(self.session_clients, list):
                raise ValueError(f"session_clients must be a list, not {_type_name(self.session_clients)}")
            self.session_clients = self._pc_ips("session_clients", self.session_clients, net)
        for name in self.lan_if, self.wan_if:
            if not isinstance(name, str) or not name.replace("-", "").replace("_", "").replace(".", "").isalnum():
                raise ValueError(f"bad interface name {name!r}")

    def _check_types(self) -> None:
        """ValueError on any field of the wrong JSON type. bool is not accepted as int. An empty
        JSON array is read as an empty object for categories/path_rules/group_categories: PHP's
        json_encode writes an empty array as [] (e.g. path_rules when no path entry is enabled)."""
        for k in INT_FIELDS:
            v = getattr(self, k)
            if not isinstance(v, int) or isinstance(v, bool):
                raise ValueError(f"{k} must be an integer, not {_type_name(v)}")
        for k in STR_FIELDS:
            v = getattr(self, k)
            if not isinstance(v, str):
                raise ValueError(f"{k} must be a string, not {_type_name(v)}")
        for k in OPT_STR_FIELDS:
            v = getattr(self, k)
            if v is None:
                setattr(self, k, "")
            elif not isinstance(v, str):
                raise ValueError(f"{k} must be a string, not {_type_name(v)}")
        for k in DICT_FIELDS + STR_LIST_DICT_FIELDS:
            v = getattr(self, k)
            if v == [] and k in STR_LIST_DICT_FIELDS:
                setattr(self, k, {})
            elif not isinstance(v, dict):
                raise ValueError(f"{k} must be an object, not {_type_name(v)}")
        for k in STR_LIST_FIELDS:
            self._str_list(k, getattr(self, k))
        for k in STR_LIST_DICT_FIELDS:
            for name, v in getattr(self, k).items():
                self._str_list(f"{k}.{name}", v)
        if not isinstance(self.doh_ips, list):
            raise ValueError(f"doh_ips must be a list, not {_type_name(self.doh_ips)}")

    @staticmethod
    def _str_list(where: str, v: Any) -> None:
        if not isinstance(v, list):
            raise ValueError(f"{where} must be a list, not {_type_name(v)}")
        for e in v:
            if not isinstance(e, str):
                raise ValueError(f"{where} entries must be strings, not {_type_name(e)} ({e!r})")

    def _doh_ips(self, entries: list[Any]) -> list[str]:
        """Resolver IPs/networks as ipaddress prints them; a bad entry (imported blocklist data) is
        dropped with a warning instead of making nft -f fail for every set."""
        kept: list[str] = []
        for e in entries:
            try:
                if not isinstance(e, str):
                    raise ValueError(f"not a string ({_type_name(e)})")
                n = ipaddress.ip_network(e.strip(), strict=False)
                kept.append(str(n.network_address) if n.prefixlen == n.max_prefixlen else str(n))
            except ValueError as err:
                reason = str(err) if not isinstance(e, str) else "not an IP address or network"
                self.skipped.append(f"doh_ips: {e!r} ({reason})")
                log.warning("doh_ips: skipping %r, %s", e, reason)
        return kept

    def _pc_ips(self, where: str, entries: list[Any], net: ipaddress.IPv4Network | ipaddress.IPv6Network) -> list[str]:
        kept: list[str] = []
        for e in entries:
            reason = None
            if not isinstance(e, str):
                reason = f"not a string ({type(e).__name__})"
            else:
                try:
                    a = ipaddress.ip_address(e.strip())
                except ValueError:
                    reason = "not an IP address"
                else:
                    if a.version != 4:
                        reason = "not IPv4"
                    elif a not in net:
                        reason = f"outside the lab subnet {self.lab_subnet}"
            if reason:
                self.skipped.append(f"{where}: {e!r} ({reason})")
                log.warning("%s: skipping %r, %s", where, e, reason)
            else:
                kept.append(str(a))
        return kept

    def _disjoint(self, groups: dict[str, list[str]]) -> dict[str, list[str]]:
        """Each IP stays in one group only (I-PROXY-28), the first in GROUP_PRECEDENCE (exempt wins,
        as in group_of), so Unbound, nft and the proxy all treat a PC the same way. An IP repeated
        within a group is kept once. A dropped membership is logged and recorded in `skipped`."""
        owner: dict[str, str] = {}
        out = {g: list(v) for g, v in groups.items()}
        for g in GROUP_PRECEDENCE:
            kept: list[str] = []
            for ip in groups.get(g, []):
                if ip not in owner:
                    owner[ip] = g
                    kept.append(ip)
                elif owner[ip] != g:
                    self.skipped.append(f"groups.{g}: {ip!r} (also in {owner[ip]}, {owner[ip]} wins)")
                    log.warning("groups.%s: %s is also in %s, keeping it only in %s", g, ip, owner[ip], owner[ip])
            if g in out:
                out[g] = kept
        return out

    # -- allowlist mode (F135) ----------------------------------------------------------------
    # Contract: docs/plan/allowlist.md "State-document contract". Missing fields = today's behaviour.
    # Everything else that is broken fails closed for the PCs it concerns: such a PC stays in
    # groups.allowlist and gets nothing but the CCC (allowlist_for() returns an empty DomainSet),
    # never "no allowlist". A wrong top-level type (allowlists or allowlist_clients not an object)
    # does NOT reject the document as other fields do (I-PROXY-19): rejecting keeps the last good
    # document, in which a PC of a just-started allowlist session may have had open internet; failing
    # closed per PC restricts only the allowlist PCs and still applies the new document to all others.

    def _skip(self, where: str, what: Any, reason: str) -> None:
        self.skipped.append(f"{where}: {what!r} ({reason})")
        log.warning("%s: %r, %s", where, what, reason)

    def _allowlist_dict(self, name: str) -> dict[str, Any] | None:
        v = getattr(self, name)
        if v is None or isinstance(v, dict):
            return v
        if v == []:      # PHP json_encode writes an empty array as []
            return {}
        self._skip(name, _type_name(v), "not an object; every allowlist PC gets only the CCC")
        return {}

    def _allowlist_clients_of(self, groups: dict[str, list[str]], net: Any) -> dict[str, str | None]:
        """Cleans `allowlists` (bad entries skipped) and reads `allowlist_clients` into {ip: key};
        an IP under two keys maps to None (CCC only). A client IP missing from groups.allowlist is
        added to it, so it is restricted, and _disjoint then applies the group precedence (exempt
        and isolated still win; test and block_ai lose)."""
        lists = self._allowlist_dict("allowlists")
        if lists is not None:
            cleaned: dict[str, list[str]] = {}
            for key, doms in lists.items():
                if not isinstance(doms, list):
                    self._skip(f"allowlists.{key}", _type_name(doms), "not a list; its PCs get only the CCC")
                    continue
                cleaned[key] = self._allowed_domains(f"allowlists.{key}", doms)
            lists = cleaned
        self.allowlists = lists

        clients = self._allowlist_dict("allowlist_clients")
        client_key: dict[str, str | None] = {}
        if clients is None:
            self.allowlist_clients = None
            return client_key
        for key, ips in clients.items():
            if not isinstance(ips, list):
                self._skip(f"allowlist_clients.{key}", _type_name(ips), "not a list; its PCs get only the CCC")
                continue
            for ip in self._pc_ips(f"allowlist_clients.{key}", ips, net):
                if ip not in client_key:
                    client_key[ip] = key
                elif client_key[ip] not in (key, None):
                    self._skip(f"allowlist_clients.{key}", ip, f"also under {client_key[ip]}; this PC gets only the CCC")
                    client_key[ip] = None
        for ip in client_key:
            listed = groups.setdefault("allowlist", [])
            if ip not in listed:
                self._skip("allowlist_clients", ip, "not in groups.allowlist; added to it (restricted)")
                listed.append(ip)
        self.allowlist_clients = {}   # rebuilt by _allowlist_keys
        return client_key

    def _allowed_domains(self, where: str, entries: list[Any]) -> list[str]:
        """Plain domain names only, normalized, sorted, de-duplicated. An entry normalize_domain would
        widen or reinterpret (a scheme, port, path or "*." prefix) is skipped, not trimmed: a bad entry
        only ever allows less."""
        kept: set[str] = set()
        for e in entries:
            if not isinstance(e, str):
                self._skip(where, e, f"not a string ({_type_name(e)}), skipped")
                continue
            d = normalize_domain(e)
            if d is None or d != e.strip().lower().rstrip("."):
                self._skip(where, e, "not a plain domain name, skipped")
                continue
            kept.add(d)
        return sorted(kept)

    def _allowlist_quiet(self, v: Any) -> list[str] | None:
        """Plain domain names (as _allowed_domains). Not a list: [] with a warning, so every refused host
        is logged (the safe side for staff); never rejects the document."""
        if v is None:
            return None
        if not isinstance(v, list):
            self._skip("allowlist_quiet", _type_name(v), "not a list; every refused host is logged")
            return []
        return self._allowed_domains("allowlist_quiet", v)

    def is_allowlist_quiet(self, host: str | None) -> bool:
        """Whether an allowlist refusal of `host` is only counted (a known background service)."""
        return self._idx().quiet.matches(host) is not None

    def _allowlist_keys(self, client_key: dict[str, str | None]) -> None:
        """Builds _allowlist_key for every IP left in groups.allowlist (after _disjoint) and reduces
        `allowlist_clients` to the usable mappings: an IP in no key, under two keys, or whose key has
        no list in `allowlists` stays in groups.allowlist but in no key (= CCC only, the same reading a
        second parse of the cleaned document gives). IPs that exempt or isolated won are dropped."""
        self._allowlist_key = {}
        lists = self.allowlists or {}
        no_list: set[str] = set()
        for ip in self.groups.get("allowlist", []):
            key = client_key.get(ip)
            if ip not in client_key:
                self._skip("groups.allowlist", ip, "no key in allowlist_clients; this PC gets only the CCC")
            elif key is not None and key not in lists:
                if key not in no_list:
                    no_list.add(key)
                    self._skip("allowlist_clients", key, "key has no list in allowlists; its PCs get only the CCC")
                key = None
            self._allowlist_key[ip] = key
            if key is not None and self.allowlist_clients is not None:
                self.allowlist_clients.setdefault(key, []).append(ip)

    def _vpn_ports(self, entries: Any) -> list[str]:
        """Canonical "port/proto" entries, de-duplicated in their order. A bad entry is dropped with
        a warning; a missing list, a non-list or one with nothing valid left gives the defaults."""
        if entries is None:
            return list(VPN_PORTS_DEFAULTS)
        if not isinstance(entries, list):
            self.skipped.append(f"vpn_ports: {entries!r} (not a list)")
            log.warning("vpn_ports is not a list (%s), using the built-in VPN ports", type(entries).__name__)
            return list(VPN_PORTS_DEFAULTS)
        kept: list[str] = []
        for e in entries:
            port, _, proto = e.strip().lower().partition("/") if isinstance(e, str) else ("", "", "")
            if port.isascii() and port.isdigit() and 1 <= int(port) <= 65535 and proto in ("tcp", "udp"):
                v = f"{int(port)}/{proto}"
                if v not in kept:
                    kept.append(v)
            else:
                self.skipped.append(f"vpn_ports: {e!r} (not port/tcp or port/udp)")
                log.warning("vpn_ports: skipping %r, not port/tcp or port/udp", e)
        if not kept:
            log.warning("vpn_ports has no valid entry, using the built-in VPN ports")
            return list(VPN_PORTS_DEFAULTS)
        return kept

    def vpn_port_numbers(self, proto: str) -> list[int]:
        """Sorted port numbers of vpn_ports for "tcp" or "udp" (the vpn_<proto>_ports nft set)."""
        ports = self.vpn_ports if self.vpn_ports is not None else VPN_PORTS_DEFAULTS
        return sorted({int(p) for p, _, pr in (e.partition("/") for e in ports) if pr == proto})

    # -- derived views ------------------------------------------------------------------------
    def group_of(self, ip: str | None) -> str | None:
        """The client's group; validate() already made groups disjoint with the same precedence
        (exempt wins over everything)."""
        if not ip:
            return None
        ip = ip.removeprefix("::ffff:")
        for g in GROUP_PRECEDENCE:
            if ip in self.groups.get(g, []):
                return g
        return None

    def in_session(self, ip: str | None) -> bool:
        """True when the PC is in a running session: listed in `session_clients`, or, when the
        document has no such list (a CCC older than server S-58), in test, block_ai or exempt (a
        session PC whose profile blocks nothing is in no group, so such a CCC's PC is not counted)."""
        if not ip:
            return False
        ip = ip.removeprefix("::ffff:")
        if self.session_clients is not None:
            return ip in self.session_clients
        return self.group_of(ip) in ("test", "block_ai", "exempt", "allowlist")

    def allowlist_for(self, ip: str | None) -> DomainSet | None:
        """The domains an allowlist PC may reach besides the CCC (their subdomains match too), or None
        when the PC is not in groups.allowlist (no allowlist applies). An empty set = CCC only: also
        the answer for every PC whose allowlist is missing or broken (fail closed). The blocklist still
        wins: blocked_domains_for_group("allowlist") is checked on top (decision 2)."""
        if self.group_of(ip) != "allowlist":
            return None
        key = self._allowlist_key.get((ip or "").removeprefix("::ffff:"))
        if key is None:
            return DomainSet()
        return self._idx().allowed.get(key) or DomainSet()

    def blocked_domains_for_group(self, group: str | None) -> DomainSet:
        cats = list(self.always_block)
        if group and group != "exempt":
            cats += self.group_categories.get(group, [])
        doms: list[str] = []
        for c in cats:
            doms += self.categories.get(c, [])
        return DomainSet.of(doms)

    def build_index(self) -> "_Index":
        """Normalise the category domain lists and path rules once (I-PROXY-20): before, every
        blocked request re-normalised every list (41 ms per category_of call with 5,000 domains)."""
        cat_of: dict[str, str] = {}
        for c, doms in self.categories.items():
            for d in DomainSet.of(doms).domains:
                cat_of.setdefault(d, c)   # first category in document order, as before
        cat_rules = {c: PathRules.of(r) for c, r in self.path_rules.items()}
        group_rules: dict[str, PathRules] = {}
        for g, cats in self.group_categories.items():
            rules: list[str] = []
            for c in cats:
                rules += self.path_rules.get(c, [])
            group_rules[g] = PathRules.of(rules)
        order = {c: i for i, c in enumerate(self.categories)}
        allowed = {k: DomainSet.of(v) for k, v in (self.allowlists or {}).items()}
        quiet = DomainSet.of(self.allowlist_quiet or [])
        self._index = _Index(cat_of, order, cat_rules, group_rules, allowed, quiet)
        return self._index

    def _idx(self) -> "_Index":
        return self._index if self._index is not None else self.build_index()

    def path_rules_for_group(self, group: str | None) -> PathRules:
        if not group or group == "exempt":
            return PathRules()
        return self._idx().group_rules.get(group) or PathRules()

    def path_rule_match(self, group: str | None, host: str, path: str) -> tuple[str, str] | None:
        """(matched_rule, category) for the first of the group's categories whose path rules match
        host+path (I-PROXY-24: an IDE rule is labelled "ide", not "ai"), or None."""
        if not group or group == "exempt":
            return None
        rules = self._idx().cat_rules
        for c in self.group_categories.get(group, []):
            if c in rules and (rule := rules[c].matches(host, path)):
                return rule, c
        return None

    def category_of(self, domain: str) -> str | None:
        """First category (document order) listing the domain or one of its parents."""
        if not domain:
            return None
        idx = self._idx()
        parts = domain.lower().rstrip(".").split(".")
        found = [idx.cat_of[s] for s in (".".join(parts[i:]) for i in range(len(parts) - 1)) if s in idx.cat_of]
        return min(found, key=idx.order.__getitem__) if found else None


@dataclass
class _Index:
    cat_of: dict[str, str]              # normalised domain -> first category listing it
    order: dict[str, int]               # category -> position in State.categories
    cat_rules: dict[str, PathRules]     # category -> its path rules
    group_rules: dict[str, PathRules]   # group -> path rules of all its categories
    allowed: dict[str, DomainSet]       # allowlists key -> its allowed domains (F135)
    quiet: DomainSet                    # allowlist_quiet: refusals counted, not shipped (F135 Step 10)

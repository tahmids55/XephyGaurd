"""Pure decision logic for the XephyGuard proxy addon (no mitmproxy imports, fully unit-testable)."""
from __future__ import annotations

import base64
import hashlib
import ipaddress
import itertools
import json
import logging
import os
import pathlib
import queue
import re
import socket
import threading
import time
import urllib.error
import urllib.request
from dataclasses import dataclass
from typing import Any

from .domains import DomainSet, InspectHosts, PathRules, never_inspect
from .state import GROUPS, State

# Groups whose PCs get selective inspection, path rules and the udm14 rewrite, and (RESTRICTED_NO_SNI)
# have TLS without SNI refused. allowlist PCs (F135) get what Test PCs get, and on top of it (allowlist
# Step 7) every host that is not on their allowed set is refused (PolicyCache.allowlist_refusal).
RESTRICTED = ("test", "block_ai", "allowlist")
RESTRICTED_NO_SNI = ("test", "allowlist")
# TlsDecision.category of a host refused only because it is not on the PC's allowlist (F135). The hooks
# ship it as a `blocked` event with this category, the host and the layer, never a path (owner 2026-12-01,
# option (c) of the allowlist plan's Step 7 note, built in Step 9): only for a PC in a session, at most
# once per (PC, host) per ALLOWLIST_DEDUP_S and ALLOWLIST_MAX_PER_MIN per PC (EventShipper.should_emit_refused).
# An allowlist refuses far more hosts than a blocklist, incl. the PC's background traffic (ETHICS.md).
ALLOWLIST_REFUSED = "allowlist"

log = logging.getLogger("xg-proxy")

# AI-endpoint signatures (I-PROXY-21). They live in data/network/proxy.yaml (google_search_hosts,
# google_ai_paths, search_css_hosts) and reach the proxy in state.json -> proxy.json `google`
# (search_hosts, ai_paths, css_hosts). These are only the fallback for a document that lacks them;
# a test keeps them equal to the YAML.
SEARCH_AI_DEFAULTS: dict[str, list[str]] = {
    "search_hosts": [r"^(?:www\.|encrypted\.)?google\.[a-z]{2,6}(?:\.[a-z]{2})?$"],
    "ai_paths": ["/async/folwr"],
    "css_hosts": ["bing.com"],
}
GOOGLE_HOST = re.compile(SEARCH_AI_DEFAULTS["search_hosts"][0])
STYLE_NONCE_RE = re.compile(r"<(?:style|script)[^>]*\bnonce=[\"']([^\"']+)[\"']", re.IGNORECASE)

# Upstream connections the proxy may open for any client (I-PROXY-1). Everything else is refused.
ALLOWED_UPSTREAM_PORTS = frozenset({80, 443})
_THIS_NET = ipaddress.ip_network("0.0.0.0/8")
OWN_ADDR_REFRESH = 30.0

IPAddr = ipaddress.IPv4Address | ipaddress.IPv6Address


def local_addresses() -> set[IPAddr]:
    """Best-effort set of this host's own IP addresses (stdlib only, never raises).

    Linux: LOCAL entries of /proc/net/fib_trie and /proc/net/if_inet6. Without /proc (Windows): the
    host name's addresses. Loopback, link-local and unspecified are refused by category anyway.
    """
    out: set[IPAddr] = set()
    try:
        last = None
        for line in pathlib.Path("/proc/net/fib_trie").read_text().splitlines():
            t = line.strip()
            if t.startswith("|-- "):
                last = t[4:]
            elif "/32 host LOCAL" in t and last:
                out.add(ipaddress.ip_address(last))
    except (OSError, ValueError):
        pass
    try:
        for line in pathlib.Path("/proc/net/if_inet6").read_text().splitlines():
            h = line.split()[0] if line.split() else ""
            if len(h) == 32:
                out.add(ipaddress.ip_address(int(h, 16)))
    except (OSError, ValueError):
        pass
    if out:
        return out
    try:
        for info in socket.getaddrinfo(socket.gethostname(), None):
            out.add(ipaddress.ip_address(str(info[4][0]).split("%", 1)[0]))
    except (OSError, ValueError, UnicodeError):
        pass
    return out


def upstream_refusal(addresses: list[str], port: int, own: set[IPAddr] | frozenset[IPAddr]) -> str | None:
    """Why the proxy must not connect to `port` on `addresses` (all resolved IPs of the target), or None.

    Refused for every client, whatever its group: ports other than 80/443, loopback, link-local,
    unspecified/"this network", multicast and the CCC's own addresses (`own`). One bad address in a DNS
    answer refuses the whole destination, so a name that mixes a public and a loopback IP cannot slip through.
    """
    if port not in ALLOWED_UPSTREAM_PORTS:
        return f"port {port} is not allowed through the proxy"
    if not addresses:
        return "destination did not resolve"
    for a in addresses:
        try:
            ip = ipaddress.ip_address(str(a).split("%", 1)[0])
        except ValueError:
            return "destination is not an IP address"
        if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
            ip = ip.ipv4_mapped
        if (ip.is_loopback or ip.is_link_local or ip.is_unspecified or ip.is_multicast
                or (isinstance(ip, ipaddress.IPv4Address) and ip in _THIS_NET) or ip in own):
            return f"destination {ip} is not allowed (loopback, link-local or CCC address)"
    return None


UPSTREAM_PORTS = frozenset({80, 443})


def _host_name(host: str | None) -> str:
    """A host as the allowlist compares it: lower case, no brackets, zone id or trailing dot."""
    return (host or "").strip().strip("[]").split("%", 1)[0].rstrip(".").lower()


def _ip_literal(h: str) -> IPAddr | None:
    try:
        ip = ipaddress.ip_address(h)
    except ValueError:
        return None
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
        return ip.ipv4_mapped
    return ip


def refused_destination(host: str, port: int, own_ips: tuple[str, ...] = ()) -> str | None:
    """Why an upstream connection to host:port must be refused, or None when it may go ahead.

    Applies to every client and both listeners: only web ports, never loopback, link-local,
    unspecified, multicast or the CCC's own addresses. `host` that is not an IP literal is only
    checked for localhost names; the caller resolves other names and checks each address.
    """
    if port not in UPSTREAM_PORTS:
        return f"port {port} not allowed"
    h = (host or "").strip().strip("[]").rstrip(".").lower()
    if h == "localhost" or h.endswith(".localhost"):
        return "loopback destination"
    try:
        ip = ipaddress.ip_address(h.split("%", 1)[0])
    except ValueError:
        return None
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    if ip.is_loopback:
        return "loopback destination"
    if ip.is_link_local:
        return "link-local destination"
    if ip.is_unspecified or ip.is_multicast or (isinstance(ip, ipaddress.IPv4Address) and ip in _THIS_NET):
        return "invalid destination"
    for own in own_ips:
        try:
            if ip == ipaddress.ip_address(own):
                return "CCC address"
        except ValueError:
            continue
    return None


@dataclass(frozen=True)
class SearchAi:
    """Where the Google/Bing AI suppression acts: search hosts (regexes on the lower-case host; udm=14
    rewrite, AI paths, CSS), AI paths on them answered 204 (prefixes, query ignored), and other hosts
    that get the hide_selectors CSS (the entry or a subdomain of it)."""
    search_hosts: tuple[re.Pattern[str], ...] = (GOOGLE_HOST,)
    ai_paths: tuple[str, ...] = tuple(SEARCH_AI_DEFAULTS["ai_paths"])
    css_hosts: tuple[str, ...] = tuple(SEARCH_AI_DEFAULTS["css_hosts"])

    def is_search_host(self, host: str | None) -> bool:
        h = (host or "").lower()
        return any(p.match(h) for p in self.search_hosts)

    def is_ai_path(self, host: str | None, path: str) -> bool:
        clean = path.split("?", 1)[0]
        return self.is_search_host(host) and any(clean.startswith(p) for p in self.ai_paths)

    def wants_css(self, host: str | None) -> bool:
        h = (host or "").lower()
        # the entry itself or a subdomain of it, never a look-alike such as notbing.com (I-PROXY-23)
        return self.is_search_host(h) or any(h == e or h.endswith("." + e) for e in self.css_hosts)


def search_ai_signatures(google: dict[str, Any]) -> SearchAi:
    """SearchAi from the policy's `google` object. A key that is missing, not a list or left empty
    after dropping bad entries (non-string, blank, a regex that doesn't compile; each logged) uses
    SEARCH_AI_DEFAULTS, so a document from an older CCC keeps today's behaviour."""
    out: dict[str, list[Any]] = {}
    for key, default in SEARCH_AI_DEFAULTS.items():
        raw = google.get(key)
        if raw is not None and not isinstance(raw, list):
            log.warning("google.%s must be a list, not %s; using the built-in list", key, type(raw).__name__)
            raw = None
        kept: list[Any] = []
        for e in raw or []:
            if not isinstance(e, str) or not e.strip():
                log.warning("google.%s: skipping %r", key, e)
                continue
            if key == "search_hosts":
                try:
                    kept.append(re.compile(e.strip()))
                except re.error as err:
                    log.warning("google.%s: skipping %r (%s)", key, e, err)
            else:
                kept.append(e.strip().lower() if key == "css_hosts" else e.strip())
        if not kept:
            kept = [re.compile(x) for x in default] if key == "search_hosts" else list(default)
        out[key] = kept
    return SearchAi(tuple(out["search_hosts"]), tuple(out["ai_paths"]), tuple(out["css_hosts"]))


@dataclass
class TlsDecision:
    action: str               # "block" | "inspect" | "pass"
    category: str | None = None
    matched: str | None = None
    reason: str = ""


NO_POLICY = "no valid proxy policy loaded yet"
_LOADS = itertools.count(1)  # PolicyCache.generation: unique per successful load, across instances


class PolicyCache:
    """Hot-reloads proxy.json (checked at most every `interval` seconds). A document that can't be
    read, parsed or validated never replaces the last good policy (I-PROXY-15). Until one valid
    policy has loaded (`loaded`), every TLS and HTTP decision is "block" (fail closed)."""

    def __init__(self, path: str | pathlib.Path, interval: float = 2.0) -> None:
        self.path = pathlib.Path(path)
        self.interval = interval
        self._mtime = 0.0
        self._failed_mtime: float | None = None  # mtime of a document that failed to load (logged once)
        self._checked = 0.0
        self.loaded = False
        self.generation = 0     # changes on every successful load (live connections are rechecked, I-PROXY-22)
        self.state = State()
        self._blocked: dict[str | None, DomainSet] = {}
        self._inspect = InspectHosts()
        self._ai_doms = DomainSet()
        self._ide_doms = DomainSet()
        self._ai_paths = PathRules()
        self._ide_paths = PathRules()
        self._own: set[IPAddr] = set()
        self._own_checked = -OWN_ADDR_REFRESH
        self.search_ai = SearchAi()
        self.reload(force=True)

    def reload(self, force: bool = False) -> None:
        now = time.monotonic()
        if not force and now - self._checked < self.interval:
            return
        self._checked = now
        try:
            m = self.path.stat().st_mtime
        except OSError:
            return  # not written yet (or unreadable dir): keep the current policy, check again later
        if not force and m in (self._mtime, self._failed_mtime):
            return
        try:
            text = self.path.read_text()
        except OSError as e:
            # e.g. replaced between stat and read: transient, so retried at the next check
            log.warning("proxy policy %s unreadable, keeping previous: %s", self.path, e)
            return
        try:
            state = State.from_dict(json.loads(text))
            # build every derived view before swapping, so a failure leaves no half-updated policy
            derived = (InspectHosts.of(state.inspect_hosts),
                       DomainSet.of(state.categories.get("ai", [])), DomainSet.of(state.categories.get("ide", [])),
                       PathRules.of(state.path_rules.get("ai", [])), PathRules.of(state.path_rules.get("ide", [])),
                       search_ai_signatures(state.google),
                       state.build_index(),   # category_of / path rules precomputed (I-PROXY-20)
                       {g: state.blocked_domains_for_group(g) for g in (None, *GROUPS)})
        except Exception as e:  # ValueError, TypeError, AttributeError, KeyError, RecursionError, ...
            if m != self._failed_mtime:
                log.error("proxy policy %s invalid, keeping %s: %s: %s", self.path,
                          f"v{self.state.version}" if self.loaded else "fail-closed (no policy loaded yet)",
                          type(e).__name__, e)
            self._failed_mtime = m
            return
        self.state = state
        (self._inspect, self._ai_doms, self._ide_doms, self._ai_paths, self._ide_paths,
         self.search_ai, _, self._blocked) = derived
        self._mtime = m
        self._failed_mtime = None
        self.loaded = True
        self.generation = next(_LOADS)
        log.info("proxy policy v%s loaded", self.state.version)

    def blocked(self, group: str | None) -> DomainSet:
        if group not in self._blocked:
            self._blocked[group] = self.state.blocked_domains_for_group(group)
        return self._blocked[group]

    def match_ai_domain(self, host: str | None) -> tuple[str, str] | None:
        """Returns (matched_domain, category) when host belongs to tracked AI or IDE categories."""
        if not host:
            return None
        if m := self._ai_doms.matches(host):
            return m, "ai"
        if m := self._ide_doms.matches(host):
            return m, "ide"
        return None

    def match_ai_path(self, host: str | None, path: str) -> tuple[str, str] | None:
        """Returns (matched_rule, category) when host+path matches tracked AI or IDE path rules."""
        if not host:
            return None
        if r := self._ai_paths.matches(host, path):
            return r, "ai"
        if r := self._ide_paths.matches(host, path):
            return r, "ide"
        return None

    # -- decisions ------------------------------------------------------------------------------
    def own_addresses(self) -> set[IPAddr]:
        """The CCC's own addresses: `ccc_ip` from the policy plus this host's interfaces (refreshed every 30 s)."""
        self.reload()
        now = time.monotonic()
        if now - self._own_checked >= OWN_ADDR_REFRESH:
            self._own_checked = now
            self._own = local_addresses()
        own = set(self._own)
        try:
            own.add(ipaddress.ip_address(self.state.ccc_ip))
        except ValueError:
            pass
        return own

    def upstream_refusal(self, addresses: list[str], port: int) -> str | None:
        return upstream_refusal(addresses, port, self.own_addresses())

    def decide_tls(self, client_ip: str | None, sni: str | None) -> TlsDecision:
        self.reload()
        if not self.loaded:
            return TlsDecision("block", "no_policy", sni, NO_POLICY)
        group = self.state.group_of(client_ip)
        if group == "isolated":
            return TlsDecision("block", "isolated", sni, "PC is isolated")
        if not sni:
            if group in RESTRICTED_NO_SNI:
                return TlsDecision("block", "no_sni", None, "TLS without SNI is not allowed in Test mode")
            return TlsDecision("pass")
        hit = self.blocked(group).matches(sni)
        if hit:
            return TlsDecision("block", self.state.category_of(hit), hit, "domain blocklist")
        # after the blocklist (a blocked host keeps its category and event), before any inspection
        if refused := self.allowlist_refusal(client_ip, sni):
            return refused
        restricted = group in RESTRICTED
        if (
            restricted or (self.wants_google_rewrite(client_ip) and self.search_ai.is_search_host(sni))
        ) and self._inspect.matches(sni):
            return TlsDecision("inspect", reason="selective inspection host")
        # a host named by one of the group's own path rules (hf.co/chat, aws.amazon.com/q) is
        # inspected too, else its rule could never apply over HTTPS (I-PROXY-17); exact host only
        if restricted and not never_inspect(sni) and self.state.path_rules_for_group(group).has_rule_host(sni):
            return TlsDecision("inspect", reason="path rule host")
        return TlsDecision("pass")

    def decide_http(self, client_ip: str | None, host: str, path: str) -> TlsDecision:
        """For plaintext HTTP and for inspected HTTPS requests."""
        self.reload()
        if not self.loaded:
            return TlsDecision("block", "no_policy", host, NO_POLICY)
        group = self.state.group_of(client_ip)
        if group == "isolated":
            return TlsDecision("block", "isolated", host, "PC is isolated")
        hit = self.blocked(group).matches(host)
        if hit:
            return TlsDecision("block", self.state.category_of(hit), hit, "domain blocklist")
        if m := self.state.path_rule_match(group, host, path):
            return TlsDecision("block", m[1], m[0], "path rule")  # category of the matched rule (I-PROXY-24)
        if refused := self.allowlist_refusal(client_ip, host):
            return refused
        return TlsDecision("pass")

    # -- allowlist mode (F135, allowlist Step 7) -------------------------------------------------
    # Only the host names are checked (SNI, Host header, CONNECT authority): no new decryption. An
    # allowed host keeps exactly the inspection a Test PC gets (decide_tls); one that is not allowed is
    # refused before any. The upstream of an allowlist PC is always the checked name, resolved by the
    # CCC (allowlist_upstream): never the address the client chose, so an allowed SNI sent to another
    # server (hosts file, curl --resolve, a CONNECT to an IP) reaches the allowed host or nothing.

    def allowlist_refusal(self, client_ip: str | None, host: str | None) -> TlsDecision | None:
        """For an allowlist PC: a block when `host` is neither on its allowed set (subdomains match)
        nor one of the CCC's own addresses; None when it may go on to the other checks, and for every
        PC that is not an allowlist PC. An empty set (fail closed) allows only the CCC. Blocklisted
        hosts are refused before this (decide_tls / decide_http), with their category."""
        allowed = self.state.allowlist_for(client_ip)
        if allowed is None:
            return None
        h = _host_name(host)
        if not h:
            return TlsDecision("block", ALLOWLIST_REFUSED, None, "no host name; this PC may reach only its allowlist")
        ip = _ip_literal(h)
        if ip is not None:
            if ip in self.own_addresses():
                return None
            return TlsDecision("block", ALLOWLIST_REFUSED, None, "IP address; this PC may reach only its allowlist")
        if allowed.matches(h):
            return None
        return TlsDecision("block", ALLOWLIST_REFUSED, None, "not on this PC's allowlist")

    def decide_connect(self, client_ip: str | None, host: str | None) -> TlsDecision:
        """The authority of a CONNECT (regular proxy mode, the proxy_only PAC path). Refused only for an
        allowlist PC whose list does not hold it; every other PC, and a blocklisted host (refused at the
        ClientHello or request with its category), is decided later exactly as before."""
        self.reload()
        if self.state.allowlist_for(client_ip) is None or self.blocked("allowlist").matches(_host_name(host)):
            return TlsDecision("pass")
        return self.allowlist_refusal(client_ip, host) or TlsDecision("pass")

    def allowlist_upstream(self, client_ip: str | None, sni: str | None,
                           address_host: str | None) -> tuple[str | None, str | None]:
        """(name to connect to, refusal) for the upstream connection of an allowlist PC; (None, None)
        for every other PC (unchanged). The name is the TLS SNI when there is one (what decide_tls
        checked), else the address the proxy was asked for (a CONNECT authority, or the Host a request
        was rebound to); an IP literal there (a raw non-TLS connection in transparent mode) is refused
        unless it is the CCC. The caller resolves the name itself, so the client's own idea of the
        address is never used."""
        if self.state.allowlist_for(client_ip) is None:
            return None, None
        name = _host_name(sni) or _host_name(address_host)
        if self.blocked("allowlist").matches(name):
            return None, "domain blocklist"
        if refused := self.allowlist_refusal(client_ip, name):
            return None, refused.reason
        return name, None

    def recheck_live(self, live: dict[str, tuple[str | None, str | None, str]]) -> list[str]:
        """Ids of live TLS connections ({id: (client_ip, sni, action at ClientHello)}) whose decision
        tightened under the current policy (I-PROXY-22): now "block", or now "inspect" while passed
        through. Closing them makes the client reconnect and get the new decision. A decision that
        loosened (e.g. inspect -> pass after a session ends) keeps its connection."""
        out = []
        for cid, (ip, sni, old) in list(live.items()):
            new = self.decide_tls(ip, sni).action
            if new != old and new in ("block", "inspect"):
                out.append(cid)
        return out

    def records_observed(self, client_ip: str | None) -> bool:
        """`observed` AI/IDE events are recorded only with `log_urls` on and for a PC in a running
        session (I-PROXY-10, ETHICS.md "Visited hosts/paths of allowed sites")."""
        return bool(self.state.log_urls.get("enabled")) and self.state.in_session(client_ip)

    def records_refused(self, client_ip: str | None) -> bool:
        """Allowlist refusals (category `allowlist`) are shipped only for a PC in a running session
        (ETHICS.md "Blocked website attempts"); unlike `allowed` they do not need `log_urls`. An
        allowlist PC is always a session PC, so this guards a stale or half-written document."""
        return self.state.in_session(client_ip)

    def records_allowed(self, client_ip: str | None) -> bool:
        """`allowed` visit events (`log_urls`) follow the same rule as `observed`: only with `log_urls`
        on and for a PC in a running session, never outside class (ETHICS.md "Visited hosts/paths of
        allowed sites", always-on column "–"; server S-66)."""
        return self.records_observed(client_ip)

    def wants_google_rewrite(self, client_ip: str | None) -> bool:
        if not client_ip:
            return False
        ip = client_ip.removeprefix("::ffff:")
        group = self.state.group_of(ip)
        if group in ("exempt", "isolated"):
            return False
        if "udm14_clients" in self.state.google and isinstance(self.state.google.get("udm14_clients"), list):
            if ip in self.state.google["udm14_clients"]:
                return True
            return group in RESTRICTED and bool(self.state.google.get("force_udm14", False))
        return group in RESTRICTED and bool(self.state.google.get("force_udm14", True))


def loggable_path(path: str, limit: int = 512) -> str:
    """Path of a request as shipped in events: never the query string or fragment, which hold typed
    text such as search terms (I-PROXY-9, PRIVACY). The CCC has no `log_urls.query` switch any more (server S-62); an older document's is ignored."""
    return path.split("?", 1)[0].split("#", 1)[0][:limit] or "/"


def observed_path(path: str) -> str:
    """Path of an `observed` event: only the first segment (`/search/<query-slug>` -> `/search`),
    since some AI sites put the prompt text in the path (I-PROXY-10); never the query or fragment."""
    first = loggable_path(path).lstrip("/").split("/", 1)[0]
    return "/" + first[:255]


def google_search_rewrite(host: str, path: str, query: list[tuple[str, str]],
                          sig: SearchAi | None = None) -> list[tuple[str, str]] | None:
    """Returns a new query list with udm=14 ("Web" results, no AI Overview) or None if unchanged.

    - Only /search on a search host (`sig`, default google.<tld>).
    - Leaves other verticals alone (tbm=isch images, udm=2 images, ...), except udm=50 (AI Mode)
      which is forced to 14.
    """
    if not (sig or SearchAi()).is_search_host(host) or path.split("?", 1)[0] != "/search":
        return None
    keys = {k for k, _ in query}
    if "tbm" in keys:
        return None
    udm = [v for k, v in query if k == "udm"]
    if udm and udm[0] not in ("50", "14"):
        return None
    has_aep = "aep" in keys
    if udm and udm[0] == "14" and not has_aep:
        return None
    new = [(k, v) for k, v in query if k not in ("udm", "aep")]
    new.append(("udm", "14"))
    return new


def extract_nonce(html: str) -> str:
    m = STYLE_NONCE_RE.search(html or "")
    return m.group(1) if m else ""


# Characters a hide selector may use: names, #id, .class, [attr op "value"], combinators, :pseudo(...).
# Nothing that can end the rule or the <style> element or start an at-rule or comment: no { } ; @ <
# or backslash, and no /* or */ (a / alone may appear in a quoted value such as [href^='https://']).
SELECTOR_RE = re.compile(r"""[A-Za-z0-9_\-#.:\[\]=*>+~,()|^$"'/ ]+""")
SELECTOR_MAX = 256


def valid_selector(s: object) -> bool:
    """True when `s` is safe to put in front of `{display:none!important}` (I-PROXY-26): allowed
    characters only, no comment, balanced quotes, brackets and parentheses, at most SELECTOR_MAX characters."""
    if not isinstance(s, str) or not s.strip() or len(s) > SELECTOR_MAX or not SELECTOR_RE.fullmatch(s):
        return False
    if "/*" in s or "*/" in s:
        return False
    if s.count('"') % 2 or s.count("'") % 2:
        return False
    depth = {"[": 0, "(": 0}
    for ch in s:
        if ch in "[(":
            depth[ch] += 1
        elif ch in "])":
            k = "[" if ch == "]" else "("
            depth[k] -= 1
            if depth[k] < 0:
                return False
    return not any(depth.values())


def hide_css_text(selectors: list[str]) -> str:
    """Text of the injected <style> element (what its CSP hash covers); "" when no selector is valid."""
    sel = ",".join(s.strip() for s in selectors if valid_selector(s))
    return f"{sel}{{display:none!important}}" if sel else ""


def safe_nonce(nonce: str) -> str:
    return re.sub(r"[^A-Za-z0-9+/=_-]", "", nonce or "")


def hide_css(selectors: list[str], nonce: str = "") -> str:
    """Selectors that fail valid_selector are left out; nothing is injected when none is left."""
    text = hide_css_text(selectors)
    if not text:
        return ""
    n = safe_nonce(nonce)
    nonce_attr = f' nonce="{n}"' if n else ""
    return f'<style id="xephyguard"{nonce_attr}>{text}</style>'


def inject_css(html: str, selectors: list[str], nonce: str = "") -> str | None:
    eff_nonce = nonce or extract_nonce(html)
    css = hide_css(selectors, nonce=eff_nonce)
    if not css:
        return None
    idx = html.lower().find("</head>")
    if idx < 0:
        return None
    return html[:idx] + css + html[idx:]


def style_hash(text: str) -> str:
    """CSP source expression for an inline element whose text is `text`."""
    return "'sha256-" + base64.b64encode(hashlib.sha256(text.encode("utf-8")).digest()).decode() + "'"


_CSP_NONCE_OR_HASH = re.compile(r"^'(?:nonce|sha256|sha384|sha512)-[^']+'$", re.I)


def _style_allowed(sources: list[str], nonce: str) -> bool:
    """True when a source list already lets our <style> through: the nonce we put on it, or plain
    'unsafe-inline' (browsers ignore it once a nonce or hash is listed)."""
    if nonce and f"'nonce-{nonce}'" in sources:
        return True
    return ("'unsafe-inline'" in [t.lower() for t in sources]
            and not any(_CSP_NONCE_OR_HASH.match(t) for t in sources))


def _allow_style_in_policy(policy: str, h: str, nonce: str) -> str:
    parts = [p.strip() for p in policy.split(";") if p.strip()]
    names = [p.split()[0].lower() for p in parts]
    want = next((d for d in ("style-src-elem", "style-src", "default-src") if d in names), None)
    if want is None:
        return policy  # no directive covers <style> elements: nothing to do
    i = names.index(want)
    tokens = parts[i].split()
    sources = tokens[1:]
    if h in sources or _style_allowed(sources, nonce):
        return policy
    sources = [t for t in sources if t.lower() != "'none'"] + [h]
    if want == "default-src":
        # a new style-src-elem holding default-src's sources plus the hash: default-src (scripts,
        # images, ...) is left as it is and <style> elements keep the same list otherwise
        parts.append(" ".join(["style-src-elem", *sources]))
    else:
        parts[i] = " ".join([tokens[0], *sources])
    return "; ".join(parts)


def relax_style_csp(csp_value: str, style_text: str, nonce: str = "") -> str:
    """Lets the injected <style> (text `style_text`, carrying `nonce` if any) through a CSP header by
    adding only its sha256 hash to the directive that governs <style> elements (style-src-elem, else
    style-src, else a new style-src-elem copied from default-src). Every other directive and token is
    kept, so the site's nonces, hashes and sources still apply and no 'unsafe-inline' is added
    (I-PROXY-27). Unchanged when the style is already allowed. Each comma-separated policy is handled."""
    if not style_text:
        return csp_value
    h, n = style_hash(style_text), safe_nonce(nonce)
    policies = [p.strip() for p in csp_value.split(",") if p.strip()]
    out = [_allow_style_in_policy(p, h, n) for p in policies]
    return csp_value if out == policies else ", ".join(out)


BLOCK_PAGE = """<!doctype html><html><head><meta charset="utf-8"><title>Blocked by XephyGuard</title>
<style>body{{font-family:system-ui,sans-serif;background:#f5f5f5;color:#222;display:flex;align-items:center;
justify-content:center;height:100vh;margin:0}}main{{background:#fff;padding:2rem 2.5rem;border-radius:12px;
max-width:520px;box-shadow:0 2px 12px rgba(0,0,0,.08)}}h1{{font-size:1.3rem;margin-top:0}}code{{background:#eee;
padding:2px 6px;border-radius:4px}}</style></head><body><main><h1>This site is not available right now</h1>
<p><code>{host}</code> is blocked on lab computers during the current session ({reason}).</p>
<p>The attempt was recorded. If you think this is a mistake, ask your instructor.</p>
<p style="color:#777;font-size:.85rem">XephyGuard &middot; lab AI-use policy</p></main></body></html>"""


def block_page(host: str, reason: str) -> str:
    esc = lambda s: (s or "").replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")  # noqa: E731
    return BLOCK_PAGE.format(host=esc(host), reason=esc(reason))


TOKEN_ENV = "XG_INTERNAL_TOKEN"


EVENT_HOST_MAX = 255  # NetEventsController: events.*.host max:255
EVENT_PATH_MAX = 512  # events.*.path max:512
EVENT_BATCH_MAX = 500  # events per POST, live and replayed (NetEventsController allows max:1000)

# Spill file for batches the CCC did not take (I-PROXY-12). It holds raw network events (client IP,
# host, path), so it follows the raw-event retention of docs/ETHICS.md "Retention and access":
# "Raw events ... deleted after the configured period (default 140 days)". The server reads the
# same default from env XG_RETENTION_RAW_DAYS (server/config/xephyguard.php). The CCC sends the
# admin's current setting as `retention_days_raw` in the policy (server S-64), which wins; the env is
# the fallback for an older CCC or before a policy has loaded. Both clamped to the server's 7..1095.
RETENTION_ENV = "XG_RETENTION_RAW_DAYS"
RETENTION_DEFAULT_DAYS = 140
RETENTION_MIN_DAYS, RETENTION_MAX_DAYS = 7, 1095
SPILL_MAX_BYTES = 8 * 1024 * 1024  # live file rotated to .1 at this size
SPILL_KEEP = 3                      # rotated files kept (.1 newest .. .3 oldest); total <= 4 x 8 MiB
REPLAY_MAX_BATCHES = 20             # replayed per successful POST, so live events are not held up
PURGE_INTERVAL_S = 3600.0
# a batch the CCC refuses as invalid is never accepted later: it is split to find the bad events,
# which are dropped, instead of being spilled and replayed forever
REJECTED_STATUS = frozenset({400, 413, 422})

ALLOWED_DEDUP_S = 60.0   # one `allowed` SNI event per (client, host) per minute (I-PROXY-30)
OBSERVED_DEDUP_S = 30.0
# Allowlist refusals (F135 Step 9): one `blocked` event per (client, host) per 5 minutes, and at most
# ALLOWLIST_MAX_PER_MIN per client per minute whatever the hosts (a PC walking many names, e.g. sharded
# CDN or random subdomains, would defeat the per-host dedup). Suppressed ones are only counted.
ALLOWLIST_DEDUP_S = 300.0
ALLOWLIST_MAX_PER_MIN = 30
DEDUP_MAX_KEYS = 8192    # per dedup table; older keys are pruned beyond this
STATS_INTERVAL_S = 60.0  # proxy-stats.json next to the spill file is rewritten this often


def retention_days(policy_days: int | None = None) -> int:
    """Raw-event retention: the policy's `retention_days_raw` when it has one, else env."""
    if policy_days is not None:
        return min(max(policy_days, RETENTION_MIN_DAYS), RETENTION_MAX_DAYS)
    raw = os.environ.get(RETENTION_ENV, "").strip()
    if not raw:
        return RETENTION_DEFAULT_DAYS
    try:
        days = int(raw)
    except ValueError:
        log.warning("%s=%r is not a number; using %d days", RETENTION_ENV, raw, RETENTION_DEFAULT_DAYS)
        return RETENTION_DEFAULT_DAYS
    return min(max(days, RETENTION_MIN_DAYS), RETENTION_MAX_DAYS)


def event_text(value: Any, limit: int) -> Any:
    """A client-controlled event string as the CCC accepts it: characters that are not printable
    (control characters, the surrogates mitmproxy uses for undecodable bytes, which JSON can't carry
    to PHP) are dropped, then the rest is cut to `limit` characters. Non-strings are left alone."""
    if not isinstance(value, str):
        return value
    return "".join(ch for ch in value if ch.isprintable())[:limit]


class EventShipper:
    """Batches network events and POSTs them to the CCC; falls back to a JSONL file.

    The bearer token comes from env XG_INTERNAL_TOKEN (I-PROXY-13); `events_token` in proxy.json is
    only read when the env var is unset (a proxy.json from an older generator), with a warning."""

    def __init__(self, cache: PolicyCache, fallback: str = "/var/log/xephyguard/proxy-events.jsonl") -> None:
        self.cache = cache
        self.fallback = fallback
        self.q: queue.Queue[dict[str, Any]] = queue.Queue(maxsize=50000)
        self._seen_lock = threading.Lock()
        self._seen_observed: dict[tuple[str | None, str], float] = {}
        self._seen_allowed: dict[tuple[str | None, str], float] = {}
        self._seen_refused: dict[tuple[str | None, str], float] = {}
        self._refused_minute: dict[str | None, tuple[float, int]] = {}   # client -> (window start, events)
        self._stop = threading.Event()
        self._warned_token = False
        # spilled: kept for replay; replayed: delivered later; rejected: refused by the CCC as
        # invalid and dropped; purged: past retention; spill_lost: could not be kept;
        # queue_full: dropped by emit because the queue was full; deduped_allowed/_observed/_allowlist:
        # suppressed as repeats within the dedup window; capped_allowlist: allowlist refusals over a
        # PC's per-minute cap; quiet_allowlist: allowlist refusals of known background hosts (allowlist_quiet).
        # Written to proxy-stats.json (stats_path).
        self.stats: dict[str, int] = {"spilled": 0, "replayed": 0, "rejected": 0, "purged": 0, "spill_lost": 0,
                                      "queue_full": 0, "deduped_allowed": 0, "deduped_observed": 0,
                                      "deduped_allowlist": 0, "capped_allowlist": 0, "quiet_allowlist": 0}
        self._logged_queue_full = 0
        self._t = threading.Thread(target=self._run, daemon=True)
        self._t.start()

    def use_policy(self, cache: PolicyCache) -> None:
        """Ships with `cache` from now on (the addon's `xg_policy` option changed, I-PROXY-25): the
        next batch uses its events_url and events_token. Queued and spilled events, dedup tables and
        counters are kept; the missing-token warning may be logged again for the new file."""
        if cache is not self.cache:
            self.cache = cache
            self._warned_token = False

    def _first_in_window(self, seen: dict[tuple[str | None, str], float], counter: str,
                         client_ip: str | None, name: str, window_s: float) -> bool:
        """True for the first (client_ip, name) within window_s (and records it); a repeat is
        counted in stats[counter] and returns False."""
        ip = client_ip.removeprefix("::ffff:") if client_ip else None
        now = time.monotonic()
        key = (ip, name)
        with self._seen_lock:
            last = seen.get(key)
            if last is not None and now - last < window_s:
                self.stats[counter] += 1
                return False
            self._remember(seen, key, now, window_s)
            return True

    @staticmethod
    def _remember(seen: dict[tuple[str | None, str], float], key: tuple[str | None, str], now: float,
                  window_s: float) -> None:
        """Records key at now, pruning the table beyond DEDUP_MAX_KEYS (caller holds _seen_lock)."""
        if len(seen) >= DEDUP_MAX_KEYS:
            cutoff = now - window_s
            for k in [k for k, v in seen.items() if v <= cutoff]:
                del seen[k]
            if len(seen) >= DEDUP_MAX_KEYS:  # all still inside the window: keep the newest half
                for k, _ in sorted(seen.items(), key=lambda kv: kv[1])[:len(seen) // 2]:
                    del seen[k]
        seen[key] = now

    def should_emit_observed(self, client_ip: str | None, matched: str, window_s: float = OBSERVED_DEDUP_S) -> bool:
        """Deduplicates observed AI/IDE events per (client_ip, matched_domain) within window_s."""
        return self._first_in_window(self._seen_observed, "deduped_observed", client_ip, matched, window_s)

    def should_emit_allowed(self, client_ip: str | None, host: str, window_s: float = ALLOWED_DEDUP_S) -> bool:
        """Deduplicates `log_urls` allowed SNI events per (client_ip, host) within window_s; a
        browser opens many TLS connections per site, each would be one event (I-PROXY-30)."""
        name = (host or "").strip().rstrip(".").lower()
        return self._first_in_window(self._seen_allowed, "deduped_allowed", client_ip, name, window_s)

    def should_emit_refused(self, client_ip: str | None, host: str | None, window_s: float = ALLOWLIST_DEDUP_S,
                            per_min: int = ALLOWLIST_MAX_PER_MIN) -> bool:
        """For an allowlist refusal (F135 Step 9): True for the first (client_ip, host) within window_s,
        unless the client already had per_min refusal events in the current minute. A repeat counts
        in deduped_allowlist; a capped one in capped_allowlist and is not remembered, so the host is
        logged once the minute is over and it is tried again. A known background host (State
        allowlist_quiet, Step 10) is never shipped, only counted in quiet_allowlist, and uses no cap."""
        ip = client_ip.removeprefix("::ffff:") if client_ip else None
        key = (ip, _host_name(host))
        quiet = bool(key[1]) and self.cache.state.is_allowlist_quiet(key[1])
        now = time.monotonic()
        with self._seen_lock:
            if quiet:
                self.stats["quiet_allowlist"] += 1
                return False
            last = self._seen_refused.get(key)
            if last is not None and now - last < window_s:
                self.stats["deduped_allowlist"] += 1
                return False
            start, n = self._refused_minute.get(ip, (now, 0))
            if now - start >= 60.0:
                start, n = now, 0
            if n >= per_min:
                self.stats["capped_allowlist"] += 1
                return False
            if ip not in self._refused_minute and len(self._refused_minute) >= DEDUP_MAX_KEYS:
                for k in [k for k, (t, _) in self._refused_minute.items() if now - t >= 60.0]:
                    del self._refused_minute[k]
            self._refused_minute[ip] = (start, n + 1)
            self._remember(self._seen_refused, key, now, window_s)
            return True

    def emit(self, **ev: Any) -> None:
        if isinstance(ev.get("client_ip"), str):
            ev["client_ip"] = ev["client_ip"].removeprefix("::ffff:")
        # host is the client's Host header or SNI: one over-long or unencodable value would get the
        # whole batch rejected by the CCC (host max:255), hiding other PCs' events (I-PROXY-11)
        for key, limit in (("host", EVENT_HOST_MAX), ("path", EVENT_PATH_MAX)):
            if key in ev:
                ev[key] = event_text(ev[key], limit)
        ev.setdefault("ts", int(time.time() * 1000))
        try:
            self.q.put_nowait(ev)
        except queue.Full:
            with self._seen_lock:
                self.stats["queue_full"] += 1

    def stop(self) -> None:
        self._stop.set()
        self._t.join(timeout=3)
        self.write_stats()

    @property
    def stats_path(self) -> pathlib.Path:
        return pathlib.Path(self.fallback).with_name("proxy-stats.json")

    def write_stats(self) -> None:
        """Writes the counters to proxy-stats.json (atomic, counts only, no hosts or IPs) and logs
        events dropped because the queue was full since the last write."""
        with self._seen_lock:
            snap = dict(self.stats)
        snap["queued"] = self.q.qsize()
        snap["updated_at"] = int(time.time())
        lost = snap["queue_full"] - self._logged_queue_full
        if lost > 0:
            log.warning("%d events dropped: event queue full (%d in total)", lost, snap["queue_full"])
            self._logged_queue_full = snap["queue_full"]
        f = self.stats_path
        try:
            f.parent.mkdir(parents=True, exist_ok=True)
            tmp = f.with_name(f.name + ".tmp")
            tmp.write_text(json.dumps(snap, indent=1, sort_keys=True) + "\n", encoding="utf-8")
            os.chmod(tmp, 0o644)
            tmp.replace(f)
        except OSError as e:
            log.warning("cannot write %s (%s)", f, e)

    def _run(self) -> None:
        next_purge = 0.0
        next_stats = time.monotonic() + STATS_INTERVAL_S
        while not self._stop.is_set():
            if time.monotonic() >= next_purge:
                self.purge_spill()
                next_purge = time.monotonic() + PURGE_INTERVAL_S
            if time.monotonic() >= next_stats:
                self.write_stats()
                next_stats = time.monotonic() + STATS_INTERVAL_S
            batch: list[dict[str, Any]] = []
            try:
                batch.append(self.q.get(timeout=1.0))
                while len(batch) < EVENT_BATCH_MAX:
                    batch.append(self.q.get_nowait())
            except queue.Empty:
                pass
            if batch:
                self._ship(batch)

    def token(self) -> str:
        env = os.environ.get(TOKEN_ENV, "").strip()
        if env:
            return env
        legacy = self.cache.state.events_token
        if not self._warned_token:
            self._warned_token = True
            if legacy:
                log.warning("%s is not set; using events_token from %s (older generator)", TOKEN_ENV, self.cache.path)
            else:
                log.warning("%s is not set; event shipping will be refused by the CCC", TOKEN_ENV)
        return legacy if isinstance(legacy, str) else ""

    def _post(self, batch: list[dict[str, Any]]) -> int | None:
        """POSTs one batch; the HTTP status, or None when the CCC could not be reached."""
        url, token = self.cache.state.events_url, self.token()
        if not url:
            return None
        req = urllib.request.Request(url, data=json.dumps({"events": batch}).encode(), method="POST",
                                     headers={"Content-Type": "application/json",
                                              "Authorization": f"Bearer {token}"})
        try:
            with urllib.request.urlopen(req, timeout=5) as r:
                return int(r.status)
        except urllib.error.HTTPError as e:
            return int(e.code)
        except Exception as e:  # noqa: BLE001 - network errors must never break the proxy
            log.warning("event shipping failed (%s)", e)
            return None

    def _send(self, batch: list[dict[str, Any]]) -> list[dict[str, Any]]:
        """Sends `batch`; returns the events still to keep (the CCC unreachable or failing). A batch
        refused as invalid (REJECTED_STATUS) is halved until the bad events are found; those are
        dropped and counted, the others are sent."""
        if not batch:
            return []
        status = self._post(batch)
        if status is not None and 200 <= status < 300:
            return []
        if status in REJECTED_STATUS:
            if len(batch) == 1:
                self.stats["rejected"] += 1
                # layer/action only: the log is not covered by the retention purge
                log.warning("CCC refused a %s/%s event (HTTP %s); dropped", batch[0].get("layer"),
                            batch[0].get("action"), status)
                return []
            mid = len(batch) // 2
            return self._send(batch[:mid]) + self._send(batch[mid:])
        if status is not None:
            log.warning("event shipping failed (HTTP %s)", status)
        return batch

    def _ship(self, batch: list[dict[str, Any]]) -> None:
        unsent = self._send(batch)
        if unsent:
            self._spill(unsent)
        elif self.cache.state.events_url:
            self.replay_spill()

    # spill file: only the shipper thread reads or writes it, so no lock is needed

    def _spill_files(self) -> list[pathlib.Path]:
        """Existing spill files, oldest first (.3, .2, .1, then the live file)."""
        live = pathlib.Path(self.fallback)
        names = [live.with_name(f"{live.name}.{i}") for i in range(SPILL_KEEP, 0, -1)] + [live]
        return [f for f in names if f.exists()]

    def _rotate(self) -> None:
        live = pathlib.Path(self.fallback)
        oldest = live.with_name(f"{live.name}.{SPILL_KEEP}")
        if oldest.exists():
            with oldest.open("rb") as fh:
                lost = sum(1 for _ in fh)
            self.stats["spill_lost"] += lost
            log.warning("spill files full; dropping %s (%d events)", oldest, lost)
            oldest.unlink()
        for i in range(SPILL_KEEP - 1, 0, -1):
            f = live.with_name(f"{live.name}.{i}")
            if f.exists():
                f.replace(live.with_name(f"{live.name}.{i + 1}"))
        live.replace(live.with_name(f"{live.name}.1"))

    def _spill(self, batch: list[dict[str, Any]]) -> None:
        live = pathlib.Path(self.fallback)
        log.warning("%d events kept in %s for replay", len(batch), live)
        try:
            live.parent.mkdir(parents=True, exist_ok=True)
            if live.exists() and live.stat().st_size >= SPILL_MAX_BYTES:
                self._rotate()
            with live.open("a", encoding="utf-8") as f:
                for ev in batch:
                    f.write(json.dumps(ev) + "\n")
            self.stats["spilled"] += len(batch)
        except OSError as e:
            log.warning("cannot write %s (%s); %d events lost", live, e, len(batch))
            self.stats["spill_lost"] += len(batch)

    def retention_days(self) -> int:
        return retention_days(self.cache.state.retention_days_raw)

    def _cutoff_ms(self) -> int:
        return int((time.time() - self.retention_days() * 86400) * 1000)

    def _read_spill(self, f: pathlib.Path, cutoff_ms: int) -> tuple[list[dict[str, Any]], int]:
        """The events in `f` still inside retention, and how many lines were dropped (expired,
        not JSON, or without an integer ts)."""
        keep: list[dict[str, Any]] = []
        dropped = 0
        for line in f.read_text(encoding="utf-8", errors="replace").splitlines():
            if not line.strip():
                continue
            try:
                ev = json.loads(line)
            except ValueError:
                dropped += 1
                continue
            ts = ev.get("ts") if isinstance(ev, dict) else None
            if not isinstance(ts, int) or isinstance(ts, bool) or ts < cutoff_ms:
                dropped += 1
                continue
            keep.append(ev)
        return keep, dropped

    def _rewrite(self, f: pathlib.Path, events: list[dict[str, Any]]) -> None:
        if not events:
            f.unlink(missing_ok=True)
            return
        tmp = f.with_name(f.name + ".tmp")
        tmp.write_text("".join(json.dumps(ev) + "\n" for ev in events), encoding="utf-8")
        tmp.replace(f)

    def purge_spill(self) -> int:
        """Deletes spilled events older than the retention period, also while the CCC stays
        unreachable (they would escape the CCC's retention purge otherwise). Returns how many."""
        cutoff_ms = self._cutoff_ms()
        purged = 0
        for f in self._spill_files():
            try:
                if f.stat().st_mtime * 1000 < cutoff_ms:  # last written before the cutoff: all expired
                    with f.open("rb") as fh:
                        n = sum(1 for _ in fh)
                    f.unlink()
                else:
                    keep, n = self._read_spill(f, cutoff_ms)
                    if n:
                        self._rewrite(f, keep)
            except OSError as e:
                log.warning("cannot purge %s (%s)", f, e)
                continue
            purged += n
        if purged:
            self.stats["purged"] += purged
            log.info("purged %d spilled events older than %d days", purged, self.retention_days())
        return purged

    def replay_spill(self, max_batches: int = REPLAY_MAX_BATCHES) -> int:
        """Re-sends spilled events, oldest file and oldest event first, in batches of at most
        EVENT_BATCH_MAX. Stops at the first batch the CCC does not take (it stays in the file, the
        next successful POST tries again) or after `max_batches`. Expired lines are dropped on the
        way. Returns how many events were delivered."""
        cutoff_ms = self._cutoff_ms()
        sent = 0
        batches = 0
        for f in self._spill_files():
            try:
                events, expired = self._read_spill(f, cutoff_ms)
            except OSError as e:
                log.warning("cannot read %s (%s)", f, e)
                return sent
            self.stats["purged"] += expired
            i = 0
            while i < len(events):
                if batches >= max_batches:
                    self._rewrite_quiet(f, events[i:])
                    return sent
                chunk = events[i:i + EVENT_BATCH_MAX]
                batches += 1
                unsent = self._send(chunk)
                if unsent:
                    self._rewrite_quiet(f, unsent + events[i + len(chunk):])
                    return sent
                sent += len(chunk)
                self.stats["replayed"] += len(chunk)
                i += len(chunk)
            self._rewrite_quiet(f, [])
        if sent:
            log.info("replayed %d spilled events", sent)
        return sent

    def _rewrite_quiet(self, f: pathlib.Path, events: list[dict[str, Any]]) -> None:
        try:
            self._rewrite(f, events)
        except OSError as e:
            log.warning("cannot rewrite %s (%s)", f, e)

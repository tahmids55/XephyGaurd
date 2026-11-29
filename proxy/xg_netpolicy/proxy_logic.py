"""Pure decision logic for the XephyGuard proxy addon (no mitmproxy imports, fully unit-testable)."""
from __future__ import annotations

import ipaddress
import json
import logging
import os
import pathlib
import queue
import re
import socket
import threading
import time
import urllib.request
from dataclasses import dataclass
from typing import Any

from .domains import DomainSet, PathRules
from .state import State

log = logging.getLogger("xg-proxy")

GOOGLE_HOST = re.compile(r"^(?:www\.|encrypted\.)?google\.[a-z]{2,6}(?:\.[a-z]{2})?$")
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


@dataclass
class TlsDecision:
    action: str               # "block" | "inspect" | "pass"
    category: str | None = None
    matched: str | None = None
    reason: str = ""


class PolicyCache:
    """Hot-reloads proxy.json (checked at most every `interval` seconds)."""

    def __init__(self, path: str | pathlib.Path, interval: float = 2.0):
        self.path = pathlib.Path(path)
        self.interval = interval
        self._mtime = 0.0
        self._checked = 0.0
        self.state = State()
        self._blocked: dict[str | None, DomainSet] = {}
        self._inspect = DomainSet()
        self._ai_doms = DomainSet()
        self._ide_doms = DomainSet()
        self._ai_paths = PathRules()
        self._ide_paths = PathRules()
        self._own: set[IPAddr] = set()
        self._own_checked = -OWN_ADDR_REFRESH
        self.reload(force=True)

    def reload(self, force: bool = False) -> None:
        now = time.monotonic()
        if not force and now - self._checked < self.interval:
            return
        self._checked = now
        try:
            m = self.path.stat().st_mtime
        except FileNotFoundError:
            return
        if not force and m == self._mtime:
            return
        try:
            self.state = State.from_dict(json.loads(self.path.read_text()))
        except (ValueError, json.JSONDecodeError) as e:
            log.error("proxy policy %s invalid, keeping previous: %s", self.path, e)
            return
        self._mtime = m
        self._blocked = {}
        self._inspect = DomainSet.of(self.state.inspect_hosts)
        self._ai_doms = DomainSet.of(self.state.categories.get("ai", []))
        self._ide_doms = DomainSet.of(self.state.categories.get("ide", []))
        self._ai_paths = PathRules.of(self.state.path_rules.get("ai", []))
        self._ide_paths = PathRules.of(self.state.path_rules.get("ide", []))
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
        group = self.state.group_of(client_ip)
        if group == "isolated":
            return TlsDecision("block", "isolated", sni, "PC is isolated")
        if not sni:
            if group == "test":
                return TlsDecision("block", "no_sni", None, "TLS without SNI is not allowed in Test mode")
            return TlsDecision("pass")
        hit = self.blocked(group).matches(sni)
        if hit:
            return TlsDecision("block", self.state.category_of(hit), hit, "domain blocklist")
        if (
            group in ("test", "block_ai")
            or (self.wants_google_rewrite(client_ip) and bool(GOOGLE_HOST.match(sni.lower())))
        ) and self._inspect.matches(sni):
            return TlsDecision("inspect", reason="selective inspection host")
        return TlsDecision("pass")

    def decide_http(self, client_ip: str | None, host: str, path: str) -> TlsDecision:
        """For plaintext HTTP and for inspected HTTPS requests."""
        self.reload()
        group = self.state.group_of(client_ip)
        if group == "isolated":
            return TlsDecision("block", "isolated", host, "PC is isolated")
        hit = self.blocked(group).matches(host)
        if hit:
            return TlsDecision("block", self.state.category_of(hit), hit, "domain blocklist")
        rule = self.state.path_rules_for_group(group).matches(host, path)
        if rule:
            return TlsDecision("block", "ai", rule, "path rule")
        return TlsDecision("pass")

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
            return group in ("test", "block_ai") and bool(self.state.google.get("force_udm14", False))
        return group in ("test", "block_ai") and bool(self.state.google.get("force_udm14", True))


def google_search_rewrite(host: str, path: str, query: list[tuple[str, str]]) -> list[tuple[str, str]] | None:
    """Returns a new query list with udm=14 ("Web" results, no AI Overview) or None if unchanged.

    - Only /search on google.<tld>.
    - Leaves other verticals alone (tbm=isch images, udm=2 images, ...), except udm=50 (AI Mode)
      which is forced to 14.
    """
    if not GOOGLE_HOST.match(host.lower()) or path.split("?", 1)[0] != "/search":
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


def hide_css(selectors: list[str], nonce: str = "") -> str:
    sel = ",".join(s for s in selectors if s and "<" not in s and "{" not in s)
    if not sel:
        return ""
    safe_nonce = re.sub(r"[^A-Za-z0-9+/=_-]", "", nonce or "")
    nonce_attr = f' nonce="{safe_nonce}"' if safe_nonce else ""
    return f'<style id="xephyguard"{nonce_attr}>{sel}{{display:none!important}}</style>'


def inject_css(html: str, selectors: list[str], nonce: str = "") -> str | None:
    eff_nonce = nonce or extract_nonce(html)
    css = hide_css(selectors, nonce=eff_nonce)
    if not css:
        return None
    idx = html.lower().find("</head>")
    if idx < 0:
        return None
    return html[:idx] + css + html[idx:]


def relax_style_csp(csp_value: str) -> str:
    """Allows injected inline fallback <style> under strict style-src CSP headers."""
    parts = [p.strip() for p in csp_value.split(";") if p.strip()]
    out = []
    for p in parts:
        tokens = p.split()
        directive = tokens[0].lower() if tokens else ""
        if directive in ("style-src", "style-src-elem"):
            # CSP ignores 'unsafe-inline' whenever any 'nonce-*' or 'sha*-*' token remains.
            kept = [t for t in tokens if not re.match(r"^'(?:nonce|sha256|sha384|sha512)-[^']+'$", t, re.I)]
            if "'unsafe-inline'" not in [t.lower() for t in kept]:
                kept.append("'unsafe-inline'")
            p = " ".join(kept)
        out.append(p)
    return "; ".join(out)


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


class EventShipper:
    """Batches network events and POSTs them to the CCC; falls back to a JSONL file."""

    def __init__(self, cache: PolicyCache, fallback: str = "/var/log/xephyguard/proxy-events.jsonl"):
        self.cache = cache
        self.fallback = fallback
        self.q: queue.Queue[dict[str, Any]] = queue.Queue(maxsize=50000)
        self._seen_lock = threading.Lock()
        self._seen_observed: dict[tuple[str | None, str], float] = {}
        self._stop = threading.Event()
        self._t = threading.Thread(target=self._run, daemon=True)
        self._t.start()

    def should_emit_observed(self, client_ip: str | None, matched: str, window_s: float = 30.0) -> bool:
        """Deduplicates observed AI/IDE events per (client_ip, matched_domain) within window_s."""
        ip = client_ip.removeprefix("::ffff:") if client_ip else None
        now = time.monotonic()
        key = (ip, matched)
        with self._seen_lock:
            last = self._seen_observed.get(key)
            if last is not None and now - last < window_s:
                return False
            if len(self._seen_observed) > 4096:
                cutoff = now - window_s
                self._seen_observed = {k: v for k, v in self._seen_observed.items() if v > cutoff}
            self._seen_observed[key] = now
            return True

    def emit(self, **ev: Any) -> None:
        if isinstance(ev.get("client_ip"), str):
            ev["client_ip"] = ev["client_ip"].removeprefix("::ffff:")
        ev.setdefault("ts", int(time.time() * 1000))
        try:
            self.q.put_nowait(ev)
        except queue.Full:
            pass

    def stop(self) -> None:
        self._stop.set()
        self._t.join(timeout=3)

    def _run(self) -> None:
        while not self._stop.is_set():
            batch: list[dict[str, Any]] = []
            try:
                batch.append(self.q.get(timeout=1.0))
                while len(batch) < 500:
                    batch.append(self.q.get_nowait())
            except queue.Empty:
                pass
            if batch:
                self._ship(batch)

    def _ship(self, batch: list[dict[str, Any]]) -> None:
        url, token = self.cache.state.events_url, self.cache.state.events_token
        if url:
            try:
                req = urllib.request.Request(url, data=json.dumps({"events": batch}).encode(), method="POST",
                                             headers={"Content-Type": "application/json",
                                                      "Authorization": f"Bearer {token}"})
                with urllib.request.urlopen(req, timeout=5) as r:
                    if 200 <= r.status < 300:
                        return
            except Exception as e:  # noqa: BLE001 - network errors must never break the proxy
                log.warning("event shipping failed (%s); writing to %s", e, self.fallback)
        try:
            os.makedirs(os.path.dirname(self.fallback), exist_ok=True)
            with open(self.fallback, "a") as f:
                for ev in batch:
                    f.write(json.dumps(ev) + "\n")
        except OSError:
            pass

"""mitmproxy addon implementing XephyGuard's proxy layers.

Run (transparent mode, gateway):
    mitmdump --mode transparent --listen-port 8080 --showhost \
             --set confdir=/var/lib/xephyguard/mitmproxy \
             -s /opt/xephyguard/proxy/addons/xephyguard_addon.py \
             --set xg_policy=/var/lib/xephyguard/net/proxy.json

Behaviour per TLS connection (decided at ClientHello, before any decryption):
  * blocked domain for this client's group  -> connection refused (SNI filter, no decryption)
  * selective-inspection host (e.g. Google search) for a restricted client -> intercepted
  * everything else -> passed through untouched (never decrypted)
"""
from __future__ import annotations

import asyncio
import ipaddress
import logging
import os
import socket
import sys

from mitmproxy import ctx, http, tls
from mitmproxy.proxy import server_hooks

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
from xg_netpolicy.proxy_logic import (  # noqa: E402
    ALLOWED_UPSTREAM_PORTS,
    GOOGLE_HOST,
    EventShipper,
    PolicyCache,
    block_page,
    google_search_rewrite,
    inject_css,
    relax_style_csp,
)

log = logging.getLogger("xephyguard")


class XephyGuard:
    def __init__(self) -> None:
        self.cache: PolicyCache | None = None
        self.events: EventShipper | None = None
        self.blocked_conns: set[str] = set()

    def load(self, loader) -> None:
        loader.add_option("xg_policy", str, "/var/lib/xephyguard/net/proxy.json", "XephyGuard proxy policy file")
        loader.add_option("xg_events_fallback", str, "/var/log/xephyguard/proxy-events.jsonl", "JSONL fallback")

    def configure(self, updated) -> None:
        if "xg_policy" in updated or self.cache is None:
            self.cache = PolicyCache(ctx.options.xg_policy)
            if self.events is None:
                self.events = EventShipper(self.cache, ctx.options.xg_events_fallback)

    def done(self) -> None:
        if self.events:
            self.events.stop()

    # ---------------------------------------------------------------- TLS (no decryption needed)
    def tls_clienthello(self, data: tls.ClientHelloData) -> None:
        assert self.cache and self.events
        client = data.context.client
        ip = client.peername[0] if client.peername else None
        sni = data.client_hello.sni
        d = self.cache.decide_tls(ip, sni)
        if d.action == "block":
            data.ignore_connection = True          # do not decrypt ...
            self.blocked_conns.add(client.id)      # ... and refuse the upstream connection below
            self.events.emit(client_ip=ip, host=sni or "", layer="sni", action="blocked", category=d.category,
                             matched=d.matched, reason=d.reason)
        elif d.action == "pass":
            data.ignore_connection = True
            if sni:
                ai_match = self.cache.match_ai_domain(sni)
                if ai_match:
                    if self.events.should_emit_observed(ip, ai_match[0]):
                        self.events.emit(client_ip=ip, host=sni, layer="sni", action="observed",
                                         category=ai_match[1], matched=ai_match[0])
                elif self.cache.state.log_urls.get("enabled"):
                    self.events.emit(client_ip=ip, host=sni, layer="sni", action="allowed")
        # "inspect": let mitmproxy intercept with the lab CA

    async def server_connect(self, data: server_hooks.ServerConnectionHookData) -> None:
        if data.client.id in self.blocked_conns:
            data.server.error = "blocked by XephyGuard"
            return
        assert self.cache
        # I-PROXY-1: no client may reach loopback, link-local or CCC-own services, or ports other than 80/443,
        # through the proxy (e.g. CONNECT 127.0.0.1:8953 to Unbound remote control).
        if not data.server.address:
            data.server.error = "blocked by XephyGuard: no destination"
            return
        host, port = str(data.server.address[0]), int(data.server.address[1])
        addrs: list[str] = []
        try:
            ipaddress.ip_address(host.split("%", 1)[0])
            addrs = [host]
        except ValueError:
            if port in ALLOWED_UPSTREAM_PORTS:  # never resolve for a port we refuse anyway
                try:
                    infos = await asyncio.get_running_loop().getaddrinfo(host, port, type=socket.SOCK_STREAM)
                    addrs = [str(i[4][0]) for i in infos]
                except (OSError, UnicodeError):
                    addrs = []
        reason = self.cache.upstream_refusal(addrs, port)
        if reason:
            ip = data.client.peername[0] if data.client.peername else None
            log.warning("refused upstream %r:%s for %r: %s", host[:253], port, ip, reason)
            data.server.error = f"blocked by XephyGuard: {reason}"
            return
        if addrs[0] != host:
            # Pin the checked address so mitmproxy does not resolve the name again (DNS rebinding).
            if data.server.sni is None:
                data.server.sni = host
            data.server.address = (addrs[0], port)

    def client_disconnected(self, client) -> None:
        self.blocked_conns.discard(client.id)

    # ------------------------------------------------- HTTP and inspected HTTPS requests/responses
    def request(self, flow: http.HTTPFlow) -> None:
        assert self.cache and self.events
        ip = flow.client_conn.peername[0] if flow.client_conn.peername else None
        host = flow.request.pretty_host
        path = flow.request.path
        d = self.cache.decide_http(ip, host, path)
        if d.action == "block":
            flow.response = http.Response.make(403, block_page(host, d.reason), {"Content-Type": "text/html; charset=utf-8"})
            self.events.emit(client_ip=ip, host=host, path=path.split("?", 1)[0][:256],
                             layer="http" if flow.request.scheme == "http" else "path", action="blocked",
                             category=d.category, matched=d.matched, reason=d.reason)
            return
        if self.cache.wants_google_rewrite(ip):
            clean_path = path.split("?", 1)[0]
            if GOOGLE_HOST.match(host.lower()) and clean_path.startswith("/async/folwr"):
                flow.response = http.Response.make(204, b"", {"Cache-Control": "no-store"})
                self.events.emit(client_ip=ip, host=host, path=clean_path[:256], layer="search-ai",
                                 action="blocked", category="search_ai")
                return
            new_q = google_search_rewrite(host, path, list(flow.request.query.items(multi=True)))
            if new_q is not None:
                flow.request.query.clear()
                for k, v in new_q:
                    flow.request.query.add(k, v)
                flow.metadata["xg_rewritten"] = True
                self.events.emit(client_ip=ip, host=host, path="/search", layer="search-ai", action="rewritten",
                                 category="search_ai")
        ai_match = self.cache.match_ai_domain(host) or self.cache.match_ai_path(host, path)
        if ai_match and self.events.should_emit_observed(ip, ai_match[0]):
            self.events.emit(client_ip=ip, host=host, path=path.split("?", 1)[0][:256],
                             layer="http" if flow.request.scheme == "http" else "path",
                             action="observed", category=ai_match[1], matched=ai_match[0])
        lu = self.cache.state.log_urls
        if lu.get("enabled") and not ai_match:
            p = flow.request.path if lu.get("query") else flow.request.path.split("?", 1)[0]
            self.events.emit(client_ip=ip, host=host, path=p[:512], layer="http", action="allowed")

    def response(self, flow: http.HTTPFlow) -> None:
        assert self.cache
        ip = flow.client_conn.peername[0] if flow.client_conn.peername else None
        if not self.cache.wants_google_rewrite(ip) or not flow.response:
            return
        ctype = flow.response.headers.get("content-type", "")
        if "text/html" not in ctype:
            return
        selectors = self.cache.state.google.get("hide_selectors", [])
        host = flow.request.pretty_host.lower()
        if selectors and (GOOGLE_HOST.match(host) or host.endswith("bing.com")):
            html = flow.response.get_text(strict=False) or ""
            new = inject_css(html, selectors)
            if new:
                flow.response.set_text(new)
                for hname in ("content-security-policy", "content-security-policy-report-only"):
                    if hname in flow.response.headers:
                        flow.response.headers[hname] = relax_style_csp(flow.response.headers[hname])
                if flow.metadata.get("xg_rewritten"):
                    flow.response.headers["Cache-Control"] = "no-store, private"


addons = [XephyGuard()]

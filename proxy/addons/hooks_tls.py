"""XephyGuard addon: TLS ClientHello decisions and upstream connection checks. Moved from xephyguard_addon.py."""
from __future__ import annotations

import asyncio
import ipaddress
import logging
import socket

from mitmproxy import tls
from mitmproxy.proxy import server_hooks

from xg_netpolicy.proxy_logic import ALLOWLIST_REFUSED, EventShipper, PolicyCache, refused_destination

log = logging.getLogger("xephyguard")


class TlsHooks:
    cache: PolicyCache | None
    events: EventShipper | None
    blocked_conns: set[str]
    live_conns: dict[str, tuple[str | None, str | None, str]]

    # ---------------------------------------------------------------- TLS (no decryption needed)
    def tls_clienthello(self, data: tls.ClientHelloData) -> None:
        """Always leaves a decision: an error anywhere below blocks the connection (fail closed,
        I-PROXY-15) instead of letting mitmproxy intercept it with no policy applied."""
        try:
            self._tls_clienthello(data)
        except Exception:
            log.exception("tls_clienthello failed, blocking the connection")
            data.ignore_connection = True
            self.blocked_conns.add(data.context.client.id)

    def _tls_clienthello(self, data: tls.ClientHelloData) -> None:
        assert self.cache and self.events
        client = data.context.client
        ip = client.peername[0] if client.peername else None
        sni = data.client_hello.sni
        d = self.cache.decide_tls(ip, sni)
        if d.action == "block":
            data.ignore_connection = True          # do not decrypt ...
            self.blocked_conns.add(client.id)      # ... and refuse the upstream connection below
            if d.category == "no_sni" and self.cache.state.allowlist_for(ip) is not None:
                # allowlist PC (owner 2026-12-01, Step 10): TLS without SNI (e.g. to a bare IP) is logged like
                # its other refusals: in a session, once per PC per 5 min, inside the per-PC cap
                if self.cache.records_refused(ip) and self.events.should_emit_refused(ip, ""):
                    self.events.emit(client_ip=ip, host="", layer="sni", action="blocked", category=d.category,
                                     reason=d.reason)
            elif d.category != ALLOWLIST_REFUSED:
                self.events.emit(client_ip=ip, host=sni or "", layer="sni", action="blocked", category=d.category,
                                 matched=d.matched, reason=d.reason)
            elif self.cache.records_refused(ip) and self.events.should_emit_refused(ip, sni):
                # not on the PC's allowlist (F135 Step 9): host and layer only, in a session, deduplicated
                self.events.emit(client_ip=ip, host=sni or "", layer="sni", action="blocked",
                                 category=ALLOWLIST_REFUSED, reason=d.reason)
        elif d.action == "pass":
            data.ignore_connection = True
            if sni:
                ai_match = self.cache.match_ai_domain(sni)
                if ai_match:
                    # only with log_urls on and in a session (I-PROXY-10)
                    if self.cache.records_observed(ip) and self.events.should_emit_observed(ip, ai_match[0]):
                        self.events.emit(client_ip=ip, host=sni, layer="sni", action="observed",
                                         category=ai_match[1], matched=ai_match[0])
                elif self.cache.records_allowed(ip) and self.events.should_emit_allowed(ip, sni):   # in a session only
                    self.events.emit(client_ip=ip, host=sni, layer="sni", action="allowed")
        # "inspect": let mitmproxy intercept with the lab CA
        if d.action in ("pass", "inspect"):
            self.live_conns[client.id] = (ip, sni, d.action)   # rechecked on a policy change (I-PROXY-22)

    async def server_connect(self, data: server_hooks.ServerConnectionHookData) -> None:
        if data.client.id in self.blocked_conns:
            data.server.error = "blocked by XephyGuard"
            return
        assert self.cache
        # allowlist PC (F135 Step 7): connect to the name that was checked (SNI, else the CONNECT authority
        # or the Host the request was rebound to), resolved below, never to the address the client chose
        if data.server.address:
            ip = data.client.peername[0] if data.client.peername else None
            name, refused = self.cache.allowlist_upstream(ip, data.server.sni or data.client.sni,
                                                          data.server.address[0])
            if refused:
                # no event: the name was already refused (and logged) at the ClientHello, CONNECT or request;
                # what is left here is a raw non-TLS connection to a bare IP (transparent mode)
                data.server.error = f"blocked by XephyGuard: {refused}"
                return
            if name:
                data.server.address = (name, data.server.address[1])
        why = await self._refused_upstream(data.server)
        if why:
            data.server.error = f"blocked by XephyGuard: {why}"
            ip = data.client.peername[0] if data.client.peername else None
            log.warning("refused upstream %s for %s: %s", data.server.address, ip, why)

    async def _refused_upstream(self, server) -> str | None:
        """Destination check for every client (I-PROXY-1). Hostnames are resolved here and the
        connection is pinned to the checked address, so a later lookup cannot point elsewhere."""
        if not server.address:
            return "no destination"
        host, port = server.address[0], server.address[1]
        # ccc_ip from the policy plus every address of this host's interfaces
        own = tuple(str(a) for a in self.cache.own_addresses())
        if why := refused_destination(host, port, own):
            return why
        try:
            ipaddress.ip_address(host.strip("[]").split("%", 1)[0])
            return None
        except ValueError:
            pass
        try:
            infos = await asyncio.get_running_loop().getaddrinfo(host, port, type=socket.SOCK_STREAM)
        except (OSError, UnicodeError) as e:  # UnicodeError: name that IDNA cannot encode
            return f"cannot resolve {host}: {e}"
        addrs = [i[4][0] for i in infos]
        for a in addrs:
            if why := refused_destination(a, port, own):
                return f"{host} resolves to {why}"
        if not addrs:
            return f"cannot resolve {host}"
        if server.sni is None:
            server.sni = host
        server.address = (addrs[0], port)
        return None

    def client_disconnected(self, client) -> None:
        self.blocked_conns.discard(client.id)
        self.live_conns.pop(client.id, None)

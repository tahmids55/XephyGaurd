# F66. nftables gateway rules (REMOVED)

- **Component:** proxy
- **Area:** 12. Network enforcement (DNS, proxy)
- **Source:** [docs/FEATURES.md](../../FEATURES.md) (status legend, roles, `S/` = `server/app/`, `A/` = `agent/`)

- **What:** forwarded lab traffic, redirected HTTP(S) to the proxy, blocked DoH/DoT IPs, QUIC and VPN ports, and gave
  Test, isolated and allowlist PCs no forwarded egress, with the CCC as the lab's two-NIC router.
- **Planned:** removed with gateway mode (plan `docs/plan/remove-gateway.md`): `proxy/nftables/xephyguard.nft`, the
  netpolicy nft sets, conntrack flushes, nft `health.json` and `vpn_ports` are gone. It never ran on a real
  gateway. The code is kept unchanged on branch `with-gateway`. A CCC that still has
  `/etc/nftables.d/xephyguard.nft`: `xephyguard-ccc doctor` flags it, `update` refuses, and re-running install.sh
  unloads it ([F112](../ccc-deploy/F112-docker-compose-stack-and-installer.md), [F113](../ccc-deploy/F113-xephyguard-ccc-admin-cli.md)).

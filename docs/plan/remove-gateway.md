# Plan: remove gateway mode (proxy_only becomes the only network mode)

Approved by the owner on 2026-12-06 (DECISIONS #42). Gateway mode (the CCC as the lab's router: two NICs,
nftables forwarding/DNAT, transparent proxy, conntrack flushes, agent DNS pinned to the CCC) was never run on a
real two-NIC host. It is kept unchanged on branch **`with-gateway`** (pushed to origin, cut from `improve` at
2385916). `improve`/`main` keep only `proxy_only`: browsers reach mitmproxy through the PAC, the agent's
network lock backs it up, and `xephyguard-proxy-only.nft` limits the CCC's DNS/proxy ports to the lab subnet.

Rules: one component per step, lint + tests of that component after each step, nothing else changes.
Shared parts stay: Unbound views, mitmproxy addon, PAC (F71), agent network lock, `xephyguard-proxy-only.nft`,
`XG_LAN_IF` (the lab card, used by discovery on a one-card CCC too).

| Step | Component | Change |
|---|---|---|
| S0 | docs | this plan, DECISIONS #42 |
| S1 | server | `network_mode` is always `proxy_only`: config default, Settings / setup wizard / install validation, a migration that rewrites a stored `gateway` setting, no gateway text in views; health check for netpolicy's nft `health.json` removed; `vpn_ports` no longer sent in state.json; tests |
| S2 | proxy | delete `proxy/nftables/xephyguard.nft`; xg_netpolicy drops nft set generation, resolver sets, live-set resync, conntrack flush and nft health; state.py ignores `lan_if`, `wan_if`, `network_mode`, `vpn_ports` from older servers; `data/network/proxy.yaml` loses `vpn_ports`; CI nft check of `xephyguard.nft` removed; tests |
| S3 | ccc-deploy | install.sh: no two-NIC / gateway questions, `XG_WAN_IF` gone, only the proxy-only nft table; xephyguard-ccc doctor/update: no gateway branch; proxy entrypoint always `regular` mode; compose default `XG_NETWORK_MODE` removed; shell lint |
| S4 | agent | `proxy_mode == "gateway"` no longer pins lab DNS to the CCC (`set_lab_dns("")` keeps restoring the system DNS); tests |
| S5 | eval | red-team `--net-mode gateway` and gateway-only scenarios removed; tally keeps reporting the mode string; tests |
| S6 | new_setup_scripts | setup scripts lose the gateway mode and WAN card options |
| S7 | docs | FEATURES F64 (proxy-only mode) and F66 (removed, see `with-gateway`), feature pages, README, SETUP_CCC, RUNNING_THE_SERVER, DEVELOPMENT, LAB_ASSISTANT_GUIDE, guide_setup.md, THREAT_MODEL; `--net-mode` gone from EVALUATION, F119 (FEATURES + page), plan/allowlist-redteam.md, plan/allowlist.md |

Start a new chat with: "Continue docs/plan/remove-gateway.md from the first step not marked done."

Done: S0, S1, S2, S3, S4, S5, S6, S7. Plan complete.

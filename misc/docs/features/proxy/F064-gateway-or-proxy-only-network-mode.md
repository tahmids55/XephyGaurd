# F64. Proxy-only network mode

- **Component:** proxy (also: server, ccc-deploy)
- **Area:** 12. Network enforcement (DNS, proxy)
- **Source:** [docs/FEATURES.md](../../FEATURES.md) (status legend, roles, `S/` = `server/app/`, `A/` = `agent/`)

- **What:** the CCC is a proxy reached by PAC (`proxy_only`), the only network mode: browsers on lab PCs send web
  traffic to mitmproxy through the PAC ([F71](../server/F071-proxy-auto-config-pac.md)), the agent's network lock ([F27](../server/F027-start-stop-and-switch-a-session.md)) backs it up during a session, and the
  lab router hands out the CCC as DNS. Gateway mode (the CCC as the lab's two-NIC router) was removed (DECISIONS #42,
  [F66](F066-nftables-gateway-rules.md)); it is kept unchanged on branch `with-gateway`.
  mitmproxy (regular 8080 for the PAC, transparent 8085 for what the lab router forwards) and Unbound (53) listen on
  `XG_CCC_IP` (Unbound also on 127.0.0.1), never `0.0.0.0`, and mitmproxy runs with `block_global=true`, so clients
  with a public address are refused (a lab on a public subnet needs that changed). install.sh loads
  `proxy/nftables/xephyguard-proxy-only.nft` (table `inet xephyguard_input`): 53/8080/8085 answer only
  `XG_LAB_SUBNET` and loopback (ccc-deploy Step 3, I-CCC-4). The CCC does not forward packets (no IP forwarding,
  I-CCC-29).
  state.json and the agent policy still carry `network_mode` / `proxy_mode` = `proxy_only` (older proxies and the
  agent's PAC and lock read it); there is no setting, installer question or `XG_NETWORK_MODE` for it.
  xg_netpolicy ignores `network_mode`, `lan_if`, `wan_if`, `doh_ips` and `vpn_ports` from an older server
  (`gateway_fields_from_an_older_server_are_ignored`).
- **Trigger:** always on.
- **Code:** `NetworkPolicyWriter`, `PolicyService`, `proxy/xg_netpolicy/generate.py`, `misc/ccc-deploy/docker/proxy-entrypoint.sh`.
  The `--watch` loop survives any error in one iteration (invalid document, OSError, failed tool): it logs and counts it and keeps the previous configuration (`watch_survives_*`).
  A group IP or `google.udm14_clients` entry that is not an IPv4 address in `lab_subnet` (IPv6, a second NIC, not a string) is dropped with a warning and the rest of the document is used (`state_skips_bad_group_entries_and_keeps_the_rest`, `watch_applies_document_with_one_bad_ip`); wrong types (a group that is not a list) and a bad `ccc_ip`/`lab_subnet` still reject it.
  Every field is type-checked (I-PROXY-19): `version`/`proxy_port`/`agent_port` integers (not bool), `ccc_ip`/`lab_subnet` strings (an integer IP such as `"lab_subnet": 3232238080` is rejected), `events_url`/`events_token` strings or null, `always_block`/`inspect_hosts` lists of strings, `categories`/`path_rules`/`group_categories` objects of string lists (an empty `[]`, which PHP writes for an empty map, reads as `{}`), `groups`/`google`/`log_urls` objects; a wrong type rejects the document. `ccc_ip` and `lab_subnet` are rendered as `ipaddress` prints them (`state_type_checks_every_field`, `state_renders_canonical_addresses_and_reads_php_empty_arrays`).
  Groups are made disjoint (I-PROXY-28): an IP listed in several groups is kept only in the first of exempt, isolated, allowlist, test, block_ai (**exempt wins**), with a warning and an entry in `skipped`; a repeat within one group is kept once. So Unbound views and the proxy treat that PC the same way. The server puts each PC in one group, so this only happens when two PC records share an IP (e.g. a stale DHCP address) or the document is edited by hand (`state_makes_groups_disjoint_exempt_wins`, `dns_and_proxy_agree_on_an_ip_in_two_groups`).
- **Status:** partly working (tests pass; proxy_only run on the VM and the Windows 11 trials (DECISIONS #42), not yet in a real lab).
- **Test:** 1. `curl --cacert ca.crt https://<ccc>/proxy.pac` returns a PAC pointing at the CCC.

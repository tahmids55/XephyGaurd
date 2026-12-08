# Allowlist mode (F135)

What: a second network mode next to the blocklist. In a session whose profile picks one or more **allowlist
templates**, a student PC reaches **only** the CCC and the domains in those templates; every other host is refused.
A template is a named set of allowed domains (e.g. "Python documentation"). Instructor request 2026-12-01.

Status: **planned**, DECISIONS #40 **approved by the owner 2026-12-01** (with the open-decision answers and the
contract below). Steps 1-9 (tables, seed templates, seed import, admin pages, profile picker, state-document fields, proxy parsing, Unbound views, proxy host check, gateway set and proxy_only lock, UI / notice / ETHICS / refusal logging) are done; DNS, the proxy and the egress rules enforce an allowlist, staff and students see it; Step 10 (red team, live run) is partly done: the red-team cases are written and checked at unit level and through a real mitmproxy, the lab runs are procedures ([allowlist-redteam.md](allowlist-redteam.md)). Before allowlist mode the only network path was the blocklist:
`data/blocklists/*.txt` → `blocklist_entries` → `NetworkPolicyWriter` (state document) → `proxy/xg_netpolicy`
(Unbound, nftables, mitmproxy).

## Decisions (approved with #40; the steps below follow them)
1. **The profile picks the templates.** `profiles.network.allowlist = {"templates": ["python-docs", ...]}`; empty or
   missing = no allowlist (today's behaviour). A session-PC override profile picks its own. No per-session picker in v1.
2. **Blocklist wins on conflict.** For an allowlist PC a host is reachable only if it is allowed **and** not blocked by
   the profile's block categories or `always_block` (DoH). Allowing `google.com` does not open `gemini.google.com`
   while AI is blocked.
3. **Domain + subdomain matching, no path rules in v1.** `docs.python.org` allows `docs.python.org` and
   `*.docs.python.org`, not `python.org`. IP and `host/path` entries are refused with a reason
   (`AllowlistService::normalize`). Path rules would need TLS interception of every allowed host (ETHICS.md, "decrypts
   only the search hosts"), so they wait for a separate decision.
4. **Test and Practice only.** Allowed in profiles of mode `test` and `practice`, and only while a session runs
   (like blocking). Always-on never restricts the network.
5. **Templates list their own CDNs.** No shared "common CDN" template in v1: each template names the asset hosts its
   sites need, and prefers a site's own asset host over a general CDN (`data/allowlists/README.md`).

Decided 2026-12-01 (owner, with Step 8): refused hosts of allowlist PCs are logged as option (c) of the Step 7 note
(`blocked` events, category `allowlist`, with the host, deduplicated per PC and host, only in a session), built in
Step 9 together with ETHICS.md (row 22 already allows host names in Test and blocking Practice, but an allowlist refuses
far more hosts, incl. OS background traffic) and a notice text that says so. Built in Step 9 (see there).
Decided 2026-12-01 (owner, with Step 10): **OS services stay refused** (option (a): no built-in set, no
`os-services` template; time sync, updates and connectivity checks wait until the session ends) and **known
background hosts are not logged** (option (e)): the proxy counts an allowlist refusal of a host in
`data/network/proxy.yaml` `allowlist_quiet_hosts` (OS, browser and IDE services a student would not type) in
`proxy-stats.json` `quiet_allowlist` instead of shipping a `blocked` event; every other refused host is logged as
before. **Domain fronting** through a passed-through allowed host on a CDN that serves other customers (Fastly:
python-docs, web-dev-mdn) is **accepted** and noted on those templates (option (a); decrypting allowed hosts or
offline docs may come later). **`no_sni` refusals of an allowlist PC** follow its allowlist logging: only in a
session, once per PC per 5 minutes, inside the 30/min cap (Test PCs unchanged). Options and evidence:
[allowlist-redteam.md](allowlist-redteam.md).

## State-document contract (server → proxy/xg_netpolicy, used from Step 4)
Three new fields in the state document `NetworkPolicyWriter` writes. All existing fields keep their meaning.

```json
{
  "groups": {"test": [], "block_ai": [], "isolated": [], "exempt": [], "allowlist": ["10.0.0.21", "10.0.0.22"]},
  "allowlists": {"p7": ["docs.python.org"], "p9": []},
  "allowlist_clients": {"p7": ["10.0.0.21"], "p9": ["10.0.0.22"]},
  "group_categories": {"test": [...], "block_ai": [...], "allowlist": ["ai", "ide"]}
}
```

- `groups.allowlist`: IPs of PCs in a running session whose effective profile picks at least one template.
  Group precedence (State._disjoint): `exempt`, `isolated`, `allowlist`, `test`, `block_ai`.
- `allowlists {key: [domains]}`: one key per distinct allowed set (the union of the enabled entries of the profile's
  templates, normalized, sorted, deduplicated). The key is an opaque string (`p<profile id>` in v1); the proxy must not
  read meaning into it.
- `allowlist_clients {key: [ips]}`: which PCs use which set. Every IP in `groups.allowlist` is in exactly one key.
- `group_categories.allowlist`: the blocklist categories that still apply to allowlist PCs (open decision 2).
- `allowlist_quiet: [domains]` (Step 10): hosts whose allowlist refusals the proxy counts instead of logging (known OS
  and browser services, from `data/network/proxy.yaml`). Written only while an allowlist PC exists; missing or not a
  list = every refusal is logged. It never allows anything.
- The CCC (`ccc_ip` and the names the CCC serves, e.g. the LMS) is always reachable for an allowlist PC; templates
  never need to list it.
- **Missing fields = today's behaviour.** A document without `groups.allowlist`, `allowlists` and
  `allowlist_clients` (an older server) is read exactly as now.
- **Fail closed.** An IP in `groups.allowlist` with no key in `allowlist_clients`, a key with no list in `allowlists`,
  or a list that is not a list of strings, gets **nothing** but the CCC (as `exam-lms-only`). A bad entry inside a list
  is skipped with a warning; the rest of the list is used. An empty list `[]` is valid and means "CCC only".

## Steps (one commit each)
- [x] 1 docs + data + server: this plan, DECISIONS #40 (proposed), FEATURES F135 (planned); `data/allowlists/*.yaml`
  seed templates (exam-lms-only, cpp-reference, python-docs, java-docs, web-dev-mdn) + README; migration
  `allowlist_templates` / `allowlist_entries`, models, `AllowlistService` (normalize, seed import, staff add / toggle /
  remove that mark a template `edited`), Bootstrap import, RetentionRegistry KEPT; `AllowlistTest`. No proxy, agent or
  state-document change.
- [x] 2 server UI: template pages (list, view, create, rename, add / toggle / remove domain, import a list), admin only,
  audit rows; changes mark the template edited.
  Done 2026-12-01. `AllowlistController` + `resources/views/allowlists/{index,show}`; menu Plan → Allowlists, rail
  (globe icon), command palette. Slug fixed at creation (profiles will refer to it). Every change is audited in the
  same transaction as the write (`allowlist.create` / `.update` / `.add` / `.import` / `.toggle` / `.delete`); a refused
  or duplicate add writes nothing and leaves the template unedited. Import: one domain per line, `#` comments,
  hosts-file lines; refused lines reported with line number and reason (first 20). At most 1000 domains per template
  (`AllowlistService::MAX_ENTRIES`). No template delete yet: profiles will reference templates by slug (Step 3), so
  deleting needs that check first. Net state is not rewritten (nothing reads templates until Step 4). Pages only
  rendered in tests (`AllowlistUiTest`, CSP check in `UiRegressionTest`), not looked at in a browser.
- [x] 3 server: profile editor picks templates (`network.allowlist.templates`, only for test / practice profiles,
  slugs must exist); `PolicyService` unchanged for the agent; tests.
  Done 2026-12-01. Profiles page: an "Allowlist" group with one checkbox per template (name, enabled domain count),
  shown for Test and Practice profiles (and for an Always-on one that still has ticks, with a warning), plus a "not
  enforced yet" note. `ProfileController::saveProfile` stores the slugs sorted and de-duplicated, omits the field when
  none are ticked, refuses unknown slugs (`Unknown allowlist template "x".`) and any ticks on an `always_on` profile
  (also when a profile with ticks is switched to Always-on). The form sends `allowlist_form=1`; a request without it
  keeps the stored ticks, so older forms and scripts never drop them. The `profile.save` audit row carries
  `allowlist_templates`. Built-in profiles have none; Bootstrap neither adds nor removes one. `Profile::allowlistTemplates()`
  reads the field; `PolicyService` does not (agent policy and version unchanged). Template delete
  (`DELETE /allowlists/{slug}`, admin, audit `allowlist.template_delete` with the domains): refused for built-in templates
  (owner 2026-12-01: the seed import would bring them back) and while a profile picks the template (names the profiles);
  the template page shows "Used by". Tests: `ProfileAllowlistTest`. Not looked at in a browser.
- [x] 4 server: `NetworkPolicyWriter` writes `groups.allowlist`, `allowlists`, `allowlist_clients`,
  `group_categories.allowlist` per the contract; a profile whose templates were deleted gives `[]` (fail closed);
  net state is rewritten when a template changes; tests. CROSS: proxy reads it from Step 5.
  Done 2026-12-01. `NetworkPolicyWriter::allowlists()`: a PC is an allowlist PC when it is in a running session and its
  effective profile (session profile or per-PC override) has mode test / practice and picks at least one template;
  checked before `exempt` (an override profile with templates but no block categories restricts, it does not exempt).
  Key `p<profile id>`; list = union of the enabled entries of the picked templates, re-normalized with
  `AllowlistService::normalize` (a stored entry it refuses is skipped with a log warning), sorted, de-duplicated; a
  missing template or one with no enabled entry adds nothing, so such a profile gets `[]`. `group_categories.allowlist`
  = union of those profiles' `block_categories` (decision 2); `always_block` (`doh`) is not repeated there, the proxy
  adds it to every group already (`State.blocked_domains_for_group`). Precedence as `State._disjoint`: an IP already
  exempt or isolated is left out, an allowlist IP is removed from test / block_ai, an IP shared by two PC rows keeps
  the key of the lower PC id. Allowlist PCs that block a category count for `google.force_udm14` as test / block_ai
  PCs do (so moving a class onto an allowlist does not switch udm14 off). **The four new keys are written only while
  an allowlist PC exists** (absent, not empty, otherwise): a lab without one gets the Step-3 document unchanged
  (test pins the key list and compares the JSON), and missing already means "no allowlist" in the contract. One
  extra query for all templates (query-count test now includes allowlist PCs, still ≤ 7). `AllowlistController`
  rewrites the state after every change (create, rename, add, import, toggle, remove, template delete); profile save
  already did. Tests: `AllowlistNetStateTest`, `NetworkPolicyWriterTest`. **Gap until Step 5:** today's proxy
  ignores `groups.allowlist` (not in `GROUP_PRECEDENCE`), so an allowlist PC gets no network blocking at all, not even
  its AI categories; Steps 5-8 should land before any deployment with an allowlist profile in use.
- [x] 5 proxy: `xg_netpolicy.state` parses and validates the new fields (missing = today, fail closed, precedence);
  tests with server-shaped documents.
  Done 2026-12-01. `GROUPS` gains `allowlist`, `GROUP_PRECEDENCE` = exempt, isolated, allowlist, test, block_ai
  (`_disjoint`, `group_of`); `groups.allowlist` IPs are checked like the other groups. New `State.allowlists` /
  `State.allowlist_clients` (None = not in the document) and `State.allowlist_for(ip)`: None = not an allowlist PC,
  else the allowed `DomainSet` (subdomains match), **empty = CCC only**. A document without the allowlist fields gives
  exactly the State it gave before (no `groups.allowlist` key is added; `BASE_GROUPS` are the four that always exist).
  Fail closed (the PC stays in `groups.allowlist` with an empty set, warning in `skipped`): an IP with no key, a key
  with no list, a list that is not a list, an IP under two keys (its other keys' PCs keep their lists). A client IP
  that `groups.allowlist` does not list is added to it (restricted) and precedence decides (exempt / isolated still
  win). Bad entries inside a list are skipped: non-strings and anything that is not a plain domain name (a scheme,
  port, path or `*.` prefix is skipped, not trimmed, so a bad entry only allows less). `allowlists` /
  `allowlist_clients` that are not objects fail closed for every allowlist PC instead of rejecting the document
  (I-PROXY-19 rejects other wrong types): a rejected document keeps the last good one, in which the PCs of a
  just-started allowlist session may have had open internet. A wrong `groups.allowlist` or
  `group_categories.allowlist` type still rejects the document. Keys are opaque. `in_session`'s fallback counts
  allowlist PCs. Closing the Step 4 gap (owner-approved, same commit): `generate.py` puts allowlist PCs into the nft
  `test_clients` set (`NFT_SET_OF`; the installed ruleset has no `allowlist_clients` set and flushing a missing set
  would fail the whole `sets.nft`), so they get no forwarded egress, and their conntrack entries are flushed when they
  join; Unbound gets an `xg_allowlist` view (replaced in Step 6) (NXDOMAIN for `group_categories.allowlist` + `always_block`), written only
  while an allowlist PC exists; `proxy.json` carries the cleaned `allowlists` / `allowlist_clients` only when present;
  `proxy_logic` treats `allowlist` like `test` (TLS without SNI refused, selective inspection and path-rule hosts,
  udm14 rewrite). A lab without an allowlist PC gets byte-identical Unbound, nft and proxy files. Tests:
  `proxy/tests/test_allowlist_state.py`. **Still not enforced:** the allowed set is not used yet, so an allowlist PC
  reaches every non-blocked host through the proxy (Steps 6-8).
- [x] 6 proxy: Unbound view per allowlist key: answer only allowed names (and CCC names), refuse the rest; blocklist
  categories still win.
  Done 2026-12-01. `generate.allowlist_views` replaces the interim `xg_allowlist` view: **one view per distinct allowed
  set**, each allowlist PC mapped by `State.allowlist_for(ip)` (so Step 5's fail-closed rules decide the set), PCs of
  two keys with the same list share a view. View name `xg_allow_` + the first 12 hex digits of SHA-256 over the set's
  domains (sorted, `\n`-joined): the opaque key never reaches the config (a test uses a key with quotes, newlines,
  `view:` and `flush ruleset`). Zones per view (Unbound picks the most specific matching local-zone of the client's
  view): `"."` `always_refuse` (everything else REFUSED, as `xg_isolated`); each allowed domain `transparent` (no local
  data, so it and its subdomains are resolved normally, its parent is not); `always_nxdomain` for every
  `always_block` domain (DoH and the Firefox canary stay NXDOMAIN, as for all clients) and for every
  `group_categories.allowlist` domain inside or above an allowed one (decision 2: `google.com` allowed,
  `gemini.google.com` NXDOMAIN); an allowed domain at or under a blocked one is left out, because its more specific
  transparent zone would win over the block. Blocked names outside every allowed domain are REFUSED, not NXDOMAIN.
  `view-first: yes` as in the other views; since `"."` matches every name, the global zones are never consulted for
  these clients (a matching view zone ends Unbound's lookup, also a transparent one). An empty set (`[]`, no key,
  broken list, two keys) gets `"."` refuse plus the DoH zones only. **CCC names:** none needed. The CCC serves lab PCs
  by address only: `APP_URL=https://$CCC_IP` (install.sh: dashboard, LMS, downloads), PAC
  `https://<ccc_ip>/proxy.pac` (`PolicyService`), the LMS / dashboard websocket uses the page's host
  (`echo.js`, `lms/live.js`), the agent's `[ccc] host` is an address (installer or discovery); `proxy/dns/unbound.conf`
  and ccc-deploy define no local name (no `local-data`, no `server_name`). So nothing is missing from the state
  document and no server change was made; a test pins these four places, so whoever moves one of them to a name has to
  add it to the document and to the views. A lab without an allowlist PC gets a byte-identical file (test with the
  full expected text). Verified: a reader of the generated file with Unbound's zone rules (runs everywhere), and the
  real Unbound 1.19.2 (Ubuntu 24.04 package unpacked into a WSL user folder, no root, no Docker) answering queries
  sent from the PCs' addresses (127.0.10.x on loopback) with a stub upstream: allowed name and subdomain NOERROR and
  forwarded, parent / other names / other set REFUSED and never forwarded, blocklisted subdomain of an allowed domain
  and DoH NXDOMAIN, fail-closed PC REFUSED for everything; `unbound-checkconf` accepts the odd-key config and all five
  seed templates with the real blocklists (205 lines, ~5 ms). Tests: `proxy/tests/test_allowlist_unbound.py`; Step 5's
  Unbound assertion now checks the new view. **Still open (Steps 7-8):** DNS is the only allowlist layer. mitmproxy
  resolves with the CCC's own (unrestricted) view and still decides as for a Test PC, so a PC that reaches a host
  without the CCC resolver (proxy_only mode, where PCs use the school's DNS and the PAC proxy resolves; an IP it
  already knows; a hosts-file entry; a cached answer from before the session) still gets every non-blocked host
  through the proxy; nftables keeps allowlist PCs in `test_clients`.
- [x] 7 proxy: mitmproxy SNI / Host check for allowlist clients (passthrough only allowed, not blocked hosts; no new
  decryption); proxy_only PAC unchanged.
  Done 2026-12-01. `PolicyCache.allowlist_refusal(ip, host)`: for a PC with `State.allowlist_for(ip)` not None, a
  host is refused (`category="allowlist"`) unless it is on the set (subdomains match) or one of the CCC's own
  addresses (`own_addresses()`: `ccc_ip` plus this host's interfaces); an empty set allows only the CCC; an IP
  literal is refused unless it is the CCC. `decide_tls` checks it after the blocklist (a blocked host keeps its
  category and `blocked` event, decision 2) and before any inspection; `decide_http` after the blocklist and path
  rules. No-SNI is refused as for Test. An allowed host gets exactly the inspection, path rules and udm14 a Test PC
  gets (test compares the two). An inspected flow is checked on its SNI (ClientHello) and on each request's Host.
  `decide_connect` (new hook `http_connect`, regular mode = the proxy_only PAC path): 403 for an authority off the
  list; a blocklisted authority goes on to the ClientHello, which refuses it with its category; every other PC is
  untouched. **Upstream binding** (hooks changed because the check alone was bypassable): an SNI check does not
  decide where mitmproxy connects (transparent mode keeps the client's destination IP, regular mode the CONNECT
  authority), so a hosts-file entry or `curl --resolve` would have sent an allowed SNI to any server. For an
  allowlist PC `server_connect` now replaces the address with the checked name (`allowlist_upstream`: the SNI, else
  the CONNECT authority or the request's Host) and the existing resolve-check-pin (I-PROXY-1) resolves it at the
  CCC; a non-TLS connection to a bare IP is refused; `request` rebinds a plain or inspected request to the Host it
  checked (`flow.request.host = pretty_host`). Other PCs keep their old upstream. **Logging:** allowlist refusals
  ship no event (not `blocked`, no host); the plain-HTTP and CONNECT refusals still show the block page; blocklist
  hits of allowlist PCs are shipped as for Test PCs. Open decision below. **The CCC** never goes through the proxy:
  gateway nft redirects only `tcp dport {80,443} ip daddr != CCC_IP`, the PAC returns `DIRECT` for the CCC host and
  private addresses (both pinned by a test); if a CCC request did reach the proxy, the allowlist check lets it pass
  and I-PROXY-1 still refuses the proxy connecting to itself. Live connections the new policy refuses are closed
  (`recheck_live`, test). Verified: unit tests (`proxy/tests/test_allowlist_proxy.py`, mitmproxy test helpers for
  the hooks), and a real mitmproxy 12.3.1 (`mitmdump --mode regular`, the addon, `connection_strategy=lazy`) on
  Windows with 127.0.0.1 as an allowlist PC: allowed HTTPS and subdomain 200; off-list CONNECT 403; allowed CONNECT
  with an off-list SNI refused at TLS; AI and DoH refused at TLS with `blocked` events; IP literal 403; plain HTTP
  off-list 403; `Host: docs.python.org` on a request for example.com answered by python.org (rebound); no event for
  any allowlist refusal. Transparent mode was not run (no gateway, WSL has no network). Step 5's test
  "at least like Test PCs" now expects the stricter refusal for `www.google.com` / `huggingface.co` off the list.
  **Still open:** domain fronting on a shared CDN (an allowed SNI with another site's Host inside TLS) cannot be
  seen without decryption (Step 10 red team); Step 8 (nftables, session network lock, the PAC's `DIRECT` fallback
  for a Practice-mode allowlist PC, `PublicController::proxyPac` treats only `mode === 'test'` as strict).
  **Open decision (logging of refused hosts):** today a Test PC's blocked host ships a `blocked` event (client IP,
  host = SNI or Host, layer `sni` / `http` / `path`, category, matched rule, reason; for `http` / `path` also the
  path without query), stored as "Blocked website attempts (host name)" (ETHICS.md row 22: Practice "if blocking",
  Test ✓). Options for allowlist refusals: (a) nothing, as now; (b) counts only (per PC and session, no host) in
  `proxy-stats.json` / the heartbeat; (c) `blocked` events with category `allowlist` and the host, deduplicated per
  PC and host like `allowed`, only in a session, with a notice text that says the refused hosts include background
  traffic of the PC; (d) as (c) but only hosts typed in a browser (Host / CONNECT from a browser user agent), which
  is a heuristic. **Answered 2026-12-01 (owner): (c), built in Step 9** with ETHICS.md and the notice text; (a) until
  then.
- [x] 8 proxy: nftables (gateway) and the session network lock (proxy_only, DECISIONS #23): allowlist PCs get strict
  egress (only the CCC and the proxy path; QUIC, DoT, IP literals dropped).
  **2026-12-06:** the gateway part below was removed with gateway mode (DECISIONS #42, plan `remove-gateway.md`;
  kept on branch `with-gateway`); only the proxy_only lock remains.
  Done 2026-12-01. **Gateway:** `proxy/nftables/xephyguard.nft` declares `allowlist_clients` and drops its forwarded
  traffic both ways before the established accept, exactly like `test_clients` (a test checks that every
  `@test_clients` rule has an `@allowlist_clients` twin and that no rule exempts the set); DNS DNAT to the CCC and the
  80/443 redirect apply to it as to every non-isolated PC, so QUIC, DoT and other ports go nowhere and an IP literal
  on 80/443 reaches only the proxy, which refuses it (Step 7). `generate.py`: allowlist PCs go into
  `allowlist_clients`, not `test_clients` (`NFT_SET_OF` removed). **Existing CCCs:** install.sh renders the ruleset
  once and `xephyguard-ccc update` used to leave it alone, so a CCC installed before Step 8 has a table without the
  set, and flushing it would fail the whole `sets.nft` (checked: nft 1.0.9 says "No such file or directory"). So
  with `--apply` in gateway mode the watcher reads the live table (`live_sets`) before writing `sets.nft`: without
  the set, allowlist PCs go into `test_clients` (the Step 5-7 layout, same rules) with a log warning naming the fix;
  with it, into `allowlist_clients`. `xephyguard-ccc update` now re-renders the ruleset from `.env` (as install.sh),
  runs `nft -c`, installs and loads it only when it changed, and loads `sets.nft` / `resolver-sets.nft` again at
  once (the reload empties every set); netpolicy's resync then sees the new table, rewrites `sets.nft` for it and
  flushes every restricted PC's flows. `doctor` reports a table without the set. `allowlist_clients` lines are
  written only while an allowlist PC exists or the live set still has members (an ended session's PCs are removed),
  so a lab without an allowlist PC gets a byte-identical `sets.nft` (test with the full expected text, with no live
  table, an empty set and no set). `desired_sets` / `sets_out_of_sync` use the same live table, so the resync
  compares like with like. **Conntrack:** the watcher tracks `{ip: group}` for test / isolated / allowlist and flushes
  a PC that is new there or whose group changed (Test → allowlist, also on an old table where the nft set stays the
  same; also isolated ↔ test, which only adds a flush); `restricted_ips` counts allowlist PCs in both layouts.
  **proxy_only (owner-approved server change):** the lock is the agent's (`xephyguard_lock` nft table on Linux,
  firewall rule on Windows; `strict` drops every public destination except the CCC host, LAN stays reachable) and
  the server picks its level (`PolicyService::resolve`, from the session, default `observe`, `off` possible). Now an
  allowlist PC in a session gets `strict` whatever the session chose; no agent change. `Profile::picksAllowlist()`
  (Test / Practice profile with at least one template) is the one test `NetworkPolicyWriter`, `PolicyService` and
  `proxyPac` use; the PAC has no `DIRECT` fallback for an allowlist PC in a session, also in Practice. Only allowlist
  PCs get a new policy version. Tests: `proxy/tests/test_allowlist_nft.py`, Step 5's nft assertion moved to the own
  set, `test_config_check.py` (`nft -c` of ruleset + generated sets with an allowlist PC; its ruleset helper now fills
  the ports install.sh fixes, so the existing check works too), `AllowlistNetworkLockTest`. Verified: `nft -c -f`
  with nftables 1.0.9 in WSL inside `unshare -rn` (no root, no Docker); PHP feature tests run on Windows (PHP 8.3).
  **Not verified:** a real gateway (rules, update reload, conntrack flush), the agent's `strict` lock on a lab PC in
  an allowlist session; `xephyguard-ccc` only `bash -n` (no shellcheck here). **Left for Steps 9-10:** the sessions
  page still shows the session's own lock for allowlist PCs; refusal logging (c); `strict` drops only public
  destinations and depends on a running agent.
- [x] 9 server + docs: session page and lab map show "allowlist: <templates>" (and that its PCs are `strict` in
  proxy_only); student notice names the allowed sites; refusal logging (c) (proxy event, server ingest, report row);
  ETHICS.md, THREAT_MODEL.md, FEATURES F135 status.
  Done 2026-12-01. **Refusal logging (c):** the hooks ship an allowlist refusal as `blocked` with
  `category: allowlist`, the host and the layer: `sni` (ClientHello), `http` (Host of a plain or inspected request)
  or the new `connect` (CONNECT authority, proxy_only, 403); no `path`, no `matched`; `reason` is sent and dropped by
  the CCC as for every event. Only for a PC in a session (`PolicyCache.records_refused` = `State.in_session`; it does
  not need `log_urls`). Dedup per PC and host (normalized, whatever the layer) in its own table like `allowed`, but
  5 minutes instead of 1, plus a **per-PC cap** of 30 events a minute (`EventShipper.should_emit_refused`,
  `ALLOWLIST_DEDUP_S`, `ALLOWLIST_MAX_PER_MIN`): the per-host dedup does not bound a PC that tries many names
  (sharded CDN hosts, random subdomains, a script), so the cap bounds one PC to 1800 events an hour; suppressed ones
  are counted in `proxy-stats.json` (`deduped_allowlist`, `capped_allowlist`, no host) and the health check shows
  them; a capped host is not remembered, so it is logged when tried again later. Blocklist hits of allowlist PCs keep
  their category and event; other PCs ship exactly as before (tests). The upstream refusal in `server_connect` ships
  nothing (its names were already refused and logged at the ClientHello / CONNECT / request; what is left is a raw
  non-TLS connection to a bare IP). **Volume:** in gateway mode Unbound REFUSES every name off the list, so most
  background traffic never opens a connection to the proxy; events come from names a PC already had an address for
  (cache from before the session, hard-coded IPs, hosts file) and are few. In proxy_only every program that uses the
  system proxy or the PAC (browsers' own services such as update, safe browsing, sync, telemetry; Windows WinINet /
  WinHTTP services that follow the proxy setting) sends CONNECTs that are refused and logged; a guess for an idle
  Windows PC with a browser open is 10-40 distinct refused hosts in the first minutes and a few new ones an hour,
  each at most 12 times an hour, so roughly 100-500 events per PC per hour at worst, ~10-20k for a 40-PC lab in a
  2-hour session; not measured (Step 10 records the real numbers per template). The cap makes the worst case
  bounded (30 per PC per minute). **Server:** ingest already accepted it (`category` is a free string ≤ 24, `layer`
  ≤ 16; only listed fields are stored, DECISIONS #27); no alert (as other `blocked` events); the tile line says
  "Not on allowlist: <host>". The PC inspector's All traffic lists them as "Not on allowlist"; the session report
  splits them from "Blocked connections" into its own "Not on the allowlist" table with a note that they include
  background traffic and never count in a score; `ScoreSession`'s summary `blocked_attempts` excludes them and
  `allowlist_refusals` counts them; analysis `blocked_attempts` (up to 15 points) excludes them, so an allowlist
  session does not raise every student's score. **UI:** `AllowlistLabels::forSession` (effective profile per session
  PC, `Profile::picksAllowlist`, template names in pick order, a missing slug shown as the slug) feeds the sessions
  page ("allowlist: <names>", "N PCs on an allowlist by override", per override row "allowlist: …" or "no allowlist
  (override)"; in proxy_only "always on network lock strict … does not loosen them", next to the lock control
  "Allowlist PCs stay strict", in the start dialog a hint, and setting off / observe says "PCs on an allowlist stay
  on strict.") and the lab map (header chips; a seat whose override differs from the session shows its allowlist;
  inspector chip; tiles and `/lab/feed` carry `allowlist`, `allowlist_override`). Past sessions show none (the
  profile may have changed since). **Notice:** `NoticeText::allowlistSentence` is appended to the agent's
  `notice_text` of an allowlist PC in a session (template names, other sites refused, refused names recorded incl.
  background traffic); `AllowlistTemplate` now invalidates cached policies, so a rename reaches the PCs. `/notice`
  gets a table row on blocked websites and, while a session runs, "Allowed websites in this session" with each
  template's enabled domains (≤ 40, else the count; `AllowlistLabels::forNotice`). ETHICS.md row and Transparency,
  THREAT_MODEL row 53, PROTOCOL (layer `connect`, the table row and dedup / cap), FEATURES F23 / F24 / F27 / F33 /
  F49 / F98 / F135. No agent change (the notice text is already shown as sent). Tests:
  `proxy/tests/test_allowlist_proxy.py` (event shape, dedup across layers, no event outside a session, blocklist
  category kept, other PCs unchanged, dedup window and cap; Step 7's "ships no event" test replaced),
  `AllowlistVisibilityTest` (ingest, inspector, report, agent notice, `/notice`, sessions page, lab map, feed),
  analysis `test_allowlist_refusals_are_not_blocked_attempts`. Pages rendered in tests only, not looked at in a
  browser; no live proxy or lab run.
- [ ] 10 eval: red-team cases (other domain, IP literal, DoH / DoT, QUIC, CDN host of an allowed site, blocklisted
  subdomain of an allowed domain) and a live run on a lab PC per template; record the refused hosts each template
  still needs.
  **Partly done 2026-12-01** (details, procedures and findings: [allowlist-redteam.md](allowlist-redteam.md)).
  **Cases:** `eval/scenarios/allowlist.yaml`, 21 cases (`session: allowlist`): other domain (by name and with a
  known address), IP literals (HTTPS, HTTP, direct, other ports), DoH by name / with a known address / by IP, DoT,
  plain DNS to a public resolver, QUIC, an allowed name pointed elsewhere (`--resolve`, Host header, hosts file),
  a LAN relay (manual), a CDN host of an allowed site, a blocklisted subdomain of an allowed domain (by name and
  address), domain fronting on a passed-through and on an inspected host. Each states, per network mode, the
  expected result (`blocked_if`), the stopping layer (`stops`) and the CCC event (`ccc_event`, `expect`); the
  gateway case is the top level, `modes.proxy_only` overrides it. **Harness** (`redteam.py`): `modes` per network
  mode (`--net-mode`, default the mode the CCC reports; since 2026-12-06 only `modes.proxy_only` is applied and
  `--net-mode` is gone, DECISIONS #42), `@PROXY@` (`--proxy`, the PAC path), and with
  `session: allowlist` the preflight wants a Test or Practice session whose PC is on an allowlist. **Server (F106):**
  `/api/internal/eval/results` returns `allowlist` (the PC's template slugs in a session, else null) and
  `network_mode`, and takes `category` (then up to 20000 events instead of 500) for the live-run tally.
  **Ran:** `proxy/tests/test_allowlist_redteam.py` checks every case and mode either at unit level (Unbound view
  reader, nft ruleset text, `PolicyCache`, the hooks and the exact event against the case's `expect`) or names it
  lab-only (the agent's `strict` lock, hosts file, LAN relay, the CDN's answer to fronting); its DNS cases also
  against the real Unbound 1.19.2 in WSL; a real mitmdump 12.3.1 in regular mode on Windows with the addon and a fake
  CCC: every proxy-path case refused with the expected event (gateway SNI cases through `--connect-to`), an allowed
  name pointed elsewhere reached the allowed host. **Findings:** domain fronting through Fastly works (SNI
  docs.python.org / developer.mozilla.org, Host of another Fastly customer: pypi.org, raw.githubusercontent.com,
  reddit.com; no AI chat site tried is on Fastly; Cloudflare and Akamai refused); one event per PC and host per 5 min
  across layers; `no_sni` refusals are neither deduplicated nor capped; a LAN relay is not stopped (DECISIONS #23);
  cppreference.com is on Cloudflare (ECH would be refused on its outer SNI). **Live-run tools:**
  `eval/harness/allowlist_tally.py` (fetches a session's `allowlist` events; reports events per PC-hour, cap
  windows, `deduped_allowlist` / `capped_allowlist` deltas, refused hosts sorted into site / background / check) and
  `eval/allowlist_background.yaml` (known OS, browser, telemetry, analytics, CDN and IDE hosts). Tests:
  `eval/tests/test_harness.py` (allowlist cases, `for_mode`, preflight, net mode, `@PROXY@`),
  `eval/tests/test_allowlist_tally.py`, `EvalResultsTest`. **Not done (procedures A and B):** any case on a lab PC
  or gateway (transparent mode, nft, the agent's lock), the live run of the five seed templates, the measured
  refusal volume and cap hits; no seed template changed (additions need the live run and the owner); the OS
  services, fronting and `no_sni` questions were asked (decided below).
  **Decisions applied (owner 2026-12-01, follow-up commit):** OS services stay refused; known background hosts
  (`data/network/proxy.yaml` `allowlist_quiet_hosts`, 62 hosts, each also in `eval/allowlist_background.yaml` with a
  class os / browser / telemetry / tool, a test checks it; search engines, sign-in pages and vendor sites are left
  out so they stay logged) reach the proxy as a new state-document field `allowlist_quiet` (written only while an
  allowlist PC exists, `NetworkSeed::SIGNATURE_KEYS`, not a setting); `State.is_allowlist_quiet`,
  `EventShipper.should_emit_refused` counts them in `quiet_allowlist` before the dedup and the cap (they use none of
  the 30/min), the health check shows "N background refusals not logged", the tally reports the delta. Missing
  field (older server) = every refusal logged; not a list = every refusal logged, with a warning. `no_sni` of an
  allowlist PC goes through `should_emit_refused(ip, "")` (one key per PC). Fronting accepted: python-docs and
  web-dev-mdn say so in a comment and in their staff-visible description (the seed import updates unedited
  templates), the README has a CDN / fronting column and its status is current. Tests:
  `proxy/tests/test_allowlist_proxy.py` (quiet hosts refused, counted, not shipped, no cap use, Test PC unchanged;
  parsing and proxy.json; `no_sni` dedup / session / Test PC unchanged), `eval/tests/test_allowlist_tally.py` (the
  quiet list is background only), `AllowlistNetStateTest`, `HealthChecksTest`.

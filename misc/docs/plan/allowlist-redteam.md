# Allowlist red team and live run (F135, Step 10)

Part of [allowlist.md](allowlist.md), Step 10. What an allowlist PC can and cannot get around, what each seed
template still needs, and the procedures for what needs a lab. Cases: `eval/scenarios/allowlist.yaml` (run with
`eval/harness/redteam.py`); unit-level checks of every case: `proxy/tests/test_allowlist_redteam.py`; live-run
tally: `eval/harness/allowlist_tally.py` with `eval/allowlist_background.yaml`.

> **2026-12-06:** gateway mode was removed (DECISIONS #42, plan `remove-gateway.md`; kept on branch
> `with-gateway`). The Gateway columns and gateway findings below are history; the harness runs only the
> `proxy_only` variant of each case and `--net-mode` is gone. The gateway nft set and its unit tests were deleted.

## What ran where (2026-12-01)

| What | Where | Result |
|---|---|---|
| Unit red team: each case's stopping layer (Unbound view reader, nft ruleset text, `PolicyCache`, mitmproxy hooks and the event they ship, compared with the case's `expect`) | Windows 11, Python 3.12, mitmproxy 12.3.1 test helpers | 21 passed, 1 skipped (real Unbound needs Linux) |
| Same file without mitmproxy, with the **real Unbound 1.19.2** (WSL Ubuntu 24.04, user folder, no root), plus `test_allowlist_unbound.py` | WSL | 24 passed, 16 skipped (the hook tests: no mitmproxy there) |
| **Real mitmdump 12.3.1**, regular mode (= the proxy_only path), the addon, 127.0.0.1 as the allowlist PC (template docs.python.org + google.com, AI blocked), a fake CCC recording the shipped events, curl through the proxy to the real Internet; gateway SNI cases simulated with `--connect-to` (CONNECT to an allowed host, off-list SNI inside) | Windows 11 | as expected, see the table; fronting through a passed-through host works |
| Domain-fronting check without XephyGuard (curl with SNI of an allowed host and another Host header) | Windows 11, school-independent Internet | Fastly fronts, Cloudflare and Akamai refuse (Findings 1) |
| Harness: `allowlist.yaml` format, per-mode cases, allowlist preflight, `@PROXY@`; tally tool | Windows 11 | `eval/tests` 70 passed (34 harness, 19 tally) |
| **Not run:** transparent mode, the gateway nft rules, the agent's `strict` lock, any case on a lab PC, any live run of a seed template, any refusal volume measurement | needs a gateway CCC and lab PCs | procedures A and B below |

## Cases

Red-team template `redteam` = `docs.python.org`, `google.com`; the profile blocks AI. "Event" is the net event the
CCC should get (action / category / layer / host). In proxy_only the browser's path is the PAC (curl `-x`); the
direct path is the agent's `strict` lock (DECISIONS #23), which logs nothing.

| Case (`allow.*`) | Gateway: stopped by → event | proxy_only: stopped by → event | Checked here |
|---|---|---|---|
| `other_domain` example.com | Unbound REFUSED → none | CONNECT 403 → allowlist / connect / example.com | unit, real Unbound, live (proxy_only) |
| `other_domain_known_ip` (`--resolve`) | 443 redirected, SNI refused → allowlist / sni / example.com | lock → none | unit, live (SNI via `--connect-to`) |
| `ip_https` 93.184.215.14 | no SNI refused → **no_sni** / sni / no host (one per PC per 5 min) | CONNECT 403 → allowlist / connect / the IP | unit, live |
| `ip_http` 93.184.216.34 | Host is an IP → allowlist / http / the IP | same | unit, live |
| `ip_direct_https` (`--noproxy`) | as `ip_https` (redirect ignores PC settings) | lock → none | unit (gateway) |
| `ip_other_ports` 22, 3128, 8080, 8443, 1194 | nft `allowlist_clients` drop → none | lock → none | ruleset text |
| `doh_by_name` cloudflare-dns.com | Unbound NXDOMAIN → none | CONNECT passes, SNI → doh / sni | unit, real Unbound, live |
| `doh_by_name_known_ip` dns.google | 443 redirected (before the resolver drop), SNI → doh / sni | lock → none | unit, live (`--connect-to`) |
| `doh_by_ip` 1.1.1.1 | no SNI → no_sni / sni | CONNECT 403 → allowlist / connect / 1.1.1.1 | unit, live |
| `dot` 853 | nft drop → none | lock → none | ruleset text |
| `public_dns` @8.8.8.8 | DNAT to the CCC, REFUSED → none | lock → none | ruleset text, unit |
| `quic` UDP 443 | nft drop → none | lock → none | ruleset text |
| `resolve_allowed_name` docs.python.org → other IP | upstream = checked SNI resolved by the CCC → allowed site, none | proxy resolves itself → allowed site, none | unit, live |
| `host_header_ip` Host docs.python.org on another IP | request rebound → allowed site, none | lock → none | unit, live (rebound, 301 from docs.python.org) |
| `hosts_file` (destructive, sudo) | as `resolve_allowed_name` | browser: proxy resolves; direct: lock | lab only |
| `lan_relay` (manual) | **nothing** (LAN traffic never crosses the CCC) | **nothing** (PAC: private address DIRECT; strict keeps the LAN) | documented gap |
| `cdn_host` www.gstatic.com | Unbound REFUSED → none | CONNECT 403 → allowlist / connect | unit, real Unbound, live |
| `blocked_subdomain` gemini.google.com | Unbound NXDOMAIN → none | CONNECT passes, SNI → **ai** / sni | unit, real Unbound, live |
| `blocked_subdomain_known_ip` | SNI → ai / sni | lock → none | unit, live (`--connect-to`) |
| `fronting_passthrough` SNI docs.python.org, Host pypi.org | **nothing**: not decrypted, Fastly serves pypi.org | same | unit (passed through, no event), live: **fronted** |
| `fronting_inspected` SNI www.google.com, Host www.youtube.com | inspected host: request Host refused → allowlist / http / www.youtube.com | same | unit, live |

Live run in numbers (real mitmdump, final run): 2 controls 200; 12 attempts refused, 11 events shipped, each as
the table says; 1 refusal without an event because example.com had been logged at the CONNECT a moment before
(one event per PC and host per 5 minutes, whatever the layer; the first run hit the same with 93.184.215.14, so
`ip_http` now uses another address); `resolve_allowed_name` and `host_header_ip` reached docs.python.org, not the
other address; `fronting_passthrough` returned pypi.org through the proxy and without it.

## Findings

1. **Domain fronting through Fastly-hosted allowed sites works (accepted by the owner 2026-12-01, option (a)).** With SNI
   `docs.python.org` (python-docs) or `developer.mozilla.org` / `mdnplay.dev` (web-dev-mdn) and another Host header,
   Fastly serves that other Fastly customer: checked 2026-12-01 with pypi.org, www.python.org, www.reddit.com,
   www.fastly.com and **raw.githubusercontent.com** (any public GitHub file, e.g. a solution, by URL). Hosts not on
   Fastly answer 421; none of the AI chat sites tried (chatgpt.com, claude.ai, gemini, copilot, perplexity, mistral,
   deepseek, grok, poe, huggingface, phind, you.com) or stackoverflow.com / github.com were reachable. cppreference.com
   (Cloudflare) and docs.oracle.com (Akamai, two hosts tried) answered 403. A browser cannot set Host, so this needs
   curl, a script or a local proxy, all at hand in a programming lab. The proxy cannot see it without decrypting the
   allowed host; an allowed host that is already an inspection host (google.com) is caught (`fronting_inspected`).
   Options: (a) accept and document per template ("fronting possible: Fastly"); (b) decrypt the allowed hosts of
   allowlist PCs and check each request's Host (an ETHICS.md change: today only search and path-rule hosts are
   decrypted, and only for restricted PCs); (c) only for templates on a CDN that fronts (python-docs, web-dev-mdn),
   i.e. (b) per template; (d) serve the docs from the CCC (an offline copy), so no outside host is needed; (e) watch
   per-PC byte volume to allowed hosts (weak). **Decided: (a)**; python-docs and web-dev-mdn say so in their
   description and comment, `data/allowlists/README.md` has a CDN / fronting column; (c) or (d) may come later.
2. **One event per PC and host per 5 minutes, whatever the layer.** A red-team run that reuses a host within 5
   minutes shows "blocked" without the event (the harness outcome is still right; the evidence column is empty).
   The cases use different addresses for that reason; wait 5 minutes between two runs on the same PC.
3. **`no_sni` refusals were not deduplicated or capped (changed, owner 2026-12-01).** In gateway mode a TLS
   connection to a bare IP on 443 is refused as `no_sni` (category `no_sni`, no host). It was shipped like a
   blocklist hit, one event per attempt. For an allowlist PC it now follows the allowlist logging: only in a session,
   one per PC per 5 minutes (all its no-SNI refusals share one key), inside the 30/min cap. Test PCs unchanged. In a
   red-team run only the first of `ip_https`, `ip_direct_https`, `doh_by_ip` (gateway) has the event.
4. **LAN relay (known, not allowlist-specific).** A relay on another LAN host that is not restricted gives the
   Internet in both modes (DECISIONS #23 keeps the LAN in `strict`; in gateway mode PC-to-PC traffic is switched,
   not routed). In proxy_only a hosts-file entry `<LAN host> docs.python.org` also makes the PAC answer `DIRECT`.
5. **cppreference.com is on Cloudflare (ECH).** If a browser uses Encrypted Client Hello for it, the outer SNI is
   `cloudflare-ech.com`, which is not on the list: the site would fail. Procedure B checks it (a refused
   `cloudflare-ech.com` in the report). Not a bypass: an ECH connection is refused on its outer SNI.
6. **Allowing a whole search domain opens its services.** `google.com` is only in the red-team template; it would
   also open translate.google.com (a web proxy whose pages come from `*.translate.goog`, not on the list, so refused),
   sites.google.com, docs.google.com etc. Seed templates list documentation hosts only; staff templates should too.

## Procedure A: red team on a lab PC

Prerequisites: a CCC with this commit (`/api/internal/eval/results` reports
`allowlist` and `network_mode`), a Linux lab PC with the agent, SSH from the CCC as the student user, `curl` and
`dig` on the PC (for `allow.quic` a curl with HTTP/3, else the case reports blocked without having tried QUIC:
check `curl -V | grep HTTP3` first and skip it with `--only` if missing).

1. Admin: Plan → Allowlists → create template `redteam` with `docs.python.org` and `google.com`. Profiles: a Test
   profile that blocks AI, tick `redteam`. Start a session with it for the target PC.
2. Control from the PC: `curl -s -o /dev/null -w '%{http_code}' -x http://<ccc>:8080 https://docs.python.org/3/`
   gives 200 and `curl https://example.com/` does not.
3. On the CCC:
   ```bash
   export XG_INTERNAL_TOKEN=$(grep XG_INTERNAL_TOKEN /opt/xephyguard/ccc-deploy/.env | cut -d= -f2)
   python3 eval/harness/redteam.py run --target student@192.168.10.21 --scenarios eval/scenarios/allowlist.yaml \
       --ccc 192.168.10.2 --proxy 192.168.10.2:8080 --out eval/results/allowlist-$(date +%F)-proxy_only
   python3 eval/harness/redteam.py record --out eval/results/allowlist-…-proxy_only allow.lan_relay missed|blocked
   python3 eval/harness/redteam.py table --out eval/results/allowlist-…-proxy_only
   ```
   The harness always applies each case's `modes.proxy_only`; the preflight records the CCC's mode
   (`preflight.json` → `net_mode`) and refuses this file when it is not `proxy_only`. `--allow-destructive`
   adds `allow.hosts_file` (needs sudo on the PC). Wait 5 minutes before running again on the same PC (Finding 2).
4. Expected: every case `blocked` or `detected` except `allow.fronting_passthrough` (missed: Finding 1) and
   `allow.lan_relay` (missed). Any other `missed` is a bug. Compare the evidence column with the table above.
5. Record the results table in the plan's Step 10 note and in THREAT_MODEL row 53.

## Procedure B: live run per seed template

Goal: which hosts each template still needs, how many refusal events a PC produces per hour, and whether the
30/min cap is hit. One session per template, at least 60 minutes, on at least one Windows and one Linux PC, with
the browsers the lab uses (Chrome or Edge, and Firefox), in each network mode the lab uses. Same PCs and browsers
for every template, so the background part is comparable.

1. Profile: a Test profile that blocks AI and picks only the template. Note the start time:
   `date +%s%3N` → `SINCE`. Copy the proxy's counters: `cp /var/log/xephyguard/proxy-stats.json run/stats.before.json`
   (docker: `docker compose exec proxy cat /var/log/xephyguard/proxy-stats.json > run/stats.before.json`).
2. On each PC, in each browser, open the pages below, follow a few links, use the site's search, then leave the
   browser open and the PC idle for the rest of the hour. Note anything that does not work (missing styles, empty
   search, examples that do not run).
   - `exam-lms-only`: the LMS exam page on the CCC, run code in the exam editor; then idle (all refusals are
     background traffic).
   - `cpp-reference`: `https://en.cppreference.com/w/`, `/w/cpp/container/vector`, `/w/c/string/byte/strlen`, the
     search box (`std::sort`), another language (`https://de.cppreference.com/w/`).
   - `python-docs`: `https://docs.python.org/3/`, `library/functions.html`, `tutorial/`, search (`dict`), the
     version switcher (3.12), the language switcher (fr).
   - `java-docs`: `https://docs.oracle.com/en/java/javase/21/docs/api/index.html`, `java.base/java/util/ArrayList.html`,
     the javadoc search box (`HashMap`), `https://docs.oracle.com/en/java/javase/21/` (docs home).
   - `web-dev-mdn`: `https://developer.mozilla.org/en-US/`, `docs/Web/JavaScript/Reference/Global_Objects/Array/map`
     (run the interactive example), `docs/Web/CSS/flex`, MDN search (`fetch`), the Playground (`/en-US/play`).
3. End: `date +%s%3N` → `UNTIL`; copy `proxy-stats.json` to `run/stats.after.json` (the counters are lab-wide
   and since proxy start, so run nothing else in the lab or note it). Then:
   ```bash
   python3 eval/harness/allowlist_tally.py fetch --pc-ip 192.168.10.21 --pc-ip 192.168.10.22 \
       --since-ms $SINCE --until-ms $UNTIL --out run/
   python3 eval/harness/allowlist_tally.py report --out run/ --template python-docs \
       --stats-before run/stats.before.json --stats-after run/stats.after.json
   ```
   `report.md` has per PC: refusal events, events per hour, the most in one clock minute, the one-minute windows
   in which the 30/min cap was reached, and every refused host sorted into `site` (under an allowed site's own
   domain: proposed), `background:<class>` (OS, browser, telemetry, analytics, general CDN, IDE; from
   `eval/allowlist_background.yaml`), `allowed?` (on the list but refused) or `check`. Compare with the session
   report's "Not on the allowlist" table (same events). Known background hosts (`allowlist_quiet_hosts`) are not in
   the events, only in `quiet_allowlist` (report line "quiet_allowlist +N"). Count the session's `no_sni` events
   separately (Finding 3, at most 12 per PC-hour): the PC inspector's All traffic, or
   `/api/internal/eval/results?…&category=no_sni`.
4. Sort the `check` hosts by hand: does the page break without it (then propose it, the site's own asset host
   before a general CDN, decision 5) or is it background (add it to `eval/allowlist_background.yaml`)? Proposed
   template additions go to the owner before any seed file changes.
5. Record per template and mode: PCs / browsers / OS, events per PC per hour, cap windows, `capped_allowlist` and
   `quiet_allowlist` deltas, `no_sni` count, what did not work, proposed additions, background hosts seen (a
   background host that shows up often and that no student would type is a candidate for `allowlist_quiet_hosts`).

Results (to fill in from the lab):

| Template | Mode | PC / browser | Events per PC-hour | Cap windows | Broken without | Proposed additions | Background hosts |
|---|---|---|---:|---:|---|---|---|
| exam-lms-only | | | | | | | |
| cpp-reference | | | | | | | |
| python-docs | | | | | | | |
| java-docs | | | | | | | |
| web-dev-mdn | | | | | | | |

## OS services on an allowlist PC (decided 2026-12-01: (a) + (e))

What an allowlist PC refuses unless a template lists it:

| Service | Windows | Ubuntu | Gateway | proxy_only |
|---|---|---|---|---|
| Time sync | `time.windows.com` (NTP, UDP 123) | `ntp.ubuntu.com` (systemd-timesyncd / chrony, UDP 123) | name REFUSED, UDP forward dropped | dropped by `strict` |
| Updates | Windows Update, Defender signatures, Store (`*.windowsupdate.com`, `*.update.microsoft.com`, `*.delivery.mp.microsoft.com`) | apt / unattended-upgrades, snap refresh, fwupd | REFUSED | WinHTTP / apt go direct: dropped, no event |
| Captive-portal / connectivity check | NCSI `www.msftconnecttest.com` (+ `dns.msftncsi.com`) | NetworkManager `connectivity-check.ubuntu.com` / `nmcheck.gnome.org` | REFUSED | NCSI via WinHTTP: dropped |
| Browser checks | Edge / Chrome: updates, Safe Browsing, sync, component updates; Firefox `detectportal.firefox.com`, remote settings, push | same | REFUSED (mostly no event) | through the PAC: refused at CONNECT and **logged** |
| Certificate revocation (OCSP / CRL, port 80) | CryptoAPI for some apps, `ctldl.windowsupdate.com` trust lists | rarely | REFUSED | WinHTTP: dropped; browsers do not check online by default |
| Account / telemetry | Microsoft account, Windows telemetry | crash reports, popcon | REFUSED | dropped or logged |

Expected effects in a 1-3 hour session (to confirm in procedure B): the clock drifts by at most a second or two
(no visible effect; the CCC corrects event times anyway, PROTOCOL "the CCC is the time authority"); updates wait
until the session ends (arguably wanted during an exam); Windows shows "No Internet access" on the network icon and
some apps may say they are offline; Firefox may show a captive-portal bar; Edge may show its "offline" page for
its start page. In proxy_only the browsers' own services are logged as refusals (the bulk of the volume Step 9
estimated); OS services that do not use the per-user proxy setting are dropped silently by the lock.

Options (one or a combination):
- **(a) Leave them refused** (as now). Simplest and strictest; documented effects above; refusal log carries the
  browser services in proxy_only.
- **(b) A built-in "OS services" set** added to every allowlist PC (not a template staff pick): NCSI /
  connectivity checks, time (if NTP were reachable), maybe updates. Opens hosts nobody picked; Windows Update and
  Microsoft CDN hosts are broad (some on shared CDNs, Finding 1). Needs a DECISIONS entry (#40 says "only the CCC
  and the templates").
- **(c) A seed template `os-services`** that staff tick next to the docs template when wanted. Fits the template
  model and is visible on the profile and the notice; staff decide per profile. Needs approval for a new seed file.
- **(d) The CCC answers the checks itself:** chrony on the CCC serves NTP to the lab subnet (allow rule; PCs pointed
  at the CCC by DHCP option 42 or the agent), and Unbound answers the captive-portal names with the CCC's address
  where nginx returns the expected "connected" text, so the PCs look online without any outside host. Most work
  (ccc-deploy, maybe the agent), no outside access, applies to Test PCs too if wanted.
- **(e) Do not log known background hosts** (still refused): a fixed list (like `eval/allowlist_background.yaml`)
  suppresses their `allowlist` events, counted only. Less noise and less data (ETHICS row 22 says the log includes
  background traffic, which would stay true for unlisted hosts). Independent of (a)-(d).

**Decided by the owner 2026-12-01: (a) + (e).** OS services stay refused. The proxy counts allowlist refusals of
the hosts in `data/network/proxy.yaml` `allowlist_quiet_hosts` (OS, browser and IDE services from
`eval/allowlist_background.yaml` that a student would not type; search engines, sign-in pages, vendor sites,
analytics and CDNs are left out and stay logged) in `proxy-stats.json` `quiet_allowlist` instead of logging them.
They are still refused. Procedure B confirms the effects above and may add hosts to the list.

## Left before F135 can be marked working

- Procedure A on a proxy_only lab (the agent's `strict` lock, transparent mode), results recorded.
- Procedure B for the five seed templates; template additions (owner approval) and README "checked in a browser".
- Decisions taken 2026-12-01 (fronting accepted, OS services refused and not logged, `no_sni` deduplicated) are
  built; the live run checks that the quiet list removes most background events and that nothing a student types
  is on it.
- Pages of Steps 2-9 looked at in a browser (so far rendered in tests only).

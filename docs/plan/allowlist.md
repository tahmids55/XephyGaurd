# Allowlist mode (F135)

What: a second network mode next to the blocklist. In a session whose profile picks one or more **allowlist
templates**, a student PC reaches **only** the CCC and the domains in those templates; every other host is refused.
A template is a named set of allowed domains (e.g. "Python documentation"). Instructor request 2026-12-01.

Status: **planned**, DECISIONS #40 **approved by the owner 2026-12-01** (with the open-decision answers and the
contract below). Steps 1-4 (tables, seed templates, seed import, admin pages, profile picker, state-document fields) are done; nothing enforces an allowlist yet. Today XephyGuard has only the blocklist path:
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

Not decided yet (later steps ask): whether refused hosts of allowlist PCs are logged as "blocked website attempts"
(ETHICS.md row 22 already allows host names in Test and blocking Practice, but an allowlist refuses far more hosts,
incl. OS background traffic; the notice text must say so), and what an allowlist PC does about OS services (time sync,
updates, captive-portal checks), which are refused unless a template lists them.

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
- [ ] 5 proxy: `xg_netpolicy.state` parses and validates the new fields (missing = today, fail closed, precedence);
  tests with server-shaped documents.
- [ ] 6 proxy: Unbound view per allowlist key: answer only allowed names (and CCC names), refuse the rest; blocklist
  categories still win.
- [ ] 7 proxy: mitmproxy SNI / Host check for allowlist clients (passthrough only allowed, not blocked hosts; no new
  decryption); proxy_only PAC unchanged.
- [ ] 8 proxy: nftables (gateway) and the session network lock (proxy_only, DECISIONS #23): allowlist PCs get strict
  egress (only the CCC and the proxy path; QUIC, DoT, IP literals dropped).
- [ ] 9 server + docs: session page and lab map show "allowlist: <templates>"; student notice names the allowed sites;
  ETHICS.md (refused-host logging, open question above), THREAT_MODEL.md, FEATURES F135 status.
- [ ] 10 eval: red-team cases (other domain, IP literal, DoH / DoT, QUIC, CDN host of an allowed site, blocklisted
  subdomain of an allowed domain) and a live run on a lab PC per template; record the refused hosts each template
  still needs.

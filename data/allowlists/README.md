# Allowlist templates

An **allowlist** PC reaches only the CCC and the domains of the template(s) its profile picks; every other
host is refused (plan: `docs/plan/allowlist.md`, DECISIONS #40, FEATURES F135). Status: **partly working**:
these files are imported into the `allowlist_templates` / `allowlist_entries` tables, edited under
Plan → Allowlists (admin) and picked on a Test or Practice profile; in a session the CCC's DNS, proxy and
egress rules enforce them (allowlist Steps 1-9). Not yet checked on a lab PC (Step 10, procedures in
`docs/plan/allowlist-redteam.md`).

One file per template:

```yaml
slug: python-docs              # unique, lower case, a-z 0-9 and '-', same as the file name
name: Python documentation     # shown to staff
description: >-                # one or two sentences
  The official Python documentation at docs.python.org.
domains:                       # may be empty: then only the CCC is reachable
  - docs.python.org
```

| File | Domains | Asset hosts checked | CDN, domain fronting (checked 2026-12-01) |
|---|---|---|---|
| `exam-lms-only.yaml` | none (CCC only) | n/a | n/a |
| `cpp-reference.yaml` | `cppreference.com` | yes: page HTML and scripts load only from `*.cppreference.com` | Cloudflare: refused (403) |
| `python-docs.yaml` | `docs.python.org` | yes: page HTML loads only from `docs.python.org` (plus `analytics.python.org`, left out) | Fastly: **works** (other Fastly sites with a tool that sets Host) |
| `java-docs.yaml` | `docs.oracle.com` | yes: javadoc page and the JDK 21 docs home load only from `docs.oracle.com` | Akamai: refused (403, two hosts tried) |
| `web-dev-mdn.yaml` | `developer.mozilla.org`, `mdnplay.dev` | partly: page HTML and its scripts load from `developer.mozilla.org`; `mdnplay.dev` is the playground host named in MDN's client script | Fastly: **works** |

Domain fronting: a request whose TLS name (SNI) is an allowed host but whose Host header inside TLS names
another site. The proxy checks the SNI without decrypting, so it cannot see the Host; a CDN that serves any of
its customers for any SNI (Fastly) then serves the other site. Accepted by the owner 2026-12-01 (allowlist Step
10, option (a)); a browser cannot do it, curl or a script can. Prefer hosts on a CDN that refuses it.

"Checked" means the page's HTML (and for cppreference and MDN its first scripts) was fetched on 2026-12-01
and its `<script>`, `<link>`, `<img>` and `<iframe>` hosts were listed. **Not verified:** a real page load in a
browser behind the allowlist, so hosts a script loads later (fonts, lazy chunks, search back ends) can be
missing. In particular not verified: that MDN's interactive examples work with only `mdnplay.dev` (they may
use per-example subdomains, which the entry covers, or another host), and MDN site search. Before a template
is used in an exam, open the pages once on a lab PC in an allowlist session and look at the refused hosts.

## Rules

- **Matching:** an entry allows that domain and all its subdomains (`docs.python.org` allows
  `docs.python.org` and `x.docs.python.org`, not `python.org`). A leading `*.` is accepted and dropped
  (quote it in YAML: `- "*.example.org"`, a bare `*` starts a YAML alias).
- **Domains only in v1:** IP addresses and `host/path` entries are refused (the seed import skips them
  and says why).
- **Blocklist wins:** a domain on an active blocklist stays blocked even if a template allows it.
- **Each template lists its own CDNs.** Prefer a site's own asset host over a general CDN
  (`cdn.jsdelivr.net`, `unpkg.com`, `cdnjs.cloudflare.com` serve any file); add one only when the site cannot work
  without it, and say why in a comment.
- **Seeds, not live config:** the CCC stores templates in its database. Bootstrap adds new seed templates and
  keeps unedited seed templates equal to these files; a template edited in the dashboard is never changed by
  a seed import. A template removed from here stays in the database.

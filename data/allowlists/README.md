# Allowlist templates

An **allowlist** PC reaches only the CCC and the domains of the template(s) its profile picks; every other
host is refused (plan: `docs/plan/allowlist.md`, DECISIONS #40, FEATURES F135). Status: **planned**. Today
these files are imported into the `allowlist_templates` / `allowlist_entries` tables and can be edited under
Plan → Allowlists (admin); nothing enforces them yet.

One file per template:

```yaml
slug: python-docs              # unique, lower case, a-z 0-9 and '-', same as the file name
name: Python documentation     # shown to staff
description: >-                # one or two sentences
  The official Python documentation at docs.python.org.
domains:                       # may be empty: then only the CCC is reachable
  - docs.python.org
```

| File | Domains | Asset hosts checked |
|---|---|---|
| `exam-lms-only.yaml` | none (CCC only) | n/a |
| `cpp-reference.yaml` | `cppreference.com` | yes: page HTML and scripts load only from `*.cppreference.com` |
| `python-docs.yaml` | `docs.python.org` | yes: page HTML loads only from `docs.python.org` (plus `analytics.python.org`, left out) |
| `java-docs.yaml` | `docs.oracle.com` | yes: javadoc page and the JDK 21 docs home load only from `docs.oracle.com` |
| `web-dev-mdn.yaml` | `developer.mozilla.org`, `mdnplay.dev` | partly: page HTML and its scripts load from `developer.mozilla.org`; `mdnplay.dev` is the playground host named in MDN's client script |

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
